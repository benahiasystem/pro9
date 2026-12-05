<?php

namespace Modules\Accounting\Tests;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\VatAnnexCsv;
use PHPUnit\Framework\TestCase;

final class VatAnnexCsvTest extends TestCase
{
    private function evidence(): array
    {
        return [
            'manifest' => ['company' => ['name' => '=Empresa ficticia', 'tax_id' => 'J000000001'],
                'filters' => ['from' => '2026-12-01', 'to' => '2026-12-31']],
            'run' => (object) ['id' => 'cut', 'manifest_hash' => 'historical-hash'],
        ];
    }

    public function test_csv_keeps_signed_amounts_and_neutralizes_spreadsheet_text(): void
    {
        $evidence = $this->evidence();
        $evidence['manifest']['vat_annex'] = ['currency' => 'VES', 'groups' => [[
            'source_kind' => 'sales',
            'profile' => 'ordinary',
            'months' => [[
                'month' => '2026-12',
                'rates' => [['rate_percent' => '16', 'base_ves' => '-100.00', 'vat_ves' => '-16.00']],
                'non_taxed_treatments' => [['treatment' => 'exempt', 'base_ves' => '50.00']],
                'unclassified_base_ves' => '0.00', 'unclassified_vat_ves' => '0.00',
                'rounding_base_ves' => '0.01', 'rounding_vat_ves' => '-0.01',
                'records_requiring_review' => [['record_id' => 'record']],
            ]],
        ]]];
        $csv = (new VatAnnexCsv())->write($evidence);
        $lines = array_map(fn($line) => str_getcsv($line, ';', '"', ''), explode("\n", trim($csv)));
        self::assertCount(5, $lines);
        self::assertSame("'=Empresa ficticia", $lines[1][0]);
        self::assertSame('historical-hash', $lines[1][5]);
        self::assertSame(['Alícuota', '16', '-100.00', '-16.00', ''], array_slice($lines[1], 10));
        self::assertSame(['exempt', '', '50.00', '', ''], array_slice($lines[2], 10));
        self::assertSame(['Sin clasificar', '', '0.00', '0.00', '1'], array_slice($lines[3], 10));
        self::assertSame(['Redondeo', '', '0.01', '-0.01', ''], array_slice($lines[4], 10));
    }

    public function test_empty_annex_has_cut_identity_and_old_cut_reports_unavailability(): void
    {
        $evidence = $this->evidence();
        $old = $evidence;
        $evidence['manifest']['vat_annex'] = ['currency' => 'VES', 'groups' => []];
        $writer = new VatAnnexCsv();
        $csv = $writer->write($evidence);
        self::assertStringContainsString('historical-hash', $csv);
        self::assertStringContainsString('Sin eventos fiscales', $csv);
        try {
            $writer->write($old);
            self::fail('Un corte anterior no contiene el anexo.');
        } catch (ApiProblem $exception) {
            self::assertSame('VAT_ANNEX_UNAVAILABLE', $exception->errorCode);
        }
    }
}
