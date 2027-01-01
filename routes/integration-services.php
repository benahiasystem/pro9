<?php

use App\Http\Controllers\Tenant\Api\V1\ReportQueueController;
use App\Http\Controllers\Tenant\Api\V1\SubscriptionController;
use App\Http\Middleware\TenantMutation;
use App\Services\Integration\ReportSource;
use Illuminate\Support\Facades\Route;

foreach (ReportSource::REPORTS as $report=>$permission) {
    $access = ['tenant.access:reports', 'tenant.access:'.$permission];
    if ($report === 'general-items') $access[] = 'tenant.access:documents.list_document';
    $route = Route::post('reports/'.$report.'/export', [ReportQueueController::class, 'create'])
        ->middleware([...$access, TenantMutation::class]);
    $route->setAction($route->getAction() + ['report'=>$report]);
}
Route::prefix('download-tray')->middleware('tenant.access:reports')->group(function () {
    Route::get('/', [ReportQueueController::class, 'index']);
    Route::get('{uuid}', [ReportQueueController::class, 'record'])->whereUuid('uuid');
    Route::get('{uuid}/download', [ReportQueueController::class, 'download'])->whereUuid('uuid');
});

Route::prefix('subscriptions')->middleware(['tenant.access:full_suscription_app','check.email.verified'])
    ->where(['id'=>'[1-9][0-9]{0,17}'])->group(function () {
        $write = TenantMutation::class;
        Route::middleware('tenant.access:suscription_app.suscription_app_plans')->group(function () use ($write) {
            Route::put('plans/{id}', [\Modules\FullSuscription\Http\Controllers\PlansFullSuscriptionController::class,'store'])
                ->middleware([$write,\App\Http\Middleware\SubscriptionInput::class]);
            Route::patch('plans/{id}/status', [SubscriptionController::class,'planStatus'])->middleware($write);
            Route::delete('plans/{id}', [SubscriptionController::class,'removePlan'])->middleware($write);
        });
        Route::middleware('tenant.access:suscription_app.suscription_app_payments')->group(function () use ($write) {
            Route::post('/', [\Modules\FullSuscription\Http\Controllers\PaymentsFullSuscriptionController::class,'store'])
                ->middleware([$write,\App\Http\Middleware\SubscriptionInput::class]);
            Route::post('subscribers', [\Modules\FullSuscription\Http\Controllers\PaymentsFullSuscriptionController::class,'store'])
                ->middleware([$write,\App\Http\Middleware\SubscriptionInput::class]);
            Route::put('subscribers/{id}', [\Modules\FullSuscription\Http\Controllers\PaymentsFullSuscriptionController::class,'store'])
                ->middleware([$write,\App\Http\Middleware\SubscriptionInput::class]);
            Route::patch('subscribers/{id}/status', [SubscriptionController::class,'state'])->middleware($write);
            Route::patch('{id}/status', [SubscriptionController::class,'state'])->middleware($write);
            Route::delete('{id}', [SubscriptionController::class,'state'])->middleware($write);
            Route::get('receipts/statistics',[SubscriptionController::class,'statistics']);
            Route::post('receipts/{id}/generate-document',[SubscriptionController::class,'receipt'])->middleware($write);
            Route::post('orders/{id}/generate-document',[SubscriptionController::class,'receipt'])->middleware($write);
        });
        Route::middleware('tenant.access:suscription_app.suscription_app_pending_payments')->group(function () use ($write) {
            Route::post('orders/{id}/pay', [SubscriptionController::class,'settle'])->middleware($write);
            Route::post('orders/{id}/reject', [SubscriptionController::class,'settle'])->middleware($write);
            Route::post('orders/notify',[SubscriptionController::class,'notify'])->middleware($write);
            Route::post('orders/{id}/notify', [SubscriptionController::class,'notify'])->middleware($write);
        });
    });
