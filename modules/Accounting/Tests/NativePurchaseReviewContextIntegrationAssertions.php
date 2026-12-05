<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Services\{NativeChangeStream, NativePurchaseReviewTimeline};
use Modules\Accounting\Support\{NativeChangeContract as Contract, ReconciliationHash as H, TenantDB as DB};

trait NativePurchaseReviewContextIntegrationAssertions
{
    public function test_native_purchase_review_context_keeps_the_legacy_epoch_and_its_rows(): void
    {
        $contract = app(Contract::class);
        $contract->changePaymentContextWhenInactive(true);
        $before = $contract->installedProfile();
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $contract->changePurchaseReviewWhenInactive(true);
        $contract->changeTreasuryContextWhenInactive(true);
        $this->assertSame(['version' => 2, 'hash' => H::content($contract->definitions(true))], $before);
        $this->assertSame($before, $contract->installedProfile());
        $this->purchaseReviewFixture();
        $stream->publish(100, $epoch);
        $row = DB::table('accounting_native_inbox')->where('epoch', $epoch)->where('resource_table', 'purchases')->sole();
        $this->assertSame(1, (int) $row->contract_version);
        $this->assertArrayNotHasKey('purchase_reviews', json_decode($row->body, true, 512, JSON_THROW_ON_ERROR));
    }

    public function test_native_purchase_review_context_preserves_observed_decisions_at_each_side_of_a_change(): void
    {
        $contract = app(Contract::class);
        $payments = $contract->definitions(true);
        $purchases = $contract->definitions(true, true);
        $this->assertCount(12, array_filter($purchases, fn($value, $key) => $payments[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        $treasury = $contract->definitions(true, true, true);
        $this->assertCount(9, array_filter($treasury, fn($value, $key) => $purchases[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        $this->assertSame(['version' => 4, 'hash' => H::content($treasury)], $contract->installedProfile());
        $fixture = $this->purchaseReviewFixture();
        $own = $fixture['id'];
        $copy = (array) DB::table('purchases')->where('id', $own)->first();
        unset($copy['id']);
        $other = DB::table('purchases')->insertGetId(array_replace($copy, [
            'external_id' => (string) \Illuminate\Support\Str::uuid(), 'number' => (int) $copy['number'] + 1000001,
        ]));
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];

        $claim = $this->accreditPurchaseFixture($own);
        $projection = DB::table(Contract::PURCHASE_REVIEW_TABLE)->where('native_id', $own)->sole();
        $this->assertSame($claim['claim']['event_id'], $projection->claim_event_id);
        $this->assertSame($epoch, $projection->epoch);
        $data = ['purchase_id' => $own, 'date_of_payment' => $fixture['date'], 'payment' => '116.123456789012'];
        DB::beginTransaction();
        try {
            DB::table('purchase_payments')->insert($data);
            $this->assertSame(1, DB::table('accounting_native_outbox')->count());
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('accounting_native_outbox')->count());

        $payment = DB::table('purchase_payments')->insertGetId($data);
        DB::table('purchase_items')->where('id', $fixture['line'])->update(['quantity' => '2']);
        DB::table('purchase_supplies')->where('id', $fixture['supply'])->update(['quantity' => '1']);
        DB::table('purchase_payments')->where('id', $payment)->update(['purchase_id' => $other]);
        $this->revokePurchaseFixture($own, $claim);
        $this->assertFalse(DB::table(Contract::PURCHASE_REVIEW_TABLE)->where('native_id', $own)->exists());
        DB::table('purchase_payments')->where('id', $payment)->update(['purchase_id' => $own]);
        $published = $stream->publish(100, $epoch);
        $this->assertSame(5, $published['published']);
        $this->assertSame($published['stream_hash'], $stream->verify($epoch)['stream_hash']);
        $rows = DB::table('accounting_native_inbox')->where('epoch', $epoch)->orderBy('stream_sequence')->get();
        $expected = [
            'purchase_id' => (string) $own, 'purchase_external_id' => $copy['external_id'],
            'claim_event_id' => $claim['claim']['event_id'], 'claim_event_hash' => $claim['claim']['integrity_hash'],
            'reviewed_revision' => '0',
        ];
        foreach ($rows as $row) { $this->assertSame(3, (int) $row->contract_version); }
        $images = $rows->map(fn($row) => json_decode($row->body, true, 512, JSON_THROW_ON_ERROR)['purchase_reviews']);
        $this->assertEquals(['before' => null, 'after' => $expected], $images[0]);
        $this->assertEquals(['before' => $expected, 'after' => $expected], $images[1]);
        $this->assertEquals(['before' => $expected, 'after' => $expected], $images[2]);
        $this->assertEquals(['before' => $expected, 'after' => null], $images[3]);
        $this->assertEquals(['before' => null, 'after' => null], $images[4]);
        $timeline = app(NativePurchaseReviewTimeline::class)->verify($epoch);
        $this->assertSame(5, $timeline['events']);
        $this->assertSame(6, $timeline['verified_references']);
        $this->assertSame(3, $timeline['unattributed_images']);
        $this->assertFalse($timeline['financial_effects_evaluated']);
        $this->assertStringNotContainsString($claim['claim']['event_id'], json_encode($timeline));
        $this->assertSame($timeline, app(NativePurchaseReviewTimeline::class)->verify($epoch));
    }

    public function test_native_purchase_review_context_reused_purchase_id_cannot_inherit_the_reference(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $id = $fixture['id'];
        $copy = (array) DB::table('purchases')->where('id', $id)->first();
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $claim = $this->accreditPurchaseFixture($id);
        DB::table('purchases')->where('id', $id)->delete();
        $this->assertFalse(DB::table(Contract::PURCHASE_REVIEW_TABLE)->where('native_id', $id)->exists());
        DB::table('purchases')->insert($copy);
        $payment = DB::table('purchase_payments')->insertGetId([
            'purchase_id' => $id, 'date_of_payment' => $fixture['date'], 'payment' => '50',
        ]);
        $this->assertSame(3, $stream->publish(100, $epoch)['published']);
        $rows = DB::table('accounting_native_inbox')->where('epoch', $epoch)->orderBy('stream_sequence')->get();
        $images = $rows->map(fn($row) => json_decode($row->body, true, 512, JSON_THROW_ON_ERROR)['purchase_reviews']);
        $this->assertSame($claim['claim']['event_id'], $images[0]['before']['claim_event_id']);
        $this->assertNull($images[0]['after']);
        $this->assertSame(['before' => null, 'after' => null], $images[1]);
        $this->assertSame(['before' => null, 'after' => null], $images[2]);
        $this->assertSame($payment, (int) $rows[2]->native_id);
    }
    public function test_native_purchase_review_context_serializes_a_payment_with_the_decision_reference(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $id = $fixture['id'];
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $review = $this->accreditPurchaseFixture($id);
        $writer = $this->captureConnection('purchase_review_projection_writer');
        $timeout = DB::selectOne('SHOW lock_timeout', [], false)->lock_timeout;
        DB::statement("SET lock_timeout = '1s'");
        $payment = ['purchase_id' => $id, 'date_of_payment' => $fixture['date'], 'payment' => '30'];
        try {
            $writer->beginTransaction();
            $writer->table('purchases')->where('id', $id)->lockForUpdate()->first();
            $writer->table(Contract::PURCHASE_REVIEW_TABLE)->where('native_id', $id)->delete();
            try {
                DB::table('purchase_payments')->insert($payment);
                $this->fail('La captura debe esperar la actualización de la referencia.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertSame('55P03', $error->errorInfo[0]);
            }
            $this->assertSame(0, DB::table('purchase_payments')->count());
            $this->assertSame(0, DB::table('accounting_native_pending')->count());
            $writer->rollBack();
            DB::table('purchase_payments')->insert($payment);
            $stream->publish(100, $epoch);
            $event = DB::table('accounting_native_inbox')->where('resource_table', 'purchase_payments')->sole();
            $body = json_decode($event->body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($review['claim']['event_id'], $body['purchase_reviews']['after']['claim_event_id']);
        } finally {
            if ($writer->transactionLevel()) { $writer->rollBack(); }
            app('db')->purge('purchase_review_projection_writer');
            DB::selectOne("SELECT set_config('lock_timeout', ?, false)", [$timeout], false);
        }
    }

    public function test_native_purchase_review_context_checks_the_frozen_reference_and_keeps_cascades_private(): void
    {
        $fk = 'test_purchase_review_context_fk';
        DB::getSchemaBuilder()->table('purchase_payments', fn($table) => $table->foreign('purchase_id', $fk)->references('id')->on('purchases')->onDelete('cascade'));
        try {
            app(Contract::class)->install(true, true);
            $fixture = $this->purchaseReviewFixture();
            $id = $fixture['id'];
            $otherHeader = (array) DB::table('purchases')->where('id', $id)->first();
            unset($otherHeader['id']);
            $otherHeader['external_id'] = (string) \Illuminate\Support\Str::uuid();
            $otherHeader['number'] = (int) $otherHeader['number'] + 1000001;
            DB::table('purchase_payments')->insert(['purchase_id' => $id, 'date_of_payment' => $fixture['date'], 'payment' => '45123.123456789012']);
            $stream = app(NativeChangeStream::class);
            $epoch = $stream->activate()['epoch'];
            $review = $this->accreditPurchaseFixture($id);
            DB::table('purchases')->where('id', $id)->delete();
            $stream->publish(100, $epoch);
            $event = DB::table('accounting_native_inbox')->where('resource_table', 'purchases')->sole();
            $this->assertSame('delete', $event->action);
            $body = json_decode($event->body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($review['claim']['event_id'], $body['purchase_reviews']['before']['claim_event_id']);
            $this->assertNull($body['purchase_reviews']['after']);
            $this->assertSame('45123.123456789012', $body['cascaded_children']['purchase_payments'][0]['payment']);
            $this->assertSame(0, DB::table('purchase_payments')->count());
            $timeline = app(NativePurchaseReviewTimeline::class);
            $result = $timeline->verify($epoch);
            $this->assertSame(1, $result['events']);
            $this->assertSame(1, $result['verified_references']);
            $this->assertStringNotContainsString('45123.123456789012', json_encode($result));

            $other = DB::table('purchases')->insertGetId($otherHeader);
            $this->accreditPurchaseFixture($other, $review['request']);
            DB::table(Contract::PURCHASE_REVIEW_TABLE)->where('native_id', $other)->update(['claim_event_hash' => str_repeat('a', 64)]);
            DB::table('purchase_payments')->insert(['purchase_id' => $other, 'date_of_payment' => $fixture['date'], 'payment' => '21']);
            $stream->publish(100, $epoch);
            try {
                $timeline->verify($epoch);
                $this->fail('Una referencia alterada no acredita el diario capturado.');
            } catch (\Modules\Accounting\Domain\ApiProblem $error) {
                $this->assertSame('NATIVE_PURCHASE_REVIEW_CONTEXT_INTEGRITY', $error->errorCode);
            }
        } finally {
            DB::getSchemaBuilder()->table('purchase_payments', fn($table) => $table->dropForeign($fk));
        }
    }

}
