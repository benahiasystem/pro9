<?php

namespace Modules\Accounting\Console;

use Illuminate\Console\Command;
use App\Tenancy\Models\Hostname;
use App\Tenancy\Environment;
use App\Models\Tenant\User;
use Modules\Accounting\Support\TenantDB as DB;
final class InstallAccounting extends Command
{
    protected $signature = 'accounting:install {--hostname= : Dominio exacto del tenant} {--owner-user= : ID del administrador de SAB} {--demo : Crear dos libros de datos ficticios} {--accountant : Asignar explícitamente el rol de contador al propietario}';
    protected $description = 'Instala las tablas del módulo contable dentro de un tenant de SAB.';
    public function handle(): int
    {
        if (!$this->option('hostname') || !ctype_digit((string) $this->option('owner-user'))) {
            $this->error('Indica --hostname y --owner-user.');
            return 1;
        }
        if ($this->option('demo') && (!app()->environment(['local', 'testing']) || !config('accounting.demo'))) {
            $this->error('Los datos ficticios requieren un entorno local o de pruebas con ACCOUNTING_DEMO_MODE.');
            return 1;
        }
        $host = Hostname::query()->with('website')->where('fqdn', $this->option('hostname'))->first();
        if (!$host?->website) {
            $this->error('El tenant no existe.');
            return 1;
        }
        $env = app(Environment::class);
        $env->hostname($host);
        $env->tenant($host->website);
        $owner = User::without('establishment')->find((int) $this->option('owner-user'));
        if (!$owner || $owner->type !== 'admin' || $owner->locked || !$owner->active) {
            $this->error('El propietario debe ser un administrador activo de SAB.');
            return 1;
        }
        $code = $this->call('migrate', ['--database' => 'tenant', '--path' => __DIR__ . '/../Database/Migrations', '--realpath' => true, '--force' => true]);
        if ($code !== 0) {
            return $code;
        }
        app(\Modules\Accounting\Services\AccountingInstallation::class)->prepare($owner, (bool) $this->option('demo'), (bool) $this->option('accountant'));
        if (app()->environment('testing') && config('accounting.isolated_tests')) {
            DB::table('configurations')->where('id', 1)->update(['benahiacontable_enabled' => true]);
        }
        $this->info('Módulo contable instalado en el tenant indicado. La PWA utiliza la API de SAB.');
        return 0;
    }
}
