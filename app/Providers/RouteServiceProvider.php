<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * This namespace is applied to your controller routes.
     *
     * In addition, it is set as the URL generator's root namespace.
     *
     * @var string
     */
    protected $namespace = 'App\Http\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        //

        parent::boot();
    }

    /**
     * Define the routes for the application.
     *
     * @return void
     */
    public function map()
    {
        $this->mapApiRoutes();

        $this->mapWebRoutes();

        //
    }

    /**
     * Define the "web" routes for the application.
     *
     * These routes all receive session state, CSRF protection, etc.
     *
     * @return void
     */
    protected function mapWebRoutes()
    {
        // ########## INICIO CAMBIO SIN XML CDR SUNAT
        // Hyn identifica el tenant al terminar el arranque de la aplicación.
        // Cargar antes este archivo omite todas las rutas comerciales del tenant.
        $this->app->booted(function () {
            $hostname = app(\App\Tenancy\Contracts\CurrentHostname::class);
            if ($hostname) {
                Route::domain($hostname->fqdn)->prefix('sab-ui')
                    ->middleware([\App\Http\Middleware\SabPwaOrigin::class, 'web'])
                    ->group(base_path('routes/sab_pwa.php'));
            }

            Route::middleware('web')
                 ->namespace($this->namespace)
                 ->group(base_path('routes/web.php'));
        });
        // ######### FIN CAMBIO SIN XML CDR SUNAT
    }

    /**
     * Define the "api" routes for the application.
     *
     * These routes are typically stateless.
     *
     * @return void
     */
    protected function mapApiRoutes()
    {
        // ########## INICIO CAMBIO SIN XML CDR SUNAT
        // Las rutas API tenant necesitan la misma identificación previa del hostname.
        $this->app->booted(function () {
            Route::prefix('api')
                 ->middleware('api')
                 ->namespace($this->namespace)
                 ->group(base_path('routes/api.php'));
        });
        // ######### FIN CAMBIO SIN XML CDR SUNAT
    }
}
