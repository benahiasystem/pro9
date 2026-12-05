<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{ImportJob, ReportArtifact, ReportJob};
use Modules\Accounting\Support\{ArchiveRecoveryReceipt, PrivateStorage, TenantDB as DB};

/** Installs authenticated legacy archive bytes without changing frozen database rows. */
final class ArchiveRecovery
{
    public function __construct(private ArchiveRecoveryReceipt $receipts, private PrivateStorage $storage)
    {
    }

    public function restore(string $envelope, string $archive): array
    {
        $receipt = $this->receipts->open($envelope);
        if ($receipt === null) { throw $this->invalid(); }
        $model = match ($receipt['kind'] ?? null) {
            'report' => ReportJob::class,
            'report-artifact' => ReportArtifact::class,
            'import' => ImportJob::class,
            default => throw $this->invalid(),
        };
        $record = $model::find($receipt['record_id']);
        $reference = $record ? $this->receipts->reference($record) : null;
        $database = DB::getDatabaseName();
        if (!$reference || !$this->receipts->authorizes($receipt, $record, $reference, $database)) {
            throw $this->invalid();
        }
        $directory = $this->storage->directory(dirname($reference));
        $target = $this->storage->resolve($reference);
        $proofPath = $this->storage->resolve($reference . '.recovery.json');
        $lock = @fopen($this->storage->resolve($reference . '.recovery.lock'), 'c');
        if (!$lock) { throw $this->unavailable(); }
        try {
            if (!flock($lock, LOCK_EX)) { throw $this->unavailable(); }
            if (file_exists($target) && !$this->matchesFile($target, $receipt)) { throw $this->conflict(); }
            if (file_exists($proofPath)) {
                $previous = $this->receipts->read($proofPath);
                if (!$previous || !$this->receipts->authorizes($previous, $record, $reference, $database) ||
                    $previous['bytes'] !== $receipt['bytes']) { throw $this->conflict(); }
            }
            $result = ['kind' => $receipt['kind'], 'record_id' => $record->id, 'file_sha256' => $receipt['file_sha256']];
            if (!file_exists($target)) { $this->copyArchive($archive, $directory, $target, $receipt); }
            if (!file_exists($proofPath)) { $this->saveReceipt($directory, $proofPath, $envelope); }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function matchesFile(string $path, array $receipt): bool
    {
        clearstatcache(true, $path);
        return is_file($path) && !is_link($path) && filesize($path) === $receipt['bytes'] &&
            hash_file('sha256', $path) === $receipt['file_sha256'];
    }

    private function copyArchive(string $archive, string $directory, string $target, array $receipt): void
    {
        if (!is_file($archive) || is_link($archive)) { throw $this->unavailable(); }
        $source = @fopen($archive, 'rb');
        if (!$source) { throw $this->unavailable(); }
        try {
            $this->publish($directory, $target, function ($stream, $path) use ($source, $receipt) {
                if (stream_copy_to_stream($source, $stream, $receipt['bytes'] + 1) !== $receipt['bytes'] ||
                    !fflush($stream) || !$this->matchesFile($path, $receipt)) {
                    throw new ApiProblem('ARCHIVE_RECOVERY_CONTENT', 'Los bytes del respaldo no coinciden con la evidencia firmada.', 409);
                }
            });
        } finally {
            fclose($source);
        }
    }

    private function saveReceipt(string $directory, string $target, string $receipt): void
    {
        $this->publish($directory, $target, function ($stream) use ($receipt) {
            if (fwrite($stream, $receipt) !== strlen($receipt)) { throw $this->unavailable(); }
        });
    }

    private function publish(string $directory, string $target, callable $write): void
    {
        $temporary = $directory . '/' . Str::uuid() . '.pending';
        $stream = @fopen($temporary, 'xb');
        if (!$stream) { throw $this->unavailable(); }
        try {
            try {
                if (!chmod($temporary, 0600)) { throw $this->unavailable(); }
                $write($stream, $temporary);
                if (!fflush($stream) || !fsync($stream)) { throw $this->unavailable(); }
            } finally {
                fclose($stream);
            }
            // Link is atomic and refuses to replace a file even if another
            // process has created the target outside this operation's lock.
            if (!chmod($temporary, 0400) || !@link($temporary, $target)) { throw $this->conflict(); }
        } finally {
            @unlink($temporary);
        }
    }

    private function invalid(): ApiProblem
    {
        return new ApiProblem('ARCHIVE_RECOVERY_UNVERIFIED', 'El comprobante no acredita el archivo histórico para esta instalación y empresa.', 409);
    }

    private function conflict(): ApiProblem
    {
        return new ApiProblem('ARCHIVE_RECOVERY_CONFLICT', 'La ubicación privada contiene evidencia diferente. Conserva los archivos para revisión.', 409);
    }

    private function unavailable(): ApiProblem
    {
        return new ApiProblem('ARCHIVE_RECOVERY_UNAVAILABLE', 'No se pudo abrir o conservar la evidencia del respaldo.', 409);
    }
}
