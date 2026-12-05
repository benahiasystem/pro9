<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use App\Support\Exact\Decimal as D;
use App\Support\System\Rif;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution};
use Modules\Accounting\Models\{SourceDocument, ThirdParty};
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};

final class NativeRetentionSource
{
    private function invoiceId(SourceDocument $invoice): ?int
    {
        return $invoice->kind === 'sale_invoice' && SourceOrigin::isNative($invoice->origin) &&
            ($invoice->metadata['source_kind'] ?? null) === 'sales' &&
            preg_match('/^documents:([1-9][0-9]{0,9})$/D', $invoice->source_id ?? '', $match)
            ? (int) $match[1] : null;
    }

    public function candidates(SourceDocument $invoice): array
    {
        $id = $this->invoiceId($invoice);
        if (!$id) { return []; }
        return DB::readSnapshot(function () use ($invoice, $id) {
            app(SabSourceReader::class)->assertCurrent($invoice);
            return DB::table('document_received_retentions')->where('document_id', $id)
                ->whereIn('tax_kind', ['IVA', 'ISLR'])->orderByDesc('id')->limit(100)
                ->get(['id', 'tax_kind', 'voucher_number', 'voucher_date', 'application_status', 'currency_type_id',
                    'amount', 'applied_amount', 'calculation_snapshot'])->map(function ($row) {
                    $status = $row->application_status;
                    try {
                        $amount = D::represent(D::readRequired($row, 'amount'));
                        $applied = $status === 'applied' ? D::represent(D::readRequired($row, 'applied_amount')) : '0';
                    } catch (\Throwable) {
                        $status = 'unverifiable';
                        $amount = $applied = null;
                    }
                    return ['id' => (string) $row->id, 'kind' => $row->tax_kind, 'number' => $row->voucher_number,
                        'event_date' => $row->voucher_date, 'status' => $status,
                        'currency' => $row->currency_type_id, 'amount' => $amount, 'applied_original' => $applied];
                })->all();
        });
    }

    public function matchingActive(SourceDocument $invoice, string $tax): bool
    {
        $id = $this->invoiceId($invoice);
        return $id !== null && DB::table('document_received_retentions')->where('document_id', $id)
            ->where('tax_kind', $tax)->whereIn('application_status', ['applied', 'pending_validation'])->exists();
    }

    public function effective(SourceDocument $invoice, string $id): array
    {
        $nativeInvoice = $this->invoiceId($invoice);
        $row = $nativeInvoice ? DB::table('document_received_retentions')->where('document_id', $nativeInvoice)
            ->where('id', $id)->lockForUpdate()->first() : null;
        if (!$row || $row->application_status !== 'applied' || $row->reversed_at) {
            throw new ApiProblem('RETENTION_NATIVE_NOT_APPLIED', 'Selecciona un comprobante aplicado y vigente en SAB para esta factura.', 409);
        }
        $party = ThirdParty::findOrFail($invoice->third_party_id);
        $agent = Rif::normalize((string) $row->agent_number);
        $customerId = DB::table('documents')->where('id', $nativeInvoice)->value('customer_id');
        if (!$agent || $agent !== Rif::normalize((string) $party->tax_id) ||
            $customerId && (int) $row->agent_id !== (int) $customerId ||
            !in_array($row->tax_kind, ['IVA', 'ISLR'], true) || !in_array($row->currency_type_id, ['VES', 'USD'], true)) {
            throw new ApiProblem('RETENTION_NATIVE_UNVERIFIABLE', 'La identidad fiscal, impuesto o moneda del comprobante debe revisarse en SAB.', 409);
        }
        return $this->voucher($row, $agent, $invoice->fiscal_control, $invoice->source_instance_id, $invoice->source_company_id);
    }

    /** A current-state observation in the same transaction as the cut. */
    public function observe(object $row, object $invoice, string $sourceCompanyId): array
    {
        DB::assertReadSnapshot();
        $owner = NativeDocumentAttribution::observe('sales', $invoice, app(CompanyContext::class)->company()->tax_id);
        if ((string) $invoice->id !== (string) $row->document_id || !NativeDocumentAttribution::matched($owner)) {
            throw new ApiProblem('RETENTION_SOURCE_UNAVAILABLE', 'El comprobante no pertenece a una factura acreditada para este libro.', 409);
        }
        $state = $row->application_status;
        $voucher = null;
        $reversedAmount = null;
        try {
            $customer = json_decode($invoice->customer ?? '{}', true, 64, JSON_THROW_ON_ERROR);
            $agent = NativeDocumentAttribution::canonicalTaxId($row->agent_number);
            if (!$agent || $agent !== NativeDocumentAttribution::canonicalTaxId($customer['number'] ?? null) ||
                !empty($invoice->customer_id) && (int) $row->agent_id !== (int) $invoice->customer_id ||
                !in_array($row->tax_kind, ['IVA', 'ISLR'], true) ||
                !in_array($row->currency_type_id, ['VES', 'USD'], true) ||
                !in_array($invoice->currency_type_id, ['VES', 'USD'], true) ||
                !in_array($state, ['pending_validation', 'invalid', 'applied', 'reversed'], true) ||
                ($state === 'reversed') !== !empty($row->reversed_at)) {
                throw new \UnexpectedValueException();
            }
            $candidate = $this->voucher($row, $agent, $invoice->control_number ?? null, SourceOrigin::INSTANCE, $sourceCompanyId);
            $applied = D::of($row->applied_amount);
            if (!$candidate['number'] || !D::of($candidate['exact']['amount'])->isPositive() ||
                ($state === 'applied' ? !$applied->isPositive() || !D::of($candidate['exact']['applied_amount'])->isPositive() : !$applied->isZero())) {
                throw new \UnexpectedValueException();
            }
            if ($state === 'reversed') {
                $reversedAmount = $this->reversedAmount($row, $candidate['exact']['applied_amount']);
            }
            if ($state !== 'applied') { $candidate['exact']['applied_amount'] = D::fraction(0); }
            $voucher = $candidate;
        } catch (\UnexpectedValueException|\JsonException|ApiProblem) {
            // Keep the current state visible, with financial operands unknown.
        }

        return ['status' => $state, 'voucher' => $voucher, 'invoice_currency' => $invoice->currency_type_id,
            'reversed_at' => $row->reversed_at ?? null,
            'reversal_requested' => !empty($row->reversal_key) && empty($row->reversed_at),
            ...($reversedAmount === null ? [] : ['reversed_applied_original' => $reversedAmount])];
    }

    private function reversedAmount(object $row, array $exact): ?array
    {
        $context = json_decode($row->fiscal_context ?? '[]', true, 64, JSON_THROW_ON_ERROR);
        $saved = $context['reversal']['applied_amount'] ?? null;
        if (!is_string($saved) && !is_int($saved)) { return null; }
        try { $amount = D::of($saved); }
        catch (\Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) { return null; }
        if (!$amount->isPositive()) { return null; }
        $operand = D::of($exact);
        if ($operand->isZero()) { return D::fraction($amount); }
        return $amount->isEqualTo(D::of(D::represent($operand))) ? $exact : null;
    }

    private function voucher(object $row, string $agent, ?string $control, string $instance, string $sourceCompanyId): array
    {
        try {
            $context = json_decode($row->fiscal_context ?? '[]', true, 64, JSON_THROW_ON_ERROR);
            $fiscal = array_intersect_key($context ?? [], array_flip(['issuer', 'buyer', 'proposal', 'operation', 'concept', 'invoice_control', 'invoice_number']));
            if (!empty($fiscal['invoice_control']) && $fiscal['invoice_control'] !== $control) {
                throw new \UnexpectedValueException('La referencia fiscal no coincide.');
            }
            $exact = [];
            foreach (['base', 'percentage', 'amount', 'applied_amount', 'subtrahend', 'taxable_base'] as $field) {
                $exact[$field] = D::fraction(D::readRequired($row, $field));
            }
        } catch (\Throwable) {
            throw new ApiProblem('RETENTION_NATIVE_UNVERIFIABLE', 'SAB no conserva todos los importes verificables del comprobante.', 409);
        }

        return ['kind' => $row->tax_kind, 'number' => trim((string) $row->voucher_number),
            'event_date' => substr((string) $row->voucher_date, 0, 10), 'currency' => $row->currency_type_id,
            'exchange_rate' => FinancialEffects::rate((string) $row->exchange_rate), 'exact' => $exact,
            'concept' => $row->concept_id, 'native' => ['id' => (string) $row->id, 'invoice_id' => (string) $row->document_id,
                'source_instance_id' => $instance, 'source_company_id' => $sourceCompanyId,
                'agent_rif' => Rif::normalize($agent), 'agent_id' => $row->agent_id ? (string) $row->agent_id : null,
                'fiscal_context_sha256' => ReconciliationHash::content($fiscal),
                'support_reference_sha256' => empty($row->attachment) ? null : hash('sha256', $row->attachment)]];
    }

    public function reversalDate(SourceDocument $invoice, string $id): ?string
    {
        $nativeInvoice = $this->invoiceId($invoice);
        if (!$nativeInvoice) { return null; }
        $value = DB::table('document_received_retentions')->where('document_id', $nativeInvoice)
            ->where('id', $id)->where('application_status', 'reversed')->value('reversed_at');
        return $value ? substr($value, 0, 10) : null;
    }
}
