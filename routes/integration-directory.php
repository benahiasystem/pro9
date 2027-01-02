<?php

use App\Http\Controllers\Tenant\Api\V1\DirectoryController;
use App\Http\Controllers\Tenant\Api\V1\StaffController;
use App\Http\Controllers\Tenant\BankAccountController;
use App\Http\Controllers\Tenant\EstablishmentController;
use App\Http\Controllers\Tenant\PriceLabelController;
use App\Http\Controllers\Tenant\SeriesController;
use App\Http\Controllers\Tenant\UserController;
use App\Http\Middleware\IntegrationWrite;
use App\Http\Middleware\TenantMutation;
use Illuminate\Support\Facades\Route;
use Modules\Dispatch\Http\Controllers\DispatcherController;
use Modules\Dispatch\Http\Controllers\DriverController;
use Modules\Dispatch\Http\Controllers\TransportController;
use Modules\Expense\Http\Controllers\ExpenseMethodTypeController;
use Modules\Expense\Http\Controllers\ExpenseReasonController;
use Modules\Expense\Http\Controllers\ExpenseTypeController;
use Modules\Finance\Http\Controllers\IncomeReasonController;
use Modules\Finance\Http\Controllers\IncomeTypeController;
use Modules\Inventory\Http\Controllers\WarehouseController;
use Modules\Sale\Http\Controllers\PaymentMethodTypeController;

// Resource names, projection and permission are server-side. Route parameters
// are reserved for IDs, so Laravel resolves web FormRequests normally.
$access = [
    'establishments'=>'establishments', 'series'=>'establishments', 'warehouses'=>'inventory',
    'products'=>'items.items','customers'=>'persons.clients',
    'users'=>'establishments.users', 'bank-accounts'=>'configuration', 'categories'=>'items.items_categories',
    'brands'=>'items.items_brands', 'drivers'=>'guia.drivers', 'dispatchers'=>'guia.dispatchers', 'transports'=>'guia.transports',
    'expense-types'=>'purchases.purchases_expenses', 'expense-reasons'=>'purchases.purchases_expenses',
    'expense-method-types'=>'purchases.purchases_expenses', 'income-types'=>'finance.finances_incomes',
    'income-reasons'=>'finance.finances_incomes', 'payment-method-types'=>'configuration',
    'price-labels'=>'items.items',
    'inventory/transactions'=>'inventory','inventory/returns'=>'inventory.inventory_devolutions',
    'cash-drawers'=>'finance.cash',
    'inventory/stock'=>'inventory', 'inventory/kardex'=>'inventory.inventory_report_kardex',
    'inventory/transfers'=>'inventory.inventory_transfers', 'inventory/devolution-reasons'=>'inventory.inventory_devolutions',
    'inventory/devolutions'=>'inventory.inventory_devolutions', 'item-lots'=>'items.items_lots',
    'item-lots-groups'=>'items.items_lots', 'purchases'=>'purchases.purchases_list',
    'sale-notes'=>'documents.sale_notes', 'quotations'=>'preventa.quotations',
    'order-notes'=>'preventa.order-note', 'documents'=>'documents.list_document', 'documents/notes'=>'documents.list_document',
    'expenses'=>'purchases.purchases_expenses', 'incomes'=>'finance.finances_incomes',
    'subscriptions/periods'=>'suscription_app.suscription_app_plans',
    'subscriptions/receipts'=>'suscription_app.suscription_app_payments',
    'subscriptions/plans'=>'suscription_app.suscription_app_plans',
    'subscriptions/subscribers'=>'suscription_app.suscription_app_payments',
    'subscriptions'=>'suscription_app.suscription_app_payments',
    'subscriptions/payments'=>'suscription_app.suscription_app_payments', 'subscriptions/orders'=>'suscription_app.suscription_app_pending_payments',
];

$writers = [
    'establishments'=>EstablishmentController::class,
    'series'=>SeriesController::class,
    'warehouses'=>WarehouseController::class,
    'users'=>UserController::class,
    'bank-accounts'=>BankAccountController::class,
    'expense-types'=>ExpenseTypeController::class,
    'expense-reasons'=>ExpenseReasonController::class,
    'expense-method-types'=>ExpenseMethodTypeController::class,
    'income-types'=>IncomeTypeController::class,
    'income-reasons'=>IncomeReasonController::class,
    'drivers'=>DriverController::class,
    'transports'=>TransportController::class,
    'dispatchers'=>DispatcherController::class,
    'payment-method-types'=>PaymentMethodTypeController::class,
    'price-labels'=>PriceLabelController::class,
];

foreach (DirectoryController::RESOURCES as $resource => [$table]) {
    $catalog = str_starts_with($resource, 'catalogs/');
    $subscriptions = $resource === 'subscriptions' || str_starts_with($resource, 'subscriptions/');
    $middleware = ['tenant.access:'.($catalog ? 'documents,items,configuration' : $access[$resource])];
    if ($subscriptions) {
        $middleware[] = 'tenant.access:full_suscription_app';
        $middleware[] = 'check.email.verified';
    }
    $register = static function (string $method, string $suffix, string $controller, string $action) use ($resource, $middleware) {
        $route = Route::match([$method], $resource.$suffix, [$controller, $action])->middleware($middleware);
        $route->setAction($route->getAction() + ['resource'=>$resource]);
        if ($suffix !== '') {
            $route->where('id', $resource === 'payment-method-types' ? '[A-Za-z0-9]{1,10}' : '[1-9][0-9]{0,17}');
        }
        if ($method !== 'GET') {
            $route->middleware([TenantMutation::class, IntegrationWrite::class]);
        }
    };
    $register('GET', '', DirectoryController::class, 'index');
    if (!$catalog && !in_array($resource, ['purchases','sale-notes','quotations','documents'], true)) {
        $register('GET', '/{id}', DirectoryController::class, 'show');
    }
    if (!isset($writers[$resource])) {
        continue;
    }
    $controller = $writers[$resource];
    $register('POST', '', $controller, 'store');
    if ($resource === 'users') {
        $register('PUT', '/{id}', StaffController::class, 'rename');
        $register('POST', '/{id}/toggle', $controller, 'changeActive');
        continue;
    }
    $update = in_array($resource, ['price-labels','payment-method-types'], true) ? 'update' : 'store';
    $register('PUT', '/{id}', $controller, $update);
    if (!in_array($resource, ['establishments','warehouses'], true)) {
        $register('DELETE', '/{id}', $controller, 'destroy');
    }
}

$stock = Route::get('items/{item}/stock', [DirectoryController::class,'index'])
    ->whereNumber('item')->middleware('tenant.access:inventory');
$stock->setAction($stock->getAction() + ['resource'=>'inventory/stock']);
