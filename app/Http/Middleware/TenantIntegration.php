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
        if (!$user instanceof User || $user->type !== 'admin') {
            return response()->json(['success'=>false,'message'=>'Acceso denegado.'],403);
        }
        if (!$request->bearerToken()) {
            return response()->json(['success'=>false,'message'=>'Token requerido.'],401);
        }
        $request->headers->set('Accept', 'application/json');
        $request->validate(['page'=>'sometimes|integer|min:1|max:100000']);
        if (!$request->isMethod('GET') && !$request->isMethod('DELETE') && !$request->isJson()) {
            return response()->json(['success'=>false,'message'=>'Se requiere contenido JSON.'],415);
        }
        if ($request->is('api/v1/reports/*')) {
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
