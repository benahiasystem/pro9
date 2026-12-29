<?php

namespace Modules\Accounting\Tests;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{ReconciliationTask, ReconciliationTaskReview, JournalEntry, SourceDocument, SourceVersion, OperationResult};
use Modules\Accounting\Services\{CompanyService, ReconciliationTaskService, ReconciliationService, DocumentService, OperationService};
use Modules\Accounting\Support\TenantDB as DB;

trait ReconciliationTaskIntegrationAssertions
{
    private function reconciliationTaskFixture(): array
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture);
        $run = app(ReconciliationService::class)->show(app(ReconciliationService::class)->capture($filters, $this->admin->id, 'task-basis-' . Str::uuid())['run_id']);
        return [...$fixture, 'filters' => $filters, 'run' => $run, 'task' => $run['tasks'][0]];
    }

    private function taskReviewInput(array $fixture): array
    {
        return ['manifest_hash' => $fixture['run']['manifest_hash'], 'evidence_hash' => $fixture['task']['evidence_hash'], 'classification' => 'pending_action', 'reason' => 'Revisar y contabilizar el antecedente ficticio.'];
    }

    private function taskConfirmInput(array $fixture, array $review, array $next): array
    {
        return ['manifest_hash' => $fixture['run']['manifest_hash'], 'evidence_hash' => $fixture['task']['evidence_hash'], 'reason' => 'Comprobada la corrección en el corte posterior ficticio.', 'review_id' => $review['decision_id'], 'confirmation_run_id' => $next['id'], 'confirmation_manifest_hash' => $next['manifest_hash']];
    }

    private function postReconciliationTaskDocument(array $fixture, bool $withVat = true): void
    {
        $service = app(DocumentService::class); $doc = SourceDocument::findOrFail($fixture['document']->id);
        $doc = $service->validate($doc->id, $doc->version, ['source_confirmed' => true, 'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $entry = $service->propose($doc->id, $doc->version, $fixture['filters']['from'], $this->invoiceAccounts(), $this->admin->id);
        $this->postPrepared($entry, 'task-correction-' . Str::uuid());
        if ($withVat) { $this->recordReconciliationTaskVat($fixture); }
    }

    private function recordReconciliationTaskVat(array $fixture): void
    {
        DB::table('document_taxes')->insert([
            'document_id' => $fixture['id'], 'tax_kind' => 'IVA', 'code' => 'G',
            'percentage' => '16', 'base' => '1000', 'amount' => '160',
            'base_ves' => '1000', 'amount_ves' => '160',
        ]);
    }

    private function nextReconciliationTaskCut(array $fixture): array
    {
        $service = app(ReconciliationService::class);
        return $service->show($service->capture($fixture['filters'], $this->admin->id, 'task-followup-' . Str::uuid())['run_id']);
    }

    public function test_reconciliation_task_reviews_are_immutable_do_not_clear_differences_and_old_receipts_survive_later_reviews(): void
    {
        $f = $this->reconciliationTaskFixture(); $service = app(ReconciliationTaskService::class); $key = 'task-review-' . Str::uuid(); $input = $this->taskReviewInput($f);
        $counts = [SourceDocument::count(), SourceVersion::count(), JournalEntry::count()];
        $first = $service->decide($f['task']['id'], 1, 'review', $input, $this->admin->id, $key);
        $after = app(ReconciliationService::class)->show($f['run']['id']);
        $this->assertSame($f['run']['manifest_hash'], $after['manifest_hash']); $this->assertSame($f['run']['manifest'], $after['manifest']);
        $this->assertSame(1, $after['manifest']['difference_count']); $this->assertSame('reviewed', $after['tasks'][0]['status']);
        $this->assertFalse($after['manifest']['comparison_complete']); $this->assertSame($counts, [SourceDocument::count(), SourceVersion::count(), JournalEntry::count()]);
        $service->decide($f['task']['id'], 2, 'review', [...$input, 'classification' => 'explained_exception', 'reason' => 'Excepción explicada que permanece como diferencia.'], $this->admin->id, 'task-review-next-' . Str::uuid());
        $detail = $service->show($f['task']['id']); $this->assertCount(2, $detail['decisions']); $this->assertSame(3, $detail['task']['version']); $this->assertSame('reviewed', $detail['task']['status']);
        $this->assertSame($first, $service->decide($f['task']['id'], 1, 'review', $input, $this->admin->id, $key));
        $this->assertSame($first, app(OperationService::class)->status($this->admin->id, 'source.task.review', $key)['result']);
        $this->assertSame($first, app(OperationService::class)->cancel($this->admin->id, 'source.task.review', $key, 'Consulta de un resultado ya confirmado.')['result']);
        $row = ReconciliationTaskReview::findOrFail($first['decision_id']);
        $this->assertSame($row->integrity_hash, $detail['decisions'][1]['previous_hash']);
        try { DB::table('accounting_reconciliation_task_reviews')->where('id', $row->id)->update(['reason' => 'No se sobrescribe la decisión original.']); $this->fail('La decisión debe ser inmutable.'); } catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
        try { DB::table('accounting_reconciliation_task_reviews')->where('id', $row->id)->delete(); $this->fail('La decisión debe conservarse.'); } catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
    }

    public function test_reconciliation_task_confirms_only_a_new_comparable_cut_and_preserves_historical_confirmation_after_new_problem(): void
    {
        $f = $this->reconciliationTaskFixture(); $service = app(ReconciliationTaskService::class);
        $review = $service->decide($f['task']['id'], 1, 'review', $this->taskReviewInput($f), $this->admin->id, 'review-for-confirm-' . Str::uuid());
        $this->assertFalse($service->show($f['task']['id'])['confirmation_candidate']['eligible']);
        $this->postReconciliationTaskDocument($f);
        $next = $this->nextReconciliationTaskCut($f);
        $this->assertSame([], $next['records'][0]['issues']); $this->assertTrue($service->show($f['task']['id'])['confirmation_candidate']['eligible']);
        $key = 'task-confirm-' . Str::uuid(); $input = $this->taskConfirmInput($f, $review, $next);
        $receipt = $service->decide($f['task']['id'], 2, 'confirm', $input, $this->admin->id, $key);
        $this->assertSame('confirmed', $receipt['status']); $this->assertSame($next['id'], $receipt['confirmation_run_id']);
        $this->assertSame('confirmed', $service->show($f['task']['id'])['task']['status']);
        $this->assertSame(1, app(ReconciliationService::class)->show($f['run']['id'])['manifest']['difference_count']);
        DB::table('documents')->where('id', $f['id'])->update(['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320']);
        $later = $this->nextReconciliationTaskCut($f); $this->assertContains('source_revision_differs', $later['records'][0]['issues']); $this->assertSame('open', $later['tasks'][0]['status']);
        $this->assertSame($receipt, $service->decide($f['task']['id'], 2, 'confirm', $input, $this->admin->id, $key));
        $this->assertSame($receipt, app(OperationService::class)->status($this->admin->id, 'source.task.confirm', $key)['result']);
        $this->assertSame('confirmed', $service->show($f['task']['id'])['task']['status']);
    }

    public function test_fiscal_difference_confirms_after_posting_in_the_same_period(): void
    {
        $f = $this->nativeSourceFixture();
        $f['filters'] = $this->reconciliationFilters($f);
        $documents = app(DocumentService::class);
        $invoice = $documents->validate($f['document']->id, $f['document']->version, [
            'source_confirmed' => true, 'tax_components' => $f['config']['input']['tax_components'],
        ], $this->admin->id);

        $f['run'] = $this->nextReconciliationTaskCut($f);
        $f['task'] = $f['run']['tasks'][0];
        $original = $f['run']['records'][0];
        $this->assertContains('fiscal_posting_requires_review', $original['issues']);
        $this->assertContains('total', $original['fiscal_events'][0]['unverified_ledger_fields']);
        $tasks = app(ReconciliationTaskService::class);
        $review = $tasks->decide($f['task']['id'], 1, 'review', $this->taskReviewInput($f),
            $this->admin->id, 'fiscal-task-review-' . Str::uuid());

        $this->postPrepared($documents->propose($invoice->id, $invoice->version, $f['filters']['from'],
            $this->invoiceAccounts(), $this->admin->id), 'fiscal-task-post-' . Str::uuid());
        $this->recordReconciliationTaskVat($f);
        $next = $this->nextReconciliationTaskCut($f);
        $this->assertSame([], $next['records'][0]['fiscal_events'][0]['unverified_ledger_fields']);
        $this->assertSame([], $next['records'][0]['fiscal_events'][0]['different_ledger_fields']);
        $native = $next['records'][0]['fiscal_events'][0]['native_comparison'];
        $this->assertSame('matched', $native['status']);
        $this->assertSame('VES', $native['currency']);
        $this->assertReconciliationFraction('160', $native['fields']['vat']['native']);
        $this->assertReconciliationFraction('160', $native['fields']['vat']['validated']);
        $this->assertSame([], $next['records'][0]['issues']);

        $receipt = $tasks->decide($f['task']['id'], 2, 'confirm', $this->taskConfirmInput($f, $review, $next),
            $this->admin->id, 'fiscal-task-confirm-' . Str::uuid());
        $this->assertSame($next['id'], $receipt['confirmation_run_id']);
        $this->assertSame('confirmed', $receipt['status']);
        $historic = app(ReconciliationService::class)->show($f['run']['id']);
        $this->assertSame($original, $historic['records'][0]);
        DB::table('documents')->where('id', $f['id'])->update([
            'total_igv' => '170', 'total_taxes' => '170', 'total' => '1170',
        ]);
        $changed = $this->nextReconciliationTaskCut($f)['records'][0];
        $comparison = $changed['fiscal_events'][0]['native_comparison'];
        $this->assertSame('different', $comparison['status']);
        $this->assertSame(['vat', 'taxes', 'total'], $comparison['different_fields']);
        $this->assertContains('fiscal_native_header_differs', $changed['issues']);
        $this->assertSame($native, app(ReconciliationService::class)->show($next['id'])['records'][0]['fiscal_events'][0]['native_comparison']);

    }

    public function test_native_sales_vat_detects_a_rate_difference_with_equal_header_totals(): void
    {
        $f = $this->nativeSourceFixture();
        $f['filters'] = $this->reconciliationFilters($f);
        $this->postReconciliationTaskDocument($f, withVat: false);
        $tax = fn(string $code, string $rate, string $base, string $vat, ?int $payment = null) => [
            'document_id' => $f['id'], 'document_payment_id' => $payment, 'tax_kind' => 'IVA', 'code' => $code,
            'percentage' => $rate, 'base' => $base, 'amount' => $vat, 'base_ves' => $base, 'amount_ves' => $vat,
        ];
        $missing = collect($this->nextReconciliationTaskCut($f)['records'])->firstWhere('identity', 'documents:' . $f['id']);
        $this->assertSame('matched', $missing['fiscal_events'][0]['native_comparison']['status']);
        $this->assertSame('unverified', $missing['fiscal_events'][0]['native_vat_comparison']['status']);
        $this->assertContains('fiscal_native_vat_requires_review', $missing['issues']);
        $this->assertNotNull($missing['task_id']);
        $initial = DB::table('document_taxes')->insertGetId($tax('G', '16', '1000', '160'));
        DB::table('document_taxes')->insert($tax('G', '16', '1000', '160', 50000));
        $cut = $this->nextReconciliationTaskCut($f);
        $event = collect($cut['records'])->firstWhere('identity', 'documents:' . $f['id'])['fiscal_events'][0];
        $original = $event['native_vat_comparison'];
        $this->assertSame('matched', $original['status']);
        $this->assertSame([(string) $initial], array_column($original['native_rows'], 'id'));
        $this->assertSame(['base' => true, 'vat' => true], $original['header_matches']);
        DB::table('document_taxes')->where('id', $initial)->delete();
        DB::table('document_taxes')->insert([
            $tax('G', '16', '770', '123.2'), $tax('R', '8', '150', '12'), $tax('A', '31', '80', '24.8'),
        ]);
        $changed = collect($this->nextReconciliationTaskCut($f)['records'])->firstWhere('identity', 'documents:' . $f['id']);
        $this->assertSame('matched', $changed['fiscal_events'][0]['native_comparison']['status']);
        $different = $changed['fiscal_events'][0]['native_vat_comparison'];
        $this->assertSame('different', $different['status']);
        $this->assertSame(['rate:16', 'rate:31', 'rate:8'], array_column($different['buckets'], 'bucket'));
        $this->assertNotSame($original['native_rows_sha256'], $different['native_rows_sha256']);
        $this->assertContains('fiscal_native_vat_requires_review', $changed['issues']);
        $historical = app(ReconciliationService::class)->show($cut['id']);
        $historicalEvent = collect($historical['records'])->firstWhere('identity', 'documents:' . $f['id'])['fiscal_events'][0];
        $this->assertSame($original, $historicalEvent['native_vat_comparison']);
    }

    public function test_fiscal_header_preserves_native_and_reviewed_usd_rates_separately(): void
    {
        $f = $this->nativeSourceFixture();
        $f['filters'] = $this->reconciliationFilters($f);
        $row = (array) DB::table('documents')->where('id', $f['id'])->first();
        unset($row['id']);
        $id = DB::table('documents')->insertGetId(array_replace($row, [
            'external_id' => (string) Str::uuid(), 'number' => $row['number'] + 1,
            'currency_type_id' => 'USD', 'exchange_rate_sale' => '40.1234',
        ]));
        $document = app(\Modules\Accounting\Services\SabSourceReader::class)->receive('sales', $id, $this->admin->id)['data'];
        app(DocumentService::class)->validate($document->id, $document->version, [
            'source_confirmed' => true, 'tax_components' => $f['config']['input']['tax_components'],
            'exchange_rate' => '41.1234', 'exchange_source' => 'Fuente ficticia de contraste',
            'rate_evidence_reference' => 'Evidencia ficticia de la medición.',
            'rate_reason' => 'Tasa fiscal ficticia revisada por separado.',
        ], $this->admin->id);
        $cut = $this->nextReconciliationTaskCut($f);
        $record = collect($cut['records'])->firstWhere('identity', 'documents:' . $id);
        $native = $record['fiscal_events'][0]['native_comparison'];
        $this->assertSame('USD', $native['currency']);
        $this->assertSame('different', $native['status']);
        $this->assertSame(['exchange_rate'], $native['different_fields']);
        $this->assertReconciliationFraction('40.1234', $native['fields']['exchange_rate']['native']);
        $this->assertReconciliationFraction('41.1234', $native['fields']['exchange_rate']['validated']);
        $this->assertReconciliationFraction('160', $native['fields']['vat']['native']);
        $this->assertReconciliationFraction('160', $native['fields']['vat']['validated']);
        $this->assertContains('fiscal_native_header_differs', $record['issues']);
    }

    public function test_fiscal_cut_uses_the_accounting_date_for_posting_and_reversal(): void
    {
        $f = $this->nativeSourceFixture();
        $f['filters'] = $this->reconciliationFilters($f);
        $day = $f['filters']['from'];
        $later = \Illuminate\Support\Carbon::parse($day)->addDay()->toDateString();
        $last = \Illuminate\Support\Carbon::parse($later)->addDay()->toDateString();
        $documents = app(DocumentService::class);
        $invoice = $documents->validate($f['document']->id, $f['document']->version, [
            'source_confirmed' => true, 'tax_components' => $f['config']['input']['tax_components'],
        ], $this->admin->id);
        $entries = app(\Modules\Accounting\Services\EntryService::class);
        app(CompanyService::class)->createYear((int) substr($last, 0, 4));
        \Illuminate\Support\Facades\Date::setTestNow($last . ' 12:00:00');
        try {
            $posted = $this->postPrepared($documents->propose($invoice->id, $invoice->version, $later,
                $this->invoiceAccounts(), $this->admin->id), 'fiscal-dated-post-' . Str::uuid());
            $before = $this->nextReconciliationTaskCut($f);
            $early = $before['records'][0]['fiscal_events'][0];
            $this->assertSame('no_posted_effect', $early['ledger']['status']);
            $this->assertSame([], $early['ledger']['entries']);
            $this->assertContains('total', $early['unverified_ledger_fields']);
            $this->assertContains('document_not_posted', $before['records'][0]['issues']);
            $reverse = $entries->prepareReversal($posted->id, $last, 'Reversar factura ficticia después del corte.', $this->admin->id);
            $this->postPrepared($reverse, 'fiscal-dated-reverse-' . Str::uuid());
            $mid = $this->nextReconciliationTaskCut([...$f, 'filters' => [...$f['filters'], 'to' => $later]]);
            $event = $mid['records'][0]['fiscal_events'][0];
            $this->assertSame('snapshot_linked', $event['ledger']['status']);
            $this->assertNotContains('document_not_posted', $mid['records'][0]['issues']);
            $this->assertTrue(collect($mid['records'][0]['posted_entries'])->firstWhere('id', $posted->id)['active_effect']);
            $this->assertSame($posted->id, $event['ledger']['entries'][0]['entry_id']);
            $this->assertSame([], $event['ledger']['entries'][0]['reversals']);
            $this->assertSame([], $event['unverified_ledger_fields']);
            $this->assertSame([], $event['different_ledger_fields']);
            $this->assertSame('cut_end_by_accounting_date', $mid['manifest']['coverage']['document_fiscal_events']['ledger_through']);
            $annex = $mid['manifest']['vat_annex'];
            $this->assertSame('received_native_sales_and_purchases_in_cut', $annex['scope']);
            $this->assertSame('VES', $annex['currency']);
            $this->assertSame('sales', $annex['groups'][0]['source_kind']);
            $this->assertSame('ordinary', $annex['groups'][0]['profile']);
            $this->assertSame(1, $annex['groups'][0]['record_count']);
            $month = $annex['groups'][0]['months'][0];
            $this->assertSame(substr($day, 0, 7), $month['month']);
            $this->assertSame([['rate_percent' => '16', 'base_ves' => '1000.00', 'vat_ves' => '160.00']], $month['rates']);
            $this->assertSame([], $month['records_requiring_review']);
            $this->assertFalse($mid['manifest']['comparison_complete']);
            $controller = app(\Modules\Accounting\Http\Controllers\ReconciliationController::class);
            $export = fn() => $controller->vatAnnex($invoice->company_id, $mid['id'], app(ReconciliationService::class),
                app(\Modules\Accounting\Services\VatAnnexCsv::class));
            $csv = $export();
            $this->assertSame('text/csv; charset=UTF-8', $csv->headers->get('Content-Type'));
            $this->assertSame(hash('sha256', $csv->getContent()), $csv->headers->get('X-Accounting-Artifact-SHA256'));
            $this->assertStringContainsString($mid['manifest_hash'], $csv->getContent());
            $this->assertStringContainsString('Alícuota;16;1000.00;160.00;', $csv->getContent());
            $detail = fn() => $controller->vatComparison($invoice->company_id, $mid['id'], app(ReconciliationService::class),
                app(\Modules\Accounting\Services\VatAnnexCsv::class));
            $comparisonCsv = $detail();
            $this->assertSame(hash('sha256', $comparisonCsv->getContent()), $comparisonCsv->headers->get('X-Accounting-Artifact-SHA256'));
            $this->assertStringContainsString('Cabecera;vat;VES;matched;160;160;1;160;160;1', $comparisonCsv->getContent());
            $this->assertStringContainsString($mid['manifest_hash'], $comparisonCsv->getContent());

            $end = $this->nextReconciliationTaskCut([...$f, 'filters' => [...$f['filters'], 'to' => $last]]);
            $endEvent = $end['records'][0]['fiscal_events'][0];
            $this->assertContains('document_not_posted', $end['records'][0]['issues']);
            $this->assertSame($reverse->id, $endEvent['ledger']['entries'][0]['reversals'][0]['entry_id']);
            $this->assertSame($last, $endEvent['ledger']['entries'][0]['reversals'][0]['accounting_date']);
            $this->assertSame($early, app(ReconciliationService::class)->show($before['id'])['records'][0]['fiscal_events'][0]);
            $this->assertSame($csv->getContent(), $export()->getContent());
            $this->assertSame($comparisonCsv->getContent(), $detail()->getContent());
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
    }

    public function test_opening_antecedent_uses_its_applications_and_reversals_through_cut_end(): void
    {
        $f = $this->nativeSourceFixture();
        $invoice = $f['document'];
        $issue = $invoice->issue_date;
        $openingDate = $issue->copy()->addDay()->toDateString();
        $compensationDate = $issue->copy()->addDays(2)->toDateString();
        $compensationReversal = $issue->copy()->addDays(3)->toDateString();
        $receiptDate = $issue->copy()->addDays(4)->toDateString();
        $receiptReversal = $issue->copy()->addDays(5)->toDateString();
        $openingReversal = $issue->copy()->addDays(6)->toDateString();
        $accounts = \Modules\Accounting\Models\Account::get()->keyBy('code');
        $receivable = $accounts['1.1.03']->id;
        $party = $invoice->third_party_id;
        $capture = function (string $from, string $to) use ($f) {
            $cut = $this->nextReconciliationTaskCut([...$f, 'filters' => [
                ...$this->reconciliationFilters($f), 'from' => $from, 'to' => $to,
            ]]);
            return collect($cut['records'])->firstWhere('identity', 'documents:' . $f['id']);
        };
        $entries = app(\Modules\Accounting\Services\EntryService::class);
        app(CompanyService::class)->createYear((int) substr($openingReversal, 0, 4));
        \Illuminate\Support\Facades\Date::setTestNow($openingReversal . ' 12:00:00');
        try {
            $opening = $this->postPrepared(app(\Modules\Accounting\Services\OpeningService::class)->prepare([
                'cutoff_date' => $openingDate, 'reason' => 'Apertura ficticia con respaldo del saldo.',
                'evidence_reference' => 'Estado inicial ficticio conciliado.',
                'balances' => [
                    ['account_id' => $receivable, 'debit' => '75', 'credit' => '0'],
                    ['account_id' => $accounts['3.1']->id, 'debit' => '0', 'credit' => '75'],
                ],
                'open_items' => [[
                    'account_id' => $receivable, 'third_party_id' => $party, 'source_document_id' => $invoice->id,
                    'reference' => 'AP-SAB-1', 'issue_date' => $issue->toDateString(),
                    'currency' => 'VES', 'original_amount' => '100', 'book_amount' => '100',
                    'exchange_rate' => '1', 'exchange_date' => $issue->toDateString(),
                    'exchange_source' => 'Moneda del libro', 'evidence_reference' => 'Antecedente ficticio de SAB.',
                ], [
                    'account_id' => $receivable, 'third_party_id' => $party, 'nature' => 'credit',
                    'reference' => 'AP-SAB-CREDITO', 'issue_date' => $issue->toDateString(),
                    'currency' => 'VES', 'original_amount' => '25', 'book_amount' => '25',
                    'exchange_rate' => '1', 'exchange_date' => $issue->toDateString(),
                    'exchange_source' => 'Moneda del libro', 'evidence_reference' => 'Saldo a favor ficticio conciliado.',
                ]],
            ], $this->admin->id), 'rf13-opening-' . Str::uuid());
            $item = \Modules\Accounting\Models\OpenItem::where('opening_entry_id', $opening->id)->where('nature', 'debt')->sole();
            $credit = \Modules\Accounting\Models\OpenItem::where('opening_entry_id', $opening->id)->where('nature', 'credit')->sole();
            $compensation = $this->postPrepared(app(\Modules\Accounting\Services\SettlementService::class)->prepare([
                'direction' => 'compensation', 'side' => 'receivable', 'accounting_date' => $compensationDate,
                'reference' => 'RF13-COMP-1', 'third_party_id' => $party, 'currency' => 'VES',
                'exchange_rate' => '1', 'exchange_date' => $compensationDate, 'exchange_source' => 'Moneda del libro',
                'evidence_reference' => 'Compensación ficticia conciliada.', 'rate_reason' => 'Medición en moneda del libro.',
                'tax_review_reference' => 'Revisión ficticia de la compensación.',
                'applications' => [
                    ['open_item_id' => $item->id, 'original_amount' => '25'],
                    ['open_item_id' => $credit->id, 'original_amount' => '25'],
                ],
            ], $this->admin->id), 'rf13-opening-compensation-' . Str::uuid());
            $this->postPrepared($entries->prepareReversal($compensation->id, $compensationReversal,
                'Reverso de compensación ficticia de antecedente.', $this->admin->id), 'rf13-opening-compensation-reverse-' . Str::uuid());
            $settlement = $this->postPrepared(app(\Modules\Accounting\Services\SettlementService::class)->prepare([
                'direction' => 'receipt', 'accounting_date' => $receiptDate, 'reference' => 'RF13-RC-1',
                'third_party_id' => $party, 'cash_account_id' => $accounts['1.1.02']->id, 'currency' => 'VES',
                'amount' => '40', 'exchange_rate' => '1', 'exchange_date' => $receiptDate,
                'exchange_source' => 'Moneda del libro', 'evidence_reference' => 'Cobro ficticio conciliado.',
                'rate_reason' => 'Medición en moneda del libro.', 'tax_review_reference' => 'Revisión ficticia del cobro.',
                'applications' => [['open_item_id' => $item->id, 'original_amount' => '40']],
            ], $this->admin->id), 'rf13-opening-receipt-' . Str::uuid());
            $this->postPrepared($entries->prepareReversal($settlement->id, $receiptReversal,
                'Reverso de cobro ficticio de antecedente.', $this->admin->id), 'rf13-opening-receipt-reverse-' . Str::uuid());
            $this->postPrepared($entries->prepareReversal($opening->id, $openingReversal,
                'Reverso de apertura ficticia.', $this->admin->id, 'Papel de trabajo ficticio de apertura.'),
                'rf13-opening-reverse-' . Str::uuid());

            $before = $capture($issue->toDateString(), $issue->toDateString());
            $this->assertSame([], $before['opening_items']);
            $this->assertContains('document_not_posted', $before['issues']);
            foreach ([$openingDate => '100', $receiptDate => '60', $receiptReversal => '100'] as $date => $expected) {
                $record = $capture($issue->toDateString(), $date);
                $this->assertSame($item->id, $record['opening_items'][0]['id']);
                $this->assertSame($expected . '.000000000000', $record['opening_items'][0]['remaining_original']);
                $this->assertSame($expected . '.00000000', $record['opening_items'][0]['remaining_book']);
                $this->assertNotContains('document_not_posted', $record['issues']);
            }
            foreach ([$compensationDate => '75', $compensationReversal => '100', $receiptReversal => '100'] as $date => $expected) {
                $movementDay = $capture($date, $date);
                $this->assertNotNull($movementDay);
                $this->assertSame($expected . '.000000000000', $movementDay['opening_items'][0]['remaining_original']);
                $this->assertSame($expected . '.00000000', $movementDay['opening_items'][0]['remaining_book']);
            }
            $after = $capture($openingReversal, $openingReversal);
            $this->assertNotNull($after);
            $this->assertSame([], $after['opening_items']);
            $this->assertContains('document_not_posted', $after['issues']);
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
    }

    public static function invalidTaskConfirmationCuts(): array { return [['same_cut'], ['before_review'], ['differences_remain'], ['older_than_latest'], ['different_range'], ['moved_outside']]; }

    /** @dataProvider invalidTaskConfirmationCuts */
    public function test_reconciliation_task_rejects_a_cut_that_does_not_prove_a_later_comparable_correction(string $case): void
    {
        $f = $this->reconciliationTaskFixture(); $service = app(ReconciliationTaskService::class);
        if ($case === 'before_review') { $this->postReconciliationTaskDocument($f); }
        if ($case === 'moved_outside') { DB::table('documents')->where('id', $f['id'])->update(['date_of_issue' => '1999-12-31', 'state_type_id' => \App\Models\Tenant\ModelTenant::VOIDED_REJECTED_IDS[0]]); app(\Modules\Accounting\Services\SabSourceReader::class)->receive('sales', $f['id'], $this->admin->id); }
        $before = $case === 'before_review' ? $this->nextReconciliationTaskCut($f) : $f['run'];
        $review = $service->decide($f['task']['id'], 1, 'review', $this->taskReviewInput($f), $this->admin->id, 'review-invalid-' . Str::uuid());
        if ($case === 'older_than_latest') { $this->postReconciliationTaskDocument($f); }
        $next = in_array($case, ['same_cut', 'before_review'], true) ? $before : $this->nextReconciliationTaskCut($f);
        if ($case === 'moved_outside') { $this->assertSame([], $next['records'][0]['issues']); $this->assertSame([], $next['records'][0]['metrics']); }
        if ($case === 'older_than_latest') { $this->nextReconciliationTaskCut($f); }
        if ($case === 'different_range') { $s = app(ReconciliationService::class); $next = $s->show($s->capture(['from' => $f['filters']['from'], 'to' => now()->addDay()->format('Y-m-d')], $this->admin->id, 'wrong-range-' . Str::uuid())['run_id']); }
        try { $service->decide($f['task']['id'], 2, 'confirm', $this->taskConfirmInput($f, $review, $next), $this->admin->id, 'invalid-confirm-' . Str::uuid()); $this->fail('Un corte no comparable no confirma una corrección.'); }
        catch (ApiProblem $problem) { $this->assertContains($problem->errorCode, ['RECONCILIATION_NEW_CUT_REQUIRED', 'RECONCILIATION_DIFFERENCES_REMAIN', 'RECONCILIATION_DIMENSIONS_CHANGED']); }
        $this->assertSame('reviewed', ReconciliationTask::findOrFail($f['task']['id'])->status); $this->assertSame(1, ReconciliationTaskReview::count());
    }

    public function test_reconciliation_task_rejects_an_altered_projection_without_trusting_its_status_or_reason(): void
    {
        $f = $this->reconciliationTaskFixture(); DB::table('accounting_reconciliation_tasks')->where('id', $f['task']['id'])->update(['status' => 'confirmed', 'reason' => 'Una proyección aislada no acredita la revisión.']);
        foreach ([fn() => app(ReconciliationTaskService::class)->show($f['task']['id']), fn() => app(ReconciliationService::class)->show($f['run']['id'])] as $read) {
            try { $read(); $this->fail('No se presenta una proyección alterada.'); } catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_TASK_INTEGRITY', $problem->errorCode); }
        }
    }

    public function test_reconciliation_task_rolls_back_the_decision_projection_and_receipt_if_audit_fails(): void
    {
        $f = $this->reconciliationTaskFixture(); $key = 'task-audit-rollback-' . Str::uuid(); $armed = true;
        DB::listen(function ($event) use (&$armed) {
            if ($armed && str_starts_with(strtolower($event->sql), 'insert into ') && str_contains($event->sql, 'accounting_audit_events')) { $armed = false; throw new \RuntimeException('Fallo de auditoría ficticio.'); }
        });
        try { app(ReconciliationTaskService::class)->decide($f['task']['id'], 1, 'review', $this->taskReviewInput($f), $this->admin->id, $key); $this->fail('Sin auditoría no se confirma una decisión.'); }
        catch (\RuntimeException $e) { $this->assertSame('Fallo de auditoría ficticio.', $e->getMessage()); }
        $this->assertFalse($armed); $this->assertSame(0, ReconciliationTaskReview::count());
        $this->assertSame('open', ReconciliationTask::findOrFail($f['task']['id'])->status);
        $this->assertSame(1, ReconciliationTask::findOrFail($f['task']['id'])->version);
        $this->assertSame('not_found', app(OperationService::class)->status($this->admin->id, 'source.task.review', $key)['status']);
    }

    public function test_reconciliation_task_rejects_a_restored_receipt_with_an_altered_request_digest(): void
    {
        $f = $this->reconciliationTaskFixture(); $service = app(ReconciliationTaskService::class); $key = 'task-receipt-seal-' . Str::uuid(); $input = $this->taskReviewInput($f);
        $service->decide($f['task']['id'], 1, 'review', $input, $this->admin->id, $key);
        $other = [...$input, 'reason' => 'Este motivo nunca perteneció a la decisión conservada.'];
        $forgedRequest = ['task_id' => $f['task']['id'], 'task_version' => 1, 'action' => 'review', 'manifest_hash' => $other['manifest_hash'], 'evidence_hash' => $other['evidence_hash'], 'reason' => $other['reason'], 'classification' => $other['classification']];
        $original = OperationResult::where('operation_key', $key)->where('action', 'source.task.review')->firstOrFail();
        $digest = hash('sha256', json_encode($forgedRequest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        try { DB::table('accounting_operation_results')->where('id', $original->id)->update(['content_hash' => $digest]); $this->fail('El recibo confirmado es inmutable.'); }
        catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
        // A restored row can arrive by INSERT, without disabling any trigger.
        // First check the digest directly while retaining the genuine key.
        $damaged = new OperationResult(); $damaged->setRawAttributes([...$original->getRawOriginal(), 'content_hash' => $digest], true);
        try { DB::readSnapshot(fn() => $service->confirmedOperationResult($damaged)); $this->fail('El digest no coincide con la decisión sellada.'); }
        catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_TASK_INTEGRITY', $problem->errorCode); }
        $restoredKey = 'restored-task-receipt-' . Str::uuid();
        DB::table('accounting_operation_results')->insert([...$original->getRawOriginal(), 'id' => (string) Str::uuid(), 'operation_key' => $restoredKey, 'content_hash' => $digest]);
        foreach ([fn() => app(OperationService::class)->status($this->admin->id, 'source.task.review', $restoredKey), fn() => app(OperationService::class)->cancel($this->admin->id, 'source.task.review', $restoredKey, 'Conservar una identidad que requiere revisión.'), fn() => $service->decide($f['task']['id'], 1, 'review', $other, $this->admin->id, $restoredKey)] as $read) {
            try { $read(); $this->fail('El digest restaurado no puede cambiar el contenido de un recibo sellado.'); } catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_TASK_INTEGRITY', $problem->errorCode); }
        }
        $alias = 'copied-task-receipt-' . Str::uuid();
        DB::table('accounting_operation_results')->insert([...$original->getRawOriginal(), 'id' => (string) Str::uuid(), 'operation_key' => $alias]);
        try { app(OperationService::class)->status($this->admin->id, 'source.task.review', $alias); $this->fail('Copiar un recibo no cambia la clave sellada de la decisión.'); }
        catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_TASK_INTEGRITY', $problem->errorCode); }
        $this->assertSame(1, ReconciliationTaskReview::count()); $this->assertSame('reviewed', $service->show($f['task']['id'])['task']['status']);
    }

    public function test_reconciliation_task_verifies_one_page_with_tasks_confirmed_in_different_later_cuts(): void
    {
        $f = $this->reconciliationTaskFixture(); $row = (array) DB::table('documents')->where('id', $f['id'])->first(); unset($row['id']); $row['number']++;
        $secondId = DB::table('documents')->insertGetId($row); $secondDocument = app(\Modules\Accounting\Services\SabSourceReader::class)->receive('sales', $secondId, $this->admin->id)['data'];
        $original = $this->nextReconciliationTaskCut($f); $f['run'] = $original; $f['task'] = collect($original['tasks'])->firstWhere('source_identity', 'documents:' . $f['id']);
        $other = [...$f, 'id' => $secondId, 'document' => $secondDocument, 'task' => collect($original['tasks'])->firstWhere('source_identity', 'documents:' . $secondId)];
        $service = app(ReconciliationTaskService::class);
        foreach ([$f, $other] as $fixture) {
            $review = $service->decide($fixture['task']['id'], 1, 'review', $this->taskReviewInput($fixture), $this->admin->id, 'page-review-' . Str::uuid());
            $this->postReconciliationTaskDocument($fixture); $next = $this->nextReconciliationTaskCut($fixture);
            $service->decide($fixture['task']['id'], 2, 'confirm', $this->taskConfirmInput($fixture, $review, $next), $this->admin->id, 'page-confirm-' . Str::uuid());
        }
        $page = app(ReconciliationService::class)->show($original['id']);
        $this->assertSame($original['manifest_hash'], $page['manifest_hash']); $this->assertSame(2, $page['manifest']['difference_count']);
        $this->assertSame(['confirmed', 'confirmed'], array_column($page['tasks'], 'status'));
        $this->assertCount(2, array_unique(array_column($page['tasks'], 'confirmation_run_id')));
    }

    public function test_reconciliation_task_cancellation_version_permission_and_company_isolation(): void
    {
        $f = $this->reconciliationTaskFixture(); $service = app(ReconciliationTaskService::class); $input = $this->taskReviewInput($f); $key = 'cancel-task-review-' . Str::uuid();
        app(OperationService::class)->cancel($this->admin->id, 'source.task.review', $key, 'No enviar esta revisión ficticia.');
        try { $service->decide($f['task']['id'], 1, 'review', $input, $this->admin->id, $key); $this->fail('La identidad cancelada no se reutiliza.'); } catch (ApiProblem $p) { $this->assertSame('OPERATION_CANCELLED', $p->errorCode); }
        $service->decide($f['task']['id'], 1, 'review', $input, $this->admin->id, 'first-review-version-' . Str::uuid());
        try { $service->decide($f['task']['id'], 1, 'review', $input, $this->admin->id, 'stale-review-version-' . Str::uuid()); $this->fail('La versión anterior no crea otra decisión.'); } catch (ApiProblem $p) { $this->assertSame('VERSION_CONFLICT', $p->errorCode); }
        DB::table('accounting_memberships')->where('company_id', $this->a->id)->where('user_id', $this->admin->id)->update(['roles' => json_encode(['admin'])]);
        try { $service->decide($f['task']['id'], 2, 'review', $input, $this->admin->id, 'without-review-permission-' . Str::uuid()); $this->fail('Administrar no concede revisión contable.'); } catch (ApiProblem $p) { $this->assertSame('FORBIDDEN_ACTION', $p->errorCode); }
        $this->assertSame(1, ReconciliationTaskReview::count()); app(CompanyContext::class)->set($this->b);
        try { $service->show($f['task']['id']); $this->fail('La tarea pertenece a otra empresa.'); } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) { $this->assertTrue(true); }
    }
}
