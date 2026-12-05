<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext};
use Modules\Accounting\Models\{Attachment, ReportArtifact, ReportJob};
use Modules\Accounting\Support\{ArchiveRecoveryReceipt, CompanyExitPackage, CompanyExitSchema, PrivateStorage, TenantDB as DB};
use ZipArchive;

final class CompanyExitExport
{
    public function __construct(private PrivateStorage $storage)
    {
    }

    public function create(callable $confirm): array
    {
        $id = (string) Str::uuid();
        $staging = $this->storage->directory('exit-exports/' . $id);
        $output = $this->storage->resolve('exit-exports/' . $id . '.zip');
        $zip = new ZipArchive();
        $opened = false;
        $complete = false;
        try {
            $opened = $zip->open($output, ZipArchive::CREATE | ZipArchive::EXCL) === true;
            if (!$opened) { throw new \RuntimeException('No se pudo preparar el paquete de la empresa.'); }
            $package = new CompanyExitPackage($staging, $zip);
            DB::readSnapshot(function () use ($package, $id) {
                $company = $this->company();
                $capturedAt = now()->utc()->toIso8601String();
                $audit = app(AuditIntegrityService::class)->verify();
                if ($audit['state'] === 'failed') {
                    throw new ApiProblem('COMPANY_EXPORT_AUDIT_INTEGRITY', 'Revisa las diferencias de auditoría antes de exportar la empresa.', 409);
                }
                $counts = [];
                $package->add('data/company.jsonl', [$this->json($company)]);
                foreach (CompanyExitSchema::TABLES as $table => $contract) {
                    $query = $this->owned($table)->select(explode(' ', 'id organization_id company_id created_at updated_at ' . $contract[0]));
                    $count = 0;
                    $rows = function () use ($query, $table, &$count) {
                        foreach ($query->lazyById(25) as $row) {
                            $count++;
                            yield $this->json(CompanyExitSchema::project($table, (array) $row));
                        }
                    };
                    $package->add('data/' . $table . '.jsonl', $rows());
                    $counts[$table] = $count;
                }
                $this->files($package);
                $manifest = [
                    'format' => 'accounting.company-exit.v1', 'export_id' => $id, 'captured_at' => $capturedAt,
                    'company' => array_intersect_key($company, array_flip(['id', 'organization_id', 'name', 'tax_id', 'base_currency'])),
                    'counts' => ['company' => 1, ...$counts], 'journal' => $this->journalControl(),
                    'audit' => array_intersect_key($audit, array_flip(['state', 'checked_events', 'verified_events', 'legacy_events', 'checked_to_sequence', 'head_hash'])),
                    'scope' => CompanyExitSchema::SCOPE, 'files' => $package->entries(),
                ];
                $package->add('manifest.json', [$this->json($manifest)]);
            });
            $closed = $zip->close();
            $opened = false;
            if (!$closed || !chmod($output, 0600)) { throw new \RuntimeException('No se pudo cerrar el paquete de la empresa.'); }
            clearstatcache(true, $output);
            $bytes = filesize($output);
            if (!is_int($bytes) || $bytes > CompanyExitPackage::MAX_BYTES) {
                throw new ApiProblem('COMPANY_EXPORT_SIZE', 'La exportación supera el límite de descarga.', 413);
            }
            $digest = hash_file('sha256', $output);
            if (!is_string($digest)) { throw new \RuntimeException('No se pudo verificar el archivo de la empresa.'); }
            $confirm($id, $digest, $bytes);
            $complete = true;
            return ['id' => $id, 'path' => $output, 'sha256' => $digest, 'bytes' => $bytes];
        } finally {
            if ($opened) { $zip->unchangeAll(); $zip->close(); }
            if (!$complete && is_file($output)) { unlink($output); }
            (new Filesystem())->deleteDirectory($staging);
        }
    }

    private function company(): array
    {
        $context = app(CompanyContext::class);
        $company = DB::table('accounting_companies')->where('id', $context->id())->where('organization_id', $context->organizationId())
            ->first(['id', 'organization_id', 'name', 'tax_id', 'activity', 'address', 'state', 'municipality', 'base_currency', 'tax_profile', 'approval_mode', 'active', 'migration_date', 'created_at', 'updated_at']);
        if (!$company) { throw new ApiProblem('FORBIDDEN_COMPANY', 'No tienes acceso a esta empresa.', 403); }
        return (array) $company;
    }

    private function owned(string $table)
    {
        $context = app(CompanyContext::class);
        return DB::table('accounting_' . $table)->where('organization_id', $context->organizationId())->where('company_id', $context->id());
    }

    private function journalControl(): array
    {
        $headers = $this->owned('journal_entries')->whereNotNull('posted_at')
            ->selectRaw('COUNT(*) AS records, COALESCE(SUM(total_debit), 0) AS debit, COALESCE(SUM(total_credit), 0) AS credit')->first();
        $lines = $this->owned('journal_lines')->whereIn('journal_entry_id', $this->owned('journal_entries')->whereNotNull('posted_at')->select('id'))
            ->selectRaw('COUNT(*) AS records, COALESCE(SUM(debit), 0) AS debit, COALESCE(SUM(credit), 0) AS credit')->first();
        if (!D::of($headers->debit)->isEqualTo(D::of($lines->debit)) || !D::of($headers->credit)->isEqualTo(D::of($lines->credit)) ||
            !D::of($lines->debit)->isEqualTo(D::of($lines->credit))) {
            throw new ApiProblem('COMPANY_EXPORT_JOURNAL_INTEGRITY', 'Los controles del Diario no coinciden. Revisa el libro antes de exportarlo.', 409);
        }
        return ['posted_entries' => (int) $headers->records, 'posted_lines' => (int) $lines->records,
            'debit' => (string) $lines->debit, 'credit' => (string) $lines->credit];
    }

    private function files(CompanyExitPackage $package): void
    {
        $attachments = app(AttachmentStorage::class);
        foreach (Attachment::query()->lazyById(25) as $attachment) {
            $package->addFile('files/' . $attachments->originalRelative($attachment->id),
                $attachments->require($attachment), $attachment->sha256, (int) $attachment->size);
            if ($attachment->preview_path !== null || $attachment->preview_sha256 !== null) {
                $package->addFile('files/' . $attachments->previewRelative($attachment->id),
                    $attachments->require($attachment, true), $attachment->preview_sha256);
            }
        }
        $references = app(ArchiveRecoveryReceipt::class);
        foreach ([ReportJob::query()->where('status', 'ready'), ReportArtifact::query()] as $query) {
            foreach ($query->lazyById(25) as $record) {
                $reference = $references->reference($record);
                if ($reference === null) { throw CompanyExitPackage::unavailable(); }
                $package->addFile('files/' . $reference, $this->storage->archiveFile($record, $reference),
                    $record->sha256, $record instanceof ReportArtifact ? $record->bytes : null);
            }
        }
    }

    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION) . "\n";
    }
}
