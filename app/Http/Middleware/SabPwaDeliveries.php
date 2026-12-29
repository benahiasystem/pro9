<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Company, Dispatch, Item, Person, Series};
use App\Services\SeriesResolver;
use Illuminate\Http\Request;
use Modules\Inventory\Models\Warehouse;
use Modules\Order\Models\OrderForm;

final class SabPwaDeliveries
{
    public static function allows(Request $request, array $pages): bool
    {
        $action = $request->method().' '.$request->route()->uri();
        $user = $request->user('web');
        $branch = $user->establishment_id;
        if (!$branch || !in_array('dispatches/create', $pages, true)) {
            return false;
        }
        if ($action === 'GET dispatches/record/{id}') {
            $id = $request->route('id');
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id), 404);
            Dispatch::withoutEagerLoads()->where('establishment_id', $branch)->where('user_id', $user->id)
                ->where('document_type_id', '09')->findOrFail($id);
            return true;
        }
        if ($action !== 'POST dispatches') {
            return false;
        }
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles()
            && $request->input('establishment_id') === $branch && $request->input('number') === '#'
            && $request->input('document_type_id') === '09' && Company::active()->fiscal_emission_mode === 'free_form', 403);
        $data = $request->validate([
            'id' => 'prohibited', 'user_id' => 'prohibited', 'external_id' => 'prohibited',
            'reference_document_id' => 'prohibited', 'reference_order_note_id' => 'prohibited',
            'reference_sale_note_id' => 'prohibited', 'reference_purchase_id' => 'prohibited',
            'reference_order_form_id' => 'nullable|integer|min:1', 'reference_quotation_id' => 'nullable|integer|min:1',
            'creation_key' => 'required|uuid', 'series' => 'required|string|max:20',
            'customer_id' => 'required|integer|min:1', 'items' => 'required|array|min:1|max:300',
            'items.*.item_id' => 'required|integer|min:1', 'items.*.quantity' => 'required|numeric|gt:0',
            'transfer_reason_type_id' => 'required|string|in:21,22,23,24',
        ]);
        self::customer($data['customer_id']);
        abort_unless(app(SeriesResolver::class)->applyContext(Series::where('establishment_id', $branch)
            ->where('document_type_id', '09')->where('number', $data['series']))->exists(), 403);
        $prior = Dispatch::withoutEagerLoads()->where('creation_key', $data['creation_key'])->first();
        abort_if($prior && ($prior->user_id !== $user->id || $prior->establishment_id !== $branch), 403);
        $products = array_unique(array_column($data['items'], 'item_id'));
        $warehouse = Warehouse::where('establishment_id', $branch)->orderBy('id')->firstOrFail();
        $accessible = Item::whereIsActive()->whereNotIsSet()->whereIn('id', $products)
            ->whereHas('warehouses', fn ($query) => $query->where('warehouse_id', $warehouse->id))->count();
        abort_unless($accessible === count($products), 403);
        abort_if(!empty($data['reference_order_form_id']) && !empty($data['reference_quotation_id']), 422);
        if (!empty($data['reference_quotation_id'])) {
            abort_unless(in_array('quotations', $pages, true), 403);
            SabPwaQuotations::visible($request)->findOrFail($data['reference_quotation_id']);
        }
        if (!empty($data['reference_order_form_id'])) {
            abort_unless(in_array('order-forms', $pages, true), 403);
            self::orderForm($request, $data['reference_order_form_id']);
        }
        return true;
    }

    public static function orderForm(Request $request, $id): OrderForm
    {
        $user = $request->user('web');
        return OrderForm::where('establishment_id', $user->establishment_id)
            ->when($user->type !== 'admin', fn ($query) => $query->where('user_id', $user->id))
            ->findOrFail($id);
    }

    public static function customer($id): void
    {
        abort_unless(Person::whereType('customers')->whereIsEnabled()->whereSalesIdentityActive()
            ->whereFilterCustomerBySeller('customers')->whereKey($id)->exists(), 403);
    }
}
