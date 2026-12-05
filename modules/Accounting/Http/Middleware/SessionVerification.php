<?php

namespace Modules\Accounting\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Accounting\Domain\Permissions;
use Modules\Accounting\Services\SecurityService;
final class SessionVerification
{
    public function handle(Request $request, Closure $next): mixed
    {
        // Reading through the authenticated SAB web session does not require
        // a second login. Writes keep their existing verification requirements.
        if ((!$request->isMethodSafe() || !$request->attributes->get('accounting_web_session')) &&
            app(Permissions::class)->requiresMfa($request->user())) {
            app(SecurityService::class)->requireVerified($request, false);
        }
        return $next($request);
    }
}
