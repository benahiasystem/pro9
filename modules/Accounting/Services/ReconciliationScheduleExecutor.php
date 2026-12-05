<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, CompanyContext, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\OperationResult;
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationScheduleClock as Clock, ReconciliationHash as H, AuditHash};

final class ReconciliationScheduleExecutor
{
    /** A system diagnostic, not a delegated capture or a new permission. */
    public function recordBlocked(\Throwable $error): array
    {
        return app(ReconciliationScheduleRuntime::class)->locked(function () use ($error) {
            $context = app(CompanyContext::class); $now = Clock::now();
            $code = $error instanceof ApiProblem && preg_match('/^[A-Z][A-Z0-9_]{0,99}$/D', $error->errorCode) ? $error->errorCode : 'SCHEDULE_CAPTURE_FAILED';
            $scope = ['format' => 'accounting.reconciliation-schedule-blocked.v1', 'company_id' => $context->id(), 'observed_date' => $now->setTimezone(Plan::TIMEZONE)->format('Y-m-d'), 'code' => $code, 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'no_financial_posting' => true];
            $key = 'sched-blocked:' . H::content($scope);
            $old = DB::table('accounting_audit_events')->where('organization_id', $context->organizationId())->where('company_id', $context->id())->where('action', 'source.schedule_blocked')->where('payload->operation_key', $key)->first();
            if ($old) {
                $payload = json_decode($old->payload, true, 512, JSON_THROW_ON_ERROR); $raw = (array) $old;
                $stored = $payload; unset($stored['operation_key'], $stored['observed_at']);
                if ($old->user_id !== null || $old->resource_type !== 'company' || $old->resource_id !== $context->id() || !hash_equals($old->hash, AuditHash::digest($raw)) || H::content($stored) !== H::content($scope)) { throw new ApiProblem('RECONCILIATION_SCHEDULE_DIAGNOSTIC_INTEGRITY', 'La comprobación conservada no coincide con el libro y el fallo observado.', 409); }
                return ['id' => $old->id, 'hash' => $old->hash, 'code' => $code];
            }
            $event = app(AuditService::class)->record(null, 'source.schedule_blocked', 'company', $context->id(), [...$scope, 'operation_key' => $key, 'observed_at' => Clock::raw($now)]);
            return ['id' => $event['id'], 'hash' => $event['hash'], 'code' => $code];
        });
    }

    public function plan(int $limit = 3): array
    {
        return app(ReconciliationScheduleRuntime::class)->locked(function ($observed) use ($limit) {
            $state = app(ReconciliationScheduleHistory::class)->head();
            if ($state['state'] !== 'active') { return []; }
            $authority = app(ReconciliationScheduleRuntime::class)->authority($state);
            $created = app(ReconciliationScheduleDayService::class)->plan($state, $observed, $limit);
            if ($created) {
                app(AuditService::class)->record($authority['actor']->id, 'source.schedule_planned', 'reconciliation_schedule', $state['model']->id, ['authorization_id' => $authority['grant']->id, 'authorization_hash' => $authority['grant']->integrity_hash, 'days' => array_map(fn($day) => $day->only(['id', 'sequence', 'slot_date', 'integrity_hash']), $created), 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'no_financial_posting' => true]);
            }
            return array_map(fn($day) => $day->id, $created);
        });
    }

    public function claim(string $partition, bool $explicitRetry = false): ?array
    {
        return app(ReconciliationScheduleRuntime::class)->locked(function ($observed) use ($partition, $explicitRetry) {
            $proof = app(ReconciliationScheduleDayService::class)->partition($partition);
            $state = app(ReconciliationScheduleHistory::class)->head(); $authority = app(ReconciliationScheduleRuntime::class)->authority($state);
            if ($authority['grant']->id !== $proof['grant']->id || $authority['grant']->integrity_hash !== $proof['grant']->integrity_hash) { throw new ApiProblem('RECONCILIATION_SCHEDULE_INACTIVE', 'El intervalo pertenece a una autorización anterior.', 409); }
            Plan::observation($proof['grant']->definition['plan'], $proof['day']->getRawOriginal('slot_date'), $observed);
            $claim = app(ReconciliationScheduleAttemptService::class)->claim($proof, $explicitRetry);
            if ($claim) { app(AuditService::class)->record($authority['actor']->id, 'source.schedule_claimed', 'reconciliation_schedule_partition', $partition, [...$claim, 'day_id' => $proof['day']->id, 'authorization_id' => $proof['grant']->id, 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'no_financial_posting' => true]); }
            return $claim;
        });
    }

    public function failure(array $claim, \Throwable $error): bool
    {
        return app(ReconciliationScheduleRuntime::class)->locked(function () use ($claim, $error) {
            $proof = app(ReconciliationScheduleDayService::class)->partition($claim['partition_id'] ?? '');
            $recorded = app(ReconciliationScheduleAttemptService::class)->fail($proof, $claim, $error);
            if ($recorded) { app(AuditService::class)->record($proof['grant']->authorized_by, 'source.schedule_failed', 'reconciliation_schedule_partition', $proof['part']->id, ['attempt_id' => $claim['attempt_id'], 'epoch' => $claim['epoch'], 'authorization_id' => $proof['grant']->id, 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'no_financial_posting' => true]); }
            return $recorded;
        });
    }

    public function execute(array $claim): array
    {
        try { return ['status' => 'confirmed', 'receipt' => app(ReconciliationService::class)->captureScheduled($claim)]; }
        catch (\Throwable $error) {
            $code = $error instanceof ApiProblem ? $error->errorCode : 'SCHEDULE_CAPTURE_FAILED'; $recorded = false;
            try { $recorded = $this->failure($claim, $error); } catch (\Throwable) { /* An unavailable DB leaves the start/lease recoverable. */ }
            if ($recorded) { return ['status' => 'failed', 'code' => $code, 'failure_recorded' => true]; }
            // A disconnected COMMIT can have succeeded. Recover by the sealed
            // identity before reporting failure or allowing another attempt.
            try {
                $receipt = DB::readSnapshot(function () use ($claim) {
                    $proof = app(ReconciliationScheduleDayService::class)->partition($claim['partition_id'] ?? '');
                    $state = app(ReconciliationScheduleAttemptService::class)->verify($proof);
                    return $state['projection']['state'] === 'confirmed' ? $this->storedReceipt($proof) : null;
                });
                if ($receipt) { return ['status' => 'confirmed', 'receipt' => $receipt, 'recovered' => true]; }
            } catch (\Throwable) {}
            return ['status' => 'uncertain', 'code' => $code, 'failure_recorded' => false, 'operation_key' => $claim['operation_key'] ?? null];
        }
    }

    public function storedReceipt(array $proof): array
    {
        DB::assertReadSnapshot();
        $operation = OperationResult::where('user_id', $proof['grant']->authorized_by)->where('action', 'source.reconcile.scheduled')->where('operation_key', $proof['part']->operation_key)->first();
        if (!$operation) { throw app(ReconciliationScheduleAttemptService::class)->invalid(); }
        return app(ReconciliationService::class)->confirmedScheduledOperationResult($operation);
    }

    /** Mutable indexes never establish success; verify every selected state. */
    public function candidates(int $limit = 51, bool $explicitRetry = false): array
    {
        if ($limit < 1 || $limit > 100) { throw new ApiProblem('RECONCILIATION_SCHEDULE_LIMIT', 'Selecciona entre uno y cien intervalos por ejecución.'); }
        return DB::readSnapshot(function () use ($limit, $explicitRetry) {
            $state = app(ReconciliationScheduleHistory::class)->head();
            if ($state['state'] !== 'active') { return []; }
            $service = app(ReconciliationScheduleDayService::class); $days = $service->cursor($state); $ids = []; $now = Clock::now();
            foreach ($days as $day) {
                $proof = $service->validate($day, $state['configuration']);
                foreach ($proof['definition']['parts'] as $definition) {
                    $partProof = [...$proof, 'part' => $proof['parts']->get($definition['id']), 'part_definition' => $definition];
                    $projection = app(ReconciliationScheduleAttemptService::class)->verify($partProof)['projection'];
                    if ($projection['state'] === 'confirmed') { $this->storedReceipt($partProof); continue; }
                    if (($projection['state'] === 'failed' && !$explicitRetry) || ($projection['state'] === 'running' && $now < Clock::parse($projection['lease_until'])) || ($projection['state'] === 'retry' && $now < Clock::parse($projection['retry_at']))) { continue; }
                    $ids[] = $definition['id']; if (count($ids) === $limit) { return $ids; }
                }
            }
            return $ids;
        });
    }

    public function tick(int $days = 3, int $parts = 51, bool $explicitRetry = false): array
    {
        $planned = $this->plan($days); $results = [];
        foreach ($this->candidates($parts, $explicitRetry) as $id) {
            try { $claim = $this->claim($id, $explicitRetry); $results[] = $claim ? ['partition_id' => $id, ...$this->execute($claim)] : ['partition_id' => $id, 'status' => 'busy_or_finished']; }
            catch (\Throwable $error) { $results[] = ['partition_id' => $id, 'status' => 'blocked', 'code' => $error instanceof ApiProblem ? $error->errorCode : 'SCHEDULE_CAPTURE_FAILED']; }
        }
        return ['planned_days' => $planned, 'selected_partitions' => count($results), 'results' => $results, 'comparison_complete' => false];
    }
}
