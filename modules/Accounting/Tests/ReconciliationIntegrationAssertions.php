<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{ReconciliationRun, ReconciliationPage, ReconciliationTask, SourceDocument, SourceVersion, JournalEntry};
use Modules\Accounting\Services\{ReconciliationService, SabSourceReader, OperationService};
use Modules\Accounting\Support\TenantDB as DB;

trait ReconciliationIntegrationAssertions
{
    private function reconciliationFilters(array $fixture): array
    {
        return ['from' => $fixture['config']['input']['issue_date'], 'to' => $fixture['config']['input']['issue_date']];
    }

    private function reconciliationPayment(int $document, string $date, array $extra = []): int
    {
        return DB::table('document_payments')->insertGetId(array_replace(['document_id' => $document, 'date_of_payment' => $date, 'payment' => '100', 'original_amount' => '100', 'tax_amount' => '0', 'currency_type_id' => 'VES', 'exchange_rate' => '1', 'reference' => 'Cobro ficticio', 'payment_method_snapshot' => '{}'], $extra));
    }

    private function reconciliationReceiptMovement(int $paymentId, string $date, string $currency = 'VES'): int
    {
        $method = ['catalog' => 'payment_method_types', 'id' => 'cash-' . $currency, 'collection_kind' => 'cash',
            'currency_type_id' => $currency, 'cash_currency_type_id' => $currency];
        DB::table('document_payments')->where('id', $paymentId)->update(['payment_method_type_id' => $method['id']]);
        return DB::table('global_payments')->insertGetId([
            'payment_type' => \App\Models\Tenant\DocumentPayment::class, 'payment_id' => $paymentId,
            'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 9, 'cash_session_id' => 9,
            'report_context' => json_encode(['version' => 2, 'method' => $method, 'currency_type_id' => $currency,
                'date' => $date, 'direction' => 'income'], JSON_THROW_ON_ERROR),
        ]);
    }

    private function assertReconciliationFraction(mixed $expected, mixed $actual): void
    {
        $this->assertIsArray($actual); $this->assertCount(2, $actual);
        // MySQL may reorder object keys. D validates string numerator and
        // denominator; normalized equality never permits a rounded tolerance.
        $this->assertSame(D::fraction($expected), D::fraction($actual));
    }

    public static function ambiguousReconciliationMethods(): array { return [[null], ['[]'], ['"sin procedencia"']]; }

    public static function saleNoteReversalCuts(): array
    {
        return ['complete lineage' => [false], 'reversal on a later day' => [true]];
    }

    /** @dataProvider saleNoteReversalCuts */
    public function test_reconciliation_preserves_a_sale_note_that_loses_attribution(bool $laterReversal): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $schema = DB::getSchemaBuilder();
        $addedSaleNoteColumn = !$schema->hasColumn('documents', 'sale_note_id');
        if ($addedSaleNoteColumn) {
            $schema->table('documents', fn($table) => $table->unsignedInteger('sale_note_id')->nullable());
        }
        $addedRelated = !$schema->hasColumn('documents', 'sale_notes_relateds');
        if ($addedRelated) {
            $schema->table('documents', fn($table) => $table->json('sale_notes_relateds')->nullable());
        }
        $schema->create('persons', function ($table) {
            $table->increments('id');
            $table->string('number');
        });
        $schema->create('quotations', function ($table) {
            $table->increments('id');
            $table->date('date_of_issue');
        });
        $schema->create('sale_notes', function ($table) {
            $table->increments('id');
            $table->uuid('external_id');
            $table->unsignedInteger('document_id')->nullable();
            $table->string('issuer_rif')->nullable();
            $table->unsignedInteger('quotation_id')->nullable();
            $table->date('date_of_issue');
            $table->string('series');
            $table->unsignedInteger('number');
            $table->string('state_type_id');
            $table->string('currency_type_id');
            $table->string('document_type_id')->default('80');
            $table->unsignedInteger('customer_id')->default(23);
            $table->json('customer')->nullable();
            $table->decimal('exchange_rate_sale', 38, 12);
            $table->decimal('total_value', 38, 12);
            $table->decimal('total_igv', 38, 12);
            $table->decimal('total_taxes', 38, 12);
            $table->decimal('total', 38, 12);
            $table->decimal('total_payable', 38, 12)->nullable();
            $table->json('calculation_snapshot')->nullable();
        });
        foreach (['quotation_payments' => 'quotation_id', 'sale_note_payments' => 'sale_note_id'] as $name => $parent) {
            $schema->create($name, function ($table) use ($parent) {
                $table->increments('id');
                $table->unsignedInteger($parent);
                $table->date('date_of_payment');
                $table->string('currency_type_id');
                $table->string('payment_method_type_id');
                $table->decimal('payment', 30, 12);
                $table->decimal('original_amount', 30, 12);
                $table->decimal('exchange_rate', 30, 12);
                $table->decimal('change', 30, 12)->default(0);
                $table->json('payment_method_snapshot')->nullable();
            });
        }
        try {
            $quotation = DB::table('quotations')->insertGetId(['date_of_issue' => $filters['from']]);
            $noteId = DB::table('sale_notes')->insertGetId([
                'external_id' => (string) Str::uuid(), 'issuer_rif' => null, 'quotation_id' => $quotation,
                'date_of_issue' => $filters['from'], 'series' => 'NV-PRUEBA', 'number' => 1,
                'state_type_id' => '05', 'currency_type_id' => 'VES', 'exchange_rate_sale' => '1',
                'total_value' => '37.250000000000', 'total_igv' => '5.96', 'total_taxes' => '5.96',
                'total' => '43.21', 'total_payable' => '43.21',
                'calculation_snapshot' => json_encode(D::snapshot([
                    'total_value' => ['n' => '3725000000000001', 'd' => '100000000000000'],
                ]), JSON_THROW_ON_ERROR),
            ]);
            DB::table('documents')->where('id', $fixture['id'])->update([
                'sale_notes_relateds' => json_encode([['id' => (string) $noteId], $noteId], JSON_THROW_ON_ERROR),
            ]);
            $operands = ['date_of_payment' => $filters['from'], 'currency_type_id' => 'VES',
                'payment_method_type_id' => 'cash-VES', 'payment' => '43.21', 'original_amount' => '43.21',
                'exchange_rate' => '1'];
            $method = ['catalog' => 'payment_method_types', 'id' => 'cash-VES', 'collection_kind' => 'cash',
                'cash_currency_type_id' => 'VES'];
            $quotationPayment = DB::table('quotation_payments')->insertGetId($operands + ['quotation_id' => $quotation]);
            DB::table('global_payments')->insert(['payment_type' => \Modules\Sale\Models\QuotationPayment::class,
                'payment_id' => $quotationPayment, 'destination_type' => \App\Models\Tenant\Cash::class,
                'destination_id' => 9, 'cash_session_id' => 9, 'report_context' => json_encode(['version' => 2,
                    'currency_type_id' => 'VES', 'date' => $filters['from'], 'direction' => 'income',
                    'method' => $method], JSON_THROW_ON_ERROR)]);
            $notePayment = DB::table('sale_note_payments')->insertGetId($operands + [
                'sale_note_id' => $noteId, 'payment_method_snapshot' => json_encode($method + ['receipt_origin' => [
                    'type' => \Modules\Sale\Models\QuotationPayment::class,
                    'id' => (string) $quotationPayment, 'quotation_id' => (string) $quotation,
                ]], JSON_THROW_ON_ERROR),
            ]);
            $invoicePayment = $this->reconciliationPayment($fixture['id'], $filters['from'], $operands + [
                'payment_method_snapshot' => json_encode($method + ['receipt_origin' => [
                    'type' => \App\Models\Tenant\SaleNotePayment::class,
                    'id' => (string) $notePayment, 'sale_note_id' => (string) $noteId,
                ]], JSON_THROW_ON_ERROR),
            ]);
            $party = $fixture['config']['party'];
            DB::table('persons')->insert(['id' => 23, 'number' => $party->tax_id]);
            $root = DB::table('global_payments')->where('payment_type', \Modules\Sale\Models\QuotationPayment::class)
                ->where('payment_id', $quotationPayment)->first();
            $context = json_decode($root->report_context, true, 512, JSON_THROW_ON_ERROR);
            $context['commercial_origin'] = ['version' => 1, 'company_id' => (string) $fixture['document']->source_company_id,
                'issuer_rif' => $this->a->tax_id, 'payment_id' => (string) $quotationPayment, 'owner_id' => (string) $quotation,
                'customer_id' => '23'];
            DB::table('global_payments')->where('id', $root->id)->update(['report_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
            $cashAccount = \Modules\Accounting\Models\Account::where('auxiliary', 'cash')->where('posting', true)->firstOrFail();
            $advance = app(\Modules\Accounting\Services\CommercialAdvanceAccounting::class)->prepare(
                'quotation_payments:' . $quotationPayment, $cashAccount->id, $this->invoiceAccounts()['counterparty'],
                $party->id, $this->admin->id);
            $advance = $this->postPrepared($advance, 'sale-note-funding-' . Str::uuid());
            $service = app(ReconciliationService::class);
            $first = $service->show($service->capture($filters, $this->admin->id, 'sale-note-first-' . Str::uuid())['run_id']);
            $coverage = $first['manifest']['coverage']['native_commercial_receipts'];
            $this->assertSame(['recorded_commercial_issuer', 'attributed_conversion'], $coverage['basis']);
            $this->assertSame('verified_commercial_advance_posting_and_reversal', $coverage['book_comparison']);
            $this->assertTrue($coverage['historical_receipts_without_a_verified_advance_remain_pending']);
            $this->assertFalse($first['manifest']['comparison_complete']);
            $observed = collect($first['records'])->firstWhere('kind', 'source_sale_note_lineage');
            $this->assertNotNull($observed);
            $this->assertSame('attributed_invoice_link', $observed['current']['attribution_basis']);
            $this->assertSame(['documents:' . $fixture['id']], array_column($observed['current']['invoices'], 'source_id'));
            $this->assertSame('quotations:' . $quotation, $observed['current']['commercial_origins']['quotations']['source_id']);
            $this->assertReconciliationFraction('43.21', $observed['current']['amounts']['total']);
            $this->assertReconciliationFraction('37.25000000000001', $observed['current']['amounts']['base']);
            $this->assertReconciliationFraction('5.96', $observed['current']['amounts']['vat']);
            $this->assertReconciliationFraction('5.96', $observed['current']['amounts']['taxes']);
            $this->assertSame(['sale_note_lineage', 'sale_note_applications'], array_column($observed['metrics'], 'scope'));
            $receipt = collect($first['records'])->firstWhere('identity', 'quotation_payments:' . $quotationPayment);
            $invoiceApplication = $receipt['current']['applications'][0]['invoice_applications'][0];
            $this->assertSame('review_required', $invoiceApplication['book_comparison']['status']);
            $this->assertSame('document_payments:' . $invoicePayment, $invoiceApplication['book_comparison']['source_identity']);
            unset($receipt['current']['applications'][0]['invoice_applications'][0]['book_comparison']);
            $this->assertEquals([['payment_source_id' => 'sale_note_payments:' . $notePayment,
                'conversion_record' => $observed['identity'], 'state' => 'reused_application',
                'invoice_applications' => [['id' => (string) $invoicePayment,
                    'invoice_source_id' => 'documents:' . $fixture['id'], 'state' => 'reused_application']]]],
                $receipt['current']['applications']);
            $cash = collect($first['records'])->flatMap(fn($record) => $record['metrics'])->where('scope', 'physical_cash');
            $positiveCash = $cash->filter(fn($metric) => isset($metric['amounts']['cash']) &&
                D::of($metric['amounts']['cash'])->isPositive());
            $this->assertCount(1, $positiveCash);
            $this->assertReconciliationFraction('43.21', $positiveCash->first()['amounts']['cash']);
            $funding = $observed['current']['receipt_links'][0]['funding'];
            $this->assertSame('verified_posted_advance', $funding['status']);
            $this->assertSame($advance->id, $funding['journal_entry_id']);
            $this->assertSame(['status' => 'pending'], $observed['current']['receipt_links'][0]['note_book_application']);
            DB::table('documents')->where('id', $fixture['id'])->update(['sale_notes_relateds' => null]);
            DB::table('sale_notes')->where('id', $noteId)->update(['issuer_rif' => $this->a->tax_id]);
            $standalone = $service->show($service->capture($filters, $this->admin->id, 'sale-note-independent-receipt-' . Str::uuid())['run_id']);
            $independent = collect($standalone['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame([], $independent['current']['invoices']);
            $this->assertSame($funding, $independent['current']['receipt_links'][0]['funding']);
            $this->assertContains('sale_note_receipt_book_application_pending', $independent['issues']);
            DB::table('sale_notes')->where('id', $noteId)->update(['customer_id' => 24]);
            $mismatch = $service->show($service->capture($filters, $this->admin->id, 'sale-note-funding-other-customer-' . Str::uuid())['run_id']);
            $mismatch = collect($mismatch['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame(['status' => 'requires_review'], $mismatch['current']['receipt_links'][0]['funding']);
            DB::table('sale_notes')->where('id', $noteId)->update(['customer_id' => 23]);
            DB::table('documents')->where('id', $fixture['id'])->update([
                'sale_notes_relateds' => json_encode([['id' => (string) $noteId], $noteId], JSON_THROW_ON_ERROR),
            ]);
            DB::table('sale_notes')->where('id', $noteId)->update(['issuer_rif' => null]);
            $service->capture($filters, $this->admin->id, 'sale-note-restored-lineage-' . Str::uuid());


            DB::table('sale_notes')->where('id', $noteId)->update([
                'issuer_rif' => $this->a->tax_id,
                'total' => '999',
            ]);
            DB::table('documents')->where('id', $fixture['id'])->update([
                'issuer' => json_encode(['number' => 'J999999999'], JSON_THROW_ON_ERROR),
            ]);
            $next = $service->show($service->capture($filters, $this->admin->id, 'sale-note-lost-' . Str::uuid())['run_id']);
            $unavailable = collect($next['records'])->firstWhere('identity', $observed['identity']);
            $this->assertNotNull($unavailable);
            $this->assertNull($unavailable['current']);
            $this->assertNull($unavailable['document']['source_document_id']);
            $this->assertSame($observed['current'], $unavailable['previous_observation']);
            $this->assertSame([], $unavailable['metrics']);
            $this->assertContains('sale_note_source_unavailable', $unavailable['issues']);
            $lostReceipt = collect($next['records'])->firstWhere('identity', $receipt['identity']);
            $this->assertSame('matched', $lostReceipt['current']['book_comparison']['status']);
            $this->assertSame([], $lostReceipt['current']['applications']);
            $this->assertSame($invoiceApplication, $lostReceipt['previous_observation']['applications'][0]['invoice_applications'][0]);
            $this->assertReconciliationFraction('43.21', $lostReceipt['metrics'][0]['amounts']['cash']);
            $this->assertNotNull(collect($next['tasks'])->firstWhere('id', $unavailable['task_id']));
            DB::table('documents')->where('id', $fixture['id'])->update(['sale_notes_relateds' => null]);
            DB::table('sale_notes')->where('id', $noteId)->update([
                'issuer_rif' => $this->a->tax_id,
                'customer' => json_encode(['number' => $party->tax_id, 'name' => 'Cliente ficticio'], JSON_THROW_ON_ERROR),
            ]);
            $reader = app(SabSourceReader::class);
            $this->assertSame(1, $reader->listing('sale_notes', $filters)['total']);
            $receipt = $reader->receive('sale_notes', $noteId, $this->admin->id);
            $received = $receipt['data'];
            $this->assertSame('sale_note', $received->kind);
            $this->assertSame('sale_notes:' . $noteId, $received->source_id);
            $this->assertSame('sab', $received->origin);
            $this->assertSame('received', $received->status);
            $this->assertSame($party->id, $received->third_party_id);
            $this->assertReconciliationFraction('37.25000000000001', $received->metadata['exact']['total_value']);
            $again = $reader->receive('sale_notes', $noteId, $this->admin->id);
            $this->assertTrue($again['unchanged']);
            $this->assertSame($received->id, $again['data']->id);
            try {
                app(\Modules\Accounting\Services\DocumentService::class)->validate($received->id, $received->version, [], $this->admin->id);
                $this->fail('La validación de facturas debe rechazar una nota de venta.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_VALIDATION_UNAVAILABLE', $e->errorCode);
            }
            $this->assertFalse(\Modules\Accounting\Models\FiscalRecord::where('source_document_id', $received->id)->exists());
            $this->assertFalse(JournalEntry::where('source_document_id', $received->id)->exists());
            DB::table('documents')->where('id', $fixture['id'])->update([
                'issuer' => json_encode(['number' => $this->a->tax_id], JSON_THROW_ON_ERROR),
            ]);
            $documents = app(\Modules\Accounting\Services\DocumentService::class);
            $entries = app(\Modules\Accounting\Services\EntryService::class);
            $invoice = $reader->receive('sales', $fixture['id'], $this->admin->id)['data'];
            $invoice = $documents->validate($invoice->id, $invoice->version, ['source_confirmed' => true,
                'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
            $accounts = \Modules\Accounting\Models\Account::get()->keyBy('code');
            $entry = $documents->propose($invoice->id, $invoice->version, $filters['from'], [
                'counterparty' => $accounts['1.1.03']->id, 'base' => $accounts['4.1']->id,
                'vat' => $accounts['2.1.02']->id, 'rounding' => $accounts['6.4']->id,
            ], $this->admin->id);
            $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'submit');
            $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol de la prueba aislada.');
            DB::table('sale_notes')->where('id', $noteId)->update([
                'calculation_snapshot' => json_encode(D::snapshot([
                    'total_value' => '37.25000000000001', 'total' => '43.21000000000001',
                ]), JSON_THROW_ON_ERROR),
            ]);
            $received = $reader->receive('sale_notes', $noteId, $this->admin->id)['data'];
            $clearing = \Modules\Accounting\Models\Account::create(['code' => '1.1.90',
                'name' => 'Cuenta transitoria ficticia', 'kind' => 'asset', 'nature' => 'debit',
                'posting' => true, 'active' => true, 'parent_id' => $accounts['1.1']->id, 'report_group' => 'asset']);
            $selected = ['counterparty' => $clearing->id, 'base' => $accounts['4.1']->id,
                'vat' => $accounts['2.1.02']->id, 'rounding' => $accounts['6.4']->id];
            $noteEffect = $documents->propose($received->id, $received->version, $filters['from'], $selected, $this->admin->id);
            $received->refresh();
            $again = $documents->propose($received->id, $received->version, $filters['from'], $selected, $this->admin->id);
            $this->assertSame($noteEffect->id, $again->id);
            $this->assertSame('43.21000000', $noteEffect->total_debit);
            $line = $noteEffect->lines()->where('position', 1)->firstOrFail();
            $line->account_id = $accounts['6.4']->id;
            $line->save();
            try {
                $entries->transition($noteEffect->id, $noteEffect->version, $this->admin->id, 'submit');
                $this->fail('El asiento debe conservar las cuentas de la propuesta.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_PROPOSAL_MISMATCH', $e->errorCode);
            }
            $line->account_id = $selected['counterparty'];
            $line->save();
            $noteEffect = $this->postPrepared($noteEffect, 'sale-note-own-' . Str::uuid());
            $this->assertSame('posted', $noteEffect->status);
            $applicationService = app(\Modules\Accounting\Services\SaleNoteAdvanceApplication::class);
            $application = $applicationService->prepare($received->id, $notePayment, $filters['from'], $this->admin->id, '20');
            $this->assertSame($application->id, $applicationService->prepare($received->id, $notePayment, $filters['from'], $this->admin->id, '20')->id);
            $this->assertSame([$this->invoiceAccounts()['counterparty'], $clearing->id],
                $application->lines()->orderBy('position')->pluck('account_id')->all());
            $application = $this->postPrepared($application, 'sale-note-advance-application-' . Str::uuid());
            $advanceItem = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $advance->id)->sole();
            $this->assertSame('open', $advanceItem->status);
            $this->assertSame('23.210000000000', $advanceItem->remaining_original);
            $partialCut = $service->show($service->capture($filters, $this->admin->id, 'sale-note-advance-partial-' . Str::uuid())['run_id']);
            $partial = collect($partialCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame('partial', $partial['current']['receipt_links'][0]['note_book_application']['status']);
            $this->assertReconciliationFraction('23.21', $partial['current']['receipt_links'][0]['note_book_application']['remaining']);
            $last = $applicationService->prepare($received->id, $notePayment, $filters['from'], $this->admin->id);
            $this->assertNotSame($application->id, $last->id);
            $last = $this->postPrepared($last, 'sale-note-advance-balance-' . Str::uuid());
            $this->assertSame('settled', $advanceItem->fresh()->status);
            $this->assertSame('0.000000000000', $advanceItem->fresh()->remaining_original);
            $futureDate = (new \DateTimeImmutable($filters['to']))->modify('+1 day')->format('Y-m-d');
            $futurePayment = DB::table('sale_note_payments')->insertGetId(array_replace($operands, [
                'sale_note_id' => $noteId, 'date_of_payment' => $futureDate,
                'payment' => '1', 'original_amount' => '1',
            ]));
            $applicationsCut = $service->show($service->capture($filters, $this->admin->id, 'sale-note-advance-cotejo-' . Str::uuid())['run_id']);
            $applied = collect($applicationsCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame('matched', $applied['current']['receipt_links'][0]['note_book_application']['status']);
            $this->assertCount(2, $applied['current']['receipt_links'][0]['note_book_application']['entries']);
            $this->assertNotContains('sale_note_receipt_book_application_pending', $applied['issues']);
            $futureLink = collect($applied['current']['receipt_links'])->firstWhere('id', (string) $futurePayment);
            $this->assertSame($futureDate, $futureLink['date']);
            $this->assertSame('pending', $futureLink['note_book_application']['status']);
            DB::table('sale_note_payments')->where('id', $futurePayment)->delete();
            try {
                $entries->prepareReversal($noteEffect->id, $filters['from'], 'No puede revertir una nota aplicada.', $this->admin->id);
                $this->fail('Debe revertirse primero la aplicación del anticipo.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_ADVANCE_REVERSAL_REQUIRED', $e->errorCode);
            }
            $lastReversal = $entries->prepareReversal($last->id, $filters['from'],
                'Restituir el último parcial del anticipo.', $this->admin->id);
            $this->postPrepared($lastReversal, 'sale-note-advance-return-last-' . Str::uuid());
            $reversalDate = $laterReversal ? $futureDate : $filters['from'];
            $refundApplication = $entries->prepareReversal($application->id, $reversalDate,
                'Restituir el saldo del anticipo en esta prueba.', $this->admin->id);
            $this->postPrepared($refundApplication, 'sale-note-advance-return-' . Str::uuid());
            if ($laterReversal) {
                $reversalDay = ['from' => $reversalDate, 'to' => $reversalDate] + $filters;
                $dayCut = $service->show($service->capture($reversalDay, $this->admin->id, 'sale-note-reversal-day-' . Str::uuid())['run_id']);
                $noteOnReversalDay = collect($dayCut['records'])->firstWhere('identity', $observed['identity']);
                $this->assertSame('reversed', $noteOnReversalDay['current']['receipt_links'][0]['note_book_application']['status']);
                $this->assertContains('sale_note_receipt_book_application_pending', $noteOnReversalDay['issues']);
                return;
            }
            $this->assertSame('open', $advanceItem->fresh()->status);
            $this->assertSame('43.210000000000', $advanceItem->fresh()->remaining_original);
            $returnedCut = $service->show($service->capture($filters, $this->admin->id, 'sale-note-advance-reversed-' . Str::uuid())['run_id']);
            $returned = collect($returnedCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame('reversed', $returned['current']['receipt_links'][0]['note_book_application']['status']);
            $this->assertContains($refundApplication->id, array_column($returned['current']['receipt_links'][0]['note_book_application']['entries'], 'reversal_id'));
            $directOperands = array_replace($operands, ['payment' => '30', 'original_amount' => '30']);
            $directPayment = DB::table('sale_note_payments')->insertGetId($directOperands + [
                'sale_note_id' => $noteId, 'payment_method_snapshot' => json_encode($method, JSON_THROW_ON_ERROR),
            ]);
            $directContext = ['version' => 2, 'currency_type_id' => 'VES', 'date' => $filters['from'],
                'direction' => 'income', 'method' => $method];
            $directMovement = DB::table('global_payments')->insertGetId(['payment_type' => \App\Models\Tenant\SaleNotePayment::class,
                'payment_id' => $directPayment, 'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 9,
                'cash_session_id' => 9, 'report_context' => json_encode($directContext, JSON_THROW_ON_ERROR)]);
            $removedPayment = DB::table('sale_note_payments')->insertGetId($directOperands + [
                'sale_note_id' => $noteId, 'payment_method_snapshot' => json_encode($method, JSON_THROW_ON_ERROR),
            ]);
            $noteRow = DB::table('sale_notes')->where('id', $noteId)->first();
            $removedContext = $directContext + [
                'sale_note_origin' => ['version' => 1, 'note_id' => (string) $noteId,
                    'note_generation' => hash('sha256', strtolower($noteRow->external_id)), 'issuer_rif' => $noteRow->issuer_rif,
                    'payment_id' => (string) $removedPayment, 'note_currency' => 'VES',
                    'applied' => D::fraction(30), 'received' => D::fraction(30)],
                'reversal' => ['date' => $futureDate . ' 19:00:00', 'reason' => 'Reverso ficticio sin asiento',
                    'amounts' => D::snapshot(['amount' => 30, 'principal' => 30, 'tax' => 0])],
            ];
            $removedMovement = DB::table('global_payments')->insertGetId([
                'payment_type' => \App\Models\Tenant\SaleNotePayment::class, 'payment_id' => $removedPayment,
                'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 9, 'cash_session_id' => 9,
                'report_context' => json_encode($removedContext, JSON_THROW_ON_ERROR),
            ]);
            DB::table('sale_note_payments')->where('id', $removedPayment)->delete();
            $onlyReversal = ['from' => $futureDate, 'to' => $futureDate];
            $removedCut = $service->show($service->capture($onlyReversal, $this->admin->id, 'removed-cash-' . Str::uuid())['run_id']);
            $removedNote = collect($removedCut['records'])->firstWhere('identity', $observed['identity']);
            $removedLink = collect($removedNote['current']['receipt_links'])->firstWhere('id', (string) $removedPayment);
            $this->assertTrue($removedLink['origin_preserved_after_removal']);
            $this->assertContains('sale_note_receipt_book_application_unverified', $removedNote['issues']);
            $removedMetric = collect($removedNote['metrics'])->where('scope', 'physical_cash')->sole();
            $this->assertReconciliationFraction('-30', $removedMetric['amounts']['cash']);
            $duplicate = (array) DB::table('global_payments')->where('id', $removedMovement)->first();
            unset($duplicate['id']);
            $duplicate['report_context'] = json_encode(array_diff_key($removedContext, ['sale_note_origin' => true]), JSON_THROW_ON_ERROR);
            $duplicateId = DB::table('global_payments')->insertGetId($duplicate);
            $ambiguousCut = $service->show($service->capture($onlyReversal, $this->admin->id, 'removed-cash-ambiguous-' . Str::uuid())['run_id']);
            $ambiguousNote = collect($ambiguousCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertContains('sale_note_cash_unverified', $ambiguousNote['issues']);
            $this->assertNotContains('physical_cash', array_column($ambiguousNote['metrics'], 'scope'));
            $ambiguousTask = collect($ambiguousCut['tasks'])->firstWhere('id', $ambiguousNote['task_id']);
            $this->assertNotNull($ambiguousTask);
            $this->assertSame('open', $ambiguousTask['status']);
            $this->assertSame($ambiguousNote['evidence_hash'], $ambiguousTask['evidence_hash']);
            DB::table('global_payments')->where('id', $duplicateId)->delete();

            $removedContext['reversal']['amounts'] = D::snapshot(['amount' => 29, 'principal' => 29, 'tax' => 0]);
            DB::table('global_payments')->where('id', $removedMovement)->update(['report_context' => json_encode($removedContext, JSON_THROW_ON_ERROR)]);
            $damagedCut = $service->show($service->capture($onlyReversal, $this->admin->id, 'removed-cash-damaged-' . Str::uuid())['run_id']);
            $damagedNote = collect($damagedCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertContains('sale_note_cash_unverified', $damagedNote['issues']);
            $this->assertNotContains('physical_cash', array_column($damagedNote['metrics'], 'scope'));
            $removedContext['sale_note_origin']['note_generation'] = str_repeat('0', 64);
            DB::table('global_payments')->where('id', $removedMovement)->update(['report_context' => json_encode($removedContext, JSON_THROW_ON_ERROR)]);
            $substitutedCut = $service->show($service->capture($onlyReversal, $this->admin->id, 'removed-cash-bad-origin-' . Str::uuid())['run_id']);
            $substitutedNote = collect($substitutedCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertNotContains((string) $removedPayment, array_column($substitutedNote['current']['receipt_links'], 'id'));
            $this->assertNotContains('physical_cash', array_column($substitutedNote['metrics'], 'scope'));
            DB::table('global_payments')->where('id', $removedMovement)->delete();
            $direct = app(\Modules\Accounting\Services\SaleNoteDirectReceipt::class);
            $directEntry = $direct->prepare($received->id, $directPayment, $filters['from'], $cashAccount->id, $this->admin->id);
            $this->assertSame($directEntry->id, $direct->prepare($received->id, $directPayment, $filters['from'], $cashAccount->id, $this->admin->id)->id);
            $directEntry = $this->postPrepared($directEntry, 'posted-direct-' . Str::uuid());
            try {
                $direct->prepare($received->id, $directPayment, $filters['from'], $cashAccount->id, $this->admin->id);
                $this->fail('Un movimiento físico solo se contabiliza una vez.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_DIRECT_ALREADY_POSTED', $e->errorCode);
            }
            $directCut = $service->show($service->capture($filters, $this->admin->id, 'direct-cut-' . Str::uuid())['run_id']);
            $directRecord = collect($directCut['records'])->firstWhere('identity', $observed['identity']);
            $directLink = collect($directRecord['current']['receipt_links'])->firstWhere('id', (string) $directPayment);
            $this->assertSame('matched', $directLink['note_book_application']['status']);
            $this->assertSame($directEntry->id, $directLink['note_book_application']['journal_entry_id']);
            $physical = collect($directRecord['metrics'])->where('scope', 'physical_cash');
            $this->assertCount(1, $physical);
            $this->assertReconciliationFraction('30', $physical->first()['amounts']['cash']);
            try {
                $entries->prepareReversal($directEntry->id, $filters['from'], 'No existe reverso de caja en SAB.', $this->admin->id);
                $this->fail('La reversión contable exige la evidencia nativa.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_DIRECT_REVERSAL_UNVERIFIED', $e->errorCode);
            }
            $directContext['reversal'] = ['date' => $futureDate . ' 23:00:00', 'reason' => 'Reverso ficticio',
                'amounts' => D::snapshot(['amount' => '30', 'principal' => '30', 'tax' => '0'])];
            DB::table('global_payments')->where('id', $directMovement)->update(['report_context' => json_encode($directContext, JSON_THROW_ON_ERROR)]);
            $prior = $service->show($service->capture($filters, $this->admin->id, 'direct-prior-cut-' . Str::uuid())['run_id']);
            $priorNote = collect($prior['records'])->firstWhere('identity', $observed['identity']);
            $priorCash = collect($priorNote['metrics'])->where('scope', 'physical_cash')->sole();
            $this->assertSame('active', $priorCash['state']);
            $this->assertReconciliationFraction('30', $priorCash['amounts']['cash']);
            $late = $service->show($service->capture(['from' => $futureDate, 'to' => $futureDate],
                $this->admin->id, 'direct-native-reversal-cut-' . Str::uuid())['run_id']);
            $lateNote = collect($late['records'])->firstWhere('identity', $observed['identity']);
            $lateCash = collect($lateNote['metrics'])->where('scope', 'physical_cash')->sole();
            $this->assertSame('reversal', $lateCash['state']);
            $this->assertReconciliationFraction('-30', $lateCash['amounts']['cash']);
            $this->assertContains('sale_note_receipt_book_application_unverified', $lateNote['issues']);
            $directContext['reversal']['date'] = $filters['from'] . ' 23:00:00';
            DB::table('global_payments')->where('id', $directMovement)->update(['report_context' => json_encode($directContext, JSON_THROW_ON_ERROR)]);
            DB::table('sale_note_payments')->where('id', $directPayment)->delete();
            $directReverse = $entries->prepareReversal($directEntry->id, $filters['from'], 'Reverso del movimiento conservado por SAB.', $this->admin->id);
            $this->postPrepared($directReverse, 'reversed-direct-' . Str::uuid());
            $reversedDirectCut = $service->show($service->capture($filters, $this->admin->id, 'reversed-direct-cut-' . Str::uuid())['run_id']);
            $reversedNote = collect($reversedDirectCut['records'])->firstWhere('identity', $observed['identity']);
            $reversedCash = collect($reversedNote['metrics'])->where('scope', 'physical_cash')->keyBy('state');
            $this->assertCount(2, $reversedCash);
            $this->assertReconciliationFraction('30', $reversedCash['active']['amounts']['cash']);
            $this->assertReconciliationFraction('-30', $reversedCash['reversal']['amounts']['cash']);
            $reversedDirect = collect($reversedNote['current']['receipt_links'])->firstWhere('id', (string) $directPayment);
            $this->assertTrue($reversedDirect['origin_preserved_after_removal']);
            $this->assertSame('reversed', $reversedDirect['note_book_application']['status']);
            $this->assertSame($directReverse->id, $reversedDirect['note_book_application']['reversal_id']);
            $usdQuote = DB::table('quotations')->insertGetId(['date_of_issue' => $filters['from']]);
            $foreignNote = (array) DB::table('sale_notes')->where('id', $noteId)->first();
            unset($foreignNote['id']);
            $foreignNoteId = DB::table('sale_notes')->insertGetId(array_replace($foreignNote, [
                'external_id' => (string) Str::uuid(), 'quotation_id' => $usdQuote, 'number' => 2, 'currency_type_id' => 'USD',
                'exchange_rate_sale' => '40', 'total_value' => '100', 'total_igv' => '0',
                'total_taxes' => '0', 'total' => '100', 'total_payable' => '100', 'calculation_snapshot' => null,
            ]));
            $usd = array_replace($operands, ['currency_type_id' => 'USD', 'payment_method_type_id' => 'cash-USD',
                'payment' => '100', 'original_amount' => '100', 'exchange_rate' => '45']);
            $usdRoot = DB::table('quotation_payments')->insertGetId($usd + ['quotation_id' => $usdQuote]);
            $usdMethod = ['catalog' => 'payment_method_types', 'id' => 'cash-USD', 'collection_kind' => 'cash', 'cash_currency_type_id' => 'USD'];
            $usdContext = array_replace($context, ['currency_type_id' => 'USD', 'method' => $usdMethod]);
            $usdContext['commercial_origin']['payment_id'] = (string) $usdRoot;
            $usdContext['commercial_origin']['owner_id'] = (string) $usdQuote;
            DB::table('global_payments')->insert(['payment_type' => \Modules\Sale\Models\QuotationPayment::class,
                'payment_id' => $usdRoot, 'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 9,
                'cash_session_id' => 9, 'report_context' => json_encode($usdContext, JSON_THROW_ON_ERROR)]);
            $usdPayment = DB::table('sale_note_payments')->insertGetId($usd + ['sale_note_id' => $foreignNoteId,
                'payment_method_snapshot' => json_encode($usdMethod + ['receipt_origin' => [
                    'type' => \Modules\Sale\Models\QuotationPayment::class,
                    'id' => (string) $usdRoot, 'quotation_id' => (string) $usdQuote]], JSON_THROW_ON_ERROR)]);
            $usdAdvance = app(\Modules\Accounting\Services\CommercialAdvanceAccounting::class)->prepare(
                'quotation_payments:' . $usdRoot, $cashAccount->id, $this->invoiceAccounts()['counterparty'],
                $party->id, $this->admin->id);
            $usdAdvance = $this->postPrepared($usdAdvance, 'usd-advance-' . Str::uuid());
            $usdNote = $reader->receive('sale_notes', $foreignNoteId, $this->admin->id)['data'];
            $usdEntry = $documents->propose($usdNote->id, $usdNote->version, $filters['from'], $selected, $this->admin->id);
            $this->postPrepared($usdEntry, 'usd-note-' . Str::uuid());
            try {
                $applicationService->prepare($usdNote->id, $usdPayment, $filters['from'], $this->admin->id, '25');
                $this->fail('La diferencia de cambio exige una cuenta explícita.');
            } catch (ApiProblem $e) {
                $this->assertSame('FX_ACCOUNT_REQUIRED', $e->errorCode);
            }
            $fx = $applicationService->prepare($usdNote->id, $usdPayment, $filters['from'], $this->admin->id, '25', $accounts['4.2']->id);
            $fxLines = $fx->lines()->orderBy('position')->get();
            $this->assertSame('1125.00000000', $fxLines[0]->debit);
            $this->assertSame('1000.00000000', $fxLines[1]->credit);
            $this->assertSame('125.00000000', $fxLines[2]->credit);
            $this->assertSame($accounts['4.2']->id, $fxLines[2]->account_id);
            $this->postPrepared($fx, 'usd-applied-' . Str::uuid());
            $usdItem = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $usdAdvance->id)->sole();
            $this->assertSame('75.000000000000', $usdItem->remaining_original);
            $this->assertSame('3375.00000000', $usdItem->remaining_book);
            $crossQuote = DB::table('quotations')->insertGetId(['date_of_issue' => $filters['from']]);
            $crossNoteId = DB::table('sale_notes')->insertGetId(array_replace($foreignNote, [
                'external_id' => (string) Str::uuid(), 'quotation_id' => $crossQuote, 'number' => 3,
                'currency_type_id' => 'VES', 'exchange_rate_sale' => '1', 'total_value' => '451.69',
                'total_igv' => '0', 'total_taxes' => '0', 'total' => '451.69', 'total_payable' => '451.69', 'calculation_snapshot' => null,
            ]));
            $cross = array_replace($usd, ['original_amount' => '10.01', 'payment' => '451.69', 'exchange_rate' => '45.1234']);
            $crossRoot = DB::table('quotation_payments')->insertGetId($cross + ['quotation_id' => $crossQuote]);
            $crossContext = $usdContext;
            $crossContext['commercial_origin']['payment_id'] = (string) $crossRoot;
            $crossContext['commercial_origin']['owner_id'] = (string) $crossQuote;
            DB::table('global_payments')->insert(['payment_type' => \Modules\Sale\Models\QuotationPayment::class,
                'payment_id' => $crossRoot, 'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 9,
                'cash_session_id' => 9, 'report_context' => json_encode($crossContext, JSON_THROW_ON_ERROR)]);
            $crossPayment = DB::table('sale_note_payments')->insertGetId($cross + ['sale_note_id' => $crossNoteId,
                'payment_method_snapshot' => json_encode($usdMethod + ['receipt_origin' => [
                    'type' => \Modules\Sale\Models\QuotationPayment::class,
                    'id' => (string) $crossRoot, 'quotation_id' => (string) $crossQuote]], JSON_THROW_ON_ERROR)]);
            $crossAdvance = app(\Modules\Accounting\Services\CommercialAdvanceAccounting::class)->prepare(
                'quotation_payments:' . $crossRoot, $cashAccount->id, $this->invoiceAccounts()['counterparty'],
                $party->id, $this->admin->id);
            $crossAdvance = $this->postPrepared($crossAdvance, 'cross-advance-' . Str::uuid());
            $crossNote = $reader->receive('sale_notes', $crossNoteId, $this->admin->id)['data'];
            $crossEntry = $documents->propose($crossNote->id, $crossNote->version, $filters['from'], $selected, $this->admin->id);
            $this->postPrepared($crossEntry, 'cross-note-' . Str::uuid());
            $crossParams = [$crossNote->id, $crossPayment, $filters['from'], $this->admin->id];
            $firstCross = $applicationService->prepare(...[...$crossParams, '123.45']);
            $firstCross = $this->postPrepared($firstCross, 'cross-partial-' . Str::uuid());
            $firstEffect = $firstCross->metadata['financial_effect'];
            $this->assertSame('123.45', $firstEffect['note_original_amount']);
            $this->assertSame('USD', $firstEffect['received_currency']);
            $this->assertSame('VES', $firstEffect['note_currency']);
            $lastCross = $applicationService->prepare(...$crossParams);
            $lastCross = $this->postPrepared($lastCross, 'cross-final-' . Str::uuid());
            $this->assertTrue(D::of($firstEffect['original_amount'])->plus($lastCross->metadata['financial_effect']['original_amount'])->isEqualTo(D::of('10.01')));
            $crossItem = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $crossAdvance->id)->sole();
            $this->assertSame('0.000000000000', $crossItem->remaining_original);
            $crossCut = $service->show($service->capture($filters, $this->admin->id, 'cross-cut-' . Str::uuid())['run_id']);
            $crossRecord = collect($crossCut['records'])->firstWhere('current.book_effects.0.journal_entry_id', $crossEntry->id);
            $this->assertReconciliationFraction('451.69', $crossRecord['current']['receipt_links'][0]['note_book_application']['applied']);
            $this->assertSame('matched', $crossRecord['current']['receipt_links'][0]['note_book_application']['status']);
            $this->assertNotContains('physical_cash', array_column($crossRecord['metrics'], 'scope'));
            $crossOrigin = collect($crossCut['records'])->firstWhere('identity', 'quotation_payments:' . $crossRoot);
            $this->assertReconciliationFraction('10.01', $crossOrigin['metrics'][0]['amounts']['cash']);
            $this->assertSame('USD', $crossOrigin['metrics'][0]['currency']);
            $crossReverse = $entries->prepareReversal($lastCross->id, $filters['from'], 'Restituir los dólares del último parcial.', $this->admin->id);
            $this->postPrepared($crossReverse, 'cross-reversal-' . Str::uuid());
            $this->assertTrue(D::of($crossItem->fresh()->remaining_original)->isEqualTo(D::of($lastCross->metadata['financial_effect']['original_amount'])));
            unset($directContext['reversal']);
            $convertedPayment = DB::table('sale_note_payments')->insertGetId($directOperands + [
                'sale_note_id' => $noteId, 'payment_method_snapshot' => json_encode($method, JSON_THROW_ON_ERROR),
            ]);
            DB::table('global_payments')->insert(['payment_type' => \App\Models\Tenant\SaleNotePayment::class,
                'payment_id' => $convertedPayment, 'destination_type' => \App\Models\Tenant\Cash::class, 'destination_id' => 9,
                'cash_session_id' => 9, 'report_context' => json_encode($directContext, JSON_THROW_ON_ERROR)]);
            $liveDirect = $direct->prepare($received->id, $convertedPayment, $filters['from'], $cashAccount->id, $this->admin->id);
            $liveDirect = $this->postPrepared($liveDirect, 'direct-before-conversion-' . Str::uuid());
            $postedCutId = $service->capture($filters, $this->admin->id, 'sale-note-posted-' . Str::uuid())['run_id'];
            $postedCut = $service->show($postedCutId);
            $postedRecord = collect($postedCut['records'])->firstWhere('identity', $observed['identity']);
            $posting = $postedRecord['current']['book_effects'][0];
            $this->assertSame($noteEffect->id, $posting['journal_entry_id']);
            $this->assertSame('active', $posting['state_at_interval_end']);
            $this->assertSame('matched', $postedRecord['current']['book_comparison']['status']);
            $originalAmounts = (array) DB::table('sale_notes')->where('id', $noteId)->first(['total', 'calculation_snapshot']);
            $changedSnapshot = json_decode($originalAmounts['calculation_snapshot'], true, 512, JSON_THROW_ON_ERROR);
            $changedSnapshot['values']['total'] = D::fraction('43.22');
            DB::table('sale_notes')->where('id', $noteId)->update([
                'total' => '43.22', 'calculation_snapshot' => json_encode($changedSnapshot, JSON_THROW_ON_ERROR),
            ]);
            $amountCut = $service->show($service->capture($filters, $this->admin->id, 'sale-note-amount-cotejo-' . Str::uuid())['run_id']);
            $changedNote = collect($amountCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame('different', $changedNote['current']['book_comparison']['status']);
            $this->assertSame(['total'], $changedNote['current']['book_comparison']['different_fields']);
            $this->assertContains('sale_note_book_effect_requires_review', $changedNote['issues']);
            DB::table('sale_notes')->where('id', $noteId)->update($originalAmounts);
            $this->assertReconciliationFraction('43.21000000000001', $posting['amounts']['total']);
            $this->assertReconciliationFraction('43.21', $posting['book_total']);
            $this->assertArrayNotHasKey('reversal_id', $posting);
            $this->assertNull($posting['reversal']);
            $this->assertNotContains('fiscal_documents', array_column($postedRecord['metrics'], 'scope'));
            $this->assertFalse(\Modules\Accounting\Models\FiscalRecord::where('source_document_id', $received->id)->exists());
            $this->assertFalse(\Modules\Accounting\Models\OpenItem::where('source_document_id', $received->id)->exists());
            DB::table('documents')->where('id', $fixture['id'])->update([
                'sale_notes_relateds' => json_encode([['id' => (string) $noteId]], JSON_THROW_ON_ERROR),
            ]);
            $convertedCopy = $this->reconciliationPayment($fixture['id'], $filters['from'], $directOperands + [
                'reference' => null,
                'payment_method_snapshot' => json_encode($method + ['receipt_origin' => [
                    'type' => \App\Models\Tenant\SaleNotePayment::class,
                    'id' => (string) $convertedPayment, 'sale_note_id' => (string) $noteId,
                ]], JSON_THROW_ON_ERROR),
            ]);
            try {
                $entries->prepareReversal($noteEffect->id, $filters['from'], 'Reverso sin reclasificación.', $this->admin->id);
                $this->fail('La nota conserva una aplicación directa sin reclasificar.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_ADVANCE_REVERSAL_REQUIRED', $e->errorCode);
            }
            $transferService = app(\Modules\Accounting\Services\SaleNoteReceiptTransfer::class);
            $transfer = $transferService->prepare($liveDirect->id, $invoice->id, $filters['from'], $accounts['1.1.03']->id, $this->admin->id);
            $this->assertSame([$clearing->id, $accounts['1.1.03']->id], $transfer->lines()->orderBy('position')->pluck('account_id')->all());
            $transfer = $this->postPrepared($transfer, 'sale-note-transfer-' . Str::uuid());
            $transferred = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $transfer->id)->sole();
            $this->assertSame('document_payments:' . $convertedCopy, $transferred->reference);
            $this->assertSame('30.000000000000', $transferred->remaining_original);
            $reversal = $entries->prepareReversal($noteEffect->id, $filters['from'], 'Reverso aislado para comprobar la conversión.', $this->admin->id);
            try {
                $entries->post($entry->id, $entry->version, $this->admin->id, 'sale-note-block-' . Str::uuid());
                $this->fail('La factura vinculada no debe duplicar el efecto de la nota.');
            } catch (ApiProblem $e) {
                $this->assertSame('SAB_CONVERTED_SALE_NOTE_POSTED', $e->errorCode);
            }
            $this->assertSame('approved', $entry->fresh()->status);
            $this->assertNull($entry->fresh()->reference);
            $this->postPrepared($reversal, 'sale-note-reverse-' . Str::uuid());
            $entries->post($entry->id, $entry->version, $this->admin->id, 'sale-note-invoice-' . Str::uuid());
            $this->assertSame('posted', $entry->fresh()->status);
            $invoiceDebt = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $entry->id)->sole();
            $compensation = app(\Modules\Accounting\Services\SettlementService::class)->prepare([
                'direction' => 'compensation', 'side' => 'receivable', 'third_party_id' => $party->id,
                'currency' => 'VES', 'exchange_rate' => '1', 'accounting_date' => $filters['from'],
                'reference' => 'Aplicar cobro reclasificado en la factura de conversión',
                'exchange_source' => 'Moneda VES del libro', 'exchange_date' => $filters['from'],
                'evidence_reference' => null, 'rate_reason' => null, 'tax_review_reference' => null,
                'applications' => [
                    ['open_item_id' => $invoiceDebt->id, 'original_amount' => '30'],
                    ['open_item_id' => $transferred->id, 'original_amount' => '30'],
                ],
            ], $this->admin->id);
            $this->postPrepared($compensation, 'sale-note-transfer-compensation-' . Str::uuid());
            $this->assertSame('settled', $transferred->fresh()->status);
            $this->assertSame('1130.000000000000', $invoiceDebt->fresh()->remaining_original);
            $commercialAdvance = $advanceItem->fresh();
            $this->assertSame('43.210000000000', $commercialAdvance->remaining_original);
            $convertedAdvance = DB::transaction(fn() => app(\Modules\Accounting\Services\SaleNoteAdvanceConversion::class)
                ->binding($commercialAdvance)['invoice_id']);
            $this->assertSame($invoice->id, $convertedAdvance);
            $otherInput = array_replace($fixture['config']['input'], ['number' => 'FV-OTRA-001']);
            $otherInvoice = $documents->create($otherInput, $this->admin->id);
            $otherInvoice = $documents->validate($otherInvoice->id, $otherInvoice->version,
                ['tax_components' => $otherInput['tax_components']], $this->admin->id);
            $otherEntry = $documents->propose($otherInvoice->id, $otherInvoice->version, $filters['from'],
                $this->invoiceAccounts(), $this->admin->id);
            $otherEntry = $this->postPrepared($otherEntry, 'other-invoice-shield-' . Str::uuid());
            $otherDebt = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $otherEntry->id)->sole();
            $released = ['direction' => 'compensation', 'side' => 'receivable', 'third_party_id' => $party->id,
                'currency' => 'VES', 'exchange_rate' => '1', 'accounting_date' => $filters['from'],
                'reference' => 'Anticipo previo de la nota convertida', 'exchange_source' => 'Moneda VES del libro',
                'exchange_date' => $filters['from'], 'evidence_reference' => null, 'rate_reason' => null,
                'tax_review_reference' => null, 'applications' => [
                    ['open_item_id' => $invoiceDebt->id, 'original_amount' => '43.21'],
                    ['open_item_id' => $commercialAdvance->id, 'original_amount' => '43.21'],
                ]];
            $settlements = app(\Modules\Accounting\Services\SettlementService::class);
            $wrong = $released;
            $wrong['applications'][0]['open_item_id'] = $otherDebt->id;
            try {
                $settlements->prepare($wrong, $this->admin->id);
                $this->fail('El anticipo restaurado debe corresponder a la factura que reutilizó el pago.');
            } catch (ApiProblem $e) {
                $this->assertSame('SALE_NOTE_TRANSFER_WRONG_INVOICE', $e->errorCode);
            }
            $partialRelease = $released;
            $partialRelease['reference'] .= ' · primer parcial';
            $partialRelease['applications'][0]['original_amount'] = '20';
            $partialRelease['applications'][1]['original_amount'] = '20';
            $this->postPrepared($settlements->prepare($partialRelease, $this->admin->id), 'released-advance-partial-' . Str::uuid());
            $later = \Illuminate\Support\Carbon::parse($filters['from'])->addDay()->toDateString();
            $released['reference'] .= ' · remanente';
            $released['accounting_date'] = $released['exchange_date'] = $later;
            $released['applications'][0]['original_amount'] = '23.21';
            $released['applications'][1]['original_amount'] = '23.21';
            \Illuminate\Support\Facades\Date::setTestNow($later . ' 12:00:00');
            try {
                $this->postPrepared($settlements->prepare($released, $this->admin->id), 'released-advance-compensation-' . Str::uuid());
                $lateCut = $service->show($service->capture(['from' => $later, 'to' => $later], $this->admin->id,
                    'released-advance-later-cut-' . Str::uuid())['run_id']);
            } finally {
                \Illuminate\Support\Facades\Date::setTestNow();
            }
            $lateNote = collect($lateCut['records'])->firstWhere('identity', $observed['identity']);
            $lateLink = collect($lateNote['current']['receipt_links'])->firstWhere('id', (string) $notePayment);
            $this->assertSame('matched', $lateLink['applications'][0]['book_comparison']['status']);
            $this->assertReconciliationFraction('43.21', $lateLink['applications'][0]['book_comparison']['verified_linked']);
            $lateRoot = collect($lateCut['records'])->firstWhere('identity', 'quotation_payments:' . $quotationPayment);
            $this->assertSame([], $lateRoot['metrics']);
            $this->assertSame('settled', $commercialAdvance->fresh()->status);
            $this->assertSame('1086.790000000000', $invoiceDebt->fresh()->remaining_original);
            $this->assertSame('posted', $liveDirect->fresh()->status);
            $firstCrossReverse = $entries->prepareReversal($firstCross->id, $filters['from'], 'Restituir el primer parcial.', $this->admin->id);
            $this->postPrepared($firstCrossReverse, 'cross-first-reversal-' . Str::uuid());
            $nativeCrossInvoice = (array) DB::table('documents')->where('id', $fixture['id'])->first();
            unset($nativeCrossInvoice['id']);
            $crossInvoiceId = DB::table('documents')->insertGetId(array_replace($nativeCrossInvoice, [
                'external_id' => (string) Str::uuid(), 'number' => 84531,
                'sale_notes_relateds' => json_encode([['id' => (string) $crossNoteId]], JSON_THROW_ON_ERROR),
            ]));
            $crossCopy = $this->reconciliationPayment($crossInvoiceId, $filters['from'], $cross + [
                'reference' => null,
                'payment_method_snapshot' => json_encode($usdMethod + ['receipt_origin' => [
                    'type' => \App\Models\Tenant\SaleNotePayment::class, 'id' => (string) $crossPayment,
                    'sale_note_id' => (string) $crossNoteId,
                ]], JSON_THROW_ON_ERROR),
            ]);
            $crossNoteReversal = $entries->prepareReversal($crossEntry->id, $filters['from'], 'Convertir nota con anticipo en USD.', $this->admin->id);
            $this->postPrepared($crossNoteReversal, 'cross-note-conversion-' . Str::uuid());
            $crossInvoice = $reader->receive('sales', $crossInvoiceId, $this->admin->id)['data'];
            $crossInvoice = $documents->validate($crossInvoice->id, $crossInvoice->version, ['source_confirmed' => true,
                'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
            $crossInvoiceEntry = $documents->propose($crossInvoice->id, $crossInvoice->version, $filters['from'],
                $this->invoiceAccounts(), $this->admin->id);
            $crossInvoiceEntry = $this->postPrepared($crossInvoiceEntry, 'cross-invoice-' . Str::uuid());
            $crossDebt = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $crossInvoiceEntry->id)->sole();
            $crossCompensation = array_replace($released, [
                'reference' => 'Compensación parcial de factura VES con anticipo USD',
                'accounting_date' => $filters['from'], 'exchange_date' => $filters['from'],
                'applications' => [
                    ['open_item_id' => $crossDebt->id, 'original_amount' => '225.61'],
                    ['open_item_id' => $crossItem->id, 'original_amount' => '5'],
                ],
            ]);
            try {
                $settlements->prepare($crossCompensation, $this->admin->id);
                $this->fail('La aplicación debe usar la proporción exacta del cobro original.');
            } catch (ApiProblem $e) {
                $this->assertSame('COMPENSATION_TOTAL_MISMATCH', $e->errorCode);
            }
            $crossCompensation['applications'][0]['original_amount'] = '225.62';
            $partialCrossEntry = $this->postPrepared($settlements->prepare($crossCompensation, $this->admin->id), 'cross-apply-first-' . Str::uuid());
            $this->assertSame('5.010000000000', $crossItem->fresh()->remaining_original);
            $this->assertSame('934.380000000000', $crossDebt->fresh()->remaining_original);
            $crossCompensation['gain_account_id'] = $accounts['4.2']->id;
            $crossCompensation['loss_account_id'] = $accounts['6.2']->id;
            $crossCompensation['reference'] .= ' · segundo parcial';
            $crossCompensation['applications'][0]['original_amount'] = '27.52';
            $crossCompensation['applications'][1]['original_amount'] = '0.61';
            $secondCrossEntry = $this->postPrepared($settlements->prepare($crossCompensation, $this->admin->id), 'cross-apply-second-' . Str::uuid());
            $this->assertSame('0.01000000', $secondCrossEntry->lines()->where('account_id', $accounts['4.2']->id)->sole()->credit);
            $crossCompensation['reference'] .= ' · remanente';
            $crossCompensation['applications'][0]['original_amount'] = '198.55';
            $crossCompensation['applications'][1]['original_amount'] = '4.40';
            $finalCrossEntry = $this->postPrepared($settlements->prepare($crossCompensation, $this->admin->id), 'cross-apply-final-' . Str::uuid());
            $this->assertSame('0.01000000', $finalCrossEntry->lines()->where('account_id', $accounts['6.2']->id)->sole()->debit);
            $this->assertSame('settled', $crossItem->fresh()->status);
            $this->assertSame('708.310000000000', $crossDebt->fresh()->remaining_original);
            $this->assertFalse($partialCrossEntry->lines()->where('account_id', $cashAccount->id)->exists());
            $this->assertFalse($finalCrossEntry->lines()->where('account_id', $cashAccount->id)->exists());
            $crossConversionCut = $service->show($service->capture($filters, $this->admin->id, 'cross-conversion-cut-' . Str::uuid())['run_id']);
            $this->assertFalse($crossConversionCut['manifest']['comparison_complete']);
            $noteCoverage = $crossConversionCut['manifest']['coverage']['native_sale_note_lineage'];
            $this->assertContains('linked_compensation_reversal_date', $noteCoverage['selection_dates']);
            $this->assertSame('invoice_currency', $noteCoverage['converted_receipt_compensations']['totals_currency']);
            $crossConversionRecord = collect($crossConversionCut['records'])->firstWhere('current.book_effects.0.journal_entry_id', $crossEntry->id);
            $crossCopyComparison = collect($crossConversionRecord['current']['receipt_links'][0]['applications'])->firstWhere('id', (string) $crossCopy)['book_comparison'];
            $this->assertSame('matched', $crossCopyComparison['status']);
            $this->assertReconciliationFraction('451.69', $crossCopyComparison['verified_linked']);
            \Illuminate\Support\Facades\Date::setTestNow($later . ' 12:00:00');
            try {
                $finalCrossReverse = $entries->prepareReversal($finalCrossEntry->id, $later, 'Restituir saldos VES y USD.', $this->admin->id);
                $this->postPrepared($finalCrossReverse, 'cross-apply-reversal-' . Str::uuid());
                $lateCross = $service->show($service->capture(['from' => $later, 'to' => $later], $this->admin->id,
                    'cross-reversal-day-cut-' . Str::uuid())['run_id']);
                $priorCross = $service->show($service->capture($filters, $this->admin->id, 'cross-prior-cut-after-reversal-' . Str::uuid())['run_id']);
            } finally {
                \Illuminate\Support\Facades\Date::setTestNow();
            }
            $this->assertSame('4.400000000000', $crossItem->fresh()->remaining_original);
            $this->assertSame('906.860000000000', $crossDebt->fresh()->remaining_original);
            $crossIdentity = $crossConversionRecord['identity'];
            $lateCrossLink = collect(collect($lateCross['records'])->firstWhere('identity', $crossIdentity)['current']['receipt_links'])
                ->firstWhere('id', (string) $crossPayment);
            $lateCrossComparison = collect($lateCrossLink['applications'])->firstWhere('id', (string) $crossCopy)['book_comparison'];
            $this->assertSame('review_required', $lateCrossComparison['status']);
            $this->assertReconciliationFraction('253.14', $lateCrossComparison['verified_linked']);
            $this->assertReconciliationFraction('198.55', $lateCrossComparison['remaining']);
            $priorCrossLink = collect(collect($priorCross['records'])->firstWhere('identity', $crossIdentity)['current']['receipt_links'])
                ->firstWhere('id', (string) $crossPayment);
            $priorCrossComparison = collect($priorCrossLink['applications'])->firstWhere('id', (string) $crossCopy)['book_comparison'];
            $this->assertSame('matched', $priorCrossComparison['status']);
            $this->assertReconciliationFraction('451.69', $priorCrossComparison['verified_linked']);
            \Illuminate\Support\Facades\Date::setTestNow($later . ' 12:00:00');
            try {
                foreach ([$secondCrossEntry, $partialCrossEntry] as $appliedCrossEntry) {
                    $restoring = $entries->prepareReversal($appliedCrossEntry->id, $later, 'Restituir el remanente compensado.', $this->admin->id);
                    $this->postPrepared($restoring, 'cross-restore-' . Str::uuid());
                }
                $restoredCut = $service->show($service->capture(['from' => $later, 'to' => $later], $this->admin->id,
                    'cross-restored-cut-' . Str::uuid())['run_id']);
            } finally {
                \Illuminate\Support\Facades\Date::setTestNow();
            }
            $restoredLink = collect(collect($restoredCut['records'])->firstWhere('identity', $crossIdentity)['current']['receipt_links'])
                ->firstWhere('id', (string) $crossPayment);
            $restoredComparison = collect($restoredLink['applications'])->firstWhere('id', (string) $crossCopy)['book_comparison'];
            $this->assertSame('review_required', $restoredComparison['status']);
            $this->assertReconciliationFraction('0', $restoredComparison['verified_linked']);
            $this->assertReconciliationFraction('451.69', $restoredComparison['remaining']);
            $reversedCut = $service->show($service->capture($filters, $this->admin->id, 'sale-note-reversed-' . Str::uuid())['run_id']);
            $reversedRecord = collect($reversedCut['records'])->firstWhere('identity', $observed['identity']);
            $convertedLink = collect($reversedRecord['current']['receipt_links'])->firstWhere('id', (string) $convertedPayment);
            $this->assertSame($transfer->id, $convertedLink['note_book_application']['transfer']['journal_entry_id']);
            $this->assertReconciliationFraction('30', $convertedLink['note_book_application']['transfer']['compensated']);
            $this->assertSame('matched', $convertedLink['applications'][0]['book_comparison']['status']);
            $this->assertSame('reclassified_receipt_compensation', $convertedLink['applications'][0]['book_comparison']['basis']);
            $originalAdvanceLink = collect($reversedRecord['current']['receipt_links'])->firstWhere('id', (string) $notePayment);
            $this->assertSame('review_required', $originalAdvanceLink['applications'][0]['book_comparison']['status']);
            $this->assertSame('restored_advance_compensation', $originalAdvanceLink['applications'][0]['book_comparison']['basis']);
            $this->assertReconciliationFraction('20', $originalAdvanceLink['applications'][0]['book_comparison']['verified_linked']);
            $this->assertSame('reversed', $reversedRecord['current']['book_effects'][0]['state_at_interval_end']);
            $this->assertSame($reversal->id, $reversedRecord['current']['book_effects'][0]['reversal']['journal_entry_id']);
            $bookMetrics = collect($reversedRecord['metrics'])->where('scope', 'sale_note_book_effects');
            $this->assertCount(2, $bookMetrics);
            $this->assertReconciliationFraction('-43.21000000000001', $bookMetrics->last()['amounts']['total']);
            $originalCut = $service->show($postedCutId);
            $this->assertSame($postedRecord, collect($originalCut['records'])->firstWhere('identity', $observed['identity']));
            $expectConversionRejection = function () use ($reader, $received) {
                try {
                    DB::transaction(fn() => $reader->assertCurrent($received));
                    $this->fail('Una nota con vínculo de conversión necesita revisión.');
                } catch (ApiProblem $e) {
                    $this->assertSame('SAB_SALE_NOTE_HAS_INVOICE', $e->errorCode);
                }
            };
            $expectConversionRejection();
            DB::table('documents')->where('id', $fixture['id'])->update([
                'sale_notes_relateds' => null,
                'sale_note_id' => $noteId,
                'state_type_id' => '11',
            ]);
            $expectConversionRejection();
            DB::table('documents')->where('id', $fixture['id'])->update(['sale_note_id' => null]);
            DB::table('sale_notes')->where('id', $noteId)->update(['document_id' => $fixture['id'] + 1000000]);
            $expectConversionRejection();
            DB::table('sale_notes')->where('id', $noteId)->update(['document_id' => null]);
            DB::table('documents')->where('id', $fixture['id'])->update(['sale_notes_relateds' => '[{"name":"sin identificador"}]']);
            try {
                DB::transaction(fn() => $reader->assertCurrent($received));
                $this->fail('Una relación histórica sin identificador requiere revisión.');
            } catch (ApiProblem $e) {
                $this->assertSame('SAB_SALE_NOTE_LINK_UNVERIFIED', $e->errorCode);
            }
            DB::table('documents')->where('id', $fixture['id'])->update(['sale_notes_relateds' => null]);
            DB::transaction(fn() => $reader->assertCurrent($received));
            $unlinkedCut = $service->show($service->capture($filters, $this->admin->id, 'sale-note-active-after-book-reversal-' . Str::uuid())['run_id']);
            $unlinked = collect($unlinkedCut['records'])->firstWhere('identity', $observed['identity']);
            $this->assertSame('no_active_book_effect', $unlinked['current']['book_comparison']['status']);
            $this->assertContains('sale_note_book_effect_missing', $unlinked['issues']);
            $writer = $this->captureConnection('sale_note_conversion_writer');
            $timeout = DB::selectOne('SHOW lock_timeout', [], false)->lock_timeout;
            DB::statement("SET lock_timeout = '1s'");
            $writer->beginTransaction();
            try {
                $writer->table('sale_notes')->where('id', $noteId)->update(['document_id' => $fixture['id']]);
                try {
                    DB::transaction(fn() => $reader->assertCurrent($received));
                    $this->fail('La nota debe esperar a la conversión concurrente.');
                } catch (\Illuminate\Database\QueryException $e) {
                    $this->assertSame('55P03', $e->errorInfo[0]);
                }
                $writer->commit();
            } finally {
                if ($writer->transactionLevel()) { $writer->rollBack(); }
                app('db')->purge('sale_note_conversion_writer');
                DB::selectOne("SELECT set_config('lock_timeout', ?, false)", [$timeout], false);
            }
            $expectConversionRejection();
            DB::table('sale_notes')->where('id', $noteId)->update(['document_id' => null]);
            DB::table('sale_notes')->where('id', $noteId)->update(['external_id' => (string) Str::uuid()]);
            try {
                $reader->receive('sale_notes', $noteId, $this->admin->id);
                $this->fail('El identificador reutilizado debe rechazarse.');
            } catch (ApiProblem $e) {
                $this->assertSame('SOURCE_CONTEXT_CHANGED', $e->errorCode);
            }
            DB::table('sale_notes')->where('id', $noteId)->update(['issuer_rif' => 'J999999999']);
            $this->assertNotContains($noteId, array_column($reader->listing('sale_notes', $filters)['data'], 'id'));
            $unavailable = $reader->receive('sale_notes', $noteId, $this->admin->id);
            $this->assertTrue($unavailable['requires_reconciliation']);
            $observed = SourceVersion::where('source_document_id', $received->id)->latest('revision')->firstOrFail();
            $this->assertSame('missing', $observed->snapshot['availability']);
            $this->assertArrayNotHasKey('amounts', $observed->snapshot);
        } finally {
            $schema->drop('sale_note_payments');
            $schema->drop('quotation_payments');
            $schema->drop('sale_notes');
            $schema->drop('persons');
            $schema->drop('quotations');
            if ($addedRelated) {
                $schema->table('documents', fn($table) => $table->dropColumn('sale_notes_relateds'));
            }
            if ($addedSaleNoteColumn) {
                $schema->table('documents', fn($table) => $table->dropColumn('sale_note_id'));
            }
        }
    }

    public function test_reconciliation_links_direct_commercial_origins_only_to_attributed_invoices(): void
    {
        $fixture = $this->nativeSourceFixture();
        $date = $fixture['document']->issue_date->toDateString();
        $schema = DB::getSchemaBuilder();
        foreach (['quotations', 'technical_services'] as $table) {
            $schema->create($table, function ($table) {
                $table->increments('id');
                $table->date('date_of_issue');
            });
        }
        foreach (['quotation_payments' => 'quotation_id', 'technical_service_payments' => 'technical_service_id'] as $name => $field) {
            $schema->create($name, function ($table) use ($field) {
                $table->increments('id');
                $table->unsignedInteger($field);
                $table->date('date_of_payment');
                $table->string('currency_type_id');
                $table->string('payment_method_type_id');
                $table->decimal('original_amount', 30, 12);
                $table->decimal('payment', 30, 12)->default(100);
                $table->decimal('exchange_rate', 30, 12)->default(1);
                $table->decimal('change', 30, 12);
            });
        }
        $schema->table('documents', function ($table) {
            $table->unsignedInteger('quotation_id')->nullable();
            $table->unsignedInteger('technical_service_id')->nullable();
        });
        $schema->create('persons', function ($table) {
            $table->increments('id');
            $table->string('number');
        });
        try {
            $quote = DB::table('quotations')->insertGetId(['date_of_issue' => $date]);
            $service = DB::table('technical_services')->insertGetId(['date_of_issue' => $date]);
            DB::table('documents')->where('id', $fixture['id'])->update(['quotation_id' => $quote, 'technical_service_id' => $service]);
            $capture = fn($previous = []) => DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($date, $date, ['id' => (string) $fixture['document']->source_company_id, 'tax_id' => $this->a->tax_id], $previous));
            $payment = DB::table('quotation_payments')->insertGetId(['quotation_id' => $quote,
                'date_of_payment' => $date, 'currency_type_id' => 'VES', 'payment_method_type_id' => 'cash-prueba',
                'original_amount' => '100', 'change' => '0']);
            DB::table('global_payments')->insert(['payment_type' => \Modules\Sale\Models\QuotationPayment::class,
                'payment_id' => $payment, 'destination_type' => \App\Models\Tenant\Cash::class,
                'destination_id' => 8, 'cash_session_id' => 8, 'report_context' => json_encode(['version' => 2,
                    'currency_type_id' => 'VES', 'date' => $date, 'direction' => 'income', 'method' => [
                        'catalog' => 'payment_method_types', 'id' => 'cash-prueba', 'collection_kind' => 'cash',
                        'cash_currency_type_id' => 'VES',
                    ]])]);
            $application = $this->reconciliationPayment($fixture['id'], $date, [
                'payment_method_type_id' => 'cash-prueba', 'reference' => null,
                'payment_method_snapshot' => json_encode(['catalog' => 'payment_method_types', 'id' => 'cash-prueba',
                    'collection_kind' => 'cash', 'cash_currency_type_id' => 'VES', 'receipt_origin' => [
                        'type' => \Modules\Sale\Models\QuotationPayment::class, 'id' => (string) $payment,
                        'quotation_id' => (string) $quote,
                    ]], JSON_THROW_ON_ERROR),
            ]);
            $before = $capture();
            $cash = collect($before)->firstWhere('identity', 'quotation_payments:' . $payment);
            $this->assertSame('active', $cash['current']['state']);
            $movement = $cash['current']['movement'];
            $this->assertSame('cash', $movement['kind']);
            $this->assertSame('8', $movement['destination_id']);
            $this->assertSame($date, $movement['date']);
            $this->assertNull($movement['reversed_on']);
            $this->assertReconciliationFraction('100', $movement['amount']);
            $this->assertCount(1, $cash['current']['applications']);
            $reuse = $cash['current']['applications'][0];
            $this->assertSame('document_payments:' . $application, $reuse['payment_source_id']);
            $this->assertSame('documents:' . $fixture['id'], $reuse['conversion_record']);
            $this->assertSame('reused_application', $reuse['state']);
            $this->assertSame('review_required', $reuse['book_comparison']['status']);
            $applicationRecord = collect($before)->first(fn($record) =>
                ($record['current']['receipt_origin']['id'] ?? null) === (string) $payment);
            $this->assertReconciliationFraction('0', $applicationRecord['current']['physical_cash']);
            DB::table('document_payments')->where('id', $application)->update(['payment' => '99']);
            $mismatch = collect($capture())->firstWhere('identity', $cash['identity']);
            $this->assertSame('unverifiable', $mismatch['current']['applications'][0]['state']);
            $this->assertContains('commercial_receipt_application_unverified', $mismatch['issues']);
            $this->assertCount(1, $cash['metrics']);
            $this->assertReconciliationFraction('100', $cash['metrics'][0]['amounts']['cash']);
            $own = collect($before)->firstWhere('identity', 'documents:' . $fixture['id']);
            $this->assertSame('quotations:' . $quote, $own['commercial_origins']['quotations']['source_id']);
            $this->assertSame('technical_services:' . $service, $own['commercial_origins']['technical_services']['source_id']);
            $this->assertCount(1, collect($own['metrics'])->where('scope', 'documents')->where('side', 'source'));
            $nextDate = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
            $technicalPayment = DB::table('technical_service_payments')->insertGetId(['technical_service_id' => $service,
                'date_of_payment' => $nextDate, 'currency_type_id' => 'VES', 'payment_method_type_id' => 'cash-prueba',
                'original_amount' => '75.05', 'change' => '2.95']);
            DB::table('global_payments')->insert(['payment_type' => \Modules\Sale\Models\TechnicalServicePayment::class,
                'payment_id' => $technicalPayment, 'destination_type' => \App\Models\Tenant\Cash::class,
                'destination_id' => 8, 'cash_session_id' => 8, 'report_context' => json_encode(['version' => 2,
                    'currency_type_id' => 'VES', 'date' => $nextDate, 'direction' => 'income', 'method' => [
                        'catalog' => 'payment_method_types', 'id' => 'cash-prueba', 'collection_kind' => 'cash',
                        'cash_currency_type_id' => 'VES',
                    ]])]);
            $later = DB::readSnapshot(fn() => collect(app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($nextDate, $nextDate, ['id' => (string) $fixture['document']->source_company_id])));
            $cash = $later->firstWhere('identity', 'technical_service_payments:' . $technicalPayment);
            $this->assertSame('active', $cash['current']['state']);
            $this->assertReconciliationFraction('75.05', $cash['metrics'][0]['amounts']['cash']);
            $this->assertReconciliationFraction('2.95', $cash['current']['recorded_change']);
            $this->assertCount(1, $cash['metrics']);
            $this->assertSame([], $later->firstWhere('identity', $own['identity'])['metrics']);
            $global = DB::table('global_payments')->where('id', $movement['id'])->first();
            $duplicate = (array) $global;
            unset($duplicate['id']);
            $duplicateId = DB::table('global_payments')->insertGetId($duplicate);
            $ambiguous = collect($capture())->firstWhere('identity', 'quotation_payments:' . $payment);
            $this->assertNull($ambiguous['current']['movement']);
            $this->assertContains('commercial_receipt_cash_unverified', $ambiguous['issues']);
            DB::table('global_payments')->where('id', $duplicateId)->delete();

            $foreign = (array) DB::table('documents')->find($fixture['id']);
            unset($foreign['id']);
            $foreign['issuer'] = json_encode(['number' => $this->b->tax_id]);
            $foreign['number']++;
            DB::table('documents')->insert($foreign);
            $changed = collect($capture($before))->firstWhere('identity', $own['identity']);
            $this->assertArrayNotHasKey('commercial_origins', $changed);
            $this->assertSame($own['commercial_origins'], $changed['previous_commercial_origins']);
            $this->assertContains('commercial_origin_changed', $changed['issues']);

            DB::table('documents')->where('quotation_id', $quote)->update(['quotation_id' => null]);
            $context = json_decode($global->report_context, true, 512, JSON_THROW_ON_ERROR);
            $context['commercial_origin'] = ['version' => 1, 'company_id' => (string) $fixture['document']->source_company_id,
                'issuer_rif' => $this->a->tax_id, 'payment_id' => (string) $payment, 'owner_id' => (string) $quote,
                'customer_id' => '23'];
            DB::table('global_payments')->where('id', $global->id)->update(['report_context' => json_encode($context)]);
            $standalone = collect($capture())->firstWhere('identity', 'quotation_payments:' . $payment);
            $this->assertSame('recorded_commercial_issuer', $standalone['current']['attribution']['basis']);
            $this->assertSame('23', $standalone['current']['attribution']['customer_id']);
            $this->assertSame([], $standalone['current']['conversion_records']);
            $this->assertReconciliationFraction('100', $standalone['current']['cash']);
            $lookup = fn() => DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->commercialAdvanceReceipt('quotation_payments:' . $payment, lock: true));
            $this->assertSame($standalone['current']['movement'], $lookup()['current']['movement']);
            $party = $fixture['config']['party'];
            DB::table('persons')->insert(['id' => 23, 'number' => $party->tax_id]);
            $cashAccount = \Modules\Accounting\Models\Account::where('auxiliary', 'cash')->where('posting', true)->firstOrFail();
            $advance = app(\Modules\Accounting\Services\CommercialAdvanceAccounting::class);
            $params = ['quotation_payments:' . $payment, $cashAccount->id, $this->invoiceAccounts()['counterparty'],
                $party->id, $this->admin->id];
            $controller = app(\Modules\Accounting\Http\Controllers\CommercialAdvanceController::class);
            $preview = $controller->show($this->a->id, 'quotation', (string) $payment, $advance)['data'];
            $paramsPayload = ['cash_account_id' => $cashAccount->id, 'receivable_account_id' => $params[2],
                'third_party_id' => $party->id];
            $request = function (string $hash) use ($paramsPayload) {
                $request = \Illuminate\Http\Request::create('/', 'POST', $paramsPayload + ['source_hash' => $hash],
                    server: ['HTTP_IDEMPOTENCY_KEY' => 'commercial-advance-test']);
                $request->setUserResolver(fn() => $this->admin);
                return $request;
            };
            try {
                $controller->propose($request(str_repeat('0', 64)), $this->a->id, 'quotation', (string) $payment, $advance);
                $this->fail('La propuesta requiere la huella vigente.');
            } catch (ApiProblem $error) {
                $this->assertSame('COMMERCIAL_ADVANCE_SOURCE_CHANGED', $error->errorCode);
            }
            $response = $controller->propose($request($preview['source_hash']), $this->a->id, 'quotation', (string) $payment, $advance);
            $replay = $controller->propose($request($preview['source_hash']), $this->a->id, 'quotation', (string) $payment, $advance);
            $this->assertSame($response['data']['id'], $replay['data']['id']);
            $entry = JournalEntry::findOrFail($response['data']['id']);
            $this->assertSame($entry->id, $advance->prepare(...$params)->id);
            $posted = $this->postPrepared($entry, 'commercial-advance-' . Str::uuid());
            $item = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $posted->id)->sole();
            $this->assertSame('advance', $item->nature);
            $this->assertSame('100.000000000000', $item->remaining_original);
            $this->assertTrue($advance->createdAdvance($item));
            $cotejo = collect($capture())->firstWhere('identity', 'quotation_payments:' . $payment);
            $this->assertSame('matched', $cotejo['current']['book_comparison']['status']);
            $this->assertSame($posted->id, $cotejo['current']['book_comparison']['entry_id']);
            $this->assertNotContains('commercial_receipt_accounting_link_missing', $cotejo['issues']);
            $documents = app(\Modules\Accounting\Services\DocumentService::class);
            $invoice = $fixture['document']->fresh();
            $invoice = $documents->validate($invoice->id, $invoice->version, ['source_confirmed' => true, 'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
            $sale = $this->postPrepared(
                $documents->propose($invoice->id, $invoice->version, $date, $this->invoiceAccounts(), $this->admin->id),
                'commercial-invoice-' . Str::uuid()
            );
            $debt = \Modules\Accounting\Models\OpenItem::where('origin_entry_id', $sale->id)->sole();
            $settlement = app(\Modules\Accounting\Services\SettlementService::class)->prepare([
                'direction' => 'compensation', 'side' => 'receivable', 'accounting_date' => $date,
                'third_party_id' => $party->id, 'currency' => 'VES', 'exchange_rate' => '1',
                'reference' => 'Aplicación ficticia del anticipo',
                'exchange_source' => 'Moneda del libro', 'exchange_date' => $date,
                'evidence_reference' => 'Prueba de anticipo', 'rate_reason' => null, 'tax_review_reference' => null,
                'applications' => [
                    ['open_item_id' => $item->id, 'original_amount' => '100'],
                    ['open_item_id' => $debt->id, 'original_amount' => '100'],
                ],
            ], $this->admin->id);
            $this->assertSame([$item->account_id], $settlement->lines()->get()->pluck('account_id')->unique()->values()->all());
            $applied = $this->postPrepared($settlement, 'commercial-application-' . Str::uuid());
            $this->assertSame('settled', $item->fresh()->status);
            $this->assertSame('1060.000000000000', $debt->fresh()->remaining_original);
            $entries = app(\Modules\Accounting\Services\EntryService::class);
            $advanceReversal = fn() => $entries->prepareReversal(
                $posted->id, $date, 'Reverso del cobro comercial ficticio', $this->admin->id
            );
            try {
                $advanceReversal();
                $this->fail('El reverso requiere comprobar el movimiento en SAB.');
            } catch (ApiProblem $error) {
                $this->assertSame('COMMERCIAL_ADVANCE_REVERSAL_UNVERIFIED', $error->errorCode);
            }
            $context['reversal'] = ['date' => $date . ' 13:00:00', 'reason' => 'Reverso de prueba',
                'amounts' => D::snapshot(['amount' => '100', 'principal' => '100', 'tax' => '0'])];
            DB::table('global_payments')->where('id', $global->id)->update(['report_context' => json_encode($context)]);
            try {
                $advanceReversal();
                $this->fail('Debe reversarse primero la aplicación del anticipo.');
            } catch (ApiProblem $error) {
                $this->assertSame('SETTLED_SOURCE', $error->errorCode);
            }
            $reverse = app(\Modules\Accounting\Services\EntryService::class)->prepareReversal(
                $applied->id, $date, 'Reverso de la aplicación ficticia del anticipo', $this->admin->id
            );
            $this->postPrepared($reverse, 'commercial-application-reverse-' . Str::uuid());
            $this->assertSame('100.000000000000', $item->fresh()->remaining_original);
            $this->assertSame('1160.000000000000', $debt->fresh()->remaining_original);
            $context['commercial_origin']['issuer_rif'] = $this->b->tax_id;
            DB::table('global_payments')->where('id', $global->id)->update(['report_context' => json_encode($context)]);
            $this->assertNull(collect($capture())->firstWhere('identity', 'quotation_payments:' . $payment));
            try {
                $lookup();
                $this->fail('Una consulta directa no puede acreditar un cobro de otra empresa.');
            } catch (ApiProblem $error) {
                $this->assertSame('COMMERCIAL_ADVANCE_SOURCE_UNVERIFIED', $error->errorCode);
            }
            $context['commercial_origin']['issuer_rif'] = $this->a->tax_id;
            DB::table('global_payments')->where('id', $global->id)->update(['report_context' => json_encode($context)]);
            DB::table('quotation_payments')->where('id', $payment)->delete();
            $reversedAdvance = $this->postPrepared($advanceReversal(), 'commercial-cash-reverse-' . Str::uuid());
            $this->assertSame($posted->id, $reversedAdvance->reversal_of);
            $afterReversal = collect($capture([$cotejo]))->firstWhere('identity', 'quotation_payments:' . $payment);
            $this->assertSame('reversed', $afterReversal['current']['state']);
            $this->assertSame('matched', $afterReversal['current']['book_comparison']['status']);
            $this->assertSame($reversedAdvance->id, $afterReversal['current']['book_comparison']['reversal_id']);
            $this->assertSame($date, $afterReversal['current']['movement']['reversed_on']);
            $this->assertReconciliationFraction('0', $afterReversal['current']['cash']);
            $this->assertSame([], $afterReversal['issues']);
            $this->assertSame('reversed', $item->fresh()->status);
            $this->assertSame('0.000000000000', $item->fresh()->remaining_original);
        } finally {
            $schema->table('documents', fn($table) => $table->dropColumn(['quotation_id', 'technical_service_id']));
            $schema->drop('persons');
            $schema->drop('technical_service_payments');
            $schema->drop('quotation_payments');
            $schema->drop('quotations');
            $schema->drop('technical_services');
        }
    }

    public function test_reconciliation_creates_a_task_for_an_unchanged_received_source_with_an_unsupported_state(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture);
        DB::table('documents')->where('id', $fixture['id'])->update(['state_type_id' => '02']);
        $received = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id)['data'];
        $service = app(ReconciliationService::class);
        $data = $service->show($service->capture($filters, $this->admin->id, 'pending-state-' . Str::uuid())['run_id']);
        $this->assertSame(['source_state_requires_review'], $data['records'][0]['issues']);
        $this->assertSame($received->source_revision, $data['records'][0]['document']['applied_revision']);
        $this->assertSame(1, $data['manifest']['difference_count']);
        $this->assertFalse($data['manifest']['no_differences_within_evaluated_scope']);
        $this->assertFalse($data['manifest']['comparison_complete']);
        $this->assertCount(1, $data['tasks']);
        $this->assertSame($data['records'][0]['evidence_hash'], $data['tasks'][0]['evidence_hash']);
        $this->assertSame('open', $data['tasks'][0]['status']);
    }

    public function test_monthly_close_freezes_the_verified_reconciliation_for_its_interval(): void
    {
        \Illuminate\Support\Facades\Date::setTestNow(now('America/Caracas')->startOfYear()->addDays(30)->setHour(12));
        $fixture = $this->nativeSourceFixture();
        $sourceId = (string) $fixture['document']->source_company_id;
        $closing = app(\Modules\Accounting\Services\ClosingService::class);
        $period = \Modules\Accounting\Models\Period::where('month', 1)->firstOrFail();
        PeriodWorkpaperFixture::seed($period, $this->admin->id);
        $before = $closing->preview($period->id);
        $this->assertNull($before['source_reconciliation']);
        $from = $before['from'];
        $to = $before['to'];
        $reconciliation = app(ReconciliationService::class);
        $filters = ['from' => $from, 'to' => $to, 'source_company_id' => $sourceId];
        $run = $reconciliation->capture($filters, $this->admin->id, 'close-reconciliation-' . Str::uuid());
        $reconciliation->capture([...$filters, 'to' => $from], $this->admin->id, 'close-partial-' . Str::uuid());
        $review = $closing->preview($period->id);
        $evidence = $review['source_reconciliation'];
        $this->assertSame($run['run_id'], $evidence['run_id']);
        $this->assertSame($run['manifest_hash'], $evidence['manifest_hash']);
        $this->assertFalse($evidence['comparison_complete']);
        $this->assertNull($evidence['fiscal_boundary']);
        $this->assertNotSame($before['review_token'], $review['review_token']);

        $input = ['review_token' => $before['review_token'], 'reason' => 'Cierre ficticio del período verificado.',
            'attestations' => array_fill_keys($closing::ATTESTATIONS, 'Revisión del papel de trabajo ficticio.'),
            'exceptions' => array_fill_keys(array_keys($review['pending']), 'Pendiente ficticio identificado y documentado.')];
        try {
            $closing->close($period->id, $period->version, $input, $this->admin->id, 'close-stale-' . Str::uuid());
            $this->fail('Un nuevo corte debe invalidar la revisión anterior.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_REVIEW_CHANGED', $problem->errorCode);
        }
        $this->assertSame(['open' => 1, 'reviewed' => 0, 'confirmed' => 0], $evidence['task_status_counts']);
        $manifest = $reconciliation->show($run['run_id']);
        $task = $manifest['tasks'][0];
        app(\Modules\Accounting\Services\ReconciliationTaskService::class)->decide($task['id'], 1, 'review',
            $this->taskReviewInput(['run' => $manifest, 'task' => $task]), $this->admin->id, 'closing-task-review-' . Str::uuid());
        $currentReview = $closing->preview($period->id);
        $currentEvidence = $currentReview['source_reconciliation'];
        $this->assertSame($evidence['manifest_hash'], $currentEvidence['manifest_hash']);
        $this->assertSame(['open' => 0, 'reviewed' => 1, 'confirmed' => 0], $currentEvidence['task_status_counts']);
        $this->assertNotSame($evidence['task_evidence_sha256'], $currentEvidence['task_evidence_sha256']);
        try {
            $closing->close($period->id, $period->version,
                [...$input, 'review_token' => $review['review_token']], $this->admin->id, 'close-stale-task-' . Str::uuid());
            $this->fail('El cierre debe conservar el tratamiento vigente de las diferencias.');
        } catch (ApiProblem $problem) {
            $this->assertSame('CLOSE_REVIEW_CHANGED', $problem->errorCode);
        }
        $closed = $closing->close($period->id, $period->version,
            [...$input, 'review_token' => $currentReview['review_token']], $this->admin->id, 'close-reviewed-' . Str::uuid());
        $snapshot = $closing->snapshot($period->id, $closed['review_id']);
        $this->assertEquals($currentEvidence, $snapshot['snapshot']['source_reconciliation']);
        $this->assertSame($closed['snapshot_sha256'], $snapshot['snapshot_sha256']);
    }

    public function test_reconciliation_freezes_the_source_binding_and_can_recover_an_older_confirmed_capture_after_relinking(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $source = (string) app(CompanyContext::class)->company()->settings['source_company_id'];
        $service = app(ReconciliationService::class); $key = 'bound-capture-' . Str::uuid(); $input = [...$filters, 'source_company_id' => $source];
        $original = $service->capture($input, $this->admin->id, $key);
        $replacement = DB::table('companies')->insertGetId(['name' => 'Otro vínculo ficticio', 'number' => $this->a->tax_id]);
        $this->a->settings = [...$this->a->settings, 'source_company_id' => $replacement]; $this->a->save(); app(CompanyContext::class)->set($this->a->fresh());
        $this->assertSame($original, $service->capture($input, $this->admin->id, $key));
        try { $service->capture($input, $this->admin->id, 'stale-binding-' . Str::uuid()); $this->fail('Una nueva captura no puede cambiar de origen bajo el envío congelado.'); }
        catch (ApiProblem $problem) { $this->assertSame('SOURCE_BINDING_CHANGED', $problem->errorCode); }
        $this->assertSame(1, ReconciliationRun::count());
        $this->assertSame($source, $service->show($original['run_id'])['manifest']['source']['id']);
    }

    public static function brokenReconciliationRestores(): array { return [['missing_page'], ['altered_page']]; }

    /** @dataProvider brokenReconciliationRestores */
    public function test_reconciliation_rejects_incomplete_or_altered_restored_pages_without_showing_partial_totals(string $change): void
    {
        $fixture = $this->nativeSourceFixture(); $service = app(ReconciliationService::class); $original = $service->capture($this->reconciliationFilters($fixture), $this->admin->id, 'restore-basis-' . Str::uuid());
        $basis = $service->show($original['run_id']); $source = ReconciliationRun::findOrFail($original['run_id']); $records = $basis['records']; $records[0]['task_id'] = (string) Str::uuid(); $id = (string) Str::uuid();
        $pageHash = \Modules\Accounting\Support\ReconciliationHash::page($source->organization_id, $source->company_id, $id, 1, $records); $manifest = $source->manifest; $manifest['pages'][0]['hash'] = $pageHash;
        $restored = new ReconciliationRun([...$source->only(['source_company_id', 'from_date', 'to_date', 'captured_at', 'created_by', 'created_by_name', 'record_count', 'page_count', 'difference_count']), 'id' => $id, 'sequence' => 2, 'manifest' => $manifest]);
        $restored->forceFill(['organization_id' => $source->organization_id, 'company_id' => $source->company_id]); $restored->manifest_hash = \Modules\Accounting\Support\ReconciliationHash::manifest($restored->getAttributes()); $restored->save();
        ReconciliationTask::create(['id' => $records[0]['task_id'], 'run_id' => $id, 'source_identity' => $records[0]['identity'], 'page_number' => 1, 'evidence_hash' => $records[0]['evidence_hash'], 'title' => 'Tarea restaurada ficticia']);
        if ($change === 'altered_page') { $records[0]['current']['amounts']['total'] = '999999'; ReconciliationPage::create(['run_id' => $id, 'page_number' => 1, 'record_count' => 1, 'records' => $records, 'content_hash' => $pageHash]); }
        try { $service->show($id); $this->fail('La recuperación no puede certificar una página ausente o alterada.'); }
        catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_INTEGRITY', $problem->errorCode); }
        $this->assertSame($basis, $service->show($original['run_id']));
    }

    public function test_reconciliation_rejects_an_existing_read_view_before_acquiring_the_capture_lock(): void
    {
        $fixture = $this->nativeSourceFixture(); DB::beginTransaction();
        try {
            DB::table('documents')->count();
            try { app(ReconciliationService::class)->capture($this->reconciliationFilters($fixture), $this->admin->id, 'nested-cut-' . Str::uuid()); $this->fail('No se reutiliza una vista establecida antes del bloqueo.'); }
            catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', $problem->errorCode); }
        } finally { DB::rollBack(); }
        $this->assertSame(0, ReconciliationRun::count());
    }

    public function test_reconciliation_uses_one_read_view_when_a_second_connection_adds_a_payment_between_source_queries(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture);
        app('config')->set('database.connections.reconciliation_writer', DB::getConfig());
        $writer = app('db')->connection('reconciliation_writer'); $original = DB::getEventDispatcher(); $events = new \Illuminate\Events\Dispatcher(app()); $inserted = false;
        $events->listen(\Illuminate\Database\Events\QueryExecuted::class, function ($event) use ($writer, $fixture, $filters, &$inserted) {
            if (!$inserted && str_contains($event->sql, 'from "documents"') && str_contains($event->sql, '"date_of_issue" between')) {
                $inserted = true;
                $writer->table('document_payments')->insert(['document_id' => $fixture['id'], 'date_of_payment' => $filters['from'], 'payment' => '100', 'original_amount' => '100', 'tax_amount' => '0', 'currency_type_id' => 'VES', 'exchange_rate' => '1', 'payment_method_snapshot' => '{}']);
            }
        });
        DB::setEventDispatcher($events);
        try { $first = app(ReconciliationService::class)->capture($filters, $this->admin->id, 'consistent-cut-' . Str::uuid()); }
        finally { DB::setEventDispatcher($original); app('db')->purge('reconciliation_writer'); }
        $this->assertTrue($inserted); $service = app(ReconciliationService::class); $firstData = $service->show($first['run_id']);
        $this->assertCount(0, collect($firstData['records'])->where('kind', 'source_payment'));
        $next = $service->show($service->capture($filters, $this->admin->id, 'consistent-next-' . Str::uuid())['run_id']);
        $this->assertCount(1, collect($next['records'])->where('kind', 'source_payment'));
        $this->assertSame($firstData, $service->show($first['run_id']));
    }

    /** @dataProvider ambiguousReconciliationMethods */
    public function test_reconciliation_does_not_assume_physical_ownership_from_an_ambiguous_payment_method(?string $method): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture);
        $payment = $this->reconciliationPayment($fixture['id'], $filters['from'], ['payment_method_snapshot' => $method]);
        $service = app(ReconciliationService::class); $data = $service->show($service->capture($filters, $this->admin->id, 'ambiguous-receipt-' . Str::uuid())['run_id']);
        $record = collect($data['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertNull($record['current']['physical_cash']); $this->assertNull($record['current']['net_received']);
        $this->assertContains('payment_provenance_unverifiable', $record['issues']);
        $this->assertReconciliationFraction(100, $record['current']['document_applied']);
        $cash = collect($data['manifest']['groups'])->firstWhere('scope', 'physical_cash')['sides']['source']['amounts']['cash'];
        $this->assertSame(0, $cash['known_count']);
        $this->assertSame(1, $cash['unknown_count']);
        $this->assertNull($cash['total']);
        $this->assertFalse($cash['complete']);
    }

    public function test_reconciliation_separates_net_receipt_from_cash_inflow_with_recorded_change_disbursement(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture);
        $payment = $this->reconciliationPayment($fixture['id'], $filters['from'], ['change' => '20', 'fiscal_context' => json_encode(['change_disbursement' => ['version' => 1]])]);
        $service = app(ReconciliationService::class);
        $missing = $service->show($service->capture($filters, $this->admin->id, 'cash-missing-' . Str::uuid())['run_id']);
        $unconfirmed = collect($missing['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertReconciliationFraction(100, $unconfirmed['current']['net_received']);
        $this->assertNull($unconfirmed['current']['physical_cash']);
        $this->assertContains('physical_payment_unverifiable', $unconfirmed['issues']);
        $movement = $this->reconciliationReceiptMovement($payment, $filters['from']);
        $data = $service->show($service->capture($filters, $this->admin->id, 'cash-change-' . Str::uuid())['run_id']);
        $record = collect($data['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertSame((string) $movement, $record['cash_movement']['id']);
        $this->assertNull(collect($service->show($missing['id'])['records'])->firstWhere('identity', 'document_payments:' . $payment)['current']['physical_cash']);
        $this->assertReconciliationFraction(100, $record['current']['net_received']); $this->assertReconciliationFraction(120, $record['current']['physical_cash']);
        $this->assertSame('net_plus_separate_change', $record['current']['cash_basis']);
        $this->assertContains('change_disbursement_source_unverified', $record['issues']);
        $this->assertReconciliationFraction(100, collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'net_receipts')['sides']['source']['amounts']['net']['total']);
    }

    public function test_reconciliation_captures_verified_change_in_the_disbursement_currency(): void
    {
        $fixture = $this->nativeIgtfFixture(true, true);
        $filters = ['from' => $fixture['date'], 'to' => $fixture['date']];
        $service = app(ReconciliationService::class);
        $data = $service->show($service->capture($filters, $this->admin->id, 'cash-change-proof-' . Str::uuid())['run_id']);
        $record = collect($data['records'])->firstWhere('identity', 'document_payments:' . $fixture['receipt']);
        $this->assertCount(1, $record['change_disbursements']);
        $this->assertNotContains('change_disbursement_source_unverified', $record['issues']);
        $group = collect($data['manifest']['groups'])->firstWhere('scope', 'change_disbursements');
        $this->assertSame('VES', $group['currency']);
        $this->assertReconciliationFraction('2', $group['sides']['source']['amounts']['cash']['total']);

        DB::table('document_change_disbursements')->where('document_payment_id', $fixture['receipt'])->update([
            'original_amount' => '2.01',
            'calculation_snapshot' => json_encode(D::snapshot(['original_amount' => '2.01', 'source_equivalent' => '0.201'])),
        ]);
        foreach (['0.001' => true, '0.002' => false] as $residue => $verified) {
            DB::table('document_payments')->where('id', $fixture['receipt'])->update([
                'fiscal_context' => json_encode(['change_disbursement' => ['version' => 1,
                    'calculation_snapshot' => D::snapshot([
                        'change' => '0.20', 'source_equivalent' => '0.201', 'settlement_adjustment' => $residue,
                    ]),
                ]]),
            ]);
            $next = $service->show($service->capture($filters, $this->admin->id, 'cash-change-residue-' . Str::uuid())['run_id']);
            $changed = collect($next['records'])->firstWhere('identity', 'document_payments:' . $fixture['receipt']);
            $this->assertSame(!$verified, in_array('change_disbursement_source_unverified', $changed['issues'], true));
            $this->assertSame($verified, isset($changed['change_disbursements']));
            if ($verified) {
                $this->assertReconciliationFraction('2.01', $changed['change_disbursements'][0]['amount']);
            }
        }
    }

    public function test_reconciliation_flags_verified_ordinary_change_without_accounting_evidence(): void
    {
        $fixture = $this->nativeIgtfFixture(true, true);
        $payment = DB::table('document_payments')->find($fixture['receipt']);
        $snapshot = json_decode($payment->calculation_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $snapshot['values']['tax_amount'] = D::fraction('0');
        DB::table('document_payments')->where('id', $fixture['receipt'])->update([
            'tax_amount' => '0', 'calculation_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        ]);
        $service = app(ReconciliationService::class);
        $filters = ['from' => $fixture['date'], 'to' => $fixture['date']];
        $cut = $service->show($service->capture($filters, $this->admin->id, 'ordinary-change-' . Str::uuid())['run_id']);
        $record = collect($cut['records'])->firstWhere('identity', 'document_payments:' . $fixture['receipt']);
        $this->assertContains('change_disbursement_accounting_unverified', $record['issues']);
        $this->assertNotContains('change_disbursement_source_unverified', $record['issues']);
        $this->assertNotNull(collect($cut['tasks'])->firstWhere('id', $record['task_id']));
        $group = collect($cut['manifest']['groups'])->firstWhere('scope', 'change_disbursements');
        $this->assertSame(['source'], array_keys($group['sides']));
        $this->assertReconciliationFraction('2', $group['sides']['source']['amounts']['cash']['total']);

        $preview = app(\Modules\Accounting\Services\NativeOrdinaryReceiptWithChange::class);
        try {
            $preview->preview($fixture['receipt']);
            $this->fail('El cobro con componente fiscal no se puede tratar como ordinario.');
        } catch (ApiProblem $problem) {
            $this->assertSame('ORDINARY_RECEIPT_FISCAL_COMPONENT', $problem->errorCode);
        }
        DB::table('document_taxes')->where('id', $fixture['tax'])->delete();
        DB::table('document_payments')->where('id', $fixture['derived'])->delete();
        $proof = $preview->preview($fixture['receipt']);
        $this->assertSame($record['identity'], $proof['source']['payment_identity']);
        $this->assertSame($fixture['document']->id, $proof['source']['document_id']);
        $this->assertReconciliationFraction('5.20', $proof['source']['payment']['physical_cash']);
        $this->assertReconciliationFraction('5', $proof['source']['payment']['net_received']);
        $this->assertReconciliationFraction('2', $proof['source']['change_disbursements'][0]['amount']);
        $this->assertSame($proof, $preview->preview($fixture['receipt']));

        DB::table('documents')->where('id', $fixture['id'])->update(['total' => '1160', 'total_taxes' => '160']);
        $invoice = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id)['data'];
        $documents = app(\Modules\Accounting\Services\DocumentService::class);
        $invoice = $documents->validate($invoice->id, $invoice->version, ['source_confirmed' => true,
            'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $accounts = \Modules\Accounting\Models\Account::get()->keyBy('code');
        $invoiceEntry = $documents->propose($invoice->id, $invoice->version, $fixture['date'], [
            'counterparty' => $accounts['1.1.03']->id, 'base' => $accounts['4.1']->id, 'vat' => $accounts['2.1.02']->id,
        ], $this->admin->id);
        $this->postPrepared($invoiceEntry, 'ordinary-change-invoice-' . Str::uuid());
        $proof = $preview->preview($fixture['receipt']);
        $changeId = $proof['source']['change_disbursements'][0]['id'];
        $request = ['source_hash' => $proof['source_hash'], 'accounting_date' => $fixture['date'],
            'destination_reference' => 'Soporte ficticio de caja y vuelto.',
            'cash_account_id' => $accounts['1.1.01']->id, 'change_accounts' => [$changeId => $accounts['1.1.01']->id]];
        $entry = $preview->prepare($fixture['receipt'], $request, $this->admin->id);
        $this->assertSame($entry->id, $preview->prepare($fixture['receipt'], $request, $this->admin->id)->id);
        $posted = $this->postPrepared($entry, 'ordinary-change-receipt-' . Str::uuid());
        $this->assertSame('52.00000000', $posted->lines()->where('debit', '>', 0)->firstOrFail()->debit);
        $this->assertSame('2.00000000', $posted->lines()->where('description',
            \Modules\Accounting\Services\ReceiptChangeJournalLines::DESCRIPTION)->firstOrFail()->credit);
        $matchedCut = $service->show($service->capture($filters, $this->admin->id, 'ordinary-matched-' . Str::uuid())['run_id']);
        $matched = collect($matchedCut['records'])->firstWhere('identity', $record['identity']);
        $this->assertNotContains('change_disbursement_accounting_unverified', $matched['issues']);
        $this->assertCount(1, $matched['posted_change_history']['original']['lines']);
        $entries = app(\Modules\Accounting\Services\EntryService::class);
        $reverse = fn() => $entries->prepareReversal($posted->id, $fixture['date'], 'Reverso ficticio del cobro.', $this->admin->id);
        try {
            $reverse();
            $this->fail('El cobro todavía está vigente en SAB.');
        } catch (ApiProblem $problem) {
            $this->assertSame('ORDINARY_RECEIPT_NATIVE_REVERSAL_REQUIRED', $problem->errorCode);
        }
        DB::table('document_payments')->where('id', $fixture['receipt'])->update([
            'reversed_at' => $fixture['date'] . ' 10:00:01', 'reversed_by' => $this->admin->id,
            'reversal_reason' => 'Reverso ficticio del cobro.',
        ]);
        DB::table('document_change_disbursements')->where('id', $changeId)
            ->update(['reversed_at' => $fixture['date'] . ' 10:00:00']);
        $reversal = $this->postPrepared($reverse(), 'ordinary-change-reversal-' . Str::uuid());
        $this->assertSame('2.00000000', $reversal->lines()->where('description',
            \Modules\Accounting\Services\ReceiptChangeJournalLines::DESCRIPTION)->firstOrFail()->debit);
        $reversedCut = $service->show($service->capture($filters, $this->admin->id, 'ordinary-reversed-' . Str::uuid())['run_id']);
        $reversed = collect($reversedCut['records'])->firstWhere('identity', $record['identity']);
        $this->assertCount(1, $reversed['posted_change_history']['reversal']['lines']);
        $group = collect($reversedCut['manifest']['groups'])->first(fn(array $group) =>
            $group['scope'] === 'change_disbursements' && $group['state'] === 'reversal');
        $this->assertReconciliationFraction('-2', $group['sides']['accounting']['amounts']['cash']['total']);
    }

    public function test_reconciliation_keeps_reversed_change_and_its_original_amount(): void
    {
        $fixture = $this->nativeIgtfFixture(true, true);
        $reversal = date('Y-m-d', strtotime($fixture['date'] . ' +1 day'));
        DB::table('document_payments')->where('id', $fixture['receipt'])->update([
            'reversed_at' => $reversal . ' 10:00:01', 'reversed_by' => $this->admin->id,
            'reversal_reason' => 'Reverso ficticio',
        ]);
        DB::table('document_change_disbursements')->where('document_payment_id', $fixture['receipt'])
            ->update(['reversed_at' => $reversal . ' 10:00:00']);
        $service = app(ReconciliationService::class);
        foreach ([$fixture['date'] => 'active', $reversal => 'reversed'] as $end => $state) {
            $filters = ['from' => $fixture['date'], 'to' => $end];
            $data = $service->show($service->capture($filters, $this->admin->id, 'change-reversal-' . Str::uuid())['run_id']);
            $record = collect($data['records'])->firstWhere('identity', 'document_payments:' . $fixture['receipt']);
            $change = $record['change_disbursements'][0];
            $this->assertSame($reversal, $change['reversed_on']);
            $this->assertReconciliationFraction('2', $change['amount']);
            $group = collect($data['manifest']['groups'])->firstWhere('scope', 'change_disbursements');
            $this->assertSame($state, $group['state']);
            $this->assertReconciliationFraction($state === 'reversed' ? '0' : '2', $group['sides']['source']['amounts']['cash']['total']);
        }
    }

    public function test_reconciliation_uses_verified_purchase_movement_context_without_inventing_a_historical_currency(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $native = (array) DB::table('documents')->where('id', $fixture['id'])->first(); unset($native['id'], $native['customer'], $native['issuer']);
        $native['supplier'] = json_encode(['name' => 'Proveedor ficticio', 'number' => 'J-11111111-1']);
        $purchase = DB::table('purchases')->insertGetId($native);
        $this->accreditPurchaseFixture($purchase);
        $payment = DB::table('purchase_payments')->insertGetId([
            'purchase_id' => $purchase, 'date_of_payment' => $filters['from'], 'payment_method_type_id' => 'bank-1', 'payment' => '25',
        ]);
        $context = ['version' => 2, 'currency_type_id' => 'VES', 'date' => $filters['from'], 'direction' => 'egress',
            'method' => ['catalog' => 'payment_method_types', 'id' => 'bank-1', 'collection_kind' => 'account',
                'currency_type_id' => 'USD', 'bank_account_id' => 12], 'exchange_rate' => '1'];
        $input = ['payment_type' => \App\Models\Tenant\PurchasePayment::class, 'payment_id' => $payment, 'report_context' => json_encode($context)];
        $key = DB::table('global_payments')->insertGetId($input);
        $row = DB::table('global_payments')->where('id', $key);
        $service = app(ReconciliationService::class);
        $readPayment = function () use ($service, $filters, $payment) {
            $cut = $service->capture($filters, $this->admin->id, 'purchase-proof-' . Str::uuid());
            return collect($service->show($cut['run_id'])['records'])->firstWhere('identity', 'purchase_payments:' . $payment);
        };

        $this->assertNull($readPayment()['current']['physical_cash']);
        $row->update(['destination_type' => \App\Models\Tenant\BankAccount::class, 'destination_id' => 13]);
        $this->assertNull($readPayment()['current']['physical_cash']);
        $row->update(['destination_id' => 12, 'report_context' => json_encode([...$context, 'reversal' => []])]);
        $this->assertNull($readPayment()['current']['physical_cash']);
        $row->update(['report_context' => json_encode($context)]);
        $record = $readPayment();
        $this->assertReconciliationFraction(25, $record['current']['physical_cash']);
        $this->assertSame('purchase_movement_v2', $record['current']['cash_basis']);
        $this->assertSame('12', $record['cash_movement']['destination_id']);
        $this->assertSame('VES', $record['current']['received_currency']);
        $row->update(['report_context' => json_encode([...$context, 'reversal' => ['date' => $filters['from'] . ' 12:00:00', 'reason' => 'Reversión ficticia']])]);
        $this->assertNull($readPayment()['current']['physical_cash']);
        $reversal = ['date' => '2026-02-30 12:00:00', 'reason' => 'Reversión ficticia', 'amounts' => D::snapshot(['amount' => 25, 'principal' => 25, 'tax' => 0])];
        $row->update(['report_context' => json_encode([...$context, 'reversal' => $reversal])]);
        $this->assertNull($readPayment()['current']['physical_cash']);
        $reversal['date'] = $filters['from'] . ' 12:00:00';
        $reversal['amounts'] = D::snapshot(['amount' => 24, 'principal' => 24, 'tax' => 0]);
        $row->update(['report_context' => json_encode([...$context, 'reversal' => $reversal])]);
        $this->assertNull($readPayment()['current']['physical_cash']);
        $reversal['amounts'] = D::snapshot(['amount' => 25, 'principal' => 25, 'tax' => 0]);
        $row->update(['report_context' => json_encode([...$context, 'reversal' => $reversal])]);
        $reversed = $readPayment();
        $this->assertReconciliationFraction(0, $reversed['current']['physical_cash']);
        $this->assertSame('recorded_reversal', $reversed['current']['cash_basis']);
        $this->assertReconciliationFraction(25, $reversed['current']['document_applied']);
        DB::table('global_payments')->insert($input);
        $next = $readPayment();
        $this->assertNull($next['current']['physical_cash']);
        $this->assertSame(2, $next['current']['purchase_movement_count']);
        $this->assertContains('physical_payment_unverifiable', $next['issues']);
    }

    public function test_reconciliation_includes_a_posted_entry_inside_range_when_its_document_was_issued_outside(): void
    {
        $fixture = $this->nativeSourceFixture(); $today = now('America/Caracas')->format('Y-m-d'); $earlier = now('America/Caracas')->subDays(2)->format('Y-m-d');
        DB::table('documents')->where('id', $fixture['id'])->update(['date_of_issue' => $earlier]);
        $document = app(SabSourceReader::class)->receive('sales', $fixture['id'], $this->admin->id)['data'];
        $document = app(\Modules\Accounting\Services\DocumentService::class)->validate($document->id, $document->version, ['source_confirmed' => true, 'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $entry = app(\Modules\Accounting\Services\DocumentService::class)->propose($document->id, $document->version, $today, $this->invoiceAccounts(), $this->admin->id); $entry = $this->postPrepared($entry, 'reconciliation-ledger-' . Str::uuid());
        $service = app(ReconciliationService::class); $data = $service->show($service->capture(['from' => $today, 'to' => $today], $this->admin->id, 'entry-date-' . Str::uuid())['run_id']);
        $this->assertSame(1, $data['manifest']['record_count']); $this->assertSame($entry->id, $data['records'][0]['posted_entries'][0]['id']);
        $this->assertNotNull(collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'ledger' && $g['date'] === $today));
        $this->assertNull(collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'documents')); $this->assertFalse($data['manifest']['comparison_complete']);
        $earlierCut = $service->show($service->capture(['from' => $earlier, 'to' => $earlier], $this->admin->id,
            'fiscal-cut-before-posting-' . Str::uuid())['run_id']);
        $earlierRecord = collect($earlierCut['records'])->firstWhere('identity', $document->source_id);
        $event = $earlierRecord['fiscal_events'][0];
        $this->assertContains('total', $event['unverified_ledger_fields']);
        $this->assertSame([], $event['different_ledger_fields']);
        $this->assertContains('fiscal_posting_requires_review', $earlierRecord['issues']);
        $this->assertNotNull(collect($earlierCut['tasks'])->firstWhere('id', $earlierRecord['task_id']));
        $tomorrow = now('America/Caracas')->addDay()->format('Y-m-d');
        \Illuminate\Support\Facades\Date::setTestNow(now('America/Caracas')->addDay());
        $reverse = app(\Modules\Accounting\Services\EntryService::class)
            ->prepareReversal($entry->id, $tomorrow, 'Reverso del asiento de prueba del día anterior.', $this->admin->id);
        $this->postPrepared($reverse, 'reconciliation-ledger-reversal-' . Str::uuid());
        $cut = DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
            ->capture($tomorrow, $tomorrow, ['id' => (string) $document->source_company_id]));
        $record = collect($cut)->firstWhere('identity', $document->source_id);
        $this->assertSame($reverse->id, collect($record['posted_entries'])->firstWhere('reversal_of', $entry->id)['id']);
        $ledger = collect($record['metrics'])->where('scope', 'ledger')->values();
        $this->assertCount(1, $ledger);
        $this->assertSame($tomorrow, $ledger[0]['date']);

    }

    public function test_reconciliation_uses_causal_sequence_when_multiple_captures_share_the_same_second(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $service = app(ReconciliationService::class);
        \Illuminate\Support\Facades\Date::setTestNow(now('America/Caracas')->startOfSecond());
        try {
            $first = $service->capture($filters, $this->admin->id, 'cut-one-' . Str::uuid());
            $payment = $this->reconciliationPayment($fixture['id'], $filters['from']);
            $second = $service->capture($filters, $this->admin->id, 'cut-two-' . Str::uuid());
            DB::table('document_payments')->where('id', $payment)->delete();
            $third = $service->show($service->capture($filters, $this->admin->id, 'cut-three-' . Str::uuid())['run_id']);
            $this->assertSame(3, $third['sequence']); $this->assertSame($second['run_id'], $third['manifest']['previous_run_id']);
            $this->assertSame($service->show($first['run_id'])['captured_at'], $third['captured_at']);
            $this->assertContains('source_payment_unavailable', collect($third['records'])->firstWhere('identity', 'document_payments:' . $payment)['issues']);
        } finally { \Illuminate\Support\Facades\Date::setTestNow(); }
    }

    public function test_reconciliation_preserves_its_cut_and_replays_without_receiving_or_posting(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $service = app(ReconciliationService::class); $key = 'reconciliation-' . Str::uuid();
        $counts = [SourceDocument::count(), SourceVersion::count(), JournalEntry::count()];
        $result = $service->capture($filters, $this->admin->id, $key); $original = $service->show($result['run_id']);
        $this->assertSame('verified', $original['integrity']); $this->assertSame(1, $original['manifest']['record_count']); $this->assertSame(1, $original['manifest']['difference_count']);
        $this->assertSame($original['captured_at'], $service->listing([])['data'][0]['captured_at']);
        $this->assertStringEndsWith('-04:00', $original['captured_at']);
        $this->assertContains('document_not_posted', $original['records'][0]['issues']);
        DB::table('documents')->where('id', $fixture['id'])->update(['total' => '2320', 'total_value' => '2000', 'total_igv' => '320', 'total_taxes' => '320']);
        $this->assertSame($result, $service->capture($filters, $this->admin->id, $key));
        $this->assertSame($original, $service->show($result['run_id']));
        $next = $service->show($service->capture($filters, $this->admin->id, 'reconciliation-next-' . Str::uuid())['run_id']);
        $this->assertContains('source_revision_differs', $next['records'][0]['issues']);
        $this->assertSame('2320.000000000000', $next['records'][0]['current']['amounts']['total']);
        $this->assertSame('1160.000000000000', $next['records'][0]['received']['amounts']['total']);
        $this->assertSame([SourceDocument::count(), SourceVersion::count(), JournalEntry::count()], $counts);
        $this->assertSame(2, ReconciliationRun::count()); $this->assertSame(2, ReconciliationTask::count());
        $this->assertSame($result, app(OperationService::class)->status($this->admin->id, 'source.reconcile', $key)['result']);
    }

    public function test_reconciliation_separates_real_receipts_derived_reused_reversed_and_unknown_values(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $date = $filters['from'];
        $parent = $this->reconciliationPayment($fixture['id'], $date, ['original_amount' => '0.333333333333', 'tax_amount' => '0.01', 'currency_type_id' => 'USD', 'calculation_snapshot' => json_encode(D::snapshot(['payment' => '100', 'original_amount' => D::of(1)->dividedBy(3), 'tax_amount' => '0.01', 'exchange_rate' => '1']))]);
        $this->reconciliationReceiptMovement($parent, $date, 'USD');
        $this->reconciliationPayment($fixture['id'], $date, ['receipt_parent_id' => $parent]);
        $this->reconciliationPayment($fixture['id'], $date, ['payment_method_snapshot' => json_encode(['receipt_origin' => ['type' => 'sale_note', 'id' => 55]])]);
        $this->reconciliationPayment($fixture['id'], $date, ['reversed_at' => now()->toDateTimeString()]);
        $this->reconciliationPayment($fixture['id'], $date, ['original_amount' => null, 'currency_type_id' => 'USD']);
        $service = app(ReconciliationService::class); $data = $service->show($service->capture($filters, $this->admin->id, 'receipts-' . Str::uuid())['run_id']);
        $payments = collect($data['records'])->where('kind', 'source_payment'); $this->assertCount(5, $payments);
        $cash = collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'physical_cash' && $g['state'] === 'active' && $g['currency'] === 'USD')['sides']['source']['amounts']['cash'];
        $this->assertReconciliationFraction(D::of(1)->dividedBy(3)->plus('0.01'), $cash['fraction']); $this->assertSame(1, $cash['known_count']); $this->assertSame(1, $cash['unknown_count']); $this->assertNull($cash['total']); $this->assertFalse($cash['complete']);
        foreach (['derived_application', 'reused_application', 'reversed'] as $state) {
            $group = collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'physical_cash' && $g['state'] === $state);
            $this->assertReconciliationFraction(0, $group['sides']['source']['amounts']['cash']['total']);
        }
        $this->assertFalse($data['manifest']['comparison_complete']); $this->assertSame('current_state_at_capture', $data['manifest']['coverage']['payment_identity_links']['basis']);
    }

    public function test_reconciliation_includes_purchase_applications_inside_range_without_inventing_cash_currency(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture);
        $native = (array) DB::table('documents')->where('id', $fixture['id'])->first(); unset($native['id'], $native['customer'], $native['issuer']);
        $native['supplier'] = json_encode(['name' => 'Proveedor ficticio', 'number' => 'J-11111111-1']); $native['date_of_issue'] = (new \DateTimeImmutable($filters['from']))->modify('-1 day')->format('Y-m-d');
        $purchase = DB::table('purchases')->insertGetId($native); $this->accreditPurchaseFixture($purchase); $payment = DB::table('purchase_payments')->insertGetId(['purchase_id' => $purchase, 'date_of_payment' => $filters['from'], 'payment' => '25']);
        $service = app(ReconciliationService::class); $data = $service->show($service->capture($filters, $this->admin->id, 'purchase-reconcile-' . Str::uuid())['run_id']);
        $record = collect($data['records'])->firstWhere('identity', 'purchase_payments:' . $payment);
        $this->assertSame('VES', $record['current']['document_currency']); $this->assertReconciliationFraction(25, $record['current']['document_applied']);
        $this->assertNull($record['current']['received_currency']); $this->assertNull($record['current']['physical_cash']); $this->assertContains('physical_payment_unverifiable', $record['issues']);
        $this->assertNotNull(collect($data['records'])->firstWhere('identity', 'purchases:' . $purchase));
        $this->assertNull(collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'documents' && $g['source_kind'] === 'purchases'));
        $this->assertReconciliationFraction(25, collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'payment_applications' && $g['source_kind'] === 'purchases')['sides']['source']['amounts']['applied']['total']);
    }

    public function test_reconciliation_preserves_the_application_until_its_later_reversal(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $date = $filters['from'];
        $later = (new \DateTimeImmutable($filters['to']))->modify('+1 day')->format('Y-m-d');
        $payment = $this->reconciliationPayment($fixture['id'], $date, ['reversed_at' => $later . ' 08:00:00']);
        $service = app(ReconciliationService::class);
        $capture = function (array $range) use ($service, $payment): array {
            $cut = $service->show($service->capture($range, $this->admin->id, 'application-cut-' . Str::uuid())['run_id']);
            return collect($cut['records'])->firstWhere('identity', 'document_payments:' . $payment);
        };
        $prior = $capture($filters);
        $this->assertSame('reversed', $prior['current']['state']);
        $this->assertSame($later, $prior['application_reversal_after_cut']);
        $applied = collect($prior['metrics'])->where('scope', 'payment_applications')->sole();
        $this->assertSame('active', $applied['state']);
        $this->assertSame($date, $applied['date']);
        $this->assertSame('VES', $applied['currency']);
        $this->assertReconciliationFraction('100', $applied['amounts']['applied']);
        $comparison = $prior['payment_matches']['summaries']['application'];
        $this->assertFalse($comparison['complete']);
        $this->assertReconciliationFraction('100', $comparison['remaining']);
        $this->assertContains('payment_accounting_link_missing', $prior['issues']);
        $this->assertNull($prior['cash_reversal_after_cut']['amount']);
        $this->assertNull(collect($prior['metrics'])->where('scope', 'physical_cash')->sole()['amounts']['cash']);
        $this->assertFalse($prior['payment_matches']['summaries']['cash']['complete']);
        $this->assertContains('physical_payment_unverifiable', $prior['issues']);

        DB::table('document_payments')->where('id', $payment)->update(['change' => '0']);
        $movement = $this->reconciliationReceiptMovement($payment, $date);
        $context = json_decode(DB::table('global_payments')->where('id', $movement)->value('report_context'), true, 512, JSON_THROW_ON_ERROR);
        $context['reversal'] = ['date' => $later . ' 08:00:00', 'reason' => 'Reverso ficticio de caja',
            'amounts' => D::snapshot(['amount' => '100', 'principal' => '100', 'tax' => '0'])];
        DB::table('global_payments')->where('id', $movement)->update(['report_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
        $verified = $capture($filters);
        $this->assertSame('reversed', $verified['current']['cash_state']);
        $this->assertSame((string) $movement, $verified['cash_reversal_after_cut']['movement_id']);
        $this->assertReconciliationFraction('100', collect($verified['metrics'])->where('scope', 'physical_cash')->sole()['amounts']['cash']);
        $this->assertReconciliationFraction('100', $verified['payment_matches']['summaries']['cash']['remaining']);
        $this->assertArrayNotHasKey('native_cash_reversal', $verified);
        $reversalFilters = [...$filters, 'from' => $later, 'to' => $later];
        $reversalDay = $capture($reversalFilters);
        $this->assertArrayNotHasKey('cash_reversal_after_cut', $reversalDay);
        $this->assertSame($verified['cash_reversal_after_cut'], $reversalDay['native_cash_reversal']);
        $offset = collect($reversalDay['metrics'])->where('scope', 'native_cash_reversals')->sole();
        $this->assertSame($later, $offset['date']);
        $this->assertSame('VES', $offset['currency']);
        $this->assertReconciliationFraction('-100', $offset['amounts']['cash']);

        $context['reversal']['amounts'] = D::snapshot(['amount' => '99', 'principal' => '99', 'tax' => '0']);
        DB::table('global_payments')->where('id', $movement)->update(['report_context' => json_encode($context, JSON_THROW_ON_ERROR)]);
        $tampered = $capture($filters);
        $this->assertNull($tampered['cash_reversal_after_cut']['amount']);
        $this->assertNull(collect($tampered['metrics'])->where('scope', 'physical_cash')->sole()['amounts']['cash']);
        $tamperedReversal = $capture($reversalFilters);
        $this->assertArrayNotHasKey('native_cash_reversal', $tamperedReversal);
        $this->assertSame([], $tamperedReversal['metrics']);

        $throughReversal = $capture([...$filters, 'to' => $later]);
        $this->assertSame($tampered['current'], $throughReversal['current']);
        $this->assertArrayNotHasKey('application_reversal_after_cut', $throughReversal);
        $reversed = collect($throughReversal['metrics'])->where('scope', 'payment_applications')->sole();
        $this->assertSame('reversed', $reversed['state']);
        $this->assertReconciliationFraction('0', $reversed['amounts']['applied']);
    }

    public function test_reconciliation_includes_a_sales_reversal_from_a_previous_payment_period(): void
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $filters = $this->reconciliationFilters($fixture);
        $priorDate = \Illuminate\Support\Carbon::parse($filters['from'])->subMonthNoOverflow()->toDateString();
        $stream = app(\Modules\Accounting\Services\NativeChangeStream::class);
        $epoch = $stream->activate()['epoch'];
        $payment = $this->reconciliationPayment($fixture['id'], $priorDate, ['currency_type_id' => 'USD']);
        $stream->publish(100, $epoch);
        $service = app(ReconciliationService::class);
        $beforeRun = $service->capture($filters, $this->admin->id, 'before-prior-payment-reversal-' . Str::uuid());
        $before = $service->show($beforeRun['run_id']);
        $identity = 'document_payments:' . $payment;
        $this->assertNull(collect($before['records'])->firstWhere('identity', $identity));

        DB::table('document_payments')->where('id', $payment)->update(['reversed_at' => $filters['to'] . ' 23:59:59']);
        $stream->publish(100, $epoch);
        $after = $service->show($service->capture($filters, $this->admin->id, 'after-prior-payment-reversal-' . Str::uuid())['run_id']);
        $record = collect($after['records'])->firstWhere('identity', $identity);
        $this->assertSame('reversed', $record['current']['state']);
        $this->assertSame($priorDate, $record['current']['date']);
        $this->assertSame([], $record['metrics']);
        $kind = \Modules\Accounting\Services\NativeSalesPaymentEvidence::KIND;
        $history = collect($after['records'])->where('kind', $kind)->sole();
        $this->assertSame(['action' => 'update', 'side' => 'after'], $history[$kind]['change']);
        $this->assertSame((string) $payment, $history[$kind]['payment_id']);
        $projection = $history[$kind]['document_application_reversal'];
        $this->assertSame('USD', $history[$kind]['currency']);
        $this->assertSame('VES', $projection['currency']);
        $this->assertSame($filters['to'], $projection['date']);
        $metric = collect($history['metrics'])->where('scope', 'native_application_reversals')->sole();
        $this->assertSame('VES', $metric['currency']);
        $this->assertReconciliationFraction('-100', $metric['amounts']['applied']);
        $this->assertContains(\Modules\Accounting\Services\NativeSalesPaymentEvidence::APPLICATION_REVIEW, $history['issues']);
        $this->assertNotNull(collect($after['tasks'])->firstWhere('id', $history['task_id']));
        DB::table('documents')->where('id', $fixture['id'])->update(['currency_type_id' => 'USD']);
        $stream->publish(100, $epoch);
        $changed = $service->show($service->capture($filters, $this->admin->id, 'after-parent-currency-change-' . Str::uuid())['run_id']);
        $historyAfterChange = collect($changed['records'])->where('kind', $kind)->sole();
        $this->assertArrayNotHasKey('document_application_reversal', $historyAfterChange[$kind]);
        $this->assertSame([], $historyAfterChange['metrics']);
        $this->assertSame($before, $service->show($beforeRun['run_id']));
    }

    public function test_reconciliation_retains_a_disappeared_payment_as_an_observation_not_an_inferred_reversal(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $payment = $this->reconciliationPayment($fixture['id'], $filters['from']);
        $this->reconciliationReceiptMovement($payment, $filters['from']);
        $service = app(ReconciliationService::class); $first = $service->capture($filters, $this->admin->id, 'payment-before-' . Str::uuid());
        DB::table('document_payments')->where('id', $payment)->delete();
        $next = $service->show($service->capture($filters, $this->admin->id, 'payment-after-' . Str::uuid())['run_id']);
        $record = collect($next['records'])->firstWhere('identity', 'document_payments:' . $payment);
        $this->assertNull($record['current']); $this->assertSame(['source_payment_unavailable'], $record['issues']); $this->assertReconciliationFraction(100, $record['previous_observation']['document_applied']);
        $this->assertReconciliationFraction(100, collect($service->show($first['run_id'])['records'])->firstWhere('identity', $record['identity'])['current']['physical_cash']);
    }

    public function test_reconciliation_differences_are_not_hidden_by_equal_aggregate_totals(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $copy = (array) DB::table('documents')->where('id', $fixture['id'])->first(); unset($copy['id']); $copy['number']++;
        $other = DB::table('documents')->insertGetId($copy); app(SabSourceReader::class)->receive('sales', $other, $this->admin->id);
        DB::table('documents')->where('id', $fixture['id'])->update(['total' => '1170', 'total_value' => '1010']); DB::table('documents')->where('id', $other)->update(['total' => '1150', 'total_value' => '990']);
        $service = app(ReconciliationService::class); $data = $service->show($service->capture($filters, $this->admin->id, 'offsetting-' . Str::uuid())['run_id']);
        $group = collect($data['manifest']['groups'])->first(fn($g) => $g['scope'] === 'documents');
        $this->assertSame($group['sides']['source']['amounts']['total']['total'], $group['sides']['received']['amounts']['total']['total']);
        $this->assertSame(2, $data['manifest']['difference_count']);
        foreach ($data['records'] as $record) { $this->assertContains('source_revision_differs', $record['issues']); $this->assertNotNull($record['task_id']); }
    }

    public function test_reconciliation_freezes_all_pages_and_task_memberships_and_rejects_cross_company_access(): void
    {
        $fixture = $this->nativeSourceFixture(); $filters = $this->reconciliationFilters($fixture); $copy = (array) DB::table('documents')->where('id', $fixture['id'])->first(); unset($copy['id']); $rows = [];
        for ($i = 1; $i <= 104; $i++) { $rows[] = [...$copy, 'series' => 'RECON-PAGE', 'number' => $i]; } DB::table('documents')->insert($rows);
        $service = app(ReconciliationService::class); $run = $service->capture($filters, $this->admin->id, 'pages-' . Str::uuid()); $first = $service->show($run['run_id']); $second = $service->show($run['run_id'], 2);
        $this->assertSame(105, $first['manifest']['record_count']); $this->assertSame(2, $first['last_page']); $this->assertCount(100, $first['records']); $this->assertCount(5, $second['records']); $this->assertCount(5, $second['tasks']);
        $this->assertSame($first['manifest_hash'], $second['manifest_hash']);
        DB::table('documents')->where('series', 'RECON-PAGE')->delete(); $this->assertSame($second, $service->show($run['run_id'], 2));
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(CompanyContext::class)->run($this->b, fn() => $service->show($run['run_id']));
    }

    public function test_reconciliation_manifest_and_pages_cannot_be_changed_or_removed(): void
    {
        $fixture = $this->nativeSourceFixture(); $service = app(ReconciliationService::class); $run = $service->capture($this->reconciliationFilters($fixture), $this->admin->id, 'immutable-recon-' . Str::uuid());
        foreach (['manifest', 'page', 'task'] as $part) {
            try {
                if ($part === 'manifest') { DB::table('accounting_reconciliation_runs')->where('id', $run['run_id'])->update(['record_count' => 0]); }
                elseif ($part === 'page') { DB::table('accounting_reconciliation_pages')->where('run_id', $run['run_id'])->delete(); }
                else { DB::table('accounting_reconciliation_tasks')->where('run_id', $run['run_id'])->update(['evidence_hash' => str_repeat('0', 64)]); }
                $this->fail('La evidencia conservada no se puede reescribir.');
            } catch (\Illuminate\Database\QueryException) { $this->assertTrue(true); }
        }
        $this->assertSame('verified', $service->show($run['run_id'])['integrity']);
    }

    public function test_reconciliation_rejects_an_oversized_cut_without_partial_run_tasks_or_operation(): void
    {
        $fixture = $this->nativeSourceFixture(); $copy = (array) DB::table('documents')->where('id', $fixture['id'])->first(); unset($copy['id']); $rows = [];
        for ($i = 1; $i <= 5000; $i++) { $rows[] = [...$copy, 'series' => 'RECON-LIMIT', 'number' => $i]; } foreach (array_chunk($rows, 500) as $chunk) { DB::table('documents')->insert($chunk); }
        try { app(ReconciliationService::class)->capture($this->reconciliationFilters($fixture), $this->admin->id, 'limit-' . Str::uuid()); $this->fail('Un corte parcial no puede publicarse.'); }
        catch (ApiProblem $problem) { $this->assertSame('RECONCILIATION_SCOPE_TOO_LARGE', $problem->errorCode); }
        $this->assertSame(0, ReconciliationRun::count()); $this->assertSame(0, ReconciliationTask::count()); $this->assertSame(0, DB::table('accounting_operation_results')->where('action', 'source.reconcile')->count());
    }
}
