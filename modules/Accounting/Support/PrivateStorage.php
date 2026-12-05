<?php
// ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
namespace Modules\Accounting\Support;

use App\Services\Storage\{TenantDisk,TenantStorage};
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Models\OwnedModel;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class PrivateStorage
{
    private ?string $temporary = null;

    public static function usesRemoteStorage(): bool
    {
        return config('app.env') === 'production' || !in_array(config('tenant_storage.disk'), [null, 'tenant-storage-local'], true);
    }

    private static function base(): string
    {
        return rtrim(config('accounting.private_storage') ?? storage_path('app/accounting/private'), '/\\');
    }

    private static function checkedPath(string $base, string $relative): string
    {
        if (!preg_match('/^[a-zA-Z0-9_.\/-]+$/D', $relative) || str_contains($relative, '..')) {
            throw new \LogicException('Referencia de archivo inválida.');
        }
        if (is_link($base)) {
            throw new \UnexpectedValueException('La raíz de almacenamiento no admite enlaces.');
        }
        $parts = explode('/', $relative);
        foreach ($parts as $part) {
            if ($part === '' || $part === '.') { throw new \LogicException('Referencia de archivo inválida.'); }
            $base .= '/' . $part;
            if (is_link($base)) { throw new \UnexpectedValueException('El almacenamiento privado no admite enlaces.'); }
        }
        return $base;
    }

    public static function tenantRoot(string $database): string
    {
        if ($database === '') { throw new \LogicException('Falta la base del tenant de almacenamiento.'); }
        $key = hash('sha256', 'accounting-storage-v1:' . $database);
        return self::checkedPath(self::base(), 'tenants/' . $key);
    }

    public function root(): string
    {
        $connection = DB::connection('tenant');
        $database = $connection->getDatabaseName();
        $selected = $connection->selectOne('SELECT current_database() AS name')->name;
        if (!$database || $database !== $selected) { throw new \LogicException('La conexión no acredita el tenant de almacenamiento.'); }
        $context = app(CompanyContext::class);
        if (!\Illuminate\Support\Str::isUuid($context->organizationId()) || !\Illuminate\Support\Str::isUuid($context->id())) { throw new \LogicException('La empresa no acredita un identificador de almacenamiento válido.'); }
        return self::checkedPath(self::tenantRoot($database), $context->organizationId() . '/' . $context->id());
    }

    public function directory(string $relative): string
    {
        if (!preg_match('/^[a-zA-Z0-9_\/-]+$/D', $relative) || str_contains($relative, '..') || str_starts_with($relative, '/')) { throw new \LogicException('Directorio privado inválido.'); }
        $path = $this->resolve($relative);
        if (!is_dir($path) && !@mkdir($path, 0700, true) && !is_dir($path)) { throw new \RuntimeException('No se pudo preparar el directorio privado.'); }
        if (is_link($path)) { throw new \RuntimeException('El directorio privado no admite enlaces.'); }
        return $path;
    }

    public function resolve(string $relative): string
    {
        return self::checkedPath($this->root(), $relative);
    }

    public static function legacyPath(OwnedModel $record, string $reference): ?string
    {
        if (!\Illuminate\Support\Str::isUuid($record->organization_id ?? '') ||
            !\Illuminate\Support\Str::isUuid($record->company_id ?? '')) {
            return null;
        }
        [$category, $name] = explode('/', $reference, 2);
        $relative = $category.'/'.$record->organization_id.'/'.$record->company_id.'/'.$name;
        return $record->path === self::base().'/'.$relative ? self::checkedPath(self::base(), $relative) : null;
    }

    /** The expected reference comes from an owned record ID and its file type. */
    public function archiveFile(OwnedModel $record, string $reference, int $maxBytes = 104857600): ?string
    {
        $context = app(CompanyContext::class);
        if ($record->organization_id !== $context->organizationId() || $record->company_id !== $context->id()) { return null; }
        try {
            $stored = $record->path;
            if ($stored === $reference && self::usesRemoteStorage()) {
                return $this->materialize($reference, $maxBytes);
            }
            $current = $this->resolve($reference);
            if ($stored === $reference) return $current;
            if (config('accounting.archive_recovery.public_key') !== null || config('accounting.archive_recovery.destination') !== null) {
                if (!is_file($current)) { return null; }
                $verifier = app(ArchiveRecoveryReceipt::class);
                $receipt = $verifier->read($this->resolve($reference . '.recovery.json'));
                return $receipt && filesize($current) === $receipt['bytes'] &&
                    $verifier->authorizes($receipt, $record, $reference, DB::connection('tenant')->getDatabaseName()) ? $current : null;
            }
            return self::legacyPath($record, $reference);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }
    public function key(string $relative): string
    {
        $connection = DB::connection('tenant');
        $database = $connection->getDatabaseName();
        $selected = $connection->selectOne('SELECT current_database() AS name')->name;
        if (!$database || $database !== $selected) { throw new \LogicException('La conexión no acredita el tenant de almacenamiento.'); }
        $context = app(CompanyContext::class);
        if (!Str::isUuid($context->organizationId()) || !Str::isUuid($context->id())) {
            throw new LogicException('La empresa no acredita un identificador de almacenamiento válido.');
        }
        return 'accounting/'.$context->organizationId().'/'.$context->id().'/'.TenantDisk::relative($relative);
    }

    public function put(string $relative, string $bytes): void
    {
        $stream = fopen('php://temp', 'w+b');
        if (!$stream) throw new RuntimeException('No se pudo preparar el archivo contable.');
        try {
            if (fwrite($stream, $bytes) !== strlen($bytes)) throw new RuntimeException('No se pudo preparar el archivo contable.');
            rewind($stream);
            $this->write($relative, $stream);
        } finally {
            fclose($stream);
        }
    }

    public function putFile(string $relative, string $local): void
    {
        $stream = fopen($local, 'rb');
        if (!$stream) throw new RuntimeException('No se pudo abrir el archivo contable.');
        try {
            $this->write($relative, $stream);
        } finally {
            fclose($stream);
        }
    }

    public function exists(string $relative): bool
    {
        return self::usesRemoteStorage()
            ? app(TenantStorage::class)->disk()->exists($this->key($relative))
            : is_file($this->resolve($relative));
    }

    private function write(string $relative, $stream): void
    {
        if (self::usesRemoteStorage()) {
            app(TenantStorage::class)->disk()->put($this->key($relative), $stream);
            return;
        }
        $directory = $this->directory(dirname($relative));
        $path = tempnam($directory, '.pending-');
        if ($path === false) throw new RuntimeException('No se pudo preparar el archivo contable.');
        try {
            $output = fopen($path, 'wb');
            if (!$output) throw new RuntimeException('No se pudo preparar el archivo contable.');
            try {
                $size = stream_copy_to_stream($stream, $output);
                if ($size === false || $size !== fstat($stream)['size']) throw new RuntimeException('No se pudo conservar el archivo completo.');
            } finally {
                fclose($output);
            }
            chmod($path, 0400);
            if (!link($path, $this->resolve($relative))) throw new RuntimeException('No se pudo publicar el archivo contable.');
        } finally {
            unlink($path);
        }
    }

    public function materializeArchive(OwnedModel $record, string $reference, int $maxBytes): ?string
    {
        $path = $this->archiveFile($record, $reference, $maxBytes);
        if ($path === null || !is_file($path) || !is_readable($path)) return null;
        if ($this->temporary !== null && str_starts_with($path, $this->temporary.'/')) return $path;
        $input = fopen($path, 'rb');
        return $input ? $this->copyToWorkspace($input, $maxBytes) : null;
    }

    public function workspace(): string
    {
        if ($this->temporary === null) {
            $path = sys_get_temp_dir().'/sab-accounting-'.bin2hex(random_bytes(12));
            if (!mkdir($path, 0700)) throw new RuntimeException('No se pudo preparar el directorio privado de trabajo.');
            $this->temporary = $path;
        }
        return $this->temporary;
    }

    /** Copies a bounded immutable object for a consumer which requires a filesystem path. */
    public function materialize(string $relative, int $maxBytes): ?string
    {
        if (!self::usesRemoteStorage()) return $this->materializeLocal($relative, $maxBytes);
        $disk = app(TenantStorage::class)->disk();
        $key = $this->key($relative);
        try {
            $input = $disk->readStream($key);
        } catch (NotFoundHttpException $missing) {
            return $this->materializeLocal($relative, $maxBytes);
        }
        return $this->copyToWorkspace($input, $maxBytes);
    }

    private function materializeLocal(string $relative, int $maxBytes): ?string
    {
        $path = $this->resolve($relative);
        if (!is_file($path) || !is_readable($path)) return null;
        $input = fopen($path, 'rb');
        return $input ? $this->copyToWorkspace($input, $maxBytes) : null;
    }

    private function copyToWorkspace($input, int $maxBytes): ?string
    {
        $path = $this->workspace().'/'.Str::uuid();
        $output = null;
        $valid = false;
        try {
            $output = fopen($path, 'xb');
            if (!is_resource($input) || !$output) throw new RuntimeException('No se pudo leer el archivo contable.');
            chmod($path, 0600);
            $bytes = stream_copy_to_stream($input, $output, $maxBytes + 1);
            if ($bytes === false || $bytes > $maxBytes) return null;
            $valid = true;
            return $path;
        } finally {
            if (is_resource($input)) fclose($input);
            if (is_resource($output)) fclose($output);
            if (!$valid && is_file($path)) unlink($path);
        }
    }

    public function cleanup(): void
    {
        if ($this->temporary === null) return;
        foreach (glob($this->temporary.'/*') as $file) {
            if (is_file($file)) unlink($file);
        }
        rmdir($this->temporary);
        $this->temporary = null;
    }
}
// ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
