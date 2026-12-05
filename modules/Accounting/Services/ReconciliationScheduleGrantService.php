<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\{Company, ReconciliationScheduleAuthorization, OperationResult};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleHash as SH, ReconciliationScheduleClock as Clock, ReconciliationScheduleTenant as Tenant};

final class ReconciliationScheduleGrantService
{
    public function actor(int $id, bool $configure, bool $lock = false): User
    {
        $user = User::without('establishment')->whereKey($id)->where('active', true)->where('locked', false)->when($lock, fn($q) => $q->lockForUpdate())->first();
        if (!$user) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede administrar o consultar esta programación.', 403); }
        $permissions = app(Permissions::class); $allowed = null;
        if ($lock) {
            $member = DB::table('accounting_memberships')->where('user_id', $id)->where('company_id', app(CompanyContext::class)->id())->where('active', true)->lockForUpdate()->first();
            if (!$member) { throw new ApiProblem('FORBIDDEN_COMPANY', 'No tienes acceso a esta empresa.', 403); }
            $allowed = $permissions->forMembership($member);
        }
        foreach ($configure ? ['company', 'integration', 'audit'] : ['audit'] as $permission) {
            if ($allowed === null) { $permissions->require($user, $permission); }
            elseif (!in_array($permission, $allowed, true)) { throw new ApiProblem('FORBIDDEN_ACTION', 'Tu rol no permite realizar esta operación.', 403); }
        }
        return $user;
    }

    private function payload(string $action, int $version, array $input): array
    {
        if (!in_array($action, ['configure', 'revoke'], true) || $version < 1 || ($input['consent'] ?? null) !== true) { throw new ApiProblem('RECONCILIATION_SCHEDULE_CONSENT', 'Confirma expresamente la activación o revocación de la programación.'); }
        $reason = trim($input['reason'] ?? '');
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) { throw new ApiProblem('RECONCILIATION_SCHEDULE_REASON', 'Explica esta decisión entre diez y dos mil caracteres.'); }
        if ($action === 'configure') {
            if (!preg_match('/^[a-f0-9]{64}$/D', $input['binding_hash'] ?? '')) { throw new ApiProblem('SOURCE_BINDING_CHANGED', 'Consulta el vínculo de SAB antes de autorizar la programación.', 409); }
            return ['action' => $action, 'version' => $version, 'plan' => Plan::normalize($input['plan'] ?? []), 'binding_hash' => $input['binding_hash'], 'reason' => $reason, 'consent' => true];
        }
        if (!Str::isUuid($input['authorization_id'] ?? '') || !preg_match('/^[a-f0-9]{64}$/D', $input['authorization_hash'] ?? '')) { throw new ApiProblem('RECONCILIATION_SCHEDULE_VERSION', 'Consulta la autorización que vas a revocar.', 409); }
        return ['action' => $action, 'version' => $version, 'authorization_id' => strtolower($input['authorization_id']), 'authorization_hash' => $input['authorization_hash'], 'reason' => $reason, 'consent' => true];
    }

    public function view(): array
    {
        return DB::readSnapshot(function () {
            $book = app(ReconciliationScheduleHistory::class); $state = $book->head(); $binding = null; $problem = null;
            try { $source = app(SabSourceReader::class)->reconciliationLink(); $binding = ['source' => $source, 'hash' => H::content($source)]; }
            catch (ApiProblem $e) { $problem = ['code' => $e->errorCode, 'message' => $e->getMessage()]; }
            return ['company_id' => app(CompanyContext::class)->id(), 'planning_date' => Clock::now()->setTimezone(Plan::TIMEZONE)->format('Y-m-d'), 'id' => $state['model']?->id, 'version' => $state['version'], 'state' => $state['state'], 'integrity' => 'verified', 'authorization_id' => $state['latest']?->id, 'authorization_hash' => $state['latest']?->integrity_hash, 'configuration' => $state['configuration']?->definition, 'binding' => $binding, 'binding_problem' => $problem, 'default_plan' => Plan::normalize(['daily_time' => '03:00', 'include_previous_day' => true, 'recent_months' => 0, 'historical_months' => []]), 'history' => array_reverse(array_map($book->metadata(...), $state['events'])), 'execution_kind' => 'delegated_schedule', 'scheduler_enabled' => (bool) config('accounting.reconciliation_schedule.enabled', false), 'executor_available' => true, 'scheduler_status_basis' => 'configuration', 'comparison_complete' => false];
        });
    }

    public function decide(int $version, string $action, array $input, int $user, ?string $key, ?callable $verifyCritical = null): array
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', 'La autorización debe iniciar su propia transacción y bloquear el libro.', 409); }
        $payload = $this->payload($action, $version, $input); $context = app(CompanyContext::class);
        return DB::transaction(function () use ($context, $version, $action, $payload, $user, $key, $verifyCritical) {
            $company = Company::where('organization_id', $context->organizationId())->whereKey($context->id())->lockForUpdate()->first();
            if (!$company) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está disponible.', 404); }
            return $context->run($company, function () use ($version, $action, $payload, $user, $key, $verifyCritical) {
                $this->actor($user, false, true);
                return app(OperationService::class)->execute($user, 'source.schedule.' . $action, $key, $payload, function () use ($version, $action, $payload, $user, $key, $verifyCritical) {
                    $actor = $this->actor($user, true, true); if ($verifyCritical) { $verifyCritical(); }
                    $context = app(CompanyContext::class); $history = app(ReconciliationScheduleHistory::class); $state = $history->head(true);
                    if (!$context->company()->active) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está activo.', 409); }
                    if ($version !== $state['version']) { throw new ApiProblem('VERSION_CONFLICT', 'La programación cambió. Conserva tu texto y revisa la autorización vigente.', 412); }
                    // Reserve the final immutable decision for revocation. A
                    // full history must never strand an active delegation.
                    $limit = ReconciliationScheduleHistory::MAX_AUTHORIZATIONS - ($action === 'configure' ? 1 : 0);
                    if (count($state['events']) >= $limit) { throw new ApiProblem('RECONCILIATION_SCHEDULE_HISTORY_LIMIT', 'Se alcanzó el límite de cambios del plan. El último espacio se reserva para revocar; el historial permanece disponible.', 409); }
                    $now = Clock::now(); $raw = Clock::raw($now);
                    if ($action === 'configure') {
                        $source = app(SabSourceReader::class)->reconciliationLink();
                        if ($payload['binding_hash'] !== H::content($source)) { throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El vínculo de SAB cambió. Consulta de nuevo antes de autorizar.', 409); }
                        $effective = $now->setTimezone(Plan::TIMEZONE)->format('Y-m-d'); Plan::validateAt($payload['plan'], $effective);
                        $definition = ['format' => ReconciliationScheduleHistory::DEFINITION, 'tenant_key' => Tenant::identity(), 'source' => $source, 'book_tax_id' => $context->company()->tax_id, 'plan' => $payload['plan'], 'effective_date' => $effective, 'delegated_user' => ['id' => (int) $actor->id, 'name' => $actor->name], 'authorization_kind' => 'delegated_native_user', 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'observation_policy' => 'current_state_at_observed_at', 'independent_partition_snapshots' => true, 'required_permissions' => ['company', 'integration', 'audit']];
                    } else {
                        if ($state['state'] !== 'active' || !$state['configuration'] || $state['configuration']->id !== $payload['authorization_id'] || $state['configuration']->integrity_hash !== $payload['authorization_hash']) { throw new ApiProblem('RECONCILIATION_SCHEDULE_VERSION', 'La autorización ya no es la que seleccionaste para revocar.', 409); }
                        $definition = $state['configuration']->definition;
                    }
                    $row = new ReconciliationScheduleAuthorization(['id' => (string) Str::uuid(), 'schedule_id' => $state['model']->id, 'version_before' => $version, 'version_after' => $version + 1, 'action' => $action, 'previous_id' => $state['latest']?->id, 'previous_hash' => $state['latest']?->integrity_hash, 'definition' => $definition, 'reason' => $payload['reason'], 'authorized_by' => $actor->id, 'authorized_by_name' => $actor->name, 'request_payload' => $payload, 'evidence' => ['operation' => ['key' => $key, 'action' => 'source.schedule.' . $action, 'user_id' => $actor->id], 'no_financial_posting' => true, 'mfa_required_at_authorization' => true], 'created_at' => $raw, 'updated_at' => $raw]);
                    $row->forceFill(['organization_id' => $context->organizationId(), 'company_id' => $context->id()]);
                    $row->integrity_hash = SH::authorization($row->getAttributes()); $row->save(); $history->validateAuthorization($row);
                    $head = $state['model']; $head->version = $version + 1; $head->state = $action === 'configure' ? 'active' : 'revoked'; $head->authorization_id = $row->id; $head->authorization_hash = $row->integrity_hash;
                    if ($action === 'configure') { $head->last_day_id = null; $head->last_day_hash = null; }
                    $head->save(); $history->head();
                    app(AuditService::class)->record($user, 'source.schedule_' . $action, 'reconciliation_schedule_authorization', $row->id, ['schedule_id' => $head->id, 'integrity_hash' => $row->integrity_hash, 'version_after' => $row->version_after, 'reason' => $row->reason, 'delegated_execution_kind' => 'delegated_schedule', 'execution_initiated_by' => 'system', 'no_financial_posting' => true]);
                    return $this->receipt($row);
                });
            });
        }, 5);
    }

    private function receipt(ReconciliationScheduleAuthorization $row): array
    {
        return ['company_id' => $row->company_id, 'schedule_id' => $row->schedule_id, 'authorization_id' => $row->id, 'authorization_hash' => $row->integrity_hash, 'operation_key' => $row->evidence['operation']['key'], 'action' => $row->action, 'version_before' => $row->version_before, 'version_after' => $row->version_after, 'state' => $row->action === 'configure' ? 'active' : 'revoked', 'request_hash' => H::content($row->request_payload), 'authorized_by' => $row->authorized_by, 'execution_kind' => 'delegated_schedule'];
    }

    public function confirmedOperationResult(OperationResult $operation): array
    {
        return DB::readSnapshot(function () use ($operation) {
            try {
                $row = ReconciliationScheduleAuthorization::find($operation->result['authorization_id'] ?? '');
                if (!$row || $operation->state !== 'confirmed' || $operation->action !== 'source.schedule.' . $row->action || $operation->user_id != $row->authorized_by || $operation->operation_key !== $row->evidence['operation']['key']) { throw new \RuntimeException(); }
                $history = app(ReconciliationScheduleHistory::class); $history->validateAuthorization($row); $chain = $history->chain($row->schedule_id, $row->version_after);
                if ($chain['latest']?->id !== $row->id) { throw new \RuntimeException(); }
                $payload = $this->payload($row->action, $row->version_before, $row->request_payload);
                if (!hash_equals($operation->content_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) || H::content($payload) !== H::content($operation->request_payload) || H::content($this->receipt($row)) !== H::content($operation->result)) { throw new \RuntimeException(); }
                return $this->receipt($row);
            } catch (\Throwable) { throw app(ReconciliationScheduleHistory::class)->invalid(); }
        });
    }
}
