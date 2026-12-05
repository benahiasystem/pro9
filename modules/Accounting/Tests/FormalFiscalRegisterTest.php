<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Services\FormalFiscalRegister;
use PHPUnit\Framework\TestCase;

final class FormalFiscalRegisterTest extends TestCase
{
    public function test_monthly_sales_keeps_numeric_order_signed_notes_and_unverified_ranges(): void
    {
        $records = [
            $this->row('a', '2026-11-02', 'FV-0010', 'sale_invoice', '1.005'),
            $this->row('b', '2026-11-02', 'FV-0009', 'sale_invoice', '1.005'),
            $this->row('c', '2026-11-02', 'NC-0001', 'sale_credit_note', '-0.005'),
            $this->row('d', '2026-11-03', 'FV-0012', 'sale_invoice', '5'),
            $this->row('e', '2026-11-03', 'FV-0014', 'sale_invoice', '7'),
            $this->row('f', '2026-12-03', 'FV-0020', 'sale_invoice', '9'),
        ];
        $months = (new FormalFiscalRegister())->months($records, 'sales', '2026-11-01', '2026-12-03');
        self::assertTrue($months[0]['full_month_requested']);
        self::assertFalse($months[1]['full_month_requested']);
        self::assertSame('FV-0009', $months[0]['rows'][0]['first_invoice']);
        self::assertSame('FV-0010', $months[0]['rows'][0]['last_invoice']);
        self::assertSame('2.01', $months[0]['rows'][0]['total_ves']);
        self::assertSame(['a', 'b', 'c'], $months[0]['rows'][0]['record_ids']);
        self::assertNull($months[0]['rows'][1]['first_invoice']);
        self::assertContains('invoice_sequence_unverified', $months[0]['rows'][1]['issues']);
    }

    public function test_monthly_purchases_uses_historical_supplier_and_supported_tax(): void
    {
        $row = $this->row('a', '2026-11-02', 'CP-1', 'purchase_invoice', '116');
        $row['issue_date'] = '2026-10-31';
        $month = (new FormalFiscalRegister())->months([$row], 'purchases', '2026-11-01', '2026-11-30')[0];
        self::assertSame('2026-11', $month['month']);
        self::assertSame('2026-10-31', $month['rows'][0]['issue_date']);
        self::assertSame($row['party'], $month['rows'][0]['supplier']);
        self::assertSame('16.00', $month['rows'][0]['vat_supported_ves']);
    }

    private function row(string $id, string $date, string $number, string $kind, string $total): array
    {
        return ['id' => $id, 'fiscal_date' => $date, 'issue_date' => $date, 'number' => $number, 'kind' => $kind,
            'party' => ['name' => 'Proveedor ficticio', 'tax_id' => 'J-00000000-0'],
            'amounts_ves_exact' => ['total' => $total], 'amounts_ves' => ['total' => $total, 'vat' => '16.00'],
            'status' => 'validated'];
    }
}
