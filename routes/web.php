<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Models\System\Configuration;
use App\Http\Controllers\AdminReseller\UserController as AdminResellerUserController;

$hostname = app(App\Tenancy\Contracts\CurrentHostname::class);

if ($hostname) {
    Route::domain($hostname->fqdn)->group(function () {
        Route::get('pos/garage/image/{itemId}/{variant}/{token}', 'Tenant\\PosController@garageImage')
            ->where(['itemId' => '[0-9]+', 'variant' => 'small|original', 'token' => '[a-f0-9]{64}'])
            ->middleware(['auth', 'redirect.module', 'locked.tenant', 'check.email.verified'])
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->name('tenant.pos.garage.image');

        Route::get('media/item/{itemId}/{variant}/{token}', [\App\Http\Controllers\Tenant\PrivateMediaController::class, 'item'])
            ->where(['itemId' => '[0-9]+', 'variant' => 'small|medium|original', 'token' => '[a-f0-9]{64}'])
            ->middleware(['auth', 'locked.tenant'])
            ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
            ->name('tenant.media.item');

        // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        Route::get('media/skin/{id}', [\App\Http\Controllers\Tenant\PrivateMediaController::class,'skin'])->middleware('throttle:120,1');
        Route::get('media/brand/{slot}', [\App\Http\Controllers\Tenant\PrivateMediaController::class,'brand'])->middleware('throttle:120,1')->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->name('tenant.media.brand');
        Route::get('media/restaurant/{folder}/{filename}', [\App\Http\Controllers\Tenant\PrivateMediaController::class,'restaurantImage'])->middleware(['locked.tenant','throttle:240,1'])->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->name('tenant.media.restaurantImage');
        Route::get('media/images/{folder}/{filename}', [\App\Http\Controllers\Tenant\PrivateMediaController::class,'image'])->middleware('throttle:240,1')->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)->name('tenant.media.image');
        Route::get('media/items/urls', [\App\Http\Controllers\Tenant\PrivateMediaController::class,'items'])->middleware('throttle:60,1');
        // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE

        Auth::routes([
            'register' => false,
            'verify'   => false
        ]);

        if (config('tenant.public_document_search_enabled')) {
            Route::get('search', 'Tenant\SearchController@index');
            Route::get('buscar', 'Tenant\SearchController@index')->name('search.index');
            Route::get('search/tables', 'Tenant\SearchController@tables');
            Route::post('search', 'Tenant\SearchController@store');
        }




        Route::get('downloads/{model}/{type}/{external_id}/{format?}', 'Tenant\DownloadController@downloadExternal')->name('tenant.download.external_id')->middleware(app()->isProduction() ? ['auth', 'locked.tenant'] : []);
        Route::get('print/{model}/{external_id}/{format}/{filename?}', 'Tenant\DownloadController@toPrint')->middleware(app()->isProduction() ? ['auth', 'locked.tenant'] : []);
        Route::get('print/{model}/{external_id}/{format?}', 'Tenant\DownloadController@toPrint')->middleware(app()->isProduction() ? ['auth', 'locked.tenant'] : []);
        Route::get('printticket/{model}/{external_id}/{format?}', 'Tenant\DownloadController@toTicket')->middleware('auth');
        Route::get('/exchange_rate/ecommence/{date}', 'Tenant\Api\ServiceController@exchangeRateTest');

        Route::get('sale-notes/print/{external_id}/{format?}', 'Tenant\SaleNoteController@toPrint')->middleware(app()->isProduction() ? ['auth', 'locked.tenant'] : []);
        Route::get('sale-notes/ticket/{id}/{format?}', 'Tenant\SaleNoteController@toTicket')->middleware(['auth', 'locked.tenant']);
        Route::get('purchases/print/{external_id}/{format?}', 'Tenant\PurchaseController@toPrint')->middleware(app()->isProduction() ? ['auth', 'locked.tenant'] : []);

        Route::get('quotations/print/{external_id}/{format?}', 'Tenant\QuotationController@toPrint')->middleware(app()->isProduction() ? ['auth', 'locked.tenant'] : []);
        // Route::get('/ecommerce/color-ecommerce', [\App\Http\Controllers\Tenant\ConfigurationController::class, 'getColorEcommerce']);

        Route::middleware(['auth', 'redirect.module', 'locked.tenant','check.email.verified'])->group(function () {
            Route::get('keep-alive', function () {
                return response()->noContent(); // 204
            });
            Route::get('notifications/header', 'Tenant\NotificationController@header');
            Route::get('api/user/menu-preferences', 'Tenant\UserMenuPreferenceController@show')
                ->name('tenant.user.menu-preferences.show');
            Route::post('api/user/menu-preferences', 'Tenant\UserMenuPreferenceController@update')
                ->name('tenant.user.menu-preferences.update');
            // Route::get('catalogs', 'Tenant\CatalogController@index')->name('tenant.catalogs.index');
            Route::get('list-reports', 'Tenant\SettingController@listReports');
            Route::get('list-extras', 'Tenant\SettingController@listExtras');
            Route::get('list-settings', 'Tenant\SettingController@indexSettings')->name('tenant.general_configuration.index');
            Route::get('list-banks', 'Tenant\SettingController@listBanks');
            Route::get('list-bank-accounts', 'Tenant\SettingController@listAccountBanks');
            Route::get('list-currencies', 'Tenant\SettingController@listCurrencies');
            Route::get('list-platforms', 'Tenant\SettingController@listPlatforms');
            Route::get('list-attributes', 'Tenant\SettingController@listAttributes');
            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            // El catálogo peruano de detracciones no existe en tenants venezolanos.
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
            Route::get('list-units', 'Tenant\SettingController@listUnits');
            Route::get('list-payment-methods', 'Tenant\SettingController@listPaymentMethods');
            Route::get('list-incomes', 'Tenant\SettingController@listIncomes');
            Route::get('list-vouchers-type', 'Tenant\SettingController@listVouchersType');
            Route::get('list-transfer-reason-types', 'Tenant\SettingController@listTransferReasonTypes');
            Route::get('list-item-affectations', 'Tenant\SettingController@listItemAffectations');
            Route::get('list-operation-types', 'Tenant\SettingController@listOperationTypes');

            Route::get('advanced', 'Tenant\AdvancedController@index')->name('tenant.advanced.index')->middleware('redirect.level');

            Route::get('tasks', 'Tenant\TaskController@index')->name('tenant.tasks.index')->middleware('redirect.level');
            Route::post('tasks/commands', 'Tenant\TaskController@listsCommand');
            Route::post('tasks/tables', 'Tenant\TaskController@tables');
            Route::post('tasks', 'Tenant\TaskController@store');
            Route::delete('tasks/{task}', 'Tenant\TaskController@destroy');

            //Orders
            Route::get('orders', 'Tenant\OrderController@index')->name('tenant_orders_index');
            Route::get('orders/columns', 'Tenant\OrderController@columns');
            Route::get('orders/records', 'Tenant\OrderController@records');
            Route::get('orders/record/{order}', 'Tenant\OrderController@record');
            //Route::get('orders/print/{external_id}/{format?}', 'Tenant\OrderController@toPrint');
            Route::post('statusOrder/update', 'Tenant\OrderController@updateStatusOrders');
            Route::post('orders/tracking-code', 'Tenant\OrderController@updateTrackingCode');
            Route::get('orders/pdf/{id}', 'Tenant\OrderController@pdf');

            //warehouse
            Route::post('orders/warehouse', 'Tenant\OrderController@searchWarehouse');
            Route::get('orders/tables', 'Tenant\OrderController@tables');

            Route::get('orders/tables/item/{internal_id}', 'Tenant\OrderController@item');

            //Status Orders
            Route::get('statusOrder/records', 'Tenant\StatusOrdersController@records');
            Route::post('statusOrder/store', 'Tenant\StatusOrdersController@store');
            Route::put('statusOrder/update/{id}', 'Tenant\StatusOrdersController@update');
            Route::delete('statusOrder/destroy/{id}', 'Tenant\StatusOrdersController@destroy');
            Route::post('statusOrder/reorder', 'Tenant\StatusOrdersController@reorder');

            //Company
            Route::get('companies/create', 'Tenant\CompanyController@create')->name('tenant.companies.create')->middleware('redirect.level');
            Route::get('companies/tables', 'Tenant\CompanyController@tables');
            Route::get('companies/record', 'Tenant\CompanyController@record');
            Route::get('companies/{id}/rif-document', 'Tenant\CompanyRifDocumentController@show')->where('id', '[0-9]+');
            Route::post('companies/{id}/rif-document', 'Tenant\CompanyRifDocumentController@store')->where('id', '[0-9]+');
            Route::get('companies/{id}/rif-document/download', 'Tenant\CompanyRifDocumentController@download')->where('id', '[0-9]+');
            // ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########
            // ######## INICIO PERSISTENCIA FISCAL VENEZUELA ########
            Route::get('companies/igtf', 'Tenant\DocumentFiscalController@settings');
            Route::get('fiscal-profiles/{kind}/{id}', 'Tenant\FiscalProfileController@record')->where('kind', 'company|customer')->where('id', '[0-9]+');
            Route::post('fiscal-profiles/{kind}/{id}', 'Tenant\FiscalProfileController@store')->where('kind', 'company|customer')->where('id', '[0-9]+');
            Route::post('fiscal-profiles/evaluate', 'Tenant\FiscalProfileController@evaluate');
            Route::post('documents/payment-quote', 'Tenant\DocumentPaymentQuoteController@__invoke');
            // ######## INICIO MONEDA DOCUMENTAL DE VENTAS ########
            Route::post('documents/source-price-preview', 'Tenant\DocumentController@previewSourcePrices');
            // ######## FIN MONEDA DOCUMENTAL DE VENTAS ########
            Route::post('documents/calculation-context', 'Tenant\CalculationContextController@__invoke');
            Route::post('companies/igtf', 'Tenant\DocumentFiscalController@settingsStore');
            Route::post('documents/{document}/prepare-hka', 'Tenant\DocumentFiscalController@prepare');
            Route::post('documents/{document}/free-form-control', 'Tenant\DocumentFiscalController@registerFreeFormControl');
            Route::get('documents/{document}/free-form-control', 'Tenant\DocumentFiscalController@freeFormControl');
            Route::post('documents/{document}/send-hka', 'Tenant\DocumentFiscalController@sendHka');
            Route::post('documents/{document}/query-hka-email', 'Tenant\DocumentFiscalController@queryHkaEmail');
            Route::get('documents/{external_id}/download-pdf/{format}', 'Tenant\DocumentPdfController@download')->where('format', 'a4|a5|ticket');
            Route::post('documents/{document}/query-hka', 'Tenant\DocumentFiscalController@queryHka');
            // ######## FIN PERSISTENCIA FISCAL VENEZUELA ########
            Route::get('companies/fiscal-emission', 'Tenant\FiscalEmissionController@record');
            Route::post('companies/fiscal-emission', 'Tenant\FiscalEmissionController@store');
            // ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
            Route::post('companies', 'Tenant\CompanyController@store');
            Route::post('companies/uploads', 'Tenant\CompanyController@uploadFile');
            Route::post('companies/uploads', 'Tenant\CompanyController@uploadFile');
            Route::delete('companies/delete-logo', 'Tenant\CompanyController@deleteLogo');
            //configuracion WhatsApp Api
            Route::post('companies/store-whatsapp-api', 'Tenant\CompanyController@storeWhatsAppApi');
            Route::get('companies/record-whatsapp-api', 'Tenant\CompanyController@recordWhatsAppApi');


            //Card Brands

            //Configurations
            Route::get('configurations/addSeeder', 'Tenant\ConfigurationController@addSeeder');
            Route::get('configurations/preprinted/addSeeder', 'Tenant\ConfigurationController@addPreprintedSeeder');
            Route::get('configurations/getFormats', 'Tenant\ConfigurationController@getFormats');
            Route::get('configurations/preprinted/getFormats', 'Tenant\ConfigurationController@getPreprintedFormats');
            Route::get('configurations/create', 'Tenant\ConfigurationController@create')->name('tenant.configurations.create');
            // ######## INICIO TASAS COMERCIALES ########
            Route::get('configurations/sales-rate', 'Tenant\SalesExchangeRateController@show');
            Route::put('configurations/sales-rate', 'Tenant\SalesExchangeRateController@update');
            Route::post('sales-rates/resolve', 'Tenant\SalesExchangeRateController@resolve')->middleware('throttle:180,1');
            Route::post('sales-rates/temporary', 'Tenant\SalesExchangeRateController@temporary');
            // ######## FIN TASAS COMERCIALES ########
            Route::get('configurations/record', 'Tenant\ConfigurationController@record');
            Route::post('configurations', 'Tenant\ConfigurationController@store');
            Route::post('configurations/price-display-decimals', 'Tenant\ConfigurationController@storePriceDisplayDecimals');
            Route::post('configurations/test-email', 'Tenant\ConfigurationController@testEmail');

            // Help Center
            Route::get('api/help-center/{topic}', 'Tenant\HelpController@show')->where('topic', '.*');

            // WhatsApp Bot
            Route::get('whatsapp-bot/configuration', 'Tenant\WhatsAppBotController@configuration')->name('tenant.whatsapp_bot.configuration');
            Route::post('whatsapp-bot/connect', 'Tenant\WhatsAppBotController@connect');
            Route::post('whatsapp-bot/link-existing', 'Tenant\WhatsAppBotController@linkExisting');
            Route::get('whatsapp-bot/qr', 'Tenant\WhatsAppBotController@qr');
            Route::get('whatsapp-bot/state', 'Tenant\WhatsAppBotController@state');
            Route::post('whatsapp-bot/disconnect', 'Tenant\WhatsAppBotController@disconnect');
            Route::post('whatsapp-bot/restart', 'Tenant\WhatsAppBotController@restart');
            Route::post('whatsapp-bot/renew', 'Tenant\WhatsAppBotController@renew');
            Route::post('whatsapp-bot/toggle-enabled', 'Tenant\WhatsAppBotController@toggleEnabled');
            Route::post('whatsapp-bot/toggle-use-qr-api-instance', 'Tenant\WhatsAppBotController@toggleUseQrApiInstance');
            Route::post('whatsapp-bot/commands', 'Tenant\WhatsAppBotController@storeCommands');
            Route::get('whatsapp-bot/waha-servers', 'Tenant\WhatsAppBotController@wahaServers');
            Route::post('configurations/apiruc', 'Tenant\ConfigurationController@storeApiRuc');
            Route::post('configurations/changeFormat', 'Tenant\ConfigurationController@changeFormat');
            Route::post('configurations/saveColumnsConfig', 'Tenant\ConfigurationController@saveColumnsConfig');
            Route::get('configurations/getColumnsConfig', 'Tenant\ConfigurationController@getColumnsConfig');
            Route::get('configurations/tables', 'Tenant\ConfigurationController@tables');
            Route::get('configurations/visual_defaults', 'Tenant\ConfigurationController@visualDefaults')->middleware('tenant.access:configuration.configuration_visual')->name('visual_defaults');
            Route::get('configurations/visual/get_menu', 'Tenant\ConfigurationController@visualGetMenu')->name('visual_get_menu');
            Route::post('configurations/visual/set_menu', 'Tenant\ConfigurationController@visualSetMenu')->name('visual_set_menu');
            Route::post('configurations/visual_settings', 'Tenant\ConfigurationController@visualSettings')->middleware('tenant.access:configuration.configuration_visual')->name('visual-settings');
            Route::post('configurations/visual/upload_skin', 'Tenant\ConfigurationController@visualUploadSkin')->middleware('tenant.access:configuration.configuration_visual')->name('visual_upload_skin');
            Route::post('configurations/visual/delete_skin', 'Tenant\ConfigurationController@visualDeleteSkin')->middleware('tenant.access:configuration.configuration_visual')->name('visual_delete_skin');
            Route::get('configurations/public-search', 'Tenant\ConfigurationController@getPublicSearchBackground')->name('tenant.public_search.background.record');
            Route::post('configurations/public-search', 'Tenant\ConfigurationController@storePublicSearchBackground')->name('tenant.public_search.background.update');
            Route::get('configurations/pdf_templates', 'Tenant\ConfigurationController@pdfTemplates')->name('tenant.advanced.pdf_templates');
            Route::get('configurations/pdf_guide_templates', 'Tenant\ConfigurationController@pdfGuideTemplates')->name('tenant.advanced.pdf_guide_templates');
            Route::get('configurations/pdf_preprinted_templates', 'Tenant\ConfigurationController@pdfPreprintedTemplates')->name('tenant.advanced.pdf_preprinted_templates');
            Route::post('configurations/uploads', 'Tenant\ConfigurationController@uploadFile');
            Route::post('configurations/preprinted/generateDispatch', 'Tenant\ConfigurationController@generateDispatch');
            Route::get('configurations/preprinted/{template}', 'Tenant\ConfigurationController@show');
            Route::get('configurations/change-mode', 'Tenant\ConfigurationController@changeMode')->name('settings.change_mode');

            Route::get('configurations/templates/ticket/refresh', 'Tenant\ConfigurationController@refreshTickets');
            Route::get('configurations/pdf_templates/ticket', 'Tenant\ConfigurationController@pdfTicketTemplates')->name('tenant.advanced.pdf_ticket_templates');
            Route::get('configurations/templates/ticket/records', 'Tenant\ConfigurationController@getTicketFormats');
            Route::post('configurations/templates/ticket/update', 'Tenant\ConfigurationController@changeTicketFormat');
            Route::get('configurations/apiruc', 'Tenant\ConfigurationController@apiruc');

            Route::post('configurations/pdf-footer-images', 'Tenant\ConfigurationController@pdfFooterImages');
            Route::get('configurations/get-pdf-footer-images', 'Tenant\ConfigurationController@getPdfFooterImages');

            //Price Labels
            Route::get('price-labels', 'Tenant\PriceLabelController@index');
            Route::get('price-labels/active', 'Tenant\PriceLabelController@active');
            Route::post('price-labels', 'Tenant\PriceLabelController@store');
            Route::put('price-labels/{id}', 'Tenant\PriceLabelController@update');
            Route::delete('price-labels/{id}', 'Tenant\PriceLabelController@destroy');
            Route::post('price-labels/update-order', 'Tenant\PriceLabelController@updateOrder');
            Route::post('price-labels/{id}/set-default', 'Tenant\PriceLabelController@setDefault');
            Route::post('price-labels/clear-default', 'Tenant\PriceLabelController@clearDefault');

            //Certificates

            //Certificates Qz Tray
            Route::get('certificates-qztray/record', 'Tenant\CertificateQzTrayController@record');
            Route::post('certificates-qztray/uploads', 'Tenant\CertificateQzTrayController@uploadFileQzTray');
            Route::delete('certificates-qztray', 'Tenant\CertificateQzTrayController@destroy');
            Route::get('certificates-qztray/digital', 'Tenant\CertificateQzTrayController@digital');
            Route::post('certificates-qztray/sign', 'Tenant\CertificateQzTrayController@sign')->middleware('throttle:60,1');

            //Establishments
            Route::get('establishments', 'Tenant\EstablishmentController@index')->name('tenant.establishments.index');
            Route::get('establishments/create', 'Tenant\EstablishmentController@create');
            Route::get('establishments/tables', 'Tenant\EstablishmentController@tables');
            Route::get('establishments/record/{establishment}', 'Tenant\EstablishmentController@record');
            Route::post('establishments', 'Tenant\EstablishmentController@store');
            Route::post('establishments/change-user-establishment', 'Tenant\EstablishmentController@changeUserEstablishment');
            Route::get('establishments/records', 'Tenant\EstablishmentController@records');
            Route::delete('establishments/{establishment}', 'Tenant\EstablishmentController@destroy');
            Route::get('establishments/getEstablishmentActive', 'Tenant\EstablishmentController@getEstablishmentActive');
            Route::get('establishments/codes', 'Tenant\EstablishmentController@getCodes');

            //Bank Accounts
            Route::get('bank_accounts', 'Tenant\BankAccountController@index')->name('tenant.bank_accounts.index');
            Route::get('bank_accounts/records', 'Tenant\BankAccountController@records');
            Route::get('bank_accounts/create', 'Tenant\BankAccountController@create');
            Route::get('bank_accounts/tables', 'Tenant\BankAccountController@tables');
            Route::get('bank_accounts/record/{bank_account}', 'Tenant\BankAccountController@record');
            Route::post('bank_accounts', 'Tenant\BankAccountController@store');
            Route::delete('bank_accounts/{bank_account}', 'Tenant\BankAccountController@destroy');

            //Series
            Route::get('series/records/{establishment}/{document_type?}', 'Tenant\SeriesController@records');
            Route::get('series/create', 'Tenant\SeriesController@create');
            Route::get('series/tables', 'Tenant\SeriesController@tables');
            Route::get('series/next-code', 'Tenant\SeriesController@nextCode');
            Route::post('series/toggle-dedicated', 'Tenant\SeriesController@toggleDedicated');
            Route::post('series', 'Tenant\SeriesController@store');
            Route::post('series/{series}/correlative', 'Tenant\SeriesController@updateCorrelative');
            Route::delete('series/{series}', 'Tenant\SeriesController@destroy');

            //Series - grupo dedicado por equipo (contexto)
            Route::get('series/dedicated-group/current', 'Tenant\SeriesDeviceGroupController@current');
            Route::post('series/dedicated-group/restore', 'Tenant\SeriesDeviceGroupController@restore');

            //Series - CRUD de grupos de dispositivo
            Route::get('series/groups/records/{establishment}', 'Tenant\SeriesDeviceGroupController@records');
            Route::get('series/groups/tables/{establishment}', 'Tenant\SeriesDeviceGroupController@tables');
            Route::post('series/groups', 'Tenant\SeriesDeviceGroupController@store');
            Route::post('series/groups/{group}/unbind', 'Tenant\SeriesDeviceGroupController@unbind');
            Route::delete('series/groups/{group}', 'Tenant\SeriesDeviceGroupController@destroy');

            //Series - vínculo de grupo a equipo desde el perfil del usuario
            Route::get('series/profile/dedicated-group', 'Tenant\SeriesDeviceGroupController@profileState');
            Route::post('series/profile/dedicated-group/bind', 'Tenant\SeriesDeviceGroupController@bind');

            //Users
            Route::get('users', 'Tenant\UserController@index')->name('tenant.users.index');
            Route::get('users/create', 'Tenant\UserController@create')->name('tenant.users.create');
            Route::get('users/tables', 'Tenant\UserController@tables');
            Route::get('users/record/{user}', 'Tenant\UserController@record');
            Route::post('users', 'Tenant\UserController@store');
            Route::post('users/token/{user}', 'Tenant\UserController@regenerateToken');
            Route::get('users/records', 'Tenant\UserController@records');
            Route::delete('users/{user}', 'Tenant\UserController@destroy');
            Route::post('users/change-active', 'Tenant\UserController@changeActive');
            Route::post('users/{user}/toggle-bot', 'Tenant\UserController@toggleBot');

            //ChargeDiscounts
            Route::get('charge_discounts', 'Tenant\ChargeDiscountController@index')->name('tenant.charge_discounts.index');
            Route::get('charge_discounts/records/{type}', 'Tenant\ChargeDiscountController@records');
            Route::get('charge_discounts/create', 'Tenant\ChargeDiscountController@create');
            Route::get('charge_discounts/tables/{type}', 'Tenant\ChargeDiscountController@tables');
            Route::get('charge_discounts/record/{charge}', 'Tenant\ChargeDiscountController@record');
            Route::post('charge_discounts', 'Tenant\ChargeDiscountController@store');
            Route::delete('charge_discounts/{charge}', 'Tenant\ChargeDiscountController@destroy');

            //Items Ecommerce
            Route::get('items_ecommerce', 'Tenant\ItemController@index_ecommerce')->name('tenant.items_ecommerce.index');

            //Items
            Route::get('items', 'Tenant\ItemController@index')->name('tenant.items.index')->middleware('redirect.level');
            Route::get('services', 'Tenant\ItemController@indexServices')->name('tenant.services')->middleware('redirect.level');
            Route::get('items/columns', 'Tenant\ItemController@columns');
            Route::get('column-visibility/{module}', 'Tenant\ColumnVisibilityController@show');
            Route::post('column-visibility/{module}', 'Tenant\ColumnVisibilityController@store');
            Route::get('items/records', 'Tenant\ItemController@records');
            Route::get('items/tables', 'Tenant\ItemController@tables');
            Route::get('items/record/{item}', 'Tenant\ItemController@record');
            Route::post('items', 'Tenant\ItemController@store');
            Route::post('items/destroyMassive', 'Tenant\ItemController@destroyMassive');
            Route::delete('items/{item}', 'Tenant\ItemController@destroy');
            Route::delete('items/item-unit-type/{item}', 'Tenant\ItemController@destroyItemUnitType');
            // ########### INICIO CAMBIO VALIDACIÓN PREVIA IMPORTACIÓN ITEMS
            Route::post('items/import', 'Tenant\ItemController@import');
            Route::get(
                'items/import/validation/{token}',
                'Tenant\ItemController@downloadImportValidation'
            )
                ->whereUuid('token')
                ->name('tenant.items.import.validation');
            // ########### FIN CAMBIO VALIDACIÓN PREVIA IMPORTACIÓN ITEMS
            Route::post('items/import/restaurant', 'Tenant\ItemController@importRestaurant');
            Route::post('items/catalog', 'Tenant\ItemController@catalog');
            Route::get('items/import/tables', 'Tenant\ItemController@tablesImport');
            Route::post('items/upload', 'Tenant\ItemController@upload');
            Route::post('items/visible_store', 'Tenant\ItemController@visibleStore');
            Route::post('items/duplicate', 'Tenant\ItemController@duplicate');
            Route::get('items/disable/{item}', 'Tenant\ItemController@disable');
            Route::post('items/disableMassive', 'Tenant\ItemController@disableMassive');
            Route::get('items/enable/{item}', 'Tenant\ItemController@enable');
            Route::post('items/enableMassive', 'Tenant\ItemController@enableMassive');
            Route::get('items/hidden_search/{item}', 'Tenant\ItemController@hiddenSearch');
            Route::get('items/show_search/{item}', 'Tenant\ItemController@showSearch');
            Route::post('items/hiddenSearchMassive', 'Tenant\ItemController@hiddenSearchMassive');
            Route::post('items/showSearchMassive', 'Tenant\ItemController@showSearchMassive');
            Route::get('items/images/{item}', 'Tenant\ItemController@images');
            Route::get('items/images/delete/{id}', 'Tenant\ItemController@delete_images');
            Route::get('items/export', 'Tenant\ItemController@export')->name('tenant.items.export');
            Route::get('items/export/wp', 'Tenant\ItemController@exportWp')->name('tenant.items.export.wp');
            Route::get('items/export/digemid', 'Tenant\ItemController@exportDigemid');
            Route::get('items/search-items', 'Tenant\ItemController@searchItems');
            Route::get('items/search/item/{item}', 'Tenant\ItemController@searchItemById');
            Route::get('items/item/tables', 'Tenant\ItemController@item_tables');
            Route::get('items/table/{table}', 'Tenant\DocumentController@table');
            Route::get('items/export/barcode/count', 'Tenant\ItemController@barcodeExportCount');
            Route::get('items/export/barcode', 'Tenant\ItemController@exportBarCode')->name('tenant.items.export.barcode');
            Route::get('items/export/extra_atrributes/PDF', 'Tenant\ItemController@downloadExtraDataPdf');
            Route::get('items/export/extra_atrributes/XLSX', 'Tenant\ItemController@downloadExtraDataItemsExcel');
            Route::get('items/export/barcode_full', 'Tenant\ItemController@exportBarCodeFull');
            Route::post('items/export/bartender', 'Tenant\ItemController@exportTxtBartender');
            Route::post('items/visibleMassive', 'Tenant\ItemController@visibleMassive');
            Route::get('items/export/barcode/print', 'Tenant\ItemController@printBarCode')->name('tenant.items.export.barcode.print');
            Route::get('items/export/barcode/print_x', 'Tenant\ItemController@printBarCodeX')->name('tenant.items.export.barcode.print.x');
            Route::get('items/export/barcode/last', 'Tenant\ItemController@itemLast')->name('tenant.items.last');
            Route::post('get-items', 'Tenant\ItemController@getAllItems');

            Route::get('consultas', 'System\PublicDocumentSearchController@tenantForm')->name('tenant.public_search.form');
            Route::post('consultas', 'System\PublicDocumentSearchController@tenantSearch')->name('tenant.public_search.form.search');

            //Persons
            Route::prefix('persons')->group(function () {
                /**
                 *persons/columns
                 *persons/tables
                 *persons/{type}
                 *persons/{type}/records
                 *persons/
                 *persons/{person}
                 *persons/import
                 *persons/enabled/{type}/{person}
                 *persons/{type}/exportation
                 *persons/search-data
                 */
                Route::get('/columns', 'Tenant\PersonController@columns');
                Route::get('/tables', 'Tenant\PersonController@tables');
                Route::get('/{type}', 'Tenant\PersonController@index')->name('tenant.persons.index');
                Route::get('/{type}/records', 'Tenant\PersonController@records');
                Route::get('/record/{person}', 'Tenant\PersonController@record');
                Route::post('', 'Tenant\PersonController@store');
                Route::delete('/{person}', 'Tenant\PersonController@destroy');
                Route::post('/import', 'Tenant\PersonController@import');
                Route::get('/enabled/{type}/{person}', 'Tenant\PersonController@enabled');
                Route::get('/{type}/exportation', 'Tenant\PersonController@export')->name('tenant.persons.export');
                Route::get('/export/barcode/print', 'Tenant\PersonController@printBarCode')->name('tenant.persons.export.barcode.print');
                Route::get('/barcode/{item}', 'Tenant\PersonController@generateBarcode');
                Route::get('/search/{barcode}', 'Tenant\PersonController@getPersonByBarcode');
                Route::get('accumulated-points/{id}', 'Tenant\PersonController@getAccumulatedPoints');
                Route::get('search-data/{type}', 'Tenant\PersonController@searchData');

            });

            Route::prefix('consigneds')->group(function() {
                Route::get('/tables', 'Tenant\ConsignedController@tables');
                Route::get('/data', 'Tenant\ConsignedController@data');
                Route::get('/records', 'Tenant\ConsignedController@records');
                Route::get('/record/{consigned}', 'Tenant\ConsignedController@record');
                Route::post('', 'Tenant\ConsignedController@store');
                Route::post('/store-document', 'Tenant\ConsignedController@storeDocument');
                Route::get('/search_by_customer/{id}', 'Tenant\ConsignedController@searchByCustomer');
                Route::get('/addresses', 'Tenant\ConsignedController@consignedAddresses');
            });

            //Documents
            Route::post('documents/categories', 'Tenant\DocumentController@storeCategories');
            Route::post('documents/brands', 'Tenant\DocumentController@storeBrands');
            Route::get('documents/search/customers', 'Tenant\DocumentController@searchCustomers');
            Route::get('documents/search/third-parties', 'Tenant\DocumentController@searchThirdParties');
            Route::get('documents/search/customer/{id}', 'Tenant\DocumentController@searchCustomerById');
            Route::get('documents/search/externalId/{external_id}', 'Tenant\DocumentController@searchExternalId');

            Route::get('documents', 'Tenant\DocumentController@index')->name('tenant.documents.index')->middleware(['redirect.level']);
            Route::get('documents/columns', 'Tenant\DocumentController@columns');
            Route::get('documents/records', 'Tenant\DocumentController@records');
            Route::post('documents/custom-fields/update', 'Tenant\DocumentController@updateCustomFields');
            Route::get('documents/recordsTotal', 'Tenant\DocumentController@recordsTotal');
            Route::get('documents/kpis', 'Tenant\DocumentController@kpis');
            Route::get('documents/create/{table}/{table_id}', 'Tenant\DocumentController@createFromTable')->name('tenant.documents.create_from_table')->middleware(['redirect.level']);
            Route::get('documents/create', 'Tenant\DocumentController@create')->name('tenant.documents.create')->middleware(['redirect.level']);
            Route::get('documents/create_tensu', 'Tenant\DocumentController@create_tensu')->name('tenant.documents.create_tensu');
            Route::get('documents/{id}/edit', 'Tenant\DocumentController@edit')->middleware(['redirect.level']);
            Route::get('documents/{id}/show', 'Tenant\DocumentController@show');

            Route::get('documents/tables', 'Tenant\DocumentController@tables');
            Route::get('documents/record/{document}', 'Tenant\DocumentController@record');
            Route::post('documents', 'Tenant\DocumentController@store');
            Route::post('documents/{id}/update', 'Tenant\DocumentController@update');
            // Route::get('documents/remove/{document}', 'Tenant\DocumentController@remove');
            Route::post('documents/email', 'Tenant\DocumentController@email');
            // debe declararse antes del wildcard documents/note/{document}
            // ######## INICIO NOTAS HKA ########
            Route::get('documents/{note}/refunds', 'Tenant\NoteOperationController@records');
            Route::post('documents/{note}/annul', 'Tenant\NoteOperationController@annul');
            Route::post('documents/{note}/query-annulment-hka', 'Tenant\NoteOperationController@queryAnnulment');
            Route::post('documents/{note}/complete-annulment', 'Tenant\NoteOperationController@completeAnnulment');
            Route::post('documents/{note}/refunds', 'Tenant\NoteOperationController@refund');
            Route::post('documents/{note}/refunds/{refund}/reverse', 'Tenant\NoteOperationController@reverseRefund');
            Route::post('documents/{note}/adjustments', 'Tenant\NoteOperationController@adjustment');
            Route::post('documents/{note}/adjustments/{adjustment}/replacement', 'Tenant\NoteOperationController@replacement');
            // ######## FIN NOTAS HKA ########
            Route::get('documents/note/{document}', 'Tenant\NoteController@create');
            Route::get('documents/note/record/{document}', 'Tenant\NoteController@record');
            Route::get('documents/item/tables', 'Tenant\DocumentController@item_tables');
            Route::get('documents/table/{table}', 'Tenant\DocumentController@table');
            Route::get('documents/re_store/{document}', 'Tenant\DocumentController@reStore');
            Route::get('documents/locked_emission', 'Tenant\DocumentController@messageLockedEmission');
            Route::get('documents/note/has-documents/{document}', 'Tenant\NoteController@hasDocuments');
            Route::post('documents/preview', 'Tenant\DocumentController@preview');

            Route::get('document_payments/records/{document_id}', 'Tenant\DocumentPaymentController@records');
            Route::get('document_payments/document/{document_id}', 'Tenant\DocumentPaymentController@document');
            Route::get('document_payments/tables', 'Tenant\DocumentPaymentController@tables');
            Route::post('document_payments', 'Tenant\DocumentPaymentController@store');
            Route::delete('document_payments/{document_payment}', 'Tenant\DocumentPaymentController@destroy');
            Route::get('document_payments/initialize_balance', 'Tenant\DocumentPaymentController@initialize_balance');
            Route::get('document_payments/report/{start}/{end}/{report}', 'Tenant\DocumentPaymentController@report');


            Route::get('documents/change_to_registered_status/{document}', 'Tenant\DocumentController@changeToRegisteredStatus');

            Route::post('documents/import', 'Tenant\DocumentController@import');
            Route::post('documents/import_second_format', 'Tenant\DocumentController@importTwoFormat');
            Route::get('documents/data_table', 'Tenant\DocumentController@data_table');
            Route::get('documents/payments/excel/{month}/{anulled}', 'Tenant\DocumentController@report_payments')->name('tenant.document.payments.excel');
            Route::get('documents/payments-complete', 'Tenant\DocumentController@report_payments');


            Route::post('documents/import_excel_format', 'Tenant\DocumentController@importExcelFormat');
            Route::get('documents/import_excel_tables', 'Tenant\DocumentController@importExcelTables');


            Route::delete('documents/delete_document/{document_id}', 'Tenant\DocumentController@destroyDocument');

            Route::get('documents/data-table/items', 'Tenant\DocumentController@getDataTableItem');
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

            //Contingencies
            Route::get('contingencies', 'Tenant\ContingencyController@index')->name('tenant.contingencies.index')->middleware('redirect.level');
            Route::get('contingencies/columns', 'Tenant\ContingencyController@columns');
            Route::get('contingencies/records', 'Tenant\ContingencyController@records');
            Route::get('contingencies/create', 'Tenant\ContingencyController@create')->name('tenant.contingencies.create');

            //Summaries
            // ########## INICIO CAMBIO SIN XML CDR SUNAT
            // Se retiraron consulta de estado, regularización y cancelación fiscal.
            // ######### FIN CAMBIO SIN XML CDR SUNAT

            //Voided
            Route::get('voided', 'Tenant\VoidedController@index')->name('tenant.voided.index')->middleware('redirect.level');
            Route::get('voided/columns', 'Tenant\VoidedController@columns');
            Route::get('voided/records', 'Tenant\VoidedController@records');
            Route::post('voided', 'Tenant\VoidedController@store');
            //            Route::get('voided/download/{type}/{voided}', 'Tenant\VoidedController@download')->name('tenant.voided.download');
            // ########## INICIO CAMBIO SIN XML CDR SUNAT
            // Las consultas de ticket/CDR de anulaciones no existen en operación local.
            // ######### FIN CAMBIO SIN XML CDR SUNAT

            Route::delete('voided/{voided}', 'Tenant\VoidedController@destroy');
            //            Route::get('voided/ticket/{voided_id}/{group_id}', 'Tenant\VoidedController@ticket');

            //Retentions
            Route::get('retentions', 'Tenant\RetentionController@index')->name('tenant.retentions.index');
            Route::get('retentions/columns', 'Tenant\RetentionController@columns');
            Route::get('retentions/records', 'Tenant\RetentionController@records');
            Route::get('retentions/create', 'Tenant\RetentionController@create')->name('tenant.retentions.create');
            Route::get('retentions/tables', 'Tenant\RetentionController@tables');
            Route::get('retentions/record/{retention}', 'Tenant\RetentionController@record');
            Route::post('retentions', 'Tenant\RetentionController@store');
            Route::delete('retentions/{retention}', 'Tenant\RetentionController@destroy');
            Route::get('retentions/document/tables', 'Tenant\RetentionController@document_tables');
            Route::get('retentions/table/{table}', 'Tenant\RetentionController@table');

            /** Dispatches
             * dispatches
             * dispatches/columns
             * dispatches/records
             * dispatches/create/{document?}/{type?}/{dispatch?}
             * dispatches/tables
             * dispatches
             * dispatches/record/{id}
             * dispatches/email
             * dispatches/generate/{sale_note}
             * dispatches/record/{id}/tables
             * dispatches/record/{id}/set-document-id
             * dispatches/search/customers
             * dispatches/search/customer/{id}
             * dispatches/client/{id}
             * dispatches/items
             * dispatches/data_table
             * dispatches/search/customer/{id}
             */
            Route::prefix('dispatches')->group(function () {
                Route::post('{id}/send-hka','Tenant\\DispatchFiscalController@send');
                Route::post('{id}/query-hka','Tenant\\DispatchFiscalController@query');
                Route::post('{id}/relate-hka','Tenant\\DispatchFiscalController@relate');
                Route::get('{external_id}/download-hka-pdf/a4','Tenant\\DispatchFiscalController@download');
                Route::get('', 'Tenant\DispatchController@index')->name('tenant.dispatches.index');
                Route::get('/columns', 'Tenant\DispatchController@columns');
                Route::get('/records', 'Tenant\DispatchController@records');
                Route::get('/create/{document?}/{type?}/{dispatch?}', 'Tenant\DispatchController@create');
                Route::post('/custom-fields/update', 'Tenant\DispatchController@updateCustomFields');
                Route::post('/tables', 'Tenant\DispatchController@tables');
                Route::post('', 'Tenant\DispatchController@store');
                Route::get('/record/{id}', 'Tenant\DispatchController@record');
                Route::post('/email', 'Tenant\DispatchController@email');
                Route::get('/generate/{sale_note}', 'Tenant\DispatchController@generate');
                Route::get('/record/{id}/tables', 'Tenant\DispatchController@generateDocumentTables');
                Route::post('/record/{id}/set-document-id', 'Tenant\DispatchController@setDocumentId');
                Route::get('/client/{id}', 'Tenant\DispatchController@dispatchesByClient');
                Route::post('/items', 'Tenant\DispatchController@getItemsFromDispatches');
                Route::post('/getDocumentType', 'Tenant\DispatchController@getDocumentTypeToDispatches');
                Route::get('/data_table', 'Tenant\DispatchController@data_table');
                Route::get('/search/customers', 'Tenant\DispatchController@searchCustomers');
                Route::get('/search/customer/{id}', 'Tenant\DispatchController@searchClientById');
                Route::get('create_new/{table}/{id}', 'Tenant\DispatchController@createNew');
                Route::get('/get_origin_addresses/{establishment_id}', 'Tenant\DispatchController@getOriginAddresses');
                Route::get('/get_addresses_other_establishments/{establishment_id}', 'Tenant\DispatchController@getAddressesOtherEstablishments');
                Route::get('/get_delivery_addresses/{person_id}', 'Tenant\DispatchController@getDeliveryAddresses');
                Route::post('/anulate/{id}', 'Tenant\DispatchController@anulate');
            });

            Route::get('customers/list', 'Tenant\PersonController@clientsForGenerateCPE');
            Route::get('reports/consistency-documents', 'Tenant\ReportConsistencyDocumentController@index')->name('tenant.consistency-documents.index');
            Route::post('reports/consistency-documents/lists', 'Tenant\ReportConsistencyDocumentController@lists');

            Route::post('options/delete_documents', 'Tenant\OptionController@deleteDocuments');
            Route::post('options/delete_items', 'Tenant\OptionController@deleteItems');

            // apiperu no usa estas rutas - revisar
            Route::get('services/ruc/{number}', 'Tenant\Api\ServiceController@ruc');
            Route::get('services/dni/{number}', 'Tenant\Api\ServiceController@dni');
            Route::post('services/exchange_rate', 'Tenant\Api\ServiceController@exchange_rate');
            Route::post('services/search_exchange_rate', 'Tenant\Api\ServiceController@searchExchangeRateByDate');
            Route::get('services/exchange_rate/{date}', 'Tenant\Api\ServiceController@exchangeRateTest');

            //BUSQUEDA DE DOCUMENTOS
            // Route::get('busqueda', 'Tenant\SearchController@index')->name('search');
            // Route::post('busqueda', 'Tenant\SearchController@index')->name('search');

            //Codes
            Route::get('codes/records', 'Tenant\Catalogs\CodeController@records');
            Route::get('codes/tables', 'Tenant\Catalogs\CodeController@tables');
            Route::get('codes/record/{code}', 'Tenant\Catalogs\CodeController@record');
            Route::post('codes', 'Tenant\Catalogs\CodeController@store');
            Route::delete('codes/{code}', 'Tenant\Catalogs\CodeController@destroy');

            //Units
            Route::get('unit_types/records', 'Tenant\UnitTypeController@records');
            Route::get('unit_types/record/{code}', 'Tenant\UnitTypeController@record');
            Route::post('unit_types', 'Tenant\UnitTypeController@store');
            Route::delete('unit_types/{code}', 'Tenant\UnitTypeController@destroy');
            Route::post('unit_types/active', 'Tenant\UnitTypeController@active');

            //Transfer Reason Types
            Route::get('transfer-reason-types/records', 'Tenant\TransferReasonTypeController@records');
            Route::get('transfer-reason-types/record/{code}', 'Tenant\TransferReasonTypeController@record');
            Route::post('transfer-reason-types', 'Tenant\TransferReasonTypeController@store');
            Route::delete('transfer-reason-types/{code}', 'Tenant\TransferReasonTypeController@destroy');

            // Affectation IGV types
            Route::get('item-affectations-igv/records', 'Tenant\ItemAffectationsIgvController@records');
            Route::get('item-affectations-igv/active/{id}/{active}', 'Tenant\ItemAffectationsIgvController@changeActive');

            // Operation types
            Route::get('operation-types/records', 'Tenant\OperationTypeController@records');
            Route::get('operation-types/active/{id}/{active}', 'Tenant\OperationTypeController@changeActive');


            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            // Se retiró el CRUD del catálogo peruano de detracciones.
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES

            //Banks
            Route::get('banks/records', 'Tenant\BankController@records');
            Route::get('banks/record/{bank}', 'Tenant\BankController@record');
            Route::post('banks', 'Tenant\BankController@store');
            Route::delete('banks/{bank}', 'Tenant\BankController@destroy');

            //Exchange Rates
            Route::get('exchange_rates/records', 'Tenant\ExchangeRateController@records');
            Route::post('exchange_rates', 'Tenant\ExchangeRateController@store');

            //Currency Types
            Route::get('currency_types/records', 'Tenant\CurrencyTypeController@records');
            Route::get('currency_types/record/{currency_type}', 'Tenant\CurrencyTypeController@record');
            Route::post('currency_types', 'Tenant\CurrencyTypeController@store');
            Route::delete('currency_types/{currency_type}', 'Tenant\CurrencyTypeController@destroy');

            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES

            //Tribute Concept Type
            Route::get('tribute_concept_types/records', 'Tenant\TributeConceptTypeController@records');
            Route::get('tribute_concept_types/record/{id}', 'Tenant\TributeConceptTypeController@record');
            Route::post('tribute_concept_types', 'Tenant\TributeConceptTypeController@store');
            Route::delete('tribute_concept_types/{id}', 'Tenant\TributeConceptTypeController@destroy');

            //purchases
            Route::middleware('tenant.access:purchases.purchases_list,purchases.purchases_create')->group(function () {
                Route::get('purchases/create/{purchase_order_id?}', 'Tenant\PurchaseController@create')->name('tenant.purchases.create');
                Route::get('purchases/tables', 'Tenant\PurchaseController@tables');
                Route::get('purchases/table/{table}', 'Tenant\PurchaseController@table');
                Route::post('purchases', 'Tenant\PurchaseController@store');
                Route::get('purchases/search-items', 'Tenant\PurchaseController@searchItems');
                Route::get('purchases/search/item/{item}', 'Tenant\PurchaseController@searchItemById');
                Route::post('purchases/search/purchase_order','Tenant\PurchaseController@searchPurchaseOrder');
                Route::get('purchases/item/tables', 'Tenant\PurchaseController@item_tables');
            });

            Route::middleware('tenant.access:purchases.purchases_list')->group(function () {
                Route::get('purchases', 'Tenant\PurchaseController@index')->name('tenant.purchases.index');
                Route::get('purchases/columns', 'Tenant\PurchaseController@columns');
                Route::get('purchases/records', 'Tenant\PurchaseController@records');
                Route::post('purchases/update', 'Tenant\PurchaseController@update');
                Route::get('purchases/record/{document}', 'Tenant\PurchaseController@record');
                Route::get('purchases/edit/{id}', 'Tenant\PurchaseController@edit');
                Route::get('purchases/anular/{id}', 'Tenant\PurchaseController@anular');
                Route::post('purchases/guide/{purchase}', 'Tenant\PurchaseController@processGuides');
                Route::post('purchases/guide-file/upload', 'Tenant\PurchaseController@uploadAttached');
                Route::get('purchases/guides-file/download-file/{purchase}/{filename}', 'Tenant\PurchaseController@downloadGuide');
                Route::post('purchases/save_guide/{purchase}', 'Tenant\PurchaseController@processGuides');
                Route::get('purchases/delete/{id}', 'Tenant\PurchaseController@delete');
                Route::post('purchases/import', 'Tenant\PurchaseController@import');
                Route::delete('purchases/destroy_purchase_item/{purchase_item}', 'Tenant\PurchaseController@destroy_purchase_item');
            });


            //quotations
            Route::get('quotations', 'Tenant\QuotationController@index')->name('tenant.quotations.index')->middleware('redirect.level');
            Route::get('quotations/columns', 'Tenant\QuotationController@columns');
            Route::get('quotations/records', 'Tenant\QuotationController@records');
            Route::get('quotations/create/{id?}/{type?}', 'Tenant\QuotationController@create')->name('tenant.quotations.create')->middleware('redirect.level');
            Route::get('quotations/edit/{id}', 'Tenant\QuotationController@edit')->middleware('redirect.level');

            Route::get('quotations/state-type/{state_type_id}/{id}', 'Tenant\QuotationController@updateStateType');
            Route::get('quotations/filter', 'Tenant\QuotationController@filter');
            Route::get('quotations/tables', 'Tenant\QuotationController@tables');
            Route::get('quotations/table/{table}', 'Tenant\QuotationController@table');
            Route::post('quotations', 'Tenant\QuotationController@store');
            Route::post('quotations/update', 'Tenant\QuotationController@update');
            Route::get('quotations/prices/{id}', 'Tenant\QuotationController@pricesRecord');
            Route::post('quotations/update-prices', 'Tenant\QuotationController@updatePrices');
            Route::get('quotations/record/{quotation}', 'Tenant\QuotationController@record');
            Route::get('quotations/anular/{id}', 'Tenant\QuotationController@anular');
            Route::get('quotations/item/tables', 'Tenant\QuotationController@item_tables');
            Route::get('quotations/option/tables', 'Tenant\QuotationController@option_tables');
            Route::get('quotations/search/customers', 'Tenant\QuotationController@searchCustomers');
            Route::get('quotations/search/customer/{id}', 'Tenant\QuotationController@searchCustomerById');
            Route::get('quotations/download/{external_id}/{format?}', 'Tenant\QuotationController@download');
            // Route::get('quotations/print/{external_id}/{format?}', 'Tenant\QuotationController@toPrint')->middleware(['auth', 'locked.tenant']);
            Route::post('quotations/email', 'Tenant\QuotationController@email');
            Route::post('quotations/duplicate', 'Tenant\QuotationController@duplicate');
            Route::get('quotations/record2/{quotation}', 'Tenant\QuotationController@record2');
            Route::get('quotations/changed/{quotation}', 'Tenant\QuotationController@changed');

            Route::get('quotations/search-items', 'Tenant\QuotationController@searchItems');
            Route::get('quotations/search/item/{item}', 'Tenant\QuotationController@searchItemById');
            Route::get('quotations/item-warehouses/{item}', 'Tenant\QuotationController@itemWarehouses');

            //sale-notes
            Route::get('sale-notes', 'Tenant\SaleNoteController@index')->name('tenant.sale_notes.index')->middleware('redirect.level');
            Route::get('sale-notes/columns', 'Tenant\SaleNoteController@columns');
            Route::get('sale-notes/columns2', 'Tenant\SaleNoteController@columns2');

            Route::get('sale-notes/records', 'Tenant\SaleNoteController@records');
            Route::get('sale-notes/totals', 'Tenant\SaleNoteController@totals');
            // Route::get('sale-notes/create', 'Tenant\SaleNoteController@create')->name('tenant.sale_notes.create');
            Route::get('sale-notes/create/{salenote?}', 'Tenant\SaleNoteController@create')->name('tenant.sale_notes.create')->middleware('redirect.level');

            Route::get('sale-notes/tables', 'Tenant\SaleNoteController@tables');
            Route::post('sale-notes/duplicate', 'Tenant\SaleNoteController@duplicate');
            Route::post('sale-notes/custom-fields/update', 'Tenant\SaleNoteController@updateCustomFields');
            Route::get('sale-notes/table/{table}', 'Tenant\SaleNoteController@table');
            Route::post('sale-notes', 'Tenant\SaleNoteController@store');
            Route::get('sale-notes/record/{salenote}', 'Tenant\SaleNoteController@record');
            Route::get('sale-notes/item/tables', 'Tenant\SaleNoteController@item_tables');
            Route::get('sale-notes/search/customers', 'Tenant\SaleNoteController@searchCustomers');
            Route::get('sale-notes/search/customer/{id}', 'Tenant\SaleNoteController@searchCustomerById');
            // Route::get('sale-notes/print/{external_id}/{format?}', 'Tenant\SaleNoteController@toPrint')->middleware(['auth', 'locked.tenant']);
            Route::get('sale-notes/record2/{salenote}', 'Tenant\SaleNoteController@record2');
            Route::get('sale-notes/option/tables', 'Tenant\SaleNoteController@option_tables');
            Route::get('sale-notes/changed/{salenote}', 'Tenant\SaleNoteController@changed');
            Route::post('sale-notes/email', 'Tenant\SaleNoteController@email');
            Route::get('sale-notes/print-a5/{sale_note_id}/{format}', 'Tenant\SaleNotePaymentController@toPrint');
            Route::get('sale-notes/dispatches', 'Tenant\SaleNoteController@dispatches');
            Route::delete('sale-notes/destroy_sale_note_item/{sale_note_item}', 'Tenant\SaleNoteController@destroy_sale_note_item');
            Route::get('sale-notes/search-items', 'Tenant\SaleNoteController@searchItems');
            Route::get('sale-notes/search/item/{item}', 'Tenant\SaleNoteController@searchItemById');
            Route::get('sale-notes/list-by-client', 'Tenant\SaleNoteController@saleNotesByClient');
            Route::post('sale-notes/items', 'Tenant\SaleNoteController@getItemsFromNotes');
            Route::get('sale-notes/config-group-items', 'Tenant\SaleNoteController@getConfigGroupItems');

            Route::get('sale_note_payments/records/{sale_note}', 'Tenant\SaleNotePaymentController@records');
            Route::get('sale_note_payments/document/{sale_note}', 'Tenant\SaleNotePaymentController@document');
            Route::get('sale_note_payments/tables', 'Tenant\SaleNotePaymentController@tables');
            Route::post('sale_note_payments', 'Tenant\SaleNotePaymentController@store');
            Route::delete('sale_note_payments/{sale_note_payment}', 'Tenant\SaleNotePaymentController@destroy');

            Route::post('sale-notes/enabled-concurrency', 'Tenant\SaleNoteController@enabledConcurrency');

            Route::post('sale-notes/anulate/{id}', 'Tenant\SaleNoteController@anulate');

            Route::get('sale-notes/downloadExternal/{external_id}/{format?}', 'Tenant\SaleNoteController@downloadExternal');

            Route::post('sale-notes/transform-data-order', 'Tenant\SaleNoteController@transformDataOrder');
            Route::post('sale-notes/items-by-ids', 'Tenant\SaleNoteController@getItemsByIds');
            Route::post('sale-notes/delete-relation-invoice', 'Tenant\SaleNoteController@deleteRelationInvoice');

            // Route::get('sale-notes/record-generate-document/{salenote}', 'Tenant\SaleNoteController@recordGenerateDocument');

            Route::get('sale-notes/dispatch/{id}', 'Tenant\SaleNoteController@recordsDispatch');
            Route::post('sale-notes/dispatch', 'Tenant\SaleNoteController@recordDispatch');
            Route::post('sale-notes/dispatch/statusUpdate', 'Tenant\SaleNoteController@statusUpdate');
            Route::delete('sale-notes/dispatch/delete/{id}', 'Tenant\SaleNoteController@destroyStatus');
            Route::get('sale-notes/dispatch_note/{id}', 'Tenant\SaleNoteController@recordsDispatchNote');

            //POS
            Route::get('pos', 'Tenant\PosController@index')->name('tenant.pos.index')->middleware('redirect.level');
            Route::get('pos_full', 'Tenant\PosController@index_full')->name('tenant.pos_full.index');

            Route::get('pos/search_items', 'Tenant\PosController@search_items');
            Route::get('pos/tables', 'Tenant\PosController@tables');
            Route::get('pos/table/{table}', 'Tenant\PosController@table');
            Route::get('pos/search_customers', 'Tenant\PosController@search_customers');
            Route::get('pos/payment_tables', 'Tenant\PosController@payment_tables');
            Route::get('pos/payment', 'Tenant\PosController@payment')->name('tenant.pos.payment');
            Route::get('pos/status_configuration', 'Tenant\PosController@status_configuration');
            Route::get('pos/validate_stock/{item}/{quantity}', 'Tenant\PosController@validate_stock');
            Route::get('pos/items', 'Tenant\PosController@item');
            Route::get('pos/item/{id}', 'Tenant\PosController@singleItem')->where('id', '[0-9]+');
            Route::get('pos/search_items_cat', 'Tenant\PosController@search_items_cat');

            Route::get('cash', 'Tenant\CashController@index')->name('tenant.cash.index')->middleware('redirect.level');
            Route::get('cash/columns', 'Tenant\CashController@columns');
            Route::get('cash/records', 'Tenant\CashController@records');
            Route::get('cash/create', 'Tenant\CashController@create')->name('tenant.cash.create');
            Route::get('cash/tables', 'Tenant\CashController@tables');
            Route::get('cash/opening_cash', 'Tenant\CashController@opening_cash');
            Route::get('cash/opening_cash_check/{user_id}', 'Tenant\CashController@opening_cash_check');

            Route::post('cash', 'Tenant\CashController@store');
            Route::post('cash/cash_document', 'Tenant\CashController@cash_document');
            Route::get('cash/close/{cash}/preview', 'Tenant\CashController@previewClose');
            Route::post('cash/close/{cash}', 'Tenant\CashController@close');
            Route::get('cash/report', 'Tenant\CashController@report_general');

            Route::get('cash/record/{cash}', 'Tenant\CashController@record');
            Route::delete('cash/{cash}', 'Tenant\CashController@destroy');
            Route::get('cash/item/tables', 'Tenant\CashController@item_tables');
            Route::get('cash/search/customers', 'Tenant\CashController@searchCustomers');
            Route::get('cash/search/customer/{id}', 'Tenant\CashController@searchCustomerById');

            Route::get('cash/report/products/{cash}/{is_garage?}', 'Tenant\CashController@report_products');
            Route::get('cash/report/products-excel/{cash}', 'Tenant\CashController@report_products_excel');

            //POS VENTA RAPIDA
            Route::get('pos/fast', 'Tenant\PosController@fast')->name('tenant.pos.fast');
            Route::get('pos/garage', 'Tenant\PosController@garage')->name('tenant.pos.garage');


            //Tags
            Route::get('tags', 'Tenant\TagController@index')->name('tenant.tags.index');
            Route::get('tags/columns', 'Tenant\TagController@columns');
            Route::get('tags/records', 'Tenant\TagController@records');
            Route::get('tags/record/{tag}', 'Tenant\TagController@record');
            Route::post('tags', 'Tenant\TagController@store');
            Route::delete('tags/{tag}', 'Tenant\TagController@destroy');

            //Promotion
            // Route::get('promotions', 'Tenant\PromotionController@index')->name('tenant.promotion.index');
            Route::get('promotions/columns', 'Tenant\PromotionController@columns');
            Route::get('promotions/tables', 'Tenant\PromotionController@tables');
            Route::get('promotions/records', 'Tenant\PromotionController@records');
            Route::get('promotions/record/{tag}', 'Tenant\PromotionController@record');
            Route::post('promotions', 'Tenant\PromotionController@store');
            Route::delete('promotions/{promotion}', 'Tenant\PromotionController@destroy');
            Route::post('promotions/upload', 'Tenant\PromotionController@upload');

            //Promotions-list
            Route::post('promotions-list', 'Tenant\PromotionController@storePromotionList');
            Route::get('promotions-list/records', 'Tenant\PromotionController@recordsPromotionList');

            //Spot-list
            Route::post('spot-list', 'Tenant\PromotionController@storeSpotList');
            Route::put('spot-list/{id}', 'Tenant\PromotionController@storeSpotList');
            Route::get('spot-list/records', 'Tenant\PromotionController@recordsSpotList');
            Route::get('spot-list/record/{id}', 'Tenant\PromotionController@record');

            Route::get('item-sets', 'Tenant\ItemSetController@index')->name('tenant.item_sets.index')->middleware('redirect.level');
            Route::get('item-sets/columns', 'Tenant\ItemSetController@columns');
            Route::get('item-sets/records', 'Tenant\ItemSetController@records');
            Route::get('item-sets/tables', 'Tenant\ItemSetController@tables');
            Route::get('item-sets/record/{item}', 'Tenant\ItemSetController@record');
            Route::post('item-sets', 'Tenant\ItemSetController@store');
            Route::delete('item-sets/{item}', 'Tenant\ItemSetController@destroy');
            Route::delete('item-sets/item-unit-type/{item}', 'Tenant\ItemSetController@destroyItemUnitType');
            Route::post('item-sets/import', 'Tenant\ItemSetController@import');
            Route::post('item-sets/upload', 'Tenant\ItemSetController@upload');
            Route::post('item-sets/visible_store', 'Tenant\ItemSetController@visibleStore');
            Route::get('item-sets/item/tables', 'Tenant\ItemSetController@item_tables');

            Route::get('person-types/columns', 'Tenant\PersonTypeController@columns');
            Route::get('person-types', 'Tenant\PersonTypeController@index')->name('tenant.person_types.index');
            Route::get('person-types/records', 'Tenant\PersonTypeController@records');
            Route::get('person-types/record/{person}', 'Tenant\PersonTypeController@record');
            Route::post('person-types', 'Tenant\PersonTypeController@store');
            Route::delete('person-types/{person}', 'Tenant\PersonTypeController@destroy');

            //Cuenta
            Route::get('cuenta/payment_index', 'Tenant\AccountController@paymentIndex')->name('tenant.payment.index');
            Route::get('cuenta/configuration', 'Tenant\AccountController@index')->name('tenant.configuration.index');
            Route::get('cuenta/payment_records', 'Tenant\AccountController@paymentRecords');
            Route::get('cuenta/tables', 'Tenant\AccountController@tables');
            Route::post('cuenta/update_plan', 'Tenant\AccountController@updatePlan');
            Route::get('cuenta/plan_change/tables', 'Tenant\AccountController@planChangeTables');
            Route::post('cuenta/plan_change/order', 'Tenant\AccountController@createPlanChangeOrder');

            //Payment Methods

            //formats PDF
            Route::get('templates', 'Tenant\FormatTemplateController@records');
            // Configuración del Login
            Route::get('login-page', 'Tenant\LoginConfigurationController@index')->name('tenant.login_page')->middleware('redirect.level');
            Route::post('login-page/upload-bg-image', 'Tenant\LoginConfigurationController@uploadBgImage');
            Route::post('login-page/update', 'Tenant\LoginConfigurationController@update');


            Route::post('extra_info/items', 'Tenant\ExtraInfoController@getExtraDataForItems');

            //liquidacion de compra
            Route::middleware('tenant.access:advanced.advanced_purchase_settlements')->group(function () {
                Route::get('purchase-settlements', 'Tenant\PurchaseSettlementController@index')->name('tenant.purchase-settlements.index')->middleware('redirect.level');
                Route::get('purchase-settlements/columns', 'Tenant\PurchaseSettlementController@columns');
                Route::get('purchase-settlements/records', 'Tenant\PurchaseSettlementController@records');
                Route::get('purchase-settlements/create/{order_id?}', 'Tenant\PurchaseSettlementController@create')->name('tenant.purchase-settlements.create')->middleware('redirect.level');
                Route::post('purchase-settlements', 'Tenant\PurchaseSettlementController@store');
                Route::get('purchase-settlements/tables', 'Tenant\PurchaseSettlementController@tables');
                Route::get('purchase-settlements/table/{table}', 'Tenant\PurchaseSettlementController@table');
                Route::get('purchase-settlements/record/{document}', 'Tenant\PurchaseSettlementController@record');
            });

            //Almacen de columnas por usuario
            Route::post('validate_columns','Tenant\SettingController@getColumnsToDatatable');

            Route::post('general-upload-temp-image', 'Controller@generalUploadTempImage');

            Route::get('general-get-current-warehouse', 'Controller@generalGetCurrentWarehouse');

            // test theme
            // Route::get('testtheme', function () {
            //     return view('tenant.layouts.partials.testtheme');
            // });

        });
    });
} else {
    $prefix = env('PREFIX_URL',null);
    $prefix = !empty($prefix)?$prefix.".":'';
    $app_url = $prefix. env('APP_URL_BASE');

    Route::domain($app_url)->group(function () {
        Route::get('login', 'System\LoginController@showLoginForm')->name('login');
        Route::post('login', 'System\LoginController@login');
        Route::get('plans/api', 'System\Api\PlanController@records')->name('plans');
        Route::post('logout', 'System\LoginController@logout')->name('logout');
        // --- RUTAS NUEVAS PARA RECUPERACIÓN (ADMIN) ---
        // Recuperación de Contraseña (ADMIN)
        Route::get('password/reset', 'System\Auth\ForgotPasswordController@showLinkRequestForm')->name('password.request');
        Route::post('password/email', 'System\Auth\ForgotPasswordController@sendResetLinkEmail')->name('password.email');
        Route::get('password/reset/{token}', 'System\Auth\ResetPasswordController@showResetForm')->name('password.reset');
        Route::post('password/reset', 'System\Auth\ResetPasswordController@reset')->name('password.update');
        // ----------------------------------------------
        Route::get('phone', 'System\UserController@getPhone');

        // Página pública de Términos y Condiciones (decide según configuración del system).
        Route::get('terminos-y-condiciones', 'System\TermsController@show')->name('system.terms');

        if (config('tenant.public_document_search_enabled')) {
            Route::middleware('throttle:30,1')->group(function () {
                Route::get('consultas', 'System\PublicDocumentSearchController@index')->name('system.public_search.index');
                Route::post('consultas', 'System\PublicDocumentSearchController@search')->name('system.public_search.search');
                Route::get('consultas/widget/{slug}', 'System\PublicDocumentSearchController@widget')->name('system.public_search.widget');
                Route::post('consultas/widget/{slug}', 'System\PublicDocumentSearchController@searchWidget')
                    ->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class)
                    ->name('system.public_search.widget.search');
                Route::get('consultas/widget', 'System\PublicDocumentSearchController@widgetInternal')->name('system.public_search.widget.internal');
            });
            Route::get('consultas/embed.js', 'System\PublicDocumentSearchController@embedScript')->name('system.public_search.embed');
        }

        Route::get('payment-orders/payment-view/{uuid}', 'System\PaymentOrderController@paymentView')->name('system.payments-view.index');

        Route::post('payment-orders/payment-view/pays', 'System\PaymentOrderController@paymentViewPay');

        Route::prefix('pago')->group(function () {
            Route::get('{uuid}', 'System\PaymentOrderPublicController@show')->name('payment.public.show');
            Route::get('{uuid}/success', 'System\PaymentOrderPublicController@success')->name('payment.public.success');
            Route::get('{uuid}/checkout-config', 'System\PaymentOrderPublicController@enabledCheckout');

            Route::prefix('{uuid}/izipay')->group(function () {
                Route::get('record', 'System\PaymentOrderPublicController@izipayRecord');
                Route::post('payment', 'System\PaymentOrderPublicController@izipayPayment');
                Route::post('transaction', 'System\PaymentOrderPublicController@izipayTransaction');
            });
        });

        //Register
        Route::prefix('register')->group(function () {

            Route::get('/disabled', 'System\GuestRegisterController@disabled')->name('guest.register.disabled');

            Route::middleware('enable.guest.register')->group(function () {
                Route::get('/', 'System\GuestRegisterController@index')->name('guest.register.index');
                Route::post('register', 'System\GuestRegisterController@register');
                Route::get('check-subdomain/{subdomain}', 'System\GuestRegisterController@checkSubdomain');
                Route::get('check-ruc/{number}', 'System\GuestRegisterController@checkRuc');
                Route::post('resend-email', 'System\GuestRegisterController@resendEmail');
                Route::get('email/verify/{id}/{hash}/{client_id}', 'System\GuestRegisterController@verifyGuestRegisteredEmail')->name('guest-register.verification.verify');
                Route::get('service/ruc/{number}', 'System\ServiceController@ruc');
            });
        });
        //guest-Register
        // Route::prefix('guest-register')->group(function () {
        //     $config = Configuration::first();
        //     if ($config && $config->enable_guest_register) {
        //         Route::get('/', 'System\GuestRegisterController@index')->name('guest.register.index');
        //         Route::post('register', 'System\GuestRegisterController@register');
        //         Route::post('resend-email', 'System\GuestRegisterController@resendEmail');
        //         Route::get('email/verify/{id}/{hash}/{client_id}', 'System\GuestRegisterController@verifyGuestRegisteredEmail')->name('guest-register.verification.verify');
        //         Route::get('service/ruc/{number}', 'System\ServiceController@ruc');
        //     }else{
        //         Route::get('/', 'System\GuestRegisterController@disabled')->name('guest.register.disabled');
        //     }
        // });

        Route::middleware(['auth:admin', 'reseller.system.admin'])->group(function () {
            Route::get('logs', '\Rap2hpoutre\LaravelLogViewer\LogViewerController@index');
            Route::get('/', function () {
                return redirect()->route('system.dashboard');
            });
            Route::get('dashboard', 'System\HomeController@index')->name('system.dashboard');

            Route::get('configurations/public-search', 'System\PublicDocumentSearchController@getMainBackground')->name('system.public_search.background.record');
            Route::post('configurations/public-search', 'System\PublicDocumentSearchController@updateMainBackground')->name('system.public_search.background.update');
            Route::post('consultas/widget/{slug}/background', 'System\PublicDocumentSearchController@updateWidgetBackground')->name('system.public_search.widget.background.update');

            //Clients
            Route::get('clients', 'System\ClientController@index')->name('system.clients.index');
            Route::get('clients/records', 'System\ClientController@records');
            Route::get('clients/record/{client}', 'System\ClientController@record');

            // Admin Reseller - Administradores
            // Nota: se usa [AdminResellerUserController::class, ...] para evitar errores de resolución de clase
            // con el namespace del RouteServiceProvider. Parámetro {administrator} + User tipado evita
            // colisiones de route-model-binding con rutas tenant que usan {user}.
            Route::prefix('admin-reseller/administrators')->group(function () {
                Route::get('/', [AdminResellerUserController::class, 'index'])->name('system.admin_reseller.administrators.index');
                Route::get('/records', [AdminResellerUserController::class, 'records']);
                Route::post('/', [AdminResellerUserController::class, 'store']);
                Route::put('/{administrator}', [AdminResellerUserController::class, 'update']);
                Route::delete('/{administrator}', [AdminResellerUserController::class, 'destroy']);
            });

            Route::get('clients/create', 'System\ClientController@create');
            Route::get('clients/tables', 'System\ClientController@tables');
            Route::get('clients/charts', 'System\ClientController@charts');
            Route::post('clients', 'System\ClientController@store');
            Route::post('clients/update', 'System\ClientController@update');
            Route::get('clients/search', 'System\ClientController@search');
            Route::post('clients/test-email', 'System\ClientController@testEmail');

            Route::delete('clients/{client}/{input_validate}', 'System\ClientController@destroy');
            // Route::delete('clients/{client}', 'System\ClientController@destroy');

            Route::post('clients/password/{client}', 'System\ClientController@password');
            Route::post('clients/locked_emission', 'System\ClientController@lockedEmission');
            Route::post('clients/locked_tenant', 'System\ClientController@lockedTenant');
            // Route::post('clients/locked_tenant', 'System\ClientController@lockedTenant'); //Linea repetida

            Route::post('clients/locked_user', 'System\ClientController@lockedUser');
            Route::post('clients/renew_plan', 'System\ClientController@renewPlan');

            Route::post('clients/set_billing_cycle', 'System\ClientController@startBillingCycle');

            Route::post('clients/locked-by-column', 'System\ClientController@lockedByColumn');
            Route::post('secret-login', 'System\SecretLoginController@secretLogin');

            Route::post('clients/upload', 'System\ClientController@upload');
            Route::get('clients/confirm-limit-reseller', 'System\ClientController@confirmLimitReseller');

            Route::get('client_payments/records/{client_id}', 'System\ClientPaymentController@records');
            Route::get('client_payments/client/{client_id}', 'System\ClientPaymentController@client');
            Route::get('client_payments/tables', 'System\ClientPaymentController@tables');
            Route::post('client_payments', 'System\ClientPaymentController@store');
            Route::delete('client_payments/{client_payment}', 'System\ClientPaymentController@destroy');
            Route::get('client_payments/cancel_payment/{client_payment_id}', 'System\ClientPaymentController@cancel_payment');

            Route::get('client_account_status/records/{client_id}', 'System\AccountStatusController@records');
            Route::get('client_account_status/client/{client_id}', 'System\AccountStatusController@client');
            Route::get('client_account_status/tables', 'System\AccountStatusController@tables');

            //Planes
            Route::get('plans', 'System\PlanController@index')->name('system.plans.index');
            Route::get('plans/records', 'System\PlanController@records');
            Route::get('plans/tables', 'System\PlanController@tables');
            Route::get('plans/popular', 'System\PlanController@popular');
            Route::post('plans/popular/{plan}', 'System\PlanController@setPopular');
            Route::get('plans/record/{plan}', 'System\PlanController@record');
            Route::post('plans', 'System\PlanController@store');
            Route::delete('plans/{plan}', 'System\PlanController@destroy');

            //Giro de negocio
            Route::get('business-turns', 'System\BusinessTurnController@index')->name('system.business-turns.index');
            Route::get('business-turns/records', 'System\BusinessTurnController@records');
            Route::get('business-turns/tables', 'System\BusinessTurnController@tables');
            Route::get('business-turns/record/{business_turn}', 'System\BusinessTurnController@record');
            Route::post('business-turns', 'System\BusinessTurnController@store');
            Route::post('business-turns/change-active', 'System\BusinessTurnController@changeActive');
            Route::delete('business-turns/{business_turn}', 'System\BusinessTurnController@destroy');

            //Pagos
            Route::get('payment-orders', 'System\PaymentOrderController@index')->name('system.payments.index');
            Route::get('payment-orders/records', 'System\PaymentOrderController@records');
            Route::get('payment-orders/tables', 'System\PaymentOrderController@tables');
            Route::get('payment-orders/cancel/{id}','System\PaymentOrderController@cancel' );
            Route::get('payment-orders/pays/{id}','System\PaymentOrderController@pays' );
            Route::get('payment-orders/notify/{id}','System\PaymentOrderController@notify' );
            Route::post('payment-orders/updateTable','System\PaymentOrderController@updateTable');
            Route::post('payment-orders/create','System\PaymentOrderController@create' );
            Route::post('payment-orders/updateClient/{id}','System\PaymentOrderController@updateClient' );
            Route::get('payment-orders/client/tables','System\PaymentOrderController@clientTables' );


            //Massive Invoice
            Route::get('massive-invoice', 'System\MassiveInvoiceController@index')->name('system.massive-invoice.index');
            Route::get('massive-invoice/download-format', 'System\MassiveInvoiceController@downloadFormat')->name('system.massive-invoice.download');
            Route::post('massive-invoice/upload', 'System\MassiveInvoiceController@upload')->name('system.massive-invoice.upload');
            Route::post('massive-invoice/process', 'System\MassiveInvoiceController@process')->name('system.massive-invoice.process');
            Route::get('massive-invoice/records', 'System\MassiveInvoiceController@records');
            Route::get('massive-invoice/export', 'System\MassiveInvoiceController@export');
            Route::get('massive-invoice/download/{id}/{type}', 'System\MassiveInvoiceController@downloadFile');

            //Storage management
            Route::get('storage-management', 'System\StorageManagementController@index')->name('system.storage-management.index');
            Route::get('storage-management/records', 'System\StorageManagementController@records');
            Route::get('storage-management/packages/{uuid}', 'System\StorageManagementController@packages');
            Route::post('storage-management/clean/{uuid}', 'System\StorageManagementController@clean');
            // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            Route::get('storage-management/operations/{id}', 'System\StorageManagementController@operation');
            // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
            Route::get('storage-management/configurations', 'System\StorageManagementController@configurations');
            Route::get('storage-management/configurations/tables', 'System\StorageManagementController@configurationTables');
            Route::post('storage-management/configurations', 'System\StorageManagementController@storeConfiguration');
            Route::delete('storage-management/configurations/{id}', 'System\StorageManagementController@destroyConfiguration');

            //Users
            Route::get('users/create', 'System\UserController@create')->name('system.users.create');
            Route::get('users/record', 'System\UserController@record');
            Route::post('users', 'System\UserController@store');

            Route::get('services/ruc/{number}', 'System\ServiceController@ruc');
            // ########## INICIO CAMBIO RIF SUPER ADMIN
            Route::get('services/rif/{rif}', 'System\ServiceController@rif');
            // ######### FIN CAMBIO RIF SUPER ADMIN

            Route::get('configurations', 'System\ConfigurationController@index')->name('system.configuration.index');
            Route::get('configurations/mozo', 'System\MozoController@index')->name('system.mozo.index');
            Route::get('configurations/mozo/record', 'System\MozoController@record')->name('system.mozo.record');
            Route::put('configurations/mozo', 'System\MozoController@update')->name('system.mozo.update');
            Route::put('configurations/mozo/brand-name', 'System\MozoController@updateBrandName')->name('system.mozo.brand_name.update');
            Route::put('configurations/mozo/colors', 'System\MozoController@updateColors')->name('system.mozo.colors.update');
            Route::post('configurations/mozo/logo', 'System\MozoController@updateLogo')->name('system.mozo.logo.update');
            Route::delete('configurations/mozo/logo', 'System\MozoController@destroyLogo')->name('system.mozo.logo.destroy');
            Route::get('configurations/benahiapos/record', 'System\BenahiaPosController@record')->name('system.benahiapos.record');
            Route::put('configurations/benahiapos', 'System\BenahiaPosController@update')->name('system.benahiapos.update');
            Route::put('configurations/benahiapos/brand-name', 'System\BenahiaPosController@updateBrandName')->name('system.benahiapos.brand_name.update');
            Route::put('configurations/benahiapos/colors', 'System\BenahiaPosController@updateColors')->name('system.benahiapos.colors.update');
            Route::post('configurations/benahiapos/logo', 'System\BenahiaPosController@updateLogo')->name('system.benahiapos.logo.update');
            Route::delete('configurations/benahiapos/logo', 'System\BenahiaPosController@destroyLogo')->name('system.benahiapos.logo.destroy');
            Route::get('configurations/vendeya/record', 'System\BenahiaPosController@record')->name('system.vendeya.record');
            Route::put('configurations/vendeya', 'System\BenahiaPosController@update')->name('system.vendeya.update');
            Route::put('configurations/vendeya/brand-name', 'System\BenahiaPosController@updateBrandName')->name('system.vendeya.brand_name.update');
            Route::put('configurations/vendeya/colors', 'System\BenahiaPosController@updateColors')->name('system.vendeya.colors.update');
            Route::post('configurations/vendeya/logo', 'System\BenahiaPosController@updateLogo')->name('system.vendeya.logo.update');
            Route::delete('configurations/vendeya/logo', 'System\BenahiaPosController@destroyLogo')->name('system.vendeya.logo.destroy');
            Route::post('configurations/login', 'System\ConfigurationController@storeLoginSettings');
            Route::post('configurations/bg', 'System\ConfigurationController@storeBgLogin');
            Route::post('configurations/other-configuration', 'System\ConfigurationController@storeOtherConfiguration');
            Route::get('configurations/get-other-configuration', 'System\ConfigurationController@getOtherConfiguration');
            Route::post('configurations/update-guest-register', 'System\ConfigurationController@updateGuestRegister');
            Route::get('configurations/get-settings', 'System\ConfigurationController@getSettings');
            Route::post('configurations/update-toggle', 'System\ConfigurationController@updateToggle');
            Route::post('configurations/upload-tenant-ads', 'System\ConfigurationController@uploadTenantAds');

            Route::get('companies/record', 'System\CompanyController@record');
            Route::post('companies', 'System\CompanyController@store');

            // auto-update
            Route::get('auto-update', 'System\UpdateController@index')->name('system.update');
            Route::get('auto-update/pre-check', 'System\UpdateController@preCheck')->name('system.update.pre-check');
            Route::get('auto-update/branches', 'System\UpdateController@branches')->name('system.update.branches');
            Route::get('auto-update/branch', 'System\UpdateController@branch')->name('system.update.branch');
            Route::get('auto-update/pull/{branch}', 'System\UpdateController@pull')->name('system.update.pull');
            Route::get('auto-update/artisan/migrate', 'System\UpdateController@artisanMigrate')->name('system.update.artisan.migrate');
            Route::get('auto-update/artisan/migrate/tenant', 'System\UpdateController@artisanTenancyMigrate')->name('system.update.artisan.tenancy.migrate');
            Route::get('auto-update/artisan/config-cache', 'System\UpdateController@artisanConfigCache')->name('system.update.artisan.config-cache');
            Route::get('auto-update/artisan/cache-clear', 'System\UpdateController@artisanCacheClear')->name('system.update.artisan.cache-clear');
            Route::get('auto-update/artisan/clear', 'System\UpdateController@artisanClear')->name('system.update.artisan.clear');
            Route::get('auto-update/composer/install', 'System\UpdateController@composerInstall')->name('system.update.composer.install');
            Route::get('auto-update/keygen', 'System\UpdateController@keygen')->name('system.update.keygen');
            Route::get('auto-update/version', 'System\UpdateController@version')->name('system.update.version');
            Route::get('auto-update/changelog', 'System\UpdateController@changelog')->name('system.changelog');

            //Configuration

            Route::post('configurations', 'System\ConfigurationController@store');
            Route::get('configurations/record', 'System\ConfigurationController@record');

            // Proveedor de IA (compartido por todos los tenants)
            Route::get('configurations/openai', 'System\ConfigurationController@openAiConfig');
            Route::post('configurations/openai', 'System\ConfigurationController@storeOpenAiConfig');
            Route::post('configurations/openai/test', 'System\ConfigurationController@testOpenAiConnection');
            Route::post('configurations/openai/models', 'System\ConfigurationController@listOpenAiModels');

            // Visual theme configuration routes
            Route::post('configurations/visual-theme', 'System\ConfigurationController@storeVisualTheme');
            Route::get('configurations/visual-theme', 'System\ConfigurationController@getVisualTheme');

            // System skins
            Route::get('configurations/system-skins', 'System\ConfigurationController@getSystemSkins');
            Route::get('configurations/system-skins/check', 'System\ConfigurationController@checkSystemSkinName');
            Route::post('configurations/system-skins/upload', 'System\ConfigurationController@uploadSystemSkin');
            Route::post('configurations/system-skins/replace', 'System\ConfigurationController@replaceSystemSkin');
            Route::post('configurations/system-skins/revert', 'System\ConfigurationController@revertSystemSkin');
            Route::post('configurations/system-skins/sync', 'System\ConfigurationController@syncDefaultSkin');
            Route::post('configurations/system-skins/delete', 'System\ConfigurationController@deleteSystemSkin');
            Route::post('configurations/system-skins/set-tenant-default', 'System\ConfigurationController@setTenantDefaultSkin');
            Route::post('configurations/system-skins/force', 'System\ConfigurationController@forceSystemSkin');
            Route::post('configurations/system-skins/toggle-visibility', 'System\ConfigurationController@toggleSkinVisibility');

            Route::get('information', 'System\ConfigurationController@InfoIndex')->name('system.information');
            Route::get('status/history', 'System\StatusController@history')->name('system.status');
            Route::get('status/memory', 'System\StatusController@memory')->name('system.status.memory');
            Route::get('status/cpu', 'System\StatusController@cpu')->name('system.status.cpu');
            Route::get('configurations/apiruc', 'System\ConfigurationController@apiruc');
            Route::get('configurations/apkurl', 'System\ConfigurationController@apkurl');
            Route::post('configurations/emails', 'System\ConfigurationController@emails');
            Route::post('configurations/emails/test', 'System\ConfigurationController@testEmail');
            Route::post('configurations/evolution-server', 'System\ConfigurationController@evolutionServer');
            Route::get('configurations/whatsapp-provider', 'System\ConfigurationController@whatsappProviderConfig');
            Route::post('configurations/whatsapp-provider', 'System\ConfigurationController@storeWhatsappProviderConfig');

            Route::get('waha-servers/records', 'System\WahaServerController@records');
            Route::post('waha-servers', 'System\WahaServerController@store');
            Route::delete('waha-servers/{wahaServer}', 'System\WahaServerController@destroy');
            Route::post('waha-servers/{wahaServer}/set-default', 'System\WahaServerController@setDefault');
            Route::post('configurations/google-maps', 'System\ConfigurationController@googleMaps');

            // Repositorio remoto (GitHub/GitLab) para el auto-update
            Route::get('configurations/git-repository', 'System\ConfigurationController@gitRepository');
            Route::post('configurations/git-repository', 'System\ConfigurationController@storeGitRepository');

            // Número de WhatsApp conectado al superadmin (envío de notificaciones)
            Route::post('configurations/whatsapp-notify/connect', 'System\WhatsAppNotifyController@connect');
            Route::get('configurations/whatsapp-notify/qr', 'System\WhatsAppNotifyController@qr');
            Route::get('configurations/whatsapp-notify/state', 'System\WhatsAppNotifyController@state');
            Route::post('configurations/whatsapp-notify/send', 'System\WhatsAppNotifyController@send');
            Route::post('configurations/whatsapp-notify/disconnect', 'System\WhatsAppNotifyController@disconnect');
            Route::post('configurations/whatsapp-notify/restart', 'System\WhatsAppNotifyController@restart');
            Route::post('configurations/whatsapp-notify/renew', 'System\WhatsAppNotifyController@renew');
            Route::post('configurations/whatsapp-notify/toggle-enabled', 'System\WhatsAppNotifyController@toggleEnabled');
            Route::post('configurations/whatsapp-notify/regenerate-token', 'System\WhatsAppNotifyController@regenerateToken');

            // Términos y Condiciones
            Route::get('configurations/terms', 'System\ConfigurationController@getTerms');
            Route::post('configurations/terms', 'System\ConfigurationController@storeTerms');

            Route::get('configurations/update-tenant-discount-type-base', 'System\ConfigurationController@updateTenantDiscountTypeBase');

            // Column visibility defaults
            Route::get('configurations/column-visibility', 'System\ColumnVisibilityController@index');
            Route::get('configurations/column-visibility/{module}', 'System\ColumnVisibilityController@show');
            Route::post('configurations/column-visibility/{module}', 'System\ColumnVisibilityController@store');

            // backup
            Route::get('backup', 'System\BackupController@index')->name('system.backup');
            Route::post('backup/db', 'System\BackupController@db')->name('system.backup.db');
            Route::post('backup/files', 'System\BackupController@files')->name('system.backup.files');
            Route::post('backup/upload', 'System\BackupController@upload')->name('system.backup.upload');

            Route::get('backup/last-backup', 'System\BackupController@mostRecent');
            Route::get('backup/download/{filename}', 'System\BackupController@download');

            // demo_environments
            Route::get('demo_environments/files', 'System\DemoEnvironmentController@getFiles')->name('system.demo.getfiles');
            Route::post('demo_environments/backup-create', 'System\DemoEnvironmentController@create')->name('system.demo.create');
            Route::post('demo_environments/backup-restore', 'System\DemoEnvironmentController@restore')->name('system.demo.restore');
            Route::post('demo_environments/enable-cron', 'System\DemoEnvironmentController@enableCron')->name('system.demo.cron');
            Route::get('demo_environments/client/{client_id}', 'System\DemoEnvironmentController@client');


        });
    });
}
