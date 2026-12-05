<?php

namespace Modules\Accounting\Tests;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{NativeChangeStream, NativeSalesBaseline};
use Modules\Accounting\Support\{NativeSalesBaselineStorage as Storage, ReconciliationHash as H, TenantDB as DB};

trait NativeSalesBaselineIntegrationAssertions
{
    public function test_native_sales_baseline_freezes_heads_with_source_rows_across_late_commits(): void
    {
        $ids = [];
        for ($i = 1; $i <= 34; ++$i) {
            $ids[$i] = DB::table('documents')->insertGetId($this->capturedDocument($i));
        }
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        DB::table('documents')->where('id', $ids[2])->update(['state_type_id' => '11']);
        $receipt = $stream->publish(1, $epoch);
        $anchor = ['sequence' => 1, 'hash' => $receipt['stream_hash']];
        DB::table('documents')->where('id', $ids[5])->update(['state_type_id' => '11']);
        DB::table('documents')->where('id', $ids[3])->delete();

        $writer = $this->captureConnection('baseline_late_writer');
        $writer->beginTransaction();
        try {
            $writer->table('documents')->where('id', $ids[34])->update(['state_type_id' => '11']);
            $committedDuringScan = false;
            DB::listen(function (QueryExecuted $query) use ($writer, &$committedDuringScan): void {
                if (!$committedDuringScan && $query->connectionName === 'tenant' &&
                    str_contains($query->sql, 'from "documents" as "d" left join "accounting_native_capture_heads"')) {
                    $committedDuringScan = true;
                    $writer->commit();
                }
            });
            $baseline = app(NativeSalesBaseline::class);
            $cut = $baseline->capture($epoch, $anchor);
            $this->assertTrue($committedDuringScan);
            $this->assertSame(1, $cut['checkpoint_sequence']);
            $this->assertSame($anchor['hash'], $cut['checkpoint_hash']);
            $this->assertTrue($cut['external_checkpoint_matched_at_capture']);
            $this->assertSame(34, $cut['record_count']);
            $this->assertSame(1, $cut['tombstone_count']);
            $this->assertSame(3, $cut['page_count']);
            $snapshots = DB::table(Storage::PAGES)->where('epoch', $epoch)->orderBy('page')->pluck('records')
                ->flatMap(fn($json) => json_decode($json, true))->keyBy('native_id');
            $this->assertSame('11', $snapshots[$ids[5]]['image']['state_type_id']);
            $this->assertSame('1', $snapshots[$ids[5]]['revision']);
            $this->assertEquals(['native_id' => (string) $ids[3], 'revision' => '1', 'image' => null], $snapshots[$ids[3]]);
            $this->assertSame('0', $snapshots[$ids[34]]['revision']);
            $this->assertSame('01', $snapshots[$ids[34]]['image']['state_type_id']);
            $this->assertSame('11', DB::table('documents')->where('id', $ids[34])->value('state_type_id'));
            $this->assertStringNotContainsString('NEVER_COPY', json_encode($snapshots));

            $this->assertSame(4, $stream->publish(100, $epoch, $anchor)['sequence']);
            $new = DB::table('accounting_native_inbox')->where('epoch', $epoch)->where('stream_sequence', '>', 1)->get();
            $alreadyReflected = $new->filter(fn($event) => (int) $event->revision <= (int) $snapshots[$event->native_id]['revision']);
            $this->assertEqualsCanonicalizing([$ids[3], $ids[5]], $alreadyReflected->pluck('native_id')->all());
            $this->assertSame([$ids[34]], $new->pluck('native_id')->diff($alreadyReflected->pluck('native_id'))->values()->all());
            $this->assertSame($cut, $baseline->verify($epoch));
            $this->assertSame($cut, $baseline->capture($epoch, $anchor));
        } finally {
            if ($writer->transactionLevel() > 0) { $writer->rollBack(); }
            app('db')->purge('baseline_late_writer');
        }
    }

    public function test_native_sales_baseline_recovers_a_concurrent_empty_cut_from_a_new_snapshot(): void
    {
        $epoch = app(NativeChangeStream::class)->activate()['epoch'];
        $control = DB::table('accounting_native_capture_control')->where('epoch', $epoch)->first();
        $winner = ['format' => 'accounting.native-sales-baseline.v1', 'epoch' => $epoch, 'scope' => 'sales_header_rows_and_tombstones',
            'binding' => ['server_uuid' => $control->server_uuid, 'tenant_hash' => $control->tenant_hash,
                'contract_hash' => $control->contract_hash, 'activated_at' => $control->activated_at],
            'checkpoint_sequence' => 0, 'checkpoint_hash' => null, 'external_checkpoint_matched_at_capture' => false,
            'record_count' => 0, 'tombstone_count' => 0, 'pages' => []];
        $hash = H::content($winner);
        $other = $this->captureConnection('baseline_other_operator');
        $won = false;
        try {
            DB::listen(function (QueryExecuted $query) use ($other, $epoch, $winner, $hash, &$won): void {
                if (!$won && $query->connectionName === 'tenant' &&
                    str_starts_with($query->sql, 'select * from "accounting_native_sales_baselines"')) {
                    $won = true;
                    $other->transaction(function () use ($other, $epoch, $winner, $hash): void {
                        $other->table(Storage::MANIFESTS)->insert(['epoch' => $epoch]);
                        $other->table(Storage::MANIFESTS)->where('epoch', $epoch)->update([
                            'manifest' => json_encode($winner, JSON_THROW_ON_ERROR), 'manifest_hash' => $hash,
                        ]);
                    });
                }
            });
            $cut = app(NativeSalesBaseline::class)->capture($epoch);
            $this->assertTrue($won);
            $this->assertSame($hash, $cut['manifest_hash']);
            $this->assertSame(0, $cut['checkpoint_sequence']);
            $this->assertNull($cut['checkpoint_hash']);
            $this->assertFalse($cut['external_checkpoint_matched_at_capture']);
            $this->assertSame(0, $cut['record_count']);
            $this->assertSame(1, DB::table(Storage::MANIFESTS)->count());
        } finally {
            app('db')->purge('baseline_other_operator');
        }
    }

    public function test_native_sales_baseline_refuses_mutations_and_missing_schema_guards(): void
    {
        DB::table('documents')->insert($this->capturedDocument(1));
        $epoch = app(NativeChangeStream::class)->activate()['epoch'];
        $baseline = app(NativeSalesBaseline::class);
        $cut = $baseline->capture($epoch);
        foreach ([
            fn() => DB::table(Storage::MANIFESTS)->where('epoch', $epoch)->update(['manifest_hash' => str_repeat('b', 64)]),
            fn() => DB::table(Storage::PAGES)->where('epoch', $epoch)->delete(),
            fn() => DB::table(Storage::PAGES)->insert(['epoch' => $epoch, 'page' => 2, 'records' => '[]', 'page_hash' => str_repeat('b', 64)]),
        ] as $mutate) {
            try {
                $mutate();
                $this->fail('La evidencia sellada no admite cambios ni páginas anexadas.');
            } catch (QueryException $rejected) {
                $this->assertSame('45000', $rejected->errorInfo[0]);
            }
        }
        $this->assertSame($cut, $baseline->verify($epoch));
        \Modules\Accounting\Support\PostgresIntegrity::drop('accounting_native_sales_baseline_pages', 'acct_native_base_page_update');
        try {
            $baseline->verify($epoch);
            $this->fail('La revisión debe comprobar también los guardas de persistencia.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_SALES_BASELINE_SCHEMA', $problem->errorCode);
        }
    }
}
