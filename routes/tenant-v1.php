<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Tenant\Api\V1\InquiryController;
use App\Http\Middleware\IntegrationOperation;
use Modules\Suscription\Http\Controllers\PlansSuscriptionController;
use Modules\Suscription\Http\Controllers\PaymentsSuscriptionController;

// Registered inside the authenticated, identified and unlocked tenant API.
Route::get('company', [InquiryController::class,'company'])->middleware('tenant.access:configuration');
Route::get('payment-methods', [InquiryController::class,'paymentMethods'])->middleware('tenant.access:finance.cash');

$items = Route::get('items', [\App\Http\Controllers\Tenant\Api\V1\DirectoryController::class,'index'])
    ->middleware('tenant.access:items.items');
$items->setAction($items->getAction() + ['resource'=>'products']);
Route::get('purchases/{id}', 'Tenant\Api\PurchaseController@record')->whereNumber('id')
    ->middleware(['tenant.access:purchases.purchases_list', IntegrationOperation::class]);
Route::get('quotations/{id}', 'Tenant\Api\QuotationController@record')->whereNumber('id')
    ->middleware(['tenant.access:preventa.quotations', IntegrationOperation::class]);
Route::get('sale-notes/{id}', 'Tenant\Api\SaleNoteController@record')->whereNumber('id')
    ->middleware(['tenant.access:documents.sale_notes', IntegrationOperation::class]);
$openDrawer = Route::get('cash/available',[\App\Http\Controllers\Tenant\Api\V1\DirectoryController::class,'index'])->middleware('tenant.access:finance.cash');
$openDrawer->setAction($openDrawer->getAction() + ['resource'=>'cash-drawers']);
Route::get('cash/{cash}/preview', 'Tenant\Api\CashController@previewClose')->whereNumber('cash')
    ->middleware(['tenant.access:finance.cash', IntegrationOperation::class]);
foreach (['documents'=>'documents.list_document','items'=>'items.items','quotations'=>'preventa.quotations'] as $report=>$permission) {
    $access = ['tenant.access:reports', 'tenant.access:'.$permission];
    if ($report === 'items') $access[] = 'tenant.access:documents.list_document';
    Route::get('reports/'.$report,[InquiryController::class,'report'])->middleware($access);
}
foreach (['cash-reports/catalog','cash-reports/daily','cash-reports/{type}/{cash}'] as $uri) {
    Route::get($uri,[InquiryController::class,'cash'])->whereNumber('cash')->middleware('tenant.access:finance.cash');
}

Route::middleware(['tenant.access:documents.list_document', IntegrationOperation::class])->group(function () {
    Route::get('documents/{id}', 'Tenant\Api\DocumentController@record')->whereNumber('id');
    Route::get('documents/{document}/retentions', 'Tenant\DocumentFiscalController@retentions')->whereNumber('document');
    Route::get('documents/{document}/payments', 'Tenant\DocumentPaymentController@records')->whereNumber('document');
    Route::post('documents/{document}/query-hka', 'Tenant\DocumentFiscalController@queryHka')->whereNumber('document')->middleware(\App\Http\Middleware\TenantMutation::class);
});

$mutation = \App\Http\Middleware\TenantMutation::class;
foreach (['categories'=>'Category','brands'=>'Brand'] as $resource=>$name) {
    $controller = 'Modules\\Item\\Http\\Controllers\\'.$name.'Controller';
    Route::prefix($resource)->middleware('tenant.access:items.items_'.$resource)
        ->group(function () use ($controller, $mutation) {
            Route::get('/', [$controller, 'records']);
            Route::get('{id}', [$controller, 'record'])->whereNumber('id');
            Route::post('/', [$controller, 'store'])->middleware($mutation);
            Route::put('{id}', [$controller, 'store'])->whereNumber('id')->middleware($mutation);
            Route::delete('{id}', [$controller, 'destroy'])->whereNumber('id')->middleware($mutation);
        });
}

Route::post('items', 'Tenant\Api\MobileController@item')->middleware(['tenant.access:items.items', $mutation]);
Route::put('items/{id}', 'Tenant\Api\MobileController@updateItem')->whereNumber('id')
    ->middleware(['tenant.access:items.items', $mutation]);
Route::post('customers', 'Tenant\Api\MobileController@person')->middleware(['tenant.access:persons.clients', $mutation]);
$quotation = Route::post('quotations', 'Tenant\Api\QuotationController@store')->middleware(['tenant.access:preventa.quotations', $mutation]);
$alias = Route::post('payments', 'Tenant\DocumentPaymentController@store')->middleware(['tenant.access:documents.list_document', $mutation, IntegrationOperation::class]);
Route::middleware(['tenant.access:full_suscription_app','check.email.verified'])
    ->prefix('subscriptions')->group(function () use ($mutation) {
        Route::post('plans', [PlansSuscriptionController::class, 'store'])->middleware(['tenant.access:suscription_app.suscription_app_plans', $mutation, \App\Http\Middleware\SubscriptionInput::class]);
        Route::post('payments', [PaymentsSuscriptionController::class, 'store'])
            ->middleware(['tenant.access:suscription_app.suscription_app_payments', $mutation, \App\Http\Middleware\SubscriptionInput::class]);
    });
$retention = Route::post('documents/retentions', 'Tenant\DocumentFiscalController@retentionStore')
    ->middleware(['tenant.access:documents.list_document', $mutation]);

$quotation->middleware(IntegrationOperation::class);
$quotation->setAction($quotation->getAction() + ['parent'=>'quotations','operation'=>'create']);
$alias->setAction($alias->getAction() + [
    'parent'=>'documents', 'operation'=>'payment-alias', 'foreign'=>'document_id','payments'=>'document_payments',
]);
$retention->middleware(IntegrationOperation::class);
$retention->setAction($retention->getAction() + ['parent'=>'documents','operation'=>'retention']);

require __DIR__.'/integration-directory.php';

require __DIR__.'/integration-commerce.php';
require __DIR__.'/integration-services.php';

Route::get('catalogs/payment-destinations',[InquiryController::class,'destinations'])->middleware('tenant.access:finance.cash');
Route::post('price-labels/order',[InquiryController::class,'reorder'])->middleware(['tenant.access:items.items',$mutation]);

Route::get('cash-settings',[InquiryController::class,'cash'])->middleware(['tenant.access:configuration','tenant.access:finance.cash']);
Route::put('cash-settings',[InquiryController::class,'cash'])->middleware(['tenant.access:configuration','tenant.access:finance.cash',$mutation]);
