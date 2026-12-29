<?php

namespace App\Database;

use App\Tenancy\Models\Website;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Accounting\Services\AttachmentStorage;
use Modules\Accounting\Models\{ImportJob, ReportArtifact, ReportJob};
use Modules\Accounting\Support\{ArchiveRecoveryReceipt, PrivateStorage};

// ########## INICIO CAMBIO POSTGRESQL 17
final class PostgresBackupManager
{
    public function configuration(string $database): array
    {
        PostgresBootstrap::identifier($database);
        if ($database === config('database.connections.system.database')) return config('database.connections.central_migrator');
        $website = Website::where('uuid', $database)->firstOrFail();
        return app(\App\Tenancy\Database\Connection::class)->generateConfigurationArray($website);
    }
    public function files(string $database): array
    {
        $result = [];
        $roots = ['tenant' => storage_path('app/tenancy/tenants/'.$database)];
        if ($database !== config('database.connections.system.database')) {
            $roots['accounting'] = PrivateStorage::tenantRoot($database);
        }
        // Uploads are shared physical folders in this version; include them once per package.
        $roots['uploads'] = storage_path('app/public/uploads');
        foreach ($roots as $label => $root) {
            if (!is_dir($root)) continue;
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($label === 'accounting' && $file->isLink()) {
                    throw new \LogicException('El respaldo contable no admite enlaces simbólicos.');
                }
                if (!$file->isFile() || $file->isLink()) continue;
                $relative = substr($file->getPathname(), strlen($root) + 1);
                $entry=$label==='uploads' ? 'shared/uploads/'.$relative : 'files/'.$database.'/'.$label.'/'.$relative;
                $result[$entry]=$file->getPathname();
            }
        }
        return $result;
    }
    private function legacyAccountingFiles(array $config, string $database): array
    {
        $db = app('db.factory')->make($config);
        $references = app(ArchiveRecoveryReceipt::class);
        $files = []; $digests = [];
        try {
            $schema = $db->getSchemaBuilder();
            if (!$schema->hasTable('accounting_companies')) { return [[], []]; }
            foreach ([ReportJob::class, ReportArtifact::class, ImportJob::class] as $model) {
                $prototype = new $model();
                $table = $prototype->getTable();
                if (!$schema->hasTable($table)) { continue; }
                $records = $db->table("$table as evidence")
                    ->join('accounting_companies as book', function ($join) {
                        $join->on('book.id', '=', 'evidence.company_id')
                            ->on('book.organization_id', '=', 'evidence.organization_id');
                    })
                    ->where('evidence.path', 'like', '/%')
                    ->select('evidence.*')->lazyById(100, 'evidence.id', 'id');
                foreach ($records as $row) {
                    $record = $prototype->newFromBuilder($row);
                    $reference = $references->reference($record);
                    $path = $reference === null ? null : PrivateStorage::legacyPath($record, $reference);
                    if ($path === null || !is_file($path)) { continue; }
                    $expected = $model === ImportJob::class ? $record->data_hash : $record->sha256;
                    $actual = hash_file('sha256', $path);
                    if (!is_string($expected) || !is_string($actual) || !hash_equals($expected, $actual)) {
                        throw new \LogicException('La huella de un soporte contable histórico no coincide.');
                    }
                    $entry = 'files/'.$database.'/accounting-legacy/'.$record->organization_id.'/'.$record->company_id.'/'.$reference;
                    $files[$entry] = $path;
                    $digests[$entry] = $expected;
                }
            }
            return [$files, $digests];
        } finally {
            $db->disconnect();
        }
    }

    /** The storage cut must contain each original and preview referenced by the ledger. */
    private function accountingAttachmentDigests(array $config, string $database, array $files): array
    {
        $db = app('db.factory')->make($config);
        $storage = app(AttachmentStorage::class);
        $digests = [];
        try {
            if (!$db->getSchemaBuilder()->hasTable('accounting_attachments')) {
                return [];
            }
            $rows = $db->table('accounting_attachments')
                ->select(['id', 'organization_id', 'company_id', 'path', 'sha256', 'preview_path', 'preview_sha256'])
                ->lazyById(100);
            foreach ($rows as $row) {
                if (!Str::isUuid($row->id) || !Str::isUuid($row->organization_id) || !Str::isUuid($row->company_id)) {
                    throw new \LogicException('El respaldo contable encontró una identidad inválida de soporte.');
                }
                $references = [
                    [$row->path, $storage->originalRelative($row->id), $row->sha256],
                ];
                if ($row->preview_path !== null || $row->preview_sha256 !== null) {
                    $references[] = [$row->preview_path, $storage->previewRelative($row->id), $row->preview_sha256];
                }
                foreach ($references as [$path, $expected, $hash]) {
                    $name = 'files/' . $database . '/accounting/' . $row->organization_id . '/' . $row->company_id . '/' . $expected;
                    if ($path !== $expected || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash) || !isset($files[$name])) {
                        throw new \LogicException('El corte integral no contiene un soporte contable registrado.');
                    }
                    $digests[$name] = $hash;
                }
            }
            return $digests;
        } finally {
            $db->disconnect();
        }
    }

    public function backup(array $databases, string $destination, bool $quiesced = false): array
    {
        if ($quiesced && !app()->isDownForMaintenance()) throw new \LogicException('El corte integral requiere mantenimiento y workers/scheduler detenidos.');
        $directory = sys_get_temp_dir().'/sab-pgdump-'.bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $serverVersion = null;
        $backup = new PostgresBackup(); $dumps = []; $files = []; $expectedDigests = [];
        try {
            foreach (array_unique($databases) as $database) {
                $config = $this->configuration($database);
                if ($quiesced) {
                    $pdo = new \PDO('pgsql:host='.$config['host'].';port='.$config['port'].';dbname='.$database, $config['username'], $config['password']);
                    $query = $pdo->query("SELECT count(*) FROM pg_stat_activity WHERE datname=current_database() AND pid<>pg_backend_pid() AND state IS DISTINCT FROM 'idle'");
                    if ($query->fetchColumn() > 0) throw new \LogicException('Existen operaciones activas durante el corte integral.');
                }
                $dumps[$database] = $directory.'/'.$database.'.dump';
                $version = $backup->dump($config, $dumps[$database]);
                if ($serverVersion !== null && $serverVersion !== $version) {
                    throw new \LogicException('Versiones diferentes en el mismo paquete.');
                }
                $serverVersion = $version;
                $tenantFiles = $this->files($database);
                $files += $tenantFiles;
                if ($quiesced && $database !== config('database.connections.system.database')) {
                    $expectedDigests += $this->accountingAttachmentDigests($config, $database, $tenantFiles);
                }
                if ($database !== config('database.connections.system.database')) {
                    [$legacy, $digests] = $this->legacyAccountingFiles($config, $database);
                    $files += $legacy;
                    $expectedDigests += $digests;
                }
            }
            if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0700, true);
            return $backup->pack($dumps, $files, $destination, [
                'server_version' => $serverVersion,
                'application_revision' => config('app.revision', 'unknown'),
                'global_coherent' => $quiesced,
                'consistency' => $quiesced ? 'quiesced' : 'per-database',
                'accounting_tenant_storage' => array_values(array_diff(array_keys($dumps), [config('database.connections.system.database')])),
            ], $expectedDigests);
        } finally {
            foreach ($dumps as $path) if (is_file($path)) unlink($path);
            rmdir($directory);
        }
    }
}
// ######### FIN CAMBIO POSTGRESQL 17
