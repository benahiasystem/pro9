<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Modules\Inventory\Http\Resources\ReportKardexLotsGroupCollection;
use PHPUnit\Framework\TestCase;

class ReportKardexLotsGroupCollectionTest extends TestCase
{
    public function test_each_row_keeps_its_own_lot_quantity_for_any_warehouse_parameter(): void
    {
        $rows = new Collection([
            (object) [
                'id' => 1,
                'item_id' => 32,
                'code' => 'QA-LOT-A-0101',
                'quantity' => '2.000000000000',
                'date_of_due' => '2027-06-15',
                'item' => (object) [
                    'description' => 'QA Lote Integral 0101',
                    'unit_type_id' => 'UND',
                    'internal_id' => '00032',
                ],
            ],
            (object) [
                'id' => 2,
                'item_id' => 32,
                'code' => 'QA-LOT-B-0101',
                'quantity' => '2.000000000000',
                'date_of_due' => '2027-09-15',
                'item' => (object) [
                    'description' => 'QA Lote Integral 0101',
                    'unit_type_id' => 'UND',
                    'internal_id' => '00032',
                ],
            ],
        ]);

        foreach (['all', '1'] as $warehouseId) {
            $result = (new ReportKardexLotsGroupCollection($rows->map(fn ($row) => clone $row)))
                ->toArray(Request::create('/reports/kardex', 'GET', ['warehouse_id' => $warehouseId]));

            self::assertSame(['2.000000000000', '2.000000000000'], $result->pluck('quantity')->all());
        }
    }
}
