<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\{ReconciliationSchedule, ReconciliationScheduleAuthorization};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleHash as SH, ReconciliationScheduleClock as Clock};

/** Verify delegated authority from immutable events, never from a head alone. */
final class ReconciliationScheduleHistory
{
    public const MAX_AUTHORIZATIONS = 100;
    public const DEFINITION = 'accounting.reconciliation-schedule-authorization-definition.v1';

    public function invalid(): ApiProblem
    {
        return new ApiProblem('RECONCILIATION_SCHEDULE_INTEGRITY', 'La programación o su autorización no conservan la evidencia completa. Conserva la identidad del envío y revisa la recuperación.', 409);
    }

    private function same(mixed $a, mixed $b): bool { return H::content($a) === H::content($b); }
    private function tax(string $value): string { return preg_replace('/[^A-Z0-9]/', '', strtoupper($value)); }

    public function validateAuthorization(ReconciliationScheduleAuthorization $row): void
    {
        try {
            $d = $row->definition; $p = $row->request_payload; $operation = $row->evidence['operation'] ?? null;
            if (!hash_equals($row->integrity_hash, SH::authorization($row->getRawOriginal())) || !in_array($row->action, ['configure', 'revoke'], true) || $row->version_before < 1 || $row->version_after !== $row->version_before + 1 || $row->getRawOriginal('created_at') !== $row->getRawOriginal('updated_at')) { throw new \RuntimeException(); }
            if ($row->action === 'configure' && $row->version_after > self::MAX_AUTHORIZATIONS) { throw new \RuntimeException(); }
            if (!is_array($d) || count($d) !== 13 || ($d['format'] ?? null) !== self::DEFINITION || !preg_match('/^[a-f0-9]{64}$/D', $d['tenant_key'] ?? '') || ($d['authorization_kind'] ?? '') !== 'delegated_native_user' || ($d['execution_kind'] ?? '') !== 'delegated_schedule' || ($d['initiated_by'] ?? '') !== 'system' || ($d['observation_policy'] ?? '') !== 'current_state_at_observed_at' || ($d['independent_partition_snapshots'] ?? null) !== true || ($d['required_permissions'] ?? null) !== ['company', 'integration', 'audit']) { throw new \RuntimeException(); }
            $source = $d['source']; $actor = $d['delegated_user'];
            if (!is_array($source) || count($source) !== 3 || !preg_match('/^[1-9][0-9]{0,19}$/D', $source['id'] ?? '') || !is_string($source['name'] ?? null) || $source['name'] === '' || !is_string($source['tax_id'] ?? null) || !is_string($d['book_tax_id'] ?? null) || $this->tax($source['tax_id']) === '' || $this->tax($source['tax_id']) !== $this->tax($d['book_tax_id']) || !is_array($actor) || count($actor) !== 2 || !is_int($actor['id'] ?? null) || $actor['id'] < 1 || !is_string($actor['name'] ?? null) || $actor['name'] === '') { throw new \RuntimeException(); }
            Plan::validateAt($d['plan'], $d['effective_date']);
            if ($row->action === 'configure' && ($actor['id'] !== $row->authorized_by || $actor['name'] !== $row->authorized_by_name || $d['effective_date'] !== Clock::parse($row->getRawOriginal('created_at'))->setTimezone(new \DateTimeZone(Plan::TIMEZONE))->format('Y-m-d'))) { throw new \RuntimeException(); }
            if (!is_array($operation) || !is_string($operation['key'] ?? null) || !preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D', $operation['key']) || !$this->same($operation, ['key' => $operation['key'], 'action' => 'source.schedule.' . $row->action, 'user_id' => $row->authorized_by]) || ($row->evidence['no_financial_posting'] ?? null) !== true || mb_strlen($row->reason) < 10 || mb_strlen($row->reason) > 2000) { throw new \RuntimeException(); }
            if (($p['action'] ?? '') !== $row->action || ($p['version'] ?? null) !== $row->version_before || ($p['reason'] ?? null) !== $row->reason || ($p['consent'] ?? null) !== true) { throw new \RuntimeException(); }
            if ($row->action === 'configure') {
                if (count($p) !== 6 || !$this->same($p['plan'], $d['plan']) || $p['binding_hash'] !== H::content($source)) { throw new \RuntimeException(); }
            } elseif (count($p) !== 6 || !is_string($p['authorization_id'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $p['authorization_hash'] ?? '')) { throw new \RuntimeException(); }
        } catch (\Throwable) { throw $this->invalid(); }
    }

    /** Historical receipts verify only their prefix, independent of later grants. */
    public function chain(string $scheduleId, ?int $through = null): array
    {
        DB::assertReadSnapshot();
        $query = ReconciliationScheduleAuthorization::where('schedule_id', $scheduleId)->when($through !== null, fn($q) => $q->where('version_after', '<=', $through));
        if ((clone $query)->count() > self::MAX_AUTHORIZATIONS) { throw new ApiProblem('RECONCILIATION_SCHEDULE_HISTORY_LIMIT', 'La programación supera cien decisiones conservadas. No se utilizó una historia parcial.', 413); }
        $version = 1; $previous = null; $configuration = null; $state = 'unconfigured'; $events = [];
        foreach ($query->orderBy('version_after')->get() as $row) {
            $this->validateAuthorization($row);
            if ($row->version_before !== $version || $row->previous_id !== $previous?->id || $row->previous_hash !== $previous?->integrity_hash) { throw $this->invalid(); }
            if ($row->action === 'configure') { $configuration = $row; $state = 'active'; }
            else {
                if ($state !== 'active' || !$configuration || !$this->same($row->definition, $configuration->definition) || $row->request_payload['authorization_id'] !== $configuration->id || $row->request_payload['authorization_hash'] !== $configuration->integrity_hash) { throw $this->invalid(); }
                $state = 'revoked';
            }
            $events[] = $row; $version = $row->version_after; $previous = $row;
        }
        if ($through !== null && $version !== $through) { throw $this->invalid(); }
        return ['version' => $version, 'state' => $state, 'latest' => $previous, 'configuration' => $configuration, 'events' => $events];
    }

    public function head(bool $create = false): array
    {
        DB::assertReadSnapshot();
        $head = ReconciliationSchedule::first();
        if (!$head) {
            if (ReconciliationScheduleAuthorization::exists()) { throw $this->invalid(); }
            if ($create) { $head = ReconciliationSchedule::create([]); }
            return ['model' => $head, 'version' => 1, 'state' => 'unconfigured', 'latest' => null, 'configuration' => null, 'events' => []];
        }
        $chain = $this->chain($head->id);
        if ($head->version !== $chain['version'] || $head->state !== $chain['state'] || $head->authorization_id !== $chain['latest']?->id || $head->authorization_hash !== $chain['latest']?->integrity_hash || ($head->version === 1 && ($head->last_day_id !== null || $head->last_day_hash !== null))) { throw $this->invalid(); }
        return ['model' => $head, ...$chain];
    }

    public function metadata(ReconciliationScheduleAuthorization $row): array
    {
        return [...$row->only(['id', 'schedule_id', 'action', 'version_before', 'version_after', 'authorized_by', 'authorized_by_name', 'reason', 'integrity_hash']), 'operation_key' => $row->evidence['operation']['key'], 'definition' => $row->definition, 'created_at' => Clock::iso($row->getRawOriginal('created_at'))];
    }
}
