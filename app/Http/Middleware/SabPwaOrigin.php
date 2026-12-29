<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Configuration;
use App\Tenancy\Contracts\CurrentHostname;
use Closure;
use Illuminate\Http\Request;

final class SabPwaOrigin
{
    public static function company(string $host): ?string
    {
        if (config('tenant.app_url_base') === 'sab19.localhost'
            && parse_url(config('app.url'), PHP_URL_HOST) === 'sab19.localhost'
            && preg_match('/^([ab])\.sab19\.localhost$/D', $host, $local)) {
            return $local[1];
        }

        if (!preg_match('/^([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)\.(benahia\.com|localhost)$/D', $host, $match)) {
            return null;
        }

        if ($match[2] === 'localhost' && (config('tenant.app_url_base') !== 'localhost'
            || parse_url(config('app.url'), PHP_URL_HOST) !== 'localhost')) {
            return null;
        }

        return in_array($match[1], ['www', 'admin', 'api', 'mail'], true) ? null : $match[1];
    }

    public function handle(Request $request, Closure $next)
    {
        $host = $request->getHost();
        $hostname = app(CurrentHostname::class);
        // Chrome treats loopback subdomains as trustworthy. Keep the isolated Secure cookie.
        $local = str_ends_with($host, '.localhost') && $request->getPort() === (parse_url(config('app.url'), PHP_URL_PORT) ?? 80);
        abort_unless(($request->isSecure() || $local) && $hostname?->fqdn === $host && $hostname->website?->uuid
            && self::company($host) && $host !== config('tenant.app_url_base'), 404);
        abort_unless($request->header('X-SAB-PWA') === '1'
            && $request->header('Origin', $request->getSchemeAndHttpHost()) === $request->getSchemeAndHttpHost(), 403);

        // Private grants belong on the server, even if Laravel supports cookie sessions.
        abort_if(config('session.driver') === 'cookie', 503);

        // Run before StartSession. Never adopt a session from the web UI or a sibling host.
        $name = '__Host-sab-pwa-'.hash('sha256', $host.'|'.$hostname->website->uuid);
        config(['session.cookie' => $name, 'session.domain' => null, 'session.path' => '/',
            'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'strict',
            'session.expire_on_close' => true]);
        app('session.store')->setName($name);

        // A remembered web account must neither authenticate nor be forgotten by the PWA.
        foreach (['web', 'admin'] as $guard) {
            $request->cookies->remove(auth($guard)->getRecallerName());
        }

        $response = $next($request);
        // Some legacy routes reject locked accounts before the screen guard. Keep a genuine
        // permission denial distinct from loss of access to the entire workspace.
        if ($response->isForbidden() && $request->hasHeader('X-SAB-Grant') && $request->hasSession()
            && $request->session()->has('sab_pwa_grant')) {
            $user = $request->user('web');
            if (!$user || !SabPwaAccess::available($user, Configuration::firstOrFail())
                || !SabPwaPages::allowed($user, SabPwaAccess::permissions($user))) {
                $response->setStatusCode(401);
            }
        }
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
