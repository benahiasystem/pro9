<?php

namespace Modules\Accounting\Support;

use Illuminate\Support\Str;
use Modules\Accounting\Models\{ImportJob, OwnedModel, ReportArtifact, ReportJob};

/** Detached proof issued by the authority that verified a backup's provenance. */
final class ArchiveRecoveryReceipt
{
    public const LIMIT = 8192;
    public const FORMAT = 'accounting.private-archive-recovery.v1';

    public function open(string $contents): ?array
    {
        $key = config('accounting.archive_recovery.public_key');
        if (strlen($contents) > self::LIMIT || !is_string($key) || !preg_match('/^[a-f0-9]{64}$/D', $key)) {
            return null;
        }
        try {
            $envelope = json_decode($contents, true, 8, JSON_THROW_ON_ERROR);
            $payload = $envelope['payload'] ?? null;
            $signature = $envelope['signature'] ?? null;
            if (!is_string($payload) || !is_string($signature) || !preg_match('/^[a-f0-9]{128}$/D', $signature) ||
                !sodium_crypto_sign_verify_detached(hex2bin($signature), self::FORMAT . "\0" . $payload, hex2bin($key))) {
                return null;
            }
            $receipt = json_decode($payload, true, 8, JSON_THROW_ON_ERROR);
            if (($receipt['format'] ?? '') !== self::FORMAT ||
                !Str::isUuid($receipt['backup_id'] ?? '') || !Str::isUuid($receipt['source_deployment'] ?? '') ||
                !Str::isUuid($receipt['destination_deployment'] ?? '') ||
                !Str::isUuid($receipt['record_id'] ?? '') ||
                !is_int($receipt['bytes'] ?? null) || $receipt['bytes'] < 1 || $receipt['bytes'] > 104857600) {
                return null;
            }
            return $receipt;
        } catch (\JsonException|\TypeError) {
            return null;
        }
    }

    public function read(string $path): ?array
    {
        if (!is_file($path) || is_link($path)) { return null; }
        $contents = @file_get_contents($path, false, null, 0, self::LIMIT + 1);
        return is_string($contents) ? $this->open($contents) : null;
    }

    public function reference(OwnedModel $record): ?string
    {
        if (!Str::isUuid($record->id ?? '')) { return null; }
        return match ($record::class) {
            ReportJob::class => $record->status === 'ready' && $record->schema_version === 2 ? 'reports/' . $record->id . '/data.jsonl' : null,
            ReportArtifact::class => Str::isUuid($record->report_job_id ?? '') && in_array($record->format, ['pdf', 'csv', 'xlsx'], true)
                ? 'reports/' . $record->report_job_id . '/' . $record->format . '.bin' : null,
            ImportJob::class => 'imports/' . $record->id . '.json',
            default => null,
        };
    }

    public function authorizes(array $receipt, OwnedModel $record, string $reference, string $database): bool
    {
        $kind = match ($record::class) {
            ReportJob::class => 'report',
            ReportArtifact::class => 'report-artifact',
            ImportJob::class => 'import',
            default => null,
        };
        if ($kind === null || $this->reference($record) !== $reference || !is_string($record->path) || !str_starts_with($record->path, '/')) {
            return false;
        }
        [$category, $relative] = explode('/', $reference, 2);
        $legacySuffix = '/' . $category . '/' . $record->organization_id . '/' . $record->company_id . '/' . $relative;
        $deployment = config('accounting.archive_recovery.destination');
        $digest = $kind === 'import' ? $record->data_hash : $record->sha256;
        return is_string($deployment) && Str::isUuid($deployment) && str_ends_with($record->path, $legacySuffix) &&
            is_string($digest) && preg_match('/^[a-f0-9]{64}$/D', $digest) &&
            $receipt['destination_deployment'] === $deployment && ($receipt['tenant_schema'] ?? null) === $database &&
            ($receipt['organization_id'] ?? null) === $record->organization_id && ($receipt['company_id'] ?? null) === $record->company_id &&
            ($receipt['kind'] ?? null) === $kind && $receipt['record_id'] === $record->id && ($receipt['reference'] ?? null) === $reference &&
            ($receipt['legacy_path_sha256'] ?? null) === hash('sha256', $record->path) &&
            ($receipt['file_sha256'] ?? null) === $digest &&
            ($kind !== 'report-artifact' || $receipt['bytes'] === $record->bytes) &&
            ($kind !== 'import' || $receipt['bytes'] <= 16777216);
    }
}
