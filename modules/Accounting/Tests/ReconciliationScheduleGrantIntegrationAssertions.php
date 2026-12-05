<?php

namespace Modules\Accounting\Tests;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{JournalEntry, OperationResult, ReconciliationRun, ReconciliationSchedule, ReconciliationScheduleAuthorization, SourceDocument, SourceVersion};
use Modules\Accounting\Services\{OperationService, ReconciliationScheduleGrantService, ReconciliationScheduleHistory, SecurityService};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H, ReconciliationScheduleHash as SH};

trait ReconciliationScheduleGrantIntegrationAssertions
{
    private function scheduleGrantFixture(): array
    {
        $this->nativeSourceFixture();
        $view = app(ReconciliationScheduleGrantService::class)->view();
        return ['binding_hash' => $view['binding']['hash'], 'plan' => ['daily_time' => '03:00', 'include_previous_day' => true, 'recent_months' => 0, 'historical_months' => []], 'reason' => 'Autorizar la observación diaria del libro ficticio.', 'consent' => true];
    }

    private function scheduleMfaRequest(): Request
    {
        $request = Request::create('/fictitious'); $verification = str_repeat('v', 40); $bearer = str_repeat('b', 60);
        $request->headers->set('Authorization', 'Bearer ' . $bearer); $request->headers->set('X-Accounting-Verification', $verification); $request->setUserResolver(fn() => $this->admin);
        DB::table('accounting_user_security')->insert(['user_id' => $this->admin->id, 'totp_secret' => 'unused-fictitious-value', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('accounting_auth_grants')->insert(['id' => (string) Str::uuid(), 'user_id' => $this->admin->id, 'pro9_token_hash' => hash('sha256', $bearer), 'verification_hash' => hash('sha256', $verification), 'expires_at' => now()->addMinute(), 'session_until' => now()->addHour(), 'created_at' => now(), 'updated_at' => now()]);
        return $request;
    }

    public function test_schedule_grant_preserves_explicit_native_delegation_and_does_not_post_or_capture(): void
    {
        $input = $this->scheduleGrantFixture(); $service = app(ReconciliationScheduleGrantService::class);
        $before = [JournalEntry::count(), SourceDocument::count(), SourceVersion::count(), ReconciliationRun::count()];
        $key = 'schedule-grant-' . Str::uuid(); $checked = 0;
        $receipt = $service->decide(1, 'configure', $input, $this->admin->id, $key, function () use (&$checked) { ++$checked; });
        $this->assertSame(1, $checked); $this->assertSame('active', $receipt['state']); $this->assertSame(2, $receipt['version_after']);
        $row = ReconciliationScheduleAuthorization::findOrFail($receipt['authorization_id']); $view = $service->view();
        $this->assertSame($row->integrity_hash, SH::authorization($row->getRawOriginal()));
        $this->assertSame('delegated_native_user', $row->definition['authorization_kind']);
        $this->assertSame('delegated_schedule', $row->definition['execution_kind']);
        $this->assertSame('system', $row->definition['initiated_by']);
        $this->assertSame(['id' => $this->admin->id, 'name' => $this->admin->name], $row->definition['delegated_user']);
        $this->assertSame('America/Caracas', $view['configuration']['plan']['timezone']);
        $this->assertSame(now('America/Caracas')->format('Y-m-d'), $view['planning_date']);
        $this->assertSame($key, $view['history'][0]['operation_key']); $this->assertFalse($view['scheduler_enabled']);
        $this->assertSame($before, [JournalEntry::count(), SourceDocument::count(), SourceVersion::count(), ReconciliationRun::count()]);
        $this->assertSame($receipt, $service->decide(1, 'configure', $input, $this->admin->id, $key, function () { $this->fail('El replay no decide otra autorización.'); }));
        $this->assertSame($receipt, app(OperationService::class)->status($this->admin->id, 'source.schedule.configure', $key)['result']);
    }

    public function test_schedule_grant_historical_receipts_survive_reconfiguration_revocation_rebinding_and_role_changes(): void
    {
        $input = $this->scheduleGrantFixture(); $service = app(ReconciliationScheduleGrantService::class); $ops = app(OperationService::class); $key = 'schedule-original-' . Str::uuid();
        $original = $service->decide(1, 'configure', $input, $this->admin->id, $key);
        $next = $service->decide(2, 'configure', [...$input, 'plan' => [...$input['plan'], 'daily_time' => '04:30']], $this->admin->id, 'schedule-replace-' . Str::uuid());
        $revoke = ['authorization_id' => $next['authorization_id'], 'authorization_hash' => $next['authorization_hash'], 'reason' => 'Revocar expresamente esta observación ficticia.', 'consent' => true];
        $revoked = $service->decide(3, 'revoke', $revoke, $this->admin->id, 'schedule-revoke-' . Str::uuid());
        $this->assertSame('revoked', $revoked['state']); $this->assertCount(3, $service->view()['history']);
        $headBefore = ReconciliationSchedule::firstOrFail()->getRawOriginal(); $name = $this->admin->name;
        $replacement = DB::table('companies')->insertGetId(['name' => 'Nuevo vínculo nativo ficticio', 'number' => $this->a->tax_id]);
        $this->a->settings = [...$this->a->settings, 'source_company_id' => $replacement]; $this->a->save(); app(CompanyContext::class)->set($this->a->fresh());
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['auditor'])]);
        DB::table('users')->where('id', $this->admin->id)->update(['name' => 'Nombre posterior del mismo auditor ficticio']);
        try {
            $this->assertSame($original, $service->decide(1, 'configure', $input, $this->admin->id, $key));
            $this->assertSame($original, $ops->status($this->admin->id, 'source.schedule.configure', $key)['result']);
            $this->assertSame($original, $ops->cancel($this->admin->id, 'source.schedule.configure', $key, 'Recuperar el resultado confirmado sin revocarlo.', fn() => $this->fail('Recuperar no exige una nueva decisión.'))['result']);
            $this->assertSame($name, $service->view()['history'][2]['definition']['delegated_user']['name']);
            $this->assertSame($headBefore, ReconciliationSchedule::firstOrFail()->getRawOriginal());
            $this->assertSame(3, ReconciliationScheduleAuthorization::count());
        } finally { DB::table('users')->where('id', $this->admin->id)->update(['name' => $name]); }
    }

    public static function deniedScheduleGrants(): array
    {
        return [['consent', 'RECONCILIATION_SCHEDULE_CONSENT'], ['binding', 'SOURCE_BINDING_CHANGED'], ['future_month', 'RECONCILIATION_SCHEDULE_FUTURE_MONTH'], ['version', 'VERSION_CONFLICT'], ['inactive_book', 'RECONCILIATION_BOOK_UNAVAILABLE'], ['locked_user', 'FORBIDDEN_ACTION'], ['inactive_user', 'FORBIDDEN_ACTION'], ['auditor', 'FORBIDDEN_ACTION'], ['no_membership', 'FORBIDDEN_COMPANY']];
    }

    /** @dataProvider deniedScheduleGrants */
    public function test_schedule_grant_rejects_unauthorized_or_stale_new_decisions_without_partial_history(string $case, string $expected): void
    {
        $input = $this->scheduleGrantFixture(); $version = 1; $key = 'denied-schedule-' . Str::uuid();
        $audit = DB::table('accounting_audit_events')->count();
        if ($case === 'consent') { $input['consent'] = false; }
        if ($case === 'binding') { $input['binding_hash'] = str_repeat('0', 64); }
        if ($case === 'future_month') { $input['plan']['historical_months'] = [now('America/Caracas')->addMonths(2)->format('Y-m')]; }
        if ($case === 'version') { $version = 2; }
        if ($case === 'inactive_book') { $this->a->active = false; $this->a->save(); }
        if ($case === 'locked_user') { DB::table('users')->where('id', $this->admin->id)->update(['locked' => true]); }
        if ($case === 'inactive_user') { DB::table('users')->where('id', $this->admin->id)->update(['active' => false]); }
        if ($case === 'auditor') { DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['auditor'])]); }
        if ($case === 'no_membership') { DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['active' => false]); }
        try {
            try { app(ReconciliationScheduleGrantService::class)->decide($version, 'configure', $input, $this->admin->id, $key); $this->fail('No debe autorizarse la programación.'); }
            catch (ApiProblem $e) { $this->assertSame($expected, $e->errorCode); }
            $this->assertSame(0, ReconciliationSchedule::count()); $this->assertSame(0, ReconciliationScheduleAuthorization::count());
            $this->assertSame(0, OperationResult::where('operation_key', $key)->count());
            $this->assertSame($audit, DB::table('accounting_audit_events')->count());
        } finally { DB::table('users')->where('id', $this->admin->id)->update(['active' => true, 'locked' => false]); }
    }

    public function test_schedule_grant_rechecks_actual_mfa_expiry_inside_the_locked_decision(): void
    {
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:00:00Z'));
        try {
            $input = $this->scheduleGrantFixture(); $request = $this->scheduleMfaRequest();
            $security = app(SecurityService::class); $this->assertTrue($security->verified($request)); $key = 'mfa-expired-schedule-' . Str::uuid(); $checked = false;
            try {
                app(ReconciliationScheduleGrantService::class)->decide(1, 'configure', $input, $this->admin->id, $key, function () use ($request, $security, &$checked) {
                    $checked = true; $this->assertGreaterThan(0, DB::transactionLevel());
                    Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:01:01Z')); $security->requireVerifiedCurrent($request);
                });
                $this->fail('Una verificación vencida durante la espera no autoriza.');
            } catch (ApiProblem $e) { $this->assertSame('MFA_REQUIRED', $e->errorCode); }
            $this->assertTrue($checked); $this->assertSame(0, ReconciliationSchedule::count()); $this->assertSame(0, ReconciliationScheduleAuthorization::count());
            $this->assertSame('not_found', app(OperationService::class)->status($this->admin->id, 'source.schedule.configure', $key)['status']);
        } finally { Date::setTestNow(); }
    }

    public static function concurrentScheduleMfaRevocations(): array { return [['configure'], ['cancel']]; }

    public function test_schedule_grant_rechecks_mfa_clock_after_its_locking_query_returns(): void
    {
        Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:00:00Z')); $armed = true;
        try {
            $input = $this->scheduleGrantFixture(); $request = $this->scheduleMfaRequest();
            DB::listen(function ($event) use (&$armed) {
                if ($armed && str_starts_with(strtolower($event->sql), 'select ') && str_contains($event->sql, 'accounting_auth_grants') && str_contains($event->sql, 'for update')) {
                    // Deterministic clock change at the end of an acquired read,
                    // equivalent to an unmodified row released after expiry.
                    $armed = false; Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:01:01Z'));
                }
            });
            try { app(ReconciliationScheduleGrantService::class)->decide(1, 'configure', $input, $this->admin->id, 'expired-after-lock-' . Str::uuid(), fn() => app(SecurityService::class)->requireVerifiedCurrent($request)); $this->fail('No se usa la hora anterior a la espera.'); }
            catch (ApiProblem $e) { $this->assertSame('MFA_REQUIRED', $e->errorCode); }
            $this->assertFalse($armed); $this->assertSame(0, ReconciliationSchedule::count()); $this->assertSame(0, ReconciliationScheduleAuthorization::count());
        } finally { $armed = false; Date::setTestNow(); }
    }

    /** @dataProvider concurrentScheduleMfaRevocations */
    public function test_schedule_grant_rejects_mfa_revoked_after_the_repeatable_read_view_was_established(string $action): void
    {
        $input = $this->scheduleGrantFixture(); $request = $this->scheduleMfaRequest(); $key = 'revoked-mfa-schedule-' . Str::uuid();
        app('config')->set('database.connections.schedule_mfa_writer', DB::getConfig());
        $writer = app('db')->connection('schedule_mfa_writer'); $checked = false; $audit = DB::table('accounting_audit_events')->count();
        $verify = function () use ($request, $writer, &$checked) {
            $security = app(SecurityService::class);
            if (!$checked) {
                $this->assertTrue($security->verified($request));
                $this->assertSame(1, $writer->table('accounting_auth_grants')->where('user_id', $this->admin->id)->delete());
                $this->assertTrue($security->verified($request));
                $checked = true;
            } else {
                $this->assertFalse($security->verified($request));
            }
            $security->requireVerifiedCurrent($request);
        };
        try {
            try {
                $action === 'configure' ? app(ReconciliationScheduleGrantService::class)->decide(1, 'configure', $input, $this->admin->id, $key, $verify) : app(OperationService::class)->cancel($this->admin->id, 'source.schedule.configure', $key, 'Cancelar únicamente con la autorización aún vigente.', $verify);
                $this->fail('La revocación confirmada antes de validar debe impedir la decisión.');
            } catch (ApiProblem $e) { $this->assertSame('MFA_REQUIRED', $e->errorCode); }
            $this->assertTrue($checked); $this->assertSame(0, ReconciliationScheduleAuthorization::count()); $this->assertSame(0, ReconciliationSchedule::count());
            $this->assertSame(0, OperationResult::where('operation_key', $key)->count());
            $this->assertSame($audit, DB::table('accounting_audit_events')->count());
            $this->assertFalse(app(SecurityService::class)->verified($request));
        } finally { app('db')->purge('schedule_mfa_writer'); }
    }

    public function test_schedule_grant_cancellation_prevents_late_post_and_preserves_company_and_actor_boundaries(): void
    {
        $input = $this->scheduleGrantFixture(); $ops = app(OperationService::class); $key = 'cancel-schedule-' . Str::uuid(); $checked = 0;
        try { $ops->cancel($this->admin->id, 'source.schedule.configure', $key, 'Retirar el envío que aún no fue confirmado.', fn() => throw new ApiProblem('MFA_REQUIRED', 'Verificación ficticia vencida.', 403)); $this->fail('La nueva cancelación exige MFA.'); }
        catch (ApiProblem $e) { $this->assertSame('MFA_REQUIRED', $e->errorCode); }
        $this->assertSame('not_found', $ops->status($this->admin->id, 'source.schedule.configure', $key)['status']);
        $this->assertSame('cancelled', $ops->cancel($this->admin->id, 'source.schedule.configure', $key, 'Retirar el envío que aún no fue confirmado.', function () use (&$checked) { ++$checked; })['status']);
        $this->assertSame(1, $checked);
        $ops->cancel($this->admin->id, 'source.schedule.configure', $key, 'Recuperar una cancelación ya conservada.', fn() => $this->fail('No es otra decisión crítica.'));
        try { app(ReconciliationScheduleGrantService::class)->decide(1, 'configure', $input, $this->admin->id, $key); $this->fail('Un POST tardío no activa una operación cancelada.'); }
        catch (ApiProblem $e) { $this->assertSame('OPERATION_CANCELLED', $e->errorCode); }
        $receipt = app(ReconciliationScheduleGrantService::class)->decide(1, 'configure', $input, $this->admin->id, 'scoped-grant-' . Str::uuid());
        $other = DB::table('users')->insertGetId(['name' => 'Otro auditor ficticio', 'email' => Str::uuid() . '@example.invalid', 'password' => 'unused', 'active' => true, 'locked' => false]);
        $membership = (array) DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->first();
        unset($membership['id']); $membership['id'] = (string) Str::uuid(); $membership['user_id'] = $other; $membership['roles'] = json_encode(['auditor']); DB::table('accounting_memberships')->insert($membership);
        $this->assertSame('not_found', $ops->status($other, 'source.schedule.configure', $receipt['operation_key'])['status']);
        $this->assertSame('not_found', app(CompanyContext::class)->run($this->b, fn() => $ops->status($this->admin->id, 'source.schedule.configure', $receipt['operation_key']))['status']);
        $this->assertSame(1, ReconciliationScheduleAuthorization::count());
    }

    public static function scheduleAuditFailures(): array { return [['configure'], ['revoke'], ['cancel']]; }

    /** @dataProvider scheduleAuditFailures */
    public function test_schedule_grant_audit_failure_rolls_back_history_head_and_operation(string $action): void
    {
        $input = $this->scheduleGrantFixture(); $service = app(ReconciliationScheduleGrantService::class); $version = 1;
        if ($action === 'revoke') {
            $first = $service->decide(1, 'configure', $input, $this->admin->id, 'basis-for-revoke-' . Str::uuid()); $version = 2;
            $input = ['authorization_id' => $first['authorization_id'], 'authorization_hash' => $first['authorization_hash'], 'reason' => 'Revocar esta programación ficticia con auditoría.', 'consent' => true];
        }
        $head = ReconciliationSchedule::first()?->getRawOriginal(); $count = ReconciliationScheduleAuthorization::count(); $audit = DB::table('accounting_audit_events')->count(); $key = 'schedule-audit-failure-' . Str::uuid(); $armed = true;
        DB::listen(function ($event) use (&$armed) { if ($armed && str_starts_with(strtolower($event->sql), 'insert into ') && str_contains($event->sql, 'accounting_audit_events')) { $armed = false; throw new \RuntimeException('Fallo de auditoría ficticio de programación.'); } });
        try {
            $action === 'cancel' ? app(OperationService::class)->cancel($this->admin->id, 'source.schedule.configure', $key, 'Cancelar solo si se conserva la auditoría ficticia.') : $service->decide($version, $action, $input, $this->admin->id, $key);
            $this->fail('Sin auditoría no hay decisión confirmada.');
        } catch (\RuntimeException $e) { $this->assertSame('Fallo de auditoría ficticio de programación.', $e->getMessage()); }
        $this->assertFalse($armed); $this->assertSame($head, ReconciliationSchedule::first()?->getRawOriginal());
        $this->assertSame($count, ReconciliationScheduleAuthorization::count()); $this->assertSame($audit, DB::table('accounting_audit_events')->count());
        $this->assertSame('not_found', app(OperationService::class)->status($this->admin->id, 'source.schedule.' . ($action === 'cancel' ? 'configure' : $action), $key)['status']);
    }

    public function test_schedule_grant_rejects_receipt_digest_alias_and_head_corruption_without_destroying_the_genuine_receipt(): void
    {
        $input = $this->scheduleGrantFixture(); $service = app(ReconciliationScheduleGrantService::class); $key = 'genuine-schedule-' . Str::uuid();
        $receipt = $service->decide(1, 'configure', $input, $this->admin->id, $key); $original = OperationResult::where('operation_key', $key)->firstOrFail();
        foreach (['content_hash', 'request_payload', 'result'] as $field) {
            $raw = $original->getRawOriginal();
            if ($field === 'content_hash') { $raw[$field] = str_repeat('0', 64); }
            else { $json = json_decode($raw[$field], true); $json[$field === 'result' ? 'authorization_hash' : 'reason'] = 'Alteración ficticia del recibo conservado.'; $raw[$field] = json_encode($json); }
            $damaged = new OperationResult(); $damaged->setRawAttributes($raw, true);
            try { $service->confirmedOperationResult($damaged); $this->fail('El contenido restaurado debe coincidir con el evento.'); }
            catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_INTEGRITY', $e->errorCode); }
        }
        $alias = 'aliased-schedule-' . Str::uuid(); DB::table('accounting_operation_results')->insert([...$original->getRawOriginal(), 'id' => (string) Str::uuid(), 'operation_key' => $alias]);
        foreach ([fn() => app(OperationService::class)->status($this->admin->id, 'source.schedule.configure', $alias), fn() => app(OperationService::class)->cancel($this->admin->id, 'source.schedule.configure', $alias, 'No confiar en una confirmación duplicada con otra clave.'), fn() => $service->decide(1, 'configure', $input, $this->admin->id, $alias)] as $read) {
            try { $read(); $this->fail('Otra clave no representa la decisión sellada.'); }
            catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_INTEGRITY', $e->errorCode); }
        }
        DB::table('accounting_reconciliation_schedules')->where('id', $receipt['schedule_id'])->update(['state' => 'revoked']);
        try { $service->view(); $this->fail('Una proyección alterada no otorga ni retira autoridad.'); }
        catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_INTEGRITY', $e->errorCode); }
        $this->assertSame($receipt, app(OperationService::class)->status($this->admin->id, 'source.schedule.configure', $key)['result']);
    }

    public function test_schedule_grant_conflicting_identity_and_foreign_transaction_do_not_create_another_authorization(): void
    {
        $input = $this->scheduleGrantFixture(); $service = app(ReconciliationScheduleGrantService::class); $key = 'schedule-conflict-' . Str::uuid();
        $service->decide(1, 'configure', $input, $this->admin->id, $key);
        try { $service->decide(1, 'configure', [...$input, 'reason' => 'Motivo diferente que exige otra identidad propia.'], $this->admin->id, $key); $this->fail('No se sustituye la solicitud confirmada.'); }
        catch (ApiProblem $e) { $this->assertSame('IDEMPOTENCY_CONFLICT', $e->errorCode); }
        DB::beginTransaction();
        try {
            try { $service->decide(2, 'configure', $input, $this->admin->id, 'nested-schedule-' . Str::uuid()); $this->fail('El lock debe preceder a la vista estable.'); }
            catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', $e->errorCode); }
        } finally { DB::rollBack(); }
        $this->assertSame(1, ReconciliationScheduleAuthorization::count());
    }

    public function test_schedule_grant_reserves_the_final_history_slot_for_revocation(): void
    {
        $input = $this->scheduleGrantFixture(); $service = app(ReconciliationScheduleGrantService::class);
        $first = $service->decide(1, 'configure', $input, $this->admin->id, 'history-limit-first-' . Str::uuid());
        $latest = ReconciliationScheduleAuthorization::findOrFail($first['authorization_id']);
        // Seed only this disposable book with valid sealed predecessor rows.
        // Existing rows/triggers stay untouched; each new request is explicit.
        for ($version = 2; $version < ReconciliationScheduleHistory::MAX_AUTHORIZATIONS; ++$version) {
            // Copy attributes without inheriting an original primary key:
            // OwnedModel's created/refresh must reload the newly inserted row.
            $row = new ReconciliationScheduleAuthorization(); $row->setRawAttributes($latest->getRawOriginal());
            $row->timestamps = false; // Preserve the explicit sealed fixture times.
            $row->id = (string) Str::uuid(); $row->version_before = $version; $row->version_after = $version + 1;
            $row->previous_id = $latest->id; $row->previous_hash = $latest->integrity_hash;
            $row->request_payload = [...$row->request_payload, 'version' => $version];
            $row->evidence = [...$row->evidence, 'operation' => ['key' => 'history-limit-seed-' . Str::uuid(), 'action' => 'source.schedule.configure', 'user_id' => $this->admin->id]];
            $row->integrity_hash = SH::authorization($row->getAttributes()); $row->save(); app(ReconciliationScheduleHistory::class)->validateAuthorization($row); $latest = $row;
        }
        $head = ReconciliationSchedule::firstOrFail(); $head->version = 100; $head->authorization_id = $latest->id; $head->authorization_hash = $latest->integrity_hash; $head->save();
        $this->assertCount(99, $service->view()['history']);
        try { $service->decide(100, 'configure', $input, $this->admin->id, 'history-limit-denied-' . Str::uuid()); $this->fail('La última plaza no se consume con otro plan.'); }
        catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_HISTORY_LIMIT', $e->errorCode); }
        $bad = new ReconciliationScheduleAuthorization(); $bad->setRawAttributes($latest->getRawOriginal(), true);
        $bad->version_before = 100; $bad->version_after = 101; $bad->request_payload = [...$bad->request_payload, 'version' => 100];
        $bad->integrity_hash = SH::authorization($bad->getAttributes()); $bad->syncOriginal();
        try { app(ReconciliationScheduleHistory::class)->validateAuthorization($bad); $this->fail('Una restauración no habilita una activación que agota la revocación.'); }
        catch (ApiProblem $e) { $this->assertSame('RECONCILIATION_SCHEDULE_INTEGRITY', $e->errorCode); }
        $receipt = $service->decide(100, 'revoke', ['authorization_id' => $latest->id, 'authorization_hash' => $latest->integrity_hash, 'reason' => 'Revocar usando la plaza reservada de la historia ficticia.', 'consent' => true], $this->admin->id, 'history-limit-revoke-' . Str::uuid());
        $this->assertSame('revoked', $receipt['state']); $this->assertCount(100, $service->view()['history']);
        $this->assertSame($first, app(OperationService::class)->status($this->admin->id, 'source.schedule.configure', $first['operation_key'])['result']);
    }
}
