<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Item, Person, Quotation, User};
use Illuminate\Http\Request;
use Modules\Inventory\Models\Warehouse;
use Modules\Sale\Models\{Contract, SaleOpportunity};

final class SabPwaQuotations
{
    public static function allows(Request $request, array $pages): bool
    {
        if (in_array('contracts/create', $pages, true) && $request->user('web')->establishment_id) {
            $route = $request->method().' '.$request->route()->uri();
            if ($route === 'POST contracts') {
                self::validateForm($request, false, 'CNT');
                return true;
            }
            if ($route === 'GET contracts/search-items') {
                abort_if(array_diff(array_keys($request->all()), ['input', 'search_by_barcode']), 403);
                $request->validate(['input' => 'required|string|min:3|max:150', 'search_by_barcode' => 'nullable|boolean']);
                return true;
            }
            if (in_array($route, ['GET contracts/print/{external_id}/{format?}', 'GET contracts/download/{external_id}/{format?}'], true)) {
                $uuid = $request->route('external_id');
                abort_unless(\Illuminate\Support\Str::isUuid($uuid) && $request->route('format') === 'a4'
                    && self::visibleContracts($request)->where('external_id', $uuid)->exists(), 404);
                return true;
            }
            if ($route === 'GET contracts/record/{contract}') {
                $key = $request->route('contract');
                abort_unless(is_string($key) && preg_match('/^[1-9][0-9]{0,17}$/D', $key), 404);
                return true;
            }
        }
        if (in_array('sale-opportunities/create', $pages, true) && $request->user('web')->establishment_id) {
            $action = $request->method().' '.$request->route()->uri();
            if (in_array($action, ['GET sale-opportunities/print/{external_id}/{format?}',
                'GET sale-opportunities/download/{external_id}/{format?}'], true)) {
                $uuid = $request->route('external_id');
                abort_unless(\Illuminate\Support\Str::isUuid($uuid) && $request->route('format', 'a4') === 'a4'
                    && SaleOpportunity::withoutEagerLoads()->whereTypeUser()
                        ->where('establishment_id', $request->user('web')->establishment_id)
                        ->where('external_id', $uuid)->exists(), 404);
                return true;
            }
            if ($action === 'POST sale-opportunities') {
                $edit = $request->filled('id');
                if ($edit) {
                    $request->validate(['id' => 'required|integer|min:1', 'external_id' => 'required|uuid']);
                    abort_unless(self::editableOpportunity($request)->whereKey($request->input('id'))
                        ->where('external_id', $request->input('external_id'))->exists(), 403);
                }
                self::validateForm($request, $edit, 'CASO');
                return true;
            }
            if ($request->isMethod('GET') && preg_match('~^sale-opportunities/create/([1-9][0-9]{0,17})$~D', $request->path(), $match)) {
                abort_unless(self::editableOpportunity($request)->whereKey($match[1])->exists(), 404);
                return true;
            }
            if ($action === 'GET sale-opportunities/record/{id}') {
                $id = $request->route('id');
                abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id)
                    && SaleOpportunity::withoutEagerLoads()->whereTypeUser()
                        ->where('establishment_id', $request->user('web')->establishment_id)->whereKey($id)->exists(), 404);
                return true;
            }
            if ($action === 'GET sale-opportunities/search-items') {
                $request->validate(['input' => 'required|string|max:150', 'search_by_barcode' => 'nullable|boolean']);
                abort_if(array_diff(array_keys($request->all()), ['input', 'search_by_barcode']), 403);
                return true;
            }
        }
        if (!in_array('quotations/create', $pages, true) || !$request->user('web')->establishment_id) {
            return false;
        }
        $action = $request->method().' '.$request->route()->uri();
        if (in_array($action, ['GET quotations/search/customers', 'GET quotations/search-items',
            'GET quotations/option/tables', 'GET quotations/search/item/{item}'], true)) {
            return true;
        }
        if (in_array($action, ['GET quotations/search/customer/{id}', 'GET documents/search/customer/{id}'], true)) {
            $id = $request->route('id');
            return preg_match('/^[1-9][0-9]{0,17}$/D', $id) && self::customers()->whereKey($id)->exists();
        }
        if ($action === 'POST quotations' || $action === 'POST quotations/update') {
            $edit = $action === 'POST quotations/update';
            abort_if($edit && $request->user()->type !== 'admin', 403);
            self::validateForm($request, $edit);
            return true;
        }
        if ($request->isMethod('GET') && preg_match('~^quotations/(record2?|edit|create)/([1-9][0-9]{0,17})$~D', $request->path(), $matches)) {
            abort_if($matches[1] !== 'record2' && $request->user()->type !== 'admin', 403);
            abort_unless(self::visible($request)->whereKey($matches[2])->exists(), 404);
            return true;
        }
        return false;
    }

    public static function visibleContracts(Request $request)
    {
        return Contract::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->whereIn('customer_id', self::customers()->select('id'));
    }

    public static function editableOpportunity(Request $request)
    {
        return SaleOpportunity::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->where('state_type_id', '01')->whereDoesntHave('quotation')->whereDoesntHave('purchase_order')
            ->whereDoesntHave('files')->whereIn('customer_id', self::customers()->select('id'));
    }

    public static function customers()
    {
        return Person::whereType('customers')->whereIsEnabled()->whereSalesIdentityActive()
            ->whereFilterCustomerBySeller('customers');
    }

    public static function searchCustomers(string $input)
    {
        return self::customers()->where(fn ($query) => $query->where('number', 'like', "%{$input}%")
            ->orWhere('name', 'like', "%{$input}%"))->orderBy('name');
    }

    public static function visible(Request $request)
    {
        return Quotation::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id);
    }

    private static function validateForm(Request $request, bool $edit, string $prefix = 'COT'): void
    {
        $opportunity = $prefix === 'CASO';
        $contract = $prefix === 'CNT';
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        $user = $request->user('web');
        $branch = $user->establishment_id;
        abort_unless($request->input('establishment_id') === $branch, 403);
        $request->validate([
            'id' => $edit ? 'required|integer|min:1' : 'prohibited',
            'prefix' => 'required|in:'.$prefix,
            'date_of_issue' => 'required|date_format:Y-m-d',
            'currency_type_id' => 'required|in:VES,USD',
            'customer_id' => 'required|integer|min:1',
            'customer_address_id' => 'nullable|integer|min:1',
            'seller_id' => 'nullable|integer|min:1',
            'sale_opportunity_id' => 'prohibited',
            'payments' => $opportunity ? 'prohibited' : 'present|array|max:0',
            'items' => 'required|array|min:1',
            'items.*' => 'array',
            'items.*.item_id' => 'required|integer|min:1',
            'items.*.warehouse_id' => 'nullable|integer|min:1',
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.item' => 'required|array',
            'items.*.id' => $edit ? 'nullable|integer|min:1' : 'prohibited',
        ]);
        if ($contract) {
            $request->validate([
                'quotation_id' => 'prohibited', 'preserve_existing_payments' => 'declined',
                'description' => ['nullable', 'string', 'not_regex:/[<>]/'],
                'shipping_address' => ['nullable', 'string', 'not_regex:/[<>]/'],
                'additional_information' => ['nullable', 'string', 'not_regex:/[<>]/'],
                'items.*.item.full_description' => ['nullable', 'string', 'not_regex:/[<>]/'],
                'prepayments' => 'prohibited', 'total_prepayment' => 'required|numeric|in:0',
                'delivery_date' => 'nullable|date_format:Y-m-d', 'date_of_due' => 'nullable|date_format:Y-m-d',
                'total' => 'required|numeric|min:0', 'items.*.total' => 'required|numeric|min:0',
                'items.*.unit_price' => 'required|numeric|min:0', 'items.*.contract_id' => 'prohibited',
                'items.*.item.description' => ['required', 'string', 'not_regex:/[<>]/'],
                'items.*.item.presentation.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
                'items.*.attributes.*.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
            ]);
        }
        if ($opportunity) {
            if ($edit) {
                $request->attributes->set('sabOpportunityUuid', $request->input('external_id'));
            }
            $request->validate([
                'files' => 'present|array|max:0', 'time_of_issue' => 'required|date_format:H:i:s',
                'detail' => 'nullable|string', 'observation' => 'nullable|string',
                'total' => 'required|numeric|min:0', 'items.*.total' => 'required|numeric|min:0',
                'items.*.unit_price' => 'required|numeric|min:0', 'items.*.sale_opportunity_id' => 'prohibited',
                'items.*.affectation_igv_type_id' => 'required|in:10,20,EXP',
                'items.*.item.description' => ['required', 'string', 'not_regex:/[<>]/'],
                'items.*.item.presentation.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
                'items.*.attributes.*.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
            ]);
        }
        $customer = self::customers()->findOrFail($request->input('customer_id'));
        if ($request->filled('customer_address_id')) {
            abort_unless($customer->addresses()->whereKey($request->input('customer_address_id'))->exists(), 422);
        }
        if ($request->filled('seller_id')) {
            $seller = $request->input('seller_id');
            abort_unless((int) $seller === $user->id || ($user->type === 'admin'
                && User::where('establishment_id', $branch)->where('type', 'seller')->whereKey($seller)->exists()), 403);
        }
        $items = $request->input('items');
        $ids = array_unique(array_column($items, 'item_id'));
        $products = Item::whereKey($ids);
        if ($opportunity || $contract) {
            $products->whereIsActive()->whereNotIsSet()
                ->where(fn ($query) => $query->where('unit_type_id', 'SERV')->orWhereHas('warehouses',
                    fn ($stocks) => $stocks->whereIn('warehouse_id', Warehouse::where('establishment_id', $branch)->select('id'))));
        }
        abort_unless($products->count() === count($ids), 422);
        $warehouses = Warehouse::where('establishment_id', $branch)->pluck('id')->all();
        foreach ($items as &$row) {
            if (isset($row['warehouse_id'])) {
                abort_unless(in_array((int) $row['warehouse_id'], $warehouses, true), 403);
            }
            if (isset($row['item']['id'])) {
                abort_unless($row['item']['id'] === $row['item_id'], 422);
            }
            unset($row['quotation_id'], $row['calculation_snapshot']);
            if ($opportunity || $contract) {
                unset($row['sale_opportunity_id'], $row['contract_id'], $row['id']);
            }
        }
        unset($row);
        $data = $request->except(['user_id','external_id','source','series','number','document_type_id','state_type_id',
            'filename','changed','customer','establishment','fiscal_environment','calculation_snapshot','terms_condition']);
        if (!$edit) {
            unset($data['id']);
        }
        $data['items'] = $items;
        if (!$opportunity && !$contract) {
            $data['preserve_existing_payments'] = true;
        }
        $request->replace($data);
    }
}
