<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\{NativeChangeStream, NativeSalesBaseline, NativeSalesPaymentBaseline};
use Modules\Accounting\Support\{NativeChangeContract, NativeSalesBaselineStorage as Storage, TenantDB as DB};

trait NativeSalesPaymentBaselineIntegrationAssertions
{
    public function test_native_sales_payment_baseline_preserves_an_independent_observation_and_pending_rows(): void
    {
        $stream = app(NativeChangeStream::class);
        $baseline = app(NativeSalesPaymentBaseline::class);
        $sale = DB::table('documents')->insertGetId([...$this->capturedDocument(1), 'external_id' => (string) Str::uuid()]);
        $date = '2026-11-10';
        $preexisting = DB::table('document_payments')->insertGetId([
            'document_id' => $sale, 'date_of_payment' => $date, 'payment' => '6.000000000001',
        ]);
        $epoch = $stream->activate()['epoch'];
        try {
            $baseline->capture($epoch);
            $this->fail('La observación de cobros requiere una referencia sellada de cabeceras.');
        } catch (ApiProblem $error) {
            $this->assertSame('NATIVE_SALES_BASELINE_MISSING', $error->errorCode);
        }
        $headers = app(NativeSalesBaseline::class)->capture($epoch);
        $pending = DB::table('document_payments')->insertGetId([
            'document_id' => $sale, 'date_of_payment' => $date, 'payment' => '33.333333333333',
            'calculation_snapshot' => json_encode(Decimal::snapshot(['payment' => '100/3'], [])),
        ]);
        $deleted = DB::table('document_payments')->insertGetId([
            'document_id' => $sale, 'date_of_payment' => $date, 'payment' => '42',
        ]);
        DB::table('document_payments')->where('id', $deleted)->delete();
        $otherIssuer = '{"number":"J-99999999-9"}';
        DB::table('documents')->where('id', $sale)->update(['issuer' => $otherIssuer]);
        $orphan = DB::table('document_payments')->insertGetId([
            'document_id' => 999999, 'date_of_payment' => $date, 'payment' => '1',
        ]);

        $summary = $baseline->capture($epoch);
        $this->assertSame('independent_observation', $summary['basis']);
        $this->assertSame($headers['manifest_hash'], $summary['sales_header_baseline_hash']);
        $this->assertSame(0, $summary['checkpoint_sequence']);
        $this->assertNull($summary['checkpoint_hash']);
        $this->assertSame(4, $summary['record_count']);
        $this->assertSame(1, $summary['observed_absence_count']);
        $this->assertSame(2, $summary['page_count']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T.*Z$/', $summary['observation_started_at']);

        $pages = DB::table(Storage::PAYMENT_PAGES)->where('epoch', $epoch)->orderBy('page')->pluck('records');
        $observed = collect(json_decode($pages[0], true, 512, JSON_THROW_ON_ERROR))->keyBy('native_id');
        $absent = json_decode($pages[1], true, 512, JSON_THROW_ON_ERROR)[0];
        $this->assertSame('0', $observed[$preexisting]['revision']);
        $this->assertNull($observed[$preexisting]['last_event_action']);
        $this->assertSame('6.000000000001', $observed[$preexisting]['image']['payment']);
        $this->assertSame('1', $observed[$pending]['revision']);
        $this->assertSame('J-99999999-9', $observed[$pending]['parent_at_observation']['issuer_number']);
        $this->assertEquals(['n' => '100', 'd' => '3'], $observed[$pending]['image']['calculation_snapshot_values']['payment']);
        $this->assertNull($observed[$orphan]['parent_at_observation']);
        $this->assertSame((string) $deleted, $absent['native_id']);
        $this->assertSame('delete', $absent['last_event_action']);
        $this->assertNull($absent['image']);

        $stream->publish(100, $epoch);
        DB::table('document_payments')->where('id', $pending)->update(['payment' => '9']);
        $this->assertSame($summary, $baseline->capture($epoch));
        $this->assertSame($summary, $baseline->verify($epoch));
        $this->assertSame($headers, app(NativeSalesBaseline::class)->verify($epoch));
    }

    public function test_native_sales_payment_baseline_has_immutable_pages_and_detects_schema_drift(): void
    {
        DB::table('documents')->insertGetId([...$this->capturedDocument(2), 'external_id' => (string) Str::uuid()]);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        DB::table('document_payments')->insert(['document_id' => 1, 'date_of_payment' => '2026-11-10', 'payment' => '1']);
        app(NativeSalesBaseline::class)->capture($epoch);
        $baseline = app(NativeSalesPaymentBaseline::class);
        $baseline->capture($epoch);

        try {
            DB::table(Storage::PAYMENT_PAGES)->where('epoch', $epoch)->update(['records' => '[]']);
            $this->fail('La página sellada debe ser inmutable.');
        } catch (QueryException $error) {
            $this->assertSame('45000', $error->errorInfo[0]);
        }
        \Modules\Accounting\Support\PostgresIntegrity::drop('accounting_native_sales_payment_base_pages', 'acct_native_pay_base_page_update');
        try {
            $baseline->verify($epoch);
            $this->fail('La verificación debe rechazar la pérdida de una protección.');
        } catch (ApiProblem $error) {
            $this->assertSame('NATIVE_SALES_BASELINE_SCHEMA', $error->errorCode);
        }
        DB::table(Storage::PAYMENT_PAGES)->where('epoch', $epoch)->update(['records' => '[]']);
        Storage::install(true);
        $this->expectException(ApiProblem::class);
        $this->expectExceptionMessage('La línea base de cobros no coincide');
        $baseline->verify($epoch);
    }
}
