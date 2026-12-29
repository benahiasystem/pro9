<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Item;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Modules\Inventory\Models\Warehouse;
use Modules\Production\Models\Mill;
use Modules\Production\Models\MachineType;

final class SabPwaProduction
{
    public static function allows(Request $request, array $pages): bool
    {
        if (!$request->isMethod('POST')) {
            return false;
        }
        $uri = $request->route()->uri();
        $page = match ($uri) {
            'production/search_items' => 'production/create',
            'packaging/search_items' => 'packaging/create',
            'machine-type-production/create' => 'machine-type-production/create',
            'machine-production' => 'machine-production/create',
            default => null,
        };
        if (!$page || !in_array($page, $pages, true)) {
            return false;
        }

        $text = 'required|string|max:100';
        $rules = match ($uri) {
            'production/search_items' => ['search' => 'present|nullable|string|max:150'],
            'packaging/search_items' => ['input' => 'present|nullable|string|max:150'],
            'machine-type-production/create' => [
                'id' => 'prohibited', 'name' => $text, 'description' => $text, 'active' => 'required|boolean',
            ],
            'machine-production' => [
                'id' => 'prohibited', 'name' => $text, 'brand' => $text, 'model' => $text,
                'closing_force' => 'required|numeric|min:0', 'machine_type_id' => 'required|integer|min:1',
            ],
        };
        abort_if(array_diff(array_keys($request->all()), array_keys($rules)), 403);
        $request->validate($rules);
        if (isset($rules['id'])) {
            abort_unless($request->input('id') === null, 403);
        }
        if ($uri === 'machine-production') {
            abort_unless(MachineType::where('active', true)->whereKey($request->input('machine_type_id'))->exists(), 422);
        }
        return true;
    }

    public static function mill(Request $request, callable $next)
    {
        $user = $request->user('web');
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $user->establishment_id, 403);
        $data = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'warehouse_id' => 'prohibited',
            'date_start' => 'required|date_format:Y-m-d', 'date_end' => 'required|date_format:Y-m-d|after_or_equal:date_start',
            'time_start' => 'required|date_format:H:i,H:i:s', 'time_end' => 'required|date_format:H:i,H:i:s',
            'name' => ['required','string','max:100','not_regex:/[<>]/'],
            'mill_name' => ['nullable','string','max:100','not_regex:/[<>]/'],
            'lot_code' => ['nullable','string','max:100','not_regex:/[<>]/'],
            'comment' => ['nullable','string','max:255','not_regex:/[<>]/'],
            'items' => 'required|array|min:1|max:100', 'items.*' => 'required|array',
            'items.*.item_id' => 'required|integer|min:1|distinct', 'items.*.unit_id' => 'required|integer|in:0',
            'items.*.height_to_mill' => 'required|numeric|gt:0', 'items.*.total_height' => 'required|numeric|gt:0',
            'items.*.quantity' => 'required|numeric|gt:0', 'items.*.warehouse_id' => 'prohibited',
        ]);
        abort_if($data['date_start'] === $data['date_end'] && substr($data['time_end'],0,5) < substr($data['time_start'],0,5), 422);
        return (new Mill())->getConnection()->transaction(function () use ($request, $user, $data, $next) {
            $warehouse = Warehouse::where('establishment_id', $user->establishment_id)->orderBy('id')->lockForUpdate()->firstOrFail();
            abort_if(Mill::where('name', $data['name'])->where('user_id', $user->id)
                ->where('date_start', $data['date_start'])->exists(), 409);
            $ids = array_column($data['items'], 'item_id');
            $products = Item::whereIsActive()->whereNotIsSet()->where('unit_type_id', '<>', Item::SERVICE_UNIT_TYPE)
                ->whereHas('warehouses', fn ($query) => $query->where('warehouse_id', $warehouse->id))
                ->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($products->count() === count($ids), 403);
            $lines = [];
            foreach ($data['items'] as $row) {
                $product = $products->get($row['item_id']);
                abort_unless($product && !$product->lots_enabled && !$product->series_enabled, 422);
                // ######## INICIO CALCULOS EXACTOS SAB ########
                $gross = Decimal::input($row['height_to_mill'], 'height_to_mill', 4, 8);
                $net = Decimal::input($row['total_height'], 'total_height', 4, 8);
                abort_unless(Decimal::of($net)->isEqualTo(Decimal::input($row['quantity'], 'quantity', 4, 8))
                    && Decimal::of($net)->isLessThanOrEqualTo($gross), 422);
                // ######## FIN CALCULOS EXACTOS SAB ########
                $lines[] = ['item_id' => $product->id, 'item' => $product->only('id','description','internal_id','unit_type_id'),
                    'height_to_mill' => $gross, 'total_height' => $net, 'quantity' => $net, 'unit_id' => 0,
                    'item_extra_data' => ['color' => null]];
            }
            $request->replace($request->only(['name','mill_name','lot_code','comment','date_start','time_start','date_end','time_end'])
                + ['items' => $lines, 'warehouse_id' => $warehouse->id]);
            return $next($request);
        });
    }
}
