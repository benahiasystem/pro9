<?php
use App\Tenancy\Environment;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

// Marcadores efímeros de la etapa 4. Solo se carga desde los sondeos privados.
return function (string $key, bool $write, bool $http) {
    $site = app(Environment::class)->tenant();
    if (!$site || !in_array($site->uuid, ['sab19_a','sab19_b'], true)) {
        throw new RuntimeException('Empresa inesperada');
    }
    $db = DB::connection('tenant');
    $identity = $db->selectOne('select current_database() as db, current_user as actor');
    if ($identity->db !== $site->uuid || $identity->actor !== $site->uuid
        || !$db->table('companies')->where('id', 1)->exists()) {
        throw new RuntimeException('Identidad tenant incorrecta');
    }
    $disk = Storage::disk('tenant');
    $values = [Cache::get($key), $disk->exists($key) ? $disk->get($key) : null];
    if ($http) $values[] = session()->get($key);
    foreach ($values as $value) {
        if ($value !== ($write ? null : $site->uuid)) throw new RuntimeException('Marcador de otra empresa o perdido');
    }
    if ($write) {
        if (!Cache::put($key,$site->uuid,120) || !$disk->put($key,$site->uuid)) throw new RuntimeException('Escritura fallida');
        if ($http) session()->put($key,$site->uuid);
    } else {
        Cache::forget($key);
        $disk->delete($key);
        if ($http) session()->forget($key);
    }
    return $site->uuid;
};
