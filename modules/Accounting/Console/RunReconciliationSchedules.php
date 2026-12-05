<?php

namespace Modules\Accounting\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\Company;
use Modules\Accounting\Services\ReconciliationScheduleExecutor;
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationScheduleTenant};

final class RunReconciliationSchedules extends Command
{
    protected $signature = 'accounting:reconciliation-schedules {--company=} {--limit=3} {--parts=51} {--automatic=0} {--retry-failed=0}';
    protected $description = 'Planificar y ejecutar observaciones delegadas en el tenant seleccionado por SAB.';

    public function handle(): int
    {
        $context = app(CompanyContext::class); $context->clear();
        try {
            // Never infer a tenant from the first hostname/book. Reconnect only
            // here, before any native actor or tenant table has been read.
            ReconciliationScheduleTenant::assertNative(true);
            $company = $this->option('company'); $days = (string) $this->option('limit'); $parts = (string) $this->option('parts'); $automatic = (string) $this->option('automatic'); $retry = (string) $this->option('retry-failed');
            if (!in_array($automatic, ['0', '1'], true) || !in_array($retry, ['0', '1'], true) || ($company !== null && !Str::isUuid($company)) || !preg_match('/^[1-7]$/D', $days) || !preg_match('/^(?:[1-9][0-9]?|100)$/D', $parts) || ($automatic === '0' && !$company) || ($automatic === '1' && $retry === '1')) { return $this->report(['state' => 'blocked', 'code' => 'SCHEDULE_COMMAND_OPTIONS'], self::FAILURE); }
            if ($automatic === '1' && !config('accounting.reconciliation_schedule.enabled', false)) { return $this->report(['state' => 'disabled'], self::SUCCESS); }
            $schema = DB::getSchemaBuilder();
            $required = ['accounting_companies', 'accounting_memberships', 'accounting_audit_heads', 'accounting_audit_events', 'accounting_operation_results', 'accounting_reconciliation_schedules', 'accounting_reconciliation_schedule_authorizations', 'accounting_reconciliation_schedule_days', 'accounting_reconciliation_schedule_partitions', 'accounting_reconciliation_schedule_attempt_events', 'accounting_reconciliation_runs', 'accounting_reconciliation_pages', 'accounting_reconciliation_tasks'];
            $present = array_filter($required, fn($table) => $schema->hasTable($table));
            if (!$present) { return $this->report(['state' => 'not_installed', 'books' => 0], self::SUCCESS); }
            if (count($present) !== count($required)) { return $this->report(['state' => 'blocked', 'code' => 'ACCOUNTING_SCHEMA_INCOMPLETE'], self::FAILURE); }
            $results = []; $engine = app(ReconciliationScheduleExecutor::class);
            // Do not filter on a mutable active projection before verifying it.
            Company::whereExists(fn($q) => $q->selectRaw('1')->from('accounting_reconciliation_schedules as s')->whereColumn('s.company_id', 'accounting_companies.id')->whereColumn('s.organization_id', 'accounting_companies.organization_id'))->when($company, fn($q) => $q->whereKey($company))->orderBy('id')->chunk(25, function ($books) use (&$results, $context, $engine, $days, $parts, $retry) {
                foreach ($books as $book) {
                    $context->set($book);
                    try {
                        $result = $engine->tick((int) $days, (int) $parts, $retry === '1');
                        $bad = array_filter($result['results'], fn($r) => !in_array($r['status'], ['confirmed', 'busy_or_finished'], true));
                        $results[] = ['company_id' => $book->id, 'state' => $bad ? 'attention' : 'processed', 'planned_days' => count($result['planned_days']), 'selected_partitions' => $result['selected_partitions'], 'confirmed' => count(array_filter($result['results'], fn($r) => $r['status'] === 'confirmed')), 'unresolved' => count($bad)];
                    } catch (\Throwable $error) {
                        $recorded = false; try { $engine->recordBlocked($error); $recorded = true; } catch (\Throwable) {}
                        $results[] = ['company_id' => $book->id, 'state' => 'blocked', 'code' => $error instanceof ApiProblem ? $error->errorCode : 'SCHEDULE_CAPTURE_FAILED', 'diagnostic_recorded' => $recorded];
                    } finally { $context->clear(); }
                }
            });
            if ($company && !$results) { return $this->report(['state' => 'blocked', 'code' => 'SCHEDULE_AUTHORIZATION_NOT_FOUND'], self::FAILURE); }
            $failed = array_filter($results, fn($r) => in_array($r['state'], ['attention', 'blocked'], true));
            return $this->report(['state' => $failed ? 'attention' : 'processed', 'books' => count($results), 'results' => $results, 'comparison_complete' => false], $failed ? self::FAILURE : self::SUCCESS);
        } catch (\Throwable $error) { return $this->report(['state' => 'blocked', 'code' => $error instanceof ApiProblem ? $error->errorCode : 'SCHEDULE_COMMAND_FAILED'], self::FAILURE); }
        finally { $context->clear(); }
    }

    private function report(array $data, int $exit): int { $this->line(json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)); return $exit; }
}
