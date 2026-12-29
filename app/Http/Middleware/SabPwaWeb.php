<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Use the tenant's original web routes without adopting the browser's web identity. */
final class SabPwaWeb
{
    // Some storefront routes have no web auth middleware. Require the exact
    // controller, tenant middleware and the window's own module permission.
    private const STORE = [
        'GET ecommerce/item-sets' => ['ItemSetController@index', 'ecommerce/item-sets'],
        'GET ecommerce/item-sets/columns' => ['ItemSetController@columns', 'ecommerce/item-sets'],
        'GET ecommerce/item-sets/tables' => ['ItemSetController@tables', 'ecommerce/item-sets'],
        'GET ecommerce/item-sets/records' => ['ItemSetController@records', 'ecommerce/item-sets'],
        'GET ecommerce/configuration/products' => ['ConfigurationController@getProducts', 'ecommerce/configuration'],
        'GET ecommerce/record' => ['ConfigurationController@record', 'ecommerce/configuration'],
        'GET ecommerce/get-location-cascade' => ['EcommerceController@getLocationCascade', 'ecommerce/configuration'],
        'GET ecommerce/discount-campaigns/options' => ['DiscountCampaignController@options', 'ecommerce/configuration'],
        'GET ecommerce/discount-campaigns/records' => ['DiscountCampaignController@records', 'ecommerce/configuration'],
        'GET ecommerce/campaigns/records' => ['EcommerceCampaignController@records', 'ecommerce/configuration'],
        'POST ecommerce/discount-coupons/records' => ['DiscountCouponController@records', 'ecommerce/configuration'],
        'POST ecommerce/delivery-zones/records' => ['DeliveryZoneController@records', 'ecommerce/configuration'],
    ];

    public static function requested(Request $request): bool
    {
        return $request->headers->has('X-SAB-PWA') && !$request->is('sab-ui/*');
    }

    public function handle(Request $request, Closure $next, string $stage)
    {
        if (!self::requested($request)) {
            return $next($request);
        }

        if ($stage === 'origin') {
            $route = $request->route();
            $middleware = array_diff($route->middleware(), $route->excludedMiddleware());
            $tenantRoute = $route->getDomain() === $request->getHost() && in_array('locked.tenant', $middleware, true);
            $restaurant = str_starts_with($route->uri(), 'restaurant/')
                && str_starts_with($route->getActionName(), 'Modules\\Restaurant\\Http\\Controllers\\')
                && in_array('check.email.verified', $middleware, true);
            $storeSettings = $route->uri() === 'ecommerce/configuration'
                && $route->getActionName() === \Modules\Ecommerce\Http\Controllers\ConfigurationController::class.'@index'
                && in_array('locked.tenant', $middleware, true);
            // These legacy groups do not declare the complete web stack. They
            // still require the window's web guard, actor, account and tenant lock.
            $legacy = $route->getDomain() === $request->getHost() && (
                (str_starts_with($route->getActionName(), 'Modules\\Suscription\\Http\\Controllers\\')
                    && in_array('tenant.access:full_suscription_app', $middleware, true))
                || preg_match('~^Modules\\\\Sale\\\\Http\\\\Controllers\\\\(TechnicalService|ProductionOrder|UserCommission)Controller@(index|columns|records|tables)$~D', $route->getActionName())
                || ($route->getActionName() === \Modules\FullSuscription\Http\Controllers\PlansFullSuscriptionController::class.'@plan_view_client'
                    && $route->uri() === 'full_suscription/plans/{plan_id}' && $request->isMethod('GET'))
                || ($route->getActionName() === \Modules\QrApi\Http\Controllers\QrApiController::class.'@getConfig'
                    && $route->uri() === 'qrapi/configuration' && in_array('auth', $middleware, true))
                || in_array($route->getActionName(), [
                    \Modules\Sale\Http\Controllers\QuotationPaymentController::class.'@tables',
                    \Modules\Sale\Http\Controllers\GenerateDocumentController::class.'@tables',
                    \Modules\Sale\Http\Controllers\GenerateDocumentController::class.'@customers',
                    \Modules\Sale\Http\Controllers\TechnicalServicePaymentController::class.'@tables',
                ], true)
                || ($route->getActionName() === \Modules\LevelAccess\Http\Controllers\GuestRegisterController::class.'@pendingPayment'
                    && in_array('auth', $middleware, true))
            );
            $invoicePdf = $route->getDomain() === $request->getHost() && $request->isMethod('GET')
                && $route->getActionName() === \App\Http\Controllers\Tenant\DownloadController::class.'@downloadExternal'
                && $route->uri() === 'downloads/{model}/{type}/{external_id}/{format?}'
                && $route->parameter('model') === 'document' && $route->parameter('type') === 'pdf'
                && in_array($route->parameter('format'), [null, 'a4', 'a5'], true)
                && \Illuminate\Support\Str::isUuid($route->parameter('external_id'));
            $purchasePdf = $route->getDomain() === $request->getHost() && $request->isMethod('GET')
                && $route->getActionName() === \App\Http\Controllers\Tenant\PurchaseController::class.'@toPrint'
                && $route->uri() === 'purchases/print/{external_id}/{format?}'
                && $route->parameter('format') === 'a4'
                && \Illuminate\Support\Str::isUuid($route->parameter('external_id'));
            $publicLookup = ($route->getDomain() === $request->getHost()
                && in_array($route->getActionName(), [
                    \App\Http\Controllers\Tenant\SearchController::class.'@index',
                    \App\Http\Controllers\Tenant\SearchController::class.'@tables',
                    \App\Http\Controllers\Tenant\SearchController::class.'@store',
                ], true)) || ($route->uri() === 'lista'
                    && $route->getActionName() === \Modules\Restaurant\Http\Controllers\ListaController::class.'@index');
            $store = self::STORE[$request->method().' '.$route->uri()] ?? null;
            $storeCatalog = $store
                && $route->getActionName() === 'Modules\\Ecommerce\\Http\\Controllers\\'.$store[0]
                && !array_diff(['locked.tenant', 'check.permission', 'check.email.verified'], $middleware);
            $protected = ($tenantRoute || $restaurant || $storeSettings) && array_intersect(['auth', 'auth:web'], $middleware);
            abort_unless(($protected || $legacy || $storeCatalog || $publicLookup || $invoicePdf || $purchasePdf)
                && !$request->is('benahiapos', 'benahiapos/*', 'vendeya', 'vendeya/*',
                    'mozo', 'mozo/*', 'contabilidad', 'contabilidad/*'), 403);
            $route->block(30, 10);
            return app(SabPwaOrigin::class)->handle($request, $next);
        }

        $user = SabPwaAccess::verifyWindow($request);
        $uri = $request->route()->uri();
        $action = $request->method().' '.$uri;
        $permissions = SabPwaAccess::permissions($user);
        $screens = SabPwaAccess::screens($user, $permissions);
        $pages = SabPwaPages::allowed($user, $permissions);
        abort_unless($pages, 403);
        $webRead = SabPwaPages::webRead($request, $user, $permissions);
        $listPage = match ($action) {
            'GET restaurant/cash/records' => 'restaurant/cash/pos',
            'GET claims/records' => 'claims',
            'POST configurations/webhooks/records' => 'configurations/webhooks',
            default => null,
        };
        if ($webRead && $listPage && !in_array($listPage, $pages, true)) {
            $request->attributes->set('sabPwaReadOnlyList', true);
        }
        if (str_starts_with($uri, 'hotels/rooms') || str_starts_with($uri, 'hotels/reception')) {
            $branch = $user->establishment_id;
            abort_unless($branch, 403);
            abort_if($request->has('session_user_id') || ($request->filled('establishment_id')
                && !in_array($request->input('establishment_id'), [$branch, (string) $branch], true)), 403);
            if ($action === 'GET hotels/rooms/tables/{id}') {
                abort_unless($request->route('id') === (string) $branch, 403);
            }
            if ($action === 'GET hotels/rooms') {
                $request->merge(['establishment_id' => $branch]);
            }
            if ($action === 'POST hotels/reception/search') {
                $request->validate(['hotel_name_room' => 'nullable|string|max:100',
                    'hotel_floor_id' => 'nullable|integer|min:0', 'hotel_status_room' => 'nullable|string|max:32']);
            }
            if ($action === 'POST hotels/reception/{id}/rent/products/store') {
                abort_unless(in_array('hotels/reception', $pages, true), 403);
                $request->attributes->set('sabHotelBranch', $branch);
                return SabPwaHotelProducts::save($request, $next);
            }
            if (in_array($action, ['POST hotels/reception/{id}/rent/checkout/operation',
                'GET hotels/reception/{id}/rent/checkout/operation/{key}'], true)) {
                abort_unless(in_array('hotels/reception', $pages, true) && in_array('sale-notes/create', $pages, true), 403);
                return SabPwaHotelCheckout::handle($request, $next);
            }
            $request->attributes->set('sabHotelBranch', $branch);
        }
        if ($action === 'POST documentary-procedure/files_simplify/store'
            || $action === 'GET documentary-procedure/files_simplify/tables') {
            abort_unless($user->establishment_id && in_array('documentary-procedure/files_simplify/create', $pages, true), 403);
            $request->attributes->set('sabDocumentaryWindow', true);
        }
        if ($action === 'POST documentary-procedure/files/calculateDays') {
            $request->validate(['total_day' => 'nullable|integer|min:0|max:3650']);
        }
        if ($request->isMethod('POST') && $request->is('extra_info_items/*')) {
            abort_unless(in_array('locked.tenant', $request->route()->middleware(), true), 403);
            return SabPwaItemCatalogs::handle($request, $pages, $next);
        }
        if (in_array($action, ['GET persons/record/{person}', 'POST persons'], true)) {
            try {
                $response = SabPwaPeople::handle($request, $pages, $next);
            } catch (\Illuminate\Http\Exceptions\HttpResponseException $failure) {
                // The tenant transaction rolled back. Preserve the rendered validation response.
                $response = $failure->getResponse();
            }
            abort_if($response->isRedirection(), 403);
            return $response;
        }
        if (in_array($action, ['GET bank_accounts/tables', 'GET bank_accounts/records',
            'GET bank_accounts/record/{bank_account}', 'POST bank_accounts', 'DELETE bank_accounts/{bank_account}'], true)) {
            abort_unless(in_array('list-bank-accounts', $pages, true) && $user->establishment_id, 403);
            if (!in_array($action, ['GET bank_accounts/tables', 'GET bank_accounts/records'], true)) {
                abort_unless($user->type === 'admin', 403);
            }
            if ($request->route('bank_account') !== null) {
                abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('bank_account')), 404);
            }
            $request->attributes->set('sabBankBranch', $user->establishment_id);
        }
        if ($action === 'POST item-affectations-igv/active/{id}/{active}') {
            abort_unless($user->type === 'admin' && in_array('list-item-affectations', $pages, true), 403);
        }
        if (in_array($action, ['POST tribute_concept_types', 'GET tribute_concept_types/record/{id}',
            'DELETE tribute_concept_types/{id}'], true)) {
            abort_unless($user->type === 'admin' && in_array('list-attributes', $pages, true), 403);
            $request->attributes->set('sabAttributeCatalog', true);
            if ($request->isMethod('POST')) {
                abort_if(array_diff(array_keys($request->all()), ['id', 'description', 'active', 'creating'])
                    || !is_bool($request->input('active')), 422);
                $request->validate([
                    'id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_.-]{1,64}$/D'],
                    'description' => 'required|string|max:255',
                    'creating' => 'sometimes|boolean',
                ]);
            }
        }
        if ($action === 'POST operation-types/active/{id}/{active}') {
            abort_unless($user->type === 'admin' && $request->route('id') === '0101'
                && in_array('list-operation-types', $pages, true), 403);
        }
        if ($action === 'POST transfer-reason-types') {
            abort_unless($user->type === 'admin' && in_array('list-transfer-reason-types', $pages, true), 403);
            abort_if(array_diff(array_keys($request->all()), ['id', 'discount_stock'])
                || !is_bool($request->input('discount_stock')), 422);
        }
        if ($action === 'GET persons/{type}/records') {
            abort_unless(in_array($request->input('column'), ['name', 'barcode', 'number', 'document_type'], true), 422);
        }
        if (in_array($action, ['GET dashboard/global-data', 'GET dashboard/cash-flow', 'GET dashboard/sales-week',
            'GET dashboard/payment-methods', 'GET dashboard/debtors', 'POST dashboard/data'], true)) {
            $branch = $user->establishment_id;
            abort_unless($branch && in_array('panel', $screens, true), 403);
            abort_if($request->filled('establishment_id')
                && !in_array($request->input('establishment_id'), [$branch, (string) $branch], true), 403);
            $request->validate([
                'period' => 'required|in:all,date,month,between_dates,between_months,last_week',
                'date_start' => 'required_if:period,date,between_dates,last_week|nullable|date_format:Y-m-d',
                'date_end' => 'required_if:period,between_dates,last_week|nullable|date_format:Y-m-d',
                'month_start' => 'required_if:period,month,between_months|nullable|date_format:Y-m',
                'month_end' => 'required_if:period,between_months|nullable|date_format:Y-m',
            ]);
            $request->merge(['establishment_id' => $branch]);
            $request->mergeIfMissing(array_fill_keys(['date_start', 'date_end', 'month_start', 'month_end'], null));
        }
        $required = match ($action) {
            'GET configurations/visual/get_menu', 'GET series/profile/dedicated-group',
            'GET configurations/record', 'GET cash/opening_cash' => ['@session'],
            'GET keep-alive', 'GET notifications/header', 'GET api/user/menu-preferences', 'POST api/user/menu-preferences' => ['@session'],
            'GET cash/opening_cash_check/{user_id}' => (string) $request->route('user_id') === (string) $user->id ? ['caja'] : [],
            'POST cash', 'GET cash/close/{cash}/preview', 'POST cash/close/{cash}' => ['caja'],
            'GET fiscal-profiles/{kind}/{id}' => $request->route('kind') === 'customer'
                && in_array('persons/customers', $pages, true)
                && preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('id'))
                && \App\Models\Tenant\Person::whereType('customers')->whereFilterCustomerBySeller('customers')
                    ->whereKey($request->route('id'))->exists() ? ['clientes'] : [],
            'GET dashboard/global-data', 'GET dashboard/cash-flow', 'GET dashboard/sales-week',
            'GET dashboard/payment-methods', 'GET dashboard/debtors', 'POST dashboard/data',
            'GET dashboard/sales-by-product' => ['panel'],
            'GET persons/columns', 'GET persons/tables' => ['clientes', 'proveedores'],
            'POST validate_columns' => match ($request->input('report')) {
                'client_index' => ['clientes', 'proveedores'],
                'document_index' => ['facturas'],
                'sale_notes_index' => ['notas-venta'],
                default => [],
            },
            'GET order-notes/document_tables', 'GET configurations/custom-fields/order-notes' => ['pedidos'],
            'GET configurations/custom-fields/quotations' => ['cotizaciones'],
            'GET configurations/custom-fields/dispatches' => ['entregas'],
            'GET configurations/custom-fields/sale-notes' => ['notas-venta'],
            'GET configurations/custom-fields/documents' => ['facturas'],
            'GET service/exchange/{date}', 'GET services/exchange/{date}' => ['@session'],
            'GET documents/record/{document}' => in_array('documents', $pages, true)
                && preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('document'))
                && \App\Models\Tenant\Document::whereTypeUser()->where('establishment_id', $user->establishment_id)
                    ->whereIn('document_type_id', ['01', '07', '08'])->whereKey($request->route('document'))->exists()
                ? ['facturas'] : [],
            'GET documents/data_table', 'GET documents/import_excel_tables' => ['facturas'],
            'POST dashboard/data_aditional' => ['panel'],
            'GET price-labels' => ['tipos-cliente'],
            'GET suscription/grades/columns', 'GET suscription/grades/records' => ['grados'],
            'GET suscription/sections/columns', 'GET suscription/sections/records' => ['secciones'],
            'GET banks/records' => ['bancos'],
            'GET currency_types/record/{currency_type}' => ['monedas'],
            'POST operation-types/active/{id}/{active}', 'POST transfer-reason-types',
            'POST item-affectations-igv/active/{id}/{active}', 'POST tribute_concept_types',
            'GET tribute_concept_types/record/{id}', 'DELETE tribute_concept_types/{id}' => ['@session'],
            'GET unit_types/record/{code}' => ['unidades'],
            'POST unit_types/active' => is_string($request->input('id'))
                && !in_array($request->input('id'), \App\Models\Tenant\Catalogs\UnitType::LEGACY_UNIT_TYPES, true)
                && is_bool($request->input('active')) ? ['unidades'] : [],
            'GET expense-types/records' => ['gastos-tipos'],
            'GET expense-reasons/records' => ['gastos-motivos'],
            'GET expense-method-types/records' => ['gastos-metodos'],
            'GET income-types/records' => ['ingresos-tipos'],
            'GET income-reasons/records' => ['ingresos-motivos'],
            'GET payment-method-types/tables', 'GET payment-method-types/records' => ['metodos-cobro'],
            'GET dashboard/widgets/catalog', 'GET dashboard/widgets/layout', 'POST dashboard/widgets/data',
            'PUT dashboard/widgets/layout', 'GET dashboard/filter', 'GET dashboard/kpi' => ['panel'],
            'GET column-visibility/{module}' => match ($request->route('module')) {
                'items_index' => ['productos', 'servicios'],
                'order_notes_index' => ['pedidos'],
                'quotations_index' => ['cotizaciones'],
                'sale_notes_index' => ['notas-venta'],
                'purchases_index' => ['compras'],
                'document_index' => ['facturas'],
                'client_index' => ['clientes', 'proveedores'],
                default => [],
            },
            'GET items/tables', 'GET items/item/tables', 'GET items/import/tables', 'GET establishments/getEstablishmentActive',
            'GET items/export/barcode/last', 'GET item-form-layout/{variant}', 'GET restaurant/preparation-areas',
            'GET items/columns' => ['productos', 'servicios'],
            'GET items/records' => match ($request->input('type')) {
                null => match (true) {
                    $request->query('isRestaurant') === 'true' && in_array('restaurant/list/items', $pages, true)
                        && !$request->boolean('isEcommerce') && $user->type === 'admin' => ['@session'],
                    $request->query('isPharmacy') === 'true' && in_array('digemid', $pages, true)
                        && !$request->boolean('isEcommerce') && !$request->boolean('isRestaurant') => ['@session'],
                    in_array('items_ecommerce', $pages, true) && $user->type === 'admin'
                        && !$request->boolean('isRestaurant') => ['@session'],
                    default => [],
                },
                'PRODUCTS' => ['productos'],
                'SERV' => ['servicios'],
                default => [],
            },
            'GET brands', 'GET brands/columns', 'GET brands/records', 'GET brands/record/{brand}' => ['marcas'],
            'GET categories/record/{category}', 'GET categories/search-data' => ['categorias'],
            'GET web-platforms/record/{brand}' => ['plataformas'],
            'GET bank_accounts/record/{bank_account}', 'POST bank_accounts', 'DELETE bank_accounts/{bank_account}' => ['@session'],
            'GET banks/record/{bank}' => ['bancos'],
            'GET person-types/record/{person}' => ['tipos-cliente'],
            'GET drivers/record/{id}' => ['conductores'],
            'GET dispatchers/record/{id}' => ['transportistas'],
            'GET transports/record/{id}' => ['vehiculos'],
            'GET expense-types/record/{id}' => ['gastos-tipos'],
            'GET expense-reasons/record/{id}' => ['gastos-motivos'],
            'GET expense-method-types/record/{id}' => ['gastos-metodos'],
            'GET income-types/record/{id}' => ['ingresos-tipos'],
            'GET income-reasons/record/{id}' => ['ingresos-motivos'],
            'GET suscription/grades/record/{id}' => ['grados'],
            'GET suscription/sections/record/{id}' => ['secciones'],
            default => [],
        };
        $hotelItem = $action === 'GET documents/search/item/{item}' && in_array('hotels/reception', $pages, true)
            && $user->establishment_id && preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('item'))
            && \Modules\Hotel\Models\HotelRoom::where('establishment_id', $user->establishment_id)
                ->where('item_id', $request->route('item'))->where('active', true)->exists();
        $parent = match ($action) {
            'GET cash-reports/catalog' => 'cash',
            'GET hotels/reception/data', 'POST hotels/reception/search', 'POST hotels/reception/{roomId}/rent/store' => 'hotels/reception',
            'GET hotels/rooms/tables/{id}' => 'hotels/rooms',
            'GET reports/inventory-movements/filter', 'GET reports/inventory-movements/filter-stock-fit' => 'inventory',
            'POST documentary-procedure/files_simplify/store' => 'documentary-procedure/files_simplify/create',
            'POST finances/to-pay/records' => 'finances/to-pay',
            default => self::STORE[$action][1] ?? null,
        };
        if (in_array($action, ['GET pos/history-sales/records', 'GET pos/history-purchases/records'], true)) {
            abort_unless($user->establishment_id && array_intersect(['pos/fast', 'pos/garage'], $pages), 403);
            if ($action === 'GET pos/history-purchases/records') {
                abort_unless($user->type === 'admin' && in_array('purchases', $pages, true), 403);
            }
            abort_if($request->getContent() !== '' || array_diff(array_keys($request->query()), ['form', 'page']), 422);
            $raw = $request->query('form');
            abort_unless(is_string($raw) && strlen($raw) <= 1024, 422);
            $form = json_decode($raw);
            $itemId = $form->item_id ?? null;
            abort_unless((is_int($itemId) || is_string($itemId)) && preg_match('/^[1-9][0-9]{0,17}$/D', $itemId), 422);
            if ($action === 'GET pos/history-sales/records') {
                abort_unless(is_bool($form->all_user ?? null), 422);
                if (!$form->all_user) {
                    abort_unless(is_int($form->customer_id ?? null) && $form->customer_id > 0, 422);
                }
            }
            $parent = in_array('pos/fast', $pages, true) ? 'pos/fast' : 'pos/garage';
        }
        if (in_array($action, ['GET pos/items', 'GET pos/search_items_cat'], true)) {
            abort_unless($user->establishment_id && array_intersect(['pos', 'pos/garage'], $pages)
                && \Modules\Inventory\Models\Warehouse::where('establishment_id', $user->establishment_id)->exists(), 403);
            abort_if(array_diff(array_keys($request->all()), ['input_item', 'cat', 'page', 'limit', 'group_variations', 'garage']), 403);
            $request->validate([
                'input_item' => 'nullable|string|max:255', 'cat' => 'nullable|integer|min:0',
                'page' => 'nullable|integer|min:1|max:100000', 'limit' => 'nullable|integer|min:1|max:1000',
                'group_variations' => 'nullable|boolean', 'garage' => 'nullable|boolean',
            ]);
            $parent = in_array('pos', $pages, true) ? 'pos' : 'pos/garage';
        }
        if (in_array($action, ['GET transfers/items/{warehouse_id}', 'GET transfers/stock/{item_id}/{warehouse_id}',
            'POST transfers/search-items'], true)) {
            $parent = 'transfers/create';
            abort_unless(in_array($parent, $pages, true) && $user->establishment_id, 403);
            if ($request->isMethod('POST')) {
                $request->validate(['params' => 'required|array:warehouse_id,input,search_by_barcode',
                    'params.input' => 'required|string|max:150', 'params.search_by_barcode' => 'required|boolean',
                    'params.warehouse_id' => 'required|integer|min:1']);
                $warehouse = $request->input('params.warehouse_id');
            } else {
                $warehouse = $request->route('warehouse_id');
                abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $warehouse), 403);
            }
            abort_unless(\Modules\Inventory\Models\Warehouse::where('establishment_id', $user->establishment_id)
                ->whereKey($warehouse)->exists(), 403);
            if (($item = $request->route('item_id')) !== null) {
                abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $item)
                    && \Modules\Inventory\Models\ItemWarehouse::where('warehouse_id', $warehouse)->where('item_id', $item)->exists(), 403);
            }
        }
        if ($action === 'GET devolutions/search-items') {
            $parent = 'devolutions/create';
            abort_unless(in_array($parent, $pages, true) && $user->establishment_id, 403);
            $request->validate(['input' => 'required|string|max:150']);
        }
        if ($action === 'GET order-notes/table/{table}') {
            $parent = 'order-notes';
            abort_unless($request->route('table') === 'items' && $user->type === 'admin'
                && $user->establishment_id && in_array($parent, $pages, true), 403);
        }
        if ($action === 'GET order-notes/search/customer/{id}') {
            $customer = $request->route('id');
            abort_unless(in_array('order-notes', $pages, true) && $user->type === 'admin'
                && preg_match('/^[1-9][0-9]{0,17}$/D', $customer)
                && SabPwaQuotations::customers()->whereKey($customer)->exists(), 403);
        }
        if (in_array($action, ['POST order-notes', 'POST order-notes/update', 'GET order-notes/option/tables', 'GET order-notes/record2/{quotation}'], true)) {
            $parent = 'order-notes/create';
            abort_unless(in_array($parent, $pages, true) && $user->establishment_id, 403);
            if ($request->isMethod('POST')) {
                $editing = $action === 'POST order-notes/update';
                abort_if($editing && ($user->type !== 'admin' || !in_array('order-notes', $pages, true)), 403);
                SabPwaOrderNotes::validateForm($request, $editing);
            } elseif ($action === 'GET order-notes/record2/{quotation}') {
                abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('quotation')), 404);
            }
        }
        if (in_array($action, ['GET order-notes/search-items', 'GET documents/search-items'], true)) {
            $parent = $action === 'GET documents/search-items'
                ? collect(['dispatches/create', 'hotels/reception'])->intersect($pages)->first() : 'order-notes/create';
            abort_unless(in_array($parent, $pages, true) && $user->establishment_id, 403);
            if ($action === 'GET documents/search-items') {
                $flags = ['search_item_by_barcode_presentation', 'search_factory_code_items'];
                abort_if(array_diff(array_keys($request->all()), ['input', 'search_by_barcode', ...$flags]), 403);
                $request->validate(array_fill_keys($flags, 'nullable|boolean'));
            } else {
                abort_if(array_diff(array_keys($request->all()), ['input', 'search_by_barcode']), 403);
            }
            $request->validate(['input' => 'required|string|min:3|max:150', 'search_by_barcode' => 'nullable|boolean']);
        }
        if (in_array($action, ['GET sale-opportunities/search/customers', 'GET contracts/search/customers', 'GET order-notes/search/customers',
            'GET sale-notes/search/customers'], true)) {
            $parent = explode('/', $uri)[0].'/create';
            abort_unless(in_array($parent, $pages, true), 403);
            $request->validate(['input' => 'required|string|max:255']);
        }
        if ($action === 'GET documents/search/customers') {
            $parent = in_array('documents/create', $pages, true) ? 'documents/create' : 'contingencies/create';
            abort_unless(in_array($parent, $pages, true), 403);
            $request->validate(['input' => 'nullable|string|max:255', 'document_type_id' => 'required|string|max:4',
                'operation_type_id' => 'nullable|string|max:6']);
        }
        if (in_array($action, ['GET consigneds/search_by_customer/{id}', 'GET consigneds/addresses', 'GET documents/search/customer/{id}'], true)) {
            $addresses = $action === 'GET consigneds/addresses';
            $customerId = $addresses ? $request->query('person_id') : $request->route('id');
            $sources = $action === 'GET documents/search/customer/{id}'
                ? ['dispatches/create', 'order-notes/create'] : ['documents/create', 'sale-notes/create', 'contingencies/create'];
            $parent = collect($sources)->intersect($pages)->first();
            abort_unless($parent
                && is_string($customerId) && preg_match('/^[1-9][0-9]{0,17}$/D', $customerId)
                && \App\Models\Tenant\Person::whereType('customers')->whereIsEnabled()->whereSalesIdentityActive()
                    ->whereFilterCustomerBySeller('customers')->whereKey($customerId)->exists(), 403);
            if ($addresses) {
                $recipient = $request->query('consigned_id');
                abort_unless(is_string($recipient) && preg_match('/^[1-9][0-9]{0,17}$/D', $recipient)
                    && \App\Models\Tenant\PersonAddress::where('person_id', $customerId)->where('consigned_id', $recipient)->exists(), 403);
            }
        }
        if ($action === 'GET downloads/{model}/{type}/{external_id}/{format?}') {
            abort_unless($user->establishment_id && in_array('documents', $pages, true)
                && in_array('facturas', $screens, true), 403);
            $document = \App\Models\Tenant\Document::whereTypeUser()->where('establishment_id', $user->establishment_id)
                ->where('external_id', $request->route('external_id'))->first();
            abort_unless(\App\Services\Fiscal\CurrentLocalInvoicePdf::applies($document, $request->route('format') ?? 'a4'), 403);
            $request->attributes->set('sabInvoicePdf', $document);
            $parent = 'documents';
        }
        $quotation = SabPwaQuotations::allows($request, $pages);
        $report = SabPwaReports::prepare($request, $pages);
        $read = $request->method() === 'GET' && SabPwaPages::canRead($request, $pages);
        if (in_array($action, ['POST series-configurations', 'DELETE series-configurations/{record}'], true)) {
            $branch = $user->establishment_id;
            abort_unless($user->type === 'admin' && $branch && in_array('series-configurations', $pages, true), 403);
            abort_if($request->query->count() || $request->allFiles(), 422);
            if ($request->isMethod('POST')) {
                abort_unless($request->isJson() && !array_diff(array_keys($request->all()),
                    ['id', 'series_id', 'document_type_id', 'series', 'number']), 422);
                $request->validate(['id' => 'prohibited', 'series_id' => 'required|integer|min:1',
                    'document_type_id' => 'required|string|in:01,07,08,09,80', 'series' => 'required|string|max:20',
                    'number' => 'required|integer|min:2|max:2147483647']);
            }
            return \App\Services\SeriesAdministration::transaction(function () use ($request, $branch, $next) {
                $series = \App\Models\Tenant\Series::where('establishment_id', $branch);
                if ($request->isMethod('POST')) {
                    $series->doesntHave('series_configurations')->findOrFail($request->input('series_id'));
                } else {
                    $id = $request->route('record');
                    abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $id), 404);
                    $series->whereHas('series_configurations', fn ($query) => $query->whereKey($id))->firstOrFail();
                }
                return $next($request);
            });
        }
        if ($action === 'POST bussiness_turns') {
            abort_unless($user->type === 'admin' && in_array('bussiness_turns', $pages, true), 403);
            abort_unless($request->isJson() && !$request->query->count() && array_keys($request->all()) === ['id'], 422);
            $request->validate(['id' => 'required|integer|in:1,3']);
            return (new \Modules\BusinessTurn\Models\BusinessTurn())->getConnection()->transaction(function () use ($request, $next) {
                \Modules\BusinessTurn\Models\BusinessTurn::lockForUpdate()->findOrFail($request->input('id'));
                return $next($request);
            });
        }
        if (in_array($action, ['POST configurations/preprinted/generateDispatch', 'GET configurations/preprinted/{template}'], true)) {
            abort_unless($user->type === 'admin' && in_array('configurations/pdf_preprinted_templates', $pages, true), 403);
            $format = $request->isMethod('POST') ? $request->input('base_pdf_template') : $request->route('template');
            abort_unless(!$request->query->count() && !$request->allFiles() && is_string($format)
                && preg_match('/^[a-zA-Z0-9_-]{1,75}$/D', $format)
                && is_file(app_path("CoreFacturalo/Templates/preprinted_pdf/$format/style.css"))
                && is_file(app_path("CoreFacturalo/Templates/preprinted_pdf/$format/dispatch_a4.blade.php"))
                && is_file(public_path("templates/preprinted_pdf/$format/image.png")), 422);
            if ($request->isMethod('POST')) {
                abort_unless($request->isJson() && array_keys($request->all()) === ['base_pdf_template'], 422);
                $request->session()->put('sabPreprintedPreview', ['actor' => $user->id, 'format' => $format, 'until' => time() + 90]);
            } else {
                $preview = $request->session()->pull('sabPreprintedPreview', []);
                abort_unless(($preview['actor'] ?? null) === $user->id && ($preview['format'] ?? null) === $format
                    && ($preview['until'] ?? 0) >= time(), 403);
            }
            return $next($request);
        }
        if ($action === 'GET configurations/getColumnsConfig') {
            $format = $request->query('format_type', 'pdf');
            $view = 'configurations/pdf_templates'.($format === 'ticket' ? '/ticket' : '');
            abort_unless($user->type === 'admin' && $user->establishment_id && in_array($view, $pages, true), 403);
            abort_unless(in_array($format, ['pdf', 'ticket'], true)
                && !$request->getContent() && !array_diff(array_keys($request->query()), ['establishment_id', 'format_type'])
                && $request->query('establishment_id') === (string) $user->establishment_id, 403);
            return $next($request);
        }
        if (in_array($action, ['POST configurations/changeFormat', 'POST configurations/templates/ticket/update'], true)) {
            $ticket = $action === 'POST configurations/templates/ticket/update';
            $page = 'configurations/pdf_templates'.($ticket ? '/ticket' : '');
            abort_unless($user->type === 'admin' && $user->establishment_id && in_array($page, $pages, true), 403);
            abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles()
                && !array_diff(array_keys($request->all()), ['establishment','formats']), 422);
            abort_unless($request->input('establishment') === $user->establishment_id, 403);
            $format = $request->input('formats');
            abort_unless(\App\Models\Tenant\Establishment::availablePdfTemplate($format)
                && is_file(public_path('templates/pdf/'.$format.'/'.($ticket ? 'ticket' : 'image').'.png'))
                && ($ticket || !in_array($format, config('tenant.ticket_only_pdf_templates', []), true)), 422);
            return $next($request);
        }
        if ($action === 'POST mi_tienda_pe/save') {
            abort_unless($user->type === 'admin' && $user->establishment_id && in_array('mi_tienda_pe', $pages, true), 403);
            return SabPwaShop::save($request, $next);
        }
        if ($action === 'POST mill-production') {
            abort_unless(in_array('mill-production/create', $pages, true) && $user->establishment_id, 403);
            return SabPwaProduction::mill($request, $next);
        }
        if (in_array($action, ['POST tasks', 'DELETE tasks/{task}'], true)) {
            abort_unless($user->type === 'admin' && in_array('tasks', $pages, true), 403);
            return SabPwaTasks::schedule($request, $next);
        }
        if ($action === 'POST offline-configurations') {
            abort_unless($user->type === 'admin' && in_array('offline-configurations', $pages, true), 403);
            abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles()
                && !array_diff(array_keys($request->all()), ['id', 'is_client']) && is_bool($request->input('is_client')), 422);
            $configuration = \Modules\Offline\Models\OfflineConfiguration::firstOrFail();
            abort_unless($request->input('id') === $configuration->id, 403);
            if ($request->boolean('is_client')) {
                abort_unless($configuration->token_server && filter_var($configuration->url_server, FILTER_VALIDATE_URL)
                    && parse_url($configuration->url_server, PHP_URL_SCHEME) === 'https', 422,
                    'Configure el servidor y el token desde la administración web antes de activar el modo cliente.');
            }
            $configuration->update(['is_client' => $request->boolean('is_client')]);
            return response()->json(['success' => true, 'message' => 'Configuración offline actualizada']);
        }
        if (str_starts_with($uri, 'configurations/webhooks/')) {
            abort_unless($user->type === 'admin' && ($webRead || in_array('configurations/webhooks', $pages, true)), 403);
            if (in_array($action, ['POST configurations/webhooks/store', 'DELETE configurations/webhooks/destroy/{id}'], true)) {
                return SabPwaWebhooks::draft($request, $next);
            }
        }
        if (in_array($action, ['POST purchases', 'POST purchases/update', 'GET purchases/edit/{id}',
            'GET purchases/record/{document}'], true)) {
            if ($request->isMethod('POST')) {
                return SabPwaPurchases::handle($request, $pages, $next);
            }
            SabPwaPurchases::authorizeRead($request, $pages);
        }
        if ($action === 'GET purchases/print/{external_id}/{format?}') {
            abort_unless($user->establishment_id && in_array('purchases/create', $pages, true)
                && $user->canAccessSuppliers(true), 403);
            abort_unless($request->route('format') === 'a4' && \Illuminate\Support\Str::isUuid($request->route('external_id')), 404);
            $purchase = SabPwaPurchases::visible($request)->where('external_id', $request->route('external_id'))->firstOrFail();
            $request->attributes->set('sabPurchasePdf', $purchase);
            $parent = 'purchases/create';
        }
        $preferences = match ($action) {
            'POST configurations/price-display-decimals' => ['advanced', ['price_display_decimals']],
            'POST whatsapp-bot/commands' => ['whatsapp-bot/configuration',
                ['bot_trigger_command', 'bot_pause_command', 'bot_exit_command']],
            default => null,
        };
        if ($preferences) {
            [$page, $fields] = $preferences;
            abort_unless($user->type === 'admin' && in_array($page, $pages, true), 403);
            abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles()
                && !array_diff(array_keys($request->all()), $fields), 422);
            if ($page === 'whatsapp-bot/configuration') {
                $request->validate(array_fill_keys($fields, ['required', 'string', 'max:20', 'not_regex:/[<>]/']));
            }
        }
        if ($action === 'GET purchase-settlements/record/{document}') {
            abort_unless($user->establishment_id && in_array('purchase-settlements/create', $pages, true), 403);
            $key = $request->route('document');
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $key), 404);
            \App\Models\Tenant\PurchaseSettlement::whereTypeUser()->where('establishment_id', $user->establishment_id)
                ->where('user_id', $user->id)->findOrFail($key);
        }
        if ($action === 'POST purchase-settlements') {
            abort_unless(in_array('purchase-settlements/create', $pages, true), 403);
            \App\Services\Fiscal\PurchaseSettlementPolicy::assertAvailable($request->input('document_type_id'));
            abort(403);
        }
        $companyForm = $action === 'POST companies' && $user->type === 'admin'
            && in_array('companies/create', $pages, true);
        if ($companyForm) {
            $company = \App\Models\Tenant\Company::query()->first(['id', 'number']);
            abort_unless($company && $request->input('id') === $company->id
                && $request->input('number') === $company->number, 403);
            $request->validate([
                'name' => ['required', 'string', 'max:255', 'not_regex:/[<>]/'],
                'trade_name' => ['required', 'string', 'max:255', 'not_regex:/[<>]/'],
                'title_web' => ['required', 'string', 'max:255', 'not_regex:/[<>]/'],
                'fiscal_profile' => 'prohibited',
            ]);
            $request->replace($request->only('id', 'number', 'name', 'trade_name', 'title_web'));
        }
        $appColors = $action === 'POST app/configurations' && $user->type === 'admin'
            && in_array('app/configuration', $pages, true);
        if ($appColors) {
            $request->validate([
                'theme_color' => 'present|nullable|in:blue,dark,red',
                'primary_color' => ['present', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            ]);
            $request->replace($request->only('theme_color', 'primary_color'));
        }
        $visual = $action === 'POST configurations/visual_settings'
            && in_array('configuration.configuration_visual', $permissions, true);
        abort_unless($action === 'GET purchase-settlements/record/{document}' || $preferences || $companyForm || $appColors || $visual || SabPwaPurchaseOrders::allows($request, $pages) || SabPwaIncome::allows($request, $pages) || SabPwaExpenses::allows($request, $pages) || SabPwaBankLoans::allows($request, $pages) || SabPwaRestaurant::allows($request, $pages) || SabPwaProduction::allows($request, $pages)
            || SabPwaSaleNotes::allows($request, $pages) || SabPwaDeliveries::allows($request, $pages) || SabPwaInvoices::allows($request, $pages) || $hotelItem || $quotation || $report || $read || $webRead || SabPwaPages::auxiliary($request, $pages)
            || in_array($parent, $pages, true) || array_intersect([...$screens, '@session'], $required), 403);
        $effective = array_diff($request->route()->middleware(), $request->route()->excludedMiddleware());
        if ($request->isMethod('GET') && $request->headers->has('X-SAB-Module')
            && !$request->expectsJson() && $request->acceptsHtml()) {
            $layout = hash('sha256', serialize([$user->id, $user->establishment_id, $user->type, $permissions, $pages,
                $request->session()->token(), is_file(public_path('build/manifest.json')) ? filemtime(public_path('build/manifest.json')) : null]));
            $module = new SabPwaModule($layout, $request->header('X-SAB-Module') === $layout);
            $request->attributes->set('sabPwaModule', $module);
        }
        $response = in_array('locked.tenant', $effective, true)
            ? $next($request) : app(LockedTenant::class)->handle($request, $next);
        if (in_array($action, ['GET configurations/record', 'GET persons/tables',
            'GET companies/record', 'GET configurations/apiruc', 'GET payment-configurations/record',
            'GET users/records', 'GET offline-configurations/record', 'GET restaurant/get-users', 'GET qrapi/configuration',
            'POST full_suscription/CommonData', 'POST suscription/CommonData'], true) && $response instanceof \Illuminate\Http\JsonResponse) {
            $payload = $response->getData(true);
            if ($action === 'GET qrapi/configuration') {
                $payload = array_intersect_key($payload, array_flip([
                    'qr_api_enable_ws', 'qr_api_use_bot_instance', 'qr_api_instance_adopted', 'qr_api_pdf_format',
                ]));
            }
            if ($action === 'GET users/records') {
                foreach (array_keys($payload['data'] ?? []) as $index) {
                    unset($payload['data'][$index]['api_token']);
                }
            }
            if ($action === 'GET restaurant/get-users') {
                foreach (array_keys($payload['data'] ?? []) as $index) {
                    unset($payload['data'][$index]['restaurant_pin']);
                }
            }
            if ($action === 'GET payment-configurations/record') {
                $payload = ['data' => array_intersect_key($payload['data'] ?? [], array_flip([
                    'id', 'enabled_yape', 'enabled_mp', 'enabled_izipay', 'has_access_token_mp',
                ]))];
            }
            $response->setData(self::withoutCredentials($payload));
        }
        // Claims dialogs also use these catalogs. A lookup must not grant the administration payload.
        if (in_array('claims', $pages, true) && $user->type === 'admin') {
            $fields = match ($action) {
                'GET users/records' => !in_array('users', $pages, true) ? ['id', 'name', 'active'] : [],
                'GET establishments/records' => !in_array('establishments', $pages, true)
                    ? ['id', 'code', 'description', 'address', 'telephone', 'email'] : [],
                default => [],
            };
            if ($fields && $response->isSuccessful()) {
                $rows = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
                $response = response()->json(['data' => array_map(fn ($row) => array_intersect_key($row, array_flip($fields)), $rows)]);
            }
        }
        if ($report && str_ends_with($uri, '/filter') && $response instanceof \Illuminate\Http\JsonResponse) {
            $payload = $response->getData(true);
            $payload['establishments'] = array_values(array_filter($payload['establishments'] ?? [],
                fn ($row) => (int) $row['id'] === (int) $user->establishment_id));
            $response->setData($payload);
        }
        if ($response->isRedirection()) {
            // Never forward window headers to a redirect target.
            abort(403);
        }
        if ($response instanceof \Illuminate\Http\Response && $response->getOriginalContent() instanceof \Illuminate\Contracts\View\View) {
            if (isset($module) && $module->payload && $response->isSuccessful()) {
                return response()->json($module->payload, 200, [
                    'X-SAB-View' => 'module', 'Cache-Control' => 'private, no-store',
                ]);
            }
            $response->headers->set('X-SAB-View', 'tenant');
        }
        return $response;
    }

    public static function withoutCredentials(array $payload): array
    {
        foreach (['api_service_token', 'qrchat_app_key', 'qrchat_auth_key', 'smtp_password',
            'integrated_query_client_secret', 'integrated_query_client_id', 'smtp_user', 'qr_api_key_ws',
            'smtp_host', 'smtp_port', 'smtp_encryption', 'qr_api_url_ws', 'qr_api_waha_server_key', 'evolution_waha_server_key', 'token_apiruc', 'url_apiruc', 'token_server', 'url_server'] as $secret) {
            unset($payload[$secret], $payload['data'][$secret]);
        }
        return $payload;
    }
}
