<?php

namespace Modules\Accounting\Support;

use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Models\OwnedModel;
use Illuminate\Support\Facades\DB;

/** Physical tenant boundary plus owned organization/company. API paths are never accepted. */
final class PrivateStorage
{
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
    public function archiveFile(OwnedModel $record, string $reference): ?string
    {
        $context = app(CompanyContext::class);
        if ($record->organization_id !== $context->organizationId() || $record->company_id !== $context->id()) { return null; }
        try {
            $current = $this->resolve($reference);
            $stored = $record->path;
            if ($stored === $reference) { return $current; }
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
}
