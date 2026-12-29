<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Item, Person, PaymentMethodType, Warehouse};
use App\Models\Tenant\Catalogs\{AffectationIgvType, CurrencyType};
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Purchase\Models\{FixedAssetItem, FixedAssetPurchase, PurchaseOrder, PurchaseQuotation};

final class SabPwaPurchaseOrders
{
    public static function visible(Request $request)
    {
        return PurchaseOrder::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->whereIn('supplier_id', Person::whereType('suppliers')->whereIsEnabled()->select('id'));
    }

    public static function visibleQuotations(Request $request)
    {
        $user = $request->user('web');
        return PurchaseQuotation::withoutEagerLoads()->where('establishment_id', $user->establishment_id)
            ->when($user->type === 'seller', fn ($query) => $query->where('user_id', $user->id));
    }

    public static function catalog(Request $request, bool $search = false)
    {
        $warehouse = Warehouse::where('establishment_id', $request->user('web')->establishment_id)->firstOrFail();
        $products = self::products($warehouse->id)->whereNotHiddenSearch()->with([
            'warehouses'=>fn ($rows) => $rows->where('warehouse_id', $warehouse->id),
            'item_unit_types.prices', 'purchase_affectation_igv_type'
        ]);
        if ($search) {
            $term = $request->input('input');
            $products->where(function ($query) use ($term, $request) {
                $query->where('barcode', $term);
                if (!$request->boolean('search_by_barcode')) {
                    $query->orWhere('internal_id', 'like', '%'.$term.'%')
                        ->orWhere('description', 'like', '%'.$term.'%')
                        ->orWhere('text_filter', 'like', '%'.$term.'%');
                }
            });
        }
        $results = $products->orderBy('description')->limit(config('extra.number_items_in_search', 250))->get();
        if ($request->is('purchases/*')) {
            return \App\Http\Controllers\SearchItemController::TransformModalToPurchase($results, $warehouse);
        }
        return $request->is('purchase-quotations/*')
            ? \App\Http\Controllers\SearchItemController::TransformModalToPurchaseQuotation($results, $warehouse)
            : \App\Http\Controllers\SearchItemController::TransformModalToPurchaseOrder($results, $warehouse);
    }

    private static function products($warehouse)
    {
        return Item::whereIsActive()->whereNotIsSet()->where(fn ($q) => $q->where('unit_type_id', Item::SERVICE_UNIT_TYPE)
            ->orWhereHas('warehouses', fn ($stocks) => $stocks->where('warehouse_id', $warehouse)));
    }

    public static function allows(Request $request, array $pages): bool
    {
        $route = $request->method().' '.$request->route()->uri();
        $resource = explode('/', $request->route()->uri())[0];
        if (in_array($route, ['GET fixed-asset/items/tables', 'POST fixed-asset/items',
            'GET fixed-asset/items/record/{item}', 'DELETE fixed-asset/items/{item}'], true)) {
            return self::allowAssetCatalog($request, $pages);
        }
        if (in_array($route, ['POST fixed-asset/purchases', 'GET fixed-asset/purchases/record/{document}'], true)) {
            return self::allowAsset($request, $pages);
        }
        if ($route !== 'GET purchases/search-items' && !in_array($resource, ['purchase-orders', 'purchase-quotations'], true)) {
            return false;
        }
        if (!in_array($route, ['POST '.$resource, 'GET '.$resource.'/record/{expense}',
            'GET '.$resource.'/search-items', 'GET '.$resource.'/print/{external_id}/{format?}'], true)) {
            return false;
        }
        $user = $request->user('web');
        $forms = $resource === 'purchases' ? ['purchases/create', 'purchase-settlements/create'] : [$resource.'/create'];
        abort_unless($user->establishment_id && array_intersect($forms, $pages) && $user->canAccessSuppliers(true), 403);
        if ($route === 'GET '.$resource.'/search-items') {
            abort_if(array_diff(array_keys($request->all()), ['input','search_by_barcode']), 403);
            $request->validate(['input' => 'required|string|min:3|max:150', 'search_by_barcode' => 'nullable|boolean']);
            return true;
        }
        if ($route === 'GET '.$resource.'/record/{expense}') {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('expense')), 404);
            return true;
        }
        if ($route === 'GET '.$resource.'/print/{external_id}/{format?}') {
            abort_unless($request->route('format') === 'a4' && Str::isUuid($request->route('external_id')), 404);
            return true;
        }
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $user->establishment_id, 403);
        if ($resource === 'purchase-quotations') {
            self::validateQuotation($request);
            return true;
        }
        $source = null;
        if ($request->filled('purchase_quotation_id')) {
            abort_unless(in_array('purchase-quotations', $pages, true), 403);
            $request->validate(['purchase_quotation_id' => 'required|integer|min:1']);
            $source = self::visibleQuotations($request)->with('items')->whereIn('state_type_id', ['01', '05'])
                ->findOrFail($request->input('purchase_quotation_id'));
            $default = Warehouse::where('establishment_id', $user->establishment_id)->firstOrFail();
            $rows = $request->input('items');
            abort_unless(is_array($rows), 422);
            foreach ($rows as $key => $line) {
                abort_unless(is_array($line), 422);
                $rows[$key]['warehouse_id'] ??= $default->id;
            }
            $request->merge(['items' => $rows]);
        }
        $data = $request->validate([
            'id' => 'prohibited', 'quotation_id' => 'prohibited', 'sale_opportunity_id' => 'prohibited',
            'attached_temp_path' => 'prohibited', 'attached' => 'prohibited', 'upload_filename' => 'prohibited',
            'observation' => ['nullable', 'string', 'max:2000', 'not_regex:/[<>]/'],
            'items.*.item.full_description' => ['nullable', 'string', 'not_regex:/[<>]/'],
            'items.*.attributes.*.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
            'items.*.item.presentation.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
            'items.*.purchase_id' => 'prohibited', 'items.*.purchase_quotation_id' => 'prohibited',
            'payments' => 'prohibited', 'prefix' => 'required|in:OC', 'supplier_id' => 'required|integer|min:1',
            'currency_type_id' => 'required|in:VES,USD', 'payment_method_type_id' => 'nullable|string|max:15',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'date_of_due' => 'nullable|date_format:Y-m-d|after_or_equal:date_of_issue',
            'exchange_rate_sale' => 'required|numeric|gt:0', 'total' => 'required|numeric|gt:0',
            'total_prepayment' => 'required|numeric|in:0', 'establishment_id' => 'required|integer|min:1',
            'items' => 'required|array|min:1|max:200', 'items.*.id' => 'prohibited', 'items.*.purchase_order_id' => 'prohibited',
            'items.*.item_id' => 'required|integer|min:1', 'items.*.warehouse_id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|numeric|gt:0', 'items.*.unit_price' => 'required|numeric|gt:0',
            'items.*.item.description' => ['required','string','not_regex:/[<>]/'],
            'items.*.total' => 'required|numeric|gt:0', 'items.*.total_value' => 'required|numeric|min:0',
            'items.*.total_taxes' => 'required|numeric|min:0', 'items.*.item' => 'required|array',
        ]);
        Person::whereType('suppliers')->whereIsEnabled()->findOrFail($data['supplier_id']);
        $warehouse = $default ?? Warehouse::where('establishment_id', $user->establishment_id)->firstOrFail();
        CurrencyType::whereActive()->findOrFail($data['currency_type_id']);
        if (isset($data['payment_method_type_id'])) {
            PaymentMethodType::active()->findOrFail($data['payment_method_type_id']);
        }
        $items = $request->input('items');
        $ids = array_unique(array_column($items, 'item_id'));
        $products = self::products($warehouse->id)->whereKey($ids)->get()->keyBy('id');
        abort_unless($products->count() === count($ids), 422);
        if ($source) {
            $suppliers = collect((array) $source->suppliers)->pluck('supplier_id')->map(fn ($key) => (int)$key);
            abort_if($suppliers->isNotEmpty() && !$suppliers->containsStrict((int)$data['supplier_id']), 403);
            $expected = $source->items->groupBy('item_id');
            $provided = collect($items)->groupBy('item_id');
            abort_unless($expected->count() === $provided->count(), 422);
            foreach ($expected as $key => $group) {
                $rows = $provided->get($key);
                abort_unless($rows && Decimal::sum($group->map(fn ($row) => $row->getRawOriginal('quantity')))
                    ->isEqualTo(Decimal::sum($rows->pluck('quantity'))), 422);
            }
        }
        foreach ($items as &$row) {
            abort_unless($row['warehouse_id'] === $warehouse->id, 403);
            $product = $products->get($row['item_id']);
            abort_unless(($row['item']['id'] ?? null) === $product->id, 422);
            unset($row['id'], $row['purchase_order_id'], $row['calculation_snapshot']);
        }
        unset($row);
        $total = Decimal::input($data['total'], 'total', 2, 10);
        if (!Decimal::of(Decimal::represent(Decimal::sum(array_column($items, 'total')), 2))->isEqualTo($total)) {
            throw ValidationException::withMessages(['total' => 'El total de la orden no coincide con las partidas.']);
        }
        $payload = $request->except(['user_id','external_id','supplier','establishment','filename','state_type_id',
            'fiscal_environment','calculation_snapshot','series','number','attached_temp_path','attached','upload_filename',
            'quotation_id','purchase_quotation_id','sale_opportunity_id','document_type_id','payment_destination_id']);
        if ($source) {
            $payload['purchase_quotation_id'] = $source->id;
        }
        $payload['id'] = null;
        $payload['total'] = $total;
        $payload['items'] = $items;
        $request->replace($payload);
        return true;
    }

    private static function allowAssetCatalog(Request $request, array $pages): bool
    {
        $user = $request->user('web');
        $catalog = in_array('fixed-asset/items', $pages, true);
        $create = in_array('fixed-asset/purchases/create', $pages, true);
        abort_unless($user->establishment_id && ($catalog || $create), 403);
        if ($request->is('fixed-asset/items/tables')) {
            return true;
        }
        $manage = $user->isAdmin() && $catalog;
        if (!$request->isMethod('POST')) {
            abort_unless($manage, 403);
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('item')), 404);
            return true;
        }
        abort_unless($manage || ($create && !$request->filled('id')), 403);
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        $data = $request->validate([
            'id' => 'nullable|integer|min:1', 'item_type_id' => 'sometimes|in:01',
            'name' => ['required', 'string', 'max:255', 'not_regex:/[<>]/'],
            'internal_id' => ['nullable', 'string', 'max:255', 'not_regex:/[<>]/'],
            'description' => ['nullable', 'string', 'max:255', 'not_regex:/[<>]/'],
            'currency_type_id' => 'required|string|max:5', 'unit_type_id' => 'required|string|max:15',
            'purchase_affectation_igv_type_id' => 'required|string|max:4',
            'purchase_unit_price' => 'required|numeric|gt:0',
        ]);
        if (isset($data['id'])) {
            $data['id'] = FixedAssetItem::findOrFail($data['id'])->id;
        }
        abort_unless(CurrencyType::whereActive()->whereKey($data['currency_type_id'])->exists()
            && AffectationIgvType::whereActive()
                ->whereKey($data['purchase_affectation_igv_type_id'])->exists(), 422);
        $data['purchase_unit_price'] = Decimal::input($data['purchase_unit_price'], 'purchase_unit_price', 12, 15);
        $request->replace($data);
        return true;
    }

    public static function visibleAssets(Request $request)
    {
        return FixedAssetPurchase::whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->whereIn('supplier_id', Person::whereType('suppliers')->whereIsEnabled()->select('id'));
    }

    private static function allowAsset(Request $request, array $pages): bool
    {
        $user = $request->user('web');
        abort_unless($user->establishment_id && in_array('fixed-asset/purchases/create', $pages, true)
            && $user->canAccessSuppliers(true), 403);
        if ($request->isMethod('GET')) {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('document')), 404);
            return true;
        }
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $user->establishment_id, 403);
        $data = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'payments' => 'prohibited',
            'customer_id' => 'prohibited', 'prepayments' => 'prohibited', 'total_prepayment' => 'required|numeric|in:0',
            'supplier_id' => 'required|integer|min:1', 'series' => 'required|string|regex:/^[A-Z0-9]{1,4}$/D',
            'number' => 'required|digits_between:1,9|gt:0', 'document_type_id' => 'required|in:01,03,GU75,NE76',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'date_of_due' => 'required|date_format:Y-m-d|after_or_equal:date_of_issue',
            'currency_type_id' => 'required|in:VES,USD', 'exchange_rate_sale' => 'required|numeric|gt:0',
            'total' => 'required|numeric|gt:0', 'items' => 'required|array|min:1|max:200',
            'items.*.id' => 'prohibited', 'items.*.fixed_asset_purchase_id' => 'prohibited',
            'items.*.fixed_asset_item_id' => 'required|integer|min:1',
            'items.*.item.id' => 'required|integer|min:1', 'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'required|numeric|gt:0', 'items.*.total' => 'required|numeric|gt:0',
            'items.*.item.description' => ['required', 'string', 'not_regex:/[<>]/'],
            'items.*.affectation_igv_type_id' => 'required|in:10,20',
            'items.*.attributes' => 'prohibited',
        ]);
        Person::whereType('suppliers')->whereIsEnabled()->findOrFail($data['supplier_id']);
        $ids = array_unique(array_column($data['items'], 'fixed_asset_item_id'));
        $assets = FixedAssetItem::whereKey($ids)->get()->keyBy('id');
        $lines = $request->input('items');
        foreach ($data['items'] as $index => $row) {
            $asset = $assets->get($row['fixed_asset_item_id']);
            abort_unless($asset && $asset->id === $row['item']['id'] && $asset->name === $row['item']['description'], 422);
            $lines[$index]['item'] = [
                'id' => $asset->id, 'description' => $asset->name, 'internal_id' => $asset->internal_id,
                'unit_type_id' => $asset->unit_type_id, 'currency_type_id' => $asset->currency_type_id,
                'currency_type_symbol' => $asset->currency_type->symbol, 'unit_price' => $row['unit_price'],
            ];
        }
        $total = Decimal::input($data['total'], 'total', 2, 10);
        abort_unless(Decimal::of(Decimal::represent(Decimal::sum(array_column($data['items'], 'total')), 2))->isEqualTo($total), 422);
        $request->replace(['items' => $lines] + $request->only('establishment_id', 'supplier_id', 'series', 'number', 'document_type_id',
            'date_of_issue', 'time_of_issue', 'date_of_due', 'currency_type_id', 'exchange_rate_sale',
            'charges', 'discounts', 'total_prepayment', 'total'));
        return true;
    }

    private static function validateQuotation(Request $request): void
    {
        $values = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'external_id' => 'prohibited',
            'prefix' => 'required|in:COTC', 'establishment_id' => 'required|integer|min:1',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'suppliers' => 'required|array|min:1|max:40', 'suppliers.*' => 'array',
            'suppliers.*.supplier_id' => 'required|integer|min:1|distinct',
            'items' => 'required|array|min:1|max:200', 'items.*.id' => 'prohibited',
            'items.*.item_id' => 'required|integer|min:1', 'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.item' => 'required|array', 'items.*.item.id' => 'required|integer|min:1',
            'items.*.purchase_quotation_id' => 'prohibited', 'payments' => 'prohibited', 'attached_temp_path' => 'prohibited',
        ]);
        $people = array_column($values['suppliers'], 'supplier_id');
        abort_unless(Person::whereType('suppliers')->whereIsEnabled()->whereKey($people)->count() === count($people), 422);
        $warehouse = Warehouse::where('establishment_id', $values['establishment_id'])->firstOrFail();
        $ids = array_unique(array_column($values['items'], 'item_id'));
        $items = self::products($warehouse->id)->whereKey($ids)->get()->keyBy('id');
        abort_unless($items->count() === count($ids), 422);
        $rows = [];
        foreach ($values['items'] as $key => $line) {
            $item = $items->get($line['item_id']);
            abort_unless($item && $line['item']['id'] === $item->id, 422);
            abort_if(isset($line['warehouse_id']) && (int)$line['warehouse_id'] !== $warehouse->id, 403);
            $rows[] = ['item_id' => $item->id, 'quantity' => Decimal::input($line['quantity'], "items.$key.quantity", 6, 10),
                'item' => $item->only(['id', 'internal_id', 'description', 'unit_type_id'])];
        }
        $payload = $request->only(['prefix', 'establishment_id', 'date_of_issue', 'time_of_issue']);
        $payload['suppliers'] = array_map(fn ($id) => ['supplier_id' => $id], $people);
        $payload['items'] = $rows;
        $request->replace($payload);
    }

}
