<?php

namespace Tests\Unit;

use App\Models\Tenant\Document;
use App\Support\Exact\Decimal;
use Modules\Account\Http\Controllers\SummaryReportController;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class SummaryReportExactTotalsTest extends TestCase
{
    public function test_usd_report_totals_convert_with_the_stored_historical_rate(): void
    {
        $document = new Document();
        $document->setRawAttributes([
            'currency_type_id' => 'USD',
            'total' => '2.32',
            'exchange_rate_sale' => '100.00000000',
            'calculation_snapshot' => null,
        ]);

        $method = new ReflectionMethod(SummaryReportController::class, 'convertedDocumentTotal');
        $method->setAccessible(true);
        $total = $method->invoke(new SummaryReportController(), collect([$document]), 'total');

        self::assertSame('232.00', Decimal::format($total));
    }

    public function test_totals_are_rounded_after_combining_series_and_keep_large_amounts_exact(): void
    {
        $makeDocument = static function (string $total): Document {
            $document = new Document();
            $document->setRawAttributes([
                'currency_type_id' => 'VES',
                'total' => $total,
                'total_igv' => '0',
                'total_value' => $total,
            ]);
            return $document;
        };
        $series = collect([
            (object) ['documents' => new Collection([$makeDocument('0.006'), $makeDocument('1000000.004')])],
            (object) ['documents' => new Collection([$makeDocument('0.006'), $makeDocument('1000000.004')])],
        ]);

        $method = new ReflectionMethod(SummaryReportController::class, 'getTotalsAcceptedDocuments');
        $method->setAccessible(true);
        $totals = $method->invoke(new SummaryReportController(), $series);

        self::assertSame('2,000,000.02', $totals['general_total']);
    }

    public function test_series_key_keeps_branch_and_fiscal_environment_distinct(): void
    {
        $method = new ReflectionMethod(SummaryReportController::class, 'seriesKey');
        $method->setAccessible(true);
        $controller = new SummaryReportController();

        self::assertNotSame(
            $method->invoke($controller, 1, '01', 'demo', 'F001'),
            $method->invoke($controller, 2, '01', 'demo', 'F001')
        );
        self::assertNotSame(
            $method->invoke($controller, 1, '01', 'demo', 'F001'),
            $method->invoke($controller, 1, '01', 'production', 'F001')
        );
    }
}
