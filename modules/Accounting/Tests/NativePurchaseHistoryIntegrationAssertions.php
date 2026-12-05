<?php

namespace Modules\Accounting\Tests;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Services\{NativeChangeStream, NativePurchaseHistory, SabSourceReader};
use Modules\Accounting\Support\TenantDB as DB;

trait NativePurchaseHistoryIntegrationAssertions
{
    public function test_native_purchase_history_keeps_received_decision_after_revocation_and_id_reuse(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $id = $fixture['id'];
        $stream = app(NativeChangeStream::class);
        $history = app(NativePurchaseHistory::class);
        $epoch = $stream->activate()['epoch'];
        $review = $this->accreditPurchaseFixture($id);
        $document = app(SabSourceReader::class)->receive('purchases', $id, $this->admin->id)['data'];
        $header = DB::table('purchases')->where('id', $id);
        $header->update(['total' => '120.123456789012']);
        $header->update(['total' => '121.000000000009']);
        $this->assertSame([], $history->listing($document->id, 1, $this->admin->id, null)['data']);
        $this->revokePurchaseFixture($id, $review);
        $header->update(['series' => 'UNASSIGNED', 'total' => '999.987654321000']);
        $raw = (array) $header->first();
        $header->delete();
        DB::table('purchases')->insert($raw);
        $newClaim = $this->accreditPurchaseFixture($id, $review['request']);
        app(SabSourceReader::class)->receive('purchases', $id, $this->admin->id);
        $header->update(['total' => '998.987654321000']);
        $stream->publish(100, $epoch);
        $out = $history->listing($document->id, 1, $this->admin->id, null);
        $this->assertSame(1, $out['meta']['revision']);
        $this->assertCount(2, $out['data']);
        $this->assertSame('120.123456789012', $out['data'][0]['before']['amounts']['total']['recorded']);
        $this->assertSame('121.000000000009', $out['data'][0]['after']['amounts']['total']['recorded']);
        $this->assertSame('observed', $out['data'][1]['before']['state']);
        $this->assertArrayHasKey('projection_hash', $out['data'][1]);
        $this->assertArrayNotHasKey('event_hash', $out['data'][1]);
        $this->assertArrayNotHasKey('stream_hash', $out['data'][1]);
        $this->assertStringNotContainsString('UNASSIGNED', json_encode($out));
        $this->assertStringNotContainsString($newClaim['claim']['event_id'], json_encode($out));

        $current = $history->listing($document->id, 2, $this->admin->id, null);
        $this->assertCount(1, $current['data']);
        $this->assertSame('998.987654321000', $current['data'][0]['after']['amounts']['total']['recorded']);
        try {
            $history->listing($document->id, 1, $this->admin->id, $current['data'][0]['id']);
            $this->fail('Un cursor de otra decisión no pertenece al antecedente.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_PURCHASE_HISTORY_CURSOR', $problem->errorCode);
        }
        $this->expectException(ModelNotFoundException::class);
        app(CompanyContext::class)->run($this->b, fn() => $history->listing($document->id, 1, $this->admin->id, null));
    }

    public function test_native_purchase_history_pages_authorized_changes_without_repeating_a_row(): void
    {
        $fixture = $this->purchaseReviewFixture();
        $id = $fixture['id'];
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $review = $this->accreditPurchaseFixture($id);
        $document = app(SabSourceReader::class)->receive('purchases', $id, $this->admin->id)['data'];
        for ($change = 1; $change <= 27; $change++) {
            DB::table('purchases')->where('id', $id)->update(['number' => 2000000 + $change]);
        }
        $this->revokePurchaseFixture($id, $review);
        for ($change = 1; $change <= 205; $change++) {
            DB::table('purchases')->where('id', $id)->update(['number' => 3000000 + $change]);
        }
        for ($batch = 0; $batch < 3; $batch++) {
            $stream->publish(100, $epoch);
        }
        $history = app(NativePurchaseHistory::class);
        $first = $history->listing($document->id, 1, $this->admin->id, null);
        $second = $history->listing($document->id, 1, $this->admin->id, $first['meta']['next_before']);
        $this->assertCount(25, $first['data']);
        $this->assertCount(2, $second['data']);
        $this->assertSame([], array_intersect(array_column($first['data'], 'id'), array_column($second['data'], 'id')));
        $this->assertNull($second['meta']['next_before']);
    }
}
