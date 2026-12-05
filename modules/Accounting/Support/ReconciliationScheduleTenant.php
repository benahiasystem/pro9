<?php

namespace Modules\Accounting\Support;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Domain\ApiProblem;

final class ReconciliationScheduleTenant
{
    /**
     * Fail before book access on a stale tenant binding/connection.
     * HTTP must never repair a connection after a user was authenticated.
     * Console may reopen the verified connection before any actor/table reads.
     */
    public static function assertNative(bool $reconnect = false): void
    {
        try {
            $env = app(\App\Tenancy\Environment::class); $website = $env->tenant();
            $manager = app(\App\Tenancy\Database\Connection::class);
            $config = $manager->configuration();
            if (!$website?->id || !is_string($website->uuid) || $website->uuid === '' || $manager->tenantName() !== 'tenant' || config('tenancy.db.tenant-division-mode') !== 'database' || ($config['driver'] ?? null) !== 'pgsql' || ($config['uuid'] ?? null) !== $website->uuid || !is_string($config['database'] ?? null) || $config['database'] === '') { throw new \RuntimeException(); }
            $connection = DB::connection('tenant');
            if ($connection->getConfig('uuid') !== $website->uuid || $connection->getDatabaseName() !== $config['database']) { throw new \RuntimeException(); }
            foreach (['driver', 'host', 'port', 'database', 'prefix'] as $key) {
                if ($connection->getConfig($key) !== ($config[$key] ?? null)) { throw new \RuntimeException(); }
            }
            if ($reconnect) {
                if ($connection->transactionLevel() !== 0) { throw new \RuntimeException(); }
                DB::purge('tenant'); $connection = DB::connection('tenant');
                if ($connection->getConfig('uuid') !== $website->uuid || $connection->getDatabaseName() !== $config['database']) { throw new \RuntimeException(); }
            }
            $actual = $connection->selectOne('SELECT current_database() AS selected_database', [], false);
            if (($actual->selected_database ?? null) !== $config['database']) { throw new \RuntimeException(); }
        } catch (\Throwable) {
            throw new ApiProblem('RECONCILIATION_SCHEDULE_TENANT', 'El tenant y la conexión seleccionada no coinciden. No se consultó ni procesó otro libro.', 409);
        }
    }

    /**
     * Bind to the selected logical connection, without serializing credentials.
     * This cannot detect a restore/DNS change at the same endpoint and database.
     * The integral restore workflow still needs an operational epoch/review.
     */
    public static function identity(): string
    {
        $connection = DB::connection('tenant');
        if ($connection->getDriverName() !== 'pgsql' || !$connection->getDatabaseName() || !$connection->getConfig('host')) { throw new ApiProblem('RECONCILIATION_SCHEDULE_TENANT', 'La conexión del tenant no está disponible para la programación.', 409); }
        return ReconciliationHash::content(['format' => 'accounting.reconciliation-schedule-tenant.v1', 'driver' => $connection->getDriverName(), 'host' => $connection->getConfig('host'), 'port' => (string) ($connection->getConfig('port') ?? '5432'), 'database' => $connection->getDatabaseName(), 'prefix' => (string) ($connection->getTablePrefix() ?? '')]);
    }
}
