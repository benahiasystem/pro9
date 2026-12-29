<?php

namespace App\Http\Middleware;

use App\Console\Commands\StatusServerCommand;
use App\Models\Tenant\{Configuration, Task};
use App\Tenancy\Environment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SabPwaTasks
{
    public static function schedule(Request $request, callable $next)
    {
        $tenant = app(Environment::class)->tenant();
        abort_unless($tenant && $tenant->uuid, 403);
        abort_if($request->query->count() || $request->allFiles(), 422);
        if ($request->isMethod('POST')) {
            abort_unless($request->isJson() && !array_diff(array_keys($request->all()), ['class', 'execution_time']), 422);
            abort_unless($request->input('class') === StatusServerCommand::class, 403);
            $request->validate(['execution_time' => 'required|date_format:H:i:00']);
        } else {
            abort_unless(preg_match('/^[1-9][0-9]{0,17}$/D', $request->route('task')), 404);
        }
        // Los eventos de Task escriben la agenda central al crear o eliminar el registro de la empresa.
        return DB::connection('system')->transaction(function () use ($tenant, $request, $next) {
            return (new Task())->getConnection()->transaction(function () use ($tenant, $request, $next) {
                Configuration::lockForUpdate()->firstOrFail();
                if ($request->isMethod('POST')) {
                    abort_if(Task::where('class', StatusServerCommand::class)->exists(), 409);
                } else {
                    $task = Task::where('class', StatusServerCommand::class)->lockForUpdate()->findOrFail($request->route('task'));
                    $mirror = DB::connection('system')->table('tenant_tasks')->where('uuid', $task->uuid)->lockForUpdate()->get();
                    abort_unless($mirror->count() === 1 && $mirror[0]->uuid_tenant === $tenant->uuid
                        && $mirror[0]->class === $task->class, 403);
                }
                $response = $next($request);
                abort_unless($response->isSuccessful() && $response->getData(true)['success'] === true, 409);
                return $response;
            });
        });
    }
}
