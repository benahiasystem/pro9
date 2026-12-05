<?php

namespace Modules\Accounting\Tests;

use App\Models\Tenant\{Cash, DocumentChangeDisbursement, DocumentPayment};
use App\Services\Fiscal\FiscalAmounts;
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{Account, FiscalRecord, OpenItem, Settlement, SettlementAllocation};
use Modules\Accounting\Services\{DocumentService, EntryService, IgtfReceiptAccounting, NativeIgtfReceipt,
    PaymentMatchEndpoints, SabSourceReader, TaxConfigurationService};
use Modules\Accounting\Support\TenantDB as DB;

trait IgtfReceiptIntegrationAssertions
{
    private function nativeIgtfFixture(bool $initial, bool $change = false): array
    {
        $fixture = $this->nativeSourceFixture((string) Str::uuid());
        $date = $fixture['config']['input']['issue_date'];
        $native = DB::table('documents')->where('id', $fixture['id'])->first();
        $target = $fixture['id'];
        if ($initial) {
            DB::table('documents')->where('id', $target)->update(['total' => '1161.50', 'total_taxes' => '161.50']);
        } else {
            $target = DB::table('documents')->insertGetId(['series' => 'IGTF-FICTICIA', 'number' => 42, 'external_id' => (string) Str::uuid(),
                'document_type_id' => '08', 'date_of_issue' => $date, 'state_type_id' => '01',
                'currency_type_id' => 'VES', 'issuer' => $native->issuer, 'customer' => $native->customer,
                'total' => '1.50', 'total_value' => '0', 'total_igv' => '0', 'total_taxes' => '1.50',
                'exchange_rate_sale' => '10', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('notes')->insert(['document_id' => $target, 'affected_document_id' => $fixture['id'],
                'note_type' => 'debit', 'note_debit_type_id' => 'IGTF']);
        }
        $reader = app(SabSourceReader::class);
        $fixture['document'] = $reader->receive('sales', $fixture['id'], $this->admin->id)['data'];
        $taxDocument = $initial ? $fixture['document'] : $reader->receive('sales', $target, $this->admin->id)['data'];
        $values = FiscalAmounts::payment(['currency_type_id' => 'USD', 'original_amount' => '5',
            'exchange_rate' => '10', 'igtf_status' => 'subject', 'exchange_rate_date' => $date], 'VES', '1', true, '3');
        $method = ['catalog' => 'payment_method_types', 'id' => 'cash-usd', 'description' => 'Caja USD ficticia',
            'collection_kind' => 'cash', 'currency_type_id' => 'USD', 'cash_currency_type_id' => 'USD'];
        $receipt = $this->reconciliationPayment($fixture['id'], $date, [
            'operation_key' => (string) Str::uuid(),
            ...array_intersect_key($values, array_flip(['currency_type_id', 'original_amount', 'exchange_rate',
                'payment', 'tax_amount', 'exchange_rate_source', 'exchange_rate_date'])),
            'payment_method_type_id' => $method['id'], 'payment_method_snapshot' => json_encode($method),
            'calculation_snapshot' => json_encode($values['calculation_snapshot']),
            'change' => $change ? '0.20' : '0',
            'fiscal_context' => $change ? json_encode(['change_disbursement' => ['version' => 1]]) : null,
        ]);
        $global = DB::table('global_payments')->insertGetId(['payment_type' => DocumentPayment::class, 'payment_id' => $receipt,
            'destination_type' => Cash::class, 'destination_id' => 7, 'cash_session_id' => 7,
            'report_context' => json_encode(['version' => 2, 'currency_type_id' => 'USD', 'direction' => 'income',
                'date' => $date, 'method' => $method, 'destination_label' => 'Caja USD ficticia'])]);
        $derived = $this->reconciliationPayment($target, $date, [
            'receipt_parent_id' => $receipt, 'currency_type_id' => 'USD',
            'original_amount' => '0.15', 'payment' => '1.50', 'exchange_rate' => '10',
            'payment_method_type_id' => $method['id'], 'payment_method_snapshot' => json_encode($method),
            'calculation_snapshot' => json_encode(D::snapshot(['original_amount' => '0.15', 'payment' => '1.50',
                'tax_amount' => '0', 'converted_principal' => '1.50', 'payment_adjustment' => '0'])),
        ]);
        $tax = DB::table('document_taxes')->insertGetId(['document_id' => $target, 'document_payment_id' => $receipt,
            'tax_kind' => 'IGTF', 'code' => 'IGTF', 'base' => '50', 'amount' => '1.50',
            'base_ves' => '50', 'amount_ves' => '1.50', 'percentage' => '3']);
        if ($change) {
            $changeMethod = [...$method, 'id' => 'cash-ves', 'currency_type_id' => 'VES', 'cash_currency_type_id' => 'VES'];
            $out = DB::table('document_change_disbursements')->insertGetId(['document_id' => $fixture['id'],
                'document_payment_id' => $receipt, 'position' => 0, 'payment_method_type_id' => $changeMethod['id'],
                'currency_type_id' => 'VES', 'date_of_payment' => $date, 'original_amount' => '2', 'exchange_rate' => '10',
                'calculation_snapshot' => json_encode(D::snapshot(['original_amount' => '2', 'source_equivalent' => '.2']))]);
            DB::table('global_payments')->insert(['payment_type' => DocumentChangeDisbursement::class, 'payment_id' => $out,
                'destination_type' => Cash::class, 'destination_id' => 7, 'cash_session_id' => 7,
                'report_context' => json_encode(['version' => 2, 'currency_type_id' => 'VES', 'direction' => 'egress',
                    'date' => $date, 'method' => $changeMethod])]);
        }
        return [...$fixture, ...compact('receipt', 'derived', 'tax', 'global', 'taxDocument', 'date')];
    }

    public function test_igtf_adjustment_is_reviewed_without_cash_and_loses_visible_amount_on_foreign_attribution(): void
    {
        $fixture = $this->nativeSourceFixture();
        $date = $fixture['document']->issue_date->toDateString();
        $credit = (array) DB::table('documents')->where('id', $fixture['id'])->first();
        unset($credit['id']);
        $creditId = DB::table('documents')->insertGetId([...$credit, 'document_type_id' => '07', 'number' => $credit['number'] + 1]);
        DB::table('notes')->insert(['document_id' => $creditId, 'affected_document_id' => $fixture['id'], 'note_type' => 'credit']);
        $schema = DB::getSchemaBuilder();
        $schema->create('document_note_adjustments', function ($table) {
            $table->increments('id');
            $table->unsignedInteger('document_id');
            $table->unsignedInteger('affected_document_id');
            $table->string('kind');
            $table->decimal('amount', 30, 12);
            $table->string('status');
            $table->json('calculation_snapshot')->nullable();
            $table->timestamp('reversed_at', 6)->nullable();
            $table->timestamps();
        });
        try {
            $id = DB::table('document_note_adjustments')->insertGetId(['document_id' => $creditId,
                'affected_document_id' => $fixture['id'], 'kind' => 'IGTF', 'amount' => '1.50', 'status' => 'blocked',
                'created_at' => $date . ' 09:00:00']);
            $refundId = DB::table('document_note_refunds')->insertGetId(['document_id' => $creditId,
                'affected_document_id' => $fixture['id'], 'document_payment_id' => 1, 'component' => 'IGTF',
                'operation_key' => (string) Str::uuid(), 'request_hash' => str_repeat('a', 64),
                'context' => '{}', 'calculation_snapshot' => '{}', 'date_of_payment' => $date,
                'payment_method_type_id' => 'ficticio', 'currency_type_id' => 'VES', 'exchange_rate_source' => 'ficticia',
                'original_amount' => '1.50', 'amount' => '1.50', 'exchange_rate' => '1']);
            $refundIdentity = 'igtf-refund:' . $refundId;
            $identity = 'document_note_adjustments:' . $id;
            $capture = fn($previous = [], $day = null) => DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($day ?? $date, $day ?? $date, ['id' => (string) $fixture['document']->source_company_id], $previous));
            $records = $capture();
            $record = collect($records)->firstWhere('identity', $identity);
            $this->assertSame(['igtf_adjustment_blocked'], $record['issues']);
            $this->assertSame('blocked', $record['current']['state']);
            $this->assertReconciliationFraction('1.50', $record['current']['amount']);
            $this->assertSame([], $record['metrics']);

            $refund = collect($records)->firstWhere('identity', $refundIdentity);
            $this->assertSame(['igtf_refund_requires_review'], $refund['issues']);
            $this->assertSame([], $refund['metrics']);
            $this->assertArrayNotHasKey('amount', $refund['current']);
            $this->assertNull(collect($records)->firstWhere('identity', 'document_note_refunds:' . $refundId));

            $reversalDay = $fixture['document']->issue_date->copy()->addDay()->toDateString();
            $reversedAt = $reversalDay . ' 23:59:59.999999';
            DB::table('document_note_adjustments')->where('id', $id)->update(['status' => 'confirmed', 'reversed_at' => $reversedAt]);
            $beforeReversal = collect($capture($records))->firstWhere('identity', $identity);
            $this->assertSame('requires_review', $beforeReversal['current']['state']);
            $this->assertSame('confirmed', $beforeReversal['current']['observed_status']);
            $this->assertTrue($beforeReversal['current']['reversal_after_cut']);
            $this->assertSame($reversedAt, $beforeReversal['current']['reversed_at']);
            $this->assertSame($record['current'], $beforeReversal['previous_observation']);
            $this->assertSame([], $beforeReversal['metrics']);

            $dayOfReversal = collect($capture([], $reversalDay))->firstWhere('identity', $identity);
            $this->assertSame('reversed', $dayOfReversal['current']['state']);
            $this->assertArrayNotHasKey('reversal_after_cut', $dayOfReversal['current']);
            $this->assertSame([], $dayOfReversal['metrics']);
            DB::table('documents')->where('id', $creditId)->update(['issuer' => json_encode(['number' => $this->b->tax_id])]);
            $this->assertNull(collect($capture())->firstWhere('identity', $identity));
            $later = collect($capture($records))->firstWhere('identity', $identity);
            $this->assertNull($later['current']);
            $this->assertSame($record['current'], $later['previous_observation']);
            $lostRefund = collect($capture($records))->firstWhere('identity', $refundIdentity);
            $this->assertNull($lostRefund['current']);
            $this->assertSame($refund['current'], $lostRefund['previous_observation']);
            $this->assertSame(['igtf_adjustment_source_unavailable'], $later['issues']);
        } finally {
            $schema->drop('document_note_adjustments');
        }
    }

    public function test_igtf_receipt_observation_distinguishes_gross_cash_tax_and_verified_change(): void
    {
        $fixture = $this->nativeIgtfFixture(true, true);
        $service = app(NativeIgtfReceipt::class);
        $this->assertSame((string) $fixture['receipt'], $service->candidates($fixture['document'])[0]['id']);
        $proof = $service->observe($fixture['receipt']);
        $this->assertSame('initial', $proof['mode']);
        $this->assertSame($fixture['document']->id, $proof['principal_document_id']);
        $this->assertSame($proof['principal_document_id'], $proof['tax_document_id']);
        $this->assertReconciliationFraction('5.35', $proof['physical_cash']);
        $this->assertReconciliationFraction('50', $proof['principal_application']);
        $this->assertReconciliationFraction('1.50', $proof['tax_application']);
        $this->assertReconciliationFraction('0.15', $proof['received_tax']);
        $this->assertReconciliationFraction('2', $proof['change'][0]['amount']);
        $this->assertSame('VES', $proof['change'][0]['currency']);
    }

    public function test_igtf_receipt_observation_rejects_changed_note_links_and_duplicate_cash(): void
    {
        $fixture = $this->nativeIgtfFixture(false);
        $service = app(NativeIgtfReceipt::class);
        $proof = DB::transaction(fn() => $service->observe($fixture['receipt'], true));
        $this->assertSame('subsequent', $proof['mode']);
        $this->assertSame($fixture['taxDocument']->id, $proof['tax_document_id']);
        $this->assertReconciliationFraction('5.15', $proof['physical_cash']);
        DB::table('notes')->where('id', $proof['tax_note']['id'])->update(['affected_document_id' => $fixture['id'] + 999]);
        try {
            $service->observe($fixture['receipt']);
            $this->fail('La nota con otra factura necesita una revisión.');
        } catch (ApiProblem $problem) {
            $this->assertSame('IGTF_SOURCE_INCONSISTENT', $problem->errorCode);
        }
        DB::table('notes')->where('id', $proof['tax_note']['id'])->update(['affected_document_id' => $fixture['id']]);
        DB::table('global_payments')->insert(['payment_type' => DocumentPayment::class, 'payment_id' => $fixture['derived']]);
        $this->expectExceptionMessage('Los importes, el vuelto o los vínculos fiscales del cobro de SAB requieren revisión.');
        $service->observe($fixture['receipt']);
    }

    /** @dataProvider igtfReceiptModes */
    public function test_igtf_receipt_posts_one_cash_movement_and_reverses_its_document_applications(bool $initial, bool $separateDate = false): void
    {
        if ($separateDate) {
            \Illuminate\Support\Facades\Date::setTestNow(now('America/Caracas')->startOfMonth()->addDays(9)->setTime(12, 0));
        }
        $fixture = $this->nativeIgtfFixture($initial, $initial);
        $date = $fixture['date'];
        $tax = app(TaxConfigurationService::class);
        $rule = $tax->createRule(['code' => 'IGTF-FICTICIO', 'name' => 'IGTF de prueba aislada', 'tax' => 'IGTF',
            'scenario' => 'receipt', 'rate_percent' => '3', 'effective_from' => $date,
            'source_reference' => 'Regla ficticia para comprobar el vínculo contable.'], $this->admin->id);
        $rule = $tax->approveRule($rule->id, $rule->version, $this->admin->id);
        $component = ['tax' => 'IGTF', 'rule_id' => $rule->id, 'base' => '50', 'amount' => '1.50',
            'manual_reason' => 'Monto fiscal y cobro ficticio revisados.'];
        $docs = app(DocumentService::class);
        $accounts = Account::get()->keyBy('code');
        $invoice = $fixture['document'];
        $vat = $fixture['config']['input']['tax_components'];
        $invoice = $docs->validate($invoice->id, $invoice->version, ['source_confirmed' => true,
            'tax_components' => $initial ? [...$vat, $component] : $vat], $this->admin->id);
        $before = $docs->propose($invoice->id, $invoice->version, $date, ['counterparty' => $accounts['1.1.03']->id,
            'base' => $accounts['4.1']->id, 'vat' => $accounts['2.1.02']->id, 'other_taxes' => $accounts['2.1.05']->id,
            'rounding' => $accounts['6.4']->id], $this->admin->id);
        $this->postPrepared($before, 'igtf-invoice-' . Str::uuid());
        if (!$initial) {
            $note = $fixture['taxDocument']->fresh();
            $docs->validate($note->id, $note->version, ['source_confirmed' => true,
                'related_document_id' => $invoice->id, 'tax_explanation' => 'Nota de IGTF exclusiva sin IVA.',
                'tax_components' => [$component]], $this->admin->id);
        }
        $service = app(IgtfReceiptAccounting::class);
        $preview = $service->preview($fixture['receipt']);
        $changeAccounts = [];
        foreach ($preview['source']['change'] as $change) { $changeAccounts[$change['id']] = $accounts['1.1.01']->id; }
        $accountingDate = $separateDate ? (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') : $date;
        if ($separateDate) {
            \Illuminate\Support\Facades\Date::setTestNow(now('America/Caracas')->addDay());
        }
        $input = ['source_hash' => $preview['source_hash'], 'accounting_date' => $accountingDate,
            'date_reason' => $separateDate ? 'Registro contable ficticio al día siguiente.' : null,
            'cash_account_id' => $accounts['1.1.01']->id, 'tax_account_id' => $accounts['2.1.05']->id,
            'change_accounts' => $changeAccounts, 'destination_reference' => 'Caja y desembolso ficticios revisados.'];
        $entry = $service->prepare($fixture['receipt'], $input, $this->admin->id, null);
        $this->assertSame('missing', $preview['comparison']['status']);
        $this->assertSame('pending', $service->preview($fixture['receipt'])['comparison']['status']);
        $this->assertSame($entry->id, $service->prepare($fixture['receipt'], $input, $this->admin->id, null)->id);
        DB::table('document_taxes')->where('id', $fixture['tax'])->update(['percentage' => '4']);
        try {
            app(EntryService::class)->transition($entry->id, $entry->version, $this->admin->id, 'submit');
            $this->fail('La evidencia fiscal cambió después de preparar el asiento.');
        } catch (ApiProblem $problem) {
            $this->assertSame('IGTF_SOURCE_INCONSISTENT', $problem->errorCode);
        }
        DB::table('document_taxes')->where('id', $fixture['tax'])->update(['percentage' => '3']);
        $posted = $this->postPrepared($entry, 'igtf-receipt-' . Str::uuid());
        $refundBasis = ['receipt' => ['id' => (string) $fixture['receipt']], 'igtf' => ['tax_id' => (string) $fixture['tax']],
            'native_invoice_id' => (string) $fixture['id'], 'source_company_id' => (string) $invoice->source_company_id,
            'date' => $accountingDate, 'document_currency' => 'VES', 'document_amount' => D::fraction('1.20'),
            'cash_currency' => 'USD', 'cash_amount' => D::fraction('0.10'), 'exchange_rate' => '12.034'];
        $linked = DB::readSnapshot(fn() => $service->refundOriginalReceipt($refundBasis, $accountingDate));
        $this->assertSame('matched', $linked['status']);
        $this->assertSame($posted->id, $linked['entry_id']);
        $this->assertSame('matched', $linked['recognition']['status']);
        $this->assertSame($initial ? $before->id : $posted->id, $linked['recognition']['entry_id']);
        $this->assertSame($accounts['2.1.05']->id, $linked['recognition']['account_id']);
        $this->assertSame('1.50000000', $linked['recognition']['tax_credit_ves']);
        $this->assertSame('measured', $linked['refund_measurement']['status']);
        $this->assertReconciliationFraction('1.20', $linked['refund_measurement']['carrying_amount_ves']);
        $this->assertReconciliationFraction('1.2034', $linked['refund_measurement']['cash_amount_ves']);
        $this->assertReconciliationFraction('0.0034', $linked['refund_measurement']['difference_ves']);
        $draftSource = [...$refundBasis, 'id' => '42', 'reversal' => null, 'third_party_id' => $invoice->third_party_id,
            'movement' => ['method' => ['collection_kind' => 'cash']]];
        $lines = $service->refundDraftLines($draftSource, $linked, $accounts['1.1.01'], $accounts['6.4']);
        $this->assertSame([$accounts['2.1.05']->id, $accounts['1.1.01']->id, $accounts['6.4']->id], array_column($lines, 'account_id'));
        $this->assertReconciliationFraction('1.20', D::fraction($lines[0]['debit']));
        $this->assertReconciliationFraction('1.2034', D::fraction($lines[1]['credit']));
        $this->assertReconciliationFraction('0.0034', D::fraction($lines[2]['debit']));
        $wrongTax = [...$refundBasis, 'igtf' => ['tax_id' => (string) ($fixture['tax'] + 1)]];
        $this->assertSame('requires_review', DB::readSnapshot(fn() => $service->refundOriginalReceipt($wrongTax, $accountingDate))['status']);
        if (!$initial) {
            $record = FiscalRecord::where('source_document_id', $note->id)->where('status', 'validated')->firstOrFail();
            $evidence = app(\Modules\Accounting\Services\FiscalRegisterLedger::class)->evidence([[
                'id' => $record->id, 'document_id' => $note->id, 'status' => $record->status,
                'kind' => $note->kind, 'number' => $note->number,
                'rule_snapshot' => $record->rule_snapshot, 'amounts_ves_exact' => $record->amounts_ves,
            ]])[$record->id];
            $comparison = $evidence['entries'][0]['amount_comparison'];
            $this->assertSame('matched', $comparison['status'], json_encode($comparison));
            $this->assertReconciliationFraction('1.50', D::fraction($comparison['fields']['other_taxes']['posted_ves']));
            $this->assertSame('snapshot_linked', $evidence['status']);
        }
        $this->assertSame('matched', $service->preview($fixture['receipt'])['comparison']['status']);
        if ($initial && !$separateDate) {
            $this->assertSealedIgtfComparison($fixture, (string) $invoice->source_company_id);
        }
        if ($separateDate) {
            $reconciliation = app(\Modules\Accounting\Services\ReconciliationService::class);
            $receipt = $reconciliation->capture(['from' => $date, 'to' => $accountingDate],
                $this->admin->id, 'igtf-change-date-' . Str::uuid());
            $cut = $reconciliation->show($receipt['run_id']);
            $change = collect($cut['records'])->firstWhere('identity', 'igtf-receipt:' . $fixture['receipt']);
            $this->assertContains('change_disbursement_dates_differ', $change['issues']);
            $this->assertContains('igtf_receipt_dates_differ', $change['issues']);
            $this->assertNotNull(collect($cut['tasks'])->firstWhere('id', $change['task_id']));
            $taxGroups = collect($cut['manifest']['groups'])->where('scope', 'igtf_receipts')->keyBy('basis');
            $this->assertCount(2, $taxGroups);
            $this->assertSame($date, $taxGroups['payment_date']['date']);
            $this->assertSame($accountingDate, $taxGroups['accounting_date']['date']);
            $this->assertSame('USD', $taxGroups['payment_date']['currency']);
            $this->assertSame('USD', $taxGroups['accounting_date']['currency']);
            $this->assertReconciliationFraction('0.15', $taxGroups['payment_date']['sides']['source']['amounts']['igtf']['total']);
            $this->assertReconciliationFraction('0.15', $taxGroups['accounting_date']['sides']['accounting']['amounts']['igtf']['total']);
            $dailyReceipt = fn(string $day) => DB::readSnapshot(fn() => collect(app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($day, $day, ['id' => (string) $invoice->source_company_id]))->firstWhere('identity', $change['identity']));
            $paymentDay = $dailyReceipt($date);
            $this->assertSame('pending', $paymentDay['current']['comparison']['status']);
            $this->assertSame(['source'], collect($paymentDay['metrics'])->where('scope', 'igtf_receipts')->pluck('side')->all());
            $postingDay = $dailyReceipt($accountingDate);
            $this->assertContains('igtf_receipt_dates_differ', $postingDay['issues']);
            $this->assertSame('Registro contable ficticio al día siguiente.', $postingDay['current']['comparison']['date_reason']);
            $this->assertSame(['accounting'], collect($postingDay['metrics'])->where('scope', 'igtf_receipts')->pluck('side')->all());
            $groups = collect($cut['manifest']['groups'])->where('scope', 'change_disbursements')->keyBy('basis');
            $this->assertCount(2, $groups);
            $this->assertSame($date, $groups['payment_date']['date']);
            $this->assertSame($accountingDate, $groups['accounting_date']['date']);
            $this->assertReconciliationFraction('2', $groups['payment_date']['sides']['source']['amounts']['cash']['total']);
            $this->assertReconciliationFraction('2', $groups['accounting_date']['sides']['accounting']['amounts']['cash']['total']);
            return;
        }
        $cut = DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
            ->capture($date, $date, ['id' => (string) $invoice->source_company_id]));
        $igtf = collect($cut)->firstWhere('identity', 'igtf-receipt:' . $fixture['receipt']);
        $this->assertSame([], $igtf['issues']);
        $taxMetrics = collect($igtf['metrics'])->where('scope', 'igtf_receipts')->values()->all();
        $this->assertSame(['source', 'accounting'], array_column($taxMetrics, 'side'));
        $changes = collect($igtf['metrics'])->where('scope', 'change_disbursements')->values();
        $this->assertCount($initial ? 1 : 0, $changes);
        if ($initial) {
            $this->assertSame('accounting', $changes[0]['side']);
            $this->assertSame('accounting_date', $changes[0]['basis']);
            $this->assertSame('VES', $changes[0]['currency']);
            $this->assertSame(D::fraction('2'), $changes[0]['amounts']['cash']);
            $this->assertCount(1, $igtf['current']['posted_change_disbursements']['lines']);
        }
        $item = OpenItem::where('source_document_id', $invoice->id)->firstOrFail();
        $this->assertSame('1110.000000000000', $item->remaining_original);
        $this->assertSame($initial ? '53.50000000' : '51.50000000', $posted->lines()
            ->where('account_id', $accounts['1.1.01']->id)->where('debit', '>', '0')->firstOrFail()->debit);
        $this->assertSame($initial ? '0.00' : '1.50', D::represent(
            $posted->lines()->where('account_id', $accounts['2.1.05']->id)->sum('credit'), 2, true));
        $matches = app(PaymentMatchEndpoints::class);
        $settlement = Settlement::where('journal_entry_id', $posted->id)->firstOrFail();
        $cash = DB::readSnapshot(fn() => $matches->ledger('cash', $settlement->id));
        $this->assertTrue($cash['eligible']);
        $this->assertReconciliationFraction($initial ? '5.35' : '5.15', $cash['snapshot']['amount']);
        $principal = SettlementAllocation::where('open_item_id', $item->id)->where('journal_entry_id', $posted->id)->firstOrFail();
        $taxAllocation = $principal;
        if (!$initial) {
            $noteItem = OpenItem::where('source_document_id', $fixture['taxDocument']->id)->firstOrFail();
            $this->assertSame('settled', $noteItem->status);
            $applied = SettlementAllocation::where('open_item_id', $noteItem->id)->firstOrFail();
            $derived = DB::readSnapshot(fn() => $matches->ledger('application', $applied->id));
            $this->assertTrue($derived['eligible']);
            $this->assertReconciliationFraction('1.50', $derived['snapshot']['amount']);
            $taxAllocation = $applied;
        }
        $this->makeMatch($fixture['receipt'], 'cash', $settlement->id, $initial ? '5.35' : '5.15');
        $this->makeMatch($fixture['receipt'], 'application', $principal->id, '50');
        $this->makeMatch($fixture['derived'], 'application', $taxAllocation->id, '1.50');
        $entries = app(EntryService::class);
        try {
            $entries->prepareReversal($posted->id, $date, 'El origen sigue vigente en SAB.', $this->admin->id);
            $this->fail('SAB conserva el cobro activo.');
        } catch (ApiProblem $problem) {
            $this->assertSame('IGTF_NATIVE_REVERSAL_REQUIRED', $problem->errorCode);
        }
        DB::table('document_payments')->whereIn('id', [$fixture['receipt'], $fixture['derived']])
            ->update(['reversed_at' => $date . ' 10:00:00', 'reversed_by' => $this->admin->id,
                'reversal_reason' => 'Reversión ficticia conjunta.']);
        if ($initial) {
            DB::table('document_change_disbursements')->where('document_payment_id', $fixture['receipt'])
                ->update(['reversed_at' => $date . ' 10:00:00']);
        } else {
            DB::table('documents')->where('id', substr($fixture['taxDocument']->source_id, 10))->update(['state_type_id' => '11']);
        }
        $readReceiptCut = fn(?string $day = null) => DB::readSnapshot(fn() => collect(app(\Modules\Accounting\Services\ReconciliationDataset::class)
            ->capture($day ?? $date, $day ?? $date, ['id' => (string) $invoice->source_company_id]))
            ->firstWhere('identity', 'igtf-receipt:' . $fixture['receipt']));
        $beforeBookReversal = $readReceiptCut();
        $this->assertNull($beforeBookReversal['current']);
        $this->assertSame(['original'], array_keys($beforeBookReversal['posted_igtf_history']));
        $this->assertSame($date, $beforeBookReversal['native_igtf_reversal']['date']);
        $this->assertSame(['igtf_receipt_accounting_pending'], $beforeBookReversal['issues']);
        $reversalDay = $initial ? (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') : $date;
        if ($initial) {
            \Illuminate\Support\Facades\Date::setTestNow(\Illuminate\Support\Carbon::parse($reversalDay, 'America/Caracas')->setHour(12));
        }
        $reverse = $entries->prepareReversal($posted->id, $reversalDay, 'SAB registró el reverso de este cobro ficticio.', $this->admin->id);
        $this->postPrepared($reverse, 'igtf-reversal-' . Str::uuid());
        $this->assertSame($initial ? '1161.500000000000' : '1160.000000000000', $item->fresh()->remaining_original);
        $this->assertSame('reversed', $settlement->fresh()->status);

        $book = $readReceiptCut();
        if ($initial) {
            $this->assertSame(['original'], array_keys($book['posted_igtf_history']));
            $reversalBook = $readReceiptCut($reversalDay);
            $this->assertSame(['reversal'], array_keys($reversalBook['posted_igtf_history']));
            $this->assertSame($reversalDay, $reversalBook['posted_igtf_history']['reversal']['accounting_date']);
            $book['posted_igtf_history'] += $reversalBook['posted_igtf_history'];
            array_push($book['metrics'], ...$reversalBook['metrics']);
        }
        $this->assertNull($book['current']);
        $this->assertSame($initial ? ['igtf_receipt_accounting_pending'] : [], $book['issues']);
        $this->assertSame($date, $book['native_igtf_reversal']['date']);
        $this->assertSame($posted->id, $book['posted_igtf_history']['original']['entry_id']);
        $this->assertSame($reverse->id, $book['posted_igtf_history']['reversal']['entry_id']);
        $historicalTax = collect($book['metrics'])->where('scope', 'igtf_receipts')->where('side', 'accounting')->values();
        $this->assertSame(['active', 'reversal'], $historicalTax->pluck('state')->all());
        $this->assertSame(['accounting', 'accounting'], $historicalTax->pluck('side')->all());
        $this->assertSame(['accounting_date', 'accounting_date'], $historicalTax->pluck('basis')->all());
        $this->assertReconciliationFraction('0.15', $historicalTax[0]['amounts']['igtf']);
        $this->assertReconciliationFraction('-0.15', $historicalTax[1]['amounts']['igtf']);
        $nativeTax = collect($book['metrics'])->where('scope', 'igtf_receipts')->where('side', 'source')->values();
        $this->assertSame(['active', 'reversal'], $nativeTax->pluck('state')->all());
        $this->assertReconciliationFraction('0.15', $nativeTax[0]['amounts']['igtf']);
        $this->assertReconciliationFraction('-0.15', $nativeTax[1]['amounts']['igtf']);
        if ($initial) {
            $this->assertSame(['igtf_receipt_dates_differ'], $reversalBook['issues']);
        }
        $originalFiscalAmount = DB::table('document_taxes')->where('id', $fixture['tax'])->value('amount');
        DB::table('document_taxes')->where('id', $fixture['tax'])->update(['amount' => '1.51']);
        try {
            $unverified = $readReceiptCut();
            $this->assertArrayNotHasKey('native_igtf_reversal', $unverified);
            $this->assertContains('igtf_receipt_unverified', $unverified['issues']);
            $this->assertSame(['accounting'], collect($unverified['metrics'])->pluck('side')->unique()->values()->all());
        } finally {
            DB::table('document_taxes')->where('id', $fixture['tax'])->update(['amount' => $originalFiscalAmount]);
        }
        if ($initial) {
            $historicalChange = collect($book['metrics'])->where('scope', 'change_disbursements')->values();
            $this->assertSame(['active', 'reversal'], $historicalChange->pluck('state')->all());
            $this->assertReconciliationFraction('2', $historicalChange[0]['amounts']['cash']);
            $this->assertReconciliationFraction('-2', $historicalChange[1]['amounts']['cash']);
        }
        $later = (new \DateTimeImmutable($reversalDay))->modify('+1 day')->format('Y-m-d');
        DB::table('document_payments')->where('id', $fixture['receipt'])->update(['reversed_at' => $later . ' 10:00:00']);
        $laterCut = DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
            ->capture($later, $later, ['id' => (string) $invoice->source_company_id]));
        $laterIgtf = collect($laterCut)->firstWhere('identity', 'igtf-receipt:' . $fixture['receipt']);
        $this->assertSame(['igtf_receipt_unverified'], $laterIgtf['issues']);
        $this->assertSame([], $laterIgtf['metrics']);
        if (!$initial) {
            $this->assertSame('reversed', $noteItem->fresh()->status);
            $fiscal = FiscalRecord::where('source_document_id', $fixture['taxDocument']->id)->get();
            $this->assertCount(1, $fiscal);
            $this->assertSame('voided', $fiscal->first()->status);
            $request = \Illuminate\Http\Request::create('/tax/registers', 'GET',
                ['from' => $date, 'to' => $date, 'side' => 'sales']);
            $register = app(\Modules\Accounting\Http\Controllers\FiscalRegisterController::class)->index($request)['data'];
            $section = collect($register['sections'])->firstWhere('profile', 'ordinary');
            $row = collect($section['rows'])->firstWhere('id', $fiscal->first()->id);
            $this->assertSame('voided', $row['status']);
            $this->assertSame('0.00', $row['amounts_ves']['total']);
            $this->assertSame('1.50', $row['voided_amounts_ves']['total']);
            $this->assertSame('1160.00', $section['totals']['total']);
            $invoiceRow = collect($section['rows'])->firstWhere('document_id', $invoice->id);
            $this->assertSame('snapshot_linked', $invoiceRow['ledger']['status']);
            $this->assertSame($before->id, $invoiceRow['ledger']['entries'][0]['entry_id']);
            $comparison = $invoiceRow['ledger']['entries'][0]['amount_comparison'];
            $this->assertSame('matched', $comparison['status']);
            $this->assertReconciliationFraction('160', D::fraction($comparison['fields']['vat']['posted_ves']));
            $this->assertSame('reversed_effect_linked', $row['ledger']['status']);
            $this->assertSame($reverse->id, $row['ledger']['entries'][0]['reversals'][0]['entry_id']);
            $csv = app(\Modules\Accounting\Services\FiscalRegisterCsv::class)->write($register);
            $this->assertStringContainsString('Antecedente anulado', $csv);
            $this->assertStringContainsString('Cotejo contable', $csv);
            $this->assertStringContainsString('Renglones verificados', $csv);
            if ($initial) {
            $this->assertPostedIgtfRefundLifecycle($fixture, $invoice, $accounts, $component);
        }
        $cut = DB::readSnapshot(fn() => app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($date, $date, ['id' => (string) $invoice->source_company_id]));
            $noteEvidence = collect($cut)->firstWhere('identity', $fixture['taxDocument']->source_id);
            $this->assertSame($row['amounts_ves_exact'], $noteEvidence['fiscal_events'][0]['amounts_ves_exact']);
            $this->assertSame($row['voided_amounts_ves'], $noteEvidence['fiscal_events'][0]['voided_amounts_ves']);
            $this->assertSame('reversed_effect_linked', $noteEvidence['fiscal_events'][0]['ledger']['status']);
            $this->assertSame($reverse->id, collect($noteEvidence['posted_entries'])->firstWhere('reversal_of', $posted->id)['id']);
            $this->assertCount(2, collect($noteEvidence['metrics'])->where('scope', 'ledger'));
            $groups = collect(app(\Modules\Accounting\Services\ReconciliationTotals::class)->summarize($cut))
                ->where('scope', 'fiscal_documents');
            $voided = $groups->where('state', 'voided')->where('type', 'sale_debit_note')->sole();
            $this->assertSame('ordinary', $voided['profile']);
            $this->assertSame($date, $voided['date']);
            $this->assertSame('fiscal_event_date', $voided['basis']);
            $this->assertReconciliationFraction('0', $voided['sides']['received']['amounts']['total']['total']);
            $valid = $groups->where('state', 'validated')->where('type', 'sale_invoice')->sole();
            $this->assertReconciliationFraction('1160', $valid['sides']['received']['amounts']['total']['total']);
            $this->assertReconciliationFraction('1160', $valid['sides']['accounting']['amounts']['total']['total']);
            $this->assertReconciliationFraction('160', $valid['sides']['accounting']['amounts']['vat']['total']);
            $this->assertReconciliationFraction('0', $voided['sides']['accounting']['amounts']['total']['total']);
            $this->assertTrue($row['ledger']['entries'][0]['reversals'][0]['lines_match']);
            $reversedLine = $reverse->lines()->firstOrFail();
            try {
                DB::table($reversedLine->getTable())->where('id', $reversedLine->id)
                    ->update(['description' => 'Cambio ficticio después de contabilizar']);
                $this->fail('El reverso contabilizado debe conservar sus renglones.');
            } catch (\Illuminate\Database\QueryException $error) {
                $this->assertStringContainsString('Líneas contabilizadas inmutables', $error->getMessage());
            }
        }
    }

    private function assertPostedIgtfRefundLifecycle(array $fixture, $invoice, $accounts, array $component): void
    {
        $date = $fixture['date'];
        $native = DB::table('documents')->find($fixture['id']);
        $control = '00-IGTF-DEV-1';
        $note = DB::table('documents')->insertGetId(['series' => 'NC-IGTF-FICTICIA', 'number' => 43,
            'document_type_id' => '07', 'date_of_issue' => $date, 'state_type_id' => '01', 'currency_type_id' => 'VES',
            'issuer' => $native->issuer, 'customer' => $native->customer, 'control_number' => $control,
            'fiscal_emission_mode' => 'free_form', 'total' => '116', 'total_value' => '100',
            'total_igv' => '16', 'total_taxes' => '16', 'exchange_rate_sale' => '1',
            'created_at' => now(), 'updated_at' => now()]);
        DB::table('notes')->insert(['document_id' => $note, 'affected_document_id' => $fixture['id'],
            'note_type' => 'credit', 'creation_key' => (string) Str::uuid()]);
        $emission = (string) Str::uuid();
        DB::table('document_emissions')->insert(['document_id' => $note, 'operation_key' => $emission,
            'control_number' => $control, 'status' => 'not_requested',
            'response' => json_encode(['free_form_control' => ['control_number' => $control,
                'evidence_reference' => 'Control ficticio', 'actor_id' => $this->admin->id, 'recorded_at' => now()->toIso8601String()]])]);
        $reader = app(SabSourceReader::class);
        $bookNote = $reader->receive('sales', $note, $this->admin->id)['data'];
        $vat = $fixture['config']['input']['tax_components'][0];
        app(DocumentService::class)->validate($bookNote->id, $bookNote->version, ['source_confirmed' => true,
            'related_document_id' => $invoice->id, 'tax_components' => [[...$vat, 'base' => '100', 'amount' => '16']]], $this->admin->id);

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
            $adjustment = DB::table('document_note_adjustments')->insertGetId(['document_id' => $note,
                'affected_document_id' => $fixture['id'], 'kind' => 'IGTF', 'status' => 'confirmed',
                'tax_id' => $fixture['tax'], 'amount' => $component['amount'],
                'created_at' => $invoice->issue_date->copy()->subDay()->toDateTimeString(),
                'context' => json_encode(['document_payment_id' => $fixture['receipt']])]);
            $receipt = (array) DB::table('document_payments')->find($fixture['receipt']);
            $refund = DB::table('document_note_refunds')->insertGetId(['document_id' => $note,
                'affected_document_id' => $fixture['id'], 'document_payment_id' => $fixture['receipt'],
                'adjustment_id' => $adjustment, 'component' => 'IGTF', 'operation_key' => (string) Str::uuid(),
                'request_hash' => str_repeat('e', 64), 'date_of_payment' => $date,
                'payment_method_type_id' => 'refund-ves', 'currency_type_id' => 'VES', 'exchange_rate_source' => 'Ficticia',
                'original_amount' => '1.50', 'amount' => '1.50', 'exchange_rate' => '1',
                'calculation_snapshot' => json_encode(D::snapshot(['original_amount' => '1.50', 'amount' => '1.50',
                    'converted_principal' => '1.50', 'payment_adjustment' => '0'])),
                'context' => json_encode(['source_payment' => array_intersect_key($receipt, array_flip([
                    'id', 'operation_key', 'currency_type_id', 'original_amount', 'tax_amount', 'exchange_rate',
                ])), 'payment_method' => ['id' => 'refund-ves'], 'destination' => ['destination_type' => Cash::class, 'destination_id' => 8],
                    'emission_key' => $emission, 'fiscal_emission_mode' => 'free_form', 'control_number' => $control])]);
            DB::table('global_payments')->insert(['payment_type' => \App\Models\Tenant\DocumentNoteRefund::class,
                'payment_id' => $refund, 'destination_type' => Cash::class, 'destination_id' => 8, 'cash_session_id' => 8,
                'report_context' => json_encode(['version' => 2, 'currency_type_id' => 'VES', 'direction' => 'egress',
                    'date' => $date, 'exchange_rate' => '1', 'method' => ['catalog' => 'payment_method_types',
                        'id' => 'refund-ves', 'collection_kind' => 'cash', 'cash_currency_type_id' => 'VES']])]);
            $service = app(IgtfReceiptAccounting::class);
            $input = ['cash_account_id' => $accounts['1.1.01']->id, 'accounting_date' => $date,
                'unremitted_evidence' => 'Se verificó el pendiente ficticio de IGTF.',
                'destination_reference' => 'Turno y cuenta ficticios verificados.'];
            $plan = $service->refundEntryPlan($refund, $input);
            $input['source_hash'] = $plan['source_hash'];
            $draft = $service->prepareRefundEntry($refund, $input, $this->admin->id);
            $this->assertSame('draft', $draft->status);
            try {
                $service->prepareRefundEntry($refund, $input, $this->admin->id);
                $this->fail('La devolución admite un solo asiento.');
            } catch (ApiProblem $error) {
                $this->assertSame('IGTF_REFUND_ENTRY_EXISTS', $error->errorCode);
            }
            DB::table('document_note_adjustments')->where('id', $adjustment)->update([
                'created_at' => $invoice->issue_date->copy()->subDay()->toDateTimeString(),
            ]);
            $pending = DB::readSnapshot(fn() => collect(app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($date, $date, ['id' => (string) $invoice->source_company_id]))
                ->firstWhere('identity', 'document_note_adjustments:' . $adjustment));
            $this->assertNotNull($pending);
            $this->assertSame(['igtf-refund:' . $refund], $pending['current']['refund_comparison']['unverified_refund_identities']);
            $this->assertNull($pending['current']['refund_comparison']['amount_not_covered_by_verified_refunds']);
            $this->assertSame(['igtf-refund:' . $refund],
                $pending['current']['refund_comparison']['verified_tax_carrying_ves']['unverified_refund_identities']);
            $posted = $this->postPrepared($draft, 'igtf-refund-post-' . Str::uuid());
            $this->assertSame('1.50000000', $posted->total_debit);
            $this->assertSame('1.50000000', $posted->total_credit);
            $this->assertSame($accounts['2.1.05']->id, $posted->lines()->where('debit', '>', '0')->firstOrFail()->account_id);
            $capture = fn() => DB::readSnapshot(fn() => collect(app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($date, $date, ['id' => (string) $invoice->source_company_id]))->keyBy('identity'));
            $refundIdentity = 'igtf-refund:' . $refund;
            $adjustmentIdentity = 'document_note_adjustments:' . $adjustment;
            DB::beginTransaction();
            try {
                DB::table('global_payments')->where('payment_type', \App\Models\Tenant\DocumentNoteRefund::class)
                    ->where('payment_id', $refund)->delete();
                DB::table('document_note_refunds')->where('id', $refund)->delete();
                $missingSource = $capture()[$refundIdentity];
                $this->assertNull($missingSource['current']);
                $this->assertNull($missingSource['previous_observation']);
                $this->assertSame(['igtf_refund_source_unavailable'], $missingSource['issues']);
                $this->assertSame([], $missingSource['metrics']);
            } finally {
                DB::rollBack();
            }

            $cut = $capture();
            $record = $cut[$refundIdentity];
            $adjustmentRecord = $cut[$adjustmentIdentity];
            $links = $adjustmentRecord['current']['verified_refund_effects'];
            $this->assertCount(1, $links);
            $this->assertSame($refundIdentity, $links[0]['refund_identity']);
            $this->assertSame($record['current']['evidence_hash'], $links[0]['evidence_hash']);
            $this->assertSame($posted->id, $links[0]['comparison']['entry_id']);
            $this->assertSame('matched', $links[0]['comparison']['status']);
            $this->assertReconciliationFraction('1.50', $links[0]['document_amount']);
            $subtotal = $adjustmentRecord['current']['refund_comparison'];
            $this->assertReconciliationFraction('1.50', $subtotal['active']);
            $this->assertReconciliationFraction('0', $subtotal['reversed']);
            $this->assertReconciliationFraction('1.50', $subtotal['verified_tax_carrying_ves']['active']);
            $this->assertReconciliationFraction('0', $subtotal['verified_tax_carrying_ves']['reversed']);
            $this->assertSame([], $subtotal['verified_tax_carrying_ves']['unverified_refund_identities']);
            $this->assertSame([], $subtotal['unverified_refund_identities']);
            $this->assertSame([], $adjustmentRecord['metrics']);
            $this->assertContains('igtf_adjustment_accounting_unverified', $adjustmentRecord['issues']);
            $this->assertSame('matched', $record['current']['comparison']['status']);
            $this->assertSame($posted->id, $record['current']['comparison']['entry_id']);
            $taxComparison = $record['current']['comparison']['tax_carrying_comparison'];
            $this->assertSame('matched', $taxComparison['status']);
            $this->assertSame($posted->metadata['financial_effect']['input']['source_hash'], $taxComparison['proof_sha256']);
            $this->assertReconciliationFraction('1.50', $taxComparison['original_receipt']['refund_measurement']['carrying_amount_ves']);
            $this->assertSame(['source', 'accounting'], array_column($record['metrics'], 'side'));
            foreach ($record['metrics'] as $metric) {
                $this->assertSame('igtf_refund', $metric['type']);
                $this->assertReconciliationFraction('1.50', $metric['amounts']['cash']);
            }
            $this->assertSame([], $record['issues']);
            $entries = app(EntryService::class);
            try {
                $entries->prepareReversal($posted->id, $date, 'Reverso de devolución ficticia.', $this->admin->id);
                $this->fail('Primero se debe registrar el reverso de origen.');
            } catch (ApiProblem $error) {
                $this->assertSame('IGTF_REFUND_NATIVE_REVERSAL_REQUIRED', $error->errorCode);
            }
            $later = $invoice->issue_date->copy()->addDay()->toDateString();
            DB::table('document_note_refunds')->where('id', $refund)->update(['reversed_at' => $later . ' 14:00:00',
                'reversed_by' => $this->admin->id, 'reversal_key' => (string) Str::uuid(), 'reversal_reason' => 'Reverso ficticio en SAB']);
            $earlierCut = $capture();
            $this->assertSame('disbursement_verified', $earlierCut[$refundIdentity]['current']['state']);
            $this->assertSame($later, $earlierCut[$refundIdentity]['current']['reversal']['date']);
            $this->assertSame('matched', $earlierCut[$adjustmentIdentity]['current']['verified_refund_effects'][0]['comparison']['status']);

            DB::table('document_note_refunds')->where('id', $refund)->update(['reversed_at' => $date . ' 14:00:00']);
            $unpaired = $capture()[$adjustmentIdentity]['current']['refund_comparison'];
            $this->assertSame([$refundIdentity], $unpaired['unverified_refund_identities']);
            $this->assertNull($unpaired['amount_not_covered_by_verified_refunds']);
            $reverse = $entries->prepareReversal($posted->id, $date, 'Reverso ficticio acreditado en SAB.', $this->admin->id);
            $this->assertSame($posted->id, $this->postPrepared($reverse, 'igtf-refund-reverse-' . Str::uuid())->reversal_of);
            $reversedCut = $capture();
            $record = $reversedCut[$refundIdentity];
            $this->assertSame('reversed', $record['current']['comparison']['status']);
            $reversalLink = $reversedCut[$adjustmentIdentity]['current']['verified_refund_effects'][0]['comparison'];
            $this->assertSame('reversed', $reversalLink['status']);
            $this->assertSame($reverse->id, $reversalLink['reversal_id']);
            $this->assertSame($reverse->id, $record['current']['comparison']['reversal_id']);
            $offsets = collect($record['metrics'])->where('state', 'reversal')->values();
            $this->assertCount(2, $offsets);
            $this->assertReconciliationFraction('-1.50', $offsets[0]['amounts']['cash']);
            $this->assertReconciliationFraction('-1.50', $offsets[1]['amounts']['cash']);
            $this->assertSame([], $record['issues']);
            DB::table('document_note_adjustments')->where('id', $adjustment)->update(['reversed_at' => $later . ' 14:00:00']);
            $adjustmentOnlyCut = DB::readSnapshot(fn() => collect(app(\Modules\Accounting\Services\ReconciliationDataset::class)
                ->capture($later, $later, ['id' => (string) $invoice->source_company_id]))->keyBy('identity'));
            $this->assertFalse($adjustmentOnlyCut->has($refundIdentity));
            $historicalSubtotal = $adjustmentOnlyCut[$adjustmentIdentity]['current']['refund_comparison'];
            $this->assertSame([], $historicalSubtotal['unverified_refund_identities']);
            $this->assertReconciliationFraction('0', $historicalSubtotal['active']);
            $this->assertReconciliationFraction('1.50', $historicalSubtotal['reversed']);
            $this->assertReconciliationFraction('0', $historicalSubtotal['verified_tax_carrying_ves']['active']);
            $this->assertReconciliationFraction('1.50', $historicalSubtotal['verified_tax_carrying_ves']['reversed']);
            $this->assertSame([], $historicalSubtotal['verified_tax_carrying_ves']['unverified_refund_identities']);
            $this->assertSame([], $adjustmentOnlyCut[$adjustmentIdentity]['metrics']);

        } finally {
            $schema->drop('document_note_adjustments');
        }
    }

    public static function igtfReceiptModes(): array
    {
        return ['initial with change' => [true], 'subsequent debit note' => [false], 'change posted next day' => [true, true]];
    }
    private function assertSealedIgtfComparison(array $fixture, string $sourceCompany): void
    {
        $stream = app(\Modules\Accounting\Services\NativeChangeStream::class);
        $publication = app(\Modules\Accounting\Services\NativeIgtfPublicationBoundary::class);
        $reconciliation = app(\Modules\Accounting\Services\ReconciliationService::class);
        $epoch = $stream->activate(true)['epoch'];
        $before = $publication->seal($epoch, null);
        $tax = DB::table('document_taxes')->where('id', $fixture['tax']);
        $tax->update(['amount' => '1.75']);
        $tail = $stream->publish(100, $epoch);
        $different = $publication->seal($epoch, ['sequence' => $tail['sequence'], 'hash' => $tail['stream_hash']]);
        $tax->update(['amount' => '1.50']);

        foreach (['matched' => $before, 'different' => $different] as $status => $seal) {
            $result = $reconciliation->capture(['from' => $fixture['date'], 'to' => $seal['observed_date'],
                'source_company_id' => $sourceCompany, 'fiscal_boundary_hash' => $seal['receipt_hash']],
                $this->admin->id, 'igtf-sealed-' . Str::uuid());
            $run = $reconciliation->show($result['run_id']);
            $this->assertSame(1, $run['manifest']['fiscal_boundary']['igtf_comparison'][$status],
                json_encode(array_column($run['records'], 'sealed_igtf_comparison', 'identity'), JSON_THROW_ON_ERROR));
            $byIdentity = array_column($run['records'], null, 'identity');
            $record = $byIdentity['igtf-receipt:' . $fixture['receipt']];
            $this->assertArrayNotHasKey('fiscal_cut_operand', $record);
            $comparison = $record['sealed_igtf_comparison'];
            $this->assertSame($status, $comparison['status']);
            $this->assertSame($status === 'matched' ? '1.5' : '1.75', $comparison['amounts']['amount']['sealed']);
            $this->assertSame('1.5', $comparison['amounts']['amount']['posted']);
            $this->assertSame('1.5', $comparison['amounts']['amount_ves']['sealed']);
            $this->assertSame($status === 'different', in_array('igtf_sealed_amounts_differ', $record['issues'], true));
        }

        $native = DB::table('documents')->where('id', $fixture['id']);
        $external = $native->value('external_id');
        $native->update(['external_id' => (string) Str::uuid()]);
        $result = $reconciliation->capture(['from' => $fixture['date'], 'to' => $before['observed_date'],
            'source_company_id' => $sourceCompany, 'fiscal_boundary_hash' => $before['receipt_hash']],
            $this->admin->id, 'igtf-sealed-other-generation-' . Str::uuid());
        $run = $reconciliation->show($result['run_id']);
        $this->assertSame(1, $run['manifest']['fiscal_boundary']['igtf_comparison']['unverified']);
        $byIdentity = array_column($run['records'], null, 'identity');
        $record = $byIdentity['igtf-receipt:' . $fixture['receipt']];
        $this->assertArrayNotHasKey('amounts', $record['sealed_igtf_comparison']);
        $this->assertContains('igtf_sealed_amounts_unverified', $record['issues']);
        $native->update(['external_id' => $external]);
    }

}
