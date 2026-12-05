<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Modules\Accounting\Models\{ReconciliationRun, ReconciliationPage, ReconciliationTask, ReconciliationSchedulePartition as Part, ReconciliationScheduleAttemptEvent as Event, OperationResult};
use Modules\Accounting\Services\ReconciliationScheduleExecutor;
use Modules\Accounting\Support\ReconciliationHash;
use Symfony\Component\Process\Process;

trait ReconciliationScheduleProcessIntegrationAssertions
{
    private function scheduleWorker(array $claim, string $mode): array
    {
        $directory = sys_get_temp_dir() . '/accounting-schedule-worker-' . Str::uuid(); mkdir($directory, 0700);
        $input = ['mode' => $mode, 'company_id' => $this->a->id, 'organization_id' => $this->a->organization_id, 'claim' => $claim, 'now' => now('UTC')->format(\DateTimeInterface::ATOM)];
        $file = $directory . '/input.json'; file_put_contents($file, json_encode($input, JSON_THROW_ON_ERROR));
        $process = new Process([PHP_BINARY, __DIR__ . '/schedule_execution_worker.php', $file], dirname(__DIR__, 3),
            ['SAB_ACCOUNTING_WORKER_DATABASE' => \Modules\Accounting\Support\TenantDB::getDatabaseName()], null, 35);
        $process->start();
        return compact('process', 'directory', 'input', 'file');
    }

    private function scheduleBarrier(array $worker, string $marker): void
    {
        $ready = $worker['process']->waitUntil(fn($type, $data) => str_contains($data, $marker));
        $this->assertTrue($ready, 'El proceso aislado no alcanzó la barrera: ' . $worker['process']->getOutput());
    }

    private function stopScheduleWorker(array $worker): void
    {
        if ($worker['process']->isRunning()) { $worker['process']->stop(0.1, 9); }
        foreach (['input.json', 'continue'] as $file) { if (is_file($worker['directory'] . '/' . $file)) { unlink($worker['directory'] . '/' . $file); } }
        rmdir($worker['directory']);
    }

    public function test_schedule_process_two_workers_fence_the_superseded_attempt_without_duplicate_publication(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $first = $engine->claim($part->id);
        $worker = $this->scheduleWorker($first, 'before_capture');
        try {
            $this->scheduleBarrier($worker, 'READY_BEFORE_CAPTURE'); Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:05:01Z')); $next = $engine->claim($part->id);
            file_put_contents($worker['file'], json_encode([...$worker['input'], 'now' => now('UTC')->format(\DateTimeInterface::ATOM)])); touch($worker['directory'] . '/continue'); $worker['process']->wait();
            $this->assertStringContainsString('RECONCILIATION_SCHEDULE_FENCE_LOST', $worker['process']->getOutput()); $this->assertSame(0, ReconciliationRun::count());
            $this->assertSame($next['attempt_id'], $part->fresh()->current_attempt_id); $this->assertSame(2, Event::where('partition_id', $part->id)->count());
            $this->assertSame('confirmed', $engine->execute($next)['status']); $this->assertSame(1, ReconciliationRun::count()); $this->assertSame(1, OperationResult::where('action', 'source.reconcile.scheduled')->count());
        } finally { $this->stopScheduleWorker($worker); }
    }

    public function test_schedule_process_kill_before_commit_rolls_back_run_pages_tasks_and_operation_then_resumes_same_key(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $first = $engine->claim($part->id); $worker = $this->scheduleWorker($first, 'before_commit');
        try {
            $this->scheduleBarrier($worker, 'READY_BEFORE_COMMIT'); $worker['process']->signal(9); $worker['process']->wait();
            $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, ReconciliationPage::count()); $this->assertSame(0, ReconciliationTask::count()); $this->assertSame(0, OperationResult::where('action', 'source.reconcile.scheduled')->count());
            $this->assertSame('running', $part->fresh()->state); $this->assertSame(1, Event::where('partition_id', $part->id)->count());
            Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:05:01Z')); $next = $engine->claim($part->id); $this->assertSame($first['operation_key'], $next['operation_key']);
            $result = $engine->execute($next); $this->assertSame('confirmed', $result['status'], json_encode($result)); $this->assertSame(1, ReconciliationRun::count());
        } finally { $this->stopScheduleWorker($worker); }
    }

    public function test_schedule_process_kill_after_commit_recovers_the_sealed_receipt_without_a_new_capture(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id); $worker = $this->scheduleWorker($claim, 'after_commit');
        try {
            $this->scheduleBarrier($worker, 'READY_AFTER_COMMIT'); $this->assertSame('confirmed', $part->fresh()->state); $stored = $part->fresh()->receipt;
            $worker['process']->signal(9); $worker['process']->wait();
            Date::setTestNow(\Carbon\CarbonImmutable::parse('2026-11-17T13:05:01Z')); $result = $engine->execute($claim);
            $this->assertSame('confirmed', $result['status']); $this->assertSame(ReconciliationHash::content($stored), ReconciliationHash::content($result['receipt'])); $this->assertSame(1, ReconciliationRun::count()); $this->assertSame(2, Event::where('partition_id', $part->id)->count());
        } finally { $this->stopScheduleWorker($worker); }
    }

    public function test_schedule_process_uncertain_commit_ack_is_recovered_as_confirmed_instead_of_reported_failed(): void
    {
        $this->scheduleExecutionFixture(); $engine = app(ReconciliationScheduleExecutor::class); $engine->plan(); $part = $this->scheduleMonthlyPart(); $claim = $engine->claim($part->id); $armed = true;
        app('events')->listen(\Illuminate\Database\Events\TransactionCommitted::class, function ($event) use (&$armed) { if ($armed && $event->connection->transactionLevel() === 0) { $armed = false; throw new \RuntimeException('Confirmación de commit ficticia perdida.'); } });
        $result = $engine->execute($claim); $this->assertFalse($armed); $this->assertSame('confirmed', $result['status'], json_encode($result)); $this->assertTrue($result['recovered']);
        $this->assertSame(1, ReconciliationRun::count()); $this->assertSame('confirmed', $part->fresh()->state); $this->assertSame(2, Event::where('partition_id', $part->id)->count());
    }
}
