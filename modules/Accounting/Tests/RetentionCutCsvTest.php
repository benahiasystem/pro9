<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Services\RetentionCutCsv;
use PHPUnit\Framework\TestCase;

final class RetentionCutCsvTest extends TestCase
{
    public function test_export_keeps_accounting_and_native_vouchers_separate(): void
    {
        $voucher = ['number' => '=123', 'event_date' => '2026-12-01', 'currency' => 'VES',
            'exact' => ['base' => D::fraction('100.1'), 'percentage' => D::fraction('3'), 'amount' => D::fraction('3.003')]];
        $csv = (new RetentionCutCsv())->write([
            'manifest' => ['company' => ['name' => 'Empresa ficticia', 'tax_id' => 'J000000001'],
                'filters' => ['from' => '2026-12-01', 'to' => '2026-12-31']],
            'run' => (object) ['id' => 'cut', 'manifest_hash' => 'manifest-hash'],
            'records' => [
                ['kind' => 'source_retention', 'tax' => 'ISLR', 'document' => ['number' => 'FC-23'],
                    'current' => ['status' => 'reversed', 'voucher' => $voucher, 'reversed_at' => '2026-12-07 11:35:21',
                        'reversed_applied_original' => D::fraction('3.003')],
                    'received' => [['direction' => 'received', 'state' => 'reversed', 'observed_state' => 'reversed', 'voucher' => $voucher,
                        'reversal_date' => '2026-12-08', 'applied_original' => D::fraction('3.003'),
                        'entry_reference' => 'CG-1', 'reversal_entry_id' => 'reversal', 'party' => ['tax_id' => 'J000000002']]],
                    'sealed_retention_state' => ['integrity' => 'verified', 'state' => 'applied',
                        'application' => ['currency' => 'VES', 'amount' => ['n' => '1', 'd' => '3'],
                            'book_at_interval_end' => ['currency' => 'VES', 'amount' => null]]],
                    'sealed_retention_voucher' => ['status' => 'observed', 'voucher_number' => '+FICTICIO',
                        'voucher_date' => '2026-12-01', 'currency' => 'USD', 'percentage' => D::fraction('75'),
                        'amounts' => ['base' => D::fraction('10'), 'taxable_base' => null, 'amount' => D::fraction('3.003')],
                        'book' => ['currency' => 'VES', 'percentage' => D::fraction('74.99'), 'amounts' => ['base' => D::fraction('50'), 'amount' => D::fraction('15')]]],
                    'issues' => ['retention_book_effect_differs'], 'task_id' => 'task-1', 'evidence_hash' => 'hash-1'],
                ['kind' => 'source_retention', 'tax' => 'IVA', 'document' => ['number' => 'FC-42'],
                    'current' => null, 'received' => [['direction' => 'issued', 'state' => 'applied', 'voucher' => $voucher]],
                    'issues' => ['retention_native_evidence_missing'], 'evidence_hash' => 'hash-2'],
                ['kind' => 'source_retention', 'tax' => 'IVA', 'document' => ['number' => 'FC-43'],
                    'current' => null, 'received' => [['direction' => 'received', 'state' => 'applied', 'voucher' => $voucher]],
                    'sealed_retention_state' => ['application' => [
                        'book_at_interval_end' => ['currency' => 'VES', 'amount' => D::fraction(0)]]],
                    'sealed_retention_voucher' => ['status' => 'observed', 'voucher_number' => 'SELLADO-43',
                        'voucher_date' => '2026-12-01', 'currency' => 'VES', 'amounts' => ['amount' => D::fraction('120')]],
                    'issues' => ['retention_source_removed_after_seal'], 'evidence_hash' => 'hash-3'],
                ['kind' => 'source_payment'],
            ],
        ]);
        $lines = array_map(fn($line) => str_getcsv($line, ';', '"', ''), explode("\n", trim($csv)));
        self::assertCount(6, $lines);
        self::assertSame(['SAB', 'Contabilidad', 'Contabilidad', 'SAB', 'Contabilidad'], array_column(array_slice($lines, 1), 0));
        self::assertSame(['Recibida', 'Recibida', 'Emitida', 'Recibida', 'Recibida'], array_column(array_slice($lines, 1), 2));
        self::assertSame("'=123", $lines[1][3]);
        self::assertSame(['100.1', '3', '3.003'], array_slice($lines[1], 10, 3));
        self::assertSame('reversal', $lines[2][18]);
        self::assertSame('2026-12-07', $lines[1][19]);
        self::assertSame('2026-12-08', $lines[2][19]);
        self::assertSame('3.003', $lines[1][29]);
        self::assertSame('3.003', $lines[2][29]);
        self::assertSame(['applied', '1/3', 'VES', '', ''], array_slice($lines[1], 30, 5));
        self::assertSame(['', '', '', '', 'VES'], array_slice($lines[2], 30, 5));
        self::assertSame(['manifest-hash', 'hash-2', ''], array_slice($lines[3], 27, 3));
        self::assertSame(["'+FICTICIO", '2026-12-01', 'USD', '10', '', '3.003', '75'], array_slice($lines[1], 35));
        self::assertSame(['', '', 'VES', '50', '', '15', '74.99'], array_slice($lines[2], 35));
        self::assertSame(['', '', '', '', '', 'unavailable'], array_slice($lines[4], 10, 6));
        self::assertSame('retention_source_removed_after_seal', $lines[4][20]);
        self::assertSame(['SELLADO-43', '2026-12-01', 'VES', '', '', '120', ''], array_slice($lines[4], 35));
        self::assertSame(['0', 'VES'], array_slice($lines[5], 33, 2));
        foreach ($lines as $line) { self::assertCount(42, $line); }
    }
}
