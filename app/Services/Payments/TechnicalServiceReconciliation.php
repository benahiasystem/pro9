<?php

namespace App\Services\Payments;

use App\Models\Tenant\{Company, Document, DocumentPayment, Person, SaleNote};
use App\Services\Fiscal\{FiscalAmounts, FiscalDocumentPersistence, FiscalProfileService, NoteAnnulment};
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Brick\Math\BigRational;
use Modules\Sale\Models\{TechnicalService, TechnicalServicePayment};

/** Apply pre-conversion receipts omitted from a historical invoice, without collecting again. */
final class TechnicalServiceReconciliation
{
    public static function summary(TechnicalService $service): ?array
    {
        $invoice = self::invoice($service);
        if (!$invoice) return null;

        if (!auth()->user()->isAdmin() || (int)auth()->user()->establishment_id !== (int)$invoice->establishment_id) return null;
        $payments = self::allocations($invoice);
        $applied = D::sum($payments->map(fn ($row) => D::readRequired($row, 'payment')));
        $received = AppliedReceiptBalance::values($service, true)['total_paid'];
        $balance = $invoice->exactBalance();
        $available = $received->minus($applied);

        $applicable = D::max(0, D::min($available, $balance));
        if ($applicable->isPositive() && (self::hasReversedAllocation($invoice)
            || $invoice->isVoidedOrRejected() || $invoice->payment_condition_id !== '02'
            || $invoice->emission()->where('status', '!=', 'not_requested')->exists())) {
            $applicable = D::of(0);
        }

        return [
            'invoice' => $invoice->number_full,
            'balance' => D::represent($balance),
            'applied' => D::represent($applied),
            'unapplied' => D::represent($available),
            'applicable' => D::represent($applicable),
        ];
    }

    private static function hasReversedAllocation(Document $invoice): bool
    {
        // Document::payments() only includes active payments.
        return DocumentPayment::withoutEagerLoads()->where('document_id', $invoice->id)
            ->whereNotNull('reversed_at')
            ->whereNotNull('payment_method_snapshot->receipt_origin->reconciled_by')
            ->exists();
    }

    private static function allocations(Document $invoice)
    {
        return $invoice->payments()->whereNull('reversed_at')
            ->where('payment_method_snapshot->receipt_origin->type', TechnicalServicePayment::class)
            ->where('payment_method_snapshot->receipt_origin->technical_service_id', (string) $invoice->technical_service_id)
            ->get();
    }

    private static function invoice(TechnicalService $service, bool $lock = false): ?Document
    {
        $query = Document::withoutEagerLoads()->where('technical_service_id', $service->id)
            ->whereNotIn('state_type_id', Document::VOIDED_REJECTED_IDS);
        $notes = SaleNote::withoutEagerLoads()->where('technical_service_id', $service->id)
            ->whereNotIn('state_type_id', Document::VOIDED_REJECTED_IDS);
        if ($lock) {
            $query->lockForUpdate();
            $notes->lockForUpdate();
        }
        $invoices = $query->get();
        if ($invoices->count() !== 1 || $notes->exists()) return null;
        $invoice = $invoices->first();
        return $invoice->document_type_id === '01' && $invoice->currency_type_id === 'VES'
            && $service->currency_type_id === 'VES' ? $invoice : null;
    }

    public static function apply(int $serviceId, string $expected, int $userId): void
    {
        (new Document())->getConnection()->transaction(function () use ($serviceId, $expected, $userId) {
            $company = Company::query()->lockForUpdate()->firstOrFail();
            $service = TechnicalService::withoutEagerLoads()->lockForUpdate()->findOrFail($serviceId);
            $invoice = self::invoice($service, true);
            if (!$invoice || (int) $invoice->establishment_id !== (int) auth()->user()->establishment_id) Classification::error('service', 'Se requiere una única factura vigente del servicio en bolívares.');
            NoteAnnulment::assertNotBusy($invoice);
            if ($invoice->emission()->where('status', '!=', 'not_requested')->exists()) {
                Classification::error('service', 'No se pueden modificar cobros incluidos en una emisión fiscal.');
            }
            if ($invoice->isVoidedOrRejected() || $invoice->payment_condition_id !== '02') {
                Classification::error('service', 'Se requiere una factura a crédito activa.');
            }
            $balance = $invoice->exactBalance(true);
            $receipts = $service->payments()->orderBy('id')->lockForUpdate()->get();
            $used = self::allocations($invoice)->map(fn ($p) => $p->payment_method_snapshot['receipt_origin']['id'])->all();
            $pending = $receipts->whereNotIn('id', $used);
            if (self::hasReversedAllocation($invoice)) {
                Classification::error('service', 'Hay una conciliación revertida. Solicite una revisión del historial.');
            }
            $amount = D::min($balance, D::sum($pending->map(fn ($p) => D::readRequired($p, 'payment'))));
            if (!$amount->isPositive() || !$amount->isEqualTo(D::of(D::input($expected, 'amount')))) {
                Classification::error('amount', 'Cambió el saldo conciliable. Vuelva a abrir el servicio.');
            }

            foreach ($pending as $receipt) {
                if (!$amount->isPositive()) break;
                $applied = D::min($amount, D::readRequired($receipt, 'payment'));
                self::applyReceipt($invoice, $receipt, $applied, $company, $userId);
                $amount = $amount->minus($applied);
            }
            FiscalDocumentPersistence::updateSettlementState($invoice);
        });
    }

    private static function applyReceipt(Document $invoice, TechnicalServicePayment $source, BigRational $applied, Company $company, int $userId): void
    {
        $received = D::readRequired($source, 'payment');
        $movement = $source->global_payment;
        if (!$movement || $movement->destination_type !== \App\Models\Tenant\Cash::class
            || $source->currency_type_id !== 'VES' || !$received->isPositive()
            || !D::readRequired($source, 'original_amount')->isEqualTo($received)
            || $source->date_of_payment->format('Y-m-d') > $invoice->date_of_issue->format('Y-m-d')
            || !empty($movement->report_context['reversal']) || ($source->payment_method_snapshot['collection_kind'] ?? null) !== 'cash'
            || !D::of($source->change ?? 0)->isZero()
            || !$applied->isEqualTo(D::of(D::represent($applied, 2)))) {
            Classification::error('receipt', 'Revise el origen, la fecha y el importe del recibo de efectivo.');
        }
        $input = [
            'source_technical_service_payment_id' => $source->id,
            'date_of_payment' => $source->date_of_payment->format('Y-m-d'),
            'payment_method_type_id' => $source->payment_method_type_id,
            'payment_destination_id' => 'cash',
            'currency_type_id' => $source->currency_type_id,
            'exchange_rate' => $source->exchange_rate,
            'reference' => $source->reference,
            'payment' => D::represent($received),
            'original_amount' => D::represent($received),
        ];
        $origin = CommercialSourceReceipt::resolve($invoice, $input, 'technical_service');
        $method = $origin['method_snapshot'] ?? [];
        if (!empty($method['receipt_origin'])) {
            Classification::error('receipt', 'Revise el origen del cobro antes de conciliar.');
        }
        unset($origin['method_snapshot']);
        $origin['reconciled_by'] = $userId;
        $origin['reconciled_at'] = now()->toIso8601String();
        $origin['receipt_total'] = D::represent($received);
        $origin['unapplied_amount'] = D::represent($received->minus($applied));
        // Validate the full receipt first. Only the allocation belongs on the document.
        $input['original_amount'] = $input['payment'] = D::represent($applied);
        $input['exchange_rate_source'] = $origin['exchange_rate_source'];
        $input['exchange_rate_date'] = $origin['exchange_rate_date'];
        $values = FiscalAmounts::payment($input, $invoice->currency_type_id, $invoice->exchange_rate_sale,
            (bool) $company->igtf_enabled, $company->igtf_rate);
        if (!D::readRequired($values, 'payment')->isEqualTo($applied)) {
            Classification::error('amount', 'El saldo requiere una aplicación exacta en céntimos.');
        }
        $invoice->payments()->create($values + [
            'date_of_payment' => $input['date_of_payment'],
            'reference' => $source->reference,
            'payment_method_type_id' => $source->payment_method_type_id,
            'payment_method_snapshot' => array_merge($method, ['receipt_origin' => $origin]),
            'operation_key' => (string) Str::uuid(),
            'change' => '0',
            'fiscal_context' => [
                'date' => $input['date_of_payment'],
                'issuer' => FiscalProfileService::at($company, $input['date_of_payment']),
                'buyer' => FiscalProfileService::at(Person::findOrFail($invoice->customer_id), $input['date_of_payment']),
                'decision' => ['reason' => 'reused_receipt', 'igtf_status' => 'not_applicable'],
            ],
        ]);
    }
}
