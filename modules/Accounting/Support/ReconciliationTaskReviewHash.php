<?php

namespace Modules\Accounting\Support;

final class ReconciliationTaskReviewHash
{
    public static function digest(array $row): string
    {
        $data = (object) ['format' => 'accounting.reconciliation-task-review.v1'];
        foreach (['id', 'organization_id', 'company_id', 'task_id', 'run_id', 'previous_review_id', 'action', 'classification', 'reason', 'reviewed_by_name', 'confirmation_run_id', 'previous_hash', 'created_at', 'updated_at'] as $key) { $data->{$key} = $row[$key] ?? null; }
        foreach (['version_before', 'version_after', 'review_after_sequence', 'reviewed_by'] as $key) { $data->{$key} = (int) $row[$key]; }
        foreach (['request_payload', 'evidence'] as $key) { $data->{$key} = json_decode($row[$key], false, 512, JSON_THROW_ON_ERROR); }
        return AuditHash::contentDigest($data);
    }
}
