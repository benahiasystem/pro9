<?php

namespace App\Services\Sellnow;

use App\Models\Tenant\{Cash, Document, SaleNote, SellnowSale};
use App\Services\Payments\{CashLedger, ReceiptPresentation};
use App\Support\Exact\Decimal as D;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\{ConflictHttpException, NotFoundHttpException};

final class SaleOperations
{
    public function submit(array $envelope): SellnowSale
    {
        $db = DB::connection('tenant');
        $uuid = strtolower($envelope['client_sale_id']);
        $hash = hash('sha256', json_encode(self::ordered($envelope), JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $now = now();
        // The unique insert persists an intent even when business validation fails.
        // The following current locking read, not a snapshot read, resolves races.
        $db->table('sellnow_sales')->insertOrIgnore([
            'client_sale_id'=>$uuid, 'device_id'=>strtolower($envelope['device_id']),
            'user_id'=>auth()->id(), 'establishment_id'=>auth()->user()->establishment_id,
            'kind'=>$envelope['kind'], 'payload_hash'=>$hash,
            'original_cash_id'=>$envelope['cash_id'], 'cash_id'=>$envelope['cash_id'],
            'recorded_at'=>\Carbon\Carbon::parse($envelope['recorded_at'])->utc()->format('Y-m-d H:i:s'),
            'status'=>'pending', 'envelope'=>json_encode($envelope, JSON_THROW_ON_ERROR),
            'created_at'=>$now, 'updated_at'=>$now,
        ]);
        try {
            $sale = $db->transaction(function () use ($uuid, $hash) {
                $sale = $this->owned($uuid, true);
                if (!hash_equals($sale->payload_hash, $hash)) {
                    throw new ConflictHttpException('Esta referencia local ya fue recibida con otros datos.');
                }
                if ($sale->status === 'confirmed') return $sale;
                \App\Models\Tenant\Company::query()->lockForUpdate()->firstOrFail();
                $cash = $this->cash($sale->cash_id);
                $payload = $sale->envelope['payload'];
                if (isset($payload['expected_calculation']['payments']) && is_array($payload['expected_calculation']['payments'])) {
                    foreach ($payload['expected_calculation']['payments'] as &$receipt) {
                        if (($receipt['payment_destination_id'] ?? null) === 'cash'
                            && ($receipt['cash_id'] ?? null) === (string) $sale->original_cash_id) {
                            $receipt['cash_id'] = (string) $cash->id;
                        }
                    }
                    unset($receipt);
                }
                $payload['source_module'] = 'VENDEYA';
                // An offline sale creates a new document; it cannot edit an existing
                // note, adopt another issuer or consume client fiscal numbering.
                if (!empty($payload['id'])) {
                    throw ValidationException::withMessages(['payload.id'=>'La venta pendiente no puede modificar un comprobante existente.']);
                }
                if ($sale->kind === 'document' && (string)($payload['codigo_tipo_documento'] ?? '') !== '01') {
                    throw ValidationException::withMessages(['payload.codigo_tipo_documento'=>'Seleccione una factura vigente de SAB.']);
                }
                $sale->update(['status'=>'processing','error'=>null]);
                $result = CashContext::run($cash, function () use ($sale, $payload) {
                    $result = app(ApiSaleCreation::class)->create($sale->kind, $payload);
                    $model = $sale->kind === 'document' ? Document::class : SaleNote::class;
                    $document = $model::findOrFail($result['data']['id']);
                    $expectedTotal = $sale->kind === 'document' ? data_get($payload, 'totales.total_venta') : ($payload['total'] ?? null);
                    $actualTotal = $document->exactValue('total');
                    if ($sale->kind === 'document' && isset($payload['expected_calculation'])) {
                        $igtf = \App\Support\Exact\Decimal::sum($document->taxes()->where('tax_kind', 'IGTF')->get()
                            ->map(fn ($tax) => \App\Support\Exact\Decimal::readRequired($tax, 'amount')));
                        $actualTotal = $actualTotal->minus($igtf);
                    }
                    if ($expectedTotal === null || \App\Support\Exact\Decimal::represent(\App\Support\Exact\Decimal::input($expectedTotal, 'total')) !== \App\Support\Exact\Decimal::represent($actualTotal)) {
                        throw ValidationException::withMessages(['total'=>'El total calculado por SAB difiere de la venta guardada. Revise la operación sin cambiar lo cobrado automáticamente.']);
                    }

                    // Existing observers and receipt destinations also use CashContext;
                    // this final upsert covers documents without an initial receipt.
                    app(CashDocumentLinks::class)->attach($document);
                    $result['data']['receipt_summary'] = self::receiptSummary($document);
                    return $result;
                });
                $actions = self::actions($payload);
                $sale->update([
                    'status'=>'confirmed', 'error'=>null, 'result'=>$result,
                    $sale->kind === 'document' ? 'document_id' : 'sale_note_id'=>$result['data']['id'],
                    'effects'=>[
                        'pdf'=>['status'=>'pending'],
                        'email'=>['status'=>$sale->kind === 'document' && $actions['send_email'] ? 'pending' : 'disabled'],
                        'print'=>['status'=>$actions['auto_print'] ? 'pending' : 'disabled'],
                    ],
                ]);
                return $sale;
            }, 3);
        } catch (SaleBlocked $exception) {
            $this->block($uuid, $exception->reason, $exception->getMessage());
            return $this->owned($uuid);
        } catch (\App\Services\Payments\CalculationChanged $exception) {
            $this->block($uuid, 'CALCULATION_CHANGED', $exception->getMessage(), $exception->differences);
            return $this->owned($uuid);
        } catch (ValidationException $exception) {
            $this->block($uuid, 'VALIDATION_FAILED', 'Revise los datos de la venta en SAB.', $exception->errors());
            return $this->owned($uuid);
        } catch (\Throwable $exception) {
            if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface
                || $exception instanceof \Illuminate\Auth\Access\AuthorizationException) throw $exception;
            // afterCommit may fail after a fiscal document has been saved. A
            // durable confirmation is authoritative, even if the HTTP was lost.
            $saved = $this->owned($uuid);
            if ($saved->status !== 'confirmed') throw $exception;
            $sale = $saved;
        }
        app(SaleEffects::class)->run($sale);
        return $this->owned($uuid);
    }

    public function owned(string $uuid, bool $lock = false): SellnowSale
    {
        $query = SellnowSale::where('client_sale_id', strtolower($uuid))->where('user_id', auth()->id());
        if ($lock) $query->lockForUpdate();
        $sale = $query->first();
        if (!$sale) throw new NotFoundHttpException('No se encontró esta venta para la sesión actual.');
        return $sale;
    }

    public function reassign(string $uuid, int $cashId): SellnowSale
    {
        return DB::connection('tenant')->transaction(function () use ($uuid, $cashId) {
            $sale = $this->owned($uuid, true);
            if ($sale->document_id || $sale->sale_note_id || $sale->status !== 'needs_attention'
                || !in_array($sale->error['code'] ?? '', ['CASH_CLOSED','CASH_UNAVAILABLE'], true)) {
                throw new ConflictHttpException('Esta venta no admite cambiar la caja.');
            }
            $cash = $this->cash($cashId);
            $history = $sale->cash_history ?? [];
            $history[] = ['from'=>$sale->cash_id,'to'=>$cash->id,'user_id'=>auth()->id(),'at'=>now()->toIso8601String()];
            $sale->update(['cash_id'=>$cash->id,'cash_history'=>$history,'status'=>'pending','error'=>null]);
            return $sale;
        });
    }

    public function view(SellnowSale $sale): array
    {
        $result = $sale->result;
        if ($result && $sale->sale_note_id && !isset($result['data']['receipt_summary'])) {
            $note = SaleNote::find($sale->sale_note_id);
            if ($note && !$note->payments()->whereNull('original_amount')->exists()) $result['data']['receipt_summary'] = self::receiptSummary($note);
        }
        if ($result && $sale->document_id) {
            $document = Document::find($sale->document_id);
            if ($document) {
                $result['data']['receipt_summary'] ??= self::receiptSummary($document);
                $result['data']['fiscal_emission'] = \App\Services\Fiscal\DocumentEmissionView::forDocument($document);
                $result['data']['pdf_downloads'] = \App\Services\Fiscal\HkaPdf::view($document, true);
                $result['data']['email_delivery'] = \App\Services\Fiscal\HkaMail::view($document);
            }
        }
        return [
            'client_sale_id'=>$sale->client_sale_id, 'status'=>$sale->status,
            'original_cash_id'=>$sale->original_cash_id, 'cash_id'=>$sale->cash_id,
            'recorded_at'=>$sale->envelope['recorded_at'], 'result'=>$result,
            'error'=>$sale->error, 'effects'=>$sale->effects,
        ];
    }

    private static function receiptSummary(Document|SaleNote $document): array
    {
        $note = $document instanceof SaleNote;
        $query = $document->payments();
        if (!$note) $query->whereNull('receipt_parent_id')->whereNull('reversed_at');
        $receipts = $query->orderBy('id')->get();
        $payments = $receipts->map(function ($payment) use ($note) {
                $tender = ReceiptPresentation::tender($payment);
                $principal = D::readRequired($payment, 'original_amount');
                $tax = $note ? \App\Services\Fiscal\SaleNoteIgtf::tax($payment) : D::readRequired($payment, 'tax_amount');
                $change = D::of($tender['received_change'] ?? 0);
                $tendered = $payment->calculation_snapshot['values']['total_tendered']
                    ?? $principal->plus($tax)->plus($change);
                return [
                    'method' => ReceiptPresentation::method($payment),
                    'currency_type_id' => $payment->currency_type_id,
                    'original_amount' => D::represent($principal, 2, true),
                    'tax_amount' => D::represent($tax, 2, true),
                    'change' => D::represent($change, 2, true),
                    'tendered_amount' => D::represent($tendered, 2, true),
                ];
            })->all();

        if ($note) {
            $tax = \App\Services\Fiscal\SaleNoteIgtf::documentTax($receipts);
            $totals = \App\Support\Exact\SaleNoteBalance::values($document);
            $subject = $receipts->first(fn ($p) => ($p->calculation_snapshot['sale_note_igtf']['decision']['igtf_status'] ?? null) === 'subject');
            return [
                'currency_type_id'=>$document->currency_type_id,
                'principal_due'=>D::represent($totals['total'], 2, true),
                'igtf_rate'=>$subject ? D::represent($subject->calculation_snapshot['sale_note_igtf']['rate']) : null,
                'tax_in_document_currency'=>D::represent($tax, 2, true),
                'total_with_tax'=>D::represent($totals['document_total']->plus($tax), 2, true),
                'balance'=>D::represent(D::max(0, $totals['total_difference']), 2, true),
                'payments'=>$payments,
            ];
        }
        $taxes = $document->taxes()->where('tax_kind', 'IGTF')->get();
        return [
            'currency_type_id' => $document->currency_type_id,
            'principal_due' => D::represent($document->exactValue('subtotal'), 2, true),
            'igtf_rate' => $taxes->isEmpty() ? null : D::represent($taxes->first()->percentage),
            'tax_in_document_currency' => D::represent(D::sum($taxes->map(fn ($tax) => D::readRequired($tax, 'amount'))), 2, true),
            'total_with_tax' => D::represent($document->total_payable === null ? $document->exactValue('total') : $document->exactValue('total_payable'), 2, true),
            'balance' => D::represent(D::max(0, $document->exactBalance()), 2, true),
            'payments' => $payments,
        ];
    }

    private function cash(int $id): Cash
    {
        $cash = Cash::query()->whereKey($id)->lockForUpdate()->first();
        if (!$cash) throw new SaleBlocked('CASH_UNAVAILABLE', 'La caja original no está disponible. Seleccione una caja abierta autorizada.');
        CashLedger::authorize($cash);
        if (!$cash->state) throw new SaleBlocked('CASH_CLOSED', 'La caja está cerrada. Seleccione una caja abierta autorizada.');
        return $cash;
    }

    private function block(string $uuid, string $code, string $message, array $fields = []): void
    {
        DB::connection('tenant')->transaction(function () use ($uuid, $code, $message, $fields) {
            $sale = $this->owned($uuid, true);
            if ($sale->status === 'confirmed') return;
            $sale->update(['status'=>'needs_attention','error'=>['code'=>$code,'message'=>$message,'fields'=>$fields]]);
        });
    }

    public static function actions(array $payload): array
    {
        $input = $payload['acciones'] ?? [];
        return ['format_pdf'=>$input['formato_pdf'] ?? 'ticket','auto_print'=>(bool)($input['auto_print'] ?? false),
            'name_printer'=>$input['name_printer'] ?? null,'client_public_ip'=>$input['client_public_ip'] ?? null,
            'send_email'=>(bool)($input['enviar_email'] ?? $input['send_email'] ?? false)];
    }

    private static function ordered($value)
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        foreach ($value as $key=>$item) $value[$key] = self::ordered($item);
        return $value;
    }
}
