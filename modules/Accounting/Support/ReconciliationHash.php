<?php

namespace Modules\Accounting\Support;

final class ReconciliationHash
{
    public static function content(mixed $value): string
    {
        return AuditHash::contentDigest(json_decode(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING));
    }

    public static function page(string $organization, string $company, string $run, int $page, array $records): string
    {
        return self::content(['format' => 'accounting.reconciliation-page.v1', 'organization_id' => $organization, 'company_id' => $company, 'run_id' => $run, 'page' => $page, 'records' => $records]);
    }

    public static function manifest(array $row): string
    {
        return self::content(['format' => 'accounting.reconciliation-manifest.v1', 'id' => $row['id'], 'organization_id' => $row['organization_id'], 'company_id' => $row['company_id'], 'sequence' => (int) $row['sequence'], 'source_company_id' => $row['source_company_id'], 'from' => $row['from_date'], 'to' => $row['to_date'], 'captured_at' => $row['captured_at'], 'created_by' => (int) $row['created_by'], 'created_by_name' => $row['created_by_name'], 'record_count' => (int) $row['record_count'], 'page_count' => (int) $row['page_count'], 'difference_count' => (int) $row['difference_count'], 'manifest' => json_decode($row['manifest'], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)]);
    }
}
