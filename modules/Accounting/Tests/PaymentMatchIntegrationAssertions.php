<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, Exact};
use Modules\Accounting\Models\{Account, OpenItem, Settlement, SettlementAllocation, PaymentMatchEvent, PaymentMatchHead, JournalEntry};
use Modules\Accounting\Services\{PaymentMatchService, SettlementService, OperationService, EntryService, ReconciliationService, PaymentMatchReconciliation};
use Modules\Accounting\Support\TenantDB as DB;

trait PaymentMatchIntegrationAssertions
{
    private function paymentMatchFixture(array $payments = ['100'], array $allocations = ['40', '60'], ?string $externalId = null, int $ledgerDelayDays = 0): array
    {
        $fixture = $this->nativeSourceFixture($externalId); $fixture['filters'] = $this->reconciliationFilters($fixture);
        $this->postReconciliationTaskDocument($fixture);
        $item = OpenItem::where('source_document_id', $fixture['document']->id)->firstOrFail(); $accounts = Account::get()->keyBy('code'); $ledger = [];
        $ledgerDate = (new \DateTimeImmutable($fixture['filters']['from']))->modify("+$ledgerDelayDays days")->format('Y-m-d');
        foreach ($allocations as $original) {
            $input = ['direction' => 'receipt', 'accounting_date' => $ledgerDate, 'reference' => 'MATCH-' . Str::uuid(), 'third_party_id' => $item->third_party_id, 'cash_account_id' => $accounts['1.1.02']->id, 'currency' => 'VES', 'amount' => Exact::convert($original, '1'), 'exchange_rate' => '1', 'exchange_date' => $ledgerDate, 'exchange_source' => 'Tasa ficticia VES', 'evidence_reference' => 'Movimiento bancario ficticio', 'rate_reason' => 'Operación ficticia expresada en VES.', 'tax_review_reference' => 'Tributos revisados en este caso ficticio.', 'applications' => [['open_item_id' => $item->id, 'original_amount' => $original, 'measurement_rate' => '1']]];
            $entry = app(SettlementService::class)->prepare($input, $this->admin->id); $entry = $this->postPrepared($entry, 'match-settlement-' . Str::uuid());
            $ledger[] = ['entry' => $entry, 'allocation' => SettlementAllocation::where('journal_entry_id', $entry->id)->firstOrFail(), 'settlement' => Settlement::where('journal_entry_id', $entry->id)->firstOrFail()];
            $item = $item->fresh();
        }
        $ids = []; $globals = []; $method = ['catalog' => 'payment_method_types', 'id' => 'bank-ves', 'description' => 'Banco ficticio VES', 'collection_kind' => 'account', 'currency_type_id' => 'VES', 'bank_account_id' => 1];
        foreach ($payments as $amount) {
            $id = $this->reconciliationPayment($fixture['id'], $fixture['filters']['from'], ['payment' => $amount, 'original_amount' => $amount, 'payment_method_type_id' => 'bank-ves', 'payment_method_snapshot' => json_encode($method)]);
            $globals[] = DB::table('global_payments')->insertGetId(['payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $id, 'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 1, 'report_context' => json_encode(['version' => 2, 'method' => $method, 'currency_type_id' => 'VES', 'date' => $fixture['filters']['from'], 'direction' => 'income', 'destination_label' => 'Banco ficticio · VES'])]);
            $ids[] = $id;
        }
        return [...$fixture, 'payments' => $ids, 'globals' => $globals, 'ledger' => $ledger, 'cash_account_id' => $accounts['1.1.02']->id];
    }

    private function matchInput(int $source, string $purpose, string $ledgerId, mixed $amount, string $kind = 'sales'): array
    {
        $view = app(PaymentMatchService::class)->view($kind, $source, $purpose);
        $candidate = collect($view['candidates'])->firstWhere('id', $ledgerId); $this->assertNotNull($candidate);
        $input = ['source_hash' => $view['source']['hash'], 'ledger_id' => $ledgerId, 'ledger_version' => $candidate['version'], 'ledger_hash' => $candidate['hash'], 'amount' => D::fraction($amount), 'reason' => 'Correspondencia revisada con soporte ficticio.', 'date_difference_reason' => null];
        if ($purpose === 'cash') {
            $destination = $view['source']['snapshot']['movement_proof']['movement'];
            $input['destination_attestation'] = ['confirmed' => true, 'source_type' => $destination['destination_type'], 'source_id' => $destination['destination_id'], 'ledger_account_id' => $candidate['cash_account_id'], 'reference' => 'Estado de cuenta y destino ficticio contrastados.'];
        }
        return ['version' => $view['version'], 'input' => $input];
    }

    private function makeMatch(int $source, string $purpose, string $ledgerId, mixed $amount, ?string $key = null): array
    {
        $r = $this->matchInput($source, $purpose, $ledgerId, $amount);
        return app(PaymentMatchService::class)->decide('sales', $source, $purpose, $r['version'], 'link', $r['input'], $this->admin->id, $key ?? 'match-link-' . Str::uuid());
    }

    public function test_payment_matches_support_both_many_to_many_directions_without_financial_posting(): void
    {
        $f = $this->paymentMatchFixture(['100', '30', '70'], ['40', '60', '100']); $initial = [JournalEntry::count(), OpenItem::firstOrFail()->remaining_original, OpenItem::firstOrFail()->remaining_book];
        $this->makeMatch($f['payments'][0], 'application', $f['ledger'][0]['allocation']->id, '40');
        $this->makeMatch($f['payments'][0], 'application', $f['ledger'][1]['allocation']->id, '60');
        $this->makeMatch($f['payments'][1], 'application', $f['ledger'][2]['allocation']->id, '30');
        $this->makeMatch($f['payments'][2], 'application', $f['ledger'][2]['allocation']->id, '70');
        $view = app(PaymentMatchService::class)->view('sales', $f['payments'][0], 'application');
        $this->assertReconciliationFraction(100, $view['verified_linked']); $this->assertReconciliationFraction(0, $view['available']); $this->assertSame(['valid', 'valid'], array_column($view['links'], 'status'));
        $this->assertSame($initial, [JournalEntry::count(), OpenItem::firstOrFail()->remaining_original, OpenItem::firstOrFail()->remaining_book]); $this->assertSame(4, PaymentMatchEvent::count());
    }

    public function test_payment_matches_enforce_both_capacities_and_optimistic_reservation_versions(): void
    {
        $f = $this->paymentMatchFixture(['100', '100'], ['60', '100']); $source = $f['payments'][0]; $first = $f['ledger'][0]['allocation']->id; $second = $f['ledger'][1]['allocation']->id;
        $stale = $this->matchInput($source, 'application', $first, '60'); $this->makeMatch($source, 'application', $first, '60');
        try { app(PaymentMatchService::class)->decide('sales', $source, 'application', $stale['version'], 'link', $stale['input'], $this->admin->id, 'stale-match-' . Str::uuid()); $this->fail('Una vista anterior no reserva de nuevo.'); } catch (ApiProblem $p) { $this->assertSame('VERSION_CONFLICT', $p->errorCode); }
        foreach ([[$source, $second, '41'], [$f['payments'][1], $first, '1']] as [$payment, $ledger, $amount]) {
            try { $this->makeMatch($payment, 'application', $ledger, $amount); $this->fail('No se excede ninguno de los extremos.'); } catch (ApiProblem $p) { $this->assertSame('PAYMENT_MATCH_OVER_ALLOCATION', $p->errorCode); }
        }
        $this->assertSame(1, PaymentMatchEvent::count()); $this->assertSame(2, PaymentMatchHead::count());
    }

    public function test_payment_matches_preserve_a_periodic_residue_instead_of_equating_it_with_decimal12(): void
    {
        $f = $this->paymentMatchFixture(['0.333333333333'], ['0.333333333333']); $payment = $f['payments'][0]; $allocation = $f['ledger'][0]['allocation']->id;
        DB::table('document_payments')->where('id', $payment)->update(['calculation_snapshot' => json_encode(D::snapshot(['payment' => D::of(1)->dividedBy(3), 'original_amount' => '0.33', 'tax_amount' => '0', 'exchange_rate' => '1']))]);
        try { $this->makeMatch($payment, 'application', $allocation, D::of(1)->dividedBy(3)); $this->fail('Un tercio no cabe en la aplicación decimal anterior.'); } catch (ApiProblem $p) { $this->assertSame('PAYMENT_MATCH_OVER_ALLOCATION', $p->errorCode); }
        $this->makeMatch($payment, 'application', $allocation, '0.333333333333');
        $view = app(PaymentMatchService::class)->view('sales', $payment, 'application'); $this->assertReconciliationFraction('1/3000000000000', $view['available']);
        $this->assertFalse($view['comparison_complete']);
    }

    public function test_payment_matches_cash_requires_movement_and_exact_destination_attestation_independently_of_application(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $payment = $f['payments'][0]; $settlement = $f['ledger'][0]['settlement']->id;
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '100');
        $before = app(PaymentMatchService::class)->view('sales', $payment, 'cash'); $this->assertReconciliationFraction(0, $before['reserved']); $this->assertTrue($before['source']['eligible']);
        $request = $this->matchInput($payment, 'cash', $settlement, '100');
        foreach ([null, [...$request['input']['destination_attestation'], 'ledger_account_id' => (string) Str::uuid()]] as $attestation) {
            try { app(PaymentMatchService::class)->decide('sales', $payment, 'cash', 1, 'link', [...$request['input'], 'destination_attestation' => $attestation], $this->admin->id, 'wrong-destination-' . Str::uuid()); $this->fail('La clase banco no acredita la misma cuenta.'); } catch (ApiProblem $p) { $this->assertSame('PAYMENT_MATCH_DESTINATION_REVIEW', $p->errorCode); }
        }
        $this->makeMatch($payment, 'cash', $settlement, '100'); $view = app(PaymentMatchService::class)->view('sales', $payment, 'cash'); $this->assertReconciliationFraction(100, $view['verified_linked']);
        $service = app(ReconciliationService::class);
        $beforeRemoval = $service->show($service->capture($f['filters'], $this->admin->id, 'verified-destination-' . Str::uuid())['run_id']);
        DB::table('global_payments')->where('id', $f['globals'][0])->delete(); $view = app(PaymentMatchService::class)->view('sales', $payment, 'cash');
        $this->assertFalse($view['source']['eligible']); $this->assertSame('stale', $view['links'][0]['status']); $this->assertReconciliationFraction(100, $view['unverified_reserved']);
        $application = app(PaymentMatchService::class)->view('sales', $payment, 'application');
        $this->assertSame('valid', $application['links'][0]['status']);
        $this->assertNotSame($application['links'][0]['source_hash'], $application['links'][0]['source_current_hash']);
        $this->assertReconciliationFraction(100, $application['verified_linked']);
        $afterRemoval = $service->show($service->capture($f['filters'], $this->admin->id, 'missing-destination-' . Str::uuid())['run_id']);
        $record = collect($afterRemoval['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertTrue($record['payment_matches']['summaries']['application']['complete']);
        $this->assertNull($record['payment_matches']['summaries']['cash']['wanted']);
        $this->assertSame($beforeRemoval, $service->show($beforeRemoval['id']));
    }

    public function test_payment_matches_keep_stale_reservations_until_explicit_release_and_preserve_old_receipts(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100', '100']); $payment = $f['payments'][0]; $allocation = $f['ledger'][0]['allocation']->id; $key = 'preserved-match-' . Str::uuid();
        $original = $this->matchInput($payment, 'application', $allocation, '100'); $receipt = app(PaymentMatchService::class)->decide('sales', $payment, 'application', 1, 'link', $original['input'], $this->admin->id, $key);
        DB::table('document_payments')->where('id', $payment)->update(['payment' => '50']); $service = app(PaymentMatchService::class); $view = $service->view('sales', $payment, 'application');
        $this->assertSame('stale', $view['links'][0]['status']); $this->assertReconciliationFraction(100, $view['reserved']); $this->assertReconciliationFraction(-50, $view['available']);
        try { $this->makeMatch($payment, 'application', $f['ledger'][1]['allocation']->id, '1'); $this->fail('Las reservas obsoletas no se liberan solas.'); } catch (ApiProblem $p) { $this->assertSame('PAYMENT_MATCH_OVER_ALLOCATION', $p->errorCode); }
        $link = $view['links'][0]; $input = [...$original['input'], 'ledger_version' => $link['ledger_version'], 'link_id' => $link['id'], 'reason' => 'Desvincular la observación anterior para revisar el cambio.'];
        $release = $service->decide('sales', $payment, 'application', $view['version'], 'unlink', $input, $this->admin->id, 'release-match-' . Str::uuid());
        $this->assertSame('unlink', $release['action']); $this->assertReconciliationFraction(50, $service->view('sales', $payment, 'application')['available']);
        $this->assertSame($receipt, app(OperationService::class)->status($this->admin->id, 'payment.match.link', $key)['result']);
        $this->assertSame($receipt, $service->decide('sales', $payment, 'application', 1, 'link', $original['input'], $this->admin->id, $key));
    }

    public function test_payment_matches_detect_a_posted_reversal_but_not_a_prepared_reversal(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $payment = $f['payments'][0]; $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '100'); $service = app(PaymentMatchService::class);
        $reverse = app(EntryService::class)->prepareReversal($f['ledger'][0]['entry']->id, $f['filters']['from'], 'Reverso ficticio para comprobar la asociación.', $this->admin->id);
        $this->assertSame('valid', $service->view('sales', $payment, 'application')['links'][0]['status']);
        $this->postPrepared($reverse, 'match-reversal-' . Str::uuid()); $view = $service->view('sales', $payment, 'application');
        $this->assertSame('stale', $view['links'][0]['status']); $this->assertReconciliationFraction(100, $view['reserved']);
    }

    public function test_payment_reconciliation_shows_posted_reversals_of_settlements_from_an_earlier_cut(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']);
        $payment = $f['payments'][0];
        $ledger = $f['ledger'][0];
        $this->makeMatch($payment, 'application', $ledger['allocation']->id, '100');
        $date = \Illuminate\Support\Carbon::parse($f['filters']['from'])->addDay()->toDateString();
        $filters = [...$f['filters'], 'from' => $date, 'to' => $date];
        DB::table('document_payments')->where('id', $payment)->update(['reversed_at' => $date . ' 10:30:00']);
        $reverse = app(EntryService::class)->prepareReversal($ledger['entry']->id, $date,
            'Reverso ficticio en una fecha posterior al cobro.', $this->admin->id);
        $service = app(ReconciliationService::class);
        $capture = fn() => $service->show($service->capture($filters, $this->admin->id, 'later-reversal-' . Str::uuid())['run_id']);
        $identity = 'accounting:settlement:' . $ledger['settlement']->id;
        $before = $capture();
        $this->assertNull(collect($before['records'])->firstWhere('identity', $identity));

        $this->postPrepared($reverse, 'posted-later-reversal-' . Str::uuid());
        $earlier = $service->show($service->capture($f['filters'], $this->admin->id, 'cut-before-reversal-' . Str::uuid())['run_id']);
        $earlierSettlement = collect($earlier['records'])->firstWhere('identity', $identity);
        $this->assertSame('active', $earlierSettlement['current']['state']);
        $this->assertNull($earlierSettlement['current']['reversal_id']);
        $this->assertNull($earlierSettlement['current']['allocations'][0]['reversal_entry_id']);
        $this->assertSame(['id' => $reverse->id, 'accounting_date' => $date], $earlierSettlement['current']['reversal_after_cut']);
        $this->assertArrayNotHasKey('application_reversal', $earlierSettlement['payment_matches']['summaries']['applications'][0]['links'][0]);
        $earlierSource = collect($earlier['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertSame('reversed', $earlierSource['current']['state']);
        $this->assertArrayNotHasKey('application_reversal', $earlierSource['payment_matches']['summaries']['application']['links'][0]);
        $this->assertSame($date, $earlierSource['application_reversal_after_cut']);
        $summary = $earlierSource['payment_matches']['summaries']['application'];
        $this->assertSame('stale', $summary['links'][0]['status']);
        $this->assertFalse($summary['complete']);
        $this->assertReconciliationFraction('100', $summary['wanted']);
        $this->assertReconciliationFraction('100', $summary['reserved']);
        $this->assertReconciliationFraction('100', $summary['unverified_reserved']);
        $this->assertReconciliationFraction('100', collect($earlierSource['metrics'])->firstWhere('scope', 'payment_applications')['amounts']['applied']);
        $this->assertReconciliationFraction('100', collect($earlierSettlement['metrics'])->firstWhere('scope', 'physical_cash')['amounts']['cash']);
        $this->assertReconciliationFraction('100', collect($earlierSettlement['metrics'])->firstWhere('scope', 'payment_applications')['amounts']['applied']);
        $after = collect($capture()['records']);
        $settlement = $after->firstWhere('identity', $identity);
        $source = $after->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertSame('reversed', $settlement['current']['state']);
        $this->assertSame($reverse->id, $settlement['current']['reversal_id']);
        $this->assertSame($date, $settlement['current']['reversal_date']);
        $this->assertSame('reversed', $source['current']['state']);
        $historicalReversal = collect($settlement['metrics'])->where('scope', 'reviewed_application_reversals')->keyBy('side');
        $this->assertCount(2, $settlement['metrics']);
        $this->assertSame($date, $historicalReversal['source']['date']);
        $this->assertSame($date, $historicalReversal['accounting']['date']);
        $this->assertReconciliationFraction('-100', $historicalReversal['source']['amounts']['applied']);
        $this->assertReconciliationFraction('-100', $historicalReversal['accounting']['amounts']['applied']);
        $this->assertSame([], $source['metrics']);
        $links = $settlement['payment_matches']['summaries']['applications'][0]['links'];
        $this->assertSame(['stale'], array_column($links, 'status'));
        $this->assertSame(['document_payments:' . $payment], array_column($links, 'source_identity'));
        $evidence = ['source_date' => $date, 'ledger_date' => $date, 'ledger_reversal_id' => $reverse->id];
        $this->assertSame($evidence, $links[0]['application_reversal']);
        $this->assertSame($evidence, $source['payment_matches']['summaries']['application']['links'][0]['application_reversal']);

        DB::table('document_payments')->where('id', $payment)->update(['payment' => '99']);
        $changed = collect($capture()['records'])->firstWhere('identity', $identity);
        $this->assertArrayNotHasKey('application_reversal', $changed['payment_matches']['summaries']['applications'][0]['links'][0]);
    }

    public function test_payment_reconciliation_preserves_each_partial_reversed_link_separately(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['40', '60']);
        $payment = $f['payments'][0];
        foreach ($f['ledger'] as $index => $ledger) {
            $this->makeMatch($payment, 'application', $ledger['allocation']->id, $index === 0 ? '40' : '60');
        }
        $date = \Illuminate\Support\Carbon::parse($f['filters']['from'])->addDay()->toDateString();
        DB::table('document_payments')->where('id', $payment)->update(['reversed_at' => $date . ' 10:30:00']);
        $entryService = app(EntryService::class);
        $reversal = $entryService->prepareReversal($f['ledger'][0]['entry']->id, $date, 'Reverso ficticio de la primera aplicación.', $this->admin->id);
        $this->postPrepared($reversal, 'first-partial-reversal-' . Str::uuid());
        $service = app(ReconciliationService::class);
        $run = $service->capture([...$f['filters'], 'from' => $date, 'to' => $date], $this->admin->id, 'partial-reversal-cut-' . Str::uuid());
        $cut = $service->show($run['run_id']);
        $record = collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $application = $record['payment_matches']['summaries']['application'];
        $byAllocation = collect($application['links'])->keyBy('ledger_identity');
        $first = $byAllocation['allocation:' . $f['ledger'][0]['allocation']->id];
        $second = $byAllocation['allocation:' . $f['ledger'][1]['allocation']->id];
        $this->assertSame($reversal->id, $first['application_reversal']['ledger_reversal_id']);
        $this->assertReconciliationFraction(40, $first['application_reversal']['linked_amount']);
        $this->assertSame('VES', $first['application_reversal']['currency']);
        $this->assertArrayNotHasKey('application_reversal', $second);
        $this->assertReconciliationFraction(100, $application['reserved']);
        $this->assertFalse($application['complete']);
        $this->assertSame([], $record['metrics']);
        $settlement = collect($cut['records'])->firstWhere('identity', 'accounting:settlement:' . $f['ledger'][0]['settlement']->id);
        $partialReversal = collect($settlement['metrics'])->where('scope', 'reviewed_application_reversals')->keyBy('side');
        $this->assertCount(2, $settlement['metrics']);
        $this->assertReconciliationFraction('-40', $partialReversal['source']['amounts']['applied']);
        $this->assertReconciliationFraction('-40', $partialReversal['accounting']['amounts']['applied']);
    }

    /** @dataProvider cashReversalDestinations */
    public function test_payment_reconciliation_cotes_cash_reversal_from_published_treasury_evidence(bool $changeDestination): void
    {
        $f = $this->paymentMatchFixture([], ['100'], (string) Str::uuid());
        $stream = app(\Modules\Accounting\Services\NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $date = $f['filters']['from'];
        [$payment, $movement] = DB::transaction(function () use ($f, $date) {
            $method = ['catalog' => 'payment_method_types', 'id' => 'bank-ves', 'collection_kind' => 'account',
                'currency_type_id' => 'VES', 'bank_account_id' => 1];
            $payment = $this->reconciliationPayment($f['id'], $date, [
                'change' => '0', 'payment_method_type_id' => 'bank-ves', 'payment_method_snapshot' => json_encode($method),
            ]);
            $movement = DB::table('global_payments')->insertGetId([
                'payment_id' => $payment, 'payment_type' => \App\Models\Tenant\DocumentPayment::class,
                'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 1,
                'report_context' => json_encode(['version' => 2, 'method' => $method, 'currency_type_id' => 'VES',
                    'date' => $date, 'direction' => 'income']),
            ]);
            return [$payment, $movement];
        });
        $settlement = $f['ledger'][0]['settlement'];
        $this->makeMatch($payment, 'cash', $settlement->id, '100');
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '100');
        $reversalDate = \Illuminate\Support\Carbon::parse($date)->addDay()->toDateString();
        if ($changeDestination) {
            DB::table('global_payments')->where('id', $movement)->update(['destination_id' => 2]);
        }
        DB::table('document_payments')->where('id', $payment)->update(['reversed_at' => $reversalDate . ' 10:30:00']);
        $entry = app(EntryService::class)->prepareReversal($f['ledger'][0]['entry']->id, $reversalDate,
            'Reverso de caja ficticio para conciliación.', $this->admin->id);
        $this->postPrepared($entry, 'cash-evidence-reversal-' . Str::uuid());
        $service = app(ReconciliationService::class);
        $filters = [...$f['filters'], 'from' => $reversalDate, 'to' => $reversalDate];
        $capture = fn() => $service->show($service->capture($filters, $this->admin->id, 'cash-cut-' . Str::uuid())['run_id']);
        $links = fn($cut) => collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment)
            ['payment_matches']['summaries']['cash']['links'];
        \Illuminate\Support\Facades\Date::setTestNow(\Illuminate\Support\Carbon::parse($reversalDate . ' 12:00:00', 'America/Caracas'));
        $invoice = (array) DB::table('documents')->where('id', $f['id'])->first();
        unset($invoice['id']);
        $secondId = DB::table('documents')->insertGetId(array_replace($invoice, [
            'number' => $invoice['number'] + 1, 'external_id' => (string) Str::uuid(),
            'date_of_issue' => $reversalDate,
        ]));
        $received = app(\Modules\Accounting\Services\SabSourceReader::class)->receive('sales', $secondId, $this->admin->id);
        $before = $capture();
        $this->assertArrayNotHasKey('cash_reversal', $links($before)[0]);
        $task = collect($before['tasks'])->firstWhere('source_identity', 'documents:' . $secondId);
        $reviewFixture = ['run' => $before, 'task' => $task];
        $tasks = app(\Modules\Accounting\Services\ReconciliationTaskService::class);
        $review = $tasks->decide($task['id'], 1, 'review', $this->taskReviewInput($reviewFixture),
            $this->admin->id, 'reversal-coverage-review-' . Str::uuid());
        $this->postReconciliationTaskDocument(array_replace($f, [
            'id' => $secondId, 'document' => $received['data'], 'filters' => $filters,
        ]));
        $stream->publish(100, $epoch);
        $cut = $capture();
        $kind = \Modules\Accounting\Services\NativeSalesPaymentEvidence::KIND;
        $historical = collect($cut['records'])->first(fn($record) =>
            ($record[$kind]['payment_id'] ?? null) === (string) $payment &&
            isset($record[$kind]['document_application_reversal']));
        $this->assertNotNull($historical);
        $this->assertSame([], $historical['issues']);
        $this->assertNull($historical['task_id']);
        $nativeApplication = collect($cut['manifest']['groups'])->firstWhere('scope', 'native_application_reversals');
        $this->assertSame(1, $nativeApplication['sides']['source']['count']);
        $this->assertReconciliationFraction('-100', $nativeApplication['sides']['source']['amounts']['applied']['total']);
        $reviewedApplication = collect($cut['manifest']['groups'])->firstWhere('scope', 'reviewed_application_reversals');
        foreach (['source', 'accounting'] as $side) {
            $this->assertSame(1, $reviewedApplication['sides'][$side]['count']);
            $this->assertReconciliationFraction('-100', $reviewedApplication['sides'][$side]['amounts']['applied']['total']);
        }
        $confirmed = $tasks->decide($task['id'], 2, 'confirm', $this->taskConfirmInput($reviewFixture, $review, $cut),
            $this->admin->id, 'reversal-coverage-confirm-' . Str::uuid());
        $this->assertSame('confirmed', $confirmed['status']);
        if ($changeDestination) {
            $this->assertArrayNotHasKey('cash_reversal', $links($cut)[0]);
            return;
        }
        $proved = $links($cut)[0]['cash_reversal'];
        $this->assertSame($entry->id, $proved['ledger_reversal_id']);
        $this->assertSame(1, $cut['manifest']['coverage']['payment_reversals']['matched']['sales']['cash']);
        $this->assertReconciliationFraction(100, $proved['linked_amount']);
        $this->assertSame('VES', $proved['currency']);
        $groups = collect($cut['manifest']['groups']);
        $verifiedReversals = $groups->firstWhere('scope', 'reviewed_cash_reversals');
        $this->assertSame($reversalDate, $verifiedReversals['date']);
        foreach (['source', 'accounting'] as $side) {
            $this->assertSame(1, $verifiedReversals['sides'][$side]['count']);
            $this->assertReconciliationFraction('-100', $verifiedReversals['sides'][$side]['amounts']['cash']['total']);
        }
        $this->assertNull(collect($before['manifest']['groups'])->firstWhere('scope', 'reviewed_cash_reversals'));
        $this->assertSame($proved, collect($cut['records'])->firstWhere('identity', 'accounting:settlement:' . $settlement->id)
            ['payment_matches']['summaries']['cash']['links'][0]['cash_reversal']);
    }

    public static function cashReversalDestinations(): array
    {
        return ['destino conservado' => [false], 'destino modificado' => [true]];
    }

    public function test_payment_match_history_is_immutable_and_altering_its_head_cannot_invent_available_capacity(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $receipt = $this->makeMatch($f['payments'][0], 'application', $f['ledger'][0]['allocation']->id, '100');
        try { DB::table('accounting_payment_match_events')->where('id', $receipt['event_id'])->delete(); $this->fail('El historial no se elimina.'); } catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
        DB::table('accounting_payment_match_heads')->where('endpoint_key', 'source:document_payments:' . $f['payments'][0])->update(['reserved' => json_encode(D::fraction(0))]);
        try { app(PaymentMatchService::class)->view('sales', $f['payments'][0], 'application'); $this->fail('Una proyección aislada no libera dinero.'); } catch (ApiProblem $p) { $this->assertSame('PAYMENT_MATCH_INTEGRITY', $p->errorCode); }
    }

    public function test_payment_match_reconciliation_freezes_empty_partial_complete_and_released_prefixes(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $payment = $f['payments'][0]; $service = app(ReconciliationService::class);
        $capture = fn() => $service->show($service->capture($f['filters'], $this->admin->id, 'match-cut-' . Str::uuid())['run_id']);
        $record = fn($cut) => collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $empty = $capture(); $this->assertFalse($record($empty)['payment_matches']['summaries']['application']['complete']);
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '40');
        $partial = $capture(); $this->assertReconciliationFraction(60, $record($partial)['payment_matches']['summaries']['application']['remaining']);
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '60');
        $applied = $capture(); $this->assertNotContains('payment_accounting_link_missing', $record($applied)['issues']); $this->assertContains('payment_cash_link_missing', $record($applied)['issues']);
        $this->makeMatch($payment, 'cash', $f['ledger'][0]['settlement']->id, '100');
        $complete = $capture(); $this->assertSame([], $record($complete)['issues']); $this->assertFalse($complete['manifest']['comparison_complete']);
        $view = app(PaymentMatchService::class)->view('sales', $payment, 'application'); $link = $view['links'][0];
        $input = ['source_hash' => $link['source_hash'], 'ledger_id' => substr($link['ledger_identity'], 11), 'ledger_hash' => $link['ledger_hash'], 'ledger_version' => $link['ledger_version'], 'amount' => $link['amount'], 'link_id' => $link['id'], 'reason' => 'Desvinculación ficticia para conservar el corte anterior.', 'date_difference_reason' => $link['date_difference_reason']];
        app(PaymentMatchService::class)->decide('sales', $payment, 'application', $view['version'], 'unlink', $input, $this->admin->id, 'match-release-' . Str::uuid());
        $released = $capture(); $this->assertReconciliationFraction(40, $record($released)['payment_matches']['summaries']['application']['remaining']);
        foreach ([$empty, $partial, $applied, $complete] as $old) { $this->assertSame($old, $service->show($old['id'])); }
    }

    public function test_payment_match_cut_excludes_a_link_posted_after_the_cut_end(): void
    {
        $fixture = $this->paymentMatchFixture(['100'], ['100'], null, 1);
        $payment = $fixture['payments'][0];
        $allocation = $fixture['ledger'][0]['allocation'];
        $request = $this->matchInput($payment, 'application', $allocation->id, '100');
        $request['input']['date_difference_reason'] = 'Asiento de prueba registrado al día siguiente.';
        app(PaymentMatchService::class)->decide('sales', $payment, 'application', $request['version'], 'link',
            $request['input'], $this->admin->id, 'late-payment-link-' . Str::uuid());
        $service = app(ReconciliationService::class);
        $capture = fn ($to) => $service->show($service->capture([...$fixture['filters'], 'to' => $to],
            $this->admin->id, 'late-payment-cut-' . Str::uuid())['run_id']);
        $summary = fn ($cut) => collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment)
            ['payment_matches']['summaries']['application'];
        $before = $capture($fixture['filters']['from']);
        $early = $summary($before);
        $this->assertSame('outside_cut', $early['links'][0]['status']);
        $issues = collect($before['records'])->firstWhere('identity', 'document_payments:' . $payment)['issues'];
        $this->assertContains('payment_link_outside_cut', $issues);
        $this->assertNotContains('payment_links_need_review', $issues);
        $this->assertReconciliationFraction('0', $early['verified_linked']);
        $this->assertReconciliationFraction('100', $early['reserved']);
        $this->assertFalse($early['complete']);
        $later = $summary($capture($fixture['ledger'][0]['entry']->accounting_date->toDateString()));
        $this->assertSame('valid', $later['links'][0]['status']);
        $this->assertTrue($later['complete']);
        $this->assertSame($before, $service->show($before['id']));
    }

    public function test_payment_match_reconciliation_preserves_stale_reservations_and_detects_incomplete_frozen_evidence(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $payment = $f['payments'][0]; $service = app(ReconciliationService::class);
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '100');
        DB::table('document_payments')->where('id', $payment)->update(['payment' => '50']);
        $cut = $service->show($service->capture($f['filters'], $this->admin->id, 'stale-link-cut-' . Str::uuid())['run_id']);
        $records = $cut['records']; $i = array_search('document_payments:' . $payment, array_column($records, 'identity'), true); $group = $records[$i]['payment_matches']['summaries']['application'];
        $this->assertReconciliationFraction(100, $group['unverified_reserved']); $this->assertReconciliationFraction(0, $group['verified_linked']); $this->assertContains('payment_links_need_review', $records[$i]['issues']);
        foreach (['links', 'head_ref', 'complete'] as $damage) {
            $changed = $records;
            if ($damage === 'links') { $changed[$i]['payment_matches']['summaries']['application']['links'] = []; }
            elseif ($damage === 'head_ref') { $changed[$i]['payment_matches']['summaries']['application']['head_ref']['version'] = 1; }
            else { $changed[$i]['payment_matches']['summaries']['application']['complete'] = true; }
            try { DB::readSnapshot(fn() => app(PaymentMatchReconciliation::class)->verify($changed)); $this->fail('Una evaluación parcial no verifica el corte.'); } catch (ApiProblem $p) { $this->assertSame('PAYMENT_MATCH_INTEGRITY', $p->errorCode); }
        }
        $this->assertSame($cut, $service->show($cut['id']));
    }

    public function test_payment_match_reconciliation_keeps_periodic_residuals_and_separate_physical_gaps(): void
    {
        $f = $this->paymentMatchFixture(['0.333333333333'], ['0.333333333333']); $payment = $f['payments'][0];
        DB::table('document_payments')->where('id', $payment)->update(['calculation_snapshot' => json_encode(D::snapshot(['payment' => D::of(1)->dividedBy(3), 'original_amount' => '0.33', 'tax_amount' => '0', 'exchange_rate' => '1']))]);
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '0.333333333333');
        $service = app(ReconciliationService::class); $cut = $service->show($service->capture($f['filters'], $this->admin->id, 'periodic-cut-' . Str::uuid())['run_id']);
        $record = collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment); $summaries = $record['payment_matches']['summaries'];
        $this->assertReconciliationFraction('1/3000000000000', $summaries['application']['remaining']); $this->assertFalse($summaries['application']['complete']); $this->assertFalse($summaries['cash']['complete']);
        $this->assertContains('payment_accounting_link_missing', $record['issues']); $this->assertContains('payment_cash_link_missing', $record['issues']); $this->assertNotNull($record['task_id']);
    }

    public function test_payment_match_reconciliation_keeps_a_disappeared_linked_payment_unknown_and_reserved(): void
    {
        $f = $this->paymentMatchFixture(['100'], ['100']); $payment = $f['payments'][0]; $service = app(ReconciliationService::class);
        $this->makeMatch($payment, 'application', $f['ledger'][0]['allocation']->id, '100');
        $old = $service->show($service->capture($f['filters'], $this->admin->id, 'before-vanish-' . Str::uuid())['run_id']);
        DB::table('document_payments')->where('id', $payment)->delete();
        $cut = $service->show($service->capture($f['filters'], $this->admin->id, 'after-vanish-' . Str::uuid())['run_id']);
        $record = collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment); $application = $record['payment_matches']['summaries']['application'];
        $this->assertNull($record['current']); $this->assertNull($application['wanted']); $this->assertFalse($application['complete']); $this->assertReconciliationFraction(100, $application['unverified_reserved']);
        $this->assertContains('source_payment_unavailable', $record['issues']); $this->assertContains('payment_links_need_review', $record['issues']); $this->assertNotContains('payment_cash_link_missing', $record['issues']); $this->assertNotContains('payment_accounting_link_missing', $record['issues']);
        $this->assertSame($old, $service->show($old['id']));
    }

    private function supplierPaymentMatchFixture(bool $withHistory = false): array
    {
        $f = $this->nativeSourceFixture(); $date = $f['config']['input']['issue_date']; $native = (array) DB::table('documents')->where('id', $f['id'])->first(); unset($native['id']);
        $native['supplier'] = $native['customer']; unset($native['customer'], $native['issuer']); $purchase = DB::table('purchases')->insertGetId($native);
        $epoch = $withHistory ? app(\Modules\Accounting\Services\NativeChangeStream::class)->activate()['epoch'] : null;
        $review = $this->accreditPurchaseFixture($purchase);
        $doc = app(\Modules\Accounting\Services\SabSourceReader::class)->receive('purchases', $purchase, $this->admin->id)['data'];
        $documents = app(\Modules\Accounting\Services\DocumentService::class); $accounts = Account::get()->keyBy('code');
        $doc = $documents->validate($doc->id, $doc->version, ['source_confirmed' => true, 'tax_components' => $f['config']['input']['tax_components']], $this->admin->id);
        $invoice = $this->postPrepared($documents->propose($doc->id, $doc->version, $date, ['counterparty' => $accounts['2.1.01']->id, 'base' => $accounts['6.1']->id, 'vat' => $accounts['1.1.04']->id, 'rounding' => $accounts['6.4']->id], $this->admin->id), 'purchase-document-' . Str::uuid());
        $item = OpenItem::where('source_document_id', $doc->id)->firstOrFail();
        $entry = $this->postPrepared(app(SettlementService::class)->prepare(['direction' => 'payment', 'accounting_date' => $date, 'reference' => 'MATCH-PROVEEDOR', 'third_party_id' => $item->third_party_id, 'cash_account_id' => $accounts['1.1.02']->id, 'currency' => 'VES', 'amount' => '100', 'exchange_rate' => '1', 'exchange_date' => $date, 'exchange_source' => 'Tasa ficticia VES', 'evidence_reference' => 'Pago bancario ficticio', 'rate_reason' => 'Supuesto ficticio expresado en VES.', 'tax_review_reference' => 'Tributos ficticios revisados para este caso.', 'applications' => [['open_item_id' => $item->id, 'original_amount' => '100', 'measurement_rate' => '1']]], $this->admin->id), 'purchase-settlement-' . Str::uuid());
        [$payment, $movement] = DB::transaction(function () use ($purchase, $date) {
            $payment = DB::table('purchase_payments')->insertGetId(['purchase_id' => $purchase, 'date_of_payment' => $date, 'payment' => '100', 'payment_method_type_id' => 'bank-ves', 'reference' => 'Pago ficticio de proveedor']);
            $method = ['catalog' => 'payment_method_types', 'id' => 'bank-ves', 'collection_kind' => 'account', 'currency_type_id' => 'VES', 'bank_account_id' => 1];
            $movement = DB::table('global_payments')->insertGetId(['payment_type' => \App\Models\Tenant\PurchasePayment::class, 'payment_id' => $payment, 'destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 1, 'report_context' => json_encode(['version' => 2, 'method' => $method, 'currency_type_id' => 'VES', 'date' => $date, 'direction' => 'egress', 'destination_label' => 'Banco ficticio VES'])]);
            return [$payment, $movement];
        });
        return compact('purchase', 'payment', 'movement', 'doc', 'invoice', 'entry', 'item', 'date', 'review', 'epoch');
    }

    public function test_purchase_documentary_reversal_matches_without_a_cash_reversal(): void
    {
        $f = $this->supplierPaymentMatchFixture(true);
        DB::getSchemaBuilder()->table('purchases', function ($table) {
            $table->boolean('total_canceled')->default(false);
        });
        $stream = app(\Modules\Accounting\Services\NativeChangeStream::class);
        $stream->publish(100, $f['epoch']);
        $settlement = Settlement::where('journal_entry_id', $f['entry']->id)->sole();
        $allocation = SettlementAllocation::where('journal_entry_id', $f['entry']->id)->sole();
        $application = $this->matchInput($f['payment'], 'application', $allocation->id, '100', 'purchases');
        app(PaymentMatchService::class)->decide('purchases', $f['payment'], 'application', $application['version'], 'link',
            $application['input'], $this->admin->id, 'purchase-documentary-reversal-match-' . Str::uuid());

        $day = \Illuminate\Support\Carbon::parse($f['date'], 'America/Caracas')->addDay()->setHour(12);
        \Illuminate\Support\Facades\Date::setTestNow($day);
        $date = $day->toDateString();
        DB::table('global_payments')->where('id', $f['movement'])->delete();
        app(\Modules\Accounting\Services\NativePurchasePaymentRemoval::class)->remove($f['payment']);
        $stream->publish(100, $f['epoch']);
        $service = app(ReconciliationService::class);
        $capture = fn() => $service->show($service->capture(['from' => $date, 'to' => $date],
            $this->admin->id, 'purchase-documentary-reversal-cut-' . Str::uuid())['run_id']);
        $historyRow = fn($cut) => collect($cut['records'])->where('kind', 'native_purchase_payment_history')->sole();
        $before = $capture();
        $record = $historyRow($before);
        $history = $record['native_purchase_payment_history'];
        $this->assertSame($date, $history['document_application_reversal']['date']);
        $this->assertSame('VES', $history['document_application_reversal']['currency']);
        $this->assertArrayNotHasKey('treasury_reversal', $history);
        $this->assertSame(['native_application_reversal_requires_review'], $record['issues']);

        $entries = app(EntryService::class);
        $reversal = $this->postPrepared($entries->prepareReversal($f['entry']->id, $date,
            'Reverso documental ficticio.', $this->admin->id), 'purchase-documentary-reversal-' . Str::uuid());
        $cut = $capture();
        $this->assertSame([], $historyRow($cut)['issues']);
        $payment = collect($cut['records'])->firstWhere('identity', 'accounting:settlement:' . $settlement->id);
        $proof = $payment['payment_matches']['summaries']['applications'][0]['links'][0]['application_reversal'];
        $this->assertSame($reversal->id, $proof['ledger_reversal_id']);
        $this->assertSame($history['document_application_reversal']['event_id'], $proof['history_event_id']);
        $this->assertSame(['cash' => 0, 'application' => 1], $cut['manifest']['coverage']['payment_reversals']['matched']['purchases']);
        $this->assertSame($before, $service->show($before['id']));
    }

    public function test_purchase_cash_reversal_is_compared_with_the_posted_reversal_in_its_period(): void
    {
        $f = $this->supplierPaymentMatchFixture(true);
        $settlement = Settlement::where('journal_entry_id', $f['entry']->id)->sole();
        $match = $this->matchInput($f['payment'], 'cash', $settlement->id, '100', 'purchases');
        app(PaymentMatchService::class)->decide('purchases', $f['payment'], 'cash', $match['version'], 'link',
            $match['input'], $this->admin->id, 'purchase-reversal-match-' . Str::uuid());
        $allocation = SettlementAllocation::where('journal_entry_id', $f['entry']->id)->sole();
        $application = $this->matchInput($f['payment'], 'application', $allocation->id, '100', 'purchases');
        app(PaymentMatchService::class)->decide('purchases', $f['payment'], 'application', $application['version'], 'link',
            $application['input'], $this->admin->id, 'purchase-application-reversal-match-' . Str::uuid());

        $service = app(ReconciliationService::class);
        $paymentDay = ['from' => $f['date'], 'to' => $f['date']];
        $settled = $service->show($service->capture($paymentDay, $this->admin->id,
            'purchase-before-reversal-cut-' . Str::uuid())['run_id']);
        $nativePayment = collect($settled['records'])->firstWhere('identity', 'purchase_payments:' . $f['payment']);
        $bookPayment = collect($settled['records'])->firstWhere('identity', 'accounting:settlement:' . $settlement->id);
        $this->assertReconciliationFraction('1060', D::fraction($f['item']->fresh()->remaining_original));
        $this->assertTrue($nativePayment['payment_matches']['summaries']['application']['complete']);
        $this->assertTrue($nativePayment['payment_matches']['summaries']['cash']['complete']);
        $this->assertTrue($bookPayment['payment_matches']['summaries']['applications'][0]['complete']);
        $this->assertTrue($bookPayment['payment_matches']['summaries']['cash']['complete']);
        $this->assertNotContains('payment_accounting_link_missing', $nativePayment['issues']);
        $this->assertNotContains('payment_cash_link_missing', $nativePayment['issues']);
        $this->assertReconciliationFraction('100',
            $nativePayment['payment_matches']['summaries']['application']['verified_linked']);
        $this->assertReconciliationFraction('100',
            $nativePayment['payment_matches']['summaries']['cash']['verified_linked']);
        $reversalDate = (new \DateTimeImmutable($f['date']))->modify('+1 day')->format('Y-m-d');
        DB::transaction(function () use ($f, $reversalDate) {
            $movement = DB::table('global_payments')->where('id', $f['movement']);
            $context = json_decode($movement->value('report_context'), true, 512, JSON_THROW_ON_ERROR);
            $context['reversal'] = ['date' => $reversalDate . ' 10:00:00', 'reason' => 'Reverso comercial ficticio.',
                'amounts' => D::snapshot(['amount' => '100', 'principal' => '100', 'tax' => '0'])];
            $movement->update(['report_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
            DB::table('purchase_payments')->where('id', $f['payment'])->delete();
        });
        $balanceBefore = D::of($f['item']->fresh()->remaining_original);
        $entries = app(EntryService::class);
        $reversal = $this->postPrepared($entries->prepareReversal($f['entry']->id, $reversalDate,
            'Reverso contable ficticio.', $this->admin->id), 'purchase-cash-reversal-' . Str::uuid());
        $this->assertTrue(D::of($f['item']->fresh()->remaining_original)->isEqualTo($balanceBefore->plus(100)));
        $this->assertSame($settled, $service->show($settled['id']));
        $filters = ['from' => $reversalDate, 'to' => $reversalDate];
        $capture = fn() => $service->show($service->capture($filters, $this->admin->id, 'purchase-reversal-cut-' . Str::uuid())['run_id']);
        $link = fn ($cut) => collect($cut['records'])->firstWhere('identity', 'accounting:settlement:' . $settlement->id)
            ['payment_matches']['summaries']['cash']['links'][0];
        $applicationLink = fn ($cut) => collect($cut['records'])->firstWhere('identity', 'accounting:settlement:' . $settlement->id)
            ['payment_matches']['summaries']['applications'][0]['links'][0];
        $pending = $capture();
        $this->assertArrayNotHasKey('cash_reversal', $link($pending));
        $this->assertArrayNotHasKey('application_reversal', $applicationLink($pending));
        app(\Modules\Accounting\Services\NativeChangeStream::class)->publish(100, $f['epoch']);
        $cut = $capture();
        $matchedLink = $link($cut);
        $proof = $matchedLink['cash_reversal'];
        $history = collect($cut['records'])->first(fn($record) =>
            ($record['native_purchase_payment_history']['treasury_reversal']['event_id'] ?? null) === $proof['history_event_id']);
        $this->assertSame([[
            'match_event_id' => $matchedLink['id'], 'accounting_identity' => 'accounting:settlement:' . $settlement->id, ...$proof,
        ]], $history['purchase_cash_reversal_comparisons']);
        $this->assertSame([], $history['metrics']);
        $comparedApplication = $applicationLink($cut)['application_reversal'];
        $this->assertEquals($proof, $comparedApplication);
        $applicationTotals = collect($cut['manifest']['groups'])->firstWhere('scope', 'reviewed_application_reversals');
        $this->assertSame('purchases', $applicationTotals['source_kind']);
        $this->assertSame($reversalDate, $applicationTotals['date']);
        foreach (['source', 'accounting'] as $side) {
            $this->assertSame(1, $applicationTotals['sides'][$side]['count']);
            $this->assertReconciliationFraction('-100', $applicationTotals['sides'][$side]['amounts']['applied']['total']);
        }
        $this->assertSame(['cash' => 1, 'application' => 1], $cut['manifest']['coverage']['payment_reversals']['matched']['purchases']);
        $this->assertSame(['cash' => 0, 'application' => 0], $pending['manifest']['coverage']['payment_reversals']['matched']['purchases']);
        $this->assertSame($reversal->id, $proof['ledger_reversal_id']);
        $this->assertSame($reversalDate, $proof['source_date']);
        $this->assertSame('VES', $proof['currency']);
        $this->assertReconciliationFraction('100', $proof['linked_amount']);
    }

    public function test_payment_matches_support_supplier_applications_and_proven_outgoing_cash_separately(): void
    {
        ['payment' => $payment, 'entry' => $entry, 'item' => $item] = $this->supplierPaymentMatchFixture();
        $service = app(PaymentMatchService::class); $initial = [JournalEntry::count(), $item->fresh()->remaining_original, $item->fresh()->remaining_book];
        foreach (['application' => SettlementAllocation::where('journal_entry_id', $entry->id)->firstOrFail()->id, 'cash' => Settlement::where('journal_entry_id', $entry->id)->firstOrFail()->id] as $purpose => $ledger) {
            $r = $this->matchInput($payment, $purpose, $ledger, '100', 'purchases'); $service->decide('purchases', $payment, $purpose, $r['version'], 'link', $r['input'], $this->admin->id, 'supplier-match-' . Str::uuid());
            $view = $service->view('purchases', $payment, $purpose); $this->assertReconciliationFraction(100, $view['verified_linked']); $this->assertSame('payment', $view['links'][0]['direction']);
            if ($purpose === 'application') { $this->assertCount(0, $service->view('purchases', $payment, 'cash')['links']); }
        }
        $this->assertSame($initial, [JournalEntry::count(), $item->fresh()->remaining_original, $item->fresh()->remaining_book]);
    }

    public function test_purchase_payment_parent_is_rechecked_after_the_purchase_head_is_locked(): void
    {
        ['purchase' => $purchase, 'payment' => $payment, 'entry' => $entry] = $this->supplierPaymentMatchFixture();
        $allocation = SettlementAllocation::where('journal_entry_id', $entry->id)->firstOrFail();
        $request = $this->matchInput($payment, 'application', $allocation->id, '100', 'purchases');
        $copy = (array) DB::table('purchases')->where('id', $purchase)->first();
        unset($copy['id']);
        $copy['external_id'] = (string) Str::uuid();
        $other = DB::table('purchases')->insertGetId($copy);
        app('config')->set('database.connections.purchase_payment_writer', DB::getConfig());
        $writer = app('db')->connection('purchase_payment_writer');
        $original = DB::getEventDispatcher();
        $events = new \Illuminate\Events\Dispatcher(app());
        $changed = false;
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($event) use ($writer, $payment, $other, &$changed) {
            if (!$changed && str_contains($event->sql, 'accounting_purchase_claim_heads') && str_contains($event->sql, 'for update')) {
                $changed = true;
                $writer->table('purchase_payments')->where('id', $payment)->update(['purchase_id' => $other]);
            }
        });
        DB::setEventDispatcher($events);
        try {
            app(PaymentMatchService::class)->decide('purchases', $payment, 'application', $request['version'], 'link', $request['input'], $this->admin->id, 'purchase-match-race-' . Str::uuid());
            $this->fail('El bloqueo de la compra anterior no reserva la compra reasignada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('PURCHASE_ATTRIBUTION_REQUIRED', $problem->errorCode);
        } finally {
            DB::setEventDispatcher($original);
            app('db')->purge('purchase_payment_writer');
        }
        $this->assertTrue($changed);
        $this->assertSame($other, DB::table('purchase_payments')->where('id', $payment)->value('purchase_id'));
        $this->assertSame(0, PaymentMatchEvent::count());
        $this->assertSame(0, PaymentMatchHead::count());
    }
}
