<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Services\{NativeChangeStream, NativeSalesBaseline, NativeSalesPaymentBaseline, NativeSalesPaymentReplay};
use Modules\Accounting\Support\{NativeChangeContract, TenantDB as DB};

trait NativeSalesPaymentReplayIntegrationAssertions
{
    public function test_native_sales_payment_replay_honors_pending_cascades_and_reused_ids(): void
    {
        $fk = 'test_sales_payment_replay_fk';
        DB::getSchemaBuilder()->table('document_payments', fn($table) => $table->foreign('document_id', $fk)->references('id')->on('documents')->onDelete('cascade'));
        try {
            $this->assertNativeSalesPaymentReplay();
        } finally {
            DB::getSchemaBuilder()->table('document_payments', fn($table) => $table->dropForeign($fk));
        }
    }

    private function assertNativeSalesPaymentReplay(): void
    {
        app(NativeChangeContract::class)->install(true);
        $stream = app(NativeChangeStream::class);
        $headers = app(NativeSalesBaseline::class);
        $baseline = app(NativeSalesPaymentBaseline::class);
        $replay = app(NativeSalesPaymentReplay::class);
        $old = DB::table('documents')->insertGetId([...$this->capturedDocument(60), 'external_id' => (string) Str::uuid()]);
        $active = DB::table('documents')->insertGetId([...$this->capturedDocument(61), 'external_id' => (string) Str::uuid()]);
        $untouched = DB::table('documents')->insertGetId([...$this->capturedDocument(62), 'external_id' => (string) Str::uuid()]);
        $date = '2026-11-10';
        $opening = DB::table('document_payments')->insertGetId([
            'document_id' => $old, 'date_of_payment' => $date, 'payment' => '635212.123456789012',
        ]);
        $epoch = $stream->activate()['epoch'];
        $headers->capture($epoch);
        $tracked = DB::table('document_payments')->insertGetId(['document_id' => $old, 'date_of_payment' => $date, 'payment' => '25']);
        $preexisting = DB::table('document_payments')->insertGetId(['document_id' => $active, 'date_of_payment' => $date, 'payment' => '36']);
        $stillPresent = DB::table('document_payments')->insertGetId(['document_id' => $untouched, 'date_of_payment' => $date, 'payment' => '56']);
        DB::table('documents')->where('id', $old)->delete();
        $cut = $baseline->capture($epoch);
        $first = $replay->verify($epoch);
        $this->assertSame($cut['manifest_hash'], $first['baseline_manifest_hash']);
        $this->assertSame(0, $first['published_through']);
        $this->assertSame(2, $first['row_states']['present']);
        $this->assertSame(1, $first['row_states']['observed_absence']);

        $stream->publish(100, $epoch);
        $known = $replay->verify($epoch);
        $this->assertSame(1, $known['row_states']['cascade_deletion']);
        $this->assertSame(1, $known['row_states']['unverifiable']); // The opening payment left no child revision.
        $this->assertSame(0, $known['row_states']['observed_absence']);
        $this->assertSame(3, $known['already_observed_child_events']);
        $this->assertSame(1, $known['proved_cascade_transitions']);

        DB::table('documents')->where('id', $active)->delete();
        DB::table('document_payments')->insert(['id' => $preexisting, 'document_id' => $untouched, 'date_of_payment' => $date, 'payment' => '37']);
        DB::table('document_payments')->where('id', $stillPresent)->delete();
        DB::table('document_payments')->where('id', $preexisting)->update(['payment' => '38']);
        $stream->publish(100, $epoch);
        $result = $replay->verify($epoch);
        $this->assertSame(['present' => 1, 'observed_absence' => 0, 'explicit_deletion' => 1, 'cascade_deletion' => 1, 'unverifiable' => 1], $result['row_states']);
        $this->assertSame(3, $result['applied_child_events']);
        $this->assertSame(2, $result['proved_cascade_transitions']);
        $this->assertFalse($result['transactional_source_boundary']);
        $this->assertSame(1, (int) DB::table('accounting_native_capture_heads')->where('resource_table', 'document_payments')->where('native_id', $tracked)->value('revision'));
        $this->assertFalse(DB::table('accounting_native_capture_heads')->where('resource_table', 'document_payments')->where('native_id', $opening)->exists());
        $this->assertStringNotContainsString('635212.123456789012', json_encode($result));
        $this->assertSame($result, $replay->verify($epoch));
    }
}
