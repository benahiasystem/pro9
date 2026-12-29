<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Item;
use App\Models\Tenant\User;
use Illuminate\Http\Request;

/** Exact tenant pages. A visible menu entry never grants every action of a controller. */
final class SabPwaPages
{
    public const PAGES = [
        'items.items' => ['items'],
        'items.items_services' => ['services'],
        'items.items_brands' => ['brands'],
        'items.items_categories' => ['categories'],
        'items.items_lots' => ['item-lots'],
        'items.items_packs' => ['item-sets'],
        'persons.clients' => ['persons/customers'],
        'persons.clients_types' => ['person-types'],
        'purchases.purchases_suppliers' => ['persons/suppliers'],
        'preventa.quotations' => ['quotations', 'quotations/create'],
        'preventa.order-note' => ['order-notes', 'order-notes/create'],
        'preventa.contracts' => ['contracts', 'contracts/create', 'production-orders'],
        'preventa.sale-opportunity' => ['sale-opportunities', 'sale-opportunities/create'],
        'preventa.technical-service' => ['technical-services'],
        'documents.list_document' => ['documents'],
        'documents.new_document' => ['documents/create', 'documents/create_tensu'],
        'documents.pos' => ['pos', 'pos/fast', 'pos/payment'],
        'documents.pos_garage' => ['pos/garage'],
        'documents.sale_notes' => ['sale-notes', 'sale-notes/create'],
        'documents.incentives' => ['incentives', 'user-commissions'],
        'guia.dispatches' => ['dispatches', 'dispatches/create'],
        'guia.drivers' => ['drivers'],
        'guia.dispatchers' => ['dispatchers'],
        'guia.transports' => ['transports'],
        'purchases.purchases_list' => ['purchases'],
        'purchases.purchases_create' => ['purchases/create'],
        'purchases.purchases_orders' => ['purchase-orders', 'purchase-orders/create'],
        'purchases.purchases_quotations' => ['purchase-quotations', 'purchase-quotations/create'],
        'purchases.purchases_fixed_assets_items' => ['fixed-asset/items'],
        'purchases.purchases_fixed_assets_purchases' => ['fixed-asset/purchases', 'fixed-asset/purchases/create'],
        'purchases.purchases_expenses' => ['expenses', 'expenses/create'],
        'finance.cash' => ['cash'],
        'finance.finances_incomes' => ['finances/income', 'finances/income/create'],
        'finance.finances_payments' => ['finances/global-payments'],
        'finance.finances_to_pay' => ['finances/to-pay'],
        'finance.finances_unpaid' => ['finances/unpaid'],
        'finance.finances_payment_method_types' => ['finances/payment-method-types'],
        'finance.finances_movements' => ['finances/movements'],
        'finance.finances_balance' => ['finances/balance'],
        'inventory.inventory' => ['inventory', 'inventory/moves', 'inventory-review'],
        'inventory.inventory_transfers' => ['transfers', 'transfers/create'],
        'inventory.inventory_devolutions' => ['devolutions', 'devolutions/create'],
        'inventory.inventory_report' => ['reports/inventory'],
        'inventory.inventory_report_kardex' => ['reports/kardex'],
        'inventory.inventory_report_valued_kardex' => ['reports/valued-kardex'],
        'inventory.inventory_item_extra_data' => ['extra_info_items', 'extra_info_items/colors',
            'extra_info_items/item-mold-cavities', 'extra_info_items/item-mold-property',
            'extra_info_items/item-package-measurements', 'extra_info_items/item-prodcut-family',
            'extra_info_items/item-size', 'extra_info_items/item-status', 'extra_info_items/item-units-business',
            'extra_info_items/item-units-per-package'],
        'accounting.account_report' => ['account/format'],
        'accounting.account_formats' => ['account'],
        'accounting.account_summary' => ['account/summary-report'],
        'advanced.advanced_order_forms' => ['order-forms', 'order-forms/create'],
        'advanced.advanced_retentions' => ['retentions'],
        'advanced.advanced_purchase_settlements' => ['purchase-settlements', 'purchase-settlements/create'],
        'advanced.document_contingengy' => ['contingencies', 'contingencies/create'],
        'comprobante.summary_voided' => ['voided'],
        'reports' => ['list-reports', 'reports/cash', 'reports/commercial-analysis', 'reports/commissions',
            'reports/commissions-detail', 'reports/customers', 'reports/sales', 'reports/download-tray',
            'reports/fixed-asset-purchases', 'reports/general-items', 'reports/guides/general-items',
            'reports/items', 'reports/extra-general-items/items', 'reports/massive-downloads',
            'reports/order-notes-consolidated', 'reports/order-notes-general', 'reports/pending-account-commissions',
            'reports/purchases', 'reports/purchases/items', 'reports/purchases/general_items', 'reports/quotations', 'reports/sale-notes',
            'reports/sales-by-brand', 'reports/sales-consolidated', 'reports/state-account', 'reports/tips',
            'reports/user-commissions', 'reports/consistency-documents'],
        'hotels.hotels_floors' => ['hotels/floors'],
        'hotels.hotels_rates' => ['hotels/rates'],
        'hotels.hotels_cats' => ['hotels/categories'],
        'hotels.hotels_rooms' => ['hotels/rooms'],
        'hotels.hotels_reception' => ['hotels/reception'],
        'restaurant_app' => ['restaurant/cash/pos', 'restaurant/cash', 'restaurant/configuration',
            'restaurant/list/items', 'restaurant/modifier-groups', 'restaurant/orders', 'restaurant/promotions',
            'restaurant/supplies'],
        'production_app' => ['item-production', 'machine-production/create', 'machine-type-production/create',
            'machine-production', 'machine-type-production', 'mill-production/create', 'mill-production',
            'packaging/create', 'packaging', 'production/create', 'production', 'workers'],
        'documentary-procedure.documentary_process' => ['documentary-procedure/processes', 'documentary-procedure/requirements'],
        'documentary-procedure.documentary_requirements' => ['documentary-procedure/requirements'],
        'documentary-procedure.documentary_offices' => ['documentary-procedure/offices', 'documentary-procedure/status'],
        'documentary-procedure.documentary_files' => ['documentary-procedure/files', 'documentary-procedure/files_simplify',
            'documentary-procedure/files_simplify/create'],
        'documentary-procedure.documentary_actions' => ['documentary-procedure/actions'],
        'documentary-procedure.documentary_documents' => ['documentary-procedure/documents'],
        'suscription_app.suscription_app_payments' => ['full_suscription/payments', 'full-suscription/receipts'],
        'suscription_app.suscription_app_plans' => ['full_suscription/plans'],
        'suscription_app.suscription_app_service' => ['full_suscription/service'],
        'suscription_app.suscription_app_client' => ['full_suscription/client', 'full_suscription/client/childrens'],
        'suscription_app.suscription_app_payment_reminders' => ['full-suscription/payment-reminders'],
        'suscription_app.suscription_app_pending_payments' => ['full-suscription/pending-payments'],
        'full_suscription_app' => ['suscription/grade_section', 'suscription/client', 'suscription/client/childrens',
            'suscription/payment_receipt', 'suscription/payments', 'suscription/plans', 'suscription/service'],
        'ecommerce.ecommerce_items' => ['items_ecommerce', 'ecommerce/item-sets'],
        'ecommerce.ecommerce_orders' => ['orders'],
        'ecommerce.ecommerce_tags' => ['tags'],
        'ecommerce.ecommerce_settings' => ['ecommerce/configuration'],
        'digemid.digemid' => ['digemid'],
        'claims_book' => ['claims'],
        'webhooks' => ['configurations/webhooks'],
        'configuration' => ['list-settings', 'list-banks', 'list-bank-accounts', 'list-platforms',
            'list-payment-methods', 'list-vouchers-type', 'list-incomes', 'list-units', 'list-currencies',
            'list-attributes', 'list-operation-types', 'list-item-affectations', 'list-transfer-reason-types',
            'web-platforms'],
        'configuration.configuration_company' => ['companies/create', 'advanced'],
        'configuration.configuration_advance' => ['charge_discounts', 'company_accounts/create'],
        'app_2_generator' => ['app/configuration'],
        'apps' => ['list-extras', 'live-app'],
        'cuenta.account_users_settings' => ['cuenta/configuration'],
        'cuenta.account_users_list' => ['cuenta/payment_index', 'guest-register/pending-payment'],
        'finance.bank_loan' => ['bank_loan', 'bank_loan/create'],
        'establishments.users_establishments' => ['establishments'],
        'establishments.users' => ['users'],
    ];

    // Administrative screens that also require an assigned module or level.
    private const ADMIN = [
        'configuration.configuration_advance' => ['inventories/configuration'],
        'configuration' => ['bussiness_turns', 'configurations/custom-fields', 'configurations/product-variables',
            'offline-configurations', 'warehouses', 'zones', 'series-configurations',
            'origin_addresses', 'dispatch_addresses', 'item-editor-tag', 'tasks', 'whatsapp-bot/configuration',
            'mi_tienda_pe', 'agents'],
        'configuration.configuration_visual' => ['login-page', 'configurations/pdf_guide_templates',
            'configurations/pdf_preprinted_templates', 'configurations/pdf_templates', 'configurations/pdf_templates/ticket'],
        'configuration.configuration_company' => ['payment-links'],
        'accounting' => ['accounting_ledger'],
        'reports' => ['system-activity-logs/generals', 'system-activity-logs/transactions',
            'pending-account-commissions'],
        'documentary-procedure' => ['documentary-procedure/stadistic'],
    ];

    // Shared lookups are checked against actual page permissions, never Referer.
    private const SALES = ['documents/create', 'sale-notes/create', 'quotations/create', 'order-notes/create',
        'contracts/create', 'sale-opportunities/create', 'pos', 'dispatches/create'];
    private const ORDERS = ['purchases/create', 'purchase-orders/create', 'purchase-quotations/create',
        'expenses/create', 'fixed-asset/purchases/create', 'devolutions/create', 'transfers/create'];

    public static function auxiliary(Request $request, array $pages): bool
    {
        $action = $request->method().' '.$request->path();
        if (in_array($action, ['POST configurations/custom-fields/store', 'POST product-variables'], true)) {
            $variable = $action === 'POST product-variables';
            $page = $variable ? 'configurations/product-variables' : 'configurations/custom-fields';
            abort_unless(in_array($page, $pages, true) && $request->input('id') === null, 403);
            $fields = $variable ? ['id', 'name', 'value_type', 'values']
                : ['id', 'name', 'type', 'required', 'show_in_pdf', 'options'];
            abort_if(array_diff(array_keys($request->all()), $fields), 403);
            if ($variable) {
                $request->validate(['values' => 'required|array', 'values.*' => 'array:id,value,active,color',
                    'values.*.id' => 'nullable|prohibited', 'values.*.active' => 'boolean']);
                foreach ($request->input('values') as $value) {
                    abort_if(isset($value['id']), 403);
                }
            }
            return true;
        }
        if (in_array('claims', $pages, true) && $request->user('web')->type === 'admin') {
            if (in_array($action, ['GET claimChannels/records', 'GET statusClaim/records',
                'GET claims/widget-settings', 'GET users/records', 'GET establishments/records',
                'POST claimChannels/store', 'POST claimChannels/sync'], true)) {
                return true;
            }
            if (preg_match('~^GET claims/[1-9][0-9]{0,17}$~D', $action)) {
                return true;
            }
            if (preg_match('~^(PUT claims/([1-9][0-9]{0,17})/assign|POST claims/([1-9][0-9]{0,17})/update)$~D', $action)) {
                $request->validate(['assigned_user_id' => 'nullable|integer|min:1', 'response_attachments' => 'nullable|array|max:5']);
                if ($request->filled('assigned_user_id')) {
                    abort_unless(User::whereKey($request->input('assigned_user_id'))->where('active', true)
                        ->where('locked', false)->exists(), 403);
                }
                if ($request->hasFile('response_attachments')) {
                    $claim = \Modules\ClaimsBook\Models\Tenant\Claim::findOrFail($request->route('id'));
                    abort_if(count($claim->response_attachments ?? []) + count($request->file('response_attachments')) > 5, 422);
                }
                return true;
            }
            if ($action === 'PUT claims/widget-settings') {
                $url = $request->input('widget_custom_url');
                if (!$request->has('widget_custom_url') && $request->boolean('widget_custom_url_active')) {
                    $url = \App\Models\Tenant\Company::query()->value('claims_widget_custom_url');
                }
                if ($url !== null) {
                    abort_unless(is_string($url) && filter_var($url, FILTER_VALIDATE_URL)
                        && parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_USER) === null
                        && !preg_match('/[<>"\x27]/', $url), 422);
                }
                return true;
            }
            if (preg_match('~^(?:PUT claimChannels/update|DELETE (?:claimChannels|statusClaim)/destroy)/[1-9][0-9]{0,17}$~D', $action)) {
                return true;
            }
            if ($action === 'POST statusClaim/store' || preg_match('~^PUT statusClaim/update/[1-9][0-9]{0,17}$~D', $action)) {
                $request->validate(['color' => ['nullable', 'string', 'regex:/^#[a-fA-F0-9]{6}$/D'],
                    'assigned_user_id' => 'nullable|integer|min:1']);
                if ($request->filled('assigned_user_id')) {
                    abort_unless(User::whereKey($request->input('assigned_user_id'))->where('active', true)
                        ->where('locked', false)->exists(), 403);
                }
                return true;
            }
            if ($action === 'POST statusClaim/reorder') {
                $request->validate(['order' => 'required|array', 'order.*.id' => 'required|integer|min:1|distinct',
                    'order.*.sort_order' => 'required|integer|min:0|max:2147483647|distinct']);
                return true;
            }
        }
        if (in_array($action, ['POST login-page/update', 'POST login-page/upload-bg-image'], true)) {
            abort_unless(in_array('login-page', $pages, true), 403);
            if ($action === 'POST login-page/upload-bg-image') {
                abort_if(array_diff(array_keys($request->all()), ['image']), 403);
                $request->validate(['image' => 'required|file|max:2048|mimes:jpeg,png,jpg,gif,svg,webp|dimensions:max_width=4096,max_height=4096']);
            } else {
                $socials = array_fill_keys(['facebook', 'twitter', 'instagram', 'linkedin', 'tiktok'],
                    ['nullable', 'string', 'max:200', 'url', 'regex:~^https?://~i']);
                abort_if(array_diff(array_keys($request->all()), array_keys($socials), [
                    'position_form', 'show_background_image', 'show_logo_in_form', 'position_logo',
                    'padding_in_form', 'show_socials',
                ]), 403);
                $request->validate($socials);
            }
            return true;
        }
        if ($action === 'POST inventories/configuration') {
            abort_unless(in_array('inventories/configuration', $pages, true), 403);
            $rules = array_fill_keys(['stock_control', 'generate_internal_id', 'inventory_review',
                'validate_stock_add_item'], 'required|boolean') + ['id' => 'required|integer|min:1'];
            abort_if(array_diff(array_keys($request->all()), array_keys($rules)), 403);
            $data = $request->validate($rules);
            $record = \Modules\Inventory\Models\InventoryConfiguration::first();
            abort_unless($record && (string) $record->getKey() === (string) $data['id'], 403);
            abort_if(!$data['stock_control'] && $data['validate_stock_add_item'], 422);
            return true;
        }
        if ($action === 'POST company_accounts') {
            abort_unless(in_array('company_accounts/create', $pages, true), 403);
            $codes = ['total_pen', 'subtotal_pen', 'igv_pen', 'total_usd', 'subtotal_usd', 'igv_usd'];
            $rules = array_fill_keys($codes, 'required|string|max:255') + [
                'id' => 'required|integer|min:1',
                'exonerated' => 'nullable|integer|between:-2147483648,2147483647',
                'unaffected' => 'nullable|integer|between:-2147483648,2147483647',
            ];
            abort_if(array_diff(array_keys($request->all()), array_keys($rules)), 403);
            $data = $request->validate($rules);
            $account = \Modules\Account\Models\CompanyAccount::first();
            abort_unless($account && (string) $account->getKey() === (string) $data['id'], 403);
            return true;
        }
        $owners = match ($action) {
            'POST accounting_ledger/record' => ['accounting_ledger'],
            'GET moves/columns', 'GET moves/records' => ['inventory/moves'],
            'GET bank_accounts/records', 'GET bank_accounts/tables' => ['list-bank-accounts'],
            'GET operation-types/records' => ['list-operation-types'],
            'GET unit_types/records' => ['list-units'],
            'GET product-variables/records' => ['configurations/product-variables'],
            'GET configurations/preprinted/getFormats' => ['configurations/pdf_preprinted_templates'],
            'GET series/tables' => ['establishments'],
            'GET documents/kpis' => ['documents'],
            'GET dispatches/data_table' => ['dispatches'],
            'GET expense-payments/tables' => ['expenses'],
            'GET sale_note_payments/tables' => ['sale-notes', 'full-suscription/receipts'],
            'GET pos/status_configuration', 'GET pos/payment_tables' => ['pos/garage', 'pos', 'pos/payment'],
            'GET order-notes/item/tables' => ['order-notes/create'],
            'GET purchases/item/tables', 'POST extra_info/items' => [...self::ORDERS, 'purchase-settlements/create'],
            'POST store/get_customers' => ['dispatches/create', 'order-forms/create'],
            'POST documentary-procedure/files/calculateDays' => ['documentary-procedure/files_simplify/create'],
            'GET companies/record', 'GET certificates-qztray/record', 'GET companies/fiscal-emission',
            'GET payment-configurations/record', 'GET configurations/apiruc' => ['companies/create'],
            'GET companies/igtf' => ['advanced', 'hotels/reception', ...self::SALES],
            'GET report_configurations/records', 'GET configurations-session-lifetime/data',
            'GET configurations/tables', 'GET certificates-qztray/digital' => ['advanced'],
            'GET configurations/sales-rate' => ['advanced'],
            'GET search', 'GET buscar', 'GET search/tables', 'POST search' => ['documents'],
            'GET lista' => ['restaurant/list/items'],
            'GET offline-configurations/record' => ['offline-configurations'],
            'GET company_accounts/record' => ['company_accounts/create'],
            'POST mi_tienda_pe' => $request->user('web')->establishment_id
                && in_array($request->input('establishment_id'), [$request->user('web')->establishment_id,
                    (string) $request->user('web')->establishment_id], true) ? ['mi_tienda_pe'] : [],
            'POST mi_tienda_pe/getdata' => ['mi_tienda_pe'],
            'GET inventory-review/filters' => ['inventory-review'],
            'GET quotations/item/tables' => ['quotations/create'],
            'GET tribute_concept_types/records' => ['list-attributes'],
            'GET reports/kardex_series/filter', 'GET reports/kardex_lots/filter',
            'GET reports/kardex_lots/filter_by_warehouse/all', 'GET reports/kardex_series/filter_by_warehouse/all',
            'GET reports/kardex/filter_by_warehouse/all' => ['reports/kardex'],
            'POST reports/guides/filter' => ['reports/guides/general-items'],
            'GET promotions/columns', 'GET promotions/tables', 'GET promotions-list/records',
            'GET spot-list/records' => ['ecommerce/configuration'],
            'GET currency_types/records' => ['list-currencies'],
            'GET item-affectations-igv/records' => ['list-item-affectations'],
            'GET transfer-reason-types/records' => ['list-transfer-reason-types'],
            'POST inventory/search_items' => ['inventory'],
            'POST full-suscription/payment-reminders/save-configuration' =>
                array_keys($request->all()) === ['before_day_creation_suscription_order']
                    ? ['full-suscription/payment-reminders'] : [],
            'GET full-suscription/payment-reminders/configuration' => ['full-suscription/payment-reminders'],
            'GET restaurant/supplies/unit-types' => ['restaurant/supplies'],
            'GET sale-notes/item/tables' => ['sale-notes/create'],
            'GET sale-notes/columns2' => ['sale-notes', 'suscription/payment_receipt'],
            'POST fiscal-profiles/evaluate', 'POST documents/payment-quote' => ['hotels/reception', ...self::SALES],
            'POST validate_columns' => match ($request->input('report')) {
                'sale_notes_reports_index' => ['reports/sale-notes'],
                'documents_report_index' => ['reports/sales'],
                default => [],
            },
            'GET statusOrder/records' => ['orders'],
            'POST order-forms/tables' => ['order-forms/create'],
            'GET purchase-orders/item/tables' => ['purchase-orders/create'],
            'GET purchase-quotations/item/tables' => ['purchase-quotations/create'],
            'POST purchases/search/purchase_order' => ['purchases/create'],
            'GET reports/commercial-analysis/data_table' => ['reports/commercial-analysis'],
            'POST reports/consistency-documents/lists' => ['reports/consistency-documents'],
            'POST tasks/commands' => ['tasks'],
            'GET restaurant/spot-list/records', 'GET restaurant/promotions-list/records' => ['restaurant/promotions'],
            'GET inventory/report/tables' => ['reports/inventory'],
            'GET mill-production/item/tables' => ['mill-production/create'],
            'GET sale-notes/totals' => ['sale-notes'],
            'GET sale-opportunities/item/tables' => ['sale-opportunities/create'],
            'POST generate-document/customers', 'GET generate-document/tables', 'GET technical-service-payments/tables' => ['technical-services'],
            'GET restaurant/configuration/get-envs', 'GET restaurant/get-users', 'GET restaurant/printers/config',
            'GET restaurant/waiter', 'GET restaurant/configuration/record', 'GET restaurant/notes/records',
            'GET restaurant/get-roles' => $request->user('web')->type === 'admin' ? ['restaurant/configuration'] : [],
            'GET promotions/records' => ['ecommerce/configuration'],
            'GET purchase-payments/tables', 'POST dispatches/getDocumentType' => ['purchases'],
            'POST get-items' => $request->user('web')->type === 'admin' && !$request->boolean('isEcommerce')
                && !$request->boolean('isRestaurant') ? ['purchases'] : [],
            'GET quotation_payments/tables' => ['quotations'],
            'POST tasks/tables' => ['tasks'],
            'GET qrapi/configuration' => ['whatsapp-bot/configuration'],
            // The original workbook contains both products and services.
            'GET items/export' => $request->user('web')->type === 'admin' && in_array('services', $pages, true)
                && $request->query('period') === 'all' ? ['items'] : [],
            'GET claims/metrics' => ['claims'],
            'GET configurations/webhooks/events', 'POST configurations/webhooks/records' => ['configurations/webhooks'],
            'GET cuenta/plan_change/tables' => ['cuenta/configuration'],
            'GET cuenta/payment_records' => ['cuenta/payment_index'],
            'GET full-suscription/receipts/statistics' => ['full-suscription/receipts'],
            'POST full_suscription/CommonData' => ['full_suscription/client', 'full_suscription/payments',
                'full_suscription/service', 'full_suscription/plans'],
            'POST suscription/CommonData' => ['suscription/client', 'suscription/payments', 'suscription/service', 'suscription/plans'],
            'GET hotels/reception/rent-products-tables', 'GET hotels/reception/checkout-tables' => ['hotels/reception'],
            'GET fixed-asset/purchases/search-items' => ['fixed-asset/purchases/create'],
            'GET fixed-asset/purchases/item/tables' => ['fixed-asset/purchases/create'],
            'GET inventories/configuration/record' => ['inventories/configuration', 'advanced'],
            'GET column-visibility/contracts_index' => ['contracts'],
            'GET column-visibility/sale_opportunities_index' => ['sale-opportunities'],
            'GET column-visibility/technical_services_index' => ['technical-services'],
            'GET app/configurations' => ['app/configuration'],
            'GET configurations/getFormats', 'GET configurations/addSeeder',
            'GET configurations/templates/ticket/refresh',
            'GET configurations/templates/ticket/records' => ['configurations/pdf_templates', 'configurations/pdf_templates/ticket', 'configurations/pdf_guide_templates'],
            'GET contracts/item/tables' => ['contracts/create'],
            'GET devolutions/item/tables' => ['devolutions/create'],
            'POST dispatches/tables' => ['dispatches/create'],
            'GET documents/tables', 'GET persons/tables' => ['contingencies/create'],
            'GET documents/item/tables', 'GET price-labels/active', 'POST documents/item_lots',
            'POST documents/calculation-context', 'GET document-form-layout/invoice' => [...self::SALES, 'contingencies/create'],
            'POST sales-rates/resolve', 'POST store/get_igv' => [...self::SALES, 'contingencies/create', ...self::ORDERS],
            'GET consigneds/data', 'GET consigneds/tables' => [...self::SALES, 'contingencies/create', ...self::ORDERS,
                'persons/customers', 'persons/suppliers', 'documentary-procedure/files', 'documentary-procedure/files_simplify'],
            'POST configurations/custom-fields/records' => ['configurations/custom-fields', 'contingencies/create', ...self::SALES],
            default => [],
        };
        if (preg_match('~^POST ((?:full_)?suscription/(?:client|payments|service|plans))/(records|tables|columns)$~D', $action, $parts)) {
            return in_array($parts[1], $pages, true);
        }
        if (array_intersect($pages, $owners)) {
            return true;
        }
        $branch = $request->user('web')->establishment_id;
        if ($branch && in_array($action, ['GET dispatches/get_origin_addresses/'.$branch,
            'GET dispatches/get_addresses_other_establishments/'.$branch], true)) {
            return in_array('dispatches/create', $pages, true);
        }
        return false;
    }

    /**
     * Some Web screens use a different gate from the module shown in the menu.
     * Match only their initial reads. Adding them to allowed() would also grant
     * writes, access by record ID and unrelated routes under the same prefix.
     */
    public static function webRead(Request $request, User $user, array $permissions): bool
    {
        if (!$user->isAdmin() || !$permissions) {
            return false;
        }

        // Web checks these two level assignments directly (RedirectModuleLevel).
        // They remain distinct from a module grant, even on legacy profiles.
        return match ($request->method().' '.$request->path()) {
            'GET bank_loan', 'GET bank_loan/create', 'GET bank_loan/columns',
            'GET bank_loan/records', 'GET bank_loan/tables' => in_array('purchases', $permissions, true)
                && in_array('finance', $permissions, true) && $user->establishment_id,
            'GET contingencies', 'GET contingencies/create', 'GET contingencies/columns',
            'GET contingencies/records' => in_array('documents', $permissions, true)
                && $user->searchLevel('document_contingengy'),
            'GET voided', 'GET voided/columns', 'GET voided/records' => in_array('documents', $permissions, true)
                && $user->searchLevel('summary_voided'),
            'GET configurations/webhooks', 'GET configurations/webhooks/events',
            'POST configurations/webhooks/records' => in_array('configuration.configuration_advance', $permissions, true),
            'GET claims', 'GET claims/tables', 'GET claims/records', 'GET claims/metrics'
                => in_array('establishments.users', $permissions, true)
                    && in_array('configuration.configuration_advance', $permissions, true),
            'GET digemid', 'GET item-production', 'GET item-sets/columns', 'GET item-sets/records', 'GET item-sets/tables'
                => in_array('items.items', $permissions, true),
            'GET order-forms/create', 'POST order-forms/tables' => in_array('guia.dispatches', $permissions, true),
            'GET restaurant/cash/pos', 'GET restaurant/cash/columns', 'GET restaurant/cash/records'
                => in_array('finance.cash', $permissions, true) && $user->establishment_id,
            'GET lista', 'GET live-app' => true,
            default => false,
        };
    }

    public static function canRead(Request $request, array $pages): bool
    {
        $path = $request->path();
        if (in_array($path, $pages, true)) {
            return true;
        }
        // Do not grant cross-record access merely because a list is visible.
        if ($request->user('web')->type === 'admin') {
            if (preg_match('~^items/(?:record|show-item-detail)/([1-9][0-9]{0,17})$~D', $path, $match)) {
                $unit = Item::withoutEagerLoads()->whereKey($match[1])->value('unit_type_id');
                return $unit !== null && in_array($unit === Item::SERVICE_UNIT_TYPE ? 'services' : 'items', $pages, true);
            }
            $parent = match (true) {
                (bool) preg_match('~^(?:companies/[1-9][0-9]*/rif-document|fiscal-profiles/company/[1-9][0-9]*)$~D', $path)
                    && (int) $request->route('id') === (int) \App\Models\Tenant\Company::query()->value('id') => 'companies/create',
                (bool) preg_match('~^order-notes/search/customer/[1-9][0-9]*$~D', $path) => 'order-notes',
                (bool) preg_match('~^order-notes/record/[1-9][0-9]*$~D', $path) => 'order-notes',
                (bool) preg_match('~^purchases/record/[1-9][0-9]*$~D', $path) => 'purchases/create',
                (bool) preg_match('~^dispatches/get_delivery_addresses/[1-9][0-9]*$~D', $path) => 'dispatches/create',
                (bool) preg_match('~^documents/search/customer/[1-9][0-9]*$~D', $path) => 'dispatches/create',
                (bool) preg_match('~^order-notes/edit/[1-9][0-9]*$~D', $path) => 'order-notes',
                (bool) preg_match('~^purchases/edit/[1-9][0-9]*$~D', $path) => 'purchases/create',
                (bool) preg_match('~^purchase-orders/generate/[1-9][0-9]*$~D', $path) => 'purchase-orders',
                (bool) preg_match('~^documents/note/[1-9][0-9]{0,17}$~D', $path)
                    && \App\Models\Tenant\Document::withoutEagerLoads()->whereTypeUser()->where('establishment_id', $request->user('web')->establishment_id)
                        ->where('document_type_id', '01')->whereKey(basename($path))->exists() => 'documents/create',
                (bool) preg_match('~^full_suscription/plans/[1-9][0-9]*$~D', $path) => 'full_suscription/plans',
                (bool) preg_match('~^hotels/reception/[1-9][0-9]*/rent(?:/products|/checkout)?$~D', $path) => 'hotels/reception',
                (bool) preg_match('~^order-forms/dispatch-create/[1-9][0-9]*$~D', $path)
                    && in_array('order-forms', $pages, true) => 'dispatches/create',
                (bool) preg_match('~^dispatches/create_new/quotation/[1-9][0-9]*$~D', $path)
                    && in_array('quotations', $pages, true) => 'dispatches/create',
                default => null,
            };
            if ($parent !== null) {
                return in_array($parent, $pages, true);
            }
        }
        // Only conventional read endpoints directly beneath an approved page.
        // Products and services share a controller and require a separate type check.
        if (!preg_match('~^(.+)/(records|columns|tables|filter)$~D', $path, $parts)) {
            return false;
        }
        return !in_array($parts[1], ['items', 'services'], true) && in_array($parts[1], $pages, true);
    }

    public static function allowed(User $user, array $permissions): array
    {
        $pages = [];
        if (in_array('dashboard', $permissions, true) && in_array($user->type, ['admin', 'seller'], true)) {
            $pages[] = 'dashboard';
        }
        foreach (self::PAGES as $permission => $paths) {
            if (!in_array($permission, $permissions, true)) {
                continue;
            }
            if ($permission === 'purchases.purchases_suppliers' && !$user->canAccessSuppliers()) {
                continue;
            }
            array_push($pages, ...$paths);
        }
        if ($user->type === 'admin') {
            foreach (self::ADMIN as $permission => $paths) {
                if (in_array($permission, $permissions, true)) {
                    array_push($pages, ...$paths);
                }
            }
        }
        if (in_array('hotels', $permissions, true) && in_array('reports', $permissions, true)) {
            array_push($pages, 'reports/document-hotels', 'reports/report_hotels');
        }
        return $pages;
    }
}
