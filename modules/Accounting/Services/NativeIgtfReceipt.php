<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use App\Models\Tenant\DocumentChangeDisbursement;
use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution};
use Modules\Accounting\Models\SourceDocument;
use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash, TenantDB as DB};

/**
 * Reads one fiscal charge, its receipt and its application from SAB.
 * The client supplies an identity and never supplies their amounts.
 */
final class NativeIgtfReceipt
{
    public function candidates(SourceDocument $document): array
    {
        if (!SourceOrigin::isNative($document->origin) || !in_array($document->kind, ['sale_invoice', 'sale_debit_note'], true) ||
            !preg_match('/^documents:([1-9][0-9]*)$/D', $document->source_id, $match)) {
            return [];
        }
        return DB::readSnapshot(function () use ($document, $match) {
            app(SabSourceReader::class)->assertCurrent($document);
            return DB::table('document_payments')->where('document_id', (int) $match[1])->whereNull('receipt_parent_id')
                ->where('tax_amount', '>', 0)->orderByDesc('date_of_payment')->orderByDesc('id')->limit(50)
                ->get(['id', 'date_of_payment', 'reference', 'reversed_at'])->map(fn($row) => [
                    'id' => (string) $row->id, 'date' => $row->date_of_payment, 'reference' => $row->reference,
                    'status' => $row->reversed_at ? 'reversed_in_sab' : 'available',
                ])->all();
        });
    }

    public function observe(int $id, bool $lock = false): array
    {
        return DB::readSnapshot(function () use ($id, $lock) {
            // SAB takes this lock before modifying receipts, notes and their applications.
            if ($lock) { DB::table('companies')->orderBy('id')->lockForUpdate()->first(); }
            $reader = app(PaymentMatchEndpoints::class);
            $cash = $reader->source('sales', $id, 'cash', $lock);
            $receipt = $cash['snapshot']['payment'];
            $identity = $cash['snapshot'];
            if (!$cash['eligible'] || !empty($receipt['receipt_parent_id']) || !empty($receipt['receipt_origin']) ||
                !$receipt['received_tax'] || !D::of($receipt['received_tax'])->isPositive() ||
                !$receipt['received_principal'] || !D::of($receipt['received_principal'])->isPositive()) {
                throw new ApiProblem('IGTF_RECEIPT_NOT_VERIFIED', 'Selecciona un cobro propio, vigente y con IGTF y destino de caja verificados en SAB.', 409);
            }
            $principal = SourceDocument::findOrFail($identity['source_document_id']);
            $nativePrincipal = (int) substr($identity['document_source_id'], strlen('documents:'));
            if (!in_array($principal->kind, ['sale_invoice', 'sale_debit_note'], true)) {
                throw $this->inconsistent();
            }

            $tax = $this->one('document_taxes', 'document_payment_id', $id, $lock);
            $child = $this->one('document_payments', 'receipt_parent_id', $id, $lock);
            $derived = $reader->source('sales', (int) $child->id, 'application', $lock);
            $target = $derived['snapshot'];
            if (!$derived['eligible'] || $tax->tax_kind !== 'IGTF' || $tax->code !== 'IGTF' ||
                (int) $tax->document_id !== (int) $child->document_id ||
                (int) $target['payment']['receipt_parent_id'] !== $id ||
                $target['payment']['cash_state'] !== 'derived_application' ||
                $target['payment']['received_currency'] !== $receipt['received_currency'] ||
                $target['date'] !== $identity['date'] || $target['currency'] !== $receipt['document_currency'] ||
                $target['third_party_id'] !== $identity['third_party_id'] ||
                $target['source_company_id'] !== $identity['source_company_id']) {
                throw $this->inconsistent();
            }
            $childMovements = DB::table('global_payments')->where('payment_type', NativePaymentMovement::TYPES['sales'])
                ->where('payment_id', $child->id);
            if ($lock) { $childMovements->lockForUpdate(); }
            if ($childMovements->first(['id'])) { throw $this->inconsistent(); }
            $targetDocument = SourceDocument::findOrFail($target['source_document_id']);
            $originalInvoice = $nativePrincipal;
            $relation = null;
            if ($principal->kind === 'sale_debit_note') {
                $relation = $this->note($nativePrincipal, false, $lock);
                $originalInvoice = $relation['invoice'];
            }
            $initial = $nativePrincipal === (int) $tax->document_id;
            $taxRelation = $initial ? null : $this->note((int) $tax->document_id, true, $lock);
            if ($initial ? $principal->kind !== 'sale_invoice' :
                $targetDocument->kind !== 'sale_debit_note' || $taxRelation['invoice'] !== $originalInvoice) {
                throw $this->inconsistent();
            }

            $parent = $this->one('document_payments', 'id', $id, $lock);
            $rates = $this->checkAmounts($receipt, $target, $tax, $parent, $child);
            $change = app(NativeChangeDisbursements::class)->observe($parent, $receipt, $rates['exchange_rate'], $lock);
            $documentTax = DB::table('document_taxes')->where('document_id', $tax->document_id)
                ->where('tax_kind', 'IGTF')->orderBy('id')->limit(101);
            if ($lock) { $documentTax->lockForUpdate(); }
            $rows = $documentTax->get();
            if ($rows->count() > 100 || (!$initial && $rows->count() !== 1)) { throw $this->inconsistent(); }
            $recordedTax = D::sum($rows->map(fn($row) => D::readRequired($row, 'amount')));
            return [
                'source_company_id' => $identity['source_company_id'], 'payment_id' => (string) $id,
                'derived_payment_id' => (string) $child->id, 'tax_id' => (string) $tax->id,
                'principal_document_id' => $principal->id, 'tax_document_id' => $targetDocument->id,
                'principal_number' => $principal->number, 'tax_document_number' => $targetDocument->number,
                'native_invoice_id' => (string) $originalInvoice, 'native_principal_document_id' => (string) $nativePrincipal,
                'native_tax_document_id' => (string) $tax->document_id, 'date' => $identity['date'],
                'third_party_id' => $identity['third_party_id'], 'mode' => $initial ? 'initial' : 'subsequent',
                'received_currency' => $receipt['received_currency'], 'document_currency' => $receipt['document_currency'],
                'received_principal' => $receipt['received_principal'], 'received_tax' => $receipt['received_tax'],
                'physical_cash' => $receipt['physical_cash'], 'principal_application' => $receipt['document_applied'],
                'tax_application' => $target['amount'], 'movement' => $identity['movement_proof']['movement'],
                'source_cash_hash' => $cash['hash'], 'derived_application_hash' => $derived['hash'],
                'derived_application_evidence_hash' => ReconciliationHash::content(
                    array_diff_key($target, ['source_document_version' => true])
                ),
                'exchange_source' => $receipt['exchange_source'], 'exchange_date' => $receipt['exchange_date'],
                'reference' => $receipt['reference'], 'principal_note' => $relation, 'tax_note' => $taxRelation,
                'document_igtf_total' => D::fraction($recordedTax), 'change' => $change, ...$rates,
            ];
        });
    }

    public function reversalDate(array $source): string
    {
        return $this->reversalEvidence($source, true)['date'];
    }

    public function historicalTaxReversal(array $source): array
    {
        $reversal = $this->reversalEvidence($source, false);
        ['payment' => $parent, 'child' => $child, 'tax' => $tax, 'document' => $document] = $reversal;
        $taxId = app(CompanyContext::class)->company()->tax_id;
        $principal = (string) $document->id === $source['native_principal_document_id']
            ? $document : $this->one('documents', 'id', (int) $source['native_principal_document_id'], false);
        $invoice = (string) $principal->id === $source['native_invoice_id']
            ? $principal : $this->one('documents', 'id', (int) $source['native_invoice_id'], false);

        if (!NativeDocumentAttribution::matched(NativeDocumentAttribution::observe('sales', $principal, $taxId)) ||
            !NativeDocumentAttribution::matched(NativeDocumentAttribution::observe('sales', $invoice, $taxId)) ||
            $invoice->document_type_id !== '01' || !in_array($source['mode'], ['initial', 'subsequent'], true) ||
            $principal->currency_type_id !== $source['document_currency'] ||
            $document->currency_type_id !== $source['document_currency'] ||
            ($source['mode'] === 'subsequent' && ($document->document_type_id !== '08' ||
                $this->note((int) $document->id, true, false) != $source['tax_note'])) ||
            ($source['mode'] === 'initial' && $invoice->id !== $document->id) ||
            ($source['principal_note'] && ($principal->document_type_id !== '08' ||
                $this->note((int) $principal->id, false, false) != $source['principal_note'])) ||
            $parent->receipt_parent_id || $parent->date_of_payment !== $source['date'] ||
            $child->date_of_payment !== $source['date'] || ($parent->reference ?? null) !== $source['reference'] ||
            $parent->currency_type_id !== $source['received_currency'] ||
            $child->currency_type_id !== $source['received_currency'] || $tax->tax_kind !== 'IGTF' || $tax->code !== 'IGTF' ||
            !$parent->reversed_by || $parent->reversed_by !== $child->reversed_by ||
            !trim((string) $parent->reversal_reason) || $parent->reversal_reason !== $child->reversal_reason ||
            substr($parent->reversed_at, 0, 10) < $source['date'] ||
            substr($child->reversed_at, 0, 10) < $source['date']) {
            throw $this->inconsistent();
        }

        if (DB::table('global_payments')->where('payment_type', NativePaymentMovement::TYPES['sales'])
            ->where('payment_id', $child->id)->exists()) {
            throw $this->inconsistent();
        }

        try {
            $receipt = [
                'received_currency' => $parent->currency_type_id,
                'received_principal' => D::fraction(D::readRequired($parent, 'original_amount')),
                'received_tax' => D::fraction(D::readRequired($parent, 'tax_amount')),
                'document_applied' => D::fraction(D::readRequired($parent, 'payment')),
            ];
            $application = D::fraction(D::readRequired($child, 'payment'));
            $rates = $this->checkAmounts($receipt, ['currency' => $document->currency_type_id, 'amount' => $application],
                $tax, $parent, $child);
            $values = [...$receipt, ...$rates, 'principal_application' => $receipt['document_applied'],
                'tax_application' => $application];
            foreach (['received_principal', 'received_tax', 'principal_application', 'tax_application',
                'exchange_rate', 'tax_rate', 'tax_base', 'tax_original', 'tax_ves'] as $field) {
                if (!D::of($values[$field])->isEqualTo(D::of($source[$field]))) { throw $this->inconsistent(); }
            }
        } catch (\Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException | \JsonException | \UnexpectedValueException) {
            throw $this->inconsistent();
        }

        return ['date' => $reversal['date'], 'payment_date' => $parent->date_of_payment,
            'currency' => $receipt['received_currency'], 'received_tax' => $receipt['received_tax'],
            'evidence_hash' => ReconciliationHash::content([
                'payment' => $source['payment_id'], 'application' => $source['derived_payment_id'], 'tax' => $source['tax_id'],
                'operands' => $values, 'payment_reversed_at' => $parent->reversed_at, 'application_reversed_at' => $child->reversed_at,
                'reversal_date' => $reversal['date'], 'actor' => $parent->reversed_by, 'reason' => $parent->reversal_reason,
            ])];
    }

    private function reversalEvidence(array $source, bool $lock): array
    {
        DB::assertReadSnapshot();
        if ($lock) { DB::table('companies')->orderBy('id')->lockForUpdate()->first(); }
        $link = app(SabSourceReader::class)->reconciliationLink();
        $payment = $this->one('document_payments', 'id', (int) $source['payment_id'], $lock);
        $child = $this->one('document_payments', 'receipt_parent_id', (int) $source['payment_id'], $lock);
        $tax = $this->one('document_taxes', 'document_payment_id', (int) $source['payment_id'], $lock);
        $document = $this->one('documents', 'id', (int) $source['native_tax_document_id'], $lock);
        $taxId = app(CompanyContext::class)->company()->tax_id;
        if ($link['id'] !== $source['source_company_id'] ||
            !NativeDocumentAttribution::matched(NativeDocumentAttribution::observe('sales', $document, $taxId)) ||
            (string) $payment->document_id !== $source['native_principal_document_id'] ||
            (string) $child->id !== $source['derived_payment_id'] || (string) $child->document_id !== $source['native_tax_document_id'] ||
            (string) $tax->id !== $source['tax_id'] || (string) $tax->document_id !== $source['native_tax_document_id'] ||
            !$payment->reversed_at || !$child->reversed_at ||
            $source['mode'] === 'subsequent' && $document->state_type_id !== '11') {
            throw new ApiProblem('IGTF_NATIVE_REVERSAL_REQUIRED', 'Comprueba en SAB el reverso del cobro y su aplicación fiscal antes de reversar el asiento.', 409);
        }
        $latest = max($payment->reversed_at, $child->reversed_at);
        foreach ($source['change'] as $change) {
            $row = $this->one('document_change_disbursements', 'id', (int) $change['id'], $lock);
            if ((string) $row->document_payment_id !== $source['payment_id'] || !$row->reversed_at) {
                throw new ApiProblem('IGTF_NATIVE_REVERSAL_REQUIRED', 'SAB también debe conservar el reverso del vuelto asociado.', 409);
            }
            $latest = max($latest, $row->reversed_at);
        }
        return ['date' => substr($latest, 0, 10), 'payment' => $payment, 'child' => $child, 'tax' => $tax, 'document' => $document];
    }

    private function checkAmounts(array $receipt, array $target, object $tax, object $parent, object $child): array
    {
        try {
            $receiptCurrency = $receipt['received_currency'];
            $documentCurrency = $target['currency'];
            $rate = FinancialEffects::rate(D::represent(D::readRequired($parent, 'exchange_rate')));
            $percentage = D::of($tax->percentage);
            $principal = D::of($receipt['received_principal']);
            $values = json_decode($parent->calculation_snapshot ?? 'null', true, 64, JSON_THROW_ON_ERROR)['values'] ?? [];
            $base = isset($values['tax_base_exact']) ? D::readRequired($parent, 'tax_base_exact') : $principal;
            $taxCash = D::of($receipt['received_tax']);
            $taxOriginal = D::convert($taxCash, $receiptCurrency, $documentCurrency, $rate);
            $taxVes = D::convert($taxCash, $receiptCurrency, 'VES', $rate);
            $convert = fn($amount, $to) => D::represent(D::convert($amount, $receiptCurrency, $to, $rate));
            $convertedPrincipal = D::convert($principal, $receiptCurrency, $documentCurrency, $rate);
            if (!$percentage->isPositive() || $percentage->isGreaterThan(100) || !$base->isPositive() ||
                !$taxCash->isEqualTo(D::represent($base->multipliedBy($percentage)->dividedBy(100), 2)) ||
                !$convertedPrincipal->plus(D::readRequired($parent, 'payment_adjustment'))->isEqualTo(D::of($receipt['document_applied'])) ||
                !D::readRequired($child, 'exchange_rate')->isEqualTo($rate) ||
                !D::readRequired($child, 'original_amount')->isEqualTo($taxCash) ||
                !D::readRequired($child, 'tax_amount')->isZero() ||
                !$taxOriginal->plus(D::readRequired($child, 'payment_adjustment'))->isEqualTo(D::of($target['amount'])) ||
                !D::of($target['amount'])->isEqualTo(D::represent($taxOriginal, 2)) ||
                D::represent(D::readRequired($tax, 'base')) !== $convert($base, $documentCurrency) ||
                D::represent(D::readRequired($tax, 'base_ves')) !== $convert($base, 'VES') ||
                D::represent(D::readRequired($tax, 'amount')) !== D::represent($taxOriginal) ||
                D::represent(D::readRequired($tax, 'amount_ves')) !== D::represent($taxVes)) {
                throw $this->inconsistent();
            }
            return ['exchange_rate' => $rate, 'tax_rate' => D::fraction($percentage), 'tax_base' => D::fraction($base),
                'tax_original' => D::fraction($taxOriginal), 'tax_ves' => D::fraction($taxVes)];
        } catch (\Throwable $error) {
            if ($error instanceof ApiProblem) { throw $error; }
            throw $this->inconsistent();
        }
    }

    private function note(int $id, bool $igtf, bool $lock): array
    {
        $row = $this->one('notes', 'document_id', $id, $lock);
        if ($row->note_type !== 'debit' || !$row->affected_document_id ||
            ($row->note_debit_type_id === 'IGTF') !== $igtf) {
            throw $this->inconsistent();
        }
        return ['id' => (string) $row->id, 'invoice' => (int) $row->affected_document_id, 'reason' => $row->note_debit_type_id];
    }

    private function one(string $table, string $field, int $id, bool $lock): object
    {
        $query = DB::table($table)->where($field, $id)->orderBy('id')->limit(2);
        if ($lock) { $query->lockForUpdate(); }
        $rows = $query->get();
        if ($rows->count() !== 1) { throw $this->inconsistent(); }
        return $rows->first();
    }

    private function inconsistent(): ApiProblem
    {
        return new ApiProblem('IGTF_SOURCE_INCONSISTENT', 'Los importes, el vuelto o los vínculos fiscales del cobro de SAB requieren revisión.', 409);
    }
}
