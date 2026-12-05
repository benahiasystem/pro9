<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use App\Models\Tenant\{DocumentNoteRefund, ModelTenant};
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution};
use Modules\Accounting\Models\SourceDocument;
use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash, TenantDB as DB};

/** Evidence of an actual customer disbursement already recorded by SAB. */
final class NativeReceiptRefund
{
    public function candidates(SourceDocument $note): array
    {
        if (!SourceOrigin::isNative($note->origin) || $note->kind !== 'sale_credit_note' ||
            !preg_match('/^documents:([1-9][0-9]{0,9})$/D', $note->source_id, $match)) {
            return [];
        }
        return DB::readSnapshot(function () use ($note, $match) {
            app(SabSourceReader::class)->assertCurrent($note);
            if (!DB::getSchemaBuilder()->hasTable('document_note_refunds')) { return []; }
            return DB::table('document_note_refunds')->where('document_id', (int) $match[1])->where('component', 'principal')
                ->orderByDesc('date_of_payment')->orderByDesc('id')->paginate(25, ['id', 'date_of_payment', 'reference', 'reversed_at'])
                ->through(fn($row) => ['id' => (string) $row->id, 'date' => $row->date_of_payment, 'reference' => $row->reference,
                    'state' => $row->reversed_at ? 'reversed' : 'active'])->toArray();
        });
    }

    public function observe(int $id, bool $lock = false, bool $allowReversed = false): array
    {
        return $this->observeComponent($id, 'principal', $lock, $allowReversed);
    }

    public function observeIgtf(int $id, bool $lock = false): array
    {
        return $this->observeComponent($id, 'IGTF', $lock, true);
    }

    private function observeComponent(int $id, string $component, bool $lock, bool $allowReversed): array
    {
        return DB::readSnapshot(function () use ($id, $component, $lock, $allowReversed) {
            if (!DB::getSchemaBuilder()->hasTable('document_note_refunds')) { throw $this->unavailable(); }
            if ($lock) { DB::table('companies')->orderBy('id')->lockForUpdate()->first(); }
            $hint = DB::table('document_note_refunds')->where('id', $id)->where('component', $component)->first();
            if (!$hint) { throw $this->unavailable(); }
            $reader = app(SabSourceReader::class);
            $link = $reader->reconciliationLink();
            $issuer = app(CompanyContext::class)->company()->tax_id;

            // Match the writer's company, invoice, note, and refund lock order.
            $invoice = $this->row('documents', 'id', $hint->affected_document_id, $lock);
            $note = $this->row('documents', 'id', $hint->document_id, $lock);
            foreach ([$invoice, $note] as $native) {
                if (!$native || !NativeDocumentAttribution::matched(NativeDocumentAttribution::observe('sales', $native, $issuer))) {
                    throw $this->unavailable();
                }
            }
            $refund = $this->row('document_note_refunds', 'id', $id, $lock);
            if (!$refund || $refund->component !== $component || $refund->document_id !== $note->id ||
                $refund->affected_document_id !== $invoice->id) { throw $this->unavailable(); }
            if ($refund->reversed_at && !$allowReversed) {
                throw new ApiProblem('RECEIPT_REFUND_REVERSED_IN_SAB', 'SAB ya registró el reverso de esta devolución.', 409);
            }
            $reversal = $refund->reversed_at ? $this->reversal($refund) : null;
            $relation = $this->row('notes', 'document_id', $note->id, $lock);
            $payment = $this->row('document_payments', 'id', $refund->document_payment_id, $lock);
            if ($note->document_type_id !== '07' || $invoice->document_type_id !== '01' || !$relation ||
                $relation->note_type !== 'credit' || !Str::isUuid($relation->creation_key ?? '') ||
                $relation->affected_document_id !== $invoice->id || !$payment || ($component === 'principal' && $payment->document_id !== $invoice->id) ||
                $payment->receipt_parent_id || (!$reversal && $payment->reversed_at) ||
                !$note->control_number || $invoice->currency_type_id !== $note->currency_type_id ||
                !in_array($invoice->currency_type_id, ['VES', 'USD'], true) ||
                !in_array($refund->currency_type_id, ['VES', 'USD'], true) ||
                $refund->date_of_payment < max($note->date_of_issue, $payment->date_of_payment) ||
                !$reversal && (!in_array($note->state_type_id, ModelTenant::STATE_TYPES_ACCEPTED, true) ||
                    !in_array($invoice->state_type_id, ModelTenant::STATE_TYPES_ACCEPTED, true))) {
                throw $this->inconsistent();
            }
            $bookNote = $this->document($note, 'sale_credit_note', $link['id'], !$reversal);
            $bookInvoice = $this->document($invoice, 'sale_invoice', $link['id'], !$reversal);
            if (!$bookNote->third_party_id || $bookNote->third_party_id !== $bookInvoice->third_party_id ||
                $bookNote->related_document_id !== $bookInvoice->id ||
                $bookNote->currency !== $note->currency_type_id || $bookInvoice->currency !== $invoice->currency_type_id ||
                !Str::isUuid($refund->operation_key) || !preg_match('/^[a-f0-9]{64}$/D', $refund->request_hash)) {
                throw $this->inconsistent();
            }
            $context = $this->json($refund->context);
            $fiscal = $this->fiscalControl($note, $context, $lock, $reversal !== null);
            $origin = $this->originalReceipt($payment, $context);
            $movement = $this->movement($refund, $context, $lock);
            $igtf = $component === 'IGTF' ? $this->igtfBasis($refund, $invoice, $payment, $issuer) : null;
            $money = $this->amounts($refund, $invoice, $igtf['limit'] ?? $origin['principal']);
            return ['id' => (string) $id, 'source_company_id' => $link['id'],
                'operation_sha256' => hash('sha256', $refund->operation_key . '|' . $refund->request_hash),
                'note_id' => $bookNote->id, 'note_number' => $bookNote->number,
                'invoice_id' => $bookInvoice->id, 'invoice_number' => $bookInvoice->number,
                'note_revision' => $bookNote->source_revision, 'invoice_revision' => $bookInvoice->source_revision,
                'native_note_id' => (string) $note->id, 'native_invoice_id' => (string) $invoice->id,
                'third_party_id' => $bookNote->third_party_id, 'note_relation_id' => (string) $relation->id, 'receipt' => $origin,
                'date' => $refund->date_of_payment, 'reference' => $refund->reference,
                'cash_currency' => $refund->currency_type_id, 'document_currency' => $invoice->currency_type_id,
                'exchange_source' => $refund->exchange_rate_source, 'movement' => $movement,
                'fiscal' => $fiscal, 'reversal' => $reversal, ...($igtf ? ['igtf' => $igtf] : []), ...$money];
        });
    }

    private function document(object $native, string $kind, string $company, bool $current): SourceDocument
    {
        $document = SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)
            ->where('source_company_id', $company)->where('source_id', 'documents:' . $native->id)->where('kind', $kind)->first();
        if (!$document) {
            throw new ApiProblem('RECEIPT_REFUND_DOCUMENT_REQUIRED', 'Recibe y valida la nota de crédito y su factura en el libro.', 409);
        }
        if ($current) {
            $reader = app(SabSourceReader::class);
            $observed = $reader->reconciliationSnapshot('sales', $native);
            app(SourceHistoryService::class)->requireCurrent($document);
            $reader->assertSalesObservationCurrent($document, $observed);
            if (!hash_equals(app(SourceIncidentService::class)->effectiveHash($document), $observed['hash'])) {
                throw new ApiProblem('RECEIPT_REFUND_DOCUMENT_CHANGED', 'La nota o la factura cambió en SAB. Revisa su versión antes de continuar.', 409);
            }
        }
        return $document;
    }

    private function fiscalControl(object $note, array $context, bool $lock, bool $reversed): array
    {
        $mode = $context['fiscal_emission_mode'] ?? null;
        $emission = $this->row('document_emissions', 'document_id', $note->id, $lock);
        $control = $context['control_number'] ?? null;
        if (!$emission || $mode !== $note->fiscal_emission_mode || $control !== $note->control_number ||
            ($context['emission_key'] ?? null) !== ($emission->operation_key ?? null)) { throw $this->inconsistent(); }
        if ($mode === 'digital') {
            if (($note->fiscal_environment ?? null) !== 'demo' || $emission->control_number !== $control ||
                (!$reversed && $emission->status !== 'confirmed')) { throw $this->inconsistent(); }
        } elseif ($mode === 'free_form') {
            $registration = $this->json($emission->response)['free_form_control'] ?? [];
            if (($registration['control_number'] ?? null) !== $control || empty($registration['evidence_reference']) ||
                empty($registration['actor_id']) || empty($registration['recorded_at']) ||
                (!$reversed && $emission->status !== 'not_requested')) { throw $this->inconsistent(); }
        } else {
            throw $this->inconsistent();
        }
        return ['mode' => $mode, 'control_number' => $control, 'emission_id' => (string) $emission->id,
            'evidence_sha256' => $mode === 'free_form' ? ReconciliationHash::content($registration) : null];
    }

    private function originalReceipt(object $payment, array $context): array
    {
        $saved = $context['source_payment'] ?? [];
        if ((string) ($saved['id'] ?? '') !== (string) $payment->id ||
            !Str::isUuid($payment->operation_key ?? '') || ($saved['operation_key'] ?? null) !== $payment->operation_key ||
            ($saved['currency_type_id'] ?? null) !== $payment->currency_type_id) { throw $this->inconsistent(); }
        try {
            foreach (['original_amount', 'tax_amount', 'exchange_rate'] as $field) {
                // The refund writer stores the parent's decimal columns in its context.
                if (!D::of($saved[$field] ?? null)->isEqualTo($payment->{$field})) { throw $this->inconsistent(); }
            }
            $applied = D::readRequired($payment, 'payment');
            $received = D::readRequired($payment, 'original_amount');
            if (!$applied->isPositive() || !$received->isPositive()) { throw $this->inconsistent(); }
        } catch (\Throwable) { throw $this->inconsistent(); }
        return ['id' => (string) $payment->id, 'date' => $payment->date_of_payment, 'currency' => $payment->currency_type_id,
            'operation_sha256' => hash('sha256', $payment->operation_key),
            'principal' => D::fraction($applied), 'received' => D::fraction($received)];
    }

    private function movement(object $refund, array $context, bool $lock): array
    {
        $query = DB::table('global_payments')->where('payment_type', DocumentNoteRefund::class)
            ->where('payment_id', $refund->id)->orderBy('id')->limit(2);
        if ($lock) { $query->lockForUpdate(); }
        $rows = $query->get()->all();
        $proof = NativePaymentMovement::inspect($rows, 'refund', $refund->payment_method_type_id,
            $refund->currency_type_id, $refund->date_of_payment);
        $movement = $proof['movement'];
        $destination = $context['destination'] ?? [];
        if ($proof['state'] !== 'active' || ($context['payment_method']['id'] ?? null) !== $refund->payment_method_type_id ||
            ($destination['destination_type'] ?? null) !== $movement['destination_type'] ||
            (string) ($destination['destination_id'] ?? '') !== $movement['destination_id']) { throw $this->inconsistent(); }
        try {
            $rate = $this->json($rows[0]->report_context)['exchange_rate'] ?? null;
            if (!D::of($rate)->isEqualTo($refund->exchange_rate)) { throw $this->inconsistent(); }
        } catch (\Throwable) { throw $this->inconsistent(); }
        return $movement;
    }

    private function igtfBasis(object $refund, object $invoice, object $payment, string $issuer): array
    {
        if (empty($refund->adjustment_id) || !DB::getSchemaBuilder()->hasTable('document_note_adjustments')) {
            throw $this->inconsistent();
        }
        $adjustment = $this->row('document_note_adjustments', 'id', $refund->adjustment_id, false);
        if (!$adjustment || $adjustment->kind !== 'IGTF' || $adjustment->status !== 'confirmed' ||
            (!$refund->reversed_at && $adjustment->reversed_at) || $adjustment->document_id !== $refund->document_id ||
            $adjustment->affected_document_id !== $invoice->id ||
            (string) ($this->json($adjustment->context)['document_payment_id'] ?? '') !== (string) $payment->id ||
            !$adjustment->tax_id) {
            throw $this->inconsistent();
        }
        $tax = $this->row('document_taxes', 'id', $adjustment->tax_id, false);
        if (!$tax || $tax->tax_kind !== 'IGTF' || $tax->document_payment_id !== $payment->id) {
            throw $this->inconsistent();
        }
        $taxCurrency = $invoice->currency_type_id;
        foreach (array_unique([$payment->document_id, $tax->document_id]) as $id) {
            if ($id === $invoice->id) { continue; }
            $document = $this->row('documents', 'id', $id, false);
            $note = $this->row('notes', 'document_id', $id, false);
            if (!$document || $document->document_type_id !== '08' || !$note || $note->note_type !== 'debit' ||
                $note->affected_document_id !== $invoice->id ||
                !NativeDocumentAttribution::matched(NativeDocumentAttribution::observe('sales', $document, $issuer))) {
                throw $this->inconsistent();
            }
            if ($id === $tax->document_id) { $taxCurrency = $document->currency_type_id; }
        }
        try {
            $rate = FinancialEffects::rate(D::represent(D::readRequired($payment, 'exchange_rate')));
            $paidTax = D::readRequired($payment, 'tax_amount');
            $recordedTax = D::readRequired($tax, 'amount');
            $convertPaid = fn(string $currency) => D::convert($paidTax, $payment->currency_type_id, $currency, $rate);
            if (!$paidTax->isPositive() || !$recordedTax->isPositive() ||
                D::represent($recordedTax) !== D::represent($convertPaid($taxCurrency)) ||
                D::represent(D::readRequired($tax, 'amount_ves')) !== D::represent($convertPaid('VES'))) {
                throw $this->inconsistent();
            }
            $recordedInDocument = D::convert($recordedTax, $taxCurrency, $invoice->currency_type_id, $rate);
            $paymentLimit = D::min($convertPaid($invoice->currency_type_id), $recordedInDocument);
            $adjustmentLimit = D::readRequired($adjustment, 'amount');
            if (!$refund->reversed_at) {
                $this->assertIgtfRefundCapacity($refund, $paymentLimit, $adjustmentLimit);
            }
            $limit = D::min($paymentLimit, $adjustmentLimit);
            if (!$limit->isPositive()) { throw $this->inconsistent(); }
            return ['adjustment_id' => (string) $adjustment->id, 'tax_id' => (string) $tax->id, 'limit' => D::fraction($limit)];
        } catch (\Throwable) {
            throw $this->inconsistent();
        }
    }

    private function assertIgtfRefundCapacity(object $refund, \Brick\Math\BigRational $paymentLimit, \Brick\Math\BigRational $adjustmentLimit): void
    {
        $rows = DB::table('document_note_refunds')->where('document_payment_id', $refund->document_payment_id)
            ->where('component', 'IGTF')->whereNull('reversed_at')
            ->limit(ReconciliationDataset::MAX_RECORDS + 1)
            ->get(['affected_document_id', 'adjustment_id', 'amount', 'calculation_snapshot']);
        if ($rows->count() > ReconciliationDataset::MAX_RECORDS) { throw $this->inconsistent(); }
        $paymentTotal = D::of(0);
        $adjustmentTotal = D::of(0);
        foreach ($rows as $row) {
            $amount = D::readRequired($row, 'amount');
            if ($row->affected_document_id !== $refund->affected_document_id || !$amount->isPositive()) {
                throw $this->inconsistent();
            }
            $paymentTotal = $paymentTotal->plus($amount);
            if ($row->adjustment_id === $refund->adjustment_id) { $adjustmentTotal = $adjustmentTotal->plus($amount); }
        }
        if ($paymentTotal->isGreaterThan($paymentLimit->plus('0.005')) ||
            $adjustmentTotal->isGreaterThan($adjustmentLimit->plus('0.005'))) {
            throw $this->inconsistent();
        }
    }

    private function amounts(object $refund, object $invoice, array $limit): array
    {
        try {
            $rate = FinancialEffects::rate((string) $refund->exchange_rate);
            $cash = D::readRequired($refund, 'original_amount');
            $amount = D::readRequired($refund, 'amount');
            $converted = D::convert($cash, $refund->currency_type_id, $invoice->currency_type_id, $rate);
            $adjustment = D::readRequired($refund, 'payment_adjustment');
            if (!$cash->isPositive() || !$amount->isPositive() || !$cash->isEqualTo(D::represent($cash, 2)) ||
                !$amount->isEqualTo(D::represent($converted, 2)) || !$converted->isEqualTo(D::readRequired($refund, 'converted_principal')) ||
                !$amount->minus($converted)->isEqualTo($adjustment) ||
                $amount->isGreaterThan(D::of($limit)->plus('0.005'))) { throw $this->inconsistent(); }
            return ['exchange_rate' => $rate, 'cash_amount' => D::fraction($cash), 'document_amount' => D::fraction($amount),
                'converted_principal' => D::fraction($converted), 'payment_adjustment' => D::fraction($adjustment)];
        } catch (\Throwable) { throw $this->inconsistent(); }
    }

    private function reversal(object $row): array
    {
        if (!Str::isUuid($row->reversal_key ?? '') || !$row->reversed_by || !trim((string) $row->reversal_reason) ||
            substr($row->reversed_at, 0, 10) < $row->date_of_payment) { throw $this->inconsistent(); }
        return ['date' => substr($row->reversed_at, 0, 10), 'sha256' => ReconciliationHash::content([
            'key' => $row->reversal_key, 'at' => $row->reversed_at, 'actor' => $row->reversed_by, 'reason' => $row->reversal_reason,
        ])];
    }

    private function row(string $table, string $field, int $id, bool $lock): ?object
    {
        $query = DB::table($table)->where($field, $id)->orderBy('id')->limit(2);
        if ($lock) { $query->lockForUpdate(); }
        $rows = $query->get();
        if ($rows->count() > 1) { throw $this->inconsistent(); }
        return $rows->first();
    }

    private function json(?string $encoded): array
    {
        $result = json_decode($encoded ?? '', true);
        if (!is_array($result) || array_is_list($result)) { throw $this->inconsistent(); }
        return $result;
    }

    private function unavailable(): ApiProblem
    {
        return new ApiProblem('RECEIPT_REFUND_UNAVAILABLE', 'La devolución principal no está disponible para este libro.', 404);
    }

    private function inconsistent(): ApiProblem
    {
        return new ApiProblem('RECEIPT_REFUND_SOURCE_INCONSISTENT', 'Revisa en SAB la nota, el cobro, los importes y el destino de esta devolución.', 409);
    }
}
