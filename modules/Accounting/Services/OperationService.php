<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Company, OperationResult};
use Modules\Accounting\Support\TenantDB as DB;
use Illuminate\Database\QueryException;
final class OperationService
{
    private const RECOVERABLE = ['purchase.claim.accredit', 'purchase.claim.revoke', 'purchase.case.create', 'offline.sync', 'obligation.create', 'entry.create', 'entry.post', 'entry.resolve', 'document.create', 'document.resolve', 'opening.propose', 'settlement.propose', 'igtf.receipt.propose', 'ordinary.receipt.change.propose', 'commercial.advance.propose', 'receipt.refund.propose', 'retention.prepare', 'period.close', 'period.reopen', 'year.prepare', 'year.close', 'year.cancel', 'year.reopening.prepare', 'year.reopen', 'import.apply', 'import.revalidate', 'report.capture', 'attachment.add', 'source.resolve', 'source.reconcile', 'source.reconcile.scheduled', 'source.task.review', 'source.task.confirm', 'payment.match.link', 'payment.match.unlink', 'source.schedule.configure', 'source.schedule.revoke'];

    public static function isScheduleAction(string $action): bool
    {
        return in_array($action, ['source.schedule.configure', 'source.schedule.revoke'], true);
    }

    private function key(?string $key): string
    {
        if (!$key || !preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D', $key)) {
            throw new ApiProblem('IDEMPOTENCY_KEY_REQUIRED', 'Se requiere una identidad válida de operación.');
        }
        return $key;
    }

    private function recoverable(string $action, string $key): void
    {
        $this->key($key);
        if (!in_array($action, self::RECOVERABLE, true)) {
            throw new ApiProblem('UNKNOWN_OPERATION', 'Esta operación no está disponible para consulta o cancelación.');
        }
    }

    private function lookup(int $user, string $action, string $key)
    {
        return OperationResult::where('user_id', $user)->where('action', $action)->where('operation_key', $key);
    }

    private function receipt(?OperationResult $operation, string $action, string $key): array
    {
        if (!$operation) {
            return ['status' => 'not_found', 'action' => $action, 'operation_key' => $key];
        }
        if (($operation->request_payload['resource_type'] ?? null) === 'purchase_claim_case') { app(PurchaseClaimAuthority::class)->actor($operation->user_id); }
        return [
            'status' => $operation->state === 'cancelled' ? 'cancelled' : ($operation->result !== null ? 'confirmed' : 'pending'),
            'action' => $operation->action,
            'operation_key' => $operation->operation_key,
            'request' => $operation->request_payload,
            'result' => $operation->result !== null ? $this->confirmedResult($operation) : null,
            'cancellation_reason' => $operation->cancellation_reason,
            'confirmed_at' => $operation->result !== null ? $operation->updated_at->toIso8601String() : null,
        ];
    }

    private function confirmedResult(OperationResult $operation): array
    {
        if (($operation->request_payload['resource_type'] ?? null) === 'purchase_claim_case') { app(PurchaseClaimAuthority::class)->actor($operation->user_id); }
        return match ($operation->action) {
            'purchase.claim.accredit', 'purchase.claim.revoke' => app(PurchaseClaimDecisionService::class)->confirmedOperationResult($operation),
            'purchase.case.create' => app(PurchaseClaimReviewService::class)->confirmedOperationResult($operation),
            'source.resolve' => app(SourceIncidentService::class)->confirmedOperationResult($operation),
            'source.reconcile' => app(ReconciliationService::class)->confirmedOperationResult($operation),
            'source.reconcile.scheduled' => app(ReconciliationService::class)->confirmedScheduledOperationResult($operation),
            'source.task.review', 'source.task.confirm' => app(ReconciliationTaskService::class)->confirmedOperationResult($operation),
            'payment.match.link', 'payment.match.unlink' => app(PaymentMatchService::class)->confirmedOperationResult($operation),
            'source.schedule.configure', 'source.schedule.revoke' => app(ReconciliationScheduleGrantService::class)->confirmedOperationResult($operation),
            default => $operation->result,
        };
    }

    public function status(int $user, string $action, string $key): array
    {
        $this->recoverable($action, $key);
        $this->sourceReceiptAccess($user, $action);
        return DB::transaction(fn() => $this->receipt($this->lookup($user, $action, $key)->lockForUpdate()->first(), $action, $key), 5);
    }

    public function cancel(int $user, string $action, string $key, string $reason, ?callable $authorizePending = null): array
    {
        $this->recoverable($action, $key);
        $this->sourceReceiptAccess($user, $action);
        if ($action === 'source.reconcile.scheduled') { throw new ApiProblem('SCHEDULED_OPERATION_NOT_CANCELLABLE', 'Una captura programada conserva su identidad. Revoca la autorización para impedir nuevas ejecuciones.', 409); }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            throw new ApiProblem('CANCELLATION_REASON_REQUIRED', 'Explica el motivo de cancelar este envío, entre 10 y 2000 caracteres.');
        }
        if (self::isScheduleAction($action) && DB::transactionLevel() !== 0) {
            throw new ApiProblem('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', 'La cancelación debe iniciar su propia transacción y bloquear el libro.', 409);
        }
        $cancel = function () use ($user, $action, $key, $reason, $authorizePending) {
            if (self::isScheduleAction($action)) {
                // Match the grant's book -> native user -> operation order.
                // Do not acquire these locks from a confirmed receipt validator.
                $context = app(CompanyContext::class);
                $book = Company::where('organization_id', $context->organizationId())->whereKey($context->id())->lockForUpdate()->first();
                if (!$book) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está disponible.', 404); }
                app(ReconciliationScheduleGrantService::class)->actor($user, false, true);
            }
            $old = $this->lookup($user, $action, $key)->lockForUpdate()->first();
            if ($old && ($old->result !== null || $old->state === 'cancelled')) {
                return $this->receipt($old, $action, $key);
            }
            // A new cancellation is an explicit critical decision. Recovering
            // an already confirmed/cancelled result does not make a new one.
            if (self::isScheduleAction($action) && $authorizePending) { $authorizePending(); }
            if (!$old) {
                $old = OperationResult::create(['user_id' => $user, 'action' => $action, 'operation_key' => $key, 'content_hash' => str_repeat('0', 64), 'state' => 'cancelled', 'cancellation_reason' => $reason]);
            } else {
                $old->state = 'cancelled';
                $old->cancellation_reason = $reason;
                $old->save();
            }
            app(AuditService::class)->record($user, 'operation.cancelled', 'operation_result', $old->id, ['action' => $action, 'operation_key' => $key, 'reason' => $reason]);
            return $this->receipt($old, $action, $key);
        };
        try {
            return DB::transaction($cancel, 5);
        } catch (QueryException $error) {
            if ($this->lookup($user, $action, $key)->exists()) {
                return DB::transaction($cancel, 5);
            }
            throw $error;
        }
    }

    private function sourceReceiptAccess(int $user, string $action): void
    {
        if (in_array($action, ['purchase.case.create', 'purchase.claim.accredit', 'purchase.claim.revoke'], true)) { app(PurchaseClaimAuthority::class)->actor($user); return; }
        if (!in_array($action, ['commercial.advance.propose', 'source.resolve', 'source.reconcile', 'source.reconcile.scheduled', 'source.task.review', 'source.task.confirm', 'payment.match.link', 'payment.match.unlink', 'source.schedule.configure', 'source.schedule.revoke'], true)) { return; }
        $actor = \App\Models\Tenant\User::without('establishment')->whereKey($user)->where('active', true)->where('locked', false)->first();
        if (!$actor) { throw new \Modules\Accounting\Domain\ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede consultar el historial de esta resolución.', 403); }
        app(\Modules\Accounting\Domain\Permissions::class)->require($actor, $action === 'commercial.advance.propose' ? 'settlements' : 'audit');
    }

    public function execute(int $user, string $action, ?string $key, array $payload, callable $fn): array
    {
        $key = $this->key($key);
        $hash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $lookup = fn() => OperationResult::where('user_id', $user)->where('action', $action)->where('operation_key', $key);
        $replay = function ($old) use ($hash) {
            if ($old && $old->state === 'cancelled') {
                throw new ApiProblem('OPERATION_CANCELLED', 'Este envío fue cancelado y no puede ejecutarse. Conserva su identidad para consultar la decisión.', 409);
            }
            if (!$old || $old->content_hash !== $hash) {
                throw new ApiProblem('IDEMPOTENCY_CONFLICT', 'La identidad de operación ya se utilizó con otros datos.', 409);
            }
            if ($old->result === null) {
                throw new ApiProblem('OPERATION_PENDING', 'La operación sigue en curso; consulta de nuevo con la misma identidad.', 409);
            }
            return $this->confirmedResult($old);
        };
        try {
            return DB::transaction(function () use ($user, $action, $key, $hash, $payload, $fn, $lookup, $replay) {
                if ($old = $lookup()->lockForUpdate()->first()) {
                    return $replay($old);
                }
                $op = OperationResult::create(['user_id' => $user, 'action' => $action, 'operation_key' => $key, 'content_hash' => $hash, 'request_payload' => $payload, 'state' => 'pending']);
                $result = $fn();
                $op->result = $result;
                $op->state = 'confirmed';
                $op->save();
                return $result;
            }, 5);
        } catch (QueryException $e) {
            if ($old = $lookup()->first()) {
                return $replay($old);
            }
            throw $e;
        }
    }
}
