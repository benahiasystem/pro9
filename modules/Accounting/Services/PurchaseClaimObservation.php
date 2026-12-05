<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution};
use Modules\Accounting\Support\{TenantDB as DB, NativeSourceTenant, ReconciliationHash as H};

/** Explicit purchase review scope, excluding independent receipts/payments. */
final class PurchaseClaimObservation
{
    public const FORMAT = 'accounting.purchase-review-observation.v1';
    public const MAX_LINES = 1000;
    public const MAX_BYTES = 512 * 1024;
    private const HEADER = ['external_id', 'establishment_id', 'fiscal_environment', 'supplier_id', 'date_of_due', 'payment_condition_id', 'related_invoice_number', 'related_invoice_series', 'deleted_at'];
    private const TOTALS = ['total_prepayment', 'total_charge', 'total_discount', 'total_exportation', 'total_free', 'total_taxed', 'total_unaffected', 'total_exonerated', 'total_base_other_taxes', 'total_other_taxes', 'total_payable', 'settlement_adjustment'];
    private const LINE_AMOUNTS = ['quantity', 'unit_value', 'unit_price', 'total_base_igv', 'percentage_igv', 'total_igv', 'total_base_other_taxes', 'percentage_other_taxes', 'total_other_taxes', 'total_taxes', 'total_value', 'total_charge', 'total_discount', 'total', 'cost'];

    private function value(object $row, string $key): mixed
    {
        if (!property_exists($row, $key)) { return ['recorded' => false]; }
        $value = $row->{$key};
        if ($value !== null && !is_string($value) && !is_int($value) || is_string($value) && strlen($value) > 65536) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'El origen no conserva un campo acotado verificable.', 409); }
        return ['recorded' => true, 'value' => $value === null ? null : (string) $value];
    }

    private function amount(object $row, string $key): mixed
    {
        if (!property_exists($row, $key)) { return ['recorded' => false]; }
        if ($row->{$key} === null) { return ['recorded' => true, 'value' => null]; }
        try { return ['recorded' => true, 'value' => D::fraction(D::readRequired($row, $key))]; }
        catch (\Throwable) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'Un importe del origen no conserva evidencia decimal exacta.', 409); }
    }

    private function jsonEvidence(object $row, string $key, array $visible = []): mixed
    {
        if (!property_exists($row, $key)) { return ['recorded' => false]; }
        $raw = $row->{$key}; if ($raw === null) { return ['recorded' => true, 'sha256' => null, 'identity' => null]; }
        if (!is_string($raw) || strlen($raw) > 256 * 1024) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'La evidencia JSON del origen excede el alcance de la revisión.', 413); }
        try { $json = json_decode($raw, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
        catch (\Throwable) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'La evidencia JSON del origen no puede verificarse.', 409); }
        if ($visible && !$json instanceof \stdClass) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'El origen no conserva una identidad estructurada para esta revisión.', 409); }
        $identity = [];
        foreach ($visible as $field) {
            $value = $json instanceof \stdClass ? ($json->{$field} ?? null) : null;
            if ($value !== null && !is_string($value) && !is_int($value) || is_string($value) && mb_strlen($value) > 1000) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'La identidad conservada requiere revisión fuera de este alcance.', 409); }
            $identity[$field] = $value === null ? null : (string) $value;
        }
        // Never copy arbitrary item/supplier JSON or credentials into a case.
        return ['recorded' => true, 'sha256' => hash('sha256', $raw), 'identity' => $identity ?: null];
    }

    public function capture(int $id, bool $lock = false): array
    {
        DB::assertReadSnapshot();
        if ($id < 1) { throw new ApiProblem('SOURCE_NOT_FOUND', 'La compra no está disponible.', 404); }
        $context = app(CompanyContext::class); $tax = NativeDocumentAttribution::canonicalTaxId($context->company()->tax_id);
        if (!$tax) { throw new ApiProblem('PURCHASE_CLAIM_BOOK', 'El libro no conserva un RIF válido para acreditar la compra.', 409); }
        if ($lock) {
            // A consistent view established before waiting for the global
            // head must not authorize a binding that has since changed.
            $sourceId = $context->company()->settings['source_company_id'] ?? null;
            $source = (is_int($sourceId) || is_string($sourceId)) && preg_match('/^[1-9][0-9]*$/D', (string) $sourceId)
                ? DB::table('companies')->where('id', $sourceId)->lockForUpdate()->first() : null;
            if (!$source || NativeDocumentAttribution::canonicalTaxId($source->number) !== $tax) { throw new ApiProblem('SAB_BOOK_NOT_LINKED', 'Este libro no conserva un vínculo actual con la empresa de SAB.', 409); }
            $binding = ['id' => (string) $source->id, 'name' => $source->name, 'tax_id' => $source->number];
        } else { $binding = app(SabSourceReader::class)->reconciliationLink(); }
        $row = DB::table('purchases')->where('id', $id)->when($lock, fn($q) => $q->lockForUpdate())->first();
        if (!$row) { throw new ApiProblem('SOURCE_NOT_FOUND', 'La compra no está disponible.', 404); }
        if (!is_string($row->external_id ?? null) || !Str::isUuid($row->external_id)) { throw new ApiProblem('PURCHASE_CLAIM_SOURCE', 'La compra no conserva la identidad nativa esperada para esta revisión.', 409); }
        $projection = app(SabSourceReader::class)->reconciliationSnapshot('purchases', $row);
        // Parent timestamps can change on unrelated activity. They and their
        // commercial digest do not belong to this review's declared scope.
        unset($projection['hash'], $projection['source_updated_at'], $projection['observation']);
        $header = []; foreach (self::HEADER as $key) { $header[$key] = $this->value($row, $key); }
        foreach (self::TOTALS as $key) { $header[$key] = $this->amount($row, $key); }
        foreach (['supplier' => ['name', 'number', 'identity_document_type_id'], 'calculation_snapshot' => []] as $key => $fields) { $header[$key] = $this->jsonEvidence($row, $key, $fields); }
        $lines = [];
        foreach (['purchase_items', 'purchase_supplies'] as $table) {
            if (!\Illuminate\Support\Facades\Schema::connection('tenant')->hasTable($table)) { throw new ApiProblem('PURCHASE_CLAIM_SCHEMA', 'Falta una tabla de partidas necesaria para revisar la compra completa dentro del alcance declarado.', 409); }
            $rows = DB::table($table)->where('purchase_id', $id)->orderBy('id')->limit(self::MAX_LINES + 1)->when($lock, fn($q) => $q->lockForUpdate())->get();
            if ($rows->count() > self::MAX_LINES || count($lines) + $rows->count() > self::MAX_LINES) { throw new ApiProblem('PURCHASE_CLAIM_SCOPE', 'La revisión supera mil partidas; no se conserva una observación truncada.', 413); }
            foreach ($rows as $line) {
                $fields = []; foreach (['id', 'purchase_id', 'item_id', 'supply_id', 'warehouse_id', 'affectation_igv_type_id', 'price_type_id', 'date_of_due', 'lot_code', 'item_lot_group_id'] as $key) { $fields[$key] = $this->value($line, $key); }
                foreach (self::LINE_AMOUNTS as $key) { $fields[$key] = $this->amount($line, $key); }
                foreach (['item' => ['id', 'internal_id', 'description', 'unit_type_id'], 'calculation_snapshot' => [], 'attributes' => [], 'discounts' => [], 'charges' => []] as $key => $visible) { $fields[$key] = $this->jsonEvidence($line, $key, $visible); }
                $lines[] = ['table' => $table, 'fields' => $fields];
            }
        }
        $facts = ['format' => self::FORMAT, 'tenant_identity' => NativeSourceTenant::evidenceIdentity(), 'book' => ['organization_id' => $context->organizationId(), 'company_id' => $context->id(), 'tax_id' => $tax],
            'source_binding' => $binding, 'native_identity' => 'purchases:' . $id, 'native_external_id' => $row->external_id, 'projection' => $projection, 'header_fields' => $header, 'lines' => $lines,
            'scope' => ['header_contract' => 'pro9-source-projection-without-read-timestamp-plus-listed-native-fields-v1', 'line_contract' => 'listed-purchase-items-and-supplies-fields-v1', 'json_payloads' => 'raw-content-hash-with-bounded-identity-only', 'payments_included' => false, 'native_buyer_recorded' => false, 'proof_kind' => 'observation_for_human_review_not_ownership_proof']];
        if (strlen(json_encode($facts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_BYTES) { throw new ApiProblem('PURCHASE_CLAIM_SCOPE', 'La evidencia supera 512 KiB; no se conserva una revisión parcial.', 413); }
        return ['facts' => $facts, 'hash' => H::content($facts)];
    }
}
