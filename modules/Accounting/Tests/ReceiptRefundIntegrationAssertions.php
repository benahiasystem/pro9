<?php

namespace Modules\Accounting\Tests;

use App\Models\Tenant\{BankAccount, Cash, DocumentNoteRefund};
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Account, FiscalRecord, OpenItem, Settlement};
use Modules\Accounting\Services\{DocumentService, EntryService, NativeReceiptRefund, SabSourceReader,
    ReceiptRefundAccounting, ReconciliationService, SettlementService};
use Modules\Accounting\Support\TenantDB as DB;

trait ReceiptRefundIntegrationAssertions
{
    private function receiptRefundFixture(bool $crossCurrency): array
    {
        $fixture = $this->nativeSourceFixture();
        $date = $fixture['config']['input']['issue_date'];
        $currency = $crossCurrency ? 'USD' : 'VES';
        $cash = $crossCurrency ? '10' : '30';
        $converted = D::convert($cash, 'VES', $currency, '35');
        $amount = D::represent($converted, 2);
        $reader = app(SabSourceReader::class);
        if ($crossCurrency) {
            DB::table('documents')->where('id', $fixture['id'])->update(['currency_type_id' => 'USD', 'exchange_rate_sale' => '10']);
            $fixture['document'] = $reader->receive('sales', $fixture['id'], $this->admin->id)['data'];
        }
        $review = ['source_confirmed' => true, 'exchange_source' => 'Tasa ficticia conservada',
            'rate_evidence_reference' => 'Comprobante ficticio de la tasa.',
            'rate_reason' => 'Tasa de los documentos de este caso aislado.'];
        $documents = app(DocumentService::class);
        $invoice = $fixture['document'];
        $invoice = $documents->validate($invoice->id, $invoice->version, [...$review,
            'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $accounts = Account::get()->keyBy('code');
        $postInvoice = $documents->propose($invoice->id, $invoice->version, $date, ['counterparty' => $accounts['1.1.03']->id,
            'base' => $accounts['4.1']->id, 'vat' => $accounts['2.1.02']->id], $this->admin->id);
        $this->postPrepared($postInvoice, 'receipt-refund-invoice-' . Str::uuid());
        $debt = OpenItem::where('source_document_id', $invoice->id)->firstOrFail();
        $payment = $this->reconciliationPayment($fixture['id'], $date, ['operation_key' => (string) Str::uuid(),
            'payment' => '1160', 'original_amount' => '1160', 'currency_type_id' => $currency,
            'exchange_rate' => $crossCurrency ? '10' : '1']);
        $original = DB::table('document_payments')->find($payment);
        $settlement = ['direction' => 'receipt', 'accounting_date' => $date, 'reference' => 'COBRO-FICTICIO',
            'third_party_id' => $invoice->third_party_id, 'cash_account_id' => $accounts['1.1.01']->id,
            'currency' => $currency, 'amount' => '1160', 'exchange_rate' => $crossCurrency ? '10' : '1',
            'exchange_date' => $date, 'exchange_source' => 'Tasa ficticia', 'evidence_reference' => 'Cobro ficticio del cliente.',
            'rate_reason' => 'Cotización ficticia del cobro original.', 'tax_review_reference' => 'Cobro ordinario de una factura ficticia.',
            'applications' => [['open_item_id' => $debt->id, 'original_amount' => '1160']]];
        $originalEntry = $this->postPrepared(app(SettlementService::class)->prepare($settlement, $this->admin->id),
            'receipt-refund-original-' . Str::uuid());
        $source = DB::table('documents')->find($fixture['id']);
        $control = '00-009001';
        $nativeNote = DB::table('documents')->insertGetId(['series' => 'NC-FICTICIA', 'number' => 42,
            'document_type_id' => '07', 'date_of_issue' => $date, 'state_type_id' => '01', 'currency_type_id' => $currency,
            'issuer' => $source->issuer, 'customer' => $source->customer, 'control_number' => $control,
            'fiscal_emission_mode' => $crossCurrency ? 'digital' : 'free_form',
            'total' => '116', 'total_value' => '100', 'total_igv' => '16', 'total_taxes' => '16',
            'exchange_rate_sale' => $crossCurrency ? '20' : '1', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('notes')->insert(['document_id' => $nativeNote, 'affected_document_id' => $fixture['id'],
            'note_type' => 'credit', 'creation_key' => (string) Str::uuid()]);
        $operation = (string) Str::uuid();
        DB::table('document_emissions')->insert(['document_id' => $nativeNote, 'operation_key' => $operation,
            'control_number' => $control, 'status' => $crossCurrency ? 'confirmed' : 'not_requested',
            'response' => $crossCurrency ? null : json_encode(['free_form_control' => ['control_number' => $control,
                'evidence_reference' => 'Control ficticio auditado', 'actor_id' => $this->admin->id, 'recorded_at' => now()->toIso8601String()]])]);
        $note = $reader->receive('sales', $nativeNote, $this->admin->id)['data'];
        $vat = $fixture['config']['input']['tax_components'][0];
        $note = $documents->validate($note->id, $note->version, [...$review, 'related_document_id' => $invoice->id,
            'tax_components' => [[...$vat, 'base' => '100', 'amount' => '16']]], $this->admin->id);
        $this->postPrepared($documents->propose($note->id, $note->version, $date, ['base' => $accounts['4.1']->id,
            'vat' => $accounts['2.1.02']->id], $this->admin->id), 'receipt-refund-note-' . Str::uuid());
        $method = $crossCurrency ? 'bank01' : 'cash01';
        $destination = $crossCurrency ? BankAccount::class : Cash::class;
        $context = ['source_payment' => array_intersect_key((array) $original, array_flip(['id', 'operation_key',
            'currency_type_id', 'original_amount', 'tax_amount', 'exchange_rate'])),
            'payment_method' => ['id' => $method], 'destination' => ['destination_type' => $destination, 'destination_id' => 8],
            'fiscal_emission_mode' => $crossCurrency ? 'digital' : 'free_form',
            'control_number' => $control, 'emission_key' => $operation];
        $refund = DB::table('document_note_refunds')->insertGetId(['document_id' => $nativeNote,
            'affected_document_id' => $fixture['id'], 'document_payment_id' => $payment, 'component' => 'principal',
            'operation_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64), 'context' => json_encode($context),
            'date_of_payment' => $date, 'payment_method_type_id' => $method, 'currency_type_id' => 'VES',
            'original_amount' => $cash, 'amount' => $amount, 'exchange_rate' => '35', 'exchange_rate_source' => 'Tasa ficticia de devolución',
            'calculation_snapshot' => json_encode(D::snapshot(['original_amount' => $cash, 'amount' => $amount,
                'converted_principal' => $converted, 'payment_adjustment' => D::of($amount)->minus($converted)]))]);
        $movement = DB::table('global_payments')->insertGetId(['payment_type' => DocumentNoteRefund::class,
            'payment_id' => $refund, 'destination_type' => $destination, 'destination_id' => 8,
            'cash_session_id' => $crossCurrency ? null : 8, 'report_context' => json_encode(['version' => 2, 'direction' => 'egress',
                'date' => $date, 'currency_type_id' => 'VES', 'exchange_rate' => '35',
                'method' => ['catalog' => 'payment_method_types', 'id' => $method, 'collection_kind' => $crossCurrency ? 'account' : 'cash',
                    'currency_type_id' => 'VES', 'cash_currency_type_id' => $crossCurrency ? null : 'VES',
                    'bank_account_id' => $crossCurrency ? 8 : null]])]);
        return compact('invoice', 'note', 'original', 'payment', 'originalEntry', 'refund', 'movement', 'date',
            'accounts', 'cash', 'amount', 'context');
    }

    public function test_igtf_refund_proves_disbursement_only_with_the_confirmed_adjustment_and_original_tax(): void
    {
        $f = $this->receiptRefundFixture(false);
        $refund = DB::table('document_note_refunds')->find($f['refund']);
        DB::table('document_payments')->where('id', $f['payment'])->update(['tax_amount' => '30']);
        $context = $f['context'];
        $context['source_payment']['tax_amount'] = '30';
        $tax = DB::table('document_taxes')->insertGetId(['document_id' => $refund->affected_document_id,
            'document_payment_id' => $f['payment'], 'tax_kind' => 'IGTF', 'code' => 'IGTF', 'amount' => '30', 'base' => '1000', 'percentage' => '3', 'base_ves' => '1000', 'amount_ves' => '30']);
        $schema = DB::getSchemaBuilder();
        $schema->create('document_note_adjustments', function ($table) {
            $table->increments('id');
            $table->unsignedInteger('document_id');
            $table->unsignedInteger('affected_document_id');
            $table->unsignedInteger('tax_id');
            $table->string('kind');
            $table->string('status');
            $table->decimal('amount', 30, 12);
            $table->json('context');
            $table->json('calculation_snapshot')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
        });
        try {
            $adjustment = DB::table('document_note_adjustments')->insertGetId(['document_id' => $refund->document_id,
                'affected_document_id' => $refund->affected_document_id, 'kind' => 'IGTF', 'status' => 'confirmed',
                'tax_id' => $tax, 'amount' => '30', 'context' => json_encode(['document_payment_id' => $f['payment']])]);
            DB::table('document_note_refunds')->where('id', $f['refund'])->update(['component' => 'IGTF',
                'adjustment_id' => $adjustment, 'context' => json_encode($context)]);
            $capture = fn() => DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($f['date'], $f['date'], ['id' => (string) $f['invoice']->source_company_id]));
            $record = collect($capture())->firstWhere('identity', 'igtf-refund:' . $f['refund']);
            $this->assertSame('disbursement_verified', $record['current']['state']);
            $this->assertReconciliationFraction('30', $record['current']['cash_amount']);
            $this->assertSame(['igtf_refund_accounting_link_missing'], $record['issues']);
            $this->assertSame([], $record['metrics']);
            try {
                app(\Modules\Accounting\Services\IgtfReceiptAccounting::class)->prepareRefundEntry($f['refund'],
                    ['cash_account_id' => $f['accounts']['1.1.01']->id, 'source_hash' => str_repeat('0', 64),
                        'accounting_date' => $f['date'], 'unremitted_evidence' => 'Referencia fiscal de prueba',
                        'destination_reference' => 'Destino de caja de prueba'], $this->admin->id);
                $this->fail('El desembolso por sí solo no acredita la cuenta de IGTF.');
            } catch (ApiProblem $error) {
                $this->assertSame('IGTF_REFUND_RECOGNITION_REQUIRED', $error->errorCode);
            }
            $otherRefund = (array) DB::table('document_note_refunds')->find($f['refund']);
            unset($otherRefund['id']);
            $otherRefund['operation_key'] = (string) Str::uuid();
            $otherId = DB::table('document_note_refunds')->insertGetId($otherRefund);
            $excess = collect($capture())->firstWhere('identity', 'igtf-refund:' . $f['refund']);
            $this->assertSame(['igtf_refund_requires_review'], $excess['issues']);
            $this->assertArrayNotHasKey('cash_amount', $excess['current']);
            DB::table('document_note_refunds')->where('id', $otherId)->delete();
            DB::table('document_taxes')->where('id', $tax)->update(['amount_ves' => '29.99']);
            $differentTax = collect($capture())->firstWhere('identity', 'igtf-refund:' . $f['refund']);
            $this->assertSame(['igtf_refund_requires_review'], $differentTax['issues']);
            $this->assertArrayNotHasKey('cash_amount', $differentTax['current']);
            DB::table('document_taxes')->where('id', $tax)->update(['amount_ves' => '30']);
            DB::table('document_note_adjustments')->where('id', $adjustment)->update(['status' => 'blocked']);
            $record = collect($capture())->firstWhere('identity', 'igtf-refund:' . $f['refund']);
            $this->assertSame(['igtf_refund_requires_review'], $record['issues']);
            $this->assertArrayNotHasKey('cash_amount', $record['current']);
        } finally {
            $schema->drop('document_note_adjustments');
        }
    }

    /** @dataProvider receiptRefundCurrencies */
    public function test_native_receipt_refund_posts_and_reverses_without_changing_original_receipt(bool $crossCurrency): void
    {
        $f = $this->receiptRefundFixture($crossCurrency);
        $source = app(NativeReceiptRefund::class);
        $this->assertSame((string) $f['refund'], $source->candidates($f['note']->fresh())['data'][0]['id']);
        app(CompanyContext::class)->run($this->b, function () use ($f) {
            try {
                app(NativeReceiptRefund::class)->observe($f['refund']);
                $this->fail('Otra empresa no puede consultar esta devolución.');
            } catch (ApiProblem $problem) {
                $this->assertContains($problem->errorCode, ['SAB_BOOK_NOT_LINKED', 'RECEIPT_REFUND_UNAVAILABLE']);
            }
        });
        $refunds = app(ReceiptRefundAccounting::class);
        $preview = $refunds->preview($f['refund']);
        $input = ['source_hash' => $preview['source_hash'], 'accounting_date' => $f['date'],
            'cash_account_id' => $f['accounts'][$crossCurrency ? '1.1.02' : '1.1.01']->id,
            'rounding_account_id' => $f['accounts']['6.4']->id,
            'loss_account_id' => $f['accounts']['6.2']->id, 'gain_account_id' => $f['accounts']['4.2']->id,
            'destination_reference' => 'Destino ficticio y cuenta del libro contrastados.'];
        $draft = $refunds->prepare($f['refund'], $input, $this->admin->id, null);
        $this->assertSame($draft->id, $refunds->prepare($f['refund'], $input, $this->admin->id, null)->id);
        try {
            $refunds->prepare($f['refund'], [...$input, 'destination_reference' => 'Otra referencia ficticia para la misma salida.'], $this->admin->id, null);
            $this->fail('Otra referencia no habilita una devolución duplicada.');
        } catch (ApiProblem $problem) {
            $this->assertSame('SETTLEMENT_REFERENCE_EXISTS', $problem->errorCode);
        }
        $this->assertSame(1, Settlement::where('native_refund_id', $f['refund'])->count());
        $item = OpenItem::findOrFail($preview['open_item']['id']);
        $this->assertSame('116.000000000000', $item->remaining_original);
        $entries = app(EntryService::class);
        DB::table('global_payments')->where('id', $f['movement'])->update(['destination_id' => 900]);
        try {
            $entries->transition($draft->id, $draft->version, $this->admin->id, 'submit');
            $this->fail('El destino de la salida cambió después de preparar.');
        } catch (ApiProblem $problem) {
            $this->assertSame('RECEIPT_REFUND_SOURCE_INCONSISTENT', $problem->errorCode);
        }
        DB::table('global_payments')->where('id', $f['movement'])->update(['destination_id' => 8]);
        $posted = $this->postPrepared($draft, 'receipt-refund-posted-' . Str::uuid());
        $this->assertSame($crossCurrency ? '115.710000000000' : '86.000000000000', $item->fresh()->remaining_original);
        $this->assertReconciliationFraction($f['cash'], D::fraction($posted->lines()
            ->where('account_id', $input['cash_account_id'])->sole()->credit));
        if ($crossCurrency) {
            $this->assertSame('4.35000000', $posted->lines()->where('account_id', $f['accounts']['6.2']->id)->sole()->debit);
            $this->assertSame('0.15000000', $posted->lines()->where('account_id', $f['accounts']['6.4']->id)->sole()->credit);
        }
        $this->assertNull($posted->source_document_id);
        $this->assertSame(1, FiscalRecord::where('source_document_id', $f['note']->id)->count());
        $reconciliation = app(ReconciliationService::class);
        $capture = fn(?string $day = null) => $reconciliation->show($reconciliation->capture(
            ['from' => $day ?? $f['date'], 'to' => $day ?? $f['date']],
            $this->admin->id, 'receipt-refund-cut-' . Str::uuid())['run_id']);
        $identity = 'document_note_refunds:' . $f['refund'];
        $cut = $capture();
        $row = collect($cut['records'])->firstWhere('identity', $identity);
        $this->assertSame('matched', $row['current']['comparison']['status']);
        $this->assertSame('outflow', $row['current']['cash_flow']);
        $this->assertReconciliationFraction($f['cash'], $row['metrics'][0]['amounts']['cash']);
        try {
            $entries->prepareReversal($posted->id, $f['date'], 'La devolución sigue activa en SAB.', $this->admin->id);
            $this->fail('La devolución sigue activa en SAB.');
        } catch (ApiProblem $problem) {
            $this->assertSame('RECEIPT_REFUND_NATIVE_REVERSAL_REQUIRED', $problem->errorCode);
        }
        $refundDay = \Illuminate\Support\Carbon::parse($f['date'], 'America/Caracas');
        $sourceReversalDay = $refundDay->copy()->addDay()->toDateString();
        $bookReversalDay = $refundDay->copy()->addDays(2)->toDateString();
        \Illuminate\Support\Facades\Date::setTestNow($refundDay->copy()->addDays(2)->setHour(12));
        DB::table('document_note_refunds')->where('id', $f['refund'])->update(['reversed_at' => $sourceReversalDay . ' 10:00:00',
            'reversed_by' => $this->admin->id, 'reversal_key' => (string) Str::uuid(), 'reversal_reason' => 'Reverso ficticio']);
        $reverse = $entries->prepareReversal($posted->id, $bookReversalDay, 'SAB reversó esta devolución ficticia.', $this->admin->id);
        $this->postPrepared($reverse, 'receipt-refund-reversal-' . Str::uuid());
        $this->assertSame('116.000000000000', $item->fresh()->remaining_original);
        $this->assertSame((array) $f['original'], (array) DB::table('document_payments')->find($f['payment']));
        $this->assertSame('posted', $f['originalEntry']->fresh()->status);
        $this->assertSame('reversed', Settlement::where('native_refund_id', $f['refund'])->sole()->status);
        $sourceDayRecords = collect($capture($sourceReversalDay)['records']);
        $sourceReversal = $sourceDayRecords->firstWhere('identity', $identity);
        $this->assertSame('review_required', $sourceReversal['current']['comparison']['status']);
        $this->assertSame(['receipt_refund_link_needs_review'], $sourceReversal['issues']);
        $this->assertSame('reversal', $sourceReversal['metrics'][0]['state']);
        $this->assertSame('payment_date', $sourceReversal['metrics'][0]['basis']);
        $this->assertSame('VES', $sourceReversal['metrics'][0]['currency']);
        $this->assertReconciliationFraction(D::of($f['cash'])->negated(), $sourceReversal['metrics'][0]['amounts']['cash']);

        $bookDayRecords = collect($capture($bookReversalDay)['records']);
        $reversedRow = $bookDayRecords->firstWhere('identity', $identity);
        $this->assertSame('matched', $reversedRow['current']['comparison']['status']);
        $this->assertSame($bookReversalDay, $reversedRow['current']['comparison']['reversal_accounting_date']);
        $this->assertSame(['reversal' => ['source_date' => $sourceReversalDay, 'accounting_date' => $bookReversalDay]],
            $reversedRow['current']['date_differences']);
        $this->assertSame(['refund_dates_differ'], $reversedRow['issues']);
        $this->assertNotEmpty($reversedRow['task_id']);
        $this->assertSame([], $reversedRow['metrics']);
        $bookRecord = $bookDayRecords->firstWhere('kind', 'accounting_refund');
        $this->assertCount(1, $bookRecord['metrics']);
        $this->assertSame('reversal', $bookRecord['metrics'][0]['state']);
        $this->assertSame('accounting_date', $bookRecord['metrics'][0]['basis']);
        $this->assertSame('VES', $bookRecord['metrics'][0]['currency']);
        $this->assertReconciliationFraction(D::of($f['cash'])->negated(), $bookRecord['metrics'][0]['amounts']['cash']);

        $originalRow = collect($capture()['records'])->firstWhere('identity', $identity);
        $this->assertSame('active', $originalRow['current']['state']);
        $this->assertArrayNotHasKey('date_differences', $originalRow['current']);
        $this->assertReconciliationFraction($f['cash'], $originalRow['metrics'][0]['amounts']['cash']);
        $this->assertSame($cut, $reconciliation->show($cut['id']));
    }

    public function test_posted_refund_with_deleted_native_source_requires_review_in_its_first_cut(): void
    {
        $f = $this->receiptRefundFixture(false);
        $refunds = app(ReceiptRefundAccounting::class);
        $preview = $refunds->preview($f['refund']);
        $draft = $refunds->prepare($f['refund'], [
            'source_hash' => $preview['source_hash'],
            'accounting_date' => $f['date'],
            'cash_account_id' => $f['accounts']['1.1.01']->id,
            'destination_reference' => 'Salida de caja ficticia verificada.',
        ], $this->admin->id, null);
        $this->postPrepared($draft, 'receipt-refund-missing-' . Str::uuid());

        DB::table('global_payments')->where('id', $f['movement'])->delete();
        DB::table('document_note_refunds')->where('id', $f['refund'])->delete();

        $reconciliation = app(ReconciliationService::class);
        $cut = $reconciliation->show($reconciliation->capture(
            ['from' => $f['date'], 'to' => $f['date']], $this->admin->id, 'missing-refund-cut-' . Str::uuid()
        )['run_id']);
        $row = collect($cut['records'])->where('identity', 'document_note_refunds:' . $f['refund'])->sole();
        $this->assertNull($row['current']);
        $this->assertNull($row['previous_observation']);
        $this->assertSame([], $row['metrics']);
        $this->assertSame(['receipt_refund_source_unverified'], $row['issues']);
        $this->assertNotEmpty($row['task_id']);
        $this->assertNotNull(collect($cut['records'])->firstWhere('kind', 'accounting_refund'));
    }

    public static function receiptRefundCurrencies(): array
    {
        return ['cash in VES' => [false], 'bank payment in VES against USD credit' => [true]];
    }

    public function test_native_receipt_refund_regenerates_the_second_draft_after_a_distinct_partial_refund(): void
    {
        $f = $this->receiptRefundFixture(false);
        $copy = (array) DB::table('document_note_refunds')->find($f['refund']);
        unset($copy['id']);
        $second = DB::table('document_note_refunds')->insertGetId([...$copy, 'operation_key' => (string) Str::uuid(),
            'request_hash' => str_repeat('b', 64), 'original_amount' => '50', 'amount' => '50',
            'calculation_snapshot' => json_encode(D::snapshot(['original_amount' => '50', 'amount' => '50',
                'converted_principal' => '50', 'payment_adjustment' => '0']))]);
        $movement = (array) DB::table('global_payments')->find($f['movement']);
        unset($movement['id']);
        DB::table('global_payments')->insert([...$movement, 'payment_id' => $second]);
        $service = app(ReceiptRefundAccounting::class);
        $firstPreview = $service->preview($f['refund']);
        $secondPreview = $service->preview($second);
        $input = ['accounting_date' => $f['date'], 'cash_account_id' => $f['accounts']['1.1.01']->id,
            'destination_reference' => 'Dos salidas parciales ficticias sobre el mismo saldo.'];
        $first = $service->prepare($f['refund'], [...$input, 'source_hash' => $firstPreview['source_hash']], $this->admin->id, null);
        $secondInput = [...$input, 'source_hash' => $secondPreview['source_hash']];
        $draft = $service->prepare($second, $secondInput, $this->admin->id, null);
        $this->postPrepared($first, 'receipt-refund-first-of-two-' . Str::uuid());
        try {
            app(EntryService::class)->transition($draft->id, $draft->version, $this->admin->id, 'submit');
            $this->fail('La segunda propuesta requiere actualizar el saldo compartido.');
        } catch (ApiProblem $problem) {
            $this->assertSame('OPEN_ITEM_CHANGED', $problem->errorCode);
        }
        $regenerated = $service->prepare($second, [...$secondInput, 'entry_id' => $draft->id], $this->admin->id, $draft->version);
        $this->assertSame($draft->id, $regenerated->id);
        $this->postPrepared($regenerated, 'receipt-refund-second-of-two-' . Str::uuid());
        $this->assertSame('36.000000000000', OpenItem::findOrFail($firstPreview['open_item']['id'])->remaining_original);
        $this->assertSame(2, Settlement::whereNotNull('native_refund_id')->where('status', 'posted')->count());
    }
}
