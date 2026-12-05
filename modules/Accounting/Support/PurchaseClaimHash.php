<?php

namespace Modules\Accounting\Support;

/** Typed hashes of retained facts; no authority is inferred from a digest alone. */
final class PurchaseClaimHash
{
    public static function caseDigest(array $row): string
    {
        $facts = (object) ['format' => 'accounting.purchase-review-case.v1'];
        foreach (['id', 'organization_id', 'company_id', 'head_id', 'source_identity', 'book_tax_id', 'source_company_id', 'native_number', 'observation_hash', 'created_by_name', 'reason', 'created_at'] as $key) { $facts->{$key} = $row[$key] ?? null; }
        $facts->created_by = (int) $row['created_by'];
        $facts->observation = json_decode($row['observation'], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        return AuditHash::contentDigest($facts);
    }

    public static function eventDigest(array $row): string
    {
        $facts = (object) ['format' => 'accounting.purchase-accreditation-event.v1'];
        foreach (['id', 'organization_id', 'company_id', 'head_id', 'action', 'case_id', 'support_id', 'previous_id', 'previous_hash', 'replaces_id', 'reviewed_by_name', 'reason', 'created_at', 'updated_at'] as $key) { $facts->{$key} = $row[$key] ?? null; }
        foreach (['sequence', 'reviewed_by'] as $key) { $facts->{$key} = (int) $row[$key]; }
        foreach (['evidence', 'request_payload'] as $key) { $facts->{$key} = json_decode($row[$key], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); }
        return AuditHash::contentDigest($facts);
    }
}
