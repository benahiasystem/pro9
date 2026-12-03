<?php

namespace Modules\Ecommerce\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Ecommerce\Services\StorefrontAvailability;

class CheckPermission
{
    public function __construct(private StorefrontAvailability $availability)
    {
    }

    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        abort_unless($this->availability->isEnabled(), 404);

        return $next($request);
    }
}
