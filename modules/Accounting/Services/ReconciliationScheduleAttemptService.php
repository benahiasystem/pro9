<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{ReconciliationSchedulePartition as Part, ReconciliationScheduleAttemptEvent as Event};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleHash as SH, ReconciliationScheduleClock as Clock};

/** Immutable attempts prove the mutable projection; leases fence publication. */
final class ReconciliationScheduleAttemptService
{
    public const LEASE_SECONDS = 300;
    public const MAX_EVENTS = 1000;
    public const MAX_EPOCH = 100;

    public function invalid(): ApiProblem { return new ApiProblem('RECONCILIATION_SCHEDULE_ATTEMPT_INTEGRITY', 'El intento programado no conserva una historia completa y compatible con su intervalo.', 409); }

    private function initial(): array
    {
        return ['version' => 1, 'epoch' => 0, 'state' => 'pending', 'current_attempt_id' => null, 'lease_until' => null, 'retry_at' => null, 'receipt' => null];
    }

    public function projection(Part $part): array
    {
        return $part->only(['version', 'epoch', 'state', 'current_attempt_id', 'lease_until', 'retry_at', 'receipt']);
    }

    private function base(array $proof): array
    {
        return ['format' => 'accounting.reconciliation-schedule-attempt-evidence.v1', 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'day_id' => $proof['day']->id, 'day_hash' => $proof['day']->integrity_hash, 'authorization_id' => $proof['grant']->id, 'authorization_hash' => $proof['grant']->integrity_hash, 'operation_key' => $proof['part']->operation_key, 'definition_hash' => $proof['part']->definition_hash];
    }

    private function failureProjection(array $before, string $raw, bool $retryable): array
    {
        $retry = $retryable && $before['epoch'] < 5;
        return [...$before, 'version' => $before['version'] + 1, 'state' => $retry ? 'retry' : 'failed', 'lease_until' => null, 'retry_at' => $retry ? Clock::raw(Clock::parse($raw)->modify('+' . min(1800, 60 * (2 ** min(5, $before['epoch'] - 1))) . ' seconds')) : null, 'receipt' => null];
    }

    private function transition(Event $event, array $before, array $proof): array
    {
        $at = Clock::parse($event->getRawOriginal('created_at')); $raw = Clock::raw($at); $e = $event->evidence;
        if (H::content($event->projection_before) !== H::content($before) || $event->partition_id !== $proof['part']->id || $event->version_before !== $before['version'] || $event->version_after !== $before['version'] + 1 || $event->getRawOriginal('updated_at') !== $raw || !hash_equals($event->integrity_hash, SH::attempt($event->getRawOriginal()))) { throw $this->invalid(); }
        if ($event->action === 'claimed') {
            $explicit = $e['explicit_retry'] ?? null;
            if (!is_bool($explicit) || $event->attempt_id !== null || $before['state'] === 'confirmed' || ($before['state'] === 'failed' && !$explicit) || ($before['state'] === 'running' && $at < Clock::parse($before['lease_until'])) || ($before['state'] === 'retry' && $at < Clock::parse($before['retry_at'])) || $before['epoch'] >= self::MAX_EPOCH || H::content($e) !== H::content([...$this->base($proof), 'explicit_retry' => $explicit, 'lease_seconds' => self::LEASE_SECONDS])) { throw $this->invalid(); }
            return [...$before, 'version' => $before['version'] + 1, 'epoch' => $before['epoch'] + 1, 'state' => 'running', 'current_attempt_id' => $event->id, 'lease_until' => Clock::raw($at->modify('+' . self::LEASE_SECONDS . ' seconds')), 'retry_at' => null, 'receipt' => null];
        }
        if ($before['state'] !== 'running' || $event->attempt_id !== $before['current_attempt_id'] || $at >= Clock::parse($before['lease_until'])) { throw $this->invalid(); }
        if ($event->action === 'confirmed') {
            $receipt = $e['receipt'] ?? null; $observed = $e['observed_at'] ?? null;
            if (!is_array($receipt) || !is_string($observed) || Clock::parse($observed) > $at || H::content($e) !== H::content([...$this->base($proof), 'observed_at' => $observed, 'receipt' => $receipt])) { throw $this->invalid(); }
            return [...$before, 'version' => $before['version'] + 1, 'state' => 'confirmed', 'lease_until' => null, 'retry_at' => null, 'receipt' => $receipt];
        }
        if ($event->action !== 'failed' || !is_string($e['code'] ?? null) || !preg_match('/^[A-Z][A-Z0-9_]{0,99}$/D', $e['code']) || !is_bool($e['retryable'] ?? null) || H::content($e) !== H::content([...$this->base($proof), 'code' => $e['code'], 'retryable' => $e['retryable']])) { throw $this->invalid(); }
        return $this->failureProjection($before, $raw, $e['retryable']);
    }

    public function verify(array $proof): array
    {
        DB::assertReadSnapshot(); $part = $proof['part']; $query = Event::where('partition_id', $part->id);
        if ((clone $query)->count() > self::MAX_EVENTS) { throw new ApiProblem('RECONCILIATION_SCHEDULE_ATTEMPT_LIMIT', 'El intervalo supera mil eventos de intentos. No se utilizó una historia parcial.', 413); }
        $projection = $this->initial(); $previous = null; $events = [];
        foreach ($query->orderBy('version_after')->get() as $event) {
            if ($event->previous_id !== $previous?->id || $event->previous_hash !== $previous?->integrity_hash || ($previous && $event->getRawOriginal('created_at') < $previous->getRawOriginal('created_at'))) { throw $this->invalid(); }
            $next = $this->transition($event, $projection, $proof);
            if (H::content($next) !== H::content($event->projection_after)) { throw $this->invalid(); }
            $projection = $next; $previous = $event; $events[] = $event;
        }
        if (H::content($projection) !== H::content($this->projection($part)) || $part->head_event_id !== $previous?->id || $part->head_hash !== $previous?->integrity_hash) { throw $this->invalid(); }
        return ['projection' => $projection, 'events' => $events, 'latest' => $previous];
    }

    private function append(array $proof, array $verified, string $action, array $specific): Part
    {
        $part = $proof['part']; $before = $verified['projection']; $raw = Clock::raw(Clock::now());
        if (count($verified['events']) >= self::MAX_EVENTS) { throw new ApiProblem('RECONCILIATION_SCHEDULE_ATTEMPT_LIMIT', 'El intervalo alcanzó el límite de intentos conservados.', 413); }
        $event = new Event(['id' => (string) Str::uuid(), 'partition_id' => $part->id, 'version_before' => $before['version'], 'version_after' => $before['version'] + 1, 'action' => $action, 'attempt_id' => $action === 'claimed' ? null : $before['current_attempt_id'], 'previous_id' => $verified['latest']?->id, 'previous_hash' => $verified['latest']?->integrity_hash, 'projection_before' => $before, 'projection_after' => [], 'evidence' => [...$this->base($proof), ...$specific], 'created_at' => $raw, 'updated_at' => $raw]);
        $event->forceFill(['organization_id' => $part->organization_id, 'company_id' => $part->company_id]);
        // Compute the expected transition with the eventual sealed timestamp.
        // The integrity digest itself is checked after setting projection_after.
        $after = match ($action) {
            'claimed' => [...$before, 'version' => $before['version'] + 1, 'epoch' => $before['epoch'] + 1, 'state' => 'running', 'current_attempt_id' => $event->id, 'lease_until' => Clock::raw(Clock::parse($raw)->modify('+' . self::LEASE_SECONDS . ' seconds')), 'retry_at' => null, 'receipt' => null],
            'confirmed' => [...$before, 'version' => $before['version'] + 1, 'state' => 'confirmed', 'lease_until' => null, 'retry_at' => null, 'receipt' => $specific['receipt']],
            'failed' => $this->failureProjection($before, $raw, $specific['retryable']),
        };
        $event->projection_after = $after; $event->integrity_hash = SH::attempt($event->getAttributes()); $event->save();
        $part->fill([...$after, 'head_event_id' => $event->id, 'head_hash' => $event->integrity_hash]); $part->save();
        $proof['part'] = $part->fresh(); $this->verify($proof);
        return $proof['part'];
    }

    public function claim(array $proof, bool $explicitRetry = false): ?array
    {
        $verified = $this->verify($proof); $p = $verified['projection']; $now = Clock::now();
        if ($p['state'] === 'confirmed' || ($p['state'] === 'failed' && !$explicitRetry) || ($p['state'] === 'running' && $now < Clock::parse($p['lease_until'])) || ($p['state'] === 'retry' && $now < Clock::parse($p['retry_at']))) { return null; }
        if ($p['epoch'] >= self::MAX_EPOCH) { throw new ApiProblem('RECONCILIATION_SCHEDULE_ATTEMPT_LIMIT', 'El intervalo alcanzó cien intentos. Revisa su evidencia antes de autorizar otro plan.', 413); }
        $row = $this->append($proof, $verified, 'claimed', ['explicit_retry' => $explicitRetry, 'lease_seconds' => self::LEASE_SECONDS]);
        return ['partition_id' => $row->id, 'attempt_id' => $row->current_attempt_id, 'epoch' => $row->epoch, 'operation_key' => $row->operation_key];
    }

    public function requireFence(array $proof, array $claim): array
    {
        $verified = $this->verify($proof); $p = $verified['projection'];
        if (($claim['partition_id'] ?? null) !== $proof['part']->id || ($claim['operation_key'] ?? null) !== $proof['part']->operation_key || ($claim['attempt_id'] ?? null) !== $p['current_attempt_id'] || ($claim['epoch'] ?? null) !== $p['epoch'] || $p['state'] !== 'running' || Clock::now() >= Clock::parse($p['lease_until'])) { throw new ApiProblem('RECONCILIATION_SCHEDULE_FENCE_LOST', 'Otro intento tomó el intervalo o venció la reserva. No se publicó esta captura.', 409); }
        return $verified;
    }

    public function confirm(array $proof, array $claim, array $receipt, \DateTimeInterface $observed): void
    {
        $verified = $this->requireFence($proof, $claim);
        $this->append($proof, $verified, 'confirmed', ['observed_at' => Clock::raw($observed), 'receipt' => $receipt]);
    }

    /** Only the current, still-live attempt may record its rolled-back failure. */
    public function fail(array $proof, array $claim, \Throwable $error): bool
    {
        try { $verified = $this->requireFence($proof, $claim); }
        catch (ApiProblem $e) { if ($e->errorCode === 'RECONCILIATION_SCHEDULE_FENCE_LOST') { return false; } throw $e; }
        $code = $error instanceof ApiProblem && preg_match('/^[A-Z][A-Z0-9_]{0,99}$/D', $error->errorCode) ? $error->errorCode : 'SCHEDULE_CAPTURE_FAILED';
        $this->append($proof, $verified, 'failed', ['code' => $code, 'retryable' => !($error instanceof ApiProblem)]);
        return true;
    }
}
