<?php

namespace Modules\Accounting\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Company, PurchaseClaimCase, OperationResult};
use Modules\Accounting\Support\{TenantDB as DB, NativeSourceTenant, PurchaseClaimHash as PH, ReconciliationHash as H};

/** Private observation and support preparation; never receives or posts a purchase. */
final class PurchaseClaimReviewService
{
    public function preview(int $nativeId, int $user): array
    {
        app(PurchaseClaimAuthority::class)->actor($user);
        return DB::readSnapshot(function () use ($nativeId) {
            $state = app(PurchaseClaimLedger::class)->state($nativeId); $active = $state['active'];
            if ($state['model'] && !hash_equals($state['model']->tenant_identity, NativeSourceTenant::evidenceIdentity())) { throw new ApiProblem('PURCHASE_CLAIM_TENANT', 'La revisión pertenece a otra vinculación del tenant. Revisa su recuperación antes de continuar.', 409); }
            if ($active && !app(PurchaseClaimLedger::class)->ownedActive($state)) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'La compra no está disponible para una nueva revisión en este libro.', 409); }
            $observation = app(PurchaseClaimObservation::class)->capture($nativeId);
            return ['company_id' => app(CompanyContext::class)->id(), 'version' => $state['version'], 'observation' => $observation, 'classification' => 'unaccredited_private_observation', 'no_financial_posting' => true];
        });
    }

    private function receipt(PurchaseClaimCase $case): array
    {
        return ['case_id' => $case->id, 'company_id' => $case->company_id, 'case_hash' => $case->integrity_hash, 'observation_hash' => $case->observation_hash, 'classification' => 'unaccredited_private_observation', 'no_financial_posting' => true];
    }

    public function create(Request $request, int $nativeId, int $version, array $input, ?string $key): array
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('PURCHASE_REVIEW_ROOT_TRANSACTION', 'La revisión debe iniciar su propia transacción y bloquear el libro.', 409); }
        $reason = trim($input['reason'] ?? '');
        if ($nativeId < 1 || $version < 1 || ($input['consent'] ?? null) !== true || !preg_match('/^[a-f0-9]{64}$/D', $input['observation_hash'] ?? '') || mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) { throw new ApiProblem('PURCHASE_REVIEW_INPUT', 'Consulta la compra, confirma la preparación de su revisión y explica el motivo.'); }
        $user = (int) $request->user()->id; $context = app(CompanyContext::class);
        $payload = ['native_id' => $nativeId, 'version' => $version, 'observation_hash' => $input['observation_hash'], 'reason' => $reason, 'consent' => true];
        return DB::transaction(function () use ($request, $nativeId, $version, $payload, $user, $key, $context) {
            $book = Company::where('organization_id', $context->organizationId())->whereKey($context->id())->lockForUpdate()->firstOrFail();
            return $context->run($book, function () use ($request, $nativeId, $version, $payload, $user, $key, $book) {
                app(PurchaseClaimAuthority::class)->actor($user);
                return app(OperationService::class)->execute($user, 'purchase.case.create', $key, $payload, function () use ($request, $nativeId, $version, $payload, $user, $book) {
                    $state = app(PurchaseClaimLedger::class)->state($nativeId, true);
                    $actor = app(PurchaseClaimAuthority::class)->actor($user, true);
                    app(SecurityService::class)->requireVerifiedCurrent($request);
                    if (!$book->active) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'El libro no está activo.', 409); }
                    if ($state['version'] !== $version) { throw new ApiProblem('VERSION_CONFLICT', 'La revisión cambió. Consulta nuevamente la compra.', 412); }
                    if ($state['active'] && !app(PurchaseClaimLedger::class)->ownedActive($state)) { throw new ApiProblem('PURCHASE_REVIEW_UNAVAILABLE', 'La compra no está disponible para una nueva revisión en este libro.', 409); }
                    $observation = app(PurchaseClaimObservation::class)->capture($nativeId, true);
                    app(SecurityService::class)->requireVerifiedCurrent($request);
                    if (!hash_equals($payload['observation_hash'], $observation['hash'])) { throw new ApiProblem('PURCHASE_REVIEW_STALE', 'La compra o sus partidas cambiaron. Consulta y revisa la observación actual.', 409); }
                    if ($old = PurchaseClaimCase::where('head_id', $state['model']->id)->where('observation_hash', $observation['hash'])->first()) {
                        app(PurchaseClaimLedger::class)->verifyCase($old->getRawOriginal()); return $this->receipt($old);
                    }
                    $facts = $observation['facts'];
                    $case = new PurchaseClaimCase(['id' => (string) Str::uuid(), 'head_id' => $state['model']->id, 'source_identity' => $facts['native_identity'], 'book_tax_id' => $facts['book']['tax_id'], 'source_company_id' => $facts['source_binding']['id'], 'native_number' => $facts['projection']['number'], 'observation' => $facts, 'observation_hash' => $observation['hash'], 'version' => 1, 'created_by' => $user, 'created_by_name' => $actor->name, 'reason' => $payload['reason'], 'created_at' => now('America/Caracas'), 'updated_at' => now('America/Caracas')]);
                    $case->forceFill(['organization_id' => app(CompanyContext::class)->organizationId(), 'company_id' => app(CompanyContext::class)->id()]);
                    $case->integrity_hash = PH::caseDigest($case->getAttributes()); $case->save();
                    app(PurchaseClaimLedger::class)->verifyCase($case->getRawOriginal());
                    app(AuditService::class)->record($user, 'purchase.review_prepared', 'purchase_claim_case', $case->id, ['case_hash' => $case->integrity_hash, 'classification' => 'private_unaccredited_observation', 'no_financial_posting' => true]);
                    return $this->receipt($case);
                });
            });
        }, 5);
    }

    public function show(string $id, int $user): array
    {
        app(PurchaseClaimAuthority::class)->actor($user);
        return DB::readSnapshot(function () use ($id) {
            $case = PurchaseClaimCase::findOrFail($id); app(PurchaseClaimLedger::class)->verifyCase($case->getRawOriginal());
            return [...$this->receipt($case), 'version' => $case->version, 'native_number' => $case->native_number, 'observation' => $case->observation, 'created_by_name' => $case->created_by_name, 'reason' => $case->reason, 'created_at' => $case->created_at->setTimezone('America/Caracas')->toIso8601String()];
        });
    }

    public function confirmedOperationResult(OperationResult $operation): array
    {
        try {
            $case = PurchaseClaimCase::find($operation->result['case_id'] ?? '');
            if (!$case || $operation->action !== 'purchase.case.create' || $operation->state !== 'confirmed' || $operation->organization_id !== $case->organization_id || $operation->company_id !== $case->company_id) { throw new \RuntimeException(); }
            app(PurchaseClaimLedger::class)->verifyCase($case->getRawOriginal());
            $input = $operation->request_payload;
            // MySQL reorders JSON keys. Rebuild the submitted canonical order
            // before verifying OperationService's original byte digest.
            $payload = ['native_id' => $input['native_id'] ?? null, 'version' => $input['version'] ?? null, 'observation_hash' => $input['observation_hash'] ?? null, 'reason' => $input['reason'] ?? null, 'consent' => $input['consent'] ?? null];
            if ($payload['native_id'] !== (int) substr($case->source_identity, 10) || $payload['observation_hash'] !== $case->observation_hash || $payload['consent'] !== true || !is_int($payload['version']) || $payload['version'] < 1 || !is_string($payload['reason']) || mb_strlen($payload['reason']) < 10 || mb_strlen($payload['reason']) > 2000 || $payload['reason'] !== trim($payload['reason']) || !hash_equals($operation->content_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) || H::content($input) !== H::content($payload) || H::content($operation->result) !== H::content($this->receipt($case))) { throw new \RuntimeException(); }
            return $this->receipt($case);
        } catch (\Throwable) { throw app(PurchaseClaimLedger::class)->invalid(); }
    }
}
