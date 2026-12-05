<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Services\FiscalRegisterCsv;
use PHPUnit\Framework\TestCase;

final class FiscalRegisterCsvTest extends TestCase
{
    public function test_csv_keeps_columns_signed_amounts_and_untrusted_text_separate(): void
    {
        $token = str_repeat('a', 64);
        $register = ['company' => ['name' => 'Empresa ficticia', 'tax_id' => 'J-00000000-0'],
            'from' => '2026-11-01', 'to' => '2026-11-30', 'side' => 'sales',
            'format_version' => FiscalRegisterCsv::FORMAT_VERSION, 'review_token' => $token, 'sections' => [[
                'profile' => 'formal', 'rows' => [['fiscal_date' => '2026-11-03', 'issue_date' => '2026-11-03',
                    'number' => '=9+1', 'control_number' => null, 'party' => [], 'status' => 'validated',
                    'amounts_ves' => ['base' => '-100.00', 'vat' => '0.00', 'other_taxes' => '0.00', 'total' => '-100.00'],
                    'ledger' => ['status' => 'requires_review', 'entries' => [
                        ['reference' => '=SUM(A1)', 'accounting_date' => '2026-11-03',
                            'amount_comparison' => ['purchase_vat_in_cost' => false, 'unidentified_lines' => 1, 'fields' => [
                                'base' => ['expected_ves' => '-100.00', 'posted_ves' => '-95.00', 'matches' => false],
                                'vat' => ['expected_ves' => '0.00', 'posted_ves' => null, 'matches' => false],
                            ]],
                            'reversals' => [['reference' => 'CG-2', 'accounting_date' => '2026-11-04', 'lines_match' => false]]],
                        ['reference' => 'CG-3', 'accounting_date' => '2026-11-04', 'amount_comparison' => null, 'reversals' => []],
                    ]]]],
                'formal_months' => [['month' => '2026-11', 'rows' => [['date' => '2026-11-03',
                    'first_invoice' => null, 'last_invoice' => null, 'total_ves' => '-100.00', 'issues' => ['invoice_sequence_unverified']]]]],
            ]]];
        $file = fopen('php://temp', 'w+b');
        fwrite($file, (new FiscalRegisterCsv())->write($register));
        rewind($file);
        $header = fgetcsv($file, 0, ';', '"', '');
        $document = fgetcsv($file, 0, ';', '"', '');
        $comparison = [];
        for ($i = 0; $i < 5; $i++) { $comparison[] = fgetcsv($file, 0, ';', '"', ''); }
        $summary = fgetcsv($file, 0, ';', '"', '');
        $footer = fgetcsv($file, 0, ';', '"', '');
        fclose($file);
        foreach ([$document, ...$comparison, $summary, $footer] as $row) {
            self::assertCount(count($header), $row);
            self::assertSame($token, $row[23]);
        }
        self::assertSame("'=9+1", $document[5]);
        self::assertSame('-100.00', $document[15]);
        self::assertSame('invoice_sequence_unverified', $summary[16]);
        self::assertSame(['Base', '-100.00', '-95.00', 'Por revisar', "'=SUM(A1)", '2026-11-03'], array_slice($comparison[0], 24));
        self::assertSame(['IVA', '0.00', '', 'Importe contable sin verificar'], array_slice($comparison[1], 24, 4));
        self::assertSame('Renglones sin identificar: 1', $comparison[2][27]);
        self::assertSame('Cotejo de reverso', $comparison[3][0]);
        self::assertSame(['Renglones por revisar', 'CG-2', '2026-11-04'], array_slice($comparison[3], 27));
        self::assertSame('Importes sin verificar', $comparison[4][27]);
    }
}
