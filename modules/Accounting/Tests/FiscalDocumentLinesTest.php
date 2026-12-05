<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Services\FiscalDocumentLines as Invoice;
use PHPUnit\Framework\TestCase;

final class FiscalDocumentLinesTest extends TestCase
{
    public function test_purchase_cost_includes_vat_and_flags_an_incorrect_posted_line(): void
    {
        $row = ['kind' => 'purchase_invoice', 'number' => 'CP-PRUEBA', 'rule_snapshot' => [],
            'amounts_ves_exact' => ['base' => '100', 'vat' => '16', 'other_taxes' => '0.01', 'total' => '116']];
        $lines = [
            $this->line(Invoice::PAYABLE, '0', '116'),
            $this->line(Invoice::PURCHASE_COST, '116', '0'),
            $this->line(Invoice::OTHER, '0.01', '0'),
            $this->line(Invoice::ROUNDING, '0', '0.01'),
        ];
        $service = new Invoice();
        $result = $service->compare($row, $lines);
        self::assertSame('matched', $result['status']);
        self::assertTrue($result['purchase_vat_in_cost']);
        self::assertSame('116', $result['fields']['base']['expected_ves']);
        self::assertSame('0', $result['fields']['vat']['posted_ves']);
        $lines[1]->debit = '115.99';
        $wrong = $service->compare($row, $lines);
        self::assertSame('amounts_require_review', $wrong['status']);
        self::assertSame('115.99', $wrong['fields']['base']['posted_ves']);
        self::assertFalse($wrong['fields']['base']['matches']);
    }

    private function line(string $description, string $debit, string $credit): object
    {
        return (object) ['description' => $description, 'debit' => $debit, 'credit' => $credit,
            'document_reference' => 'CP-PRUEBA'];
    }
}
