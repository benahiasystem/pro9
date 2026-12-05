<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Services\{NativeChangeStream, NativePurchasePaymentEvidence, ReconciliationService};
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

trait NativePurchasePaymentEvidenceIntegrationAssertions
{
    public function test_native_purchase_payment_baseline_preserves_its_initial_observation(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $preExisting = DB::table('purchase_payments')->insertGetId([
            'purchase_id' => $fixture['id'], 'date_of_payment' => $fixture['date'],
            'payment' => '15', 'payment_method_type_id' => '03',
        ]);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $this->accreditPurchaseFixture($fixture['id']);
        $id = DB::table('purchase_payments')->insertGetId([
            'purchase_id' => $fixture['id'], 'date_of_payment' => $fixture['date'],
            'payment' => '20', 'payment_method_type_id' => '03',
        ]);
        $service = app(\Modules\Accounting\Services\NativePurchasePaymentBaseline::class);
        $receipt = $service->capture($epoch);
        $table = \Modules\Accounting\Services\NativePurchasePaymentBaseline::TABLE;
        $records = json_decode(DB::table($table)->where('epoch', $epoch)->value('records'), true, 512, JSON_THROW_ON_ERROR);
        $original = collect($records)->firstWhere('payment.id', (string) $id);
        $this->assertSame((string) $id, $original['payment']['id']);
        $this->assertNotNull($original['review']['event_id']);
        $this->assertSame(1, $original['payment_revision']);
        $this->assertSame(0, collect($records)->firstWhere('payment.id', (string) $preExisting)['payment_revision']);
        $filters = ['from' => $fixture['date'], 'to' => $fixture['date']];
        $cut = $this->purchasePaymentCut($filters);
        $observed = collect($this->purchasePaymentRows($cut))->where('payment_id', (string) $id)->firstWhere('origin', 'baseline_observation');
        $this->assertSame((string) $id, $observed['payment_id']);
        $this->assertSame($receipt['manifest_hash'], $observed['baseline']['baseline_manifest_hash']);
        $this->assertSame('20.000000000000', $observed['amount']['recorded']);
        $otherSource = DB::table('companies')->insertGetId(['name' => 'SAB ficticio B', 'number' => $this->b->tax_id]);
        $this->b->settings = [...($this->b->settings ?? []), 'source_company_id' => $otherSource];
        $this->b->save();
        app(CompanyContext::class)->run($this->b->fresh(), function () use ($filters) {
            $this->assertSame([], $this->purchasePaymentRows($this->purchasePaymentCut($filters)));
        });
        $this->assertStringEndsWith('Z', $receipt['observation_started_at']);
        try {
            DB::table($table)->where('epoch', $epoch)->update(['records' => '[]']);
            $this->fail('La línea base debe quedar sellada.');
        } catch (\Illuminate\Database\QueryException $error) {
            $this->assertStringContainsString('La línea base de pagos de compras es inmutable.', $error->getMessage());
        }
        DB::table('purchase_payments')->where('id', $id)->update(['payment' => '21']);
        $stream->publish(100, $epoch);
        $this->assertSame($receipt, $service->verify($epoch));
        $this->assertSame($receipt, $service->capture($epoch));
        $replay = app(\Modules\Accounting\Services\NativePurchasePaymentReplay::class);
        $updated = $replay->verify($epoch);
        $this->assertSame(0, $updated['row_states']['unverifiable']);
        $this->assertSame($receipt['manifest_hash'], $updated['baseline_manifest_hash']);
        DB::table('purchase_payments')->where('id', $id)->delete();
        $beforePublication = $replay->verify($epoch);
        $this->assertSame($updated['state_hash'], $beforePublication['state_hash']);
        $stream->publish(100, $epoch);
        $deleted = $replay->verify($epoch);
        $this->assertSame($updated['row_states']['present'] - 1, $deleted['row_states']['present']);
        $this->assertSame(1, $deleted['row_states']['explicit_deletion']);
        $this->assertNotSame($updated['state_hash'], $deleted['state_hash']);
        $later = $this->purchasePaymentCut($filters);
        $this->assertSame($observed, collect($this->purchasePaymentRows($later))->where('payment_id', (string) $id)->firstWhere('origin', 'baseline_observation'));
        DB::table('purchase_payments')->where('id', $preExisting)->delete();
        $stream->publish(100, $epoch);
        $recoveredCut = $this->purchasePaymentCut($filters);
        $recovered = collect($this->purchasePaymentRows($recoveredCut))
            ->where('payment_id', (string) $preExisting)->firstWhere('side', 'before');
        $this->assertNotNull($recovered);
        $this->assertSame('delete', $recovered['action']);
        $this->assertSame($receipt['manifest_hash'], $recovered['baseline_predecessor_hash']);
        $this->assertSame('15.000000000000', $recovered['amount']['recorded']);
        $this->assertArrayNotHasKey('treasury_reversal', $recovered);
        $tampered = $recoveredCut['records'];
        foreach ($tampered as &$record) {
            $row = $record[NativePurchasePaymentEvidence::KIND] ?? [];
            if (!isset($row['baseline_predecessor_hash'])) { continue; }
            $row['baseline_predecessor_hash'] = str_repeat('a', 64);
            unset($row['projection_hash']);
            $record[NativePurchasePaymentEvidence::KIND] = [...$row, 'projection_hash' => H::content($row)];
        }
        unset($record);
        try {
            app(NativePurchasePaymentEvidence::class)->verifySealed($recoveredCut['manifest'], $tampered);
            $this->fail('El antecedente debe corresponder al mismo pago en el corte sellado.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_PURCHASE_PAYMENT_EVIDENCE_INTEGRITY', $problem->errorCode);
        }
        app(CompanyContext::class)->run($this->b->fresh(), function () use ($filters) {
            $this->assertSame([], $this->purchasePaymentRows($this->purchasePaymentCut($filters)));
        });
        $this->assertSame($cut, app(ReconciliationService::class)->show($cut['id']));
    }

    /** @dataProvider nativePurchaseRemovalOrigins */
    public function test_native_purchase_payment_removal_records_document_currency_without_a_cash_movement(bool $initial, bool $withPurchase = false): void
    {
        $fixture = $this->purchaseReviewFixture();
        DB::getSchemaBuilder()->table('purchases', function ($table) {
            $table->boolean('total_canceled')->default(false);
        });
        $date = $fixture['date'];
        $currency = DB::table('purchases')->where('id', $fixture['id'])->value('currency_type_id');
        $insert = fn() => DB::table('purchase_payments')->insertGetId([
            'purchase_id' => $fixture['id'], 'date_of_payment' => $date, 'payment' => '20',
        ]);
        $id = $initial ? $insert() : null;
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $this->accreditPurchaseFixture($fixture['id']);
        $id ??= $insert();
        $stream->publish(100, $epoch);
        $baseline = $initial ? app(\Modules\Accounting\Services\NativePurchasePaymentBaseline::class)->capture($epoch) : null;
        $later = \Illuminate\Support\Carbon::parse($date, 'America/Caracas')->addDay()->setHour(12);
        \Illuminate\Support\Facades\Date::setTestNow($later);
        $service = app(\Modules\Accounting\Services\NativePurchasePaymentRemoval::class);
        $remove = function () use ($withPurchase, $fixture, $id, $service) {
            if (!$withPurchase) {
                $service->remove($id);
                return;
            }
            DB::transaction(function () use ($fixture, $service) {
                $purchase = \App\Models\Tenant\Purchase::withoutEagerLoads()->lockForUpdate()->findOrFail($fixture['id']);
                $service->removePaymentsBeforeDeletingPurchase($purchase);
                $purchase->delete();
            });
        };
        $table = \Modules\Accounting\Services\NativePurchasePaymentRemoval::TABLE;
        DB::beginTransaction();
        try {
            $remove();
            $this->assertSame(1, DB::table($table)->count());
        } finally {
            DB::rollBack();
        }
        $this->assertTrue(DB::table('purchase_payments')->where('id', $id)->exists());
        $this->assertSame(0, DB::table($table)->count());
        $remove();
        $this->assertSame(!$withPurchase, DB::table('purchases')->where('id', $fixture['id'])->exists());
        $this->assertFalse(DB::table('purchase_payments')->where('id', $id)->exists());
        $event = DB::table('accounting_native_outbox')->where('epoch', $epoch)
            ->where('resource_table', 'purchase_payments')->where('native_id', $id)->where('action', 'delete')->sole();
        $proof = DB::table($table)->sole();
        $this->assertSame($event->event_uuid, $proof->event_uuid);
        $this->assertSame(now('America/Caracas')->toDateString(), $proof->effective_date);
        $this->assertSame($currency, $proof->currency);
        $this->assertSame(H::content(json_decode($event->body, false, 512, JSON_THROW_ON_ERROR)), $proof->event_body_hash);
        $published = $stream->publish(100, $epoch);
        $this->assertGreaterThanOrEqual(1, $published['published']);
        if (!$initial && !$withPurchase) {
            $checkpoint = ['sequence' => $published['sequence'], 'hash' => $published['stream_hash']];
            $readiness = app(\Modules\Accounting\Services\RecoveryReadiness::class);
            $verify = fn(?string $digest = null) => $readiness->verify(
                'accounting-test.localhost', 'manual', $epoch, $checkpoint, $digest);
            $expected = $verify();
            $this->assertSame(1, $expected['native']['purchase_payment_removal_recovery']['count']);
            $this->assertTrue($verify($expected['controls_sha256'])['external_controls_matched']);
            DB::transaction(function () use ($table, $event, $verify, $expected) {
                DB::beginTransaction();
                try {
                    DB::statement("ALTER TABLE $table DISABLE TRIGGER accounting_purchase_payment_removal_delete");
                    DB::table($table)->where('event_uuid', $event->event_uuid)->delete();
                    DB::statement("ALTER TABLE $table ENABLE TRIGGER accounting_purchase_payment_removal_delete");
                    $missing = $verify($expected['controls_sha256']);
                    $this->assertTrue($missing['native']['external_checkpoint_matched']);
                    $this->assertFalse($missing['external_controls_matched']);
                    $this->assertSame('blocked', $missing['state']);
                } finally {
                    DB::rollBack();
                }
            });
        }
        $day = $later->toDateString();
        $cut = $this->purchasePaymentCut(['from' => $day, 'to' => $day]);
        $rows = collect($this->purchasePaymentRows($cut))->where('payment_id', (string) $id);
        $reversal = $rows->firstWhere('action', 'delete');
        $this->assertSame($day, $reversal['document_application_reversal']['date']);
        $this->assertSame($currency, $reversal['document_application_reversal']['currency']);
        $this->assertArrayNotHasKey('treasury_reversal', $reversal);
        if ($initial) {
            $anchor = $rows->firstWhere('action', 'baseline');
            $this->assertSame($day, $anchor['baseline']['reversal_date']);
            $this->assertSame($baseline['manifest_hash'], $reversal['baseline_predecessor_hash']);
        } else {
            $this->assertCount(1, $rows);
            $this->assertArrayNotHasKey('baseline_predecessor_hash', $reversal);
        }
    }

    public static function nativePurchaseRemovalOrigins(): array
    {
        return ['published insert' => [false], 'initial observation' => [true], 'with purchase deletion' => [false, true]];
    }

    public function test_native_purchase_payment_seals_verified_treasury_destination_only_in_the_accredited_book(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $date = $fixture['date'];
        $filters = ['from' => $date, 'to' => $date];
        $otherSource = DB::table('companies')->insertGetId(['name' => 'SAB ficticio B', 'number' => $this->b->tax_id]);
        $this->b->settings = [...($this->b->settings ?? []), 'source_company_id' => $otherSource];
        $this->b->save();
        $currency = DB::table('purchases')->where('id', $fixture['id'])->value('currency_type_id');
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $this->accreditPurchaseFixture($fixture['id']);
        $create = function (string $movementCurrency, array $attributes = []) use ($fixture, $date): array {
            return DB::transaction(function () use ($fixture, $date, $movementCurrency, $attributes) {
                $payment = DB::table('purchase_payments')->insertGetId($attributes + [
                    'purchase_id' => $fixture['id'], 'date_of_payment' => $date, 'payment' => '20',
                    'payment_method_type_id' => '03',
                ]);
                $movement = DB::table('global_payments')->insertGetId([
                    'payment_type' => \App\Models\Tenant\PurchasePayment::class, 'payment_id' => $payment,
                    'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 9,
                    'report_context' => json_encode(['version' => 2, 'date' => $date, 'currency_type_id' => $movementCurrency,
                        'direction' => 'egress', 'method' => ['catalog' => 'payment_method_types', 'id' => '03',
                            'collection_kind' => 'account', 'bank_account_id' => 9]], JSON_THROW_ON_ERROR),
                ]);
                return [$payment, $movement];
            });
        };
        [$payment, $movement] = $create($currency, [
            'payment' => '33.333333333333',
            'calculation_snapshot' => json_encode(\App\Support\Exact\Decimal::snapshot(['payment' => '100/3']), JSON_THROW_ON_ERROR),
        ]);
        $create($currency === 'VES' ? 'USD' : 'VES');
        [$unprovedPayment, $unprovedMovement] = $create($currency);
        [$movedPayment, $movedMovement] = $create($currency);
        [$imprecisePayment, $impreciseMovement] = $create($currency, [
            'calculation_snapshot' => '{"version":2,"values":{"payment":{"n":"20","d":"0"}}}',
        ]);
        [$inconsistentPayment, $inconsistentMovement] = $create($currency, [
            'calculation_snapshot' => json_encode(\App\Support\Exact\Decimal::snapshot(['payment' => '21']), JSON_THROW_ON_ERROR),
        ]);
        $this->assertSame(12, $stream->publish(100, $epoch)['published']);
        $cut = $this->purchasePaymentCut($filters);
        $rows = collect($this->purchasePaymentRows($cut));
        $this->assertCount(6, $rows);
        $this->assertCount(5, $rows->filter(fn($row) => isset($row['treasury_at_payment'])));
        $proved = $rows->firstWhere('payment_id', (string) $payment);
        $this->assertSame((string) $payment, $proved['payment_id']);
        $this->assertSame((string) $movement, $proved['treasury_at_payment']['movement_id']);
        $this->assertSame('9', $proved['treasury_at_payment']['destination_id']);
        $this->assertFalse($cut['manifest']['native_purchase_payments']['financial_effects_evaluated']);
        app(CompanyContext::class)->run($this->b->fresh(), function () use ($filters) {
            $this->assertSame([], $this->purchasePaymentRows($this->purchasePaymentCut($filters)));
        });

        $cases = [
            [$payment, $movement, '100/3', 9], [$unprovedPayment, $unprovedMovement, '21', 9],
            [$movedPayment, $movedMovement, '20', 10], [$imprecisePayment, $impreciseMovement, '20', 9],
            [$inconsistentPayment, $inconsistentMovement, '21', 9],
        ];
        $reversalDate = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        foreach ($cases as [$p, $m, $amount, $destination]) {
            DB::transaction(function () use ($p, $m, $amount, $destination, $reversalDate) {
                $context = json_decode(DB::table('global_payments')->where('id', $m)->value('report_context'), true, 512, JSON_THROW_ON_ERROR);
                $context['method']['bank_account_id'] = $destination;
                $context['reversal'] = ['date' => $reversalDate.' 15:00:00', 'reason' => 'Eliminación del registro comercial',
                    'amounts' => \App\Support\Exact\Decimal::snapshot(['amount' => $amount, 'principal' => $amount, 'tax' => '0'])];
                DB::table('global_payments')->where('id', $m)->update([
                    'destination_id' => $destination, 'report_context' => json_encode($context, JSON_THROW_ON_ERROR),
                ]);
                DB::table('purchase_payments')->where('id', $p)->delete();
            });
        }
        $this->assertSame(10, $stream->publish(100, $epoch)['published']);
        $later = $this->purchasePaymentCut($filters);
        $removed = collect($this->purchasePaymentRows($later))->where('action', 'delete');
        $this->assertCount(5, $removed);
        $reversal = $removed->firstWhere('payment_id', (string) $payment)['treasury_reversal'];
        $this->assertSame((string) $movement, $reversal['movement_id']);
        $this->assertSame('9', $reversal['destination_id']);
        $this->assertNotSame($proved['treasury_at_payment']['event_id'], $reversal['event_id']);
        $reversalFilters = ['from' => $reversalDate, 'to' => $reversalDate];
        $reversalRows = $this->purchasePaymentRows($this->purchasePaymentCut($reversalFilters));
        $this->assertCount(1, $reversalRows);
        $this->assertSame($date, $reversalRows[0]['payment_date']);
        $this->assertSame($reversalDate, $reversalRows[0]['treasury_reversal']['date']);
        $this->assertSame($reversal, $reversalRows[0]['treasury_reversal']);
        app(CompanyContext::class)->run($this->b->fresh(), function () use ($reversalFilters) {
            $this->assertSame([], $this->purchasePaymentRows($this->purchasePaymentCut($reversalFilters)));
        });
        foreach ([$unprovedPayment, $movedPayment, $imprecisePayment, $inconsistentPayment] as $unverified) {
            $observation = $removed->firstWhere('payment_id', (string) $unverified);
            $this->assertArrayNotHasKey('treasury_reversal', $observation);
            $record = collect($later['records'])->firstWhere('identity', 'native_purchase_payment_history:' . $observation['reference']);
            $this->assertSame(['native_application_reversal_requires_review'], $record['issues']);
            $this->assertNotEmpty($record['task_id']);
            $this->assertSame([], $record['metrics']);
        }
        $this->assertFalse($later['manifest']['native_purchase_payments']['financial_effects_evaluated']);
        $this->assertSame($cut, app(ReconciliationService::class)->show($cut['id']));
    }

    public function test_native_purchase_payment_cuts_show_only_the_image_owned_by_each_book(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $from = $fixture['date'];
        $to = (new \DateTimeImmutable($from))->modify('+1 day')->format('Y-m-d');
        $filters = compact('from', 'to');
        $header = (array) DB::table('purchases')->where('id', $fixture['id'])->sole();
        unset($header['id']);
        $second = DB::table('purchases')->insertGetId(array_replace($header, [
            'external_id' => (string) Str::uuid(), 'series' => 'ONLY-BOOK-B', 'number' => 921875,
        ]));
        $native = DB::table('companies')->insertGetId(['name' => 'SAB ficticio B', 'number' => $this->b->tax_id]);
        $this->b->settings = [...($this->b->settings ?? []), 'source_company_id' => $native];
        $this->b->save();
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $old = $this->purchasePaymentCut($filters);
        $this->assertArrayNotHasKey('native_purchase_payments', $old['manifest']);
        $reviewA = $this->accreditPurchaseFixture($fixture['id']);
        $reviewB = app(CompanyContext::class)->run($this->b->fresh(), fn() => $this->accreditPurchaseFixture($second, $reviewA['request']));
        $snapshot = json_encode(['version' => 2, 'values' => ['payment' => ['n' => '100', 'd' => '3']]], JSON_THROW_ON_ERROR);
        $payment = DB::table('purchase_payments')->insertGetId([
            'purchase_id' => $fixture['id'], 'date_of_payment' => $from, 'payment' => '33.333333333333',
            'calculation_snapshot' => $snapshot,
        ]);
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $first = $this->purchasePaymentCut($filters);
        $this->assertCount(1, $this->purchasePaymentRows($first));
        DB::table('purchase_payments')->where('id', $payment)->update([
            'purchase_id' => $second, 'date_of_payment' => $to, 'payment' => '887654.123456789012', 'calculation_snapshot' => null,
        ]);
        $raw = DB::table('accounting_native_outbox')->where('resource_table', 'purchase_payments')->where('action', 'update')->sole();
        $this->assertSame(1, $stream->publish(100, $epoch)['published']);
        $this->revokePurchaseFixture($fixture['id'], $reviewA);

        $cutA = $this->purchasePaymentCut($filters);
        $rowsA = $this->purchasePaymentRows($cutA);
        $this->assertSame(2, $cutA['manifest']['native_purchase_payments']['record_count']);
        $this->assertCount(2, $rowsA);
        $before = collect($rowsA)->firstWhere('side', 'before');
        $afterA = collect($rowsA)->firstWhere('action', 'insert');
        $this->assertSame('update', $before['action']);
        $this->assertSame((string) $fixture['id'], $before['purchase_id']);
        $this->assertSame((string) $payment, $before['payment_id']);
        $this->assertSame($from, $before['payment_date']);
        $this->assertSame('33.333333333333', $before['amount']['recorded']);
        $this->assertReconciliationFraction(['n' => '100', 'd' => '3'], $before['amount']['exact']);
        $this->assertSame('after', $afterA['side']);
        $this->assertSame($old['manifest']['groups'], $cutA['manifest']['groups']);
        $this->assertFalse($cutA['manifest']['native_purchase_payments']['history_complete']);
        $this->assertFalse($cutA['manifest']['native_purchase_payments']['financial_effects_evaluated']);
        foreach ([$reviewB['claim']['event_id'], '887654.123456789012', 'ONLY-BOOK-B', $raw->event_uuid, $epoch] as $hidden) {
            $this->assertStringNotContainsString($hidden, json_encode($cutA, JSON_THROW_ON_ERROR));
        }
        $this->assertSame($old, app(ReconciliationService::class)->show($old['id']));
        $this->assertSame($first, app(ReconciliationService::class)->show($first['id']));

        app(CompanyContext::class)->run($this->b->fresh(), function () use ($filters, $from, $to, $second, $before, $reviewA, $raw) {
            $cut = $this->purchasePaymentCut($filters);
            $rows = $this->purchasePaymentRows($cut);
            $this->assertCount(1, $rows);
            $after = $rows[0];
            $this->assertSame('update', $after['action']);
            $this->assertSame('after', $after['side']);
            $this->assertSame((string) $second, $after['purchase_id']);
            $this->assertSame($to, $after['payment_date']);
            $this->assertSame('887654.123456789012', $after['amount']['recorded']);
            $this->assertNull($after['amount']['exact']);
            $this->assertNotSame($before['reference'], $after['reference']);
            foreach ([$before['reference'], '33.333333333333', $reviewA['claim']['event_id'], $raw->event_uuid] as $hidden) {
                $this->assertStringNotContainsString($hidden, json_encode($cut, JSON_THROW_ON_ERROR));
            }
            $this->assertSame([], $this->purchasePaymentRows($this->purchasePaymentCut(['from' => $from, 'to' => $from])));
        });
    }

    public function test_native_purchase_payment_cascade_requires_a_published_matching_child_predecessor(): void
    {
        $fk = 'test_purchase_payment_history_fk';
        $schema = DB::getSchemaBuilder();
        $schema->table('purchase_payments', fn($table) => $table->foreign('purchase_id', $fk)->references('id')->on('purchases')->onDelete('cascade'));
        try {
            app(NativeChangeContract::class)->install(true, true);
            $fixture = $this->purchaseReviewFixture();
            $data = ['purchase_id' => $fixture['id'], 'date_of_payment' => $fixture['date']];
            $old = DB::table('purchase_payments')->insertGetId([...$data, 'payment' => '721444.99']);
            $stream = app(NativeChangeStream::class);
            $epoch = $stream->activate()['epoch'];
            $this->accreditPurchaseFixture($fixture['id']);
            $tracked = DB::table('purchase_payments')->insertGetId([...$data, 'payment' => '365.123456789012']);
            $this->assertSame(1, $stream->publish(100, $epoch)['published']);
            DB::table('purchases')->where('id', $fixture['id'])->delete();
            $this->assertSame(1, $stream->publish(100, $epoch)['published']);
            $cut = $this->purchasePaymentCut(['from' => $fixture['date'], 'to' => $fixture['date']]);
            $rows = $this->purchasePaymentRows($cut);
            $this->assertCount(2, $rows);
            $this->assertSame([(string) $tracked, (string) $tracked], array_column($rows, 'payment_id'));
            $cascade = collect($rows)->firstWhere('origin', 'purchase_delete');
            $this->assertSame('before', $cascade['side']);
            $this->assertSame('delete', $cascade['action']);
            $this->assertSame('365.123456789012', $cascade['amount']['recorded']);
            $this->assertNotContains((string) $old, array_column($rows, 'payment_id'));
            $this->assertStringNotContainsString('721444.990000000000', json_encode($cut, JSON_THROW_ON_ERROR));
            $this->assertSame(['sales'], array_values(array_unique(array_column($cut['manifest']['groups'], 'source_kind'))));
            foreach ($cut['tasks'] as $task) {
                $this->assertStringStartsNotWith(NativePurchasePaymentEvidence::KIND . ':', $task['source_identity']);
            }

            $record = collect($cut['records'])->firstWhere('kind', NativePurchasePaymentEvidence::KIND);
            $record['document']['foreign_label'] = 'atribución ajena';
            try {
                app(NativePurchasePaymentEvidence::class)->verifySealed($cut['manifest'], [$record, $record]);
                $this->fail('La proyección debe rechazar campos que no pertenezcan a la imagen autorizada.');
            } catch (ApiProblem $problem) {
                $this->assertSame('NATIVE_PURCHASE_PAYMENT_EVIDENCE_INTEGRITY', $problem->errorCode);
            }
            $this->assertSame($cut, app(ReconciliationService::class)->show($cut['id']));
        } finally {
            $schema->table('purchase_payments', fn($table) => $table->dropForeign($fk));
        }
    }

    public function test_native_purchase_payment_exposes_observations_without_bridging_reused_ids_or_unpublished_changes(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $filters = ['from' => $fixture['date'], 'to' => $fixture['date']];
        $data = ['purchase_id' => $fixture['id'], 'date_of_payment' => $fixture['date']];
        $payment = DB::table('purchase_payments')->insertGetId([...$data, 'payment' => '4137.12']);
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $this->accreditPurchaseFixture($fixture['id']);
        $query = DB::table('purchase_payments')->where('id', $payment);
        $query->update(['payment' => '52.99']);
        $this->assertSame(1, $stream->publish(1, $epoch)['published']);
        $query->delete();
        DB::table('purchase_payments')->insert(['id' => $payment, ...$data, 'payment' => '61.44']);
        $query->update(['payment' => '65.55']);

        $first = $this->purchasePaymentCut($filters);
        $initial = $this->purchasePaymentRows($first);
        $this->assertCount(1, $initial);
        $this->assertSame('after', $initial[0]['side']);
        $this->assertSame('update', $initial[0]['action']);
        $this->assertSame('52.990000000000', $initial[0]['amount']['recorded']);
        $this->assertStringNotContainsString('4137.120000000000', json_encode($first, JSON_THROW_ON_ERROR));

        $this->assertSame(1, $stream->publish(1, $epoch)['published']);
        $deleted = $this->purchasePaymentRows($this->purchasePaymentCut($filters));
        $this->assertCount(2, $deleted);
        $prior = collect($deleted)->firstWhere('action', 'delete');
        $this->assertSame('before', $prior['side']);
        $this->assertSame('52.990000000000', $prior['amount']['recorded']);
        $this->assertSame(2, $stream->publish(100, $epoch)['published']);
        $finished = $this->purchasePaymentRows($this->purchasePaymentCut($filters));
        $this->assertCount(5, $finished);
        $this->assertCount(5, array_unique(array_column($finished, 'reference')));
        $this->assertSame('61.440000000000', collect($finished)->firstWhere('action', 'insert')['amount']['recorded']);
        $this->assertSame($first, app(ReconciliationService::class)->show($first['id']));
    }

    private function purchasePaymentCut(array $filters): array
    {
        $service = app(ReconciliationService::class);
        $receipt = $service->capture($filters, $this->admin->id, 'purchase-payment-cut-' . Str::uuid());
        return $service->show($receipt['run_id']);
    }

    private function purchasePaymentRows(array $cut): array
    {
        $rows = [];
        foreach ($cut['records'] as $record) {
            $kind = NativePurchasePaymentEvidence::KIND;
            if ($record['kind'] !== $kind) { continue; }
            $this->assertSame([], $record['metrics']);
            $evidence = $record[$kind];
            $needsReview = $evidence['action'] === 'delete' && $evidence['origin'] === 'payment_change' &&
                !isset($evidence['treasury_reversal']);
            $this->assertSame($needsReview ? ['native_application_reversal_requires_review'] : [], $record['issues']);
            $this->assertSame($needsReview, $record['task_id'] !== null);
            $this->assertNull($record['current']);
            $this->assertNull($record['received']);
            $row = $record[$kind];
            $hash = $row['projection_hash'];
            unset($row['projection_hash']);
            $this->assertSame($hash, H::content($row));
            $rows[] = $row;
        }
        return $rows;
    }
}
