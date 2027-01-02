<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Models\Tenant\Catalogs\OperationType;
use App\Models\Tenant\Catalogs\UnitType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Explicit read projections. Raw PostgreSQL numeric columns stay decimal strings.
 * Tables and columns are server constants, never request parameters.
 */
final class DirectoryController extends Endpoint
{
    // Table, public columns, optional active flag or branch restriction.
    public const RESOURCES = [
        'establishments' => ['establishments', 'id code description address email telephone country_id department_id province_id district_id', 'establishment'],
        'series' => ['series', 'id establishment_id document_type_id number contingency dedicated in_use', 'branch'],
        'warehouses' => ['warehouses', 'id establishment_id description', 'branch'],
        'users' => ['users', 'id name type establishment_id active', 'branch'],
        'bank-accounts' => ['bank_accounts', 'id bank_id description currency_type_id status establishment_id show_in_documents', 'shared'],
        'catalogs/banks' => ['banks', 'id description', 'active'],
        'categories' => ['categories', 'id name'],
        'price-labels' => ['price_labels', 'id label position is_active is_default'],
        'brands' => ['brands', 'id name'],
        'drivers' => ['drivers', 'id name identity_document_type_id number license telephone is_default is_active'],
        'dispatchers' => ['dispatchers', 'id name identity_document_type_id number address number_mtc is_default is_active'],
        'transports' => ['transports', 'id plate_number model brand tuc is_default is_active'],
        'expense-types' => ['expense_types', 'id description'],
        'expense-reasons' => ['expense_reasons', 'id description'],
        'expense-method-types' => ['expense_method_types', 'id description'],
        'income-types' => ['income_types', 'id description'],
        'income-reasons' => ['income_reasons', 'id description'],
        'catalogs/document-types' => ['cat_document_types', 'id short description', 'active'],
        'catalogs/identity-document-types' => ['cat_identity_document_types', 'id description', 'active'],
        'catalogs/affectation-igv-types' => ['cat_affectation_igv_types', 'id description', 'active'],
        'catalogs/operation-types' => ['cat_operation_types', 'id description', 'operation'],
        'catalogs/credit-note-types' => ['cat_note_credit_types', 'id description', 'active'],
        'catalogs/debit-note-types' => ['cat_note_debit_types', 'id description', 'active'],
        'catalogs/price-types' => ['cat_price_types', 'id description', 'active'],
        'catalogs/charge-discount-types' => ['cat_charge_discount_types', 'id description type', 'active'],
        'catalogs/currency-types' => ['cat_currency_types', 'id description symbol', 'active'],
        'catalogs/unit-types' => ['cat_unit_types', 'id description symbol', 'unit'],
        'catalogs/attribute-types' => ['cat_attribute_types', 'id description', 'active'],
        'catalogs/devolution-reasons' => ['devolution_reasons', 'id description'],
        'catalogs/periods' => ['cat_periods', 'id name period', 'active'],
        'catalogs/state-types' => ['state_types', 'id description'],
        'catalogs/payment-method-types' => ['payment_method_types', 'id description collection_kind currency_type_id is_cash is_credit', 'is_active'],
        'payment-method-types' => ['payment_method_types', 'id description collection_kind currency_type_id is_cash is_credit is_active'],
        'catalogs/payment-conditions' => ['payment_conditions', 'id name days', 'is_active'],
        'catalogs/transfer-reason-types' => ['cat_transfer_reason_types', 'id description discount_stock', 'active'],
        'catalogs/transport-mode-types' => ['cat_transport_mode_types', 'id description', 'active'],
        'catalogs/related-document-types'=>['cat_related_documents_types','id description','optional'],
        'catalogs/person-types'=>['person_types','id description price_label_id'],
        'catalogs/countries' => ['countries', 'id description', 'active'],
        'catalogs/departments' => ['departments', 'id description', 'active'],
        'catalogs/provinces' => ['provinces', 'id department_id description', 'active'],
        'catalogs/districts' => ['districts', 'id province_id description', 'active'],
        'catalogs/price-labels' => ['price_labels', 'id label position is_default', 'is_active'],
        'catalogs/inventory-transactions' => ['inventory_transactions', 'id name type'],
        'catalogs/iva-rate-types' => ['cat_iva_rate_types', 'id description percentage tax_kind'],
        'customers'=>['persons','id identity_document_type_id number name country_id','customer'],
        'products'=>['items','id internal_id description unit_type_id currency_type_id sale_unit_price','merchandise'],
        'inventory/stock' => ['item_warehouse', 'id warehouse_id item_id stock', 'warehouse'],
        'inventory/kardex' => ['inventory_kardex', 'id date_of_issue warehouse_id item_id quantity inventory_kardexable_id inventory_kardexable_type', 'warehouse'],
        'inventory/transfers' => ['inventories_transfer', 'id series number warehouse_id warehouse_destination_id quantity', 'branch'],
        'inventory/devolution-reasons' => ['devolution_reasons', 'id description'],
        'inventory/devolutions' => ['devolutions', 'id date_of_issue establishment_id state_type_id devolution_reason_id', 'branch'],
        'item-lots' => ['item_lots', 'id series date item_id warehouse_id has_sale state', 'warehouse'],
        'item-lots-groups' => ['item_lots_group', 'id item_id code date_of_due quantity', 'product'],
        'documents/notes' => ['documents','id document_type_id date_of_issue series number currency_type_id customer_id total state_type_id','note'],
        'inventory/transactions' => ['inventories', 'id date_of_issue item_id warehouse_id warehouse_destination_id quantity inventory_transaction_id description', 'warehouse'],
        'inventory/returns' => ['devolutions', 'id date_of_issue establishment_id state_type_id devolution_reason_id', 'branch'],
        'purchases' => ['purchases', 'id series number document_type_id date_of_issue currency_type_id supplier_id total state_type_id', 'branch'],
        'sale-notes' => ['sale_notes', 'id series number date_of_issue customer_id currency_type_id total state_type_id', 'branch'],
        'quotations' => ['quotations', 'id prefix date_of_issue customer_id currency_type_id total state_type_id', 'branch'],
        'order-notes' => ['order_notes', 'id prefix date_of_issue customer_id currency_type_id total state_type_id', 'branch'],
        'documents' => ['documents', 'id document_type_id date_of_issue series number currency_type_id customer_id total state_type_id', 'branch'],
        'expenses' => ['expenses', 'id date_of_issue number expense_type_id expense_reason_id currency_type_id total state_type_id', 'branch'],
        'incomes' => ['income', 'id date_of_issue number income_type_id income_reason_id currency_type_id total state_type_id', 'branch'],
        'cash-drawers' => ['cash', 'id user_id date_opening time_opening date_closed time_closed state', 'actor'],
        'subscriptions/periods' => ['cat_periods', 'id period name', 'active'],
        'subscriptions/plans' => ['suscription_plans', 'id name description currency_type_id total cat_period_id quantity_period status'],
        'subscriptions/payments' => ['user_rel_suscription_plans', 'id customer_id suscription_plan_id cat_period_id start_date subscription_status', 'subscriber'],
        'subscriptions/subscribers' => ['user_rel_suscription_plans', 'id parent_customer_id customer_id suscription_plan_id cat_period_id start_date subscription_status', 'subscriber'],
        'subscriptions' => ['user_rel_suscription_plans', 'id parent_customer_id customer_id suscription_plan_id cat_period_id start_date subscription_status', 'subscriber'],
        'subscriptions/orders' => ['suscription_orders', 'id number suscription_id amount date_of_issue date_of_due date_of_payment status documentable_id', 'subscription'],
        'subscriptions/receipts' => ['suscription_orders', 'id number suscription_id amount date_of_issue date_of_due date_of_payment status documentable_id', 'receipt'],
    ];

    public function index(Request $request)
    {
        $resource = $request->route()->getAction('resource');
        [$query, $columns] = self::source($resource, $request);
        if ($request->is('api/v1/cash/available')) $query->where('state',true);
        $filters = [];
        if (in_array($resource,['products','customers'],true)) {
            $filters['search'] = 'sometimes|string|max:80';
            if ($request->filled('search')) {
                $request->validate(['search'=>$filters['search']]);
                $value = str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$request->input('search'));
                [$name,$code] = $resource === 'products' ? ['description','internal_id'] : ['name','number'];
                $query->where(fn ($q)=>$q->where($name,'ilike',$value.'%')->orWhere($code,$value));
            }
        }
        foreach (['warehouse_id','item_id','department_id','province_id','customer_id','supplier_id','state_type_id','document_type_id','suscription_id'] as $key) {
            if (!in_array($key, $columns, true)) {
                continue;
            }
            $filters[$key] = in_array($key, ['document_type_id','state_type_id','department_id','province_id'], true)
                ? 'sometimes|string|max:16' : 'sometimes|integer|min:1';
            if ($request->has($key)) {
                $request->validate([$key=>$filters[$key]]);
                $query->where($key, $request->input($key));
            }
        }
        if ($request->route('item') !== null) {
            $query->where('item_id', $request->route('item'));
            unset($filters['item_id']);
        }
        if (in_array('date_of_issue', $columns, true)) {
            $filters += ['date_start'=>'required_with:date_end|date_format:Y-m-d',
                'date_end'=>'required_with:date_start|date_format:Y-m-d|after_or_equal:date_start'];
            if ($request->filled('date_start')) {
                $query->whereBetween('date_of_issue', [$request->input('date_start'), $request->input('date_end')]);
            }
        }
        return $this->page($request, $query, $columns, $filters);
    }

    public function show(Request $request, $id)
    {
        $this->input($request, []);
        [$query, $columns] = self::source($request->route()->getAction('resource'), $request);
        $row = $query->where('id', $id)->first($columns);
        abort_unless($row, 404);
        return ['success'=>true, 'data'=>$row];
    }

    public static function source(string $resource, Request $request): array
    {
        [$table, $fields] = self::RESOURCES[$resource];
        $mode = self::RESOURCES[$resource][2] ?? null;
        $db = DB::connection('tenant');
        $query = $db->table($table);
        $branch = $request->user()->establishment_id;
        abort_unless($branch, 403);
        $warehouses = $db->table('warehouses')->select('id')->where('establishment_id', $branch);
        if ($table === 'payment_method_types') {
            [$accounts] = self::source('bank-accounts', $request);
            $allowed = $accounts->where('status',1)->select('id');
            $query->where(fn ($q)=>$q->whereNull('bank_account_id')->orWhereIn('bank_account_id',$allowed));
        }
        switch ($mode) {
            case 'active':
            case 'is_active':
                $query->where($mode, true);
                break;
            case 'optional':
                if (!$db->getSchemaBuilder()->hasTable($table)) {
                    $query = $db->table('cat_document_types')->whereRaw('1 = 0');
                }
                break;
            case 'operation':
                $query = OperationType::whereActive()->toBase();
                break;
            case 'unit':
                $query->where('active', true)->whereNotIn('id', UnitType::LEGACY_UNIT_TYPES);
                break;
            case 'establishment':
                $query->where('id', $branch);
                break;
            case 'branch':
                $query->where('establishment_id', $branch);
                break;
            case 'shared':
                if (\App\Models\Tenant\Configuration::getRecordIndividualColumn('select_establishment_bank_account')) {
                    $query->where('establishment_id', $branch);
                    break;
                }
                $query->where(fn ($q) => $q->where('establishment_id', $branch)->orWhereNull('establishment_id'));
                break;
            case 'warehouse':
                $query->whereIn('warehouse_id', $warehouses);
                break;
            case 'note':
                $query->where('establishment_id',$branch)->whereIn('document_type_id',['07','08']);
                break;
            case 'customer':
                $query = \App\Models\Tenant\Person::whereType('customers')->whereSalesIdentityActive()->toBase();
                break;
            case 'merchandise':
                $query->where('active',true)->whereIn('id',$db->table('item_warehouse')->select('item_id')
                    ->whereIn('warehouse_id',$warehouses));
                break;
            case 'subscriber':
                // Las matrículas escolares comparten tabla y carecen de estado de suscripción.
                $query->whereNotNull('subscription_status');
                // Fall through to the operator boundary.
            case 'actor':
                $query->where('user_id', $request->user()->id);
                break;
            case 'receipt':
                $query->where('status',\Modules\FullSuscription\Models\Tenant\SuscriptionOrder::STATUS_PAID);
                // Fall through to the same user boundary as the order list.
            case 'subscription':
                $query->where('type',\Modules\FullSuscription\Models\Tenant\SuscriptionOrder::TYPE_SUSCRIPTION_ORDER);
                $query->whereIn('suscription_id', $db->table('user_rel_suscription_plans')->select('id')
                    ->whereNotNull('subscription_status')->where('user_id',$request->user()->id));
                break;
            case 'product':
                $query->whereIn('item_id', $db->table('item_warehouse')->select('item_id')->whereIn('warehouse_id', $warehouses));
                break;
        }
        return [$query, explode(' ', $fields)];
    }
}
