<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;

class RequireTenantAccess
{
    // Each alternative names a module and, optionally, one level within it.
    public function handle(Request $request, Closure $next, string ...$permissions)
    {
        $user = $request->user();
        foreach ($permissions as $permission) {
            [$module, $level] = array_pad(explode('.', $permission, 2), 2, null);
            $moduleId = $user?->modules()->where('value', $module)->value('modules.id');
            if ($moduleId && ($level === null || $user->levels()
                ->where('module_id', $moduleId)->where('value', $level)->exists())) {
                return $next($request);
            }
        }

        throw new AuthorizationException();
    }
}
