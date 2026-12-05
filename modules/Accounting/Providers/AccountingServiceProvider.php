<?php

namespace Modules\Accounting\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\{Route, RateLimiter};
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Modules\Accounting\Domain\CompanyContext;
final class AccountingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../Config/config.php', 'accounting');
        $this->app->scoped(CompanyContext::class, fn() => new CompanyContext());
        // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        $this->app->scoped(\Modules\Accounting\Support\PrivateStorage::class);
        $this->app->terminating(fn()=>app(\Modules\Accounting\Support\PrivateStorage::class)->cleanup());
        // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        $this->app->singleton('accounting.errors', \Modules\Accounting\Http\Middleware\ApiErrors::class);
        $this->app->singleton(\Modules\Accounting\Services\ReconciliationScheduleRegistration::class);
        $this->app->singleton(\Modules\Accounting\Services\NativeChangeScheduleRegistration::class);
    }
    public function boot(): void
    {
        $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        $kernel->prependToMiddlewarePriority(\Modules\Accounting\Http\Middleware\TenantRequired::class);
        $kernel->prependToMiddlewarePriority(\Modules\Accounting\Http\Middleware\ApiErrors::class);
        $this->app->booted(function () {
            Route::prefix('api/accounting/v1')->middleware(['api', \Modules\Accounting\Http\Middleware\ApiErrors::class, \Modules\Accounting\Http\Middleware\TenantRequired::class, \Modules\Accounting\Http\Middleware\AccountingAuthenticate::class, 'locked.tenant', \Modules\Accounting\Http\Middleware\ActiveUser::class])->group(__DIR__ . '/../Routes/api.php');
            Route::get('contabilidad/{path?}', \Modules\Accounting\Http\Controllers\FrontendController::class)->where('path', '.*')->middleware(\Modules\Accounting\Http\Middleware\TenantRequired::class);
        });
        RateLimiter::for('accounting-mfa', fn(Request $r) => Limit::perMinute(5)->by((string) $r->user()?->id . '|' . $r->ip()));
        if ($this->app->runningInConsole()) {
            $this->commands([
                \Modules\Accounting\Console\InstallAccounting::class,
                \Modules\Accounting\Console\InitializeWorkspaceSigning::class,
                \Modules\Accounting\Console\VerifyPwaBuild::class,
                \Modules\Accounting\Console\RunReconciliationSchedules::class,
                \Modules\Accounting\Console\NativeChangeStreamCommand::class,
                \Modules\Accounting\Console\RestoreArchive::class,
                \Modules\Accounting\Console\VerifyRecovery::class,
            ]);
            $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, fn($schedule) => $this->app->make(\Modules\Accounting\Services\ReconciliationScheduleRegistration::class)->register($schedule));
            $this->callAfterResolving(\Illuminate\Console\Scheduling\Schedule::class, fn($schedule) => $this->app->make(\Modules\Accounting\Services\NativeChangeScheduleRegistration::class)->register($schedule));
        }
    }
}
