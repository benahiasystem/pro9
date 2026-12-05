<?php

namespace Modules\Accounting\Tests;

use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Modules\Accounting\Services\{NativeChangeStream, NativeSalesPaymentEvidence, ReconciliationService};
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

trait NativePaymentContextIntegrationAssertions
{
    public function test_native_payment_context_keeps_an_active_v1_epoch_and_its_event_hashes(): void
    {
        $contract = app(NativeChangeContract::class);
        $stream = app(NativeChangeStream::class);
        $contract->changePaymentContextWhenInactive(false);
        $original = $contract->fingerprint();
        $this->assertSame(H::content($contract->definitions()), $original);
        $epoch = $stream->activate()['epoch'];
        $sale = DB::table('documents')->insertGetId($this->capturedDocument(1));
        DB::table('document_payments')->insert(['document_id' => $sale, 'date_of_payment' => '2026-11-10', 'payment' => '12']);
        $old = $stream->publish(100, $epoch);
        $contract->changePaymentContextWhenInactive(true);
        $this->assertSame($original, $contract->fingerprint());
        $this->assertSame($old['stream_hash'], $stream->verify($epoch)['stream_hash']);
        $row = DB::table('accounting_native_inbox')->where('resource_table', 'document_payments')->first();
        $this->assertSame(1, (int) $row->contract_version);
        $this->assertArrayNotHasKey('payment_parents', json_decode($row->body, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_native_payment_context_preserves_each_parent_at_the_mutation_and_rolls_back(): void
    {
        $contract = app(NativeChangeContract::class);
        $contract->changePaymentContextWhenInactive(true);
        $original = $contract->definitions();
        $new = $contract->definitions(true);
        $this->assertSame(['acct_capture_document_payments_insert', 'acct_capture_document_payments_update', 'acct_capture_document_payments_delete'],
            array_keys(array_filter($new, fn($value, $key) => $original[$key] !== $value, ARRAY_FILTER_USE_BOTH)));
        $this->assertSame(H::content($new), $contract->fingerprint());
        $from = DB::table('documents')->insertGetId([...$this->capturedDocument(1), 'external_id' => $generationA = (string) Str::uuid()]);
        $to = DB::table('documents')->insertGetId([...$this->capturedDocument(2), 'external_id' => $generationB = (string) Str::uuid(),
            'issuer' => '{"number":"J-99999999-9","private":"NEVER_COPY_PAYER_DETAIL"}']);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];

        DB::beginTransaction();
        try {
            DB::table('document_payments')->insert(['document_id' => $from, 'date_of_payment' => '2026-11-10', 'payment' => '12']);
            $this->assertDatabasePaymentParents(1, null, $generationA);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('accounting_native_outbox')->count());
        $this->assertSame(0, DB::table('accounting_native_pending')->count());

        $payment = DB::table('document_payments')->insertGetId(['document_id' => $from, 'date_of_payment' => '2026-11-10', 'payment' => '125.000000000001']);
        $this->assertDatabasePaymentParents(1, null, $generationA);
        DB::table('document_payments')->where('id', $payment)->update(['document_id' => $to]);
        $this->assertDatabasePaymentParents(2, $generationA, $generationB);
        DB::table('document_payments')->where('id', $payment)->update(['document_id' => $to]);
        $this->assertSame(2, DB::table('accounting_native_outbox')->count());

        DB::transaction(function () use ($to, $payment) {
            DB::table('documents')->where('id', $to)->update(['issuer' => '{"number":"J-33333333-3"}']);
            DB::table('document_payments')->where('id', $payment)->delete();
        });
        $body = $this->assertDatabasePaymentParents(3, $generationB, null);
        $this->assertSame('125.000000000001', $body['before']['payment']);
        $this->assertSame('J-33333333-3', $body['payment_parents']['before']['issuer_number']);
        $this->assertStringNotContainsString('NEVER_COPY', json_encode(DB::table('accounting_native_outbox')->get()));
        $published = $stream->publish(100, $epoch);
        $this->assertSame(4, $published['published']);
        $this->assertSame($published['stream_hash'], $stream->verify($epoch)['stream_hash']);
    }

    public function test_native_payment_context_waits_for_a_parent_change_and_retains_only_a_committed_payment_event(): void
    {
        app(NativeChangeContract::class)->changePaymentContextWhenInactive(true);
        $generation = (string) Str::uuid();
        $document = DB::table('documents')->insertGetId([...$this->capturedDocument(1), 'external_id' => $generation]);
        $payment = DB::table('document_payments')->insertGetId(['document_id' => $document, 'date_of_payment' => '2026-11-10', 'payment' => '12']);
        app(NativeChangeStream::class)->activate();
        $writer = $this->captureConnection('native_payment_context_parent_writer');
        $timeout = DB::selectOne('SHOW lock_timeout', [], false)->lock_timeout;
        DB::statement("SET lock_timeout = '1s'");
        $writer->beginTransaction();
        try {
            $writer->table('documents')->where('id', $document)->update(['issuer' => '{"number":"J-33333333-3"}']);
            try {
                DB::transaction(fn() => DB::table('document_payments')->where('id', $payment)->update(['payment' => '13']));
                $this->fail('La captura debe esperar la escritura concurrente del padre.');
            } catch (QueryException $error) {
                $this->assertSame('55P03', $error->errorInfo[0]);
            }
            $this->assertSame(0, DB::table('accounting_native_outbox')->count());
            $writer->commit();
        } finally {
            if ($writer->transactionLevel()) { $writer->rollBack(); }
            app('db')->purge('native_payment_context_parent_writer');
            DB::selectOne("SELECT set_config('lock_timeout', ?, false)", [$timeout], false);
        }

        DB::table('document_payments')->where('id', $payment)->update(['payment' => '13']);
        $body = $this->assertDatabasePaymentParents(1, $generation, $generation);
        $this->assertSame('J-33333333-3', $body['payment_parents']['after']['issuer_number']);
        $this->assertSame('12.000000000000', $body['before']['payment']);
        $this->assertSame('13.000000000000', $body['after']['payment']);
    }

    public function test_native_payment_context_seals_only_proved_images_for_the_book(): void
    {
        app(NativeChangeContract::class)->changePaymentContextWhenInactive(true);
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $own = $fixture['id'];
        $issuer = DB::table('documents')->where('id', $own)->value('issuer');
        $other = DB::table('documents')->insertGetId([...$this->capturedDocument(8), 'series' => 'OWNERSHIP-CASE',
            'issuer' => '{"number":"J-99999999-9"}', 'external_id' => (string) Str::uuid()]);
        $preexisting = DB::table('document_payments')->insertGetId([
            'document_id' => $own, 'date_of_payment' => $filters['from'], 'payment' => '987654.43',
        ]);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        DB::table('document_payments')->where('id', $preexisting)->update(['payment' => '5']);
        $payment = DB::table('document_payments')->insertGetId([
            'document_id' => $own, 'date_of_payment' => $filters['from'], 'payment' => '20',
        ]);
        DB::table('document_payments')->where('id', $payment)->update(['document_id' => $other, 'payment' => '987654.42']);
        DB::transaction(function () use ($other, $payment, $issuer) {
            DB::table('documents')->where('id', $other)->update(['issuer' => $issuer]);
            DB::table('document_payments')->where('id', $payment)->update(['payment' => '987654.44']);
        });
        DB::table('document_payments')->where('id', $payment)->update(['payment' => '987654.45']);
        DB::table('document_payments')->where('id', $payment)->delete();
        $stable = DB::table('document_payments')->insertGetId([
            'document_id' => $own, 'date_of_payment' => '2026-10-01', 'payment' => '12',
        ]);
        for ($revision = 13; $revision <= 30; $revision++) {
            DB::table('document_payments')->where('id', $stable)->update(['payment' => (string) $revision]);
        }
        DB::table('document_payments')->where('id', $stable)->update(['date_of_payment' => $filters['from']]);
        DB::table('document_payments')->where('id', $stable)->update(['payment' => '31']);
        $stream->publish(100, $epoch);

        $service = app(ReconciliationService::class);
        $result = $service->show($service->capture($filters, $this->admin->id, 'payment-context-' . Str::uuid())['run_id']);
        $this->assertSame(5, $result['manifest']['native_sales_replay']['payment_changes']['record_count']);
        $this->assertArrayNotHasKey('cascade_payments', $result['manifest']['native_sales_replay']);
        $rows = collect($result['records'])->where('kind', NativeSalesPaymentEvidence::KIND)->values();
        $this->assertCount(5, $rows);
        $images = $rows->pluck(NativeSalesPaymentEvidence::KIND);
        $this->assertSame(['20.000000000000', '20.000000000000', '30.000000000000', '30.000000000000', '31.000000000000'],
            $images->pluck('amounts.payment.recorded')->sort(SORT_NATURAL)->values()->all());
        $this->assertSame(2, $images->where('change.side', 'before')->count());
        $this->assertSame(3, $images->where('change.side', 'after')->count());
        foreach ($rows as $row) {
            $this->assertSame([], $row['metrics']);
            $this->assertNull($row['task_id']);
        }
        $this->assertStringNotContainsString('987654.42', json_encode($result));
        $this->assertStringNotContainsString('987654.43', json_encode($result));
        $this->assertStringNotContainsString('987654.44', json_encode($result));
        $this->assertStringNotContainsString('987654.45', json_encode($result));
        $this->assertFalse($result['manifest']['comparison_complete']);
    }

    public function test_native_payment_context_seals_only_the_unique_treasury_insert_in_the_receipt_transaction(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $createPayment = fn(array $extra = []) => DB::table('document_payments')->insertGetId($extra + [
            'document_id' => $fixture['id'], 'date_of_payment' => $filters['from'], 'payment' => '20',
            'payment_method_type_id' => '03', 'currency_type_id' => 'VES',
        ]);
        $createMovement = fn($payment) => DB::table('global_payments')->insertGetId([
            'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $payment,
            'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 9,
            'report_context' => json_encode(['version' => 2, 'date' => $filters['from'], 'currency_type_id' => 'VES',
                'direction' => 'income', 'method' => ['catalog' => 'payment_method_types', 'id' => '03',
                    'collection_kind' => 'account', 'bank_account_id' => 9]], JSON_THROW_ON_ERROR),
        ]);
        [$payment, $movement] = DB::transaction(function () use ($createPayment, $createMovement) {
            $payment = $createPayment();
            return [$payment, $createMovement($payment)];
        });
        $createMovement($createPayment());
        DB::transaction(function () use ($createPayment, $createMovement) {
            $payment = $createPayment();
            $createMovement($payment);
            $createMovement($payment);
        });
        DB::transaction(function () use ($createPayment, $createMovement) {
            $payment = $createPayment(['payment_method_snapshot' => '{"receipt_origin":{"id":"100"}}']);
            $createMovement($payment);
        });
        $stream->publish(100, $epoch);
        $service = app(ReconciliationService::class);
        $run = $service->capture($filters, $this->admin->id, 'treasury-receipt-' . Str::uuid());
        $result = $service->show($run['run_id']);
        $rows = collect($result['records'])->where('kind', NativeSalesPaymentEvidence::KIND)->values();
        $this->assertCount(4, $rows);
        $proved = $rows->pluck(NativeSalesPaymentEvidence::KIND)->filter(fn($row) => isset($row['treasury_at_receipt']))->sole();
        $this->assertSame((string) $payment, $proved['payment_id']);
        $this->assertSame((string) $movement, $proved['treasury_at_receipt']['movement_id']);
        $this->assertSame('9', $proved['treasury_at_receipt']['destination_id']);
        $this->assertSame([[], [], [], []], $rows->pluck('metrics')->all());

        $altered = DB::transaction(function () use ($createPayment, $createMovement) {
            $payment = $createPayment();
            $createMovement($payment);
            return $payment;
        });
        [$moved, $destination] = DB::transaction(function () use ($createPayment, $createMovement) {
            $payment = $createPayment();
            return [$payment, $createMovement($payment)];
        });
        DB::transaction(function () use ($moved, $destination, $filters) {
            DB::table('document_payments')->where('id', $moved)->update(['reversed_at' => $filters['from'].' 17:30:00']);
            DB::table('global_payments')->where('id', $destination)->update(['destination_id' => 10]);
        });
        DB::table('document_payments')->where('id', $altered)->update(['payment' => '21']);
        DB::table('document_payments')->whereIn('id', [$payment, $altered])->update(['reversed_at' => $filters['from'].' 17:30:00']);
        $stream->publish(100, $epoch);
        $new = $service->show($service->capture($filters, $this->admin->id, 'treasury-reversal-' . Str::uuid())['run_id']);
        $reversals = collect($new['records'])->where('kind', NativeSalesPaymentEvidence::KIND)
            ->pluck(NativeSalesPaymentEvidence::KIND)->filter(fn($row) => $row['reversed_at'] !== null);
        $this->assertCount(3, $reversals);
        $this->assertSame($proved['treasury_at_receipt'], $reversals->firstWhere('payment_id', (string) $payment)['original_treasury_on_reversal']);
        $this->assertArrayNotHasKey('original_treasury_on_reversal', $reversals->firstWhere('payment_id', (string) $altered));
        $this->assertArrayNotHasKey('original_treasury_on_reversal', $reversals->firstWhere('payment_id', (string) $moved));
        $this->assertSame($result, $service->show($run['run_id']));
    }

    private function assertDatabasePaymentParents(int $revision, ?string $before, ?string $after): array
    {
        $event = DB::table('accounting_native_outbox')->where('resource_table', 'document_payments')->where('revision', $revision)->first();
        $this->assertNotNull($event);
        $this->assertSame(2, (int) $event->contract_version);
        $body = json_decode($event->body, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($before, $body['payment_parents']['before']['external_id'] ?? null);
        $this->assertSame($after, $body['payment_parents']['after']['external_id'] ?? null);
        return $body;
    }
}
