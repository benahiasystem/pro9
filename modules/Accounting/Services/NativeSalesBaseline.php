<?php

namespace Modules\Accounting\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, NativeSalesBaselineStorage as Storage, ReconciliationHash as H, TenantDB as DB};

/** Private technical cut for sales headers and their row revisions. */
final class NativeSalesBaseline
{
    private const PAGE_SIZE = 32;
    private const MAX_PAGES = 3200;
    private const MAX_PAGE_BYTES = 1024 * 1024;
    private const FORMAT = 'accounting.native-sales-baseline.v1';

    public function __construct(private NativeChangeStream $stream, private NativeChangeContract $contract)
    {
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_SALES_BASELINE_INTEGRITY', 'La línea base de ventas no coincide con su evidencia o su época.', 409);
    }

    /** Source rows and revision heads share the first consistent read view. */
    public function capture(string $epoch, ?array $anchor = null): array
    {
        if (DB::transactionLevel() !== 0) { throw $this->integrity(); }
        try {
            return DB::transaction(fn() => $this->captureSnapshot($epoch, $anchor));
        } catch (QueryException $error) {
            // A concurrent capturer may have sealed this epoch after our
            // view began. Recover it only from a fresh root read.
            if (!\App\Database\SqlErrors::duplicate($error) ||
                !str_starts_with($error->getSql(), 'insert into ' . DB::getQueryGrammar()->wrapTable(Storage::MANIFESTS))) { throw $error; }
            return $this->verify($epoch, $anchor);
        }
    }

    private function captureSnapshot(string $epoch, ?array $anchor): array
    {
        $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
        Storage::assertAvailable();
        $existing = DB::table(Storage::MANIFESTS)->where('epoch', $epoch)->first();
        if ($existing) { return $this->inspect($existing, $boundary); }
        DB::table(Storage::MANIFESTS)->insert(['epoch' => $epoch]);
        $manifest = ['format' => self::FORMAT, 'epoch' => $epoch, 'scope' => 'sales_header_rows_and_tombstones',
            'binding' => $boundary['binding'], 'checkpoint_sequence' => $boundary['sequence'], 'checkpoint_hash' => $boundary['stream_hash'],
            'external_checkpoint_matched_at_capture' => $boundary['external_checkpoint_matched'],
            'record_count' => 0, 'tombstone_count' => 0, 'pages' => []];
        foreach ([true, false] as $present) {
            $this->rows($epoch, $present)->chunkById(self::PAGE_SIZE, function ($rows) use ($epoch, $present, &$manifest) {
                $page = count($manifest['pages']) + 1;
                if ($page > self::MAX_PAGES) {
                    throw new ApiProblem('NATIVE_SALES_BASELINE_SCOPE', 'La línea base supera el tamaño de corte de ventas admitido.', 413);
                }
                $records = $rows->map(fn($row) => $this->record($row, $present))->all();
                $json = json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (strlen($json) > self::MAX_PAGE_BYTES) {
                    throw new ApiProblem('NATIVE_SALES_BASELINE_SCOPE', 'Una página de la línea base supera el tamaño admitido.', 413);
                }
                $hash = $this->pageHash($epoch, $page, $records);
                DB::table(Storage::PAGES)->insert(['epoch' => $epoch, 'page' => $page,
                    'records' => $json, 'page_hash' => $hash]);
                $count = count($records);
                $manifest['pages'][] = ['page' => $page, 'count' => $count, 'kind' => $present ? 'present' : 'deleted', 'hash' => $hash];
                $manifest['record_count'] += $count;
                if (!$present) { $manifest['tombstone_count'] += $count; }
            }, $present ? 'd.id' : 'h.native_id', 'native_id');
        }
        $hash = H::content($manifest);
        DB::table(Storage::MANIFESTS)->where('epoch', $epoch)->update(['manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'manifest_hash' => $hash]);
        return $this->summary($manifest, $hash);
    }

    private function rows(string $epoch, bool $present): Builder
    {
        if ($present) {
            $rows = DB::table('documents as d')->leftJoin('accounting_native_capture_heads as h', fn($join) => $join
                ->on('h.native_id', '=', 'd.id')->where('h.resource_table', 'documents')->where('h.epoch', $epoch))
                ->selectRaw('d.id as native_id, COALESCE(h.revision, 0) as revision, ' . $this->contract->salesBaselineProjection() . ' as body');
        } else {
            $rows = DB::table('accounting_native_capture_heads as h')->leftJoin('documents as d', 'd.id', '=', 'h.native_id')
                ->where('h.epoch', $epoch)->where('h.resource_table', 'documents')->whereNull('d.id')
                ->selectRaw('h.native_id as native_id, h.revision as revision, NULL as body');
        }
        return $rows->leftJoin('accounting_native_outbox as e', fn($join) => $join
            ->on('e.epoch', '=', 'h.epoch')->on('e.resource_table', '=', 'h.resource_table')
            ->on('e.native_id', '=', 'h.native_id')->on('e.revision', '=', 'h.revision'))
            ->addSelect(['e.action as last_action', 'e.body as last_body']);
    }

    private function record(object $row, bool $present): array
    {
        $nativeId = (string) $row->native_id;
        $revision = (int) $row->revision;
        if ($present && (!is_string($row->body) || strlen($row->body) > NativeChangeContract::MAX_BYTES)) {
            throw $this->integrity();
        }
        $image = $present ? json_decode($row->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) : null;
        if ($present && (!$image instanceof \stdClass || ($image->id ?? null) !== $nativeId)) { throw $this->integrity(); }
        if ($revision > 0) {
            $last = is_string($row->last_body) ? json_decode($row->last_body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) : null;
            if (!$last instanceof \stdClass || !property_exists($last, 'after') ||
                ($row->last_action === 'delete') !== !$present || H::content($last->after) !== H::content($image)) {
                throw $this->integrity();
            }
        } elseif (!$present) { throw $this->integrity(); }
        return ['native_id' => $nativeId, 'revision' => (string) $row->revision, 'image' => $image];
    }

    private function pageHash(string $epoch, int $page, array $records): string
    {
        return H::content(['format' => self::FORMAT, 'epoch' => $epoch, 'page' => $page, 'records' => $records]);
    }

    public function verify(string $epoch, ?array $anchor = null): array
    {
        if (DB::transactionLevel() !== 0) { throw $this->integrity(); }
        return DB::readSnapshot(function () use ($epoch, $anchor) {
            $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
            return $this->verifiedRecords($boundary);
        });
    }

    public function verifiedRecords(array $boundary, ?callable $onPage = null): array
    {
        DB::assertReadSnapshot();
        Storage::assertAvailable();
        $row = DB::table(Storage::MANIFESTS)->where('epoch', $boundary['epoch'])->first();
        if (!$row) { throw new ApiProblem('NATIVE_SALES_BASELINE_MISSING', 'La época todavía no tiene una línea base de ventas.', 404); }
        return $this->inspect($row, $boundary, $onPage);
    }

    private function inspect(object $row, array $boundary, ?callable $onPage = null): array
    {
        $manifest = is_string($row->manifest) ? json_decode($row->manifest, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ($manifest['epoch'] ?? null) !== $row->epoch ||
            ($manifest['scope'] ?? null) !== 'sales_header_rows_and_tombstones' || !is_string($row->manifest_hash) ||
            !hash_equals($row->manifest_hash, H::content($manifest)) ||
            H::content($manifest['binding'] ?? null) !== H::content($boundary['binding']) ||
            !is_int($manifest['checkpoint_sequence'] ?? null) || $manifest['checkpoint_sequence'] < 0 || $manifest['checkpoint_sequence'] > $boundary['sequence'] ||
            !array_key_exists('checkpoint_hash', $manifest) || !is_array($manifest['pages'] ?? null) || count($manifest['pages']) > self::MAX_PAGES) {
            throw $this->integrity();
        }
        $sequence = $manifest['checkpoint_sequence'];
        $previousHash = $sequence === 0 ? null : DB::table('accounting_native_inbox')->where('epoch', $row->epoch)
            ->where('stream_sequence', $sequence)->value('stream_hash');
        if ($previousHash !== $manifest['checkpoint_hash'] || ($sequence > 0 && $previousHash === null)) { throw $this->integrity(); }

        $page = $count = $tombstones = 0;
        $last = 0;
        $seenDeleted = false;
        foreach (DB::table(Storage::PAGES)->where('epoch', $row->epoch)->lazyById(8, 'page') as $stored) {
            $descriptor = $manifest['pages'][$page++] ?? null;
            if (!is_string($stored->records) || strlen($stored->records) > self::MAX_PAGE_BYTES) { throw $this->integrity(); }
            $records = json_decode($stored->records, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $kind = $descriptor['kind'] ?? null;
            if ((int) $stored->page !== $page || ($descriptor['page'] ?? null) !== $page || !in_array($kind, ['present', 'deleted'], true) ||
                !is_array($records) || count($records) < 1 || count($records) > self::PAGE_SIZE ||
                $descriptor['count'] !== count($records) || ($descriptor['hash'] ?? null) !== $stored->page_hash ||
                !hash_equals($stored->page_hash, $this->pageHash($row->epoch, $page, $records))) { throw $this->integrity(); }
            if ($seenDeleted && $kind === 'present') { throw $this->integrity(); }
            if (!$seenDeleted && $kind === 'deleted') { $last = 0; $seenDeleted = true; }
            foreach ($records as $record) {
                if (!$record instanceof \stdClass || !is_string($record->native_id ?? null) || !is_string($record->revision ?? null) ||
                    !ctype_digit($record->native_id) || !ctype_digit($record->revision) || (int) $record->native_id <= $last ||
                    !property_exists($record, 'image') || ($kind === 'present' && ($record->image->id ?? null) !== $record->native_id) ||
                    ($kind === 'deleted' && ($record->image !== null || (int) $record->revision < 1))) { throw $this->integrity(); }
                $last = (int) $record->native_id;
            }
            $count += count($records);
            if ($seenDeleted) { $tombstones += count($records); }
            if ($onPage !== null) { $onPage($records); }
        }
        if ($page !== count($manifest['pages']) || $count !== ($manifest['record_count'] ?? null) || $tombstones !== ($manifest['tombstone_count'] ?? null)) {
            throw $this->integrity();
        }
        return $this->summary($manifest, $row->manifest_hash);
    }

    private function summary(array $manifest, string $hash): array
    {
        return ['epoch' => $manifest['epoch'], 'scope' => $manifest['scope'], 'manifest_hash' => $hash,
            'checkpoint_sequence' => $manifest['checkpoint_sequence'], 'checkpoint_hash' => $manifest['checkpoint_hash'],
            'external_checkpoint_matched_at_capture' => $manifest['external_checkpoint_matched_at_capture'],
            'record_count' => $manifest['record_count'], 'tombstone_count' => $manifest['tombstone_count'], 'page_count' => count($manifest['pages'])];
    }
}
