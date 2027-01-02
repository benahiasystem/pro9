<?php

namespace App\Http\Middleware;

use App\Models\Tenant\User;
use Closure;
use Illuminate\Http\Request;

final class TenantIntegration
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();
        if (!$user instanceof User || !$user->isAdmin() || !$user->isActive() || $user->locked || !$user->establishment_id) {
            return response()->json(['success'=>false,'message'=>'Acceso denegado.'],403);
        }
        if (!$request->bearerToken()) {
            return response()->json(['success'=>false,'message'=>'Token requerido.'],401);
        }
        abort_unless(config('integration.enabled'), 403);
        $scopes = $request->attributes->get('integration.scopes');
        if ($scopes !== null) {
            $resource = explode('/',$request->route()->uri())[2];
            $scope = $resource.($request->isMethodSafe() ? ':read' : ':write');
            abort_unless(in_array($scope, $scopes, true), 403);
        }
        if ($request->is('api/v1/subscriptions*')) {
            abort_unless(config('integration.subscriptions'), 403);
        }
        if ($request->is('api/v1/download-tray*','api/v1/reports/*/export')) {
            abort_unless(config('integration.exports'), 403);
        }
        if ($request->is('api/v1/documents/*/fiscal/*','api/v1/documents/*/credit-note','api/v1/documents/*/debit-note','api/v1/documents/*/query-hka',
            'api/v1/documents/retentions', 'api/v1/notes/*') && !$request->isMethodSafe()) {
            abort_unless(config('integration.fiscal'), 403);
        }
        if ($request->is('api/v1/documents','api/v1/documents/*') && in_array($request->method(),['POST','PUT'],true)
            && ($request->is('api/v1/documents') || $request->isMethod('PUT'))) {
            abort_unless(config('integration.fiscal'),403);
        }
        $request->validate(['page'=>'sometimes|integer|min:1|max:100000']);
        if (!$request->isMethod('GET') && !$request->isMethod('DELETE') && !$request->isJson()) {
            return response()->json(['success'=>false,'message'=>'Se requiere contenido JSON.'],415);
        }
        if ($request->is('api/v1/reports/*') && !$request->is('api/v1/reports/*/export')) {
            $request->validate([
                'date_start'=>'required|date_format:Y-m-d',
                'date_end'=>'required|date_format:Y-m-d|after_or_equal:date_start',
            ]);
            if ($request->date('date_start')->diffInDays($request->date('date_end')) > 31) {
                return response()->json(['success'=>false,'message'=>'El intervalo máximo es de 31 días.'],422);
            }
        }
        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
