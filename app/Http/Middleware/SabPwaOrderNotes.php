<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Item;
use App\Models\Tenant\Warehouse;
use Illuminate\Http\Request;
use Modules\Order\Models\OrderNote;

final class SabPwaOrderNotes
{
    public static function visible(Request $request)
    {
        return OrderNote::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->whereIn('customer_id', SabPwaQuotations::customers()->select('id'));
    }

    public static function validateForm(Request $request, bool $editing): void
    {
        $branch = $request->user('web')->establishment_id;
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $branch, 403);
        $payments = $editing ? 'additional_prepayments' : 'prepayments';
        $request->validate([
            'id' => $editing ? 'required|integer|min:1' : 'prohibited', 'quotation_id' => 'prohibited', 'prefix' => 'required|in:PD',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'delivery_date' => 'nullable|date_format:Y-m-d', 'date_of_due' => 'nullable|date_format:Y-m-d',
            'currency_type_id' => 'required|in:VES,USD', 'customer_id' => 'required|integer|min:1',
            'total' => 'required|numeric|min:0', $payments => 'present|array',
            ($editing ? 'prepayments' : 'additional_prepayments') => 'prohibited',
            'previous_prepayment_count' => $editing ? 'required|integer|min:0' : 'prohibited',
            "$payments.*" => 'array', "$payments.*.id" => 'prohibited',
            "$payments.*.date_of_payment" => 'required|date_format:Y-m-d',
            "$payments.*.payment_method_type_id" => 'required|string|max:20',
            "$payments.*.payment" => 'required|numeric|gt:0',
            "$payments.*.original_amount" => 'required|numeric|gt:0',
            "$payments.*.reference" => ['nullable', 'string', 'max:255', 'not_regex:/[<>]/'],
            'total_prepayment' => 'required|numeric|in:0',
            'items' => 'required|array|min:1', 'items.*' => 'array',
            'items.*.item_id' => 'required|integer|min:1', 'items.*.item.id' => 'required|integer|min:1',
            'items.*.warehouse_id' => 'nullable|integer|min:1', 'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.unit_price' => 'required|numeric|min:0', 'items.*.total' => 'required|numeric|min:0',
            'items.*.item.description' => ['required', 'string', 'not_regex:/[<>]/'],
            'items.*.name_product_pdf' => ['nullable', 'string', 'not_regex:/[<>]/'],
            'items.*.item.presentation.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
            'items.*.attributes.*.description' => ['nullable', 'string', 'not_regex:/[<>]/'],
        ]);
        if ($editing) {
            $order = self::visible($request)->where('state_type_id', '01')->findOrFail($request->input('id'));
            abort_if($order->quotation_id, 403);
            $request->attributes->set('sabOrderExternalId', $order->external_id);
        }
        SabPwaQuotations::customers()->findOrFail($request->input('customer_id'));
        $warehouse = Warehouse::where('establishment_id', $branch)->firstOrFail();
        $rows = $request->input('items');
        $ids = array_unique(array_column($rows, 'item_id'));
        $products = Item::whereKey($ids)->whereIsActive()->whereNotIsSet()
            ->where(fn ($query) => $query->where('unit_type_id', Item::SERVICE_UNIT_TYPE)
                ->orWhereHas('warehouses', fn ($stocks) => $stocks->where('warehouse_id', $warehouse->id)))
            ->get()->keyBy('id');
        abort_unless($products->count() === count($ids), 422);
        foreach ($rows as &$row) {
            abort_unless($row['item']['id'] === $row['item_id'], 422);
            abort_if(isset($row['warehouse_id']) && (int) $row['warehouse_id'] !== $warehouse->id, 403);
            if (!$editing) {
                unset($row['id'], $row['record_id']);
            }
            unset($row['order_note_id'], $row['calculation_snapshot']);
        }
        unset($row);
        $data = $request->except(['id', 'user_id', 'external_id', 'state_type_id', 'filename', 'customer',
            'establishment', 'fiscal_environment', 'quotation_id', 'calculation_snapshot']);
        if ($editing) {
            $data['id'] = $order->id;
        }
        $data['items'] = $rows;
        $request->replace($data);
    }
}
