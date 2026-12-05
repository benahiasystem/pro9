<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Services\OrdinaryFiscalRegister;
use PHPUnit\Framework\TestCase;

final class OrdinaryFiscalRegisterTest extends TestCase
{
    public function test_monthly_breakdown_uses_frozen_rates_signs_and_conversion(): void
    {
        $rows = [
            $this->row('invoice', 'sale_invoice', '250', '32', [
                $this->component('16.000', '100', '16'),
                $this->component('0', '10', '0'),
            ]),
            $this->row('credit', 'sale_credit_note', '-50', '-8', [$this->component('16', '25', '4')]),
            $this->row('legacy', 'sale_invoice', '40', '6.40', []),
        ];
        $result = (new OrdinaryFiscalRegister())->months($rows, '2026-11-01', '2026-11-30')[0];
        self::assertTrue($result['full_month_requested']);
        self::assertSame([
            ['rate_percent' => '0', 'base_ves' => '20.00', 'vat_ves' => '0.00'],
            ['rate_percent' => '16', 'base_ves' => '150.00', 'vat_ves' => '24.00'],
        ], $result['rates']);
        self::assertSame('70.00', $result['unclassified_base_ves']);
        self::assertSame('6.40', $result['unclassified_vat_ves']);
        self::assertSame(['invoice', 'legacy'], array_column($result['records_requiring_review'], 'record_id'));
        self::assertSame('0.00', $result['rounding_vat_ves']);
    }

    public function test_source_changes_and_inconsistent_rules_do_not_classify_amounts(): void
    {
        $wrong = $this->component('16', '50', '8');
        $wrong['component']['rule_id'] = 'different';
        $result = (new OrdinaryFiscalRegister())->months([
            $this->row('invalid', 'purchase_invoice', '100', '16', [$wrong]),
            [...$this->row('stale', 'purchase_invoice', '100', '16', [$this->component('16', '50', '8')]), 'status' => 'source_changed'],
        ], '2026-11-10', '2026-11-30')[0];
        self::assertFalse($result['full_month_requested']);
        self::assertSame([], $result['rates']);
        self::assertSame('200.00', $result['unclassified_base_ves']);
        self::assertSame([['vat_breakdown_unverified'], ['source_requires_review']], array_column($result['records_requiring_review'], 'issues'));
    }

    public function test_explicit_non_taxed_amounts_are_separate_from_zero_rate_and_unclassified_base(): void
    {
        $invoice = $this->row('invoice', 'sale_invoice', '200', '16', [
            $this->component('16', '50', '8'), $this->component('0', '5', '0'),
        ]);
        $invoice['rule_snapshot']['non_taxed_vat'] = [
            ['treatment' => 'exempt', 'base' => '20', 'source_reference' => 'Documento ficticio de exención'],
            ['treatment' => 'exonerated', 'base' => '10', 'source_reference' => 'Documento ficticio de exoneración'],
        ];
        $credit = $this->row('credit', 'sale_credit_note', '-10', '0', []);
        $credit['rule_snapshot']['non_taxed_vat'] = [
            ['treatment' => 'exempt', 'base' => '5', 'source_reference' => 'Nota ficticia de exención'],
        ];
        $month = (new OrdinaryFiscalRegister())->months([$invoice, $credit], '2026-11-01', '2026-11-30')[0];
        self::assertSame('0', $month['rates'][0]['rate_percent']);
        self::assertSame([['treatment' => 'exempt', 'base_ves' => '30.00'],
            ['treatment' => 'exonerated', 'base_ves' => '20.00']], $month['non_taxed_treatments']);
        self::assertSame('30.00', $month['unclassified_base_ves']);
        self::assertSame('0.00', $month['rounding_base_ves']);
    }

    private function row(string $id, string $kind, string $base, string $vat, array $rules): array
    {
        return ['id' => $id, 'kind' => $kind, 'status' => 'validated', 'fiscal_date' => '2026-11-10',
            'amounts_ves_exact' => ['base' => $base, 'vat' => $vat],
            'rule_snapshot' => ['rate' => ['value' => '2'], 'rules' => $rules]];
    }

    private function component(string $rate, string $base, string $amount): array
    {
        return ['rule' => ['id' => 'rule', 'tax' => 'IVA', 'rate_percent' => $rate],
            'component' => ['tax' => 'IVA', 'rule_id' => 'rule', 'base' => $base, 'amount' => $amount]];
    }
}
