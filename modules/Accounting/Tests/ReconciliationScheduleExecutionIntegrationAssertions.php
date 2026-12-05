<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, ReconciliationSchedulePlan as Plan};
use Modules\Accounting\Models\{ReconciliationRun, ReconciliationPage, ReconciliationTask, ReconciliationSchedule, ReconciliationScheduleAuthorization as Grant, ReconciliationScheduleDay as Day, ReconciliationSchedulePartition as Part, ReconciliationScheduleAttemptEvent as Event, OperationResult, JournalEntry, SourceDocument, SourceVersion};
use Modules\Accounting\Services\{ReconciliationScheduleGrantService, ReconciliationScheduleHistory, ReconciliationScheduleDayService, ReconciliationScheduleAttemptService, ReconciliationScheduleRuntime, ReconciliationScheduleExecutor, ReconciliationScheduleJournalService, ReconciliationService, OperationService};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleHash as SH, ReconciliationScheduleClock as Clock};

trait ReconciliationScheduleExecutionIntegrationAssertions
{
    private function scheduleExecutionFixture(array $plan = []): array
    {
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:00:00Z'));
        $input = $this->scheduleGrantFixture(); $input['plan'] = [...$input['plan'], 'recent_months' => 1, ...$plan];
        $grant = app(ReconciliationScheduleGrantService::class)->decide(1, 'configure', $input, $this->admin->id, 'execution-grant-' . Str::uuid());
        return compact('input', 'grant');
    }

    private function scheduleMonthlyPart(): Part { return Part::where('scope_key', 'month:2026-11')->firstOrFail(); }

    private function restoredIncompleteScheduleDay(Grant $grant, string $slot, ?Day $previous = null): Day
    {
        $parts = array_map(fn($scope) => ['id' => (string) Str::uuid(), ...$scope, 'operation_key' => Plan::operationKey($grant->definition['tenant_key'], $grant->organization_id, $grant->company_id, $grant->id, $grant->integrity_hash, $slot, $scope['key'])], Plan::partitions($grant->definition['plan'], $slot));
        $definition = ['format' => ReconciliationScheduleDayService::FORMAT, 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'tenant_key' => $grant->definition['tenant_key'], 'slot_date' => $slot, 'scheduled_for' => Plan::scheduledAt($grant->definition['plan'], $slot)->format(\DateTimeInterface::ATOM), 'state_basis' => 'current_state_at_observed_at', 'independent_partition_snapshots' => true, 'parts' => $parts];
        $raw = Clock::raw(Clock::now()); $day = new Day(['id' => (string) Str::uuid(), 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'sequence' => ($previous?->sequence ?? 0) + 1, 'slot_date' => $slot, 'previous_id' => $previous?->id, 'previous_hash' => $previous?->integrity_hash, 'definition' => $definition, 'created_at' => $raw, 'updated_at' => $raw]);
        $day->forceFill(['organization_id' => $grant->organization_id, 'company_id' => $grant->company_id]); $day->integrity_hash = SH::day($day->getAttributes()); $day->save();
        $first = $parts[0]; Part::create(['id' => $first['id'], 'day_id' => $day->id, 'authorization_id' => $grant->id, 'scope_key' => $first['key'], 'from_date' => $first['from'], 'to_date' => $first['to'], 'operation_key' => $first['operation_key'], 'definition_hash' => H::content($first)]);
        $head = ReconciliationSchedule::firstOrFail(); $head->last_day_id = $day->id; $head->last_day_hash = $day->integrity_hash; $head->save();
        return $day;
    }

    public function test_schedule_execution_prefix_cache_is_local_to_the_snapshot_and_excludes_rolled_back_savepoints(): void
    {
        $fixture = $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class);
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-20T13:00:00Z')); $engine->plan(3);
        $grant = Grant::findOrFail($fixture['grant']['authorization_id']); $service = app(ReconciliationScheduleDayService::class); $reads = 0; $measuring = false;
        DB::listen(function ($event) use (&$reads, &$measuring) { if ($measuring && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'from "accounting_reconciliation_schedule_partitions"')) { ++$reads; } });
        app(ReconciliationScheduleRuntime::class)->locked(function ($observed) use ($grant, $service, &$reads, &$measuring) {
            $measuring = true; $initial = $service->prefix($grant); $this->assertCount(3, $initial); $this->assertSame(3, $reads);
            $id = $initial[0]->id; $initial[0]->id = (string) Str::uuid(); $reads = 0;
            $this->assertSame($id, $service->prefix($grant, 1)[0]->id); $this->assertSame(0, $reads);
            try {
                DB::transaction(function () use ($service, $observed, $grant) {
                    $service->plan(app(ReconciliationScheduleHistory::class)->head(), $observed, 1);
                    $this->assertCount(4, $service->prefix($grant));
                    throw new \RuntimeException('Revertir exclusivamente este savepoint ficticio.');
                });
            } catch (\RuntimeException $e) { $this->assertStringContainsString('savepoint ficticio', $e->getMessage()); }
            $this->assertCount(3, $service->prefix($grant));
            $service->plan(app(ReconciliationScheduleHistory::class)->head(), $observed, 1); $reads = 0;
            $this->assertCount(4, $service->prefix($grant)); $this->assertSame(4, $reads); $measuring = false;
        });
        $reads = 0; $measuring = true; $this->assertCount(4, DB::readSnapshot(fn() => $service->prefix($grant))); $measuring = false;
        $this->assertSame(4, $reads, 'Un COMMIT descarta toda prueba del snapshot anterior.');
        try { app(CompanyContext::class)->run($this->b, fn() => DB::readSnapshot(fn() => $service->prefix($grant))); $this->fail('La prueba de otro libro no se reutiliza.'); }
        catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_DAY_INTEGRITY', $e->errorCode); }
    }

    public function test_schedule_execution_confirmed_history_scans_grow_linearly_without_skipping_receipt_verification(): void
    {
        $this->scheduleExecutionFixture(['recent_months' => 0]); $engine = app(ReconciliationScheduleExecutor::class);
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-20T13:00:00Z')); $first = $engine->tick(7, 100);
        $this->assertSame(['confirmed'], array_values(array_unique(array_column($first['results'], 'status')))); $this->assertSame(4, ReconciliationRun::count());
        $reads = 0; $measuring = false;
        DB::listen(function ($event) use (&$reads, &$measuring) { if ($measuring && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'from "accounting_reconciliation_schedule_partitions"') && str_contains($event->sql, '"day_id" =')) { ++$reads; } });
        $measuring = true; $this->assertSame([], $engine->candidates(100)); $measuring = false; $small = $reads;
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-24T13:00:00Z')); $second = $engine->tick(7, 100);
        $this->assertSame(['confirmed'], array_values(array_unique(array_column($second['results'], 'status')))); $this->assertSame(8, ReconciliationRun::count());
        $reads = 0; $measuring = true; $this->assertSame([], $engine->candidates(100)); $measuring = false;
        $this->assertGreaterThan(0, $small); $this->assertGreaterThan($small, $reads);
        $this->assertLessThanOrEqual($small * 2 + 2, $reads, 'Duplicar la historia no vuelve a validar prefijos para cada recibo.');
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_schedule_execution_earlier_receipt_survives_an_incomplete_later_day_but_scans_fail_closed(): void
    {
        $fixture = $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart();
        $claim = $engine->claim($part->id); $result = $engine->execute($claim); $this->assertSame('confirmed', $result['status']);
        $day = Day::firstOrFail(); $this->restoredIncompleteScheduleDay(Grant::findOrFail($fixture['grant']['authorization_id']), '2026-11-18', $day);
        // Even a failed full scan in this same snapshot cannot poison the
        // independent prefix needed to recover the earlier committed receipt.
        DB::readSnapshot(function () use ($engine, $claim, $result) {
            try { $engine->candidates(); $this->fail('No se omite la definición parcial posterior.'); }
            catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_DAY_INTEGRITY', $e->errorCode); }
            $this->assertSame($result['receipt'], app(OperationService::class)->status($this->admin->id, 'source.reconcile.scheduled', $claim['operation_key'])['result']);
        });
        $this->assertSame($result['receipt'], app(OperationService::class)->status($this->admin->id, 'source.reconcile.scheduled', $claim['operation_key'])['result']);
    }

    public function test_schedule_execution_seals_complete_contiguous_days_without_repeating_month_partitions(): void
    {
        $this->scheduleExecutionFixture(['recent_months' => 2, 'historical_months' => ['2026-10']]);
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-20T13:00:00Z')); $engine = app(ReconciliationScheduleExecutor::class);
        $this->assertCount(3, $engine->plan(3)); $this->assertSame(3, Day::count()); $this->assertSame(9, Part::count());
        $this->assertCount(1, $engine->plan(3)); $this->assertSame(['2026-11-17', '2026-11-18', '2026-11-19', '2026-11-20'], Day::orderBy('sequence')->get()->map(fn($d) => $d->getRawOriginal('slot_date'))->all());
        $this->assertSame([], $engine->plan(3)); $this->assertSame(12, Part::count());
        $day = Day::orderBy('sequence')->firstOrFail(); $this->assertCount(3, $day->definition['parts']);
        $this->assertSame(['day:2026-11-16', 'month:2026-10', 'month:2026-11'], array_column($day->definition['parts'], 'key'));
        $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, JournalEntry::count());
        try { DB::table($day->getTable())->where('id', $day->id)->update(['definition' => '{}']); $this->fail('No se modifica la definición diaria.'); }
        catch (\Illuminate\Database\QueryException $e) { $this->assertSame('45000', $e->errorInfo[0]); }
        DB::table('accounting_reconciliation_schedules')->where('id', $day->schedule_id)->update(['last_day_id' => $day->id, 'last_day_hash' => $day->integrity_hash]);
        try { $engine->plan(); $this->fail('Una proyección atrasada no omite las fechas conservadas.'); }
        catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_DAY_INTEGRITY', $e->errorCode); }
    }

    public function test_schedule_execution_confirms_capture_and_attempt_atomically_with_explicit_system_provenance(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart();
        $before = [JournalEntry::count(), SourceDocument::count(), SourceVersion::count()];
        $claim = $engine->claim($part->id); $this->assertNotNull($claim); $this->assertSame('running', $part->fresh()->state); $this->assertSame(0, ReconciliationRun::count());
        $result = $engine->execute($claim); $this->assertSame('confirmed', $result['status'], json_encode($result));
        $receipt = $result['receipt']; $this->assertSame('system', $receipt['execution']['initiated_by']); $this->assertSame('delegated_schedule', $receipt['execution']['kind']);
        $this->assertSame($claim['attempt_id'], $receipt['execution']['attempt_id']); $this->assertSame(21600, $receipt['execution']['delay_seconds']);
        $this->assertTrue($receipt['execution']['delayed']); $this->assertSame('2026-11-17T09:00:00-04:00', $receipt['execution']['observed_at']);
        $cut = app(ReconciliationService::class)->show($receipt['run_id']); $this->assertSame(1, $cut['manifest']['record_count']); $this->assertFalse($cut['manifest']['comparison_complete']);
        $this->assertSame('delegated_schedule', app(ReconciliationService::class)->listing([])['data'][0]['execution_kind']);
        $this->assertSame('2026-11-17 09:00:00', $cut['manifest']['snapshot']['started_at']);
        $this->assertSame('confirmed', $part->fresh()->state); $this->assertSame(2, Event::where('partition_id', $part->id)->count());
        $this->assertSame($before, [JournalEntry::count(), SourceDocument::count(), SourceVersion::count()]);
        $operation = OperationResult::where('operation_key', $claim['operation_key'])->firstOrFail();
        $this->assertArrayNotHasKey('attempt_id', $operation->request_payload['execution']); $this->assertArrayNotHasKey('observed_at', $operation->request_payload['execution']);
        $this->assertSame($receipt, app(OperationService::class)->status($this->admin->id, 'source.reconcile.scheduled', $claim['operation_key'])['result']);
        $this->assertSame($receipt, $engine->execute($claim)['receipt']); $this->assertNull($engine->claim($part->id)); $this->assertSame(1, ReconciliationRun::count());
        try { app(OperationService::class)->cancel($this->admin->id, 'source.reconcile.scheduled', $claim['operation_key'], 'No crear una identidad cancelada contra el programador.'); $this->fail('La cola automática no se cancela mediante otro envío.'); }
        catch (ApiProblem $e) { $this->assertSame('SCHEDULED_OPERATION_NOT_CANCELLABLE', $e->errorCode); }
    }

    public function test_schedule_execution_failure_rolls_back_publication_and_retries_with_the_same_operation_identity(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id); $armed = true;
        DB::listen(function ($event) use (&$armed) { if ($armed && str_starts_with(strtolower($event->sql), 'insert into ') && str_contains($event->sql, 'accounting_audit_events')) { $armed = false; throw new \RuntimeException('Auditoría de captura ficticia interrumpida.'); } });
        $failed = $engine->execute($claim); $this->assertSame('failed', $failed['status']); $this->assertTrue($failed['failure_recorded']);
        $this->assertSame('retry', $part->fresh()->state); $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, ReconciliationPage::count()); $this->assertSame(0, ReconciliationTask::count());
        $this->assertSame(0, OperationResult::where('action', 'source.reconcile.scheduled')->count()); $this->assertSame(2, Event::where('partition_id', $part->id)->count());
        $this->assertNull($engine->claim($part->id)); Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:01:01Z'));
        $second = $engine->claim($part->id); $this->assertSame(2, $second['epoch']); $this->assertSame($claim['operation_key'], $second['operation_key']);
        $this->assertSame('confirmed', $engine->execute($second)['status']); $this->assertSame(1, ReconciliationRun::count()); $this->assertSame(4, Event::where('partition_id', $part->id)->count());
    }

    public function test_schedule_execution_supersedes_an_expired_lease_and_fences_the_old_worker_before_any_publication(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $first = $engine->claim($part->id);
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:05:01Z')); $second = $engine->claim($part->id);
        $this->assertSame(2, $second['epoch']); $this->assertSame($first['operation_key'], $second['operation_key']); $this->assertNotSame($first['attempt_id'], $second['attempt_id']);
        $old = $engine->execute($first); $this->assertSame('uncertain', $old['status']); $this->assertFalse($old['failure_recorded']);
        $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(2, Event::where('partition_id', $part->id)->count()); $this->assertSame($second['attempt_id'], $part->fresh()->current_attempt_id);
        $result = $engine->execute($second); $this->assertSame('confirmed', $result['status']); $this->assertSame($second['attempt_id'], $result['receipt']['execution']['attempt_id']);
        $this->assertSame($result['receipt'], $engine->execute($first)['receipt']); $this->assertSame(1, ReconciliationRun::count()); $this->assertSame(3, Event::where('partition_id', $part->id)->count());
    }

    public function test_schedule_execution_lease_expiry_during_source_read_rolls_back_every_published_object(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id); $armed = true;
        DB::listen(function ($event) use (&$armed) { if ($armed && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'from "documents"') && str_contains($event->sql, 'between')) { $armed = false; Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:05:01Z')); } });
        $result = $engine->execute($claim); $this->assertFalse($armed); $this->assertSame('uncertain', $result['status']);
        $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, ReconciliationPage::count()); $this->assertSame(0, ReconciliationTask::count()); $this->assertSame(0, OperationResult::where('action', 'source.reconcile.scheduled')->count());
        $this->assertSame('running', $part->fresh()->state); $this->assertSame(1, Event::where('partition_id', $part->id)->count());
        $next = $engine->claim($part->id); $this->assertSame($claim['operation_key'], $next['operation_key']); $this->assertSame('confirmed', $engine->execute($next)['status']);
    }

    public static function revokedScheduledAuthority(): array { return [['revoked'], ['reconfigured'], ['locked'], ['roles'], ['book'], ['source']]; }

    /** @dataProvider revokedScheduledAuthority */
    public function test_schedule_execution_rechecks_authority_after_a_persisted_claim_without_moving_financial_data(string $change): void
    {
        $fixture = $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id);
        if ($change === 'revoked') { app(ReconciliationScheduleGrantService::class)->decide(2, 'revoke', ['authorization_id' => $fixture['grant']['authorization_id'], 'authorization_hash' => $fixture['grant']['authorization_hash'], 'reason' => 'Revocar antes de ejecutar la captura ficticia.', 'consent' => true], $this->admin->id, 'revoke-claimed-' . Str::uuid()); }
        if ($change === 'reconfigured') { app(ReconciliationScheduleGrantService::class)->decide(2, 'configure', [...$fixture['input'], 'reason' => 'Otro plan reemplaza expresamente la autorización ficticia.'], $this->admin->id, 'replace-claimed-' . Str::uuid()); }
        if ($change === 'locked') { DB::table('users')->where('id', $this->admin->id)->update(['locked' => true]); }
        if ($change === 'roles') { DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['auditor'])]); }
        if ($change === 'book') { $this->a->active = false; $this->a->save(); }
        if ($change === 'source') { DB::table('companies')->where('id', app(CompanyContext::class)->company()->settings['source_company_id'])->update(['name' => 'Origen cambiado después de la reserva ficticia']); }
        try {
            $result = $engine->execute($claim); $this->assertSame('failed', $result['status'], json_encode($result)); $this->assertTrue($result['failure_recorded']);
            $this->assertSame('failed', $part->fresh()->state); $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, JournalEntry::count());
            $this->assertSame(0, OperationResult::where('action', 'source.reconcile.scheduled')->count());
        } finally { DB::table('users')->where('id', $this->admin->id)->update(['locked' => false]); }
    }

    public function test_schedule_execution_does_not_trust_a_confirmed_projection_or_a_foreign_partition_event(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id); $first = Event::where('id', $claim['attempt_id'])->firstOrFail();
        $other = Part::where('id', '!=', $part->id)->firstOrFail();
        DB::table($other->getTable())->where('id', $other->id)->update(['version' => 2, 'epoch' => 1, 'state' => 'running', 'current_attempt_id' => $first->id, 'head_event_id' => $first->id, 'head_hash' => $first->integrity_hash, 'lease_until' => $part->fresh()->lease_until]);
        try { $engine->candidates(); $this->fail('La FK permite otro evento de la misma empresa, su cadena no.'); }
        catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_ATTEMPT_INTEGRITY', $e->errorCode); }
        $this->assertSame(0, ReconciliationRun::count());
    }

    public function test_schedule_execution_rejects_another_partitions_confirmed_receipt_during_scan_and_recovery(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart();
        $good = $engine->execute($engine->claim($part->id)); $this->assertSame('confirmed', $good['status'], json_encode($good));
        $other = Part::where('id', '!=', $part->id)->firstOrFail(); $claim = $engine->claim($other->id);
        app(ReconciliationScheduleRuntime::class)->locked(function ($observed) use ($other, $claim, $good) {
            $days = app(ReconciliationScheduleDayService::class); $proof = $days->partition($other->id); $payload = $days->payload($proof);
            // A restored cache can be INSERTed while all immutable triggers stay
            // enabled. Its valid local chain still cannot certify another cut.
            app(ReconciliationScheduleAttemptService::class)->confirm($proof, $claim, $good['receipt'], $observed);
            OperationResult::create(['user_id' => $this->admin->id, 'action' => 'source.reconcile.scheduled', 'operation_key' => $claim['operation_key'], 'content_hash' => hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'request_payload' => $payload, 'state' => 'confirmed', 'result' => $good['receipt']]);
        });
        foreach ([fn() => $engine->candidates(), fn() => app(OperationService::class)->status($this->admin->id, 'source.reconcile.scheduled', $claim['operation_key'])] as $read) {
            try { $read(); $this->fail('Un recibo íntegro de otro intervalo no cubre este envío.'); }
            catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_RECEIPT_INTEGRITY', $e->errorCode); }
        }
        $this->assertSame(1, ReconciliationRun::count());
    }

    public function test_schedule_execution_keeps_utc_control_and_caracas_observation_when_the_worker_timezone_differs(): void
    {
        $this->scheduleExecutionFixture(); $timezone = date_default_timezone_get(); date_default_timezone_set('Asia/Tokyo');
        try {
            $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id);
            $this->assertSame('2026-11-17 13:05:00', $part->fresh()->lease_until);
            $result = $engine->execute($claim); $this->assertSame('confirmed', $result['status'], json_encode($result));
            $cut = app(ReconciliationService::class)->show($result['receipt']['run_id']);
            $this->assertSame('2026-11-17T09:00:00-04:00', $cut['captured_at']);
            $this->assertSame('2026-11-17T09:00:00-04:00', $cut['manifest']['execution']['observed_at']);
            $this->assertSame('2026-11-17 13:00:00', Event::where('id', $claim['attempt_id'])->firstOrFail()->getRawOriginal('created_at'));
        } finally { date_default_timezone_set($timezone); }
    }

    public function test_schedule_execution_book_level_blocking_diagnostic_is_durable_deduplicated_and_never_attributes_a_human_click(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class);
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['auditor'])]);
        try { $engine->tick(); $this->fail('La cuenta ya no autoriza la ejecución.'); }
        catch (ApiProblem $e) { $error = $e; }
        $one = $engine->recordBlocked($error); Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:01:00Z')); $two = $engine->recordBlocked($error);
        $this->assertSame($one, $two); $row = DB::table('accounting_audit_events')->where('id', $one['id'])->first(); $payload = json_decode($row->payload, true);
        $this->assertNull($row->user_id); $this->assertSame('system', $payload['initiated_by']); $this->assertSame('FORBIDDEN_ACTION', $payload['code']);
        $this->assertSame(1, DB::table('accounting_audit_events')->where('company_id', $this->a->id)->where('action', 'source.schedule_blocked')->count());
        $this->assertSame(0, Day::count()); $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, JournalEntry::count());
    }

    public function test_schedule_execution_accountant_can_request_a_manual_cut_without_receiving_administration_permissions(): void
    {
        $this->scheduleExecutionFixture();
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['accountant'])]);
        $receipt = app(ReconciliationService::class)->capture(['from' => '2026-11-01', 'to' => '2026-11-30'], $this->admin->id, 'accountant-on-demand-' . Str::uuid());
        $cut = app(ReconciliationService::class)->show($receipt['run_id']); $this->assertArrayNotHasKey('execution', $cut['manifest']); $this->assertArrayNotHasKey('execution', $receipt);
        $this->assertSame('on_demand', app(ReconciliationService::class)->listing([])['data'][0]['execution_kind']);
        foreach (['company', 'integration'] as $permission) {
            try { app(\Modules\Accounting\Domain\Permissions::class)->require($this->admin, $permission); $this->fail('Solicitar un corte no concede administración.'); }
            catch (ApiProblem $e) { $this->assertSame('FORBIDDEN_ACTION', $e->errorCode); }
        }
        $this->assertSame(1, ReconciliationRun::count()); $this->assertSame(0, JournalEntry::count());
    }

    public function test_schedule_execution_rejects_an_incomplete_restored_day_instead_of_treating_its_remaining_part_as_complete(): void
    {
        $fixture = $this->scheduleExecutionFixture(); $grant = \Modules\Accounting\Models\ReconciliationScheduleAuthorization::findOrFail($fixture['grant']['authorization_id']); $slot = '2026-11-17';
        $parts = array_map(fn($scope) => ['id' => (string) Str::uuid(), ...$scope, 'operation_key' => Plan::operationKey($grant->definition['tenant_key'], $grant->organization_id, $grant->company_id, $grant->id, $grant->integrity_hash, $slot, $scope['key'])], Plan::partitions($grant->definition['plan'], $slot));
        $definition = ['format' => ReconciliationScheduleDayService::FORMAT, 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'tenant_key' => $grant->definition['tenant_key'], 'slot_date' => $slot, 'scheduled_for' => Plan::scheduledAt($grant->definition['plan'], $slot)->format(\DateTimeInterface::ATOM), 'state_basis' => 'current_state_at_observed_at', 'independent_partition_snapshots' => true, 'parts' => $parts];
        $raw = Clock::raw(Clock::now()); $day = new Day(['id' => (string) Str::uuid(), 'schedule_id' => $grant->schedule_id, 'authorization_id' => $grant->id, 'authorization_hash' => $grant->integrity_hash, 'sequence' => 1, 'slot_date' => $slot, 'definition' => $definition, 'created_at' => $raw, 'updated_at' => $raw]);
        $day->forceFill(['organization_id' => $grant->organization_id, 'company_id' => $grant->company_id]); $day->integrity_hash = SH::day($day->getAttributes()); $day->save();
        $first = $parts[0]; Part::create(['id' => $first['id'], 'day_id' => $day->id, 'authorization_id' => $grant->id, 'scope_key' => $first['key'], 'from_date' => $first['from'], 'to_date' => $first['to'], 'operation_key' => $first['operation_key'], 'definition_hash' => H::content($first)]);
        $head = ReconciliationSchedule::firstOrFail(); $head->last_day_id = $day->id; $head->last_day_hash = $day->integrity_hash; $head->save();
        foreach ([fn() => app(ReconciliationScheduleExecutor::class)->plan(), fn() => app(ReconciliationScheduleExecutor::class)->candidates()] as $read) {
            try { $read(); $this->fail('Un conjunto restaurado parcial no cubre el día.'); }
            catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_DAY_INTEGRITY', $e->errorCode); }
        }
        $this->assertSame(0, ReconciliationRun::count());
    }

    public function test_schedule_execution_journal_verifies_all_expected_parts_and_preserves_prior_grants_without_certifying_reconciliation(): void
    {
        $fixture = $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $journal = app(ReconciliationScheduleJournalService::class);
        $day = Day::firstOrFail(); $month = $this->scheduleMonthlyPart(); $engine->execute($engine->claim($month->id));
        $list = $journal->listing(); $this->assertSame(1, $list['total']); $this->assertSame(1, $list['data'][0]['counts']['confirmed']); $this->assertFalse($list['data'][0]['complete']); $this->assertFalse($list['data'][0]['full_capture_evidence_checked']);
        $detail = $journal->show($day->id); $this->assertSame(2, $detail['day']['expected_partitions']); $this->assertFalse($detail['day']['complete']); $this->assertFalse($detail['comparison_complete']);
        $daily = Part::where('id', '!=', $month->id)->firstOrFail(); $engine->execute($engine->claim($daily->id));
        $detail = $journal->show($day->id); $this->assertTrue($detail['day']['complete']); $this->assertTrue($detail['day']['full_capture_evidence_checked']); $this->assertSame('confirmed', $detail['day']['state']); $this->assertFalse($detail['comparison_complete']);
        $this->assertNull($journal->listing()['data'][0]['complete']); $this->assertSame('recorded', $journal->listing()['data'][0]['state']);
        app(ReconciliationScheduleGrantService::class)->decide(2, 'configure', $fixture['input'], $this->admin->id, 'new-journal-grant-' . Str::uuid());
        $this->assertSame(0, $journal->listing()['total']); $this->assertSame(1, $journal->listing($fixture['grant']['authorization_id'])['total']);
        $this->assertTrue($journal->show($day->id)['day']['complete']); $this->assertSame(0, JournalEntry::count());
    }

    public function test_schedule_execution_journal_never_reads_a_foreign_company_day_or_grant(): void
    {
        $fixture = $this->scheduleExecutionFixture(); app(ReconciliationScheduleExecutor::class)->plan(); $day = Day::firstOrFail();
        foreach ([fn() => app(ReconciliationScheduleJournalService::class)->show($day->id), fn() => app(ReconciliationScheduleJournalService::class)->listing($fixture['grant']['authorization_id'])] as $read) {
            try { app(CompanyContext::class)->run($this->b, $read); $this->fail('El historial pertenece a otra empresa.'); }
            catch (ApiProblem $e) { $this->assertSame(404, $e->status); }
        }
    }
}
