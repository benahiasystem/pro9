<?php

namespace App\Http\Middleware;

use App\Tenancy\Environment;
use Closure;
use Illuminate\Http\Request;

/** Algunas rutas antiguas de la web no declaran check.permission. */
final class LocalDashboardAccess
{
    public function handle(Request $request, Closure $next)
    {
        if (!config('tenancy.db.preallocated') || !app(Environment::class)->tenant()
            || SabPwaWeb::requested($request) || $request->is('sab-ui/*', 'login', 'logout', 'sab-pwa/*')) {
            return $next($request);
        }

        $user = auth('web')->user();
        if ($user?->type === 'seller') {
            $permissions = SabPwaAccess::permissions($user);
            if (!array_diff($permissions, ['dashboard'])) {
                abort_unless(in_array('dashboard', $permissions, true) && $request->isMethod('GET')
                    && $request->is('/', 'dashboard', 'keep-alive', 'notifications/header', 'api/user/menu-preferences',
                        'series/profile/dedicated-group', 'configurations/visual/get_menu', 'configurations/record',
                        'cash/opening_cash'), 403);

                $response = $next($request);
                if ($request->is('configurations/record') && $response instanceof \Illuminate\Http\JsonResponse) {
                    $response->setData(SabPwaWeb::withoutCredentials($response->getData(true)));
                }
                return $response;
            }
        }

        return $next($request);
    }
}
