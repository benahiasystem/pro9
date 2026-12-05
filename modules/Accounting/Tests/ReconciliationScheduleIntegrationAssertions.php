<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Models\{ReconciliationSchedule, ReconciliationScheduleDay, ReconciliationSchedulePartition};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationScheduleHash};

trait ReconciliationScheduleIntegrationAssertions
{
    /** SQL protection fixture only; it does not grant any runtime authority. */
    private function scheduleSchemaGrant(ReconciliationSchedule $head): string
    {
        $row = ['id' => (string) Str::uuid(), 'organization_id' => $head->organization_id, 'company_id' => $head->company_id, 'schedule_id' => $head->id, 'version_before' => 1, 'version_after' => 2, 'action' => 'configure', 'previous_id' => null, 'previous_hash' => null, 'definition' => json_encode(['schema_only_fixture' => true]), 'reason' => 'Evidencia ficticia exclusiva para probar restricciones SQL.', 'authorized_by' => $this->admin->id, 'authorized_by_name' => $this->admin->name, 'request_payload' => '{}', 'evidence' => '{}', 'created_at' => '2026-11-17 13:00:00', 'updated_at' => '2026-11-17 13:00:00'];
        $row['integrity_hash'] = ReconciliationScheduleHash::authorization($row);
        DB::table('accounting_reconciliation_schedule_authorizations')->insert($row);
        return $row['id'];
    }

    public function test_schedule_schema_preserves_utc_control_time_immutable_grants_and_company_ownership(): void
    {
        $timezone = date_default_timezone_get();
        try {
            Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:00:00Z')); date_default_timezone_set('Asia/Tokyo');
            $head = ReconciliationSchedule::create([]);
            $this->assertSame('2026-11-17 13:00:00', $head->getRawOriginal('created_at'));
            $this->assertSame('2026-11-17 13:00:00', $head->getRawOriginal('updated_at'));
            $this->assertSame('2026-11-17T13:00:00+00:00', $head->created_at->format(\DateTimeInterface::ATOM));
            $this->assertSame('2026-11-17 13:05:00', (new ReconciliationSchedulePartition(['lease_until' => '2026-11-17 13:05:00']))->lease_until);
            $grant = $this->scheduleSchemaGrant($head);
            $storedGrant = (array) DB::table('accounting_reconciliation_schedule_authorizations')->where('id', $grant)->first();
            $this->assertSame($storedGrant['integrity_hash'], ReconciliationScheduleHash::authorization($storedGrant));
            $day = new ReconciliationScheduleDay(['schedule_id' => $head->id, 'authorization_id' => $grant, 'authorization_hash' => $storedGrant['integrity_hash'], 'sequence' => 1, 'slot_date' => '2026-11-17', 'definition' => ['schema_only_fixture' => true], 'created_at' => '2026-11-17 13:00:00', 'updated_at' => '2026-11-17 13:00:00']);
            $day->forceFill(['organization_id' => $head->organization_id, 'company_id' => $head->company_id, 'id' => (string) Str::uuid()]);
            $day->integrity_hash = ReconciliationScheduleHash::day($day->getAttributes()); $day->save();
            $this->assertSame($day->integrity_hash, ReconciliationScheduleHash::day($day->fresh()->getRawOriginal()));
            foreach (['update', 'delete'] as $action) {
                try {
                    $query = DB::table('accounting_reconciliation_schedule_authorizations')->where('id', $grant);
                    $action === 'update' ? $query->update(['reason' => 'Cambiar silenciosamente un permiso previo.']) : $query->delete();
                    $this->fail('La concesión conservada debe ser inmutable en SQL.');
                } catch (\Illuminate\Database\QueryException $error) { $this->assertSame('45000', $error->errorInfo[0]); }
            }
            $foreign = app(CompanyContext::class)->run($this->b, fn() => ReconciliationSchedule::create([]));
            $foreignGrant = $this->scheduleSchemaGrant($foreign);
            try { DB::table('accounting_reconciliation_schedules')->where('id', $head->id)->update(['authorization_id' => $foreignGrant]); $this->fail('Una referencia válida de otra empresa no concede acceso.'); }
            catch (\Illuminate\Database\QueryException $error) { $this->assertSame('23503', $error->errorInfo[0]); }
            try { DB::table('accounting_reconciliation_schedules')->where('id', $head->id)->delete(); $this->fail('No se elimina la programación conservada.'); }
            catch (\Illuminate\Database\QueryException $error) { $this->assertSame('45000', $error->errorInfo[0]); }
            try { (require dirname(__DIR__) . '/Database/Migrations/2026_11_17_001800_preserve_reconciliation_schedules.php')->down(); $this->fail('No se revierte el esquema con evidencia.'); }
            catch (\RuntimeException $error) { $this->assertStringContainsString('historia', $error->getMessage()); }
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('accounting_reconciliation_schedule_attempt_events'));
        } finally { Date::setTestNow(); date_default_timezone_set($timezone); }
    }
}
