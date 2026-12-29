<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Catalogs\ChargeDiscountType;

class ChargeDiscountController extends Controller
{
    public function index()
    {
        return view('tenant.settings.charge_discounts', [
            'types' => ChargeDiscountType::whereActive()->orderBy('id')->get(),
        ]);
    }

    public function create()
    {
        return redirect()->route('tenant.charge_discounts.index');
    }

    public function records(string $type)
    {
        abort_unless(in_array($type, ['charge', 'discount'], true), 404);

        return ['data' => ChargeDiscountType::whereActive()->whereType($type)
            ->orderBy('id')->get(['id', 'description', 'level', 'base', 'type'])];
    }

    public function tables(string $type)
    {
        return ['charge_discount_types' => $this->records($type)['data']];
    }

    public function record(string $id)
    {
        return ['data' => ChargeDiscountType::whereActive()->findOrFail($id)];
    }

    // The current tenant schema has a type catalog, not custom percentage rules.
    public function unsupportedRule()
    {
        return response()->json([
            'success' => false,
            'message' => 'El catálogo de cargos y descuentos es de solo lectura. No se guardó ningún cambio.',
        ], 409);
    }
}
