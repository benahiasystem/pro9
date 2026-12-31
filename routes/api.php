<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Tenant\ConfigurationImageController;

Route::get('generate_token', 'Tenant\Api\MobileController@getSeries');
if (config('tenant.public_document_search_enabled')) {
    Route::post('consultas/search', 'System\PublicDocumentSearchController@searchApi')
        ->middleware('throttle:30,1')
        ->name('api.public_search.search');
}

// Envío de WhatsApp desde el número conectado al superadmin, para servicios
// externos. Auth propia por token (Authorization: Bearer), ver
// System\Api\WhatsAppNotifyApiController.
Route::prefix('whatsapp-notify')->middleware('throttle:30,1')->group(function () {
    Route::post('text', 'System\Api\WhatsAppNotifyApiController@text')->name('api.whatsapp_notify.text');
    Route::post('media', 'System\Api\WhatsAppNotifyApiController@media')->name('api.whatsapp_notify.media');
    Route::post('pdf', 'System\Api\WhatsAppNotifyApiController@pdf')->name('api.whatsapp_notify.pdf');
});

$hostname = app(App\Tenancy\Contracts\CurrentHostname::class);
if ($hostname) {
    Route::domain($hostname->fqdn)->group(function () {
        Route::post('configurations/default-image', [ConfigurationImageController::class, 'upload']);
        Route::post('login', 'Tenant\Api\MobileController@login');

        Route::prefix('v1')->middleware([
            \App\Http\Middleware\IntegrationBearer::class, 'auth:api', 'locked.tenant',
            \App\Http\Middleware\TenantIntegration::class, 'throttle:60,1',
        ])->group(base_path('routes/tenant-v1.php'));

        Route::middleware(['auth:api', 'locked.tenant'])->group(function () {
            Route::post('certificates-qztray/sign', 'Tenant\CertificateQzTrayController@sign')->middleware('throttle:60,1');
            // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
            Route::post('document_payments', 'Tenant\DocumentPaymentController@store');
            Route::get('document_payments/records/{document}', 'Tenant\DocumentPaymentController@records');
            Route::get('document_payments/document/{document}', 'Tenant\DocumentPaymentController@document');
            Route::delete('document_payments/{payment}', 'Tenant\DocumentPaymentController@destroy');
            Route::get('documents/retention/concepts', 'Tenant\IvaRetentionController@concepts');
            Route::get('documents/retention/{document}', 'Tenant\DocumentFiscalController@retentions');
            Route::post('documents/retention', 'Tenant\DocumentFiscalController@retentionStore');
            Route::post('documents/retention/upload', 'Tenant\DocumentFiscalController@upload');
            Route::post('documents/retention/proposal', 'Tenant\IvaRetentionController@proposal');
            Route::post('documents/retention/upload-draft', 'Tenant\IvaRetentionController@upload');
            Route::get('documents/retention/{id}/attachment', 'Tenant\IvaRetentionController@attachment');
            Route::post('documents/retention/{id}/query-hka', 'Tenant\IvaRetentionController@query');
            Route::post('documents/retention/{id}/retry-hka', 'Tenant\IvaRetentionController@retry');
            Route::post('documents/retention/{id}/reverse', 'Tenant\IvaRetentionController@reverse');
            Route::post('documents/{document}/prepare-hka', 'Tenant\DocumentFiscalController@prepare');
            Route::post('documents/{document}/free-form-control', 'Tenant\DocumentFiscalController@registerFreeFormControl');
            Route::get('documents/{document}/free-form-control', 'Tenant\DocumentFiscalController@freeFormControl');
            Route::post('documents/{document}/send-hka', 'Tenant\DocumentFiscalController@sendHka');
            Route::post('documents/{document}/query-hka-email', 'Tenant\DocumentFiscalController@queryHkaEmail');
            Route::get('documents/{external_id}/download-pdf/{format}', 'Tenant\DocumentPdfController@download')->where('format', 'a4|a5|ticket');
            Route::post('documents/{document}/query-hka', 'Tenant\DocumentFiscalController@queryHka');
            // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
            //MOBILE

            Route::get('stats/{startDate}/{endDate}', 'Tenant\Api\MobileController@stats');
            Route::get('record/qrapi', 'Tenant\Api\MobileController@record_qrapi');
            Route::get('document/series', 'Tenant\Api\MobileController@getSeries');
            Route::get('document/series-dispatch', 'Tenant\Api\MobileController@getSeriesDispatch');
            Route::get('document/paymentmethod', 'Tenant\Api\MobileController@getPaymentmethod');
            Route::get('document/tables', 'Tenant\Api\MobileController@tables');
            Route::get('document/customers', 'Tenant\Api\MobileController@customers');
            Route::post('document/email', 'Tenant\Api\MobileController@document_email');
            Route::post('sale-note', 'Tenant\Api\SaleNoteController@store');
            Route::get('sale-note/series', 'Tenant\Api\SaleNoteController@series');
            Route::get('sale-note/lists', 'Tenant\Api\SaleNoteController@lists');
            Route::get('sale-note/find/{id}', 'Tenant\Api\SaleNoteController@record');
            Route::post('item', 'Tenant\Api\MobileController@item');
            Route::post('items/{id}/update', 'Tenant\Api\MobileController@updateItem');
            Route::get('item/destroy/{item}', 'Tenant\Api\MobileController@destroyItem');
            Route::get('configuration-web', 'Tenant\Api\MobileController@configWeb');
            Route::post('item/upload', 'Tenant\Api\MobileController@upload');
            Route::post('person', 'Tenant\Api\MobileController@person');
            Route::get('document/search-items', 'Tenant\Api\MobileController@searchItems');
            Route::get('document/search-customers', 'Tenant\Api\MobileController@searchCustomers');
            Route::post('sale-note/email', 'Tenant\Api\SaleNoteController@email');
            Route::post('sale-note/{id}/generate-cpe', 'Tenant\Api\SaleNoteController@generateCPE');
            Route::get('document/get-data/{id}', 'Tenant\Api\MobileController@getDataToDispatch');

            Route::get('report', 'Tenant\Api\MobileController@report');

            Route::post('documents', 'Tenant\Api\DocumentController@store');
            Route::post('documents/payment-quote', 'Tenant\DocumentPaymentQuoteController@draft');
            // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
            Route::post('documents/source-price-preview', 'Tenant\DocumentController@previewSourcePrices');
            // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
            Route::get('documents/lists', 'Tenant\Api\DocumentController@lists');
            Route::get('documents/lists/{startDate}/{endDate}', 'Tenant\Api\DocumentController@lists');
            // "documents/record/{id}" ya lo registra el modulo MobileApp, que gana por
            // orden de registro; por eso este endpoint usa "find".
            Route::get('documents/find/{id}', 'Tenant\Api\DocumentController@record');

            // Mismo contrato que documents/find y sale-note/find: un registro por id,
            // envuelto en "data", con 404 cuando no existe o no pertenece al vendedor.
            Route::get('quotation/find/{id}', 'Tenant\Api\QuotationController@record');
            Route::get('purchase/find/{id}', 'Tenant\Api\PurchaseController@record')->middleware('tenant.access:purchases.purchases_list');
            Route::get('dispatch/find/{id}', 'Tenant\Api\DispatchController@record');
            Route::post('documents/updatedocumentstatus', 'Tenant\Api\DocumentController@updatestatus');
            Route::post('voided', 'Tenant\Api\VoidedController@store');
            Route::post('retentions', 'Tenant\Api\RetentionController@store');
            Route::post('dispatches', 'Tenant\Api\DispatchController@store');
            Route::get('services/ruc/{number}', 'Tenant\Api\ServiceController@ruc');
            Route::get('services/dni/{number}', 'Tenant\Api\ServiceController@dni');

            Route::get('dispatches/tables', 'Tenant\Api\DispatchController@tables');
            Route::get('dispatches/records', 'Tenant\Api\DispatchController@records');

            //liquidacion de compra
            Route::post('purchase-settlements', 'Tenant\Api\PurchaseSettlementController@store')->middleware('tenant.access:advanced.advanced_purchase_settlements');

            //Pedidos
            Route::get('orders', 'Tenant\Api\OrderController@records');
            Route::post('orders', 'Tenant\Api\OrderController@store');

            //Company
            Route::get('company', 'Tenant\Api\CompanyController@record');
            Route::get('company/customers', 'Tenant\Api\CompanyController@searchCustomers');

            // Cotizaciones
            Route::get('quotations/list', 'Tenant\Api\QuotationController@list');
            Route::post('quotations', 'Tenant\Api\QuotationController@store');
            Route::post('quotations/email', 'Tenant\Api\QuotationController@email');
            Route::get('quotations/tables', 'Tenant\Api\QuotationController@tables');

            //Caja
            Route::post('cash/restaurant', 'Tenant\Api\CashController@storeRestaurant');
            Route::post('cash/cash_document', 'Tenant\Api\CashController@cash_document');
            Route::get('cash/opening_cash', 'Tenant\Api\CashController@opening_cash');
            Route::get('cash/opening_cash_check/{cash_id}', 'Tenant\Api\CashController@opening_cash_check');
            Route::get('cash/available-restaurant', 'Tenant\Api\CashController@cash_available');
            Route::post('cash/open', 'Tenant\CashController@store');
            Route::get('cash/close/{cash}/preview', 'Tenant\Api\CashController@previewClose');
            Route::post('cash/close/{cash}', 'Tenant\Api\CashController@close');

            //Vendeya
            Route::prefix('sellnow')->group(function () {
                Route::post('/calculation-context', 'Tenant\CalculationContextController@__invoke');
                Route::get('/offline-context', 'Tenant\Api\SellnowSaleController@context');
                Route::get('/exchange-rate/{date}', 'Tenant\Api\ServiceController@exchangeRateTest');
                Route::prefix('sync')->middleware('throttle:60,1')->group(function () {
                    Route::post('catalog', 'Tenant\Api\SellnowController@catalog');
                    Route::post('batch', 'Tenant\Api\SellnowSaleController@batch');
                    Route::get('dashboard', 'Tenant\Api\SellnowSaleController@dashboard');
                    Route::patch('policy', 'Tenant\Api\SellnowSaleController@policy');
                    Route::post('devices/{device}/{user}/revoke', 'Tenant\Api\SellnowSaleController@revoke')
                        ->whereUuid('device')->whereNumber('user');
                });
                Route::post('/sales', 'Tenant\Api\SellnowSaleController@store');
                Route::get('/sales/{uuid}', 'Tenant\Api\SellnowSaleController@show')->whereUuid('uuid');
                Route::patch('/sales/{uuid}/cash', 'Tenant\Api\SellnowSaleController@cash')->whereUuid('uuid');
                Route::get('/items', 'Tenant\Api\SellnowController@items');
                Route::get('/categories', 'Tenant\Api\SellnowController@categories');
                Route::post('/favoriteitem', 'Tenant\Api\SellnowController@setFavoriteItem');
                Route::get('/customers', 'Tenant\Api\CompanyController@searchCustomers');
            });

            Route::prefix('consigneds')->group(function () {
                Route::get('/tables', 'Tenant\Api\ConsignedController@tables');
                Route::get('/data', 'Tenant\Api\ConsignedController@data');
                Route::get('/records', 'Tenant\Api\ConsignedController@records');
                Route::get('/record/{consigned}', 'Tenant\Api\ConsignedController@record');
                Route::post('', 'Tenant\Api\ConsignedController@store');
                Route::post('/store-document', 'Tenant\Api\ConsignedController@storeDocument');
                Route::get('/search_by_customer/{id}', 'Tenant\Api\ConsignedController@searchByCustomer');
                Route::get('/addresses', 'Tenant\Api\ConsignedController@consignedAddresses');
            });
            Route::get('price-labels/active', 'Tenant\Api\MobileController@priceLabels');
        });
        Route::get('documents/search/customers', 'Tenant\DocumentController@searchCustomers');

        Route::post('documents/status', 'Tenant\Api\ServiceController@documentStatus');

        Route::get('sendserver/{document_id}/{query?}', 'Tenant\DocumentController@sendServer');
        Route::post('configurations/generateDispatch', 'Tenant\ConfigurationController@generateDispatch');

        // Contenido de los certificados de qz tray
        Route::get('certificates-qztray/digital', 'Tenant\CertificateQzTrayController@digital');

    });
} else {
    Route::domain(env('APP_URL_BASE'))->group(function () {

        Route::post('login', 'System\Api\AuthController@login');
        Route::get('plans', 'System\Api\PlanController@records');

        Route::middleware(['auth:system_api'])->group(function () {

            //Resellers
            Route::post('reseller/detail', 'System\Api\ResellerController@resellerDetail');
            Route::post('reseller/lockedAdmin', 'System\Api\ResellerController@lockedAdmin');
            Route::post('reseller/lockedTenant', 'System\Api\ResellerController@lockedTenant');
            Route::get('reseller/detailsLimitReseller', 'System\Api\ResellerController@detailsLimitReseller');

            //Tenants
            Route::post('/tenants', 'System\Api\TenantController@store');

            Route::get('restaurant/partner/list', 'System\Api\RestaurantPartnerController@list');
            Route::post('restaurant/partner/store', 'System\Api\RestaurantPartnerController@store');
            Route::post('restaurant/partner/search', 'System\Api\RestaurantPartnerController@search');

        });

    });

}
