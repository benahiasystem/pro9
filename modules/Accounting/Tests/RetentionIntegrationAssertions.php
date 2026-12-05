<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, Retention, SettlementAllocation};
use Modules\Accounting\Services\{DocumentService, EntryService, NativeRetentionSource, RetentionAccounting, TaxConfigurationService};
use Modules\Accounting\Support\TenantDB as DB;

trait RetentionIntegrationAssertions
{
    /** @dataProvider accountingRetentionTypes */
    public function test_retention_forecast_actual_and_reversal_keep_distinct_effects(string $kind, string $direction): void
    {
        $config = $this->invoiceConfiguration();
        $date = $config['input']['issue_date'];
        $received = $direction === 'received';
        $documents = app(DocumentService::class);
        $invoice = $documents->create([...$config['input'], 'kind' => $received ? 'sale_invoice' : 'purchase_invoice'], $this->admin->id);
        $invoice = $documents->validate($invoice->id, $invoice->version, [], $this->admin->id);
        $accounts = $this->invoiceAccounts();
        if (!$received) {
            $chart = Account::get()->keyBy('code');
            $accounts = ['counterparty' => $chart['2.1.01']->id, 'base' => $chart['5.1']->id, 'vat' => $chart['1.1.04']->id, 'rounding' => $chart['6.4']->id];
        }
        $entry = $this->postPrepared($documents->propose($invoice->id, $invoice->version, $date, $accounts, $this->admin->id), 'retention-invoice');
        $invoice->refresh();
        $configuration = app(TaxConfigurationService::class);
        $iva = $kind === 'IVA';
        $rule = $configuration->createRule(['code' => 'RET-FICTICIA', 'name' => 'Retención de prueba aislada', 'tax' => $iva ? 'IVA_RETENTION' : 'ISLR',
            'scenario' => 'retention_' . $direction, 'rate_percent' => $iva ? '75' : '10',
            'effective_from' => $date, 'source_reference' => 'Caso ficticio para comprobar el asiento.'], $this->admin->id);
        $rule = $configuration->approveRule($rule->id, $rule->version, $this->admin->id);
        $input = ['invoice_id' => $invoice->id, 'kind' => $kind, 'currency' => 'VES', 'accounting_date' => $date, 'event_date' => $date,
            'exchange_rate' => '1', 'base_amount' => $iva ? '160' : '100', 'rate_percent' => $iva ? '75' : '10',
            'amount' => $iva ? '120' : '8', 'subtrahend' => $iva ? '0' : '2', 'concept' => $iva ? null : '032',
            'rule_id' => $rule->id, 'authority_reference' => 'Facultad de retención acreditada en la prueba aislada.',
            'evidence_reference' => 'Comprobante ficticio conservado en esta prueba.'];
        $service = app(RetentionAccounting::class);
        $item = OpenItem::where('source_document_id', $invoice->id)->firstOrFail();
        $otherDirection = $configuration->createRule(['code' => 'RET-SENTIDO-INVERSO', 'name' => 'Regla ficticia del otro sentido',
            'tax' => $rule->tax, 'scenario' => $received ? 'retention_issued' : 'retention_received',
            'rate_percent' => $rule->rate_percent, 'effective_from' => $date,
            'source_reference' => 'Caso ficticio para comprobar el alcance de la regla.'], $this->admin->id);
        $otherDirection = $configuration->approveRule($otherDirection->id, $otherDirection->version, $this->admin->id);
        try {
            $service->prepare([...$input, 'stage' => 'planned', 'rule_id' => $otherDirection->id], $this->admin->id);
            $this->fail('La regla del otro sentido no corresponde a la factura.');
        } catch (ApiProblem $error) {
            $this->assertSame('RETENTION_RULE_MISMATCH', $error->errorCode);
        }
        $forecast = $service->prepare([...$input, 'stage' => 'planned'], $this->admin->id);
        $this->assertSame('planned', $forecast->status);
        $this->assertNull($forecast->journal_entry_id);
        $this->assertSame('1160.000000000000', $item->fresh()->remaining_original);
        $actual = [...$input, 'stage' => 'effective', 'number' => str_replace('-', '', substr($date, 0, 7)) . '00000001'];
        $record = $service->prepare($actual, $this->admin->id);
        $this->assertSame('effective', $record->status);
        $this->assertSame($record->id, $service->prepare($actual, $this->admin->id)->id);
        $posted = $this->postPrepared(JournalEntry::findOrFail($record->journal_entry_id), 'retention-post');
        $this->assertSame($iva ? '1040.000000000000' : '1152.000000000000', $item->fresh()->remaining_original);
        $this->assertSame('applied', $record->fresh()->status);
        $this->assertSame('superseded', $forecast->fresh()->status);
        $capture = fn() => DB::readSnapshot(fn() =>
            app(\Modules\Accounting\Services\NativeRetentionReconciliation::class)->capture($date, $date, '1', []));
        $records = $capture();
        $this->assertCount(1, $records);
        $voucher = $records[0];
        $this->assertTrue($voucher['book_only']);
        $this->assertSame($received ? 'sales' : 'purchases', $voucher['source_kind']);
        $this->assertSame($direction, $voucher['received'][0]['direction']);
        $this->assertSame('applied', $voucher['received'][0]['state']);
        $this->assertSame($posted->id, $voucher['received'][0]['entry_id']);
        $this->assertSame(['retention_native_evidence_missing'], $voucher['issues']);
        $this->assertSame('accounting', $voucher['metrics'][0]['side']);
        $aux = ($iva ? 'vat' : 'islr') . '_withheld_' . ($received ? 'receivable' : 'payable');
        $taxAccount = Account::where('auxiliary', $aux)->firstOrFail();
        $this->assertSame($iva ? '120.00000000' : '8.00000000', $posted->lines()->where('account_id', $taxAccount->id)->firstOrFail()->{$received ? 'debit' : 'credit'});
        $this->assertFalse(JournalEntry::forSabPaymentReconciliation()->whereKey($posted->id)->exists());
        $entries = app(EntryService::class);
        try {
            $entries->prepareReversal($entry->id, $date, 'La retención debe reversarse primero en este caso ficticio.', $this->admin->id);
            $this->fail('La retención conserva un efecto dependiente.');
        } catch (ApiProblem $error) {
            $this->assertSame('INVOICE_HAS_APPLIED_RETENTIONS', $error->errorCode);
        }
        $nextDay = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        \Illuminate\Support\Facades\Date::setTestNow($nextDay . ' 12:00:00');
        try {
            $reverse = $entries->prepareReversal($posted->id, $nextDay, 'Reverso ficticio documentado.', $this->admin->id);
            $reverse = $this->postPrepared($reverse, 'retention-reverse');
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }
        $this->assertSame('reversed', $record->fresh()->status);
        $this->assertSame('planned', $forecast->fresh()->status);
        $this->assertSame('1160.000000000000', $item->fresh()->remaining_original);
        $this->assertSame($reverse->id, SettlementAllocation::where('journal_entry_id', $posted->id)->value('reversal_entry_id'));
        $historical = $capture();
        $this->assertCount(1, $historical);
        $this->assertSame('applied', $historical[0]['received'][0]['state']);
        $this->assertSame('reversed', $historical[0]['received'][0]['observed_state']);
        $this->assertSame('applied', $historical[0]['metrics'][0]['state']);
        $records = DB::readSnapshot(fn() =>
            app(\Modules\Accounting\Services\NativeRetentionReconciliation::class)->capture($date, $nextDay, '1', []));
        $this->assertCount(1, $records);
        $this->assertSame('reversed', $records[0]['received'][0]['state']);
        $this->assertSame($reverse->id, $records[0]['received'][0]['reversal_entry_id']);
    }

    public static function accountingRetentionTypes(): array
    {
        return [
            ['IVA', 'received'], ['ISLR', 'received'], ['IVA', 'issued'], ['ISLR', 'issued'],
        ];
    }

    public static function nativeRetentionPostingDates(): array
    {
        return ['same day' => [false], 'after the voucher cut' => [true]];
    }

    /** @dataProvider nativeRetentionPostingDates */
    public function test_retention_native_snapshot_is_checked_again_before_posting(bool $laterPosting): void
    {
        $fixture = $this->nativeSourceFixture((string) \Illuminate\Support\Str::uuid());
        $documents = app(DocumentService::class);
        $invoice = $fixture['document'];
        $date = $invoice->issue_date->format('Y-m-d');
        $invoice = $documents->validate($invoice->id, $invoice->version, ['source_confirmed' => true,
            'tax_components' => $fixture['config']['input']['tax_components']], $this->admin->id);
        $this->postPrepared($documents->propose($invoice->id, $invoice->version, $date, $this->invoiceAccounts(), $this->admin->id), 'retention-native-invoice');
        $id = DB::table('document_received_retentions')->insertGetId(['document_id' => $fixture['id'], 'tax_kind' => 'IVA',
            'application_status' => 'applied', 'voucher_number' => str_replace('-', '', substr($date, 0, 7)) . '00000002',
            'voucher_date' => $date, 'agent_number' => $fixture['config']['party']->tax_id, 'base' => '160',
            'percentage' => '75', 'amount' => '120', 'currency_type_id' => 'VES', 'exchange_rate' => '1',
            'applied_amount' => '120', 'subtrahend' => '0', 'taxable_base' => '1000', 'attachment' => 'private/source',
            'calculation_snapshot' => json_encode(D::snapshot(['base' => '160', 'percentage' => '75', 'amount' => '120', 'applied_amount' => '120']))]);
        $source = app(NativeRetentionSource::class);
        $this->assertSame((string) $id, $source->candidates($invoice->fresh())[0]['id']);
        $capture = app(\Modules\Accounting\Services\NativeRetentionReconciliation::class);
        $sourceCompany = (string) $invoice->source_company_id;
        $rows = $capture->capture($date, $date, $sourceCompany, []);
        $this->assertCount(1, $rows);
        $this->assertSame($invoice->id, $rows[0]['document']['source_document_id']);
        $this->assertSame(['retention_book_effect_missing'], $rows[0]['issues']);
        $this->assertSame(D::fraction('120'), $rows[0]['metrics'][0]['amounts']['retained']);
        $this->assertSame([], app(\Modules\Accounting\Domain\CompanyContext::class)->run(
            $this->b, fn() => $capture->capture($date, $date, $sourceCompany, [])
        ));
        $service = app(RetentionAccounting::class);
        $postingDate = $laterPosting ? (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d') : $date;
        $input = ['invoice_id' => $invoice->id, 'native_id' => (string) $id, 'stage' => 'effective', 'accounting_date' => $postingDate,
            'evidence_reference' => 'Comprobante ficticio registrado en SAB.'];
        $clock = \Illuminate\Support\Facades\Date::getTestNow();
        if ($laterPosting) {
            \Illuminate\Support\Facades\Date::setTestNow(\Illuminate\Support\Carbon::parse($postingDate . ' 12:00:00', 'America/Caracas'));
        }
        try {
            $record = $service->prepare($input, $this->admin->id);
            $this->assertStringNotContainsString('private/source', json_encode($service->resource($record)));
            $pending = $capture->capture($date, $date, $sourceCompany, array_column($rows, null, 'identity'));
            $this->assertCount(1, $pending);
            $this->assertSame('pending', $pending[0]['received'][0]['state']);
            $this->assertSame(['retention_book_effect_differs'], $pending[0]['issues']);
            $this->assertSame(['source'], array_column($pending[0]['metrics'], 'side'));
            $entries = app(EntryService::class);
            $entry = JournalEntry::findOrFail($record->journal_entry_id);
            $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'submit');
            $entry = $entries->transition($entry->id, $entry->version, $this->admin->id, 'approve', 'Autocontrol documentado del comprobante ficticio.');
            DB::table('document_received_retentions')->where('id', $id)->update(['attachment' => 'private/other-source']);
            try {
                $entries->post($entry->id, $entry->version, $this->admin->id, 'retention-native-new-evidence');
                $this->fail('El soporte del comprobante cambió después de la aprobación.');
            } catch (ApiProblem $error) {
                $this->assertSame('RETENTION_NATIVE_CHANGED', $error->errorCode);
            }
            DB::table('document_received_retentions')->where('id', $id)->update(['application_status' => 'reversed', 'applied_amount' => 0, 'reversed_at' => now()]);
            try {
                $entries->post($entry->id, $entry->version, $this->admin->id, 'retention-native-reject');
                $this->fail('La revisión anterior no acredita una retención reversada en SAB.');
            } catch (ApiProblem $error) {
                $this->assertSame('RETENTION_NATIVE_NOT_APPLIED', $error->errorCode);
            }
            $this->assertSame('effective', Retention::findOrFail($record->id)->status);
            $this->assertSame('1160.000000000000', OpenItem::where('source_document_id', $invoice->id)->firstOrFail()->remaining_original);
            DB::table('document_received_retentions')->where('id', $id)->update([
                'attachment' => 'private/source', 'application_status' => 'applied', 'applied_amount' => '120', 'reversed_at' => null,
            ]);
            $entries->post($entry->id, $entry->version, $this->admin->id, 'retention-native-post');
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow($clock);
        }
        $posted = $capture->capture($date, $date, $sourceCompany, array_column($pending, null, 'identity'));
        $this->assertCount(1, $posted);
        if ($laterPosting) {
            $this->assertSame('applied', $posted[0]['received'][0]['observed_state']);
            $this->assertSame('pending', $posted[0]['received'][0]['state']);
            $this->assertNull($posted[0]['received'][0]['applied_original']);
            $this->assertSame(['retention_book_application_after_cut'], $posted[0]['issues']);
            $this->assertSame(['source'], array_column($posted[0]['metrics'], 'side'));
            $extended = $capture->capture($date, $postingDate, $sourceCompany, []);
            $this->assertSame([], $extended[0]['issues']);
            $this->assertSame(D::fraction('120'), $extended[0]['received'][0]['applied_original']);
            return;
        }
        $this->assertSame([], $posted[0]['issues']);
        $this->assertSame('applied', $posted[0]['received'][0]['state']);
        $this->assertSame(D::fraction('120'), $posted[0]['received'][0]['applied_original']);
        $this->assertSame(['source', 'accounting'], array_column($posted[0]['metrics'], 'side'));
        DB::table('document_received_retentions')->where('id', $id)->update(['agent_number' => 'No verificable']);
        $unverified = $capture->capture($date, $date, $sourceCompany, []);
        $this->assertContains('retention_source_unverifiable', $unverified[0]['issues']);
        $groups = app(\Modules\Accounting\Services\ReconciliationTotals::class)->summarize($unverified);
        $unknown = collect($groups)->firstWhere('state', 'unverifiable')['sides']['source']['amounts']['retained'];
        $this->assertSame(1, $unknown['unknown_count']);
        $this->assertNull($unknown['total']);

        $sourceDay = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $bookDay = (new \DateTimeImmutable($date))->modify('+2 days')->format('Y-m-d');
        $nativeRow = DB::table('document_received_retentions')->where('id', $id);
        $nativeRow->update(['agent_number' => $fixture['config']['party']->tax_id,
            'application_status' => 'reversed', 'applied_amount' => '0', 'reversed_at' => $sourceDay . ' 23:59:59',
            'fiscal_context' => json_encode(['reversal' => ['applied_amount' => '120.000000000000']])]);
        \Illuminate\Support\Facades\Date::setTestNow($bookDay . ' 12:00:00');
        try {
            $reversal = $entries->prepareReversal($entry->id, $bookDay, 'Reverso contable ficticio al día siguiente.', $this->admin->id);
            $this->postPrepared($reversal, 'native-retention-reverse-book');
        } finally {
            \Illuminate\Support\Facades\Date::setTestNow();
        }

        $earlier = $capture->capture($date, $date, $sourceCompany, []);
        $this->assertSame('reversed', $earlier[0]['current']['status']);
        $this->assertSame('applied', $earlier[0]['received'][0]['state']);
        $this->assertSame(['retention_source_cut_state_unverified'], $earlier[0]['issues']);
        $this->assertNotContains('retention_reversals', array_column($earlier[0]['metrics'], 'scope'));

        $rows = $capture->capture($sourceDay, $bookDay, $sourceCompany, []);
        $this->assertCount(1, $rows);
        $this->assertSame(['retention_reversal_dates_differ'], $rows[0]['issues']);
        $reversals = array_column($rows[0]['metrics'], null, 'side');
        $this->assertSame($sourceDay, $reversals['source']['date']);
        $this->assertSame($bookDay, $reversals['accounting']['date']);
        foreach ($reversals as $effect) {
            $this->assertSame('retention_reversals', $effect['scope']);
            $this->assertSame('VES', $effect['currency']);
            $this->assertSame(D::fraction('-120'), $effect['amounts']['applied']);
        }

        $nativeRow->update(['fiscal_context' => json_encode(['reversal' => ['applied_amount' => '119']])]);
        $inconsistent = $capture->capture($sourceDay, $sourceDay, $sourceCompany, []);
        $this->assertContains('retention_reversal_amount_unverified', $inconsistent[0]['issues']);
        $this->assertSame(['applied' => null], $inconsistent[0]['metrics'][0]['amounts']);

        $nativeRow->update(['calculation_snapshot' => json_encode(D::snapshot(['base' => '160',
            'percentage' => '75', 'amount' => '120']))]);
        $different = $capture->capture($sourceDay, $bookDay, $sourceCompany, []);
        $this->assertContains('retention_reversal_amount_differs', $different[0]['issues']);
        $this->assertSame(['applied' => D::fraction('-119')], $different[0]['metrics'][0]['amounts']);

        $nativeRow->update(['fiscal_context' => null]);
        $unknownRows = $capture->capture($sourceDay, $sourceDay, $sourceCompany, []);
        $this->assertContains('retention_reversal_amount_unverified', $unknownRows[0]['issues']);
        $this->assertSame(['applied' => null], $unknownRows[0]['metrics'][0]['amounts']);
    }
}
