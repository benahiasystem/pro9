<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Modules\Finance\Http\Resources\IncomeCollection;
use PHPUnit\Framework\TestCase;

class IncomeCollectionTest extends TestCase
{
    public function test_it_keeps_income_with_missing_audit_dates_in_the_list(): void
    {
        $date = new \DateTimeImmutable('2026-01-16 09:30:00');
        $legacy = (object) [
            'id' => 1, 'date_of_issue' => $date, 'number' => 'I-1',
            'external_id' => 'example', 'customer' => 'Cliente', 'currency_type_id' => 'VES',
            'state_type_id' => '01', 'total' => '12.50',
            'income_type' => (object) ['description' => 'Ingreso'],
            'income_reason' => (object) ['description' => 'Venta'],
            'created_at' => null, 'updated_at' => null,
        ];
        $recent = clone $legacy;
        $recent->id = 2;
        $recent->created_at = $recent->updated_at = $date;

        $rows = (new IncomeCollection(collect([$legacy, $recent])))->toArray(new Request());
        self::assertCount(2, $rows);
        self::assertSame('16-01-2026', $rows[0]['date_of_issue']);
        self::assertNull($rows[0]['created_at']);
        self::assertNull($rows[0]['updated_at']);
        self::assertSame('2026-01-16 09:30:00', $rows[1]['created_at']);
        self::assertSame('2026-01-16 09:30:00', $rows[1]['updated_at']);
    }
}
