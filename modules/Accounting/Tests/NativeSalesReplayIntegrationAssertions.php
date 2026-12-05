<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{JournalEntry, ReconciliationRun};
use Modules\Accounting\Services\{NativeChangeStream, NativeSalesBaseline, NativeSalesHistory, NativeSalesReplay, NativeSalesReplayEvidence, ReconciliationService, ReconciliationTaskService};
use Modules\Accounting\Support\{NativeChangeContract, TenantDB as DB};

trait NativeSalesReplayIntegrationAssertions
{
    public function test_native_sales_replay_keeps_baseline_revisions_when_delivery_splits_a_native_commit(): void
    {
        $one = DB::table('documents')->insertGetId($this->capturedDocument(1));
        $two = DB::table('documents')->insertGetId($this->capturedDocument(2));
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        DB::transaction(fn() => DB::table('documents')->whereIn('id', [$one, $two])->update(['state_type_id' => '11']));
        app(NativeSalesBaseline::class)->capture($epoch);
        $replay = app(NativeSalesReplay::class);
        $first = $replay->verify($epoch);
        $this->assertSame(0, $first['published_through']);
        $this->assertSame(2, $first['baseline_revisions_awaiting_publication']);
        $this->assertFalse($first['transactional_source_boundary']);

        $anchorReceipt = $stream->publish(1, $epoch);
        $partial = $replay->verify($epoch, ['sequence' => 1, 'hash' => $anchorReceipt['stream_hash']]);
        $this->assertTrue($partial['external_checkpoint_matched']);
        $this->assertSame(1, $partial['baseline_revisions_awaiting_publication']);
        $this->assertSame(1, $partial['already_reflected_events']);
        $this->assertSame(0, $partial['applied_events']);
        $this->assertSame($first['state_hash'], $partial['state_hash']);

        DB::table('documents')->where('id', $two)->delete();
        DB::table('documents')->insert([...$this->capturedDocument(3), 'id' => $two, 'external_id' => (string) Str::uuid()]);
        $stream->publish(100, $epoch);
        $end = $replay->verify($epoch);
        $this->assertSame(0, $end['baseline_revisions_awaiting_publication']);
        $this->assertSame(2, $end['already_reflected_events']);
        $this->assertSame(2, $end['applied_events']);
        $this->assertSame(2, $end['rows']);
        $this->assertNotSame($first['state_hash'], $end['state_hash']);
        $this->assertSame($end, $replay->verify($epoch));
    }

    public function test_native_sales_replay_seals_book_events_and_historical_sales_in_the_cut(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $original = DB::table('documents')->where('id', $fixture['id'])->first();
        $native = DB::table('documents')->where('id', $fixture['id']);
        $native->update(['state_type_id' => '11']);
        app(NativeSalesBaseline::class)->capture($epoch);

        $cut = app(ReconciliationService::class);
        $pending = $cut->show($cut->capture($filters, $this->admin->id, 'replay-pending-' . Str::uuid())['run_id']);
        $this->assertSame('baseline_revision_unpublished', $pending['records'][0]['native_sales_replay']['state']);
        $native->update(['state_type_id' => '01']);
        $native->update(['issuer' => '{"number":"J-99999999-9"}', 'series' => 'FOREIGN-REPLAY-SECRET', 'total' => '987654.32']);
        $native->update(['total' => '987654.33']);
        $native->update(['issuer' => $original->issuer, 'series' => $original->series, 'total' => $original->total]);
        $unreceived = DB::table('documents')->insertGetId([...$this->capturedDocument(9), 'series' => 'OWN-EPHEMERAL',
            'date_of_issue' => $filters['from'], 'issuer' => $original->issuer, 'external_id' => (string) Str::uuid()]);
        DB::table('documents')->where('id', $unreceived)->delete();
        $stream->publish(100, $epoch);

        $saved = $cut->show($cut->capture($filters, $this->admin->id, 'replay-verified-' . Str::uuid())['run_id']);
        $sale = collect($saved['records'])->firstWhere('identity', 'documents:' . $fixture['id']);
        $history = collect($saved['records'])->firstWhere('kind', 'native_sales_history');
        $this->assertSame('verified', $saved['manifest']['native_sales_replay']['status']);
        $this->assertSame('baseline_plus_published_events', $saved['manifest']['native_sales_replay']['basis']);
        $this->assertSame(1, $saved['manifest']['native_sales_replay']['states']['aligned']);
        $this->assertSame(1, $saved['manifest']['native_sales_replay']['states']['historical_only']);
        $this->assertSame('aligned', $sale['native_sales_replay']['state']);
        $this->assertSame(4, $sale['native_sales_replay']['events']);
        $this->assertSame(1, $sale['native_sales_replay']['included_in_baseline']);
        $this->assertSame(['state' => 'redacted'], $sale['native_sales_replay']['latest']['before']);
        $this->assertSame('attributed', $sale['native_sales_replay']['latest']['after']['state']);
        $this->assertSame($unreceived, $history['document']['native_id']);
        $this->assertSame(2, $history['native_sales_replay']['events']);
        $this->assertSame('delete', $history['native_sales_replay']['latest']['action']);
        $this->assertSame([], $history['metrics']);
        $this->assertStringNotContainsString('FOREIGN-REPLAY-SECRET', json_encode($saved));
        $this->assertStringNotContainsString('987654.', json_encode($saved));
        $this->assertArrayNotHasKey('published_through', $saved['manifest']['native_sales_replay']);
        $this->assertFalse($saved['manifest']['comparison_complete']);
        $this->assertSame(0, JournalEntry::count());

        $native->update(['state_type_id' => '11']);
        $waiting = $cut->show($cut->capture($filters, $this->admin->id, 'replay-unpublished-' . Str::uuid())['run_id']);
        $this->assertSame('awaiting_publication', $waiting['records'][0]['native_sales_replay']['state']);
        $this->assertSame($saved, $cut->show($saved['id']));
        $this->assertSame($pending, $cut->show($pending['id']));
    }

    public function test_native_sales_replay_refuses_a_published_update_whose_before_image_does_not_continue_the_cut(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        app(NativeSalesBaseline::class)->capture($epoch);
        $this->changeSaleWithoutCapture($fixture['id'], ['series' => 'UNOBSERVED']);
        DB::table('documents')->where('id', $fixture['id'])->update(['state_type_id' => '11']);
        $stream->publish(100, $epoch);
        $this->assertSame(1, $stream->verify($epoch)['sequence']);
        try {
            app(ReconciliationService::class)->capture($this->reconciliationFilters($fixture), $this->admin->id, 'replay-broken-' . Str::uuid());
            $this->fail('La coherencia del prefijo no demuestra por sí sola que la imagen previa continúe el corte.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_SALES_REPLAY_INTEGRITY', $problem->errorCode);
        }
        $this->assertSame(0, ReconciliationRun::count());
        $this->assertSame(0, JournalEntry::count());
    }

    public function test_native_sales_replay_opens_a_task_for_a_live_header_divergence_without_counting_it_twice(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        app(NativeSalesBaseline::class)->capture($epoch);
        $this->changeSaleWithoutCapture($fixture['id'], ['series' => 'UNOBSERVED']);
        $service = app(ReconciliationService::class);
        $cut = $service->show($service->capture($this->reconciliationFilters($fixture), $this->admin->id, 'replay-divergence-' . Str::uuid())['run_id']);
        $this->assertCount(1, $cut['records']);
        $record = $cut['records'][0];
        $this->assertSame('divergent', $record['native_sales_replay']['state']);
        $this->assertContains(NativeSalesReplayEvidence::DIFFERENCE, $record['issues']);
        $this->assertSame($record['task_id'], $cut['tasks'][0]['id']);
        $this->assertCount(2, $record['metrics']);
    }

    public function test_native_sales_replay_withholds_history_when_sab_reuses_both_native_identifiers(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        app(NativeSalesBaseline::class)->capture($epoch);
        $query = DB::table('documents')->where('id', $fixture['id']);
        $original = (array) $query->first();
        $query->delete();
        DB::table('documents')->insert([...$original, 'series' => 'REUSED-IDENTITY']);
        $stream->publish(100, $epoch);

        $service = app(ReconciliationService::class);
        $cut = $service->show($service->capture($this->reconciliationFilters($fixture), $this->admin->id, 'replay-ambiguous-' . Str::uuid())['run_id']);
        $this->assertCount(1, $cut['records']);
        $record = $cut['records'][0];
        $this->assertSame('identity_ambiguous', $record['native_sales_replay']['state']);
        $this->assertSame(0, $record['native_sales_replay']['events']);
        $this->assertNull($record['native_sales_replay']['latest']);
        $this->assertContains(NativeSalesReplayEvidence::AMBIGUOUS, $record['issues']);
        try {
            app(NativeSalesHistory::class)->listing($fixture['document']->id, $this->admin->id, null);
            $this->fail('Dos ventas con la misma clave reutilizada no comparten antecedentes.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_SALE_HISTORY_IDENTITY', $problem->errorCode);
        }
    }

    public function test_native_sales_replay_requires_alignment_to_confirm_an_evaluated_sales_task(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        app(NativeSalesBaseline::class)->capture($epoch);
        $service = app(ReconciliationService::class);
        $run = $service->show($service->capture($filters, $this->admin->id, 'replay-task-initial-' . Str::uuid())['run_id']);
        $this->assertSame(['document_not_posted'], $run['records'][0]['issues']);
        $scope = [...$fixture, 'filters' => $filters, 'run' => $run, 'task' => $run['tasks'][0]];
        $taskService = app(ReconciliationTaskService::class);
        $review = $taskService->decide($scope['task']['id'], 1, 'review', $this->taskReviewInput($scope), $this->admin->id, 'replay-task-review-' . Str::uuid());
        $this->postReconciliationTaskDocument($scope);

        // A captured source operand outside the compared commercial totals
        // is enough to make publishing incomplete without changing the book.
        $snapshot = \App\Support\Exact\Decimal::snapshot(['cost' => '1/3']);
        DB::table('documents')->where('id', $fixture['id'])->update(['calculation_snapshot' => json_encode($snapshot)]);
        $waiting = $this->nextReconciliationTaskCut($scope);
        $this->assertSame('awaiting_publication', $waiting['records'][0]['native_sales_replay']['state']);
        $this->assertSame([], $waiting['records'][0]['issues']);
        $candidate = $taskService->show($scope['task']['id'])['confirmation_candidate'];
        $this->assertFalse($candidate['eligible']);
        $this->assertSame('RECONCILIATION_REPLAY_NOT_COMPARABLE', $candidate['code']);

        $stream->publish(100, $epoch);
        $next = $this->nextReconciliationTaskCut($scope);
        $this->assertSame('aligned', $next['records'][0]['native_sales_replay']['state']);
        $receipt = $taskService->decide($scope['task']['id'], 2, 'confirm', $this->taskConfirmInput($scope, $review, $next),
            $this->admin->id, 'replay-task-confirm-' . Str::uuid());
        $this->assertSame('confirmed', $receipt['status']);
    }

    private function changeSaleWithoutCapture(int $id, array $fields): void
    {
        // Restore-like drift is simulated only in this guarded synthetic DB.
        $contract = app(NativeChangeContract::class);
        $version = $contract->installedProfile()['version'];
        \Modules\Accounting\Support\PostgresIntegrity::drop('documents', 'acct_capture_documents_update');
        DB::table('documents')->where('id', $id)->update($fields);
        $contract->install($version >= NativeChangeContract::PAYMENT_CONTEXT_VERSION,
            $version >= NativeChangeContract::PURCHASE_REVIEW_VERSION, $version === NativeChangeContract::TREASURY_CONTEXT_VERSION);
    }
}
