<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{ReconciliationScheduleDay as Day, ReconciliationScheduleAuthorization as Grant};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationScheduleClock as Clock};

final class ReconciliationScheduleJournalService
{
    private function describe(Day $day, Grant $grant, bool $full): array
    {
        $proof = app(ReconciliationScheduleDayService::class)->validate($day, $grant); $parts = []; $counts = ['pending' => 0, 'running' => 0, 'lease_expired' => 0, 'retry' => 0, 'failed' => 0, 'confirmed' => 0]; $now = Clock::now();
        foreach ($proof['definition']['parts'] as $definition) {
            $partProof = [...$proof, 'part' => $proof['parts']->get($definition['id']), 'part_definition' => $definition]; $row = $partProof['part'];
            $state = app(ReconciliationScheduleAttemptService::class)->verify($partProof); $p = $state['projection'];
            $status = $p['state'] === 'running' && $now >= Clock::parse($p['lease_until']) ? 'lease_expired' : $p['state']; ++$counts[$status];
            $receipt = $full && $p['state'] === 'confirmed' ? app(ReconciliationScheduleExecutor::class)->storedReceipt($partProof) : null;
            if ($full) {
                $events = array_map(fn($event) => ['id' => $event->id, 'action' => $event->action, 'attempt_id' => $event->attempt_id, 'epoch' => $event->projection_after['epoch'], 'created_at' => Clock::iso($event->getRawOriginal('created_at')), 'code' => $event->evidence['code'] ?? null, 'retryable' => $event->evidence['retryable'] ?? null], $state['events']);
                $parts[] = ['id' => $row->id, 'scope_key' => $row->scope_key, 'from' => $definition['from'], 'to' => $definition['to'], 'operation_key' => $row->operation_key, 'version' => $row->version, 'epoch' => $row->epoch, 'state' => $status, 'lease_until' => $row->lease_until ? Clock::iso($row->lease_until) : null, 'retry_at' => $row->retry_at ? Clock::iso($row->retry_at) : null, 'last_error' => $state['latest']?->evidence['code'] ?? null, 'receipt' => $receipt, 'events' => $events, 'integrity' => 'verified'];
            }
        }
        $expected = count($proof['definition']['parts']); $complete = $counts['confirmed'] === $expected;
        $state = $complete ? ($full ? 'confirmed' : 'recorded') : (($counts['failed'] || $counts['lease_expired']) ? 'attention' : ($counts['running'] ? 'running' : ($counts['retry'] ? 'retry' : 'pending')));
        return ['id' => $day->id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'sequence' => $day->sequence, 'slot_date' => $day->getRawOriginal('slot_date'), 'scheduled_for' => $proof['definition']['scheduled_for'], 'integrity_hash' => $day->integrity_hash, 'integrity' => $full ? 'verified' : 'control_verified', 'state' => $state, 'expected_partitions' => $expected, 'counts' => $counts, 'complete' => $complete ? ($full ? true : null) : false, 'full_capture_evidence_checked' => $full, 'parts' => $parts, 'comparison_complete' => false];
    }

    public function listing(?string $authorization = null, int $page = 1): array
    {
        if ($page < 1 || $page > 10000) { throw new ApiProblem('RECONCILIATION_SCHEDULE_PAGE', 'La página del historial no es válida.'); }
        return DB::readSnapshot(function () use ($authorization, $page) {
            if ($authorization === null) { $grant = app(ReconciliationScheduleHistory::class)->head()['configuration']; }
            else {
                $grant = Grant::find($authorization);
                if (!$grant || $grant->action !== 'configure') { throw new ApiProblem('RECONCILIATION_SCHEDULE_GRANT_NOT_FOUND', 'La autorización no pertenece a este libro.', 404); }
                $grant = app(ReconciliationScheduleDayService::class)->grant($grant->id, $grant->integrity_hash);
            }
            $days = $grant ? app(ReconciliationScheduleDayService::class)->prefix($grant) : [];
            $rows = array_slice(array_reverse($days), ($page - 1) * 10, 10);
            return ['company_id' => app(CompanyContext::class)->id(), 'authorization_id' => $grant?->id, 'page' => $page, 'last_page' => max(1, (int) ceil(count($days) / 10)), 'total' => count($days), 'data' => array_map(fn($day) => $this->describe($day, $grant, false), $rows), 'comparison_complete' => false];
        });
    }

    public function show(string $id): array
    {
        return DB::readSnapshot(function () use ($id) {
            $day = Day::find($id);
            if (!$day) { throw new ApiProblem('RECONCILIATION_SCHEDULE_DAY_NOT_FOUND', 'La fecha no pertenece a este libro.', 404); }
            $service = app(ReconciliationScheduleDayService::class); $grant = $service->grant($day->authorization_id, $day->authorization_hash); $prefix = $service->prefix($grant, $day->sequence);
            if (($prefix[count($prefix) - 1] ?? null)?->id !== $day->id) { throw $service->invalid(); }
            return ['company_id' => app(CompanyContext::class)->id(), 'day' => $this->describe($day, $grant, true), 'delegated_user' => $grant->definition['delegated_user'], 'execution_kind' => 'delegated_schedule', 'initiated_by' => 'system', 'comparison_complete' => false];
        });
    }
}
