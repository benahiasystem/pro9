<?php

namespace Modules\Accounting\Support;

/** Versioned projection. Newly added database columns are never exported implicitly. */
final class CompanyExitSchema
{
    public const SCOPE = [
        'purpose' => 'company_portability',
        'private_files' => 'verified attachments, their previews, retained report snapshots and generated reports',
        'import_history' => 'validation and applied unit records; source upload bodies are excluded',
        'historical_hashes' => 'original SAB hashes can reference evidence omitted from this projection',
        'outside_scope' => ['credentials, memberships and session state', 'tenant-wide capture and purchase claim heads',
            'transport payloads and operational buffers', 'reconciliation page bodies and other internal workflow evidence'],
    ];

    public const TABLES = [
        'establishments' => ['name code address active', ''],
        'fiscal_years' => ['year status closing_entry_id opening_entry_id version result_entry_id', ''],
        'periods' => ['fiscal_year_id year month status version close_snapshot', 'close_snapshot'],
        'accounts' => ['code name parent_id kind nature posting active requires_party auxiliary report_group version', ''],
        'third_parties' => ['tax_id name kind email phone address active version', ''],
        'cost_centers' => ['code name active', ''],
        'exchange_rates' => ['currency effective_date value source reason version created_by', ''],
        'rule_sets' => ['code name tax scenario rate_percent published_on effective_from effective_until source_reference source_url status version notes approved_by approved_at conditions', 'conditions'],
        'tax_profiles' => ['profile effective_from effective_until details source_reference approved_by version', 'details'],
        'account_mappings' => ['key account_id', ''],
        'source_documents' => ['origin source_instance_id source_company_id source_id kind number fiscal_control issue_date fiscal_date due_date third_party_id related_document_id currency exchange_rate exchange_source exchange_date amounts fiscal_amounts tax_components status source_revision version issues created_by validated_by validated_at validated_version received_on natural_key exclusion_reason rate_evidence_reference hint_source_purchase_id', 'amounts fiscal_amounts tax_components issues'],
        'source_versions' => ['source_document_id revision snapshot hash integrity_version integrity_hash recorded_by recorded_by_name origin_kind disposition document_version document_snapshot', 'snapshot document_snapshot'],
        'journal_sequences' => ['year series last_number', ''],
        'journal_entries' => ['period_id accounting_date concept entry_type status reference version created_by approved_by approved_at approved_version approval_reason posted_at posted_by source_document_id source_revision effect_type reversal_of reason rule_snapshot metadata total_debit total_credit', 'rule_snapshot metadata'],
        'journal_lines' => ['journal_entry_id account_id third_party_id cost_center_id position description document_reference debit credit original_currency original_amount exchange_rate', ''],
        'entry_reviews' => ['journal_entry_id user_id entry_version action comment', ''],
        'opening_batches' => ['journal_entry_id cutoff_date active_key data_hash status version', ''],
        'open_items' => ['third_party_id account_id source_document_id opening_entry_id side nature reference evidence_reference issue_date due_date currency original_amount book_amount remaining_original remaining_book status is_opening version origin_entry_id', ''],
        'settlements' => ['journal_entry_id reference_hash active_key data_hash status version igtf_parent_id igtf_derived_id native_refund_id ordinary_change_payment_id', ''],
        'settlement_allocations' => ['open_item_id journal_entry_id original_amount book_amount settlement_amount exchange_difference settlement_date reversal_entry_id', ''],
        'fiscal_records' => ['source_document_id kind event_date fiscal_period profile amounts_ves tax_components version status rule_snapshot notes', 'amounts_ves tax_components rule_snapshot'],
        'retentions' => ['source_document_id third_party_id kind direction number event_date base_amount rate_percent amount currency exchange_rate status notes reversal_of', ''],
        'obligations' => ['name kind due_date source_reference status amount notes account_id journal_entry_id version reconciliation_reason reconciled_by reconciled_at', ''],
        'period_reviews' => ['period_id user_id action reason snapshot', 'snapshot'],
        'year_closings' => ['fiscal_year_id active_key result_account_id version status prepared_by posted_by withdrawn_by reopening_prepared_by reopened_by reason withdrawal_reason reopening_reason attestations exceptions basis basis_hash proposal entries posted_snapshot reopening_entries reopened_snapshot posted_at reopened_at', 'attestations exceptions basis proposal entries posted_snapshot reopening_entries reopened_snapshot'],
        'attachments' => ['resource_type resource_id original_name mime size sha256 scan_status uploaded_by title reason supersedes_id uploaded_by_name resource_version after_posting scan_engine scan_database scanned_at preview_sha256', ''],
        'import_jobs' => ['user_id kind file_hash status result version data_hash', 'result'],
        'import_units' => ['import_job_id reference reference_hash content_hash position status rows summary', 'rows summary'],
        'import_receipts' => ['import_job_id reference reference_hash content_hash kind resource accepted_by', 'resource'],
        'report_jobs' => ['user_id kind format filters status sha256 row_count schema_version', 'filters'],
        'report_artifacts' => ['report_job_id format sha256 bytes renderer_revision created_by', ''],
        'audit_heads' => ['last_sequence last_hash', ''],
        'audit_events' => ['sequence user_id action resource_type resource_id payload previous_hash hash hash_version actor_name', 'payload'],
        'incidents' => ['kind resource_type resource_id title status resolution resolved_by version resolved_at', ''],
        'source_resolutions' => ['incident_id source_document_id source_version_id action reason base_revision reviewed_by reviewed_by_name integrity_hash', ''],
        'purchase_claim_cases' => ['head_id source_identity book_tax_id source_company_id native_number observation_hash integrity_hash version created_by created_by_name reason', ''],
        'purchase_claim_events' => ['head_id sequence action case_id support_id previous_id previous_hash replaces_id reviewed_by reviewed_by_name reason integrity_hash', ''],
        'reconciliation_runs' => ['source_company_id from_date to_date sequence captured_at created_by created_by_name record_count page_count difference_count manifest_hash', ''],
        'reconciliation_pages' => ['run_id page_number record_count content_hash', ''],
        'reconciliation_tasks' => ['run_id source_identity page_number evidence_hash title status version reason reviewed_by reviewed_by_name reviewed_at confirmation_run_id', ''],
        'reconciliation_task_reviews' => ['task_id run_id previous_review_id version_before version_after review_after_sequence action classification reason reviewed_by reviewed_by_name confirmation_run_id previous_hash integrity_hash', ''],
        'payment_match_heads' => ['purpose endpoint_key version head_event_id head_hash reserved', 'reserved'],
        'payment_match_events' => ['book_sequence purpose action source_identity ledger_identity currency direction source_version_before source_version_after ledger_version_before ledger_version_after released_link_id source_previous_id ledger_previous_id source_previous_hash ledger_previous_hash amount source_hash ledger_hash reason date_difference_reason reviewed_by reviewed_by_name integrity_hash native_document_identity book_source_document_id', 'amount'],
    ];

    public static function project(string $table, array $row): array
    {
        $fields = self::TABLES[$table][1];
        foreach ($fields === '' ? [] : explode(' ', $fields) as $key) {
            if ($row[$key] !== null) {
                $decoded = json_decode($row[$key], false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                $row[$key] = AuditPayload::redact($decoded);
            }
        }
        return $row;
    }
}
