<?php

namespace Modules\Accounting\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Company, PurchaseClaimCase, PurchaseClaimEvent, Attachment, OperationResult};
use Modules\Accounting\Support\{TenantDB as DB, PurchaseClaimHash as PH, ReconciliationHash as H};

/** Reviewed human decisions; this service does not receive invoices or move balances. */
final class PurchaseClaimDecisionService
{
    private const MAX_EVENT_BYTES = 2 * 1024 * 1024;

    private function positive(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $value)) { throw new ApiProblem('PURCHASE_CLAIM_INPUT', 'Consulta las versiones vigentes antes de decidir.'); }
        return (int) $value;
    }

    private function payload(int $nativeId, string $action, int $version, array $input): array
    {
        $reason = is_string($input['reason'] ?? null) ? trim($input['reason']) : '';
        if ($nativeId < 1 || !in_array($action, ['accredit', 'revoke'], true) || $version < 1 || ($input['consent'] ?? null) !== true || mb_strlen($reason) < 10 || mb_strlen($reason) > 2000 ||
            !Str::isUuid($input['case_id'] ?? '') || !Str::isUuid($input['support_id'] ?? '') || !is_string($input['observation_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $input['observation_hash']) ||
            ($input['replaces_id'] ?? null) !== null && !Str::isUuid($input['replaces_id'])) { throw new ApiProblem('PURCHASE_CLAIM_INPUT', 'Revisa el caso, su soporte, la acreditación anterior y el motivo; confirma expresamente la decisión.'); }
        return ['native_id' => $nativeId, 'action' => $action, 'version' => $version, 'case_id' => strtolower($input['case_id']), 'case_version' => $this->positive($input['case_version'] ?? null), 'support_id' => strtolower($input['support_id']), 'observation_hash' => $input['observation_hash'], 'replaces_id' => isset($input['replaces_id']) ? strtolower($input['replaces_id']) : null, 'reason' => $reason, 'consent' => true];
    }

    private function currentSupport(string $id, string $caseId, bool $lock): Attachment
    {
        $file = Attachment::whereKey($id)->where('resource_type', 'purchase_claim_case')->where('resource_id', $caseId)
            ->whereNotExists(fn($q) => $q->selectRaw('1')->from('accounting_attachments as successor')->whereColumn('successor.organization_id', 'accounting_attachments.organization_id')->whereColumn('successor.company_id', 'accounting_attachments.company_id')->whereColumn('successor.resource_type', 'accounting_attachments.resource_type')->whereColumn('successor.resource_id', 'accounting_attachments.resource_id')->whereColumn('successor.supersedes_id', 'accounting_attachments.id'))
            ->when($lock, fn($q) => $q->lockForUpdate())->first();
        if (!$file) { throw new ApiProblem('PURCHASE_CLAIM_SUPPORT', 'Selecciona un soporte vigente de esta revisión privada.', 409); }
        app(AttachmentStorage::class)->require($file);
        return $file;
    }

    private function supportFacts(Attachment $file): array
    {
        return $file->only(['id', 'organization_id', 'company_id', 'resource_type', 'resource_id', 'sha256', 'resource_version', 'scan_status']);
    }

    private function evidence(array $case, array $support, int $user, string $key, string $action, ?array $transfer = null): array
    {
        return ['kind' => 'reviewed_claim', 'native_buyer_recorded' => false, 'no_financial_posting' => true, 'case_hash' => $case['integrity_hash'], 'case_version' => (int) $case['version'], 'observation_hash' => $case['observation_hash'], 'case_snapshot' => $case, 'support' => $support, 'transfer_review' => $transfer, 'operation' => ['key' => $key, 'action' => 'purchase.claim.' . $action, 'user_id' => $user]];
    }

    private function receipt(array $row): array
    {
        return ['company_id' => $row['company_id'], 'event_id' => $row['id'], 'integrity_hash' => $row['integrity_hash'], 'operation_key' => $row['evidence']['operation']['key'], 'native_identity' => $row['evidence']['case_snapshot']['source_identity'], 'action' => $row['action'], 'version_after' => (int) $row['sequence'] + 1, 'case_id' => $row['evidence']['case_snapshot']['id'], 'case_version' => $row['evidence']['case_version'], 'support_id' => $row['evidence']['support']['id'], 'observation_hash' => $row['evidence']['observation_hash'], 'classification' => 'reviewed_claim', 'native_buyer_recorded' => false, 'no_financial_posting' => true];
    }

    private function reviewReceipt(array $row): array
    {
        $receipt = $this->receipt($row);
        if ($row['action'] === 'accredit') {
            $proof = $row['evidence']['native_revision_observation'] ?? null;
            $receipt['native_revision'] = ['state' => $proof['state'] ?? 'not_observed'];
            if (($proof['state'] ?? null) === 'matched') {
                $receipt['native_revision']['revision'] = $proof['revision'];
            }
        }
        return $receipt;
    }

    public function view(int $nativeId, int $user): array
    {
        app(PurchaseClaimAuthority::class)->actor($user);
        return DB::readSnapshot(function () use ($nativeId) {
            $ledger = app(PurchaseClaimLedger::class); $state = $ledger->state($nativeId); $active = $ledger->ownedActive($state); $c = app(CompanyContext::class);
            if ($state['active'] && !$active) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'La compra no está disponible para esta revisión en el libro actual.', 409); }
            $history = [];
            foreach ($state['events'] as $row) {
                if ($row['organization_id'] === $c->organizationId() && $row['company_id'] === $c->id()) { $history[] = [...$this->reviewReceipt($row), 'reason' => $row['reason'], 'reviewed_by_name' => $row['reviewed_by_name'], 'created_at' => $row['created_at']]; }
            }
            $usable = false;
            if ($active) {
                try {
                    $usable = $this->requireCurrent($nativeId)['event_id'] === $active['id'];
                } catch (ApiProblem $problem) {
                    if (!in_array($problem->errorCode, ['PURCHASE_ATTRIBUTION_REQUIRED', 'SAB_BOOK_NOT_LINKED', 'PURCHASE_CLAIM_SOURCE', 'PURCHASE_CLAIM_SCHEMA', 'PURCHASE_CLAIM_SCOPE'], true)) { throw $problem; }
                }
            }
            return ['company_id' => $c->id(), 'version' => $state['version'], 'active' => $active ? $this->reviewReceipt($active) : null, 'usable' => $usable, 'history' => array_reverse($history), 'classification' => 'reviewed_claim', 'native_buyer_recorded' => false, 'no_financial_posting' => true];
        });
    }

    private function serializedBytes(array $evidence, array $payload): int
    {
        $json = fn($value) => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return (int) DB::selectOne('SELECT OCTET_LENGTH(CAST(CAST(? AS JSON) AS text)) + OCTET_LENGTH(CAST(CAST(? AS JSON) AS text)) AS payload_bytes', [$json($evidence), $json($payload)], false)->payload_bytes;
    }

    /** Reserve the largest permitted next revocation, measured by the database's JSON serialization. */
    private function appendBudget(array $state, PurchaseClaimEvent $row, array $payload): void
    {
        $bytes = (int) DB::table('accounting_purchase_claim_events')->where('id', $row->id)->selectRaw('OCTET_LENGTH(CAST(evidence AS text)) + OCTET_LENGTH(CAST(request_payload AS text)) AS payload_bytes')->first()->payload_bytes;
        $reserve = 0;
        if ($row->action === 'accredit') {
            $reason = str_repeat("\x01", 2000); $snapshot = $row->evidence['case_snapshot'];
            $future = [...$payload, 'action' => 'revoke', 'version' => PurchaseClaimLedger::MAX_EVENTS, 'replaces_id' => $row->id, 'reason' => $reason];
            $revokeEvidence = $this->evidence($snapshot, $row->evidence['support'], PHP_INT_MAX, str_repeat('x', 100), 'revoke');
            $reserve = $this->serializedBytes($revokeEvidence, $future);
        }
        if ($bytes > self::MAX_EVENT_BYTES || $state['payload_bytes'] + $bytes + $reserve > PurchaseClaimLedger::MAX_CHAIN_BYTES) { throw new ApiProblem('PURCHASE_CLAIM_HISTORY_SCOPE', 'No queda capacidad para conservar la decisión y su posible revocación. No se guardó una acreditación parcial.', 413); }
    }

    public function decide(Request $request, int $nativeId, int $version, string $action, array $input, ?string $key): array
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('PURCHASE_REVIEW_ROOT_TRANSACTION', 'La decisión debe iniciar su propia transacción y bloquear el libro.', 409); }
        $payload = $this->payload($nativeId, $action, $version, $input); $user = (int) $request->user()->id; $context = app(CompanyContext::class);
        return DB::transaction(function () use ($request, $nativeId, $version, $action, $payload, $user, $key, $context) {
            $book = Company::where('organization_id', $context->organizationId())->whereKey($context->id())->lockForUpdate()->firstOrFail();
            return $context->run($book, function () use ($request, $nativeId, $version, $action, $payload, $user, $key, $book) {
                app(PurchaseClaimAuthority::class)->actor($user);
                return app(OperationService::class)->execute($user, 'purchase.claim.' . $action, $key, $payload, function () use ($request, $nativeId, $version, $action, $payload, $user, $key, $book) {
                    $ledger = app(PurchaseClaimLedger::class); $state = $ledger->state($nativeId, true, $action === 'revoke');
                    $actor = app(PurchaseClaimAuthority::class)->actor($user, true); app(SecurityService::class)->requireVerifiedCurrent($request);
                    if ($version !== $state['version']) { throw new ApiProblem('VERSION_CONFLICT', 'El historial cambió. Conserva el motivo y revisa la decisión actual.', 412); }
                    if (count($state['events']) >= PurchaseClaimLedger::MAX_EVENTS - ($action === 'accredit' ? 1 : 0)) { throw new ApiProblem('PURCHASE_CLAIM_HISTORY_SCOPE', 'El historial no admite otra decisión dentro de este alcance.', 413); }
                    $active = $ledger->ownedActive($state);
                    if ($state['active'] && !$active || $payload['replaces_id'] !== ($active['id'] ?? null)) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'La compra no está disponible para esta decisión en el libro actual.', 409); }
                    $transfer = null;
                    if ($action === 'accredit') {
                        if (!$book->active) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'El libro no está activo.', 409); }
                        $case = PurchaseClaimCase::whereKey($payload['case_id'])->where('head_id', $state['model']->id)->lockForUpdate()->firstOrFail();
                        $ledger->verifyCase($case->getRawOriginal());
                        if ($case->version !== $payload['case_version'] || $case->observation_hash !== $payload['observation_hash']) { throw new ApiProblem('VERSION_CONFLICT', 'La revisión o sus soportes cambiaron. Consulta sus versiones vigentes.', 412); }
                        $observation = app(PurchaseClaimObservation::class)->capture($nativeId, true);
                        if (!hash_equals($observation['hash'], $case->observation_hash) || ($observation['facts']['header_fields']['deleted_at']['value'] ?? null) !== null) { throw new ApiProblem('PURCHASE_REVIEW_STALE', 'La compra cambió o dejó de estar disponible. Prepara y revisa una nueva observación.', 409); }
                        $file = $this->currentSupport($payload['support_id'], $case->id, true);
                        $snapshot = $case->getRawOriginal(); $support = $this->supportFacts($file);
                        $transfer = app(PurchaseClaimTransferCheck::class)->requireClear($nativeId, $state['latest']);
                    } else {
                        if (!$active) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'No hay una acreditación activa de este libro para revocar.', 409); }
                        $snapshot = $active['evidence']['case_snapshot']; $support = $active['evidence']['support'];
                        if ($payload['case_id'] !== $snapshot['id'] || $payload['case_version'] !== (int) $snapshot['version'] || $payload['support_id'] !== $support['id'] || $payload['observation_hash'] !== $snapshot['observation_hash']) { throw new ApiProblem('VERSION_CONFLICT', 'La solicitud no corresponde a la acreditación conservada que vas a revocar.', 412); }
                    }
                    $evidence = $this->evidence($snapshot, $support, $user, $key, $action, $transfer);
                    if ($action === 'accredit') {
                        $evidence['native_revision_observation'] = [
                            'format' => PurchaseClaimLedger::NATIVE_REVISION_FORMAT,
                            ...app(NativeChangeStream::class)->purchaseRevisionAtDecision($nativeId, $observation['facts']['native_external_id']),
                        ];
                    }
                    app(SecurityService::class)->requireVerifiedCurrent($request);
                    $now = now('America/Caracas'); $row = new PurchaseClaimEvent(['id' => (string) Str::uuid(), 'head_id' => $state['model']->id, 'sequence' => $version, 'action' => $action, 'case_id' => $action === 'accredit' ? $snapshot['id'] : null, 'support_id' => $action === 'accredit' ? $support['id'] : null, 'previous_id' => $state['latest']['id'] ?? null, 'previous_hash' => $state['latest']['integrity_hash'] ?? null, 'replaces_id' => $active['id'] ?? null, 'reviewed_by' => $user, 'reviewed_by_name' => $actor->name, 'reason' => $payload['reason'], 'evidence' => $evidence, 'request_payload' => $payload, 'created_at' => $now, 'updated_at' => $now]);
                    $row->forceFill(['organization_id' => app(CompanyContext::class)->organizationId(), 'company_id' => app(CompanyContext::class)->id()]);
                    $row->integrity_hash = PH::eventDigest($row->getAttributes()); $row->save(); $this->appendBudget($state, $row, $payload);
                    $state['model']->fill(['version' => $version + 1, 'head_event_id' => $row->id, 'head_hash' => $row->integrity_hash, 'active_event_id' => $action === 'accredit' ? $row->id : null])->save();
                    $verified = $ledger->state($nativeId, true, $action === 'revoke'); $event = $verified['latest'];
                    $ledger->projectNativeDecision($nativeId, $event);
                    app(AuditService::class)->record($user, 'purchase.claim_' . $action, 'purchase_claim_event', $row->id, ['integrity_hash' => $row->integrity_hash, 'classification' => 'reviewed_claim', 'native_buyer_recorded' => false, 'no_financial_posting' => true]);
                    return $this->receipt($event);
                });
            });
        }, 5);
    }

    /** Minimal authority reference for financial flows that already authorize the book's user. */
    public function requireCurrent(int $nativeId, bool $lock = false): array
    {
        DB::assertReadSnapshot(); $context = app(CompanyContext::class);
        $book = Company::where('organization_id', $context->organizationId())->whereKey($context->id())->when($lock, fn($q) => $q->lockForUpdate())->firstOrFail();
        return $context->run($book, function () use ($nativeId, $lock, $book) {
            $invalid = fn() => new ApiProblem('PURCHASE_ATTRIBUTION_REQUIRED', 'La compra no conserva una acreditación revisada vigente para este libro. Revisa sus antecedentes y soportes.', 409);
            $ledger = app(PurchaseClaimLedger::class); $state = $ledger->state($nativeId, $lock); $active = $ledger->ownedActive($state);
            if (!$active || !$book->active) { throw $invalid(); }
            $case = PurchaseClaimCase::whereKey($active['case_id'])->when($lock, fn($q) => $q->lockForUpdate())->first();
            if (!$case) { throw $invalid(); } $ledger->verifyCase($case->getRawOriginal());
            if ($case->version !== $active['evidence']['case_version'] || $case->integrity_hash !== $active['evidence']['case_hash']) { throw $invalid(); }
            try {
                $observation = app(PurchaseClaimObservation::class)->capture($nativeId, $lock);
            } catch (ApiProblem $problem) {
                if ($problem->errorCode === 'SOURCE_NOT_FOUND') { throw $invalid(); }
                throw $problem;
            }
            if (!hash_equals($case->observation_hash, $observation['hash']) || ($observation['facts']['header_fields']['deleted_at']['value'] ?? null) !== null) { throw $invalid(); }
            try {
                $file = $this->currentSupport($active['support_id'], $case->id, $lock);
            } catch (ApiProblem $problem) {
                // Ordinary operations cannot reveal the identity of a private support.
                if (in_array($problem->errorCode, ['PURCHASE_CLAIM_SUPPORT', 'ATTACHMENT_INTEGRITY'], true)) { throw $invalid(); }
                throw $problem;
            }
            if (H::content($this->supportFacts($file)) !== H::content($active['evidence']['support'])) { throw $invalid(); }
            return ['format' => 'accounting.reviewed-purchase-attribution.v1', 'kind' => 'reviewed_claim', 'native_buyer_recorded' => false, 'event_id' => $active['id'], 'event_hash' => $active['integrity_hash'], 'case_id' => $case->id, 'case_hash' => $case->integrity_hash, 'case_version' => $case->version, 'observation_hash' => $case->observation_hash, 'tenant_identity' => $observation['facts']['tenant_identity'], 'book_tax_id' => $case->book_tax_id, 'source_company_id' => $case->source_company_id, 'native_identity' => $case->source_identity, 'native_external_id' => $observation['facts']['native_external_id'], 'support' => ['id' => $file->id, 'sha256' => $file->sha256]];
        });
    }

    /** Historical recovery never checks today's native purchase, files or critical MFA. */
    public function confirmedOperationResult(OperationResult $operation): array
    {
        try {
            $input = $operation->request_payload; $native = $input['native_id'] ?? null; $action = $input['action'] ?? ''; $version = $input['version'] ?? null;
            if (!is_int($native) || !is_int($version) || $operation->state !== 'confirmed' || $operation->action !== 'purchase.claim.' . $action) { throw new \RuntimeException(); }
            $payload = $this->payload($native, $action, $version, $input); $state = app(PurchaseClaimLedger::class)->state($native);
            $row = collect($state['events'])->firstWhere('id', $operation->result['event_id'] ?? null);
            if (!$row || $row['organization_id'] !== $operation->organization_id || $row['company_id'] !== $operation->company_id || (int) $row['reviewed_by'] !== (int) $operation->user_id || $row['evidence']['operation']['key'] !== $operation->operation_key || H::content($row['request_payload']) !== H::content($payload) || H::content($input) !== H::content($payload) || !hash_equals($operation->content_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) || H::content($operation->result) !== H::content($this->receipt($row))) { throw new \RuntimeException(); }
            return $this->receipt($row);
        } catch (\Throwable) { throw app(PurchaseClaimLedger::class)->invalid(); }
    }
}
