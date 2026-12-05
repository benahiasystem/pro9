<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution};
use Modules\Accounting\Models\PurchaseClaimHead;
use Modules\Accounting\Support\{TenantDB as DB, NativeChangeContract, NativeSourceTenant, PurchaseClaimHash as PH, ReconciliationHash as H};

/** Internal tenant-wide chain. Its foreign payloads must never become an API resource. */
final class PurchaseClaimLedger
{
    public const MAX_EVENTS = 1000;
    public const MAX_CHAIN_BYTES = 20 * 1024 * 1024;
    public const NATIVE_REVISION_FORMAT = 'accounting.purchase-header-at-decision.v1';

    public function invalid(): ApiProblem
    {
        return new ApiProblem('PURCHASE_CLAIM_INTEGRITY', 'La revisión conservada no coincide con su historial. Revisa su recuperación; no se reasignó la compra.', 409);
    }

    private function json(array $row, string $key): array
    {
        try { $value = json_decode($row[$key], true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING); if (!is_array($value)) { throw new \RuntimeException(); } return $value; }
        catch (\Throwable) { throw $this->invalid(); }
    }

    public function verifyCase(array $row): array
    {
        try {
            $observation = $this->json($row, 'observation');
            if (!is_string($row['integrity_hash'] ?? null) || !hash_equals($row['integrity_hash'], PH::caseDigest($row)) || !hash_equals((string) ($row['observation_hash'] ?? ''), H::content($observation)) ||
                ($observation['format'] ?? '') !== PurchaseClaimObservation::FORMAT || ($observation['native_identity'] ?? '') !== $row['source_identity'] ||
                ($observation['book']['organization_id'] ?? '') !== $row['organization_id'] || ($observation['book']['company_id'] ?? '') !== $row['company_id'] || ($observation['book']['tax_id'] ?? '') !== $row['book_tax_id'] ||
                NativeDocumentAttribution::canonicalTaxId($row['book_tax_id']) !== $row['book_tax_id'] || ($observation['source_binding']['id'] ?? '') !== $row['source_company_id'] ||
                ($observation['scope']['native_buyer_recorded'] ?? null) !== false || ($observation['scope']['payments_included'] ?? null) !== false ||
                !NativeDocumentAttribution::verifiedShape($observation['projection']['source_attribution'] ?? null) || ($observation['projection']['source_attribution']['native']['state'] ?? '') !== 'not_recorded' || ($observation['projection']['source_attribution']['assessment']['book_tax_id'] ?? '') !== $row['book_tax_id'] || (int) ($row['version'] ?? 0) < 1) { throw new \RuntimeException(); }
            return $observation;
        } catch (\Throwable) { throw $this->invalid(); }
    }

    private function verifyNativeRevision(array $evidence, array $observation, string $action): void
    {
        // Historical events predate this field. A revocation refers to the
        // original accreditation and requires no further native observation.
        if (!array_key_exists('native_revision_observation', $evidence)) { return; }
        $proof = $evidence['native_revision_observation'];
        if ($action !== 'accredit' || !is_array($proof) || ($proof['format'] ?? null) !== self::NATIVE_REVISION_FORMAT) {
            throw $this->invalid();
        }
        $status = $proof['state'] ?? null;
        if (in_array($status, ['capture_inactive', 'unverified'], true) && count($proof) === 2) { return; }
        if (!in_array($status, ['matched', 'without_revision'], true) ||
            !is_string($proof['native_id'] ?? null) || !preg_match('/^[1-9][0-9]*$/D', $proof['native_id']) ||
            'purchases:' . $proof['native_id'] !== ($observation['native_identity'] ?? null) ||
            !is_string($proof['native_external_id'] ?? null) || $proof['native_external_id'] !== ($observation['native_external_id'] ?? null) ||
            !is_string($proof['tenant_identity'] ?? null) || $proof['tenant_identity'] !== ($observation['tenant_identity'] ?? null) ||
            !is_string($proof['epoch'] ?? null) || !Str::isUuid($proof['epoch'])) {
            throw $this->invalid();
        }
        $hashes = $status === 'matched' ? ['contract_hash', 'image_hash', 'event_hash'] : ['contract_hash', 'image_hash'];
        foreach ($hashes as $field) {
            if (!is_string($proof[$field] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $proof[$field])) { throw $this->invalid(); }
        }
        if ($status === 'without_revision' && count($proof) === 9 && ($proof['revision'] ?? null) === '0') { return; }
        if ($status === 'matched' && count($proof) === 11 &&
            is_string($proof['revision'] ?? null) && preg_match('/^[1-9][0-9]{0,19}$/D', $proof['revision']) &&
            is_string($proof['event_id'] ?? null) && Str::isUuid($proof['event_id'])) { return; }
        throw $this->invalid();
    }

    /** Serialize access before locking the native purchase, after the book lock. */
    public function lockHead(int $nativeId): PurchaseClaimHead
    {
        DB::assertReadSnapshot();
        if ($nativeId < 1) { throw new ApiProblem('SOURCE_NOT_FOUND', 'La compra no está disponible.', 404); }
        $identity = 'purchases:' . $nativeId;
        $now = now('America/Caracas')->toDateTimeString();
        DB::table('accounting_purchase_claim_heads')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'source_identity' => $identity,
            'tenant_identity' => NativeSourceTenant::evidenceIdentity(),
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        return PurchaseClaimHead::where('source_identity', $identity)->lockForUpdate()->firstOrFail();
    }

    public function state(int $nativeId, bool $lock = false, bool $historicalRevocation = false): array
    {
        DB::assertReadSnapshot();
        if ($nativeId < 1) { throw new ApiProblem('SOURCE_NOT_FOUND', 'La compra no está disponible.', 404); }
        $identity = 'purchases:' . $nativeId;
        $head = $lock ? $this->lockHead($nativeId) : PurchaseClaimHead::where('source_identity', $identity)->first();
        if (!$head) { return ['model' => null, 'version' => 1, 'events' => [], 'active' => null, 'latest' => null, 'payload_bytes' => 0]; }
        if ($lock && !$historicalRevocation && !hash_equals($head->tenant_identity, NativeSourceTenant::evidenceIdentity())) { throw new ApiProblem('PURCHASE_CLAIM_TENANT', 'La revisión pertenece a otra vinculación del tenant. Revisa su recuperación antes de continuar.', 409); }
        // Intentionally raw, tenant-local reads: OwnedModel would hide a prior
        // book's prefix and break exclusivity after transfer. Never change the
        // CompanyContext to gain access to that book.
        $metadata = DB::table('accounting_purchase_claim_events')->where('head_id', $head->id)->orderBy('sequence')->selectRaw('id, OCTET_LENGTH(CAST(evidence AS text)) + OCTET_LENGTH(CAST(request_payload AS text)) AS payload_bytes')->limit(self::MAX_EVENTS + 1)->when($lock, fn($q) => $q->lockForUpdate())->get();
        if ($metadata->count() > self::MAX_EVENTS || $metadata->sum('payload_bytes') > self::MAX_CHAIN_BYTES) { throw new ApiProblem('PURCHASE_CLAIM_HISTORY_SCOPE', 'El historial supera el alcance verificable de esta lectura. No se devuelve una revisión parcial.', 413); }
        $rows = DB::table('accounting_purchase_claim_events')->where('head_id', $head->id)->orderBy('sequence')->limit(self::MAX_EVENTS + 1)->when($lock, fn($q) => $q->lockForUpdate())->get();
        if ($rows->count() !== $metadata->count()) { throw $this->invalid(); }
        $previous = null; $active = null; $events = [];
        foreach ($rows as $record) {
            $row = (array) $record; $evidence = $this->json($row, 'evidence'); $input = $this->json($row, 'request_payload');
            // Historical verification is self-contained. Missing/replaced
            // current bytes must block fresh use, never prevent revocation.
            $case = $evidence['case_snapshot'] ?? null; $support = $evidence['support'] ?? null;
            if (!is_array($case) || !is_array($support)) { throw $this->invalid(); } $observation = $this->verifyCase($case);
            $caseId = $case['id']; $supportId = $support['id'] ?? null;
            if (!hash_equals((string) $row['integrity_hash'], PH::eventDigest($row)) || (int) $row['sequence'] !== count($events) + 1 || $row['previous_id'] !== ($previous['id'] ?? null) || $row['previous_hash'] !== ($previous['integrity_hash'] ?? null) ||
                !in_array($row['action'], ['accredit', 'revoke'], true) || $row['head_id'] !== $head->id || $case['head_id'] !== $head->id || $case['source_identity'] !== $identity ||
                $row['organization_id'] !== $case['organization_id'] || $row['company_id'] !== $case['company_id'] || ($observation['tenant_identity'] ?? '') !== $head->tenant_identity ||
                ($evidence['kind'] ?? '') !== 'reviewed_claim' || ($evidence['native_buyer_recorded'] ?? null) !== false || ($evidence['no_financial_posting'] ?? null) !== true ||
                ($evidence['case_hash'] ?? '') !== $case['integrity_hash'] || ($evidence['observation_hash'] ?? '') !== $case['observation_hash'] || !is_int($evidence['case_version'] ?? null) || $evidence['case_version'] < 1 || $evidence['case_version'] !== (int) $case['version'] ||
                !Str::isUuid($supportId ?? '') || ($support['organization_id'] ?? '') !== $row['organization_id'] || ($support['company_id'] ?? '') !== $row['company_id'] || ($support['resource_type'] ?? '') !== 'purchase_claim_case' || ($support['resource_id'] ?? '') !== $caseId || ($support['scan_status'] ?? '') !== 'verified' ||
                !preg_match('/^[a-f0-9]{64}$/D', $support['sha256'] ?? '') || !is_int($support['resource_version'] ?? null) || $support['resource_version'] < 1 || $support['resource_version'] > $evidence['case_version'] ||
                ($evidence['operation']['action'] ?? '') !== 'purchase.claim.' . $row['action'] || ($evidence['operation']['user_id'] ?? null) !== (int) $row['reviewed_by'] || !preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D', $evidence['operation']['key'] ?? '') ||
                ($input['action'] ?? '') !== $row['action'] || ($input['case_id'] ?? '') !== $caseId || ($input['support_id'] ?? '') !== $supportId || ($input['reason'] ?? '') !== $row['reason'] || ($input['consent'] ?? null) !== true || ($input['version'] ?? null) !== (int) $row['sequence'] || ($input['case_version'] ?? null) !== $evidence['case_version'] || ($input['observation_hash'] ?? '') !== $case['observation_hash'] || ($input['replaces_id'] ?? null) !== $row['replaces_id'] ||
                mb_strlen($row['reason']) < 10 || mb_strlen($row['reason']) > 2000) { throw $this->invalid(); }
            $this->verifyNativeRevision($evidence, $observation, $row['action']);
            $row['evidence'] = $evidence; $row['request_payload'] = $input;
            if ($row['action'] === 'accredit') {
                if ($row['case_id'] !== $caseId || $row['support_id'] !== $supportId) { throw $this->invalid(); }
                if ($row['replaces_id'] !== ($active['id'] ?? null) || $active && ($active['organization_id'] !== $row['organization_id'] || $active['company_id'] !== $row['company_id'])) { throw $this->invalid(); }
                if (!$active && $previous && ($previous['organization_id'] !== $row['organization_id'] || $previous['company_id'] !== $row['company_id'])) {
                    $transfer = $evidence['transfer_review'] ?? [];
                    if (($transfer['state'] ?? '') !== 'no_active_effects' || ($transfer['prior_event_id'] ?? '') !== $previous['id'] || ($transfer['prior_event_hash'] ?? '') !== $previous['integrity_hash']) { throw $this->invalid(); }
                }
                $active = $row;
            } else {
                if (!$active || $row['replaces_id'] !== $active['id'] || $row['case_id'] !== null || $row['support_id'] !== null || $caseId !== $active['case_id'] || $supportId !== $active['support_id'] || $evidence['case_hash'] !== $active['evidence']['case_hash'] || H::content($support) !== H::content($active['evidence']['support']) || $row['organization_id'] !== $active['organization_id'] || $row['company_id'] !== $active['company_id']) { throw $this->invalid(); }
                $active = null;
            }
            $events[] = $row; $previous = $row;
        }
        if ($head->version !== count($events) + 1 || $head->head_event_id !== ($previous['id'] ?? null) || $head->head_hash !== ($previous['integrity_hash'] ?? null) || $head->active_event_id !== ($active['id'] ?? null)) { throw $this->invalid(); }
        return ['model' => $head, 'version' => $head->version, 'events' => $events, 'active' => $active, 'latest' => $previous, 'payload_bytes' => (int) $metadata->sum('payload_bytes')];
    }

    /** Keep the source trigger's minimal reference in the same decision transaction. */
    public function projectNativeDecision(int $nativeId, array $event): void
    {
        DB::assertReadSnapshot();
        $table = NativeChangeContract::PURCHASE_REVIEW_TABLE;
        if (!DB::getSchemaBuilder()->hasTable($table)) { return; }
        $proof = $event['evidence']['native_revision_observation'] ?? null;
        if ($event['action'] !== 'accredit' || !in_array($proof['state'] ?? null, ['matched', 'without_revision'], true)) {
            DB::table($table)->where('native_id', $nativeId)->delete();
            return;
        }
        DB::table($table)->updateOrInsert(['native_id' => $nativeId], [
            'epoch' => $proof['epoch'], 'native_external_id' => $proof['native_external_id'],
            'claim_event_id' => $event['id'], 'claim_event_hash' => $event['integrity_hash'], 'reviewed_revision' => $proof['revision'],
        ]);
    }

    public function ownedActive(array $state): ?array
    {
        $active = $state['active']; $context = app(CompanyContext::class);
        return $active && $active['organization_id'] === $context->organizationId() && $active['company_id'] === $context->id() ? $active : null;
    }
}
