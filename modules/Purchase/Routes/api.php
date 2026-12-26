<?php

$hostname = app(App\Tenancy\Contracts\CurrentHostname::class);
if ($hostname) {
    Route::domain($hostname->fqdn)->group(function() {

        Route::middleware(['auth:api', 'locked.tenant', 'tenant.access:purchases.purchases_list,purchases.purchases_create'])->group(function() {

            Route::post('purchase/email', 'Api\PurchaseController@email')->middleware('tenant.access:purchases.purchases_list');

            Route::prefix('purchases')->group(function () {
                Route::get('records', 'Api\PurchaseController@records')->middleware('tenant.access:purchases.purchases_list');
                Route::get('tables', 'Api\PurchaseController@tables');
                Route::get('suppliers', 'Api\PurchaseController@suppliers');
                Route::get('search-suppliers', 'Api\PurchaseController@searchSuppliers');
                Route::get('item-tables', 'Api\PurchaseController@item_tables');
                Route::get('table/{table}', 'Api\PurchaseController@table');
                Route::post('', 'Api\PurchaseController@store');
            });

        });

    });
}
