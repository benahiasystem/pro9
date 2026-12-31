<?php

namespace App\Http\Middleware;

use App\Models\Tenant\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// Run before TokenGuard even when the API group contains prioritized middleware.
final class IntegrationBearer implements \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');
        abort_if($request->hasAny(['api_token','access_token','token_hash']),401);
        $token = $request->bearerToken();
        // Reject ambiguous credentials. TokenGuard otherwise prefers a query parameter.
        if (!$token || $request->has('api_token') || $request->getUser() !== null) {
            return response()->json(['success'=>false, 'code'=>'UNAUTHENTICATED', 'message'=>'Bearer requerido.'], 401);
        }
        if (!str_starts_with($token, 'sab_v1_')) {
            abort_unless(config('integration.user_tokens'), 401);
            return $next($request);
        }
        $key = DB::connection('tenant')->table('integration_keys')
            ->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')
            ->where('expires_at', '>', now())->first();
        abort_unless($key, 401);
        $actor = User::whereKey($key->user_id)->where('establishment_id', $key->establishment_id)
            ->where('active', true)->where('locked', false)->first();
        abort_unless($actor, 401);
        Auth::guard('api')->setUser($actor);
        $request->attributes->set('integration.key', $key->id);
        $request->attributes->set('integration.scopes', json_decode($key->scopes, true, 16, JSON_THROW_ON_ERROR));
        return $next($request);
    }
}
