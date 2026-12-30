<?php

use Illuminate\Support\Facades\Route;
use Modules\Report\Http\Controllers\Api\ReportController;
use Modules\Suscription\Http\Controllers\PlansSuscriptionController;
use Modules\Suscription\Http\Controllers\PaymentsSuscriptionController;

// Registered inside the authenticated, identified and unlocked tenant API.
Route::get('company', 'Tenant\Api\CompanyController@record')->middleware('tenant.access:configuration');
Route::get('series', 'Tenant\Api\MobileController@getSeries')->middleware('tenant.access:documents');
Route::get('payment-methods', 'Tenant\Api\MobileController@getPaymentmethod')->middleware('tenant.access:finance.cash');

Route::get('items', 'Tenant\Api\SellnowController@items')->middleware('tenant.access:items.items');
Route::get('customers', 'Tenant\Api\CompanyController@searchCustomers')->middleware('tenant.access:persons.clients');
Route::get('purchases/{id}', 'Tenant\Api\PurchaseController@record')->whereNumber('id')
    ->middleware('tenant.access:purchases.purchases_list');
Route::get('quotations/{id}', 'Tenant\Api\QuotationController@record')->whereNumber('id')
    ->middleware('tenant.access:preventa.quotations');
Route::get('sale-notes/{id}', 'Tenant\Api\SaleNoteController@record')->whereNumber('id')
    ->middleware('tenant.access:documents.sale_notes');
Route::get('cash/available', 'Tenant\Api\CashController@cash_available')->middleware('tenant.access:finance.cash');
Route::get('cash/{cash}/preview', 'Tenant\Api\CashController@previewClose')->whereNumber('cash')
    ->middleware('tenant.access:finance.cash');
Route::middleware('tenant.access:reports')->prefix('reports')->group(function () {
    Route::get('documents', [ReportController::class, 'documents']);
    Route::get('items', [ReportController::class, 'generalItems']);
    Route::get('quotations', [ReportController::class, 'quotations']);
});
Route::middleware(['tenant.access:full_suscription_app','check.email.verified'])
    ->prefix('subscriptions')->group(function () {
        Route::get('plans', [PlansSuscriptionController::class, 'Records']);
        Route::get('payments', [PaymentsSuscriptionController::class, 'Records']);
    });
Route::middleware('tenant.access:documents.list_document')->group(function () {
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
Route::post('quotations', 'Tenant\Api\QuotationController@store')->middleware(['tenant.access:preventa.quotations', $mutation]);
Route::post('payments', 'Tenant\DocumentPaymentController@store')->middleware(['tenant.access:documents.list_document', $mutation]);
Route::middleware(['tenant.access:full_suscription_app','check.email.verified'])
    ->prefix('subscriptions')->group(function () use ($mutation) {
        Route::post('plans', [PlansSuscriptionController::class, 'store'])->middleware($mutation);
        Route::post('payments', [PaymentsSuscriptionController::class, 'store'])->middleware($mutation);
    });
Route::post('documents/retentions', 'Tenant\DocumentFiscalController@retentionStore')
    ->middleware(['tenant.access:documents.list_document', $mutation]);
