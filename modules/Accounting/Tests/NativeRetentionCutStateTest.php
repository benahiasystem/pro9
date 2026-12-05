<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Services\NativeRetentionCutState;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class NativeRetentionCutStateTest extends TestCase
{
    public function test_sealed_retention_differences_survive_decimal_projection(): void
    {
        $nativeAmount = ['n' => '1', 'd' => '3'];
        $bookAmount = D::fraction('0.333333333333');
        $this->assertSame(D::represent($nativeAmount), D::represent($bookAmount));

        $record = $this->compare($nativeAmount, $bookAmount);
        $this->assertSame([
            'retention_sealed_voucher_amounts_differ',
            'retention_sealed_application_differs',
        ], $record['issues']);
    }

    public function test_missing_book_amounts_generate_review_without_becoming_zero(): void
    {
        $record = $this->compare(D::fraction('4.20'), null);
        $this->assertSame([
            'retention_sealed_voucher_unverified',
            'retention_sealed_application_unverified',
        ], $record['issues']);
        $this->assertNull($record['sealed_retention_voucher']['book']['amounts']['amount']);
        $this->assertNull($record['sealed_retention_state']['application']['book_at_interval_end']['amount']);
    }

    public function test_the_sealed_percentage_is_compared_but_not_summed(): void
    {
        $record = $this->compare(D::fraction('12'), D::fraction('12'), D::fraction('75'), D::fraction('74.99'));
        $this->assertSame(['retention_sealed_voucher_percentage_differs'], $record['issues']);
        $this->assertSame(D::fraction('75'), $record['sealed_retention_voucher']['percentage']);
        $this->assertSame(D::fraction('74.99'), $record['sealed_retention_voucher']['book']['percentage']);
        foreach ($record['metrics'] as $metric) {
            $this->assertArrayNotHasKey('percentage', $metric['amounts']);
        }
    }

    private function compare(array $nativeAmount, ?array $bookAmount, ?array $nativeRate = null, ?array $bookRate = null): array
    {
        $record = [
            'source_kind' => 'sales',
            'tax' => 'IVA',
            'metrics' => [],
            'issues' => [],
            'received' => [[
                'voucher' => ['currency' => 'VES', 'exact' => ['amount' => $bookAmount, 'percentage' => $bookRate]],
                'invoice_currency' => 'VES',
                'state' => 'applied',
                'applied_original' => $bookAmount,
            ]],
        ];
        $service = new NativeRetentionCutState();
        (new ReflectionMethod($service, 'addVoucherComparison'))->invokeArgs($service, [
            &$record, ['currency' => 'VES', 'amounts' => ['amount' => $nativeAmount],
                ...($nativeRate === null ? [] : ['percentage' => $nativeRate])], '2026-12-01',
        ]);
        (new ReflectionMethod($service, 'addComparison'))->invokeArgs($service, [
            &$record, ['state' => 'applied', 'application' => ['currency' => 'VES', 'amount' => $nativeAmount]], '2026-12-01',
        ]);

        return $record;
    }
}
