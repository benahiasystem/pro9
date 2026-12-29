<?php
use App\Tenancy\Environment;
use App\Tenancy\TenantJobContext;
use App\Tenancy\Repositories\WebsiteRepository;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$env = app(Environment::class);
$probe = require __DIR__.'/scope.php';
$key = 'audit'.bin2hex(random_bytes(12));
$sites = [];
foreach (['sab19_a','sab19_b'] as $uuid) {
    $site = app(WebsiteRepository::class)->findByUuid($uuid);
    $sites[] = $site;
    $cfg = app(App\Tenancy\Database\Connection::class)->generateConfigurationArray($site);
    $credentials[$uuid] = [$uuid,$cfg['password']];
}
$credentials['sab19_central'] = [getenv('DB_USERNAME'),getenv('DB_PASSWORD')];
foreach ($credentials as $own => [$role,$pass]) {
    foreach (array_keys($credentials) as $db) {
        try {
            $pdo = new PDO("pgsql:host=postgres;port=5432;dbname=$db",$role,$pass);
            if ($own !== $db) throw new RuntimeException('Acceso cruzado');
            if ($pdo->query('SELECT current_user')->fetchColumn() !== $role) throw new RuntimeException('Identidad incorrecta');
        } catch (PDOException $e) {
            if ($own === $db || !str_contains($e->getMessage(),'permission denied for database')) {
                throw new RuntimeException('Error de conexión inesperado');
            }
        }
    }
}
echo "CONNECT 3 permitidos y 6 denegados\n";
final class IsolationJob implements Illuminate\Contracts\Queue\ShouldQueue
{
    public function __construct(public int $website_id, public string $key, public bool $write, public string $expected) {}

    public function handle(): void
    {
        $probe = require __DIR__.'/scope.php';
        if ($probe($this->key, $this->write, false) !== $this->expected) {
            throw new RuntimeException('Contexto de trabajo incorrecto');
        }
        echo $this->expected." worker OK\n";
    }
}
foreach ([0,1,0,1] as $index=>$i) {
    $job = new IsolationJob($sites[$i]->id,$key,$index<2,$sites[$i]->uuid);
    app('queue')->connection('sync')->push($job);
    if ($env->tenant() || config('database.connections.tenant') || config('filesystems.disks.tenant')) throw new RuntimeException('Contexto residual');
}
$env->run($sites[0],function () use ($env,$sites) {
    $invalid = clone $sites[1];
    $invalid->uuid = 'invalid!';
    try {
        $env->run($invalid,fn()=>DB::connection('tenant')->getPdo());
        throw new RuntimeException('Activación inesperada');
    } catch (LogicException $error) {
        if (!str_contains($error->getMessage(),'identificador PostgreSQL')) throw $error;
    }
    if ($env->tenant()?->uuid !== 'sab19_a' || DB::connection('tenant')->getDatabaseName() !== 'sab19_a') throw new RuntimeException('Fallo al restaurar A');
});
echo "Activación fallida y restauración OK\n";
