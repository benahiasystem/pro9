<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Attachment, Company, ImportJob, ReportArtifact, ReportJob};
use Modules\Accounting\Support\{ArchiveRecoveryReceipt, PrivateStorage, ReconciliationHash, TenantDB as DB};

final class RecoveryReadiness
{
    public function __construct(
        private CompanyContext $context,
        private NativeChangeStream $stream,
        private NativeChangeCheckpoint $checkpoint,
        private AuditIntegrityService $audit,
        private AttachmentStorage $attachments,
        private ReportExportService $reports,
        private ImportService $imports,
        private ArchiveRecoveryReceipt $references,
        private PrivateStorage $storage
    ) {
    }

    public function verify(string $hostname, string $mode, ?string $epoch, ?array $anchor, ?string $expectedControls): array
    {
        return $this->verifyControls($hostname, $mode, $expectedControls, fn() => $this->native(
            $mode, fn() => match ($mode) {
                'inactive' => $this->stream->verifyInactiveSnapshot(),
                'manual' => $this->stream->verifyRecoverySnapshot($epoch, $anchor),
                'scheduled' => $this->checkpoint->verifyRecovery($hostname, $epoch, $anchor),
            }
        ));
    }

    /** Read the same controls while the caller already holds the external checkpoint lock. */
    public function verifyWithScheduledCheckpoint(string $hostname, string $epoch, array $anchor, array $seed,
        ?string $expectedTransition, ?string $expectedBinding, string $expectedControls): array
    {
        return $this->verifyControls($hostname, 'scheduled', $expectedControls, fn() => $this->native(
            'scheduled', function () use ($epoch, $anchor, $seed, $expectedTransition, $expectedBinding) {
                $result = $this->stream->verifyRecoverySnapshot($epoch, $anchor, [$seed]);
                if (($result['profile_transition']['receipt_hash'] ?? null) !== $expectedTransition) {
                    throw new ApiProblem('NATIVE_STREAM_TRANSITION_MISMATCH', 'El recibo de tesorería difiere del registro externo de publicación.', 409);
                }
                if (($result['binding_receipt_sha256'] ?? null) !== $expectedBinding) {
                    throw new ApiProblem('NATIVE_STREAM_BINDING_RECEIPT', 'El recibo de recuperación difiere del diario externo.', 409);
                }
                return $result;
            }
        ));
    }

    private function verifyControls(string $hostname, string $mode, ?string $expectedControls, callable $verifyNative): array
    {
        return DB::readSnapshot(function () use ($hostname, $mode, $expectedControls, $verifyNative) {
            $native = $verifyNative();
            $state = $native['state'] === 'verified' ? 'checks_passed' : 'blocked';
            $triggers = collect(DB::select(<<<'SQL'
SELECT c.relname AS table_name, t.tgname AS trigger_name, t.tgenabled AS enabled,
       pg_get_triggerdef(t.oid) AS definition, pg_get_functiondef(t.tgfoid) AS function_definition
FROM pg_catalog.pg_trigger t
JOIN pg_catalog.pg_class c ON c.oid = t.tgrelid
WHERE c.relnamespace = 'public'::regnamespace AND NOT t.tgisinternal
  AND (left(c.relname, 11) = 'accounting_' OR left(t.tgname, 13) = 'acct_capture_')
ORDER BY c.relname COLLATE "C", t.tgname COLLATE "C"
SQL));
            $companies = [];
            foreach (Company::query()->lazyById(25) as $company) {
                $book = $this->context->run($company, fn() => $this->company($company));
                $companies[] = $book;
                if ($book['state'] === 'blocked' || ($book['state'] === 'review_required' && $state === 'checks_passed')) {
                    $state = $book['state'];
                }
            }
            $format = 'accounting.recovery-readiness.v1';
            $controls = ReconciliationHash::content(['format' => $format, 'hostname' => $hostname,
                'triggers' => $triggers->all(), 'companies' => array_map(fn(array $book) => [
                    'company_id' => $book['company_id'], 'organization_id' => $book['organization_id'], 'active' => $book['active'],
                    'journal' => $book['journal'], 'audit_head' => $book['audit']['head_hash'],
                    'audit_sequence' => $book['audit']['checked_to_sequence'], 'files' => $book['files']['references_sha256'],
                ], $companies), ...(!isset($native['profile_transition']) ? [] : [
                    'native_profile_transition' => $native['profile_transition']['receipt_hash'],
                ]), ...array_intersect_key($native, ['retention_opening_recovery' => true, 'purchase_payment_removal_recovery' => true])]);
            $matched = $expectedControls === null ? null : hash_equals($expectedControls, $controls);
            $bindingReviewable = $matched === true && ($native['code'] ?? null) === 'NATIVE_STREAM_BINDING'
                && ($native['binding_matches'] ?? null) === false
                && $companies !== []
                && collect($companies)->every(fn(array $book) => $book['state'] === 'ready');
            $bindingReview = $bindingReviewable ? [
                'format' => 'accounting.capture-binding-review.v1',
                'hostname' => $hostname, 'epoch' => $native['epoch'], 'mode' => $mode,
                'sequence' => $native['sequence'], 'stream_hash' => $native['stream_hash'],
                'pending_events' => $native['pending'], 'controls_sha256' => $controls,
                'transition_sha256' => $native['profile_transition']['receipt_hash'] ?? null,
                'previous_binding_receipt_sha256' => $native['binding_receipt_sha256'] ?? null,
                ...$native['binding_change'],
            ] : null;
            if ($matched === false) { $state = 'blocked'; }
            if ($matched === true && $state === 'checks_passed') { $state = 'ready'; }
            return ['format' => $format, 'hostname' => $hostname, 'checked_at' => now()->utc()->toIso8601String(),
                'state' => $state, 'controls_sha256' => $controls, 'external_controls_matched' => $matched,
                'capture_binding_reviewable' => $bindingReviewable,
                ...($bindingReview === null ? [] : ['capture_binding_review' => [
                    ...$bindingReview, 'review_sha256' => ReconciliationHash::content($bindingReview),
                ]]),
                'checked_triggers' => $triggers->count(), 'native' => $native, 'companies' => $companies];
        });
    }

    private function native(string $mode, callable $verify): array
    {
        try {
            $result = $verify();
            if (($result['binding_matches'] ?? true) === false) {
                return ['mode' => $mode, 'state' => 'blocked', 'code' => 'NATIVE_STREAM_BINDING', ...$result];
            }
            return ['mode' => $mode, 'state' => 'verified', ...($result ?? [])];
        } catch (ApiProblem $problem) {
            return ['mode' => $mode, 'state' => 'blocked', 'code' => $problem->errorCode];
        }
    }

    private function company(Company $company): array
    {
        $audit = $this->audit->verify();
        $journal = $this->journal();
        $checked = ['attachment' => 0, 'preview' => 0, 'report' => 0, 'report_artifact' => 0, 'import' => 0];
        $failures = [];
        $failureCount = 0;
        $references = hash_init('sha256');
        $record = function (string $kind, string $id, ?string $digest, ?string $code) use ($references, &$checked, &$failures, &$failureCount) {
            ++$checked[$kind];
            hash_update($references, ReconciliationHash::content([$kind, $id, $digest]));
            if ($code === null) { return; }
            ++$failureCount;
            if (count($failures) < 20) { $failures[] = ['kind' => $kind, 'id' => $id, 'code' => $code]; }
        };

        foreach (Attachment::query()->lazyById(25) as $file) {
            $result = $this->attachments->check($file)['state'];
            $record('attachment', $file->id, $file->sha256, $result === 'verified' ? null : $result);
            if ($file->preview_path !== null || $file->preview_sha256 !== null) {
                $result = $this->attachments->check($file, true)['state'];
                $record('preview', $file->id, $file->preview_sha256, $result === 'verified' ? null : $result);
            }
        }
        foreach (ReportJob::query()->where('status', 'ready')->lazyById(25) as $job) {
            $code = $this->fileProblem(function () use ($job) {
                foreach ($this->reports->read($job) as $line) {
                    // The generator verifies the footer and final digest on completion.
                }
            });
            $record('report', $job->id, $job->sha256, $code);
        }
        foreach (ReportArtifact::query()->lazyById(25) as $artifact) {
            $record('report_artifact', $artifact->id, $artifact->sha256, $this->artifactProblem($artifact));
        }
        foreach (ImportJob::query()->lazyById(25) as $job) {
            $record('import', $job->id, $job->data_hash, $this->fileProblem(fn() => $this->imports->rows($job)));
        }

        $state = match (true) {
            $failureCount > 0, $journal['invalid_entries'] > 0, $audit['state'] === 'failed' => 'blocked',
            $audit['state'] === 'legacy' => 'review_required',
            default => 'ready',
        };
        return ['company_id' => $company->id, 'organization_id' => $company->organization_id,
            'active' => $company->active, 'state' => $state, 'journal' => $journal,
            'audit' => array_intersect_key($audit, array_flip(['state', 'checked_events', 'legacy_events',
                'checked_to_sequence', 'head_hash', 'failure_count', 'failures'])),
            'files' => ['checked' => $checked, 'references_sha256' => hash_final($references),
                'failure_count' => $failureCount, 'failures' => $failures]];
    }

    private function fileProblem(callable $check): ?string
    {
        try {
            $check();
            return null;
        } catch (ApiProblem $problem) {
            return $problem->errorCode;
        } catch (\JsonException|\TypeError) {
            return 'INVALID_CONTENT';
        }
    }

    private function artifactProblem(ReportArtifact $artifact): ?string
    {
        $reference = $this->references->reference($artifact);
        $path = $reference === null ? null : $this->storage->archiveFile($artifact, $reference);
        if ($path === null || !is_file($path) || !is_readable($path)) { return 'REPORT_ARTIFACT_MISSING'; }
        if ($artifact->bytes < 1 || $artifact->bytes > 104857600 || filesize($path) !== $artifact->bytes) { return 'REPORT_ARTIFACT_CHANGED'; }
        $digest = @hash_file('sha256', $path);
        return is_string($digest) && hash_equals($artifact->sha256, $digest) ? null : 'REPORT_ARTIFACT_CHANGED';
    }

    private function journal(): array
    {
        $entries = DB::table('accounting_journal_entries as e')->where('e.organization_id', $this->context->organizationId())
            ->where('e.company_id', $this->context->id());
        $lines = DB::table('accounting_journal_lines')->where('organization_id', $this->context->organizationId())
            ->where('company_id', $this->context->id())->groupBy('journal_entry_id')
            ->selectRaw('journal_entry_id, COUNT(*) AS line_count, SUM(debit) AS debit, SUM(credit) AS credit,
                SUM(CASE WHEN debit < 0 OR credit < 0 OR (debit = 0) = (credit = 0) OR
                    debit <> ROUND(debit, 2) OR credit <> ROUND(credit, 2) THEN 1 ELSE 0 END) AS invalid_lines');
        $posted = (clone $entries)->whereNotNull('e.posted_at')->leftJoinSub($lines, 'l', 'l.journal_entry_id', '=', 'e.id');
        $row = $posted->selectRaw('COUNT(*) AS posted_entries, COALESCE(SUM(l.line_count), 0) AS posted_lines,
            COALESCE(SUM(l.debit), 0) AS debit, COALESCE(SUM(l.credit), 0) AS credit,
            COALESCE(SUM(CASE WHEN l.line_count IS NULL OR l.line_count < 2 OR l.invalid_lines > 0 OR l.debit <= 0 OR e.status <> ? OR
                l.debit <> e.total_debit OR l.credit <> e.total_credit OR l.debit <> l.credit THEN 1 ELSE 0 END), 0) AS invalid_entries', ['posted'])
            ->first();

        return ['posted_entries' => (int) $row->posted_entries, 'posted_lines' => (int) $row->posted_lines,
            'debit' => (string) $row->debit, 'credit' => (string) $row->credit,
            'invalid_entries' => (int) $row->invalid_entries + $entries->where('e.status', 'posted')->whereNull('e.posted_at')->count()];
    }
}
