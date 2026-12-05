<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal;
use Illuminate\Support\Str;
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\{NativeChangeStream, NativeSalesBaseline, NativeSalesPaymentEvidence, ReconciliationService};
use Modules\Accounting\Support\{NativeChangeContract, TenantDB as DB};

trait NativeSalesCascadePaymentIntegrationAssertions
{
    public function test_native_sales_payment_history_seals_only_attributed_cascades_by_payment_date(): void
    {
        $foreignKey = 'sales_payment_history_test_cascade';
        DB::getSchemaBuilder()->table('document_payments', fn($t) => $t->foreign('document_id', $foreignKey)->references('id')->on('documents')->onDelete('cascade'));
        try {
            app(NativeChangeContract::class)->install(true);
            $this->assertNativeCascadePaymentHistory();
        } finally {
            DB::getSchemaBuilder()->table('document_payments', fn($t) => $t->dropForeign($foreignKey));
        }
    }

    private function assertNativeCascadePaymentHistory(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $issuer = DB::table('documents')->where('id', $fixture['id'])->value('issuer');
        $own = DB::table('documents')->insertGetId([...$this->capturedDocument(50), 'series' => 'COBRO-HISTORICO',
            'date_of_issue' => '2026-10-12', 'issuer' => $issuer, 'external_id' => (string) Str::uuid()]);
        $foreign = DB::table('documents')->insertGetId([...$this->capturedDocument(51), 'series' => 'COBRO-DE-OTRA-EMPRESA',
            'issuer' => '{"number":"J-99999999-9"}', 'external_id' => (string) Str::uuid()]);
        $changedIssuer = DB::table('documents')->insertGetId([...$this->capturedDocument(52),
            'issuer' => '{"number":"J-99999999-9"}', 'external_id' => (string) Str::uuid()]);
        $moveDestination = DB::table('documents')->insertGetId([...$this->capturedDocument(53),
            'issuer' => $issuer, 'external_id' => (string) Str::uuid()]);
        $changedBeforeCapture = DB::table('documents')->insertGetId([...$this->capturedDocument(54),
            'issuer' => '{"number":"J-99999999-9"}', 'external_id' => (string) Str::uuid()]);
        DB::table('document_payments')->insert([
            'document_id' => $changedBeforeCapture, 'date_of_payment' => $filters['from'], 'payment' => '987654.45',
        ]);
        DB::table('documents')->where('id', $changedBeforeCapture)->update(['issuer' => $issuer]);
        $outside = DB::table('document_payments')->insertGetId(['document_id' => $own, 'date_of_payment' => '2026-10-13', 'payment' => '99713']);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $payment = DB::table('document_payments')->insertGetId([
            'document_id' => $own, 'date_of_payment' => $filters['from'], 'currency_type_id' => 'USD',
            'payment' => '33.333333333333', 'tax_amount' => '0.285714285714', 'original_amount' => '10',
            'receipt_parent_id' => $outside, 'reversed_at' => '2026-11-10 13:30:00',
            'reference' => 'REFERENCIA-PRIVADA-EN-ORIGEN',
            'calculation_snapshot' => json_encode(Decimal::snapshot(['payment' => '100/3', 'tax_amount' => '2/7'], [])),
        ]);
        DB::table('document_payments')->insert(['document_id' => $foreign, 'date_of_payment' => $filters['from'], 'currency_type_id' => 'USD', 'payment' => '987654.42']);
        DB::table('document_payments')->insert([
            'document_id' => $changedIssuer, 'date_of_payment' => $filters['from'], 'payment' => '987654.43',
        ]);
        $moved = DB::table('document_payments')->insertGetId([
            'document_id' => $foreign, 'date_of_payment' => $filters['from'], 'payment' => '987654.44',
        ]);
        $unattributed = DB::table('document_payments')->insertGetId([
            'document_id' => $foreign, 'date_of_payment' => $filters['from'], 'payment' => '986541',
        ]);
        DB::table('document_payments')->where('id', $unattributed)->delete();
        DB::table('documents')->where('id', $changedIssuer)->update(['issuer' => $issuer]);
        DB::table('document_payments')->where('id', $moved)->update(['document_id' => $moveDestination]);
        DB::table('documents')->whereIn('id', [$own, $foreign, $changedIssuer, $moveDestination, $changedBeforeCapture])->delete();

        $cut = app(ReconciliationService::class);
        $before = $cut->show($cut->capture($filters, $this->admin->id, 'cascade-before-' . Str::uuid())['run_id']);
        $this->assertArrayNotHasKey('cascade_payments', $before['manifest']['native_sales_replay']);
        $stream->publish(100, $epoch);
        $early = $cut->show($cut->capture($filters, $this->admin->id, 'cascade-early-' . Str::uuid())['run_id']);
        $this->assertSame('awaiting_baseline', $early['manifest']['native_sales_replay']['status']);
        $this->assertSame(1, $early['manifest']['native_sales_replay']['cascade_payments']['record_count']);
        app(NativeSalesBaseline::class)->capture($epoch);

        // A different generation can reuse the native payment ID after its cascade.
        // The historical row must still identify the retained origin, not the live row.
        DB::table('document_payments')->insert([
            'id' => $payment, 'document_id' => $fixture['id'], 'date_of_payment' => $filters['from'],
            'currency_type_id' => 'VES', 'payment' => '12',
        ]);
        $saved = $cut->show($cut->capture($filters, $this->admin->id, 'cascade-verified-' . Str::uuid())['run_id']);
        $history = collect($saved['records'])->where('kind', NativeSalesPaymentEvidence::KIND)
            ->whereNull(NativeSalesPaymentEvidence::KIND . '.change')->values();
        $this->assertCount(1, $history);
        $row = $history->first();
        $data = $row[NativeSalesPaymentEvidence::KIND];
        $this->assertSame('verified', $saved['manifest']['native_sales_replay']['status']);
        $this->assertSame('COBRO-HISTORICO-50', $row['document']['number']);
        $this->assertSame((string) $own, $data['parent_id']);
        $this->assertSame((string) $payment, $data['payment_id']);
        $this->assertSame('2026-11-10 13:30:00', $data['reversed_at']);
        $this->assertSame('USD', $data['currency']);
        $this->assertEquals(['n' => '100', 'd' => '3'], $data['amounts']['payment']['exact']);
        $this->assertEquals(['n' => '2', 'd' => '7'], $data['amounts']['tax_amount']['exact']);
        $this->assertSame('33.333333333333', $data['amounts']['payment']['recorded']);
        $this->assertSame([], $row['metrics']);
        $this->assertNull($row['task_id']);
        $this->assertNull($row['document']['source_document_id']);
        $live = collect($saved['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertNotNull($live);
        $this->assertNotSame($live['identity'], $row['identity']);
        $this->assertStringNotContainsString('COBRO-DE-OTRA-EMPRESA', json_encode($saved));
        $this->assertStringNotContainsString('987654.42', json_encode($saved));
        $this->assertStringNotContainsString('987654.43', json_encode($saved));
        $this->assertStringNotContainsString('987654.44', json_encode($saved));
        $this->assertStringNotContainsString('987654.45', json_encode($saved));
        $this->assertStringNotContainsString('99713', json_encode($saved));
        $this->assertStringNotContainsString('986541', json_encode($saved));
        $this->assertStringNotContainsString('REFERENCIA-PRIVADA-EN-ORIGEN', json_encode($saved));
        $this->assertFalse($saved['manifest']['comparison_complete']);
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame($before, $cut->show($before['id']));
        $this->assertSame($early, $cut->show($early['id']));
    }
}
