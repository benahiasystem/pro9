<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Item, Person, Purchase, Warehouse};
use App\Models\Tenant\Catalogs\DocumentType;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SabPwaPurchases
{
    public static function visible(Request $request)
    {
        return Purchase::withoutEagerLoads()->whereTypeUser()
            ->where('establishment_id', $request->user('web')->establishment_id)
            ->whereIn('supplier_id', Person::whereType('suppliers')->whereIsEnabled()->select('id'));
    }

    public static function authorizeRead(Request $request, array $pages): void
    {
        self::authorizeForm($request, $pages, false);
        $key = $request->route('document') ?? $request->route('id');
        abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $key), 404);
        self::visible($request)->whereKey($key)->firstOrFail();
    }

    private static function authorizeForm(Request $request, array $pages, bool $creating): void
    {
        $user = $request->user('web');
        abort_unless($user->establishment_id && in_array('purchases/create', $pages, true) && $user->canAccessSuppliers(true), 403);
        if (!$creating) {
            abort_unless($user->edit_purchase && in_array('purchases', $pages, true), 403);
        }
    }

    public static function handle(Request $request, array $pages, callable $next)
    {
        $creating = $request->route()->uri() === 'purchases';
        self::authorizeForm($request, $pages, $creating);
        $branch = $request->user('web')->establishment_id;
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
        abort_unless($request->input('establishment_id') === $branch, 403);

        return DB::connection('tenant')->transaction(function () use ($request, $next, $creating, $branch) {
            $data = $request->validate([
                'id' => $creating ? 'prohibited' : 'required|integer|min:1',
                'user_id' => 'prohibited', 'state_type_id' => 'prohibited', 'external_id' => 'prohibited',
                'purchase_order_id' => 'prohibited', 'purchase_quotation_id' => 'prohibited',
                'additional_data' => 'prohibited',
                'supplier_id' => 'required|integer|min:1', 'customer_id' => 'prohibited',
                'series' => 'required|string|regex:/^[A-Z0-9]{1,4}$/D',
                'number' => 'required|digits_between:1,12|gt:0',
                'document_type_id' => 'required|string|size:2', 'payment_condition_id' => 'required|in:01',
                'date_of_issue' => 'required|date_format:Y-m-d', 'date_of_due' => 'required|date_format:Y-m-d|after_or_equal:date_of_issue',
                'time_of_issue' => 'required|date_format:H:i:s', 'currency_type_id' => 'required|in:VES,USD',
                'exchange_rate_sale' => 'required|numeric|gt:0', 'total' => 'required|numeric|gt:0',
                'total_prepayment' => 'required|numeric|in:0', 'fee' => 'present|array|max:0',
                'payments' => 'present|array|max:0', 'has_payment' => 'required|boolean|declined',
                'prepayments' => 'prohibited', 'discounts' => 'prohibited', 'charges' => 'prohibited',
                'guides' => 'prohibited', 'attributes' => 'prohibited',
                'observation' => ['nullable','string','max:1500','not_regex:/[<>]/'],
                'items' => 'required|array|min:1|max:200', 'items.*' => 'required|array',
                'items.*.item_id' => 'required|integer|min:1', 'items.*.item.id' => 'required|integer|min:1',
                'items.*.quantity' => 'required|numeric|gt:0', 'items.*.unit_price' => 'required|numeric|gt:0',
                'items.*.total' => 'required|numeric|gt:0', 'items.*.warehouse_id' => 'required|integer|min:1',
                'items.*.affectation_igv_type_id' => 'required|in:10,20',
                'items.*.name_product_pdf' => ['nullable','string','not_regex:/[<>]/'],
                'items.*.item.presentation' => 'prohibited', 'items.*.lots' => 'prohibited',
                'items.*.lot_code' => 'prohibited', 'items.*.item_lot_group_id' => 'prohibited',
                'items.*.discounts' => 'prohibited', 'items.*.charges' => 'prohibited',
                'items.*.attributes' => 'prohibited',
            ]);
            DocumentType::DocumentsActiveToPurchase()->findOrFail($data['document_type_id']);
            Person::whereType('suppliers')->whereIsEnabled()->findOrFail($data['supplier_id']);
            $document = null;
            if (!$creating) {
                $document = self::visible($request)->where('state_type_id', '01')->lockForUpdate()->findOrFail($data['id']);
                abort_if((array)$document->charges || (array)$document->discounts || (array)$document->guides
                    || (array)$document->prepayments || $document->customer_id, 403);
                abort_if($document->purchase_order_id || $document->purchase_payments()->exists()
                    || $document->fee()->exists() || $document->purchaseSupplies()->exists(), 403);
                foreach (['series','number','supplier_id','currency_type_id','document_type_id','date_of_issue'] as $key) {
                    abort_unless((string)$data[$key] === (string)$document->getRawOriginal($key), 403);
                }
            }
            // Keep the supplier key and its issued number unique across concurrent PWA submissions.
            Person::whereKey($data['supplier_id'])->lockForUpdate()->firstOrFail();
            $duplicate = Purchase::withoutEagerLoads()->where('supplier_id', $data['supplier_id'])
                ->where('document_type_id', $data['document_type_id'])->where('series', $data['series'])->where('number', $data['number']);
            if ($document) {
                $duplicate->where('id','<>',$document->id);
            }
            abort_if($duplicate->exists(), 409);
            $warehouse = Warehouse::where('establishment_id', $branch)->firstOrFail();
            $lines = self::lines($request->input('items'), $document, $warehouse);
            $total = Decimal::input($data['total'], 'total', 2, 10);
            $header = $request->only('establishment_id','document_type_id','series','number','date_of_issue','time_of_issue',
                'date_of_due','supplier_id','currency_type_id','exchange_rate_sale','payment_condition_id','total_prepayment',
                'payments','fee','guides','charges','discounts','attributes','observation','total');
            $request->replace(['id' => $document?->id, 'items' => $lines] + $header);
            $response = $next($request);
            if (!$response->isSuccessful()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException($response);
            }
            $result = $response->getData(true);
            abort_unless($result['success'] ?? false, 422);
            $saved = self::visible($request)->findOrFail($result['data']['id']);
            if (!Decimal::of(Decimal::represent($saved->exactValue('total'), 2))->isEqualTo($total)) {
                throw ValidationException::withMessages(['total' => 'El total no coincide con las partidas de compra.']);
            }
            return $response;
        });
    }

    private static function lines(array $rows, ?Purchase $document, Warehouse $warehouse): array
    {
        abort_unless(array_is_list($rows), 422);
        $ids = array_unique(array_column($rows, 'item_id'));
        $items = Item::whereIsActive()->whereNotIsSet()->whereKey($ids)
            ->where(fn ($q) => $q->where('unit_type_id', Item::SERVICE_UNIT_TYPE)
                ->orWhereHas('warehouses', fn ($stock)=>$stock->where('warehouse_id', $warehouse->id)))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $previous = $document ? $document->items()->withoutEagerLoads()->lockForUpdate()->get()->keyBy('id') : collect();
        $lines = [];
        foreach ($rows as $row) {
            abort_unless($row['warehouse_id'] === $warehouse->id, 403);
            $item = $items->get($row['item_id']);
            abort_unless($item && $row['item']['id'] === $item->id && !$item->lots_enabled && !$item->series_enabled, 422);
            foreach (['is_supply','update_price','update_date_of_due','update_purchase_price'] as $flag) {
                abort_if(!empty($row[$flag]), 422);
            }
            $line = array_intersect_key($row, array_flip(['item_id','warehouse_id','quantity','unit_price','affectation_igv_type_id',
                'price_type_id','quantity_input','price_input','unit_value','total_base_igv','percentage_igv','total_igv',
                'total_value','total_discount','total_charge','total_taxes','total_other_taxes','total_base_other_taxes',
                'percentage_other_taxes','total','charges','discounts','attributes','name_product_pdf']));
            if (isset($row['id'])) {
                abort_unless(is_int($row['id']) && $previous->has($row['id']) && $previous[$row['id']]->item_id === $item->id, 422);
                $line['id'] = $row['id'];
                $prior = $previous[$row['id']];
                abort_unless($prior->warehouse_id === $warehouse->id && !$prior->item_lot_group_id
                    && !(array)$prior->charges && !(array)$prior->discounts && !(array)$prior->attributes
                    && !$prior->lots()->exists() && empty($prior->item->presentation->quantity_unit), 403);
                $previous->forget($row['id']);
            }
            $line['item'] = ['id'=>$item->id, 'description'=>$item->description, 'internal_id'=>$item->internal_id,
                'unit_type_id'=>$item->unit_type_id, 'currency_type_id'=>$item->currency_type_id, 'presentation'=>[],
                'unit_price'=>$row['unit_price'], 'lots_enabled'=>false, 'series_enabled'=>false, 'is_set'=>false];
            if (isset($prior)) {
                $line['item'] = $prior->item;
                $line['attributes'] = $prior->attributes;
                $line['charges'] = $prior->charges;
                $line['discounts'] = $prior->discounts;
                $line['name_product_pdf'] = $prior->name_product_pdf;
                if (empty($line['price_input'])) unset($line['price_input']);
                if (empty($line['quantity_input'])) unset($line['quantity_input']);
                unset($prior);
            }
            $lines[] = $line;
        }
        abort_unless($previous->isEmpty(), 422);
        return $lines;
    }
}
