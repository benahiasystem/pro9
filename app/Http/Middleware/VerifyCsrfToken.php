<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken as Middleware;

class VerifyCsrfToken extends Middleware
{
    /**
     * Indicates whether the XSRF-TOKEN cookie should be set on the response.
     *
     * @var bool
     */
    protected $addHttpCookie = true;

    public function shouldAddXsrfTokenCookie()
    {
        // SAB PWA uses a separate web session and sends its CSRF token in memory.
        return !request()->is('sab-ui/*') && !SabPwaWeb::requested(request()) && parent::shouldAddXsrfTokenCookie();
    }

    /**
     * The URIs that should be excluded from CSRF verification.
     *
     * @var array
     */
    protected $except = [
        //
    ];
}
