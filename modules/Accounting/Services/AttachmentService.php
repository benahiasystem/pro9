<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Models\{Attachment, JournalEntry, SourceDocument, OpenItem, FiscalRecord, PurchaseClaimCase, Obligation, Period};
use Modules\Accounting\Support\{TenantDB as DB, PrivateStorage, AttachmentFormat};

final class AttachmentService
{
    private function actor(int $id, string $permission = 'read'): User
    {
        $user = User::without('establishment')->whereKey($id)->where('active', true)->where('locked', false)->first();
        if (!$user) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta de SAB no puede consultar estos soportes.', 403); }
        app(Permissions::class)->require($user, $permission);
        return $user;
    }

    private function caseAccess(string $type, int $user, bool $lock = false): void
    {
        if ($type === 'purchase_claim_case') { app(PurchaseClaimAuthority::class)->actor($user, $lock); }
    }

    public function target(string $type, string $id, bool $lock = false): mixed
    {
        $class = ['journal_entry' => JournalEntry::class, 'source_document' => SourceDocument::class, 'purchase_claim_case' => PurchaseClaimCase::class, 'obligation' => Obligation::class, 'period' => Period::class][$type] ?? null;
        if (!$class) { throw new ApiProblem('EVIDENCE_RESOURCE', 'Este tipo de registro no admite soportes en esta ruta.'); }
        $record = $class::whereKey($id)->when($lock, fn($q) => $q->lockForUpdate())->firstOrFail();
        if ($type === 'purchase_claim_case') { app(PurchaseClaimLedger::class)->verifyCase($record->getRawOriginal()); }
        return $record;
    }

    private function posted(string $type, mixed $record): bool
    {
        if (in_array($type, ['purchase_claim_case', 'obligation', 'period'], true)) { return false; }
        return $type === 'journal_entry' ? (bool) $record->posted_at : ($record->status === 'opening_antecedent' || JournalEntry::where('source_document_id', $record->id)->where('source_revision', $record->source_revision)->whereNotNull('posted_at')->exists());
    }

    private function references(string $type, mixed $target): array
    {
        if ($type === 'journal_entry') { return app(EvidenceManifest::class)->references($target); }
        $refs = [['type' => $type, 'id' => $target->id]];
        if (in_array($type, ['purchase_claim_case', 'obligation', 'period'], true)) { return $refs; }
        $ids = JournalEntry::where('source_document_id', $target->id)->pluck('id')->merge(OpenItem::where('source_document_id', $target->id)->pluck('origin_entry_id'))->filter()->unique();
        foreach ($ids as $id) { $refs[] = ['type' => 'journal_entry', 'id' => $id]; }
        return $refs;
    }

    private function info(string $type, mixed $record): array
    {
        if ($type === 'purchase_claim_case') { return ['type' => $type, 'id' => $record->id, 'version' => $record->version, 'reference' => $record->native_number, 'concept' => null, 'status' => 'unaccredited_private_observation', 'posted' => false, 'source_revision' => null]; }
        if ($type === 'period') {
            return ['type' => $type, 'id' => $record->id, 'version' => $record->version,
                'reference' => sprintf('%04d-%02d', $record->year, $record->month), 'concept' => null,
                'status' => $record->status, 'posted' => false, 'source_revision' => null];
        }
        if ($type === 'obligation') {
            return ['type' => $type, 'id' => $record->id, 'version' => (int) $record->version,
                'reference' => $record->source_reference, 'concept' => $record->name, 'status' => $record->status,
                'posted' => false, 'source_revision' => null];
        }
        return ['type' => $type, 'id' => $record->id, 'version' => (int) $record->version, 'reference' => $record->reference ?? $record->number,
            'concept' => $record->concept ?? null, 'status' => $record->status, 'posted' => $this->posted($type, $record), 'source_revision' => $record->source_revision];
    }

    private function ownedQuery(array $references): mixed
    {
        return Attachment::where(function ($q) use ($references) {
            foreach ($references as $reference) { $q->orWhere(fn($q) => $q->where('resource_type', $reference['type'])->where('resource_id', $reference['id'])); }
        });
    }

    public function resource(Attachment $file): array
    {
        $integrity = app(AttachmentStorage::class)->check($file)['state'];
        return [...$file->only(['id', 'resource_type', 'resource_id', 'title', 'reason', 'original_name', 'mime', 'size', 'sha256', 'uploaded_by', 'uploaded_by_name', 'resource_version', 'resource_snapshot', 'after_posting', 'supersedes_id', 'scan_status', 'scan_engine', 'scan_database', 'scanned_at', 'created_at']),
            'company_id' => app(CompanyContext::class)->id(), 'created_at' => $file->created_at->setTimezone('America/Caracas')->toIso8601String(),
            'preview_available' => $file->preview_path !== null && app(AttachmentStorage::class)->check($file, true)['state'] === 'verified', 'preview_sha256' => $file->preview_sha256,
            'integrity' => $integrity, 'superseded_by' => Attachment::where('resource_type', $file->resource_type)->where('resource_id', $file->resource_id)->where('supersedes_id', $file->id)->value('id')];
    }

    public function index(string $type, string $id, int $user, int $page = 1): array
    {
        $this->actor($user); $this->caseAccess($type, $user);
        return DB::readSnapshot(function () use ($type, $id, $page) {
            $record = $this->target($type, $id); $refs = $this->references($type, $record);
            $rows = $this->ownedQuery($refs)->orderByDesc('created_at')->orderByDesc('id')->paginate(25, ['*'], 'page', $page);
            $approved = $type === 'journal_entry' ? ($record->metadata['support_manifest'] ?? null) : ($record->metadata['validation']['support_manifest'] ?? null);
            $linked = [];
            foreach ($refs as $ref) {
                if ($ref['type'] === $type && $ref['id'] === $id) { continue; }
                $target = $this->target($ref['type'], $ref['id']); $linked[] = $this->info($ref['type'], $target);
            }
            return ['resource' => $this->info($type, $record), 'approved_manifest' => $approved, 'linked_resources' => $linked,
                'data' => $rows->getCollection()->map(fn($file) => $this->resource($file))->all(), 'meta' => ['company_id' => app(CompanyContext::class)->id(), 'total' => $rows->total(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage()],
                'constraints' => ['max_bytes' => 5 * 1024 * 1024, 'extensions' => array_keys(AttachmentFormat::TYPES), 'server_only' => true, 'original_bytes_preserved' => true]];
        });
    }

    private function copy(string $source, string $target): void
    {
        $input = fopen($source, 'rb'); $output = fopen($target, 'xb');
        if (!$input || !$output) { if ($input) { fclose($input); } if ($output) { fclose($output); } throw new \RuntimeException('No se pudo conservar el archivo recibido.'); }
        try {
            $expected = filesize($source);
            if (stream_copy_to_stream($input, $output) !== $expected || !fflush($output) || function_exists('fsync') && !fsync($output)) { throw new \RuntimeException('El soporte no se escribió completamente.'); }
        } finally { fclose($input); fclose($output); }
        chmod($target, 0400);
    }

    private function touchEntry(JournalEntry $entry, int $user, string $file): void
    {
        if ($entry->posted_at || $entry->status === 'withdrawn') { return; }
        $before = $entry->version;
        $entry->fill(['version' => $before + 1, 'status' => $entry->status === 'draft' ? 'draft' : 'observed', 'approved_by' => null, 'approved_at' => null, 'approved_version' => null, 'approval_reason' => null, 'metadata' => [...$entry->metadata ?? [], 'support_manifest' => null]]);
        $entry->save();
        app(AuditService::class)->record($user, 'entry.supports_changed', 'journal_entry', $entry->id, ['before_version' => $before, 'version' => $entry->version, 'attachment_id' => $file, 'approval_invalidated' => true]);
    }

    private function invalidate(string $type, mixed $target, int $user, string $file): bool
    {
        if ($type === 'purchase_claim_case') { $target->version++; $target->save(); return false; }
        if ($type === 'period') {
            $target->increment('version');
            return true;
        }
        if ($type === 'obligation') {
            $invalidated = $target->status === 'reconciled';
            if ($invalidated) {
                app(AuditService::class)->record($user, 'obligation.reconciliation_invalidated', $type, $target->id,
                    ['attachment_id' => $file, 'status' => $target->status, 'version' => $target->version,
                        'reconciled_by' => $target->reconciled_by, 'reason' => $target->reconciliation_reason]);
                $target->fill(['status' => 'determined', 'reconciliation_reason' => null,
                    'reconciled_by' => null, 'reconciled_at' => null]);
            }
            $target->version++;
            $target->save();
            return $invalidated;
        }
        $invalidated = false;
        if ($type === 'source_document' && !$this->posted($type, $target) && $target->status !== 'excluded') {
            $target->fill(['status' => 'draft', 'version' => $target->version + 1, 'validated_by' => null, 'validated_at' => null, 'validated_version' => null, 'metadata' => [...$target->metadata ?? [], 'validation' => null]]);
            $target->save();
            FiscalRecord::where('source_document_id', $target->id)->whereIn('status', ['validated', 'source_changed'])->update(['status' => 'superseded']);
            $invalidated = true;
        }
        JournalEntry::whereNull('posted_at')->where('status', '!=', 'withdrawn')->orderBy('id')->chunkById(100, function ($entries) use ($type, $target, $user, $file, &$invalidated) {
            foreach ($entries as $entry) {
                foreach (app(EvidenceManifest::class)->references($entry) as $ref) {
                    if ($ref['type'] === $type && $ref['id'] === $target->id) { $this->touchEntry($entry, $user, $file); $invalidated = true; break; }
                }
            }
        });
        return $invalidated;
    }

    public function upload(string $type, string $id, UploadedFile $file, array $input, int $version, int $user, ?string $key): array
    {
        $actor = $this->actor($user, 'attachments');
        if ($type === 'period') { app(Permissions::class)->require($actor, 'close'); }
        $this->caseAccess($type, $user);
        $this->target($type, $id);
        if (!$file->isValid() || $file->getSize() < 1 || $file->getSize() > 5 * 1024 * 1024) { throw new ApiProblem('ATTACHMENT_TOO_LARGE', 'Adjunta un archivo válido de hasta 5 MiB.', 413); }
        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));
        if (!isset(AttachmentFormat::TYPES[$extension])) { throw new ApiProblem('ATTACHMENT_FORMAT', 'Selecciona PDF, PNG, JPG, XLSX, CSV, TXT o XML.'); }
        // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        $directory = app(PrivateStorage::class)->workspace();
        $stage = $directory . '/original.bin';
        $written = [];
        // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        try {
            $this->copy($file->getRealPath(), $stage);
            $scan = app(AttachmentScanner::class)->scan($stage);
            $format = app(AttachmentFormat::class)->inspect($stage, $extension, $directory);
            $sha = hash_file('sha256', $stage); $size = filesize($stage);
            $name = preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName())));
            $name = mb_substr(pathinfo($name ?: 'soporte', PATHINFO_FILENAME) ?: 'soporte', 0, 160) . '.' . $extension;
            $previous = !empty($input['supersedes_id']) ? $input['supersedes_id'] : null;
            $identity = hash('sha256', json_encode([$type, $id, $sha, $previous], JSON_THROW_ON_ERROR));
            $payload = ['resource_type' => $type, 'resource_id' => $id, 'resource_version' => $version, 'title' => $input['title'], 'reason' => $input['reason'], 'supersedes_id' => $previous, 'original_name' => $name, 'mime' => $format['mime'], 'size' => $size, 'sha256' => $sha];
            return DB::transaction(function () use ($type, $id, $version, $user, $key, $input, $previous, $identity, $payload, $stage, $format, $scan, $name, $sha, $size, &$written) {
                $c = app(CompanyContext::class);
                DB::table('accounting_companies')->where('organization_id', $c->organizationId())->where('id', $c->id())->lockForUpdate()->first();
                $actor = $this->actor($user, 'attachments');
                if ($type === 'period') { app(Permissions::class)->require($actor, 'close'); }
                $this->caseAccess($type, $user, true);
                $target = $this->target($type, $id, true);
                return app(OperationService::class)->execute($user, 'attachment.add', $key, $payload, function () use ($type, $id, $version, $user, $input, $previous, $identity, $target, $actor, $stage, $format, $scan, $name, $sha, $size, &$written) {
                    if ($duplicate = Attachment::where('resource_type', $type)->where('resource_id', $id)->where('identity_hash', $identity)->first()) {
                        app(AttachmentStorage::class)->require($duplicate);
                        return ['attachment' => $this->resource($duplicate), 'resource' => $this->info($type, $target), 'duplicate' => true, 'review_invalidated' => false];
                    }
                    // A new client identity must not create another active copy
                    // of the same original after an interrupted response. An
                    // explicit successor may still restore historical content.
                    $same = app(EvidenceManifest::class)->current([['type' => $type, 'id' => $id]])
                        ->first(fn($row) => hash_equals($row->sha256, $sha) && (!$previous || $row->id === $previous));
                    if ($same) {
                        app(AttachmentStorage::class)->require($same);
                        return ['attachment' => $this->resource($same), 'resource' => $this->info($type, $target), 'duplicate' => true, 'review_invalidated' => false];
                    }
                    if ($type === 'period' && $target->status !== 'open') {
                        throw new ApiProblem('PERIOD_ALREADY_CLOSED', 'Reabre el período antes de adjuntar un papel de trabajo.', 409);
                    }
                    if ((int) $target->version !== $version) { throw new ApiProblem('VERSION_CONFLICT', 'El registro cambió. Actualiza sus datos antes de adjuntar un soporte.', 412); }
                    if ($previous) {
                        Attachment::whereKey($previous)->where('resource_type', $type)->where('resource_id', $id)->firstOrFail();
                        if (Attachment::where('supersedes_id', $previous)->exists()) { throw new ApiProblem('ATTACHMENT_ALREADY_REVISED', 'Ese soporte ya tiene una versión posterior. Selecciona la versión actual.', 409); }
                    }
                    $after = $this->posted($type, $target); $before = $this->info($type, $target);
                    $attachmentId = (string) Str::uuid();
                    // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                    $storage = app(PrivateStorage::class);
                    $paths = app(AttachmentStorage::class);
                    $original = $paths->originalRelative($attachmentId);
                    $storage->putFile($original, $stage);
                    if (!PrivateStorage::usesRemoteStorage()) $written[] = $storage->resolve($original);
                    $previewSha = null;
                    if ($format['preview']) {
                        $previewSha = hash_file('sha256', $format['preview']);
                        $preview = $paths->previewRelative($attachmentId);
                        $storage->putFile($preview, $format['preview']);
                        if (!PrivateStorage::usesRemoteStorage()) $written[] = $storage->resolve($preview);
                    }
                    // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
                    $willChange = !$after && !in_array($target->status, ['withdrawn', 'excluded'], true);
                    $record = Attachment::create(['id' => $attachmentId, 'resource_type' => $type, 'resource_id' => $id, 'title' => $input['title'], 'reason' => $input['reason'], 'original_name' => $name,
                        'path' => app(AttachmentStorage::class)->originalRelative($attachmentId), 'mime' => $format['mime'], 'size' => $size, 'sha256' => $sha, 'identity_hash' => $identity,
                        'scan_status' => 'verified', 'scan_engine' => $scan['engine'], 'scan_database' => $scan['database'], 'scanned_at' => $scan['scanned_at'],
                        'preview_path' => $previewSha ? app(AttachmentStorage::class)->previewRelative($attachmentId) : null, 'preview_sha256' => $previewSha,
                        'uploaded_by' => $user, 'uploaded_by_name' => $actor->name, 'resource_version' => $version + ($willChange ? 1 : 0), 'resource_snapshot' => $before, 'after_posting' => $after, 'supersedes_id' => $previous]);
                    $invalidated = $this->invalidate($type, $target, $user, $record->id);
                    $target = $this->target($type, $id);
                    $audit = ['attachment_id' => $record->id, 'sha256' => $sha, 'size' => $size, 'before_version' => $version, 'version' => $target->version, 'source_revision' => $before['source_revision'], 'after_posting' => $after, 'supersedes_id' => $previous, 'review_invalidated' => $invalidated];
                    if ($type !== 'purchase_claim_case') { $audit += ['reason' => $input['reason'], 'title' => $input['title']]; }
                    app(AuditService::class)->record($user, 'attachment.added', $type, $id, $audit);
                    return ['attachment' => $this->resource($record), 'resource' => $this->info($type, $target), 'duplicate' => false, 'review_invalidated' => $invalidated];
                });
            }, PrivateStorage::usesRemoteStorage() ? 5 : 1);
        } catch (\Throwable $error) {
            foreach ($written as $path) {
                if (is_file($path)) unlink($path);
            }
            if ($written) @rmdir(dirname($written[0]));
            throw $error;
        } finally {
            foreach ([$stage, $directory.'/preview.png'] as $temporary) {
                if (is_file($temporary)) unlink($temporary);
            }

        }
    }

    public function download(string $id, int $user, bool $preview = false): array
    {
        $this->actor($user); $file = Attachment::findOrFail($id); $this->caseAccess($file->resource_type, $user); $this->target($file->resource_type, $file->resource_id);
        $path = app(AttachmentStorage::class)->require($file, $preview);
        DB::transaction(function () use ($user, $file, $preview) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first(); $this->actor($user); $this->caseAccess($file->resource_type, $user, true);
            app(AuditService::class)->record($user, 'attachment.downloaded', $file->resource_type, $file->resource_id, ['attachment_id' => $file->id, 'preview' => $preview, 'sha256' => $preview ? $file->preview_sha256 : $file->sha256]);
        });
        return ['path' => $path, 'filename' => $preview ? 'vista-soporte.png' : $file->original_name, 'mime' => $preview ? 'image/png' : $file->mime, 'sha256' => $preview ? $file->preview_sha256 : $file->sha256];
    }
}
