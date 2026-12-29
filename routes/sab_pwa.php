<?php

use App\Http\Controllers\Tenant\SabPwaController;
use App\Http\Controllers\Tenant\SabPwaCashController;
use App\Http\Controllers\Tenant\SabPwaReportController;
use App\Http\Controllers\Tenant\SabPwaDashboardController;
use App\Http\Controllers\Tenant\SabPwaDocumentController;
use App\Http\Controllers\Tenant\SabPwaReferenceController;
use App\Http\Middleware\SabPwaAccess;
use App\Http\Controllers\Tenant\SabPwaCatalogController;
use Illuminate\Support\Facades\Route;

Route::get('contexto', [SabPwaController::class, 'context'])->block(30, 10);
Route::get('acceso', [SabPwaController::class, 'accessForm'])->block(30, 10);
Route::post('login', [SabPwaController::class, 'login'])->middleware('throttle:10,1')->block(30, 10);
Route::post('logout', [SabPwaController::class, 'logout'])->block(30, 10);
Route::get('pasarelas', [SabPwaController::class, 'enabledCheckouts'])
    ->middleware(['auth:web', 'locked.tenant'])->block(30, 10);
// Read-only POST keeps the search text out of URL logs.
Route::post('productos', [SabPwaController::class, 'products'])
    ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':productos'])->block(30, 10);

Route::post('servicios', [SabPwaController::class, 'products'])->defaults('kind', 'service')
    ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':servicios'])->block(30, 10);

foreach (['clientes' => 'customers', 'proveedores' => 'suppliers'] as $path => $type) {
    Route::post($path, [SabPwaController::class, 'people'])->defaults('personType', $type)
        ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':'.$path])->block(30, 10);
}

foreach (array_keys(SabPwaCatalogController::CATALOGS) as $catalog) {
    Route::middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':'.$catalog])->group(function () use ($catalog) {
        Route::post($catalog, [SabPwaCatalogController::class, 'records'])->defaults('catalog', $catalog)->block(30, 10);
        Route::post($catalog.'/guardar', [SabPwaCatalogController::class, 'save'])->defaults('catalog', $catalog)->block(30, 10);
        if ($catalog === 'tramites-requisitos') {
            Route::post($catalog.'/filtrar', [SabPwaCatalogController::class, 'filterRequirements'])->block(30, 10);
            Route::put($catalog.'/editar', [SabPwaCatalogController::class, 'editRequirement'])->block(30, 10);
        }
        if (str_starts_with($catalog, 'hotel-') || str_starts_with($catalog, 'tramites-')) {
            Route::post($catalog.'/crear', [SabPwaCatalogController::class, 'createCatalogRecord'])
                ->defaults('catalog', $catalog)->block(30, 10);
            Route::put($catalog.'/{id}', [SabPwaCatalogController::class, 'updateCatalogRecord'])
                ->whereNumber('id')->defaults('catalog', $catalog)->block(30, 10);
        }
        Route::delete($catalog.'/{id}', [SabPwaCatalogController::class, 'destroy'])
            ->whereNumber('id')->defaults('catalog', $catalog)->block(30, 10);
    });
}

Route::prefix('payment-method-types')
    ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':metodos-cobro'])
    ->group(function () {
        $controller = \Modules\Sale\Http\Controllers\PaymentMethodTypeController::class;
        Route::get('tables', [$controller, 'tables'])->block(30, 10);
        Route::get('records', [$controller, 'records'])->block(30, 10);
        Route::get('record/{id}', [$controller, 'record'])->block(30, 10);
        Route::post('active', [$controller, 'active'])->block(30, 10);
        Route::post('/', [$controller, 'store'])->block(30, 10);
        Route::put('{id}', [$controller, 'update'])->block(30, 10);
        Route::delete('{id}', [$controller, 'destroy'])->block(30, 10);
    });

foreach (array_keys(SabPwaReportController::REPORTS) as $report) {
    Route::post($report, [SabPwaReportController::class, 'records'])->defaults('report', $report)
        ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':'.$report])->block(30, 10);
}

foreach (['unidades', 'monedas'] as $catalog) {
    Route::middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':'.$catalog])->group(function () use ($catalog) {
        Route::post($catalog, [SabPwaReferenceController::class, 'records'])->defaults('catalog', $catalog)->block(30, 10);
        Route::post($catalog.'/guardar', [SabPwaReferenceController::class, 'update'])->defaults('catalog', $catalog)->block(30, 10);
    });
}

foreach (array_keys(SabPwaDocumentController::DOCUMENTS) as $document) {
    Route::post($document, [SabPwaDocumentController::class, 'records'])->defaults('document', $document)
        ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':'.$document])->block(30, 10);
}

foreach (['panel' => 'dashboard', 'mi-inicio' => 'seller'] as $screen => $method) {
    Route::post($screen, [SabPwaDashboardController::class, $method])
        ->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':'.$screen])->block(30, 10);
}

Route::prefix('caja')->middleware(['auth:web', 'locked.tenant', SabPwaAccess::class.':caja'])->group(function () {
    Route::post('/', [SabPwaCashController::class, 'records'])->block(30, 10);
    Route::post('abrir', [SabPwaCashController::class, 'open'])->block(30, 10);
    Route::get('close/{id}/preview', [SabPwaCashController::class, 'previewClose'])->whereNumber('id')->block(30, 10);
    Route::post('close/{id}', [SabPwaCashController::class, 'close'])->whereNumber('id')->block(30, 10);
});
