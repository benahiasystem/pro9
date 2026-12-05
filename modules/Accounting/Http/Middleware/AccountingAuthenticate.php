<?php

namespace Modules\Accounting\Http\Middleware;

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EncryptCookies;
use Illuminate\Session\Middleware\StartSession;
use App\Http\Middleware\VerifyCsrfToken;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Facades\Auth;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Services\TenantAccountingAccess;

final class AccountingAuthenticate
{
    public function handle(Request $request, Closure $next): mixed
    {
        $authenticated = function (Request $request) use ($next) {
            $access = app(TenantAccountingAccess::class);
            if (!$access->enabled()) {
                throw new ApiProblem('ACCOUNTING_DISABLED', 'BenahiaContable no está habilitado para esta empresa.', 403);
            }
            if (!$access->canOpen($request->user())) {
                throw new ApiProblem('ACCOUNTING_ACCESS_DENIED', 'El administrador de la empresa puede asignar acceso a BenahiaContable.', 403);
            }

            return $next($request);
        };

        if ($request->header('X-Accounting-Session') !== 'sab') {
            return app(Authenticate::class)->handle($request, $authenticated, 'api');
        }

        if ($request->bearerToken()) {
            throw new AuthenticationException();
        }

        return app(Pipeline::class)->send($request)
            ->through([EncryptCookies::class, StartSession::class, VerifyCsrfToken::class])
            ->then(function (Request $request) use ($authenticated) {
                $guard = Auth::guard('web');
                if (!$request->session()->has($guard->getName()) || !$guard->check()) {
                    throw new AuthenticationException();
                }

                Auth::shouldUse('web');
                $request->attributes->set('accounting_web_session', true);

                return $authenticated($request);
            });
    }
}
