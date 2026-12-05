<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{SourceDocument, SourceVersion, JournalEntry};
use Modules\Accounting\Services\{SabSourceReader, SourceHistoryService, SourceIncidentService, DocumentService, OperationService};
use Modules\Accounting\Support\{TenantDB as DB, NativeSourceObservation};

trait NativeAttributionIntegrationAssertions
{
    public function test_native_attribution_sales_listing_and_counts_do_not_expose_other_or_unverifiable_issuers(): void
    {
        $f = $this->nativeSourceFixture(); $reader = app(SabSourceReader::class);
        $row = (array) DB::table('documents')->where('id', $f['id'])->first(); unset($row['id']); $ids = [];
        $canonical = \App\Support\System\Rif::normalize($this->a->tax_id);
        foreach (['foreign' => json_encode(['number' => 'J-99999999-9']), 'missing' => '{}', 'numeric' => '{"number":123456789}', 'accented' => json_encode(['number' => substr($canonical, 0, 1) . "\u{0301}" . substr($canonical, 1)]), 'normalized' => json_encode(['number' => "\t" . strtolower($canonical) . "\n"])] as $key => $issuer) {
            $copy = [...$row, 'number' => $row['number'] + count($ids) + 1, 'issuer' => $issuer, 'customer' => json_encode(['name' => 'NO_EXPOSURE_' . $key, 'number' => 'J-11111111-1'])];
            $ids[$key] = DB::table('documents')->insertGetId($copy);
        }
        $page = $reader->listing('sales', []); $this->assertSame(2, $page['total']); $this->assertSame(2, $reader->status()['available']['sales']);
        $this->assertEqualsCanonicalizing([$f['id'], $ids['normalized']], array_column($page['data'], 'id'));
        $this->assertStringNotContainsString('NO_EXPOSURE_foreign', json_encode($page)); $this->assertStringNotContainsString('NO_EXPOSURE_missing', json_encode($page));
        $controller = new \Modules\Accounting\Http\Controllers\SabController($reader);
        foreach (['foreign', 'missing', 'numeric', 'accented'] as $key) {
            try { $controller->show(\Illuminate\Http\Request::create('/'), $this->a->id, 'sales', $ids[$key]); $this->fail('El acceso directo no revela otro emisor.'); }
            catch (ApiProblem $e) { $this->assertSame('SOURCE_NOT_FOUND', $e->errorCode); $this->assertSame(404, $e->status); }
        }
    }

    public function test_native_attribution_issuer_only_change_creates_a_distinct_observation_and_preserves_the_applied_document(): void
    {
        $f = $this->nativeSourceFixture(); $reader = app(SabSourceReader::class); $doc = $f['document'];
        $first = $reader->snapshot('sales', $f['id']); $history = SourceVersion::where('source_document_id', $doc->id)->firstOrFail(); $original = $history->getRawOriginal('snapshot');
        $before = (array) DB::table('accounting_source_documents')->where('id', $doc->id)->first();
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => '{"number":"J-99999999-9"}']);
        $next = $reader->snapshot('sales', $f['id']); $this->assertSame($first['hash'], $next['hash']); $this->assertFalse(NativeSourceObservation::same($first, $next));
        $result = $reader->receive('sales', $f['id'], $this->admin->id);
        $this->assertTrue($result['requires_reconciliation']); $this->assertSame(2, $result['observed_revision']);
        $this->assertSame($before, (array) DB::table('accounting_source_documents')->where('id', $doc->id)->first());
        $this->assertSame($original, $history->fresh()->getRawOriginal('snapshot')); $this->assertSame(0, JournalEntry::count());
        $this->assertTrue($reader->receive('sales', $f['id'], $this->admin->id)['unchanged']); $this->assertSame(2, SourceVersion::where('source_document_id', $doc->id)->count());
        try { $reader->assertCurrent($doc->fresh()); $this->fail('El importe idéntico no acredita pertenencia.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_ATTRIBUTION_UNVERIFIED', $e->errorCode); }
    }

    public function test_native_attribution_rechecks_before_idempotent_proposal_and_preserves_an_unresolved_intermediate_observation(): void
    {
        $f = $this->nativeSourceFixture(); $reader = app(SabSourceReader::class); $documents = app(DocumentService::class); $doc = $f['document'];
        $doc = $documents->validate($doc->id, $doc->version, ['source_confirmed' => true, 'tax_components' => $f['config']['input']['tax_components']], $this->admin->id);
        $date = now('America/Caracas')->format('Y-m-d'); $entry = $documents->propose($doc->id, $doc->version, $date, $this->invoiceAccounts(), $this->admin->id); $doc->refresh();
        $issuer = DB::table('documents')->where('id', $f['id'])->value('issuer'); $before = $entry->getRawOriginal();
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => '{"number":"J-99999999-9"}']);
        try { $documents->propose($doc->id, $doc->version, $date, $this->invoiceAccounts(), $this->admin->id); $this->fail('La devolución de una propuesta también comprueba el emisor.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_ATTRIBUTION_UNVERIFIED', $e->errorCode); }
        $this->assertSame($before, $entry->fresh()->getRawOriginal());
        $reader->receive('sales', $f['id'], $this->admin->id);
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => $issuer]);
        try { $documents->propose($doc->id, $doc->version, $date, $this->invoiceAccounts(), $this->admin->id); $this->fail('Volver a A no resuelve la observación B conservada.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_RECONCILIATION_REQUIRED', $e->errorCode); }
        $this->assertSame(1, JournalEntry::count()); $this->assertNull($entry->fresh()->posted_at);
    }

    public function test_native_attribution_legacy_commercial_evidence_is_not_rewritten_or_credited_with_todays_issuer(): void
    {
        $f = $this->nativeSourceFixture(); $reader = app(SabSourceReader::class); $history = app(SourceHistoryService::class);
        $native = (array) DB::table('documents')->where('id', $f['id'])->first(); unset($native['id']); $native['number']++;
        $id = DB::table('documents')->insertGetId($native); $snapshot = $reader->snapshot('sales', $id); unset($snapshot['source_attribution'], $snapshot['observation']);
        $legacy = $f['document']->replicate(['hint_source_purchase_id']); $legacy->id = (string) Str::uuid(); $legacy->source_id = 'documents:' . $id; $legacy->number = $snapshot['number']; $legacy->natural_key = null;
        $legacy->metadata = [...$legacy->metadata, 'source_hash' => $snapshot['hash'], 'source_record_id' => $id]; $legacy->save();
        $record = $history->append($legacy, $snapshot, $snapshot['hash'], $this->admin->id, 1); $raw = $record->getRawOriginal('snapshot');
        $reconciliation = app(\Modules\Accounting\Services\ReconciliationService::class);
        $cut = $reconciliation->show($reconciliation->capture($this->reconciliationFilters($f), $this->admin->id, 'legacy-attribution-cut-' . Str::uuid())['run_id']);
        $legacyRecord = collect($cut['records'])->firstWhere('identity', 'documents:' . $id);
        $this->assertContains('applied_attribution_unverifiable', $legacyRecord['issues']);
        $this->assertContains('source_attribution_review_required', $legacyRecord['issues']);
        $this->assertSame('verified', $legacyRecord['received_integrity']['state']);
        $this->assertArrayNotHasKey('source_attribution', $legacyRecord['received']);
        try { $reader->assertCurrent($legacy); $this->fail('Un hash comercial antiguo no acredita emisor histórico.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_ATTRIBUTION_OBSERVATION_REQUIRED', $e->errorCode); }
        $result = $reader->receive('sales', $id, $this->admin->id); $this->assertSame(2, $result['observed_revision']);
        $reader->assertCurrent($result['data']); $this->assertSame($raw, $record->fresh()->getRawOriginal('snapshot'));
        $this->assertArrayNotHasKey('source_attribution', $record->fresh()->snapshot); $this->assertSame('verified', $history->integrity($record)['state']);
    }

    public function test_native_attribution_rif_formatting_can_be_reviewed_without_rewriting_financial_effects_or_old_receipts(): void
    {
        $f = $this->nativeSourceFixture(); $reader = app(SabSourceReader::class); $documents = app(DocumentService::class); $doc = $f['document'];
        $doc = $documents->validate($doc->id, $doc->version, ['source_confirmed' => true, 'tax_components' => $f['config']['input']['tax_components']], $this->admin->id);
        $entry = $documents->propose($doc->id, $doc->version, now('America/Caracas')->format('Y-m-d'), $this->invoiceAccounts(), $this->admin->id); $entry = $this->postPrepared($entry, 'attribution-original-' . Str::uuid()); $doc->refresh();
        $before = $entry->getRawOriginal(); $original = SourceVersion::where('source_document_id', $doc->id)->firstOrFail()->getRawOriginal('snapshot');
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => json_encode(['number' => strtolower(\App\Support\System\Rif::normalize($this->a->tax_id))])]);
        $observed = $reader->receive('sales', $f['id'], $this->admin->id); $service = app(SourceIncidentService::class); $view = $service->show($observed['incident_id']);
        $this->assertTrue($view['actions']['acknowledge_metadata']); $key = 'attribution-metadata-' . Str::uuid();
        $receipt = $service->resolve($observed['incident_id'], $view['incident']['version'], ['document_version' => $doc->version, 'source_version_id' => $view['observed']['id'], 'action' => 'acknowledge_metadata', 'reason' => 'El formato del RIF conserva el mismo emisor verificado.'], $this->admin->id, $key);
        $reader->assertCurrent($doc); $this->assertSame($before, $entry->fresh()->getRawOriginal());
        $this->assertSame($original, SourceVersion::where('source_document_id', $doc->id)->orderBy('revision')->firstOrFail()->getRawOriginal('snapshot'));
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => '{"number":"J-99999999-9"}']);
        $this->assertSame(\Modules\Accounting\Support\ReconciliationHash::content($receipt), \Modules\Accounting\Support\ReconciliationHash::content(app(OperationService::class)->status($this->admin->id, 'source.resolve', $key)['result']));
        try { $reader->assertCurrent($doc); $this->fail('Recuperar un recibo anterior no autoriza la venta actual incompatible.'); }
        catch (ApiProblem $e) { $this->assertSame('SOURCE_ATTRIBUTION_UNVERIFIED', $e->errorCode); }
    }

    public function test_native_attribution_captures_exclude_foreign_sales_and_redact_unknown_sales_and_orphan_payments(): void
    {
        $f = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($f); $native = (array) DB::table('documents')->where('id', $f['id'])->first(); unset($native['id']);
        $foreign = DB::table('documents')->insertGetId([...$native, 'number' => $native['number'] + 1, 'issuer' => '{"number":"J-99999999-9"}', 'customer' => '{"name":"FOREIGN_PARTY_SECRET","number":"J-99999999-9"}']);
        $unknown = DB::table('documents')->insertGetId([...$native, 'number' => $native['number'] + 2, 'issuer' => '{}', 'customer' => '{"name":"UNKNOWN_PARTY_SECRET","number":"J-88888888-8"}']);
        $foreignPayment = $this->reconciliationPayment($foreign, $filters['from'], ['payment' => '777', 'reference' => 'FOREIGN_PAYMENT_SECRET']);
        $unknownPayment = $this->reconciliationPayment($unknown, $filters['from'], ['payment' => '888', 'reference' => 'UNKNOWN_PAYMENT_SECRET']);
        $orphan = $this->reconciliationPayment(999999999, $filters['from'], ['payment' => '999', 'reference' => 'ORPHAN_PAYMENT_SECRET']);
        $service = app(\Modules\Accounting\Services\ReconciliationService::class);
        $first = $service->show($service->capture($filters, $this->admin->id, 'attribution-redaction-' . Str::uuid())['run_id']);
        $records = collect($first['records'])->keyBy('identity');
        $this->assertFalse($records->has('documents:' . $foreign)); $this->assertFalse($records->has('document_payments:' . $foreignPayment));
        $this->assertSame('attribution_unverifiable', $records['documents:' . $unknown]['current']['availability']);
        $this->assertSame([], $records['documents:' . $unknown]['metrics']);
        foreach ([$unknownPayment, $orphan] as $id) {
            $r = $records['document_payments:' . $id]; $this->assertNull($r['current']['document_applied']); $this->assertNull($r['current']['physical_cash']); $this->assertSame([], $r['metrics']);
            $this->assertContains('source_attribution_unverifiable', $r['issues']);
            $view = app(\Modules\Accounting\Services\PaymentMatchService::class)->view('sales', $id, 'application');
            $this->assertNull($view['source']); $this->assertSame('SOURCE_ATTRIBUTION_UNVERIFIED', $view['source_problem']['code']);
        }
        foreach (['FOREIGN_PARTY_SECRET', 'UNKNOWN_PARTY_SECRET', 'FOREIGN_PAYMENT_SECRET', 'UNKNOWN_PAYMENT_SECRET', 'ORPHAN_PAYMENT_SECRET'] as $secret) { $this->assertStringNotContainsString($secret, json_encode($first)); }
        $second = $service->show($service->capture($filters, $this->admin->id, 'attribution-same-redaction-' . Str::uuid())['run_id']);
        foreach ([$unknownPayment, $orphan] as $id) {
            $r = collect($second['records'])->firstWhere('identity', 'document_payments:' . $id); $this->assertNotContains('payment_changed_since_observation', $r['issues']);
        }
        DB::table('document_payments')->where('id', $unknownPayment)->update(['payment' => '889']);
        $third = $service->show($service->capture($filters, $this->admin->id, 'attribution-changed-redaction-' . Str::uuid())['run_id']);
        $changed = collect($third['records'])->firstWhere('identity', 'document_payments:' . $unknownPayment);
        $this->assertContains('payment_changed_since_observation', $changed['issues']); $this->assertNull($changed['current']['document_applied']);
    }

    public function test_native_attribution_preserves_old_payment_links_and_allows_explicit_release_after_issuer_changes(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $payment = $f['payments'][0]; $service = app(\Modules\Accounting\Services\PaymentMatchService::class);
        $original = $this->matchInput($payment, 'application', $f['ledger'][0]['allocation']->id, '100');
        $key = 'attribution-old-link-' . Str::uuid(); $receipt = $service->decide('sales', $payment, 'application', $original['version'], 'link', $original['input'], $this->admin->id, $key);
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => '{"number":"J-99999999-9"}']);
        DB::table('document_payments')->where('id', $payment)->update(['payment' => '987', 'reference' => 'CHANGED_FOREIGN_PAYMENT_SECRET']);
        $view = $service->view('sales', $payment, 'application'); $this->assertNull($view['source']); $this->assertCount(1, $view['links']);
        $this->assertReconciliationFraction(100, $view['reserved']); $this->assertReconciliationFraction(100, $view['unverified_reserved']);
        $this->assertStringNotContainsString('CHANGED_FOREIGN_PAYMENT_SECRET', json_encode($view));
        $this->assertSame(\Modules\Accounting\Support\ReconciliationHash::content($receipt), \Modules\Accounting\Support\ReconciliationHash::content(app(OperationService::class)->status($this->admin->id, 'payment.match.link', $key)['result']));
        $link = $view['links'][0]; $input = [...$original['input'], 'ledger_version' => $link['ledger_version'], 'link_id' => $link['id'], 'reason' => 'Liberación revisada por discrepancia del emisor histórico.'];
        $release = $service->decide('sales', $payment, 'application', $view['version'], 'unlink', $input, $this->admin->id, 'attribution-release-' . Str::uuid());
        $this->assertSame('unlink', $release['action']); $this->assertReconciliationFraction(0, $service->view('sales', $payment, 'application')['reserved']);
        $settlementInput = $f['ledger'][0]['entry']->metadata['financial_effect']['input']; $settlementInput['reference'] = 'REGULARIZACION-' . Str::uuid();
        $settlement = app(\Modules\Accounting\Services\SettlementService::class)->prepare($settlementInput, $this->admin->id);
        $settlement = $this->postPrepared($settlement, 'attribution-existing-debt-' . Str::uuid());
        $this->assertNotNull($settlement->posted_at);
    }

    public function test_native_attribution_pending_opening_rechecks_issuer_but_posted_opening_receipt_remains_recoverable(): void
    {
        $f = $this->nativeSourceFixture(); $date = $f['config']['input']['issue_date']; $before = \Carbon\CarbonImmutable::parse($date)->subDay()->format('Y-m-d');
        DB::table('documents')->where('id', $f['id'])->update(['date_of_issue' => $before]);
        $doc = app(SabSourceReader::class)->receive('sales', $f['id'], $this->admin->id)['data']; $accounts = \Modules\Accounting\Models\Account::get()->keyBy('code');
        $input = ['cutoff_date' => $date, 'reason' => 'Apertura ficticia con antecedente nativo.', 'evidence_reference' => 'Saldo conciliado ficticio', 'balances' => [['account_id' => $accounts['1.1.03']->id, 'debit' => '100', 'credit' => '0'], ['account_id' => $accounts['3.1']->id, 'debit' => '0', 'credit' => '100']],
            'open_items' => [['account_id' => $accounts['1.1.03']->id, 'third_party_id' => $doc->third_party_id, 'source_document_id' => $doc->id, 'reference' => $doc->number, 'issue_date' => $before, 'currency' => 'VES', 'original_amount' => '100', 'book_amount' => '100', 'exchange_rate' => '1', 'exchange_date' => $before, 'exchange_source' => 'VES ficticio', 'evidence_reference' => 'Factura anterior ficticia']]];
        $opening = app(\Modules\Accounting\Services\OpeningService::class); $entry = $opening->prepare($input, $this->admin->id);
        $issuer = DB::table('documents')->where('id', $f['id'])->value('issuer'); DB::table('documents')->where('id', $f['id'])->update(['issuer' => '{}']);
        foreach (['repeat', 'submit'] as $action) {
            try {
                if ($action === 'repeat') { $opening->prepare($input, $this->admin->id); }
                else { app(\Modules\Accounting\Services\EntryService::class)->transition($entry->id, $entry->version, $this->admin->id, 'submit'); }
                $this->fail('La apertura pendiente requiere el emisor histórico.');
            } catch (ApiProblem $p) { $this->assertSame('SOURCE_ATTRIBUTION_UNVERIFIED', $p->errorCode); }
        }
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => $issuer]); $entry = $this->postPrepared($entry->fresh(), 'attribution-opening-' . Str::uuid());
        DB::table('documents')->where('id', $f['id'])->update(['issuer' => '{}']);
        $this->assertSame($entry->id, $opening->prepare($input, $this->admin->id)->id);
        $reverse = app(\Modules\Accounting\Services\EntryService::class)->prepareReversal($entry->id, $date, 'Corregir apertura ficticia sin alterar su antecedente histórico.', $this->admin->id, 'Papel de trabajo ficticio del reverso.');
        $reverse = $this->postPrepared($reverse, 'attribution-opening-reverse-' . Str::uuid()); $this->assertNotNull($reverse->posted_at);
    }
}
