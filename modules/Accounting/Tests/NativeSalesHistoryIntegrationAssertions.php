<?php

namespace Modules\Accounting\Tests;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Services\{DocumentService, NativeChangeStream, NativeSalesHistory, SabSourceReader, SourceIncidentService};
use Modules\Accounting\Support\TenantDB as DB;

trait NativeSalesHistoryIntegrationAssertions
{
    public function test_native_sales_history_keeps_own_historical_changes_after_the_current_state_returns(): void
    {
        $externalId = (string) Str::uuid();
        $fixture = $this->nativeSourceFixture($externalId);
        $receipt = $fixture['document'];
        $before = $receipt->getRawOriginal();
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $native = DB::table('documents')->where('id', $fixture['id']);
        $initial = $native->first();

        $native->update(['state_type_id' => '11']);
        $native->update(['state_type_id' => '01']);
        $native->update(['issuer' => '{"number":"J-99999999-9"}', 'series' => 'FOREIGN-SECRET']);
        $native->update(['total' => '987654.32']);
        $native->update(['issuer' => $initial->issuer, 'series' => $initial->series, 'total' => $initial->total]);
        $stream->publish(100, $epoch);
        $native->update(['state_type_id' => '11']);
        $page = app(NativeSalesHistory::class)->listing($receipt->id, $this->admin->id, null);

        $this->assertCount(4, $page['data']);
        $this->assertSame($this->a->id, $page['meta']['company_id']);
        $this->assertSame($receipt->id, $page['meta']['document_id']);
        $this->assertSame('selected_rows_and_source_copies', $page['meta']['integrity']);
        $this->assertSame(['state' => 'redacted'], $page['data'][0]['before']);
        $this->assertSame(['state' => 'redacted'], $page['data'][1]['after']);
        $this->assertSame('11', $page['data'][2]['before']['source_state']);
        $this->assertSame('01', $page['data'][2]['after']['source_state']);
        $this->assertSame('01', $page['data'][3]['before']['source_state']);
        $this->assertSame('11', $page['data'][3]['after']['source_state']);
        $this->assertStringNotContainsString('FOREIGN-SECRET', json_encode($page));
        $this->assertStringNotContainsString('987654.32', json_encode($page));
        $this->assertStringNotContainsString($externalId, json_encode($page));
        $this->assertSame(0, JournalEntry::count());
        $this->assertSame($before, $receipt->fresh()->getRawOriginal());
        $this->assertSame(1, DB::table('accounting_native_pending')->count());
    }

    public function test_native_sales_history_requires_the_receipt_book_and_a_current_link(): void
    {
        $fixture = $this->nativeSourceFixture();
        $receipt = $fixture['document'];
        $history = app(NativeSalesHistory::class);
        try {
            $history->listing($receipt->id, $this->admin->id, null);
            $this->fail('El historial anterior no permite inferir la identidad de la venta.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_SALE_HISTORY_IDENTITY', $problem->errorCode);
        }
        // Grant audit to the second book to prove the receipt scope, separately
        // from the permission check at the beginning of the request.
        DB::table('accounting_memberships')->where('company_id', $this->b->id)->where('user_id', $this->admin->id)
            ->update(['roles' => json_encode(['admin']), 'active' => true]);
        try {
            app(CompanyContext::class)->run($this->b, fn() => $history->listing($receipt->id, $this->admin->id, null));
            $this->fail('El identificador del documento queda dentro del libro autorizado.');
        } catch (ModelNotFoundException) {
            $this->assertSame($this->a->id, app(CompanyContext::class)->id());
        }
        DB::table('accounting_companies')->where('id', $this->a->id)->update(['settings' => '{}']);
        try {
            $history->listing($receipt->id, $this->admin->id, null);
            $this->fail('El vínculo revocado debe retirarse aunque el contexto se hubiese resuelto antes.');
        } catch (ApiProblem $problem) {
            $this->assertSame('SAB_BOOK_NOT_LINKED', $problem->errorCode);
        }
    }

    public function test_native_sales_history_pages_only_own_rows_and_rejects_unrelated_cursors_and_damaged_rows(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $receipt = $fixture['document'];
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $native = DB::table('documents')->where('id', $fixture['id']);
        for ($i = 0; $i < 26; ++$i) {
            $native->update(['state_type_id' => $i % 2 === 0 ? '11' : '01']);
        }
        DB::table('documents')->insert($this->capturedDocument(20));
        $stream->publish(100, $epoch);
        $history = app(NativeSalesHistory::class);
        $first = $history->listing($receipt->id, $this->admin->id, null);
        $this->assertCount(25, $first['data']);
        $this->assertSame($first['data'][24]['id'], $first['meta']['next_before']);
        $second = $history->listing($receipt->id, $this->admin->id, $first['meta']['next_before']);
        $this->assertCount(1, $second['data']);
        $this->assertNull($second['meta']['next_before']);
        $this->assertNotContains($second['data'][0]['id'], array_column($first['data'], 'id'));
        $foreign = DB::table('accounting_native_inbox')->where('stream_sequence', 27)->value('event_uuid');
        try {
            $history->listing($receipt->id, $this->admin->id, $foreign);
            $this->fail('Un cursor de otra venta no debe seleccionar una página.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_SALE_HISTORY_CURSOR', $problem->errorCode);
        }

        \Modules\Accounting\Support\PostgresIntegrity::drop('accounting_native_inbox', 'acct_native_inbox_delete');
        DB::table('accounting_native_inbox')->where('stream_sequence', 25)->delete();
        $this->expectException(ApiProblem::class);
        $this->expectExceptionMessage('La época o la secuencia de cambios nativos no coincide con la evidencia conservada.');
        $history->listing($receipt->id, $this->admin->id, null);
    }

    public function test_native_sales_history_excludes_a_new_sale_reusing_the_numeric_id(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $native = DB::table('documents')->where('id', $fixture['id']);
        $original = (array) $native->first();
        $native->update(['state_type_id' => '11']);
        $native->delete();
        DB::table('documents')->insert([...$original, 'external_id' => (string) Str::uuid(), 'series' => 'REPLACEMENT', 'total' => '987654.32']);
        $native->update(['state_type_id' => '11']);
        $stream->publish(100, $epoch);

        $page = app(NativeSalesHistory::class)->listing($fixture['document']->id, $this->admin->id, null);
        $this->assertSame(['delete', 'update'], array_column($page['data'], 'action'));
        $this->assertSame(['state' => 'absent'], $page['data'][0]['after']);
        $this->assertStringNotContainsString('REPLACEMENT', json_encode($page));
    }

    public function test_native_sales_history_legacy_receipt_requires_a_reviewed_identity_observation(): void
    {
        $fixture = $this->nativeSourceFixture();
        $receipt = $fixture['document'];
        $documents = app(DocumentService::class);
        $receipt = $documents->validate($receipt->id, $receipt->version, [
            'source_confirmed' => true,
            'tax_components' => $fixture['config']['input']['tax_components'],
        ], $this->admin->id);
        $draft = $documents->propose($receipt->id, $receipt->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id);
        $entry = $this->postPrepared($draft, 'native-history-legacy-post-' . Str::uuid());
        $receipt->refresh();
        $before = $receipt->getRawOriginal();
        $earlierEntry = $entry->getRawOriginal();
        $stream = app(NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        DB::table('documents')->where('id', $fixture['id'])->update(['external_id' => (string) Str::uuid()]);
        $stream->publish(100, $epoch);

        $received = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id);
        $this->assertTrue($received['requires_reconciliation']);
        $history = app(NativeSalesHistory::class);
        try {
            $history->listing($receipt->id, $this->admin->id, null);
            $this->fail('Una observación pendiente no acredita la identidad aplicada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('NATIVE_SALE_HISTORY_IDENTITY', $problem->errorCode);
        }

        $incidents = app(SourceIncidentService::class);
        $view = $incidents->show($received['incident_id']);
        $this->assertTrue($view['actions']['acknowledge_metadata']);
        $incidents->resolve($received['incident_id'], $view['incident']['version'], [
            'document_version' => $receipt->version,
            'source_version_id' => $view['observed']['id'],
            'action' => 'acknowledge_metadata',
            'reason' => 'La observación acredita la identidad de esta venta sin cambiar sus importes.',
        ], $this->admin->id, 'native-history-generation-' . Str::uuid());
        $page = $history->listing($receipt->id, $this->admin->id, null);
        $this->assertCount(1, $page['data']);
        $this->assertSame(['state' => 'redacted'], $page['data'][0]['before']);
        $this->assertSame('attributed', $page['data'][0]['after']['state']);
        $this->assertSame($before, $receipt->fresh()->getRawOriginal());
        $this->assertSame($earlierEntry, $entry->fresh()->getRawOriginal());
    }
}
