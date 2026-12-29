<?php

namespace App\Http\Middleware;

use App\Models\Tenant\{Cash, Company, Document, DocumentPayment, Item, Series};
use Illuminate\Http\Request;
use Modules\Inventory\Models\Warehouse;

/** The original POS posts the invoice and then confirms the existing cash link. */
final class SabPwaInvoices
{
    public static function allows(Request $request, array $pages): bool
    {
        if ($request->isMethod('GET') && $request->route()->uri() === 'documents/note/record/{document}') {
            abort_unless(in_array('documents/create', $pages, true), 403);
            self::originalInvoice($request, $request->route('document'));
            return true;
        }
        if ($request->isMethod('GET') && in_array('documents/create', $pages, true)) {
            return $request->route()->uri() === 'documents/locked_emission'
                || ($request->route()->uri() === 'documents/table/{table}' && $request->route('table') === 'items');
        }
        if (!$request->isMethod('POST') || !in_array($request->route()->uri(), ['documents', 'cash/cash_document'], true)) {
            return false;
        }
        $user = $request->user('web');
        $branch = $user->establishment_id;
        abort_unless($branch && array_intersect(['pos', 'pos/garage', 'documents/create'], $pages)
            && Company::active()->fiscal_emission_mode === 'free_form'
            && Cash::where('user_id', $user->id)->where('state', true)->exists(), 403);

        if ($request->route()->uri() === 'cash/cash_document') {
            // The invoice form omits the POS flag. Only confirm an existing link in either flow.
            if (!$request->has('require_existing_cash_link')) {
                $request->merge(['require_existing_cash_link' => true]);
            }
            abort_unless($request->input('require_existing_cash_link') === true && !$request->filled('sale_note_id')
                && !$request->filled('quotation_id'), 403);
            $request->validate(['document_id' => 'required|integer|min:1']);
            abort_unless(Document::where('user_id', $user->id)->where('establishment_id', $branch)
                ->where('document_type_id', '01')->whereKey($request->input('document_id'))->exists(), 403);
            return true;
        }

        if (in_array($request->input('document_type_id'), ['07','08'], true)) {
            abort_unless(in_array('documents/create', $pages, true), 403);
            self::validateAdjustment($request);
            return true;
        }
        abort_unless(in_array($request->input('establishment_id'), [$branch, (string) $branch], true)
            && $request->input('document_type_id') === '01' && $request->input('number') === '#', 403);
        // Do not accept references to orders, existing receipts, or other issuance channels.
        $fields = [
            'establishment_id', 'document_type_id', 'series_id', 'prefix', 'number', 'date_of_issue', 'time_of_issue',
            'customer_id', 'currency_type_id', 'purchase_order', 'exchange_rate_sale', 'total_prepayment', 'total_charge',
            'total_discount', 'total_exportation', 'total_taxed', 'total_exonerated', 'total_base_other_taxes',
            'total_other_taxes', 'total_taxes', 'total_value', 'total_igv', 'total', 'subtotal', 'operation_type_id',
            'date_of_due', 'items', 'charges', 'discounts', 'attributes', 'guides', 'payments', 'hotel',
            'additional_information', 'actions', 'reference_data', 'exchange_rate_source', 'total_payable',
            'settlement_adjustment', 'calculation_snapshot', 'sales_rate_claim_id', '_salesRateDate',
            'exchange_rate_date', 'expected_calculation',
        ];
        if ($request->input('source_module') === 'WEB') {
            abort_unless(in_array('documents/create', $pages, true)
                && in_array($request->input('seller_id'), [$user->id, (string) $user->id], true)
                && $request->input('payment_condition_id') === '01', 403);
            $empty = [
                'is_itinerant', 'third_party_id', 'prepayments', 'legends', 'plate_number', 'has_prepayment',
                'affectation_type_prepayment', 'transport', 'customer_address_id', 'pending_amount_prepayment',
                'payment_method_type_id', 'terms_condition', 'fee', 'total_pending_payment', 'quotation_id',
                'worker_full_name_tips', 'total_tips', 'consigned_id', 'consigned_address_id', 'consigned_address',
                'consigned_ubigeo', 'custom_fields_data', 'financial_intermediation',
            ];
            foreach ($empty as $key) {
                abort_unless(in_array($request->input($key), [null, false, [], 0, ''], true), 403);
            }
            $fields = array_merge($fields, $empty, ['source_module', 'seller_id', 'payment_condition_id',
                'show_terms_condition', 'fiscal_data']);
        } else {
            abort_unless(array_intersect(['pos', 'pos/garage'], $pages), 403);
        }
        abort_if(array_diff(array_keys($request->all()), $fields), 403);
        $request->validate([
            'fiscal_data' => 'array:special_tax_regime_id', 'fiscal_data.special_tax_regime_id' => 'prohibited',
            'show_terms_condition' => 'boolean', 'items.*.document_item_id' => 'prohibited',
            'payments.*.filename' => 'prohibited', 'payments.*.temp_path' => 'prohibited',
            'payments.*.file_list' => 'prohibited', 'payments.*.payment_received' => 'accepted_if:source_module,WEB',
            'series_id' => 'required|integer|min:1', 'customer_id' => 'required|integer|min:1',
            'expected_calculation' => 'required|array', 'expected_calculation.items' => 'required|array',
            'expected_calculation.payments' => 'required|array', 'expected_calculation.totals' => 'required|array',
            'operation_type_id' => 'required|in:0101', 'actions' => 'array:format_pdf',
            'actions.format_pdf' => 'nullable|in:a4,a5,ticket', 'hotel' => 'prohibited',
            'items' => 'required|array|min:1', 'items.*.item_id' => 'required|integer|min:1',
            'items.*.item.id' => 'required|integer|min:1', 'items.*.warehouse_id' => 'nullable|integer|min:1',
            'items.*.quantity' => 'required|numeric|gt:0', 'items.*.record_id' => 'prohibited',
            'payments' => 'required|array|min:1', 'payments.*.operation_key' => 'required|uuid|distinct',
            'payments.*' => 'array:id,document_id,sale_note_id,date_of_payment,payment_method_type_id,payment_destination_id,reference,payment,financial_intermediation,currency_type_id,exchange_rate,operation_key,original_amount,tendered_amount,collection_kind,quoted_tax_amount,filename,temp_path,file_list,payment_received',
            'payments.*.payment_destination_id' => 'required|in:cash', 'payments.*.id' => 'prohibited',
            'payments.*.receipt_parent_id' => 'prohibited', 'payments.*.document_id' => 'prohibited',
            'payments.*.sale_note_id' => 'prohibited', 'payments.*.quotation_id' => 'prohibited',
        ]);
        $series = Series::where('establishment_id', $branch)->where('document_type_id', '01')
            ->find($request->input('series_id'));
        abort_unless($series, 403);
        if ($series->contingency) {
            abort_unless($request->input('source_module') === 'WEB' && in_array('contingencies/create', $pages, true), 403);
        }
        abort_unless(SabPwaQuotations::customers()->whereKey($request->input('customer_id'))->exists(), 403);
        $warehouses = Warehouse::where('establishment_id', $branch)->pluck('id')->all();
        abort_unless($warehouses, 403);
        $items = $request->input('items');
        foreach ($items as $row) {
            abort_unless((int) $row['item_id'] === (int) $row['item']['id'], 422);
            if (isset($row['warehouse_id'])) abort_unless(in_array((int) $row['warehouse_id'], $warehouses, true), 403);
        }
        $ids = array_unique(array_column($items, 'item_id'));
        abort_unless(Item::whereKey($ids)->whereIsActive()->where(fn ($q) => $q->whereWarehouse())->count() === count($ids), 403);
        abort_if(DocumentPayment::whereIn('operation_key', array_column($request->input('payments'), 'operation_key'))->exists(), 409);
        return true;
    }

    private static function originalInvoice(Request $request, $id): Document
    {
        abort_unless(is_scalar($id) && preg_match('/^[1-9][0-9]{0,17}$/D', (string)$id), 404);
        return Document::withoutEagerLoads()->whereTypeUser()->where('document_type_id', '01')
            ->where('establishment_id', $request->user('web')->establishment_id)->findOrFail($id);
    }

    private static function validateAdjustment(Request $request): void
    {
        abort_unless($request->filled('affected_document_id'), 403);
        $invoice = self::originalInvoice($request, $request->input('affected_document_id'));
        abort_unless($invoice->fiscal_emission_mode === 'free_form'
            && $request->input('number') === '#' && $request->input('operation_type_id') === '0101'
            && $request->input('establishment_id') === $invoice->establishment_id
            && $request->input('customer_id') === $invoice->customer_id
            && $request->input('currency_type_id') === $invoice->currency_type_id, 403);
        $fields = [
            'note_creation_key','document_type_id','note_credit_or_debit_type_id','note_description','series_id',
            'number','date_of_issue','time_of_issue','establishment_id','customer_id','currency_type_id',
            'exchange_rate_sale','exchange_rate_source','exchange_rate_date','affected_document_id','operation_type_id',
            'items','payments','fee','payment_condition_id','actions','total_taxed','total_igv','total_taxes',
            'total_value','total','sales_rate_claim_id','_salesRateDate',
        ];
        abort_if(array_diff(array_keys($request->all()), $fields), 403);
        $request->validate([
            'note_creation_key' => 'required|uuid', 'note_description' => ['required','string','max:255','not_regex:/[<>]/'],
            'note_credit_or_debit_type_id' => 'required|string|size:2', 'series_id' => 'required|integer|min:1',
            'date_of_issue' => 'required|date_format:Y-m-d', 'time_of_issue' => 'required|date_format:H:i:s',
            'actions' => 'required|array:format_pdf', 'actions.format_pdf' => 'required|in:a4',
            'payments' => 'present|array|max:0', 'fee' => 'present|array|max:0',
            'items' => 'present|array|max:300',
            'items.*' => 'array:affected_document_item_id,quantity,adjustment_amount,serial_ids,lot_returns,item_id,item,adjustment_amount_exact',
            'items.*.affected_document_item_id' => 'nullable|integer|min:1|distinct',
            'items.*.quantity' => 'required|numeric|gt:0', 'items.*.adjustment_amount' => 'nullable|numeric|min:0',
            'items.*.serial_ids' => 'nullable|array', 'items.*.serial_ids.*' => 'integer|min:1|distinct',
            'items.*.lot_returns' => 'nullable|array', 'items.*.lot_returns.*' => 'array:id,compromise_quantity',
        ]);
        abort_unless(app(\App\Services\SeriesResolver::class)->usableQuery($invoice->establishment_id)
            ->where('document_type_id', $request->input('document_type_id'))->whereKey($request->input('series_id'))->exists(), 403);
        $existing = \App\Models\Tenant\Note::where('creation_key', $request->input('note_creation_key'))->first();
        abort_if($existing && ($existing->affected_document_id !== $invoice->id
            || $existing->document->user_id !== $request->user('web')->id), 403);
        foreach ($request->input('items') as $row) {
            abort_unless(!empty($row['affected_document_item_id']) && $invoice->items()
                ->whereKey($row['affected_document_item_id'])->exists(), 403);
            abort_if(!empty($row['item']) || !empty($row['item_id']), 422);
        }
    }
}
