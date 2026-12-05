<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Services\NativeVatComparison;
use PHPUnit\Framework\TestCase;

final class NativeVatComparisonTest extends TestCase
{
    public function test_zero_rate_needs_native_treatment_and_header_coverage(): void
    {
        $service = new NativeVatComparison();
        $row = (object) ['id' => 1, 'code' => 'E', 'percentage' => '0', 'base' => '100', 'amount' => '0'];
        $validation = ['non_taxed_vat' => [['treatment' => 'exempt', 'base' => '100']]];
        $header = ['base' => D::fraction('100'), 'vat' => D::fraction('0')];
        $observed = ['taxes' => [$row], 'non_taxed_codes' => ['20']];
        $matched = $service->compareSale($observed, $validation, $header);
        self::assertSame('matched', $matched['status']);
        self::assertSame('treatment:exempt', $matched['buckets'][0]['bucket']);
        self::assertSame('different', $service->compareSale([...$observed, 'non_taxed_codes' => ['EXP']], $validation, $header)['status']);
        self::assertSame('unverified', $service->compareSale([...$observed, 'non_taxed_codes' => ['20', 'EXP']], $validation, $header)['status']);
        self::assertSame('incomplete_header_coverage', $service->compareSale($observed, $validation,
            [...$header, 'base' => D::fraction('120')])['status']);
        $row->calculation_snapshot = 'malformed';
        self::assertSame('unverified', $service->compareSale($observed, $validation, $header)['status']);
    }
}
