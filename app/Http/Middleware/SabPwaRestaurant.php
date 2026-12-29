<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Catalogs\UnitType;
use Illuminate\Http\Request;

final class SabPwaRestaurant
{
    public static function allows(Request $request, array $pages): bool
    {
        $uri = $request->route()->uri();
        if (!$request->isMethod('POST') || !in_array($uri, ['restaurant/supplies', 'restaurant/modifier-groups'], true)
            || !in_array($uri, $pages, true) || $request->user('web')->type !== 'admin') {
            return false;
        }
        if ($uri === 'restaurant/supplies') {
            abort_if(array_diff(array_keys($request->all()), ['id', 'name', 'unit_type_id', 'cost',
                'waste_percentage', 'stock', 'minimum_stock']) || $request->input('id') !== null, 403);
            $request->validate(['unit_type_id' => 'required|string|max:20']);
            abort_unless(UnitType::whereActive()->whereKey($request->input('unit_type_id'))->exists(), 422);
            return true;
        }
        abort_if(array_diff(array_keys($request->all()), ['name', 'selection_type', 'items', 'active']), 403);
        $request->validate([
            'name' => 'required|string|max:100', 'selection_type' => 'required|string|in:single,multiple',
            'active' => 'required|boolean', 'items' => 'required|array|min:1|max:100',
            'items.*' => 'array:type,name,price,price_type,default,order',
            'items.*.type' => 'required|string|in:manual', 'items.*.name' => 'required|string|max:100',
            'items.*.price' => 'required|numeric|min:0', 'items.*.price_type' => 'required|string|in:fixed',
            'items.*.default' => 'required|boolean', 'items.*.order' => 'required|integer|min:1|distinct',
        ]);
        return true;
    }
}
