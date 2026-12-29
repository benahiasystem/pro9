<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Cash, CashDocument, Item, PersonAddress, SaleNote};
use App\Support\Exact\{Decimal, SaleNoteBalance};
use App\Services\{SalesDocumentTypePolicy, SeriesResolver};
use Illuminate\Http\Request;
use Modules\Inventory\Models\Warehouse;

final class SabPwaSaleNotes
{
    public static function confirmCashSale(SaleNote $note, array $inputs): void
    {
        // ######## INICIO CALCULOS EXACTOS SAB ########
        $amounts = SaleNoteBalance::values($note, true);
        $total = Decimal::input($inputs['total'], 'total');
        abort_unless(Decimal::of($total)->isEqualTo(Decimal::represent($amounts['document_total']))
            && $amounts['total_difference']->isZero(), 422, 'Hay una diferencia entre el comprobante y el cobro.');
        // ######## FIN CALCULOS EXACTOS SAB ########
        $cash = Cash::where('user_id', $note->user_id)->where('state', true)->lockForUpdate()->firstOrFail();
        abort_unless(CashDocument::where('cash_id', $cash->id)->where('sale_note_id', $note->id)
            ->whereNull('document_id')->whereNull('quotation_id')->lockForUpdate()->first(), 403);
    }

    public static function allows(Request $request, array $pages): bool
    {
        $action = $request->method().' '.$request->route()->uri();
        if ($action === 'GET sale-notes/table/{table}' && $request->route('table') === 'items') {
            return $request->user('web')->establishment_id && in_array('sale-notes/create', $pages, true);
        }
        $confirm = $action === 'POST cash/cash_document' && $request->filled('sale_note_id');
        if (!$confirm && !in_array($action, ['POST sale-notes', 'GET sale-notes/record/{salenote}'], true)) {
            return false;
        }
        $user = $request->user('web');
        $branch = $user->establishment_id;
        abort_unless($branch && in_array('sale-notes/create', $pages, true), 403);
        if ($confirm || $request->isMethod('GET')) {
            $id = $confirm ? $request->input('sale_note_id') : $request->route('salenote');
            abort_unless(is_scalar($id) && preg_match('/^[1-9][0-9]{0,17}$/D', (string)$id), 422);
            $note = SaleNote::withoutEagerLoads()->whereTypeUser()->where('user_id', $user->id)
                ->where('establishment_id', $branch)->whereKey($id)->firstOrFail();
            $request->attributes->set('sabSaleNote', $note);
            if ($confirm) {
                abort_if($request->filled('document_id') || $request->filled('quotation_id')
                    || $request->input('require_existing_cash_link', true) !== true, 403);
                abort_unless(Cash::where('user_id', $user->id)->where('state', true)->exists(), 403);
                $request->replace(['document_id' => null, 'sale_note_id' => $id, 'require_existing_cash_link' => true]);
            }
            return true;
        }

        self::validateCashSale($request);
        return true;
    }

    public static function validateCashSale(Request $request, bool $hotel = false): void
    {
        $user = $request->user('web');
        $branch = $user->establishment_id;
        abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles()
            && $request->input('establishment_id') === $branch && $request->input('source_module') === ($hotel ? 'HOTEL' : 'WEB')
            && $request->input('payment_condition_id') === '01' && $request->input('id') === null
            && Cash::where('user_id', $user->id)->where('state', true)->exists(), 403);
        // ######## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        if ($request->has('document_type_id')) {
            abort_unless(is_string($request->input('document_type_id')), 422);
            SalesDocumentTypePolicy::assertAllowedForFlow($request->input('document_type_id'), [SalesDocumentTypePolicy::SALE_NOTE]);
        }
        $request->validate([
            'prefix' => 'required|in:NV', 'date_of_issue' => 'required|date_format:Y-m-d',
            'time_of_issue' => 'required|date_format:H:i:s', 'due_date' => 'required|date_format:Y-m-d',
            'currency_type_id' => 'required|in:VES,USD',
            'total_prepayment' => 'required|numeric|in:0',
            'series_id' => 'required|integer|min:1', 'customer_id' => 'required|integer|min:1',
            'payments.*.payment_method_type_id' => 'required|string|in:01',
            'seller_id' => 'nullable|integer|in:'.$user->id, 'total' => 'required|numeric|gt:0',
            'paid' => 'accepted', 'actions' => 'array:format_pdf', 'actions.format_pdf' => 'required|in:a4,a5,ticket',
            'payments.*' => 'array:id,document_id,date_of_payment,payment_method_type_id,reference,payment_destination_id,payment,payment_received,filename,temp_path,file_list,original_amount,financial_intermediation,collection_kind,currency_type_id,exchange_rate,tendered_amount,quoted_tax_amount'.($hotel ? ',operation_key' : ''),
            'payments.*.reference' => ['nullable', 'string', 'max:255', 'not_regex:/[<>]/'],
            'payments.*.payment' => 'required|numeric|gt:0', 'payments.*.original_amount' => 'required|numeric|gt:0',
            'additional_information' => ['nullable', 'string', 'max:2000', 'not_regex:/[<>]/'],
            'observation' => ['nullable', 'string', 'max:2000', 'not_regex:/[<>]/'],
            'terms_condition' => ['nullable', 'string', 'max:2000', 'not_regex:/[<>]/'],
            'consigned_id' => 'nullable|integer|min:1', 'consigned_address_id' => 'nullable|integer|min:1|required_with:consigned_id',
            'items' => 'required|array|min:1|max:200', 'items.*.item_id' => 'required|integer|min:1',
            'items.*.item.id' => 'required|integer|min:1', 'items.*.warehouse_id' => 'nullable|integer|min:1',
            'items.*.quantity' => 'required|numeric|gt:0', 'items.*.unit_price' => 'required|numeric|gte:0',
            'items.*.record_id' => 'prohibited', 'items.*.sale_note_id' => 'prohibited',
            'items.*.document_item_id' => 'prohibited', 'items.*.sale_note_item_id' => 'prohibited',
            'items.*.item.description' => ['required', 'string', 'not_regex:/[<>]/'],
            'items.*.name_product_pdf' => ['nullable', 'string', 'not_regex:/[<>]/'],
            'payments' => 'required|array|min:1|max:50',
            'payments.*.payment_destination_id' => 'required|in:cash', 'payments.*.payment_received' => 'accepted',
            'payments.*.id' => 'prohibited', 'payments.*.document_id' => 'prohibited',
            'payments.*.sale_note_id' => 'prohibited', 'payments.*.filename' => 'prohibited',
            'payments.*.temp_path' => 'prohibited', 'payments.*.file_list' => 'prohibited',
        ]);
        abort_unless(app(SeriesResolver::class)->usableQuery($branch)->where('document_type_id', SalesDocumentTypePolicy::SALE_NOTE)
            ->whereKey($request->input('series_id'))->exists(), 403);
        // ######## FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
        SabPwaQuotations::customers()->findOrFail($request->input('customer_id'));
        if ($request->filled('consigned_id') || $request->filled('consigned_address_id')) {
            $address = PersonAddress::where('person_id', $request->input('customer_id'))
                ->where('consigned_id', $request->input('consigned_id'))->findOrFail($request->input('consigned_address_id'));
            abort_unless($request->filled('consigned_id') && $address->address === $request->input('consigned_address')
                && $address->district_id === $request->input('consigned_ubigeo'), 403);
        } else {
            abort_if($request->filled('consigned_address') || $request->filled('consigned_ubigeo'), 403);
        }
        $warehouses = Warehouse::where('establishment_id', $branch)->pluck('id')->all();
        $lines = $request->input('items');
        abort_unless(array_is_list($lines) && array_is_list($request->input('payments')), 422);
        $ids = array_unique(array_column($lines, 'item_id'));
        abort_unless($warehouses && Item::whereKey($ids)->whereIsActive()->where(fn ($q) => $q->whereWarehouse())->count() === count($ids), 403);
        foreach ($lines as $line) {
            abort_unless($line['item_id'] === $line['item']['id'], 422, 'El artículo difiere de la partida.');
            abort_if(isset($line['warehouse_id']) && !in_array((int)$line['warehouse_id'], $warehouses, true), 403);
        }
        $fields = [
            'id', 'series_id', 'prefix', 'establishment_id', 'due_date', 'date_of_issue', 'time_of_issue',
            'customer_id', 'currency_type_id', 'purchase_order', 'payment_condition_id', 'exchange_rate_sale',
            'total_prepayment', 'total_charge', 'total_discount', 'total_exportation', 'total_free', 'total_taxed',
            'total_unaffected', 'total_exonerated', 'total_igv', 'total_base_other_taxes', 'total_other_taxes',
            'total_taxes', 'total_value', 'subtotal', 'total_igv_free', 'total', 'total_payable',
            'calculation_snapshot', 'settlement_adjustment', 'operation_type_id', 'items', 'charges', 'discounts',
            'attributes', 'guides', 'payments', 'additional_information', 'actions', 'payment_method_type_id',
            'paid', 'observation', 'terms_condition', 'source_module', 'financial_intermediation',
            'exchange_rate_source', 'sales_rate_claim_id', '_salesRateDate', 'exchange_rate_date',
            'consigned_id', 'consigned_address_id', 'consigned_address', 'consigned_ubigeo',
        ];
        if ($hotel) {
            $request->validate(['payments.0.operation_key' => 'required|uuid']);
            $fields[] = 'hotel_rent_id';
            $fields[] = 'hotel';
            $fields[] = 'hotel_data_persons';
            $fields[] = 'date_of_due';
            $fields[] = 'delivery_date';
        }
        $inactive = ['apply_concurrency', 'type_period', 'quantity_period', 'automatic_date_of_issue',
            'enabled_concurrency', 'license_plate', 'fee', 'custom_fields_data', 'preserve_existing_payments'];
        abort_if(array_diff(array_keys($request->all()), $fields, $inactive, ['document_type_id']), 403);
        foreach (['guides','attributes','charges','discounts','purchase_order','payment_method_type_id'] as $field) {
            abort_if(!empty($request->input($field)), 403);
        }
        foreach ($inactive as $field) {
            abort_unless(in_array($request->input($field), [null, false, 0, '', []], true), 403);
        }
        $request->replace($request->only($fields) + ['id' => null, 'fee' => []]);
        $request->attributes->set('sabPwaCashNote', true);
    }
}
