<?php

namespace Modules\Accounting\Tests;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{Account, ThirdParty};
use Modules\Accounting\Services\CommercialAdvanceAccounting;
use PHPUnit\Framework\TestCase;

final class CommercialAdvanceAccountingTest extends TestCase
{
    protected function tearDown(): void
    {
        // Standalone model fixtures may boot before the Laravel dispatcher is installed.
        \Illuminate\Database\Eloquent\Model::clearBootedModels();
        parent::tearDown();
    }

    public function test_usd_receipt_builds_one_bank_debit_and_one_customer_advance_credit(): void
    {
        $plan = $this->plan();
        self::assertSame('2026-11-30', $plan['accounting_date']);
        self::assertSame(['bank', 'customers'], array_column($plan['lines'], 'account_id'));
        self::assertSame(['1547.35', '0.00'], array_column($plan['lines'], 'debit'));
        self::assertSame(['0.00', '1547.35'], array_column($plan['lines'], 'credit'));
        self::assertSame('advance', $plan['new_item']['nature']);
        self::assertFalse($plan['new_item']['is_opening']);
        self::assertSame('43.210000000000', $plan['new_item']['original_amount']);
        self::assertSame('USD', $plan['new_item']['currency']);
    }

    public function test_rejects_reversed_source_movement_and_missing_usd_rate(): void
    {
        foreach ([
            ['reversed' => '2026-12-01', 'rate' => D::fraction('35.81'), 'error' => 'COMMERCIAL_ADVANCE_SOURCE_UNVERIFIED'],
            ['reversed' => null, 'rate' => null, 'error' => 'COMMERCIAL_ADVANCE_RATE_REQUIRED'],
        ] as $scenario) {
            try {
                $this->plan($scenario['reversed'], $scenario['rate'], useDefaultRate: false);
                self::fail('El cobro no puede generar un anticipo.');
            } catch (ApiProblem $error) {
                self::assertSame($scenario['error'], $error->errorCode);
            }
        }
    }

    private function plan(?string $reversed = null, ?array $rate = null, bool $useDefaultRate = true): array
    {
        $movement = ['kind' => 'account', 'date' => '2026-11-30', 'direction' => 'income',
            'currency' => 'USD', 'amount' => D::fraction('43.21'), 'reversed_on' => $reversed];
        $receipt = ['identity' => 'quotation_payments:17', 'kind' => 'source_commercial_receipt',
            'current' => ['state' => 'active', 'movement' => $movement,
                'exchange_rate' => $useDefaultRate ? D::fraction('35.81') : $rate]];
        return (new CommercialAdvanceAccounting())->plan(
            $receipt,
            (new Account())->setRawAttributes(['id' => 'bank', 'active' => true, 'posting' => true, 'auxiliary' => 'bank']),
            (new Account())->setRawAttributes(['id' => 'customers', 'active' => true, 'posting' => true, 'auxiliary' => 'receivable']),
            (new ThirdParty())->setRawAttributes(['id' => 'customer', 'active' => true, 'kind' => 'customer']),
        );
    }
}
