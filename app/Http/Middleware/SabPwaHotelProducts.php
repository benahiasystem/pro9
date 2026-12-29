<?php

namespace App\Http\Middleware;

use App\Http\Controllers\SearchItemController;
use App\Models\Tenant\Catalogs\AffectationIgvType;
use App\Models\Tenant\Item;
use App\Support\Exact\{Decimal, LineCalculation};
use App\Support\Venezuela\Localization;
use Illuminate\Http\Request;
use Modules\Hotel\Models\HotelRent;
use Modules\Inventory\Models\Warehouse;

final class SabPwaHotelProducts
{
    public static function save(Request $request, callable $next)
    {
        $branch = $request->attributes->get('sabHotelBranch');
        $id = $request->route('id');
        abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id), 404);
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles() && !$request->has('sale_note'), 422);
        abort_unless($request->input('establishment_id') === $branch, 403);
        $data = $request->validate([
            'operation_key' => 'required|uuid', 'sale_note_id' => 'prohibited', 'date_of_issue' => 'required|date_format:Y-m-d',
            'products' => 'required|array|min:1|max:100', 'products.*' => 'required|array',
            'products.*.id' => 'prohibited', 'products.*.payment_status' => 'required|in:DEBT',
            'products.*.item_id' => 'required|integer|min:1|distinct', 'products.*.item.id' => 'required|integer|min:1',
            'products.*.quantity' => 'required|integer|min:1|max:9999', 'products.*.total' => 'required|numeric|gt:0',
            'products.*.price_input.amount' => 'required|numeric|gt:0',
            'products.*.discounts' => 'prohibited', 'products.*.charges' => 'prohibited',
            'products.*.affectation_igv_type_id' => 'required|in:10,20',
            'total' => 'required|numeric|gt:0',
        ]);
        return (new HotelRent())->getConnection()->transaction(function () use ($request, $next, $id, $data, $branch) {
            $rent = HotelRent::where('establishment_id', $branch)->lockForUpdate()->findOrFail($id);
            abort_unless($rent->room->establishment_id === $branch && $rent->getDefaultCurrency() === 'VES', 403);
            $warehouse = Warehouse::where('establishment_id', $branch)->orderBy('id')->firstOrFail();
            $products = [];
            foreach ($data['products'] as $row) {
                $products[] = self::product($row, $warehouse);
            }
            // ######## INICIO CALCULOS EXACTOS SAB ########
            abort_unless(Decimal::sum(array_column($products, 'total'))->isEqualTo(Decimal::input($data['total'])), 422);
            // ######## FIN CALCULOS EXACTOS SAB ########
            $request->replace([
                'operation_key' => $data['operation_key'], 'establishment_id' => $branch,
                'date_of_issue' => $data['date_of_issue'], 'products' => $products, 'sale_note_id' => null,
            ]);
            return $next($request);
        });
    }

    private static function product(array $row, Warehouse $warehouse): array
    {
        $id = $row['item_id'];
        abort_unless(is_int($id) && $id === $row['item']['id'], 422);
        $item = Item::whereIsActive()->whereNotIsSet()->where('currency_type_id', 'VES')
            ->whereHas('warehouses', fn ($stocks) => $stocks->where('warehouse_id', $warehouse->id))
            ->lockForUpdate()->findOrFail($id);
        $tax = $item->sale_affectation_igv_type_id;
        abort_unless(!$item->lots_enabled && !$item->series_enabled && $tax === $row['affectation_igv_type_id'], 422);
        $catalog = collect(SearchItemController::getItemsToDocuments(null, $id, forInvoice: true))->first();
        abort_unless($catalog && (int) data_get($catalog, 'id') === $id, 403);
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $price = Item::exactSaleUnitPriceByWarehouse($item, $warehouse->id, true);
        $amount = Decimal::represent($price);
        abort_unless($price->isPositive() && $price->isEqualTo(Decimal::input($row['price_input']['amount'])), 422);
        $line = LineCalculation::calculate([
            'item_id' => $id, 'item' => array_replace($catalog instanceof \Illuminate\Contracts\Support\Arrayable ? $catalog->toArray() : (array) $catalog, ['unit_price' => $amount]),
            'quantity' => (string) $row['quantity'], 'unit_price' => $amount, 'input_unit_price_value' => $amount,
            'price_input' => ['amount' => $amount, 'currency_type_id' => 'VES', 'includes_iva' => true],
            'currency_type_id' => 'VES', 'affectation_igv_type_id' => $tax, 'warehouse_id' => $warehouse->id,
            'affectation_igv_type' => AffectationIgvType::whereActive()->findOrFail($tax)->toArray(),
            'discounts' => [], 'charges' => [], 'attributes' => [], 'price_type_id' => '01',
        ], $tax === '10' ? Localization::exactTaxPercentage() : '0');
        abort_unless(Decimal::of($line['total'])->isEqualTo(Decimal::input($row['total'])), 422);
        // ######## FIN CALCULOS EXACTOS SAB ########
        return $line + ['payment_status' => 'DEBT', 'is_registered' => true, 'rent_payment' => null];
    }
}
