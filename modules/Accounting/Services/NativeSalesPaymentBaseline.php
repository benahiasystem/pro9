<?php

namespace Modules\Accounting\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, NativeSalesBaselineStorage as Storage, ReconciliationHash as H, TenantDB as DB};

/** A private observation of sales payments, independent of the header baseline's read view. */
final class NativeSalesPaymentBaseline
{
    private const FORMAT = 'accounting.native-sales-payment-baseline.v1';
    private const SCOPE = 'sales_payment_rows_and_observed_absences';
    private const PAGE_SIZE = 32;
    private const MAX_PAGES = 3200;
    private const MAX_PAGE_BYTES = 1024 * 1024;

    public function __construct(
        private NativeChangeStream $stream,
        private NativeSalesBaseline $sales,
        private NativeChangeContract $contract
    ) {}

    public function capture(string $epoch, ?array $anchor = null): array
    {
        $this->assertRoot();
        try {
            return DB::transaction(function () use ($epoch, $anchor) {
                $started = DB::selectOne('SELECT timezone(\'UTC\', clock_timestamp()) AS observation_started_at', [], false)->observation_started_at;
                [$boundary, $headers] = $this->context($epoch, $anchor);
                $stored = DB::table(Storage::PAYMENT_MANIFESTS)->where('epoch', $epoch)->first();
                if ($stored) {
                    return $this->inspect($stored, $boundary, $headers);
                }
                return $this->seal($boundary, $headers, $started);
            });
        } catch (QueryException $error) {
            if (!\App\Database\SqlErrors::duplicate($error) ||
                !str_starts_with($error->getSql(), 'insert into ' . DB::getQueryGrammar()->wrapTable(Storage::PAYMENT_MANIFESTS))) {
                throw $error;
            }
            return $this->verify($epoch, $anchor);
        }
    }

    public function verify(string $epoch, ?array $anchor = null): array
    {
        $this->assertRoot();
        return DB::readSnapshot(fn() => $this->verifiedRecords($this->stream->verifiedSnapshot($epoch, $anchor)));
    }

    /** Pages stay private to accounting services inside the verified tenant snapshot. */
    public function verifiedRecords(array $boundary, ?callable $onPage = null): array
    {
        DB::assertReadSnapshot();
        Storage::assertAvailable(true);
        $headers = $this->sales->verifiedRecords($boundary);
        $stored = DB::table(Storage::PAYMENT_MANIFESTS)->where('epoch', $boundary['epoch'])->first();
        if (!$stored) {
            throw new ApiProblem('NATIVE_SALES_PAYMENT_BASELINE_MISSING', 'La época todavía no tiene una línea base de cobros.', 404);
        }
        return $this->inspect($stored, $boundary, $headers, $onPage);
    }

    private function context(string $epoch, ?array $anchor): array
    {
        $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
        Storage::assertAvailable(true);
        return [$boundary, $this->sales->verifiedRecords($boundary)];
    }

    private function seal(array $boundary, array $headers, string $started): array
    {
        $epoch = $boundary['epoch'];
        DB::table(Storage::PAYMENT_MANIFESTS)->insert(['epoch' => $epoch]);
        $manifest = [
            'format' => self::FORMAT, 'epoch' => $epoch, 'scope' => self::SCOPE, 'basis' => 'independent_observation',
            'observation_started_at' => str_replace(' ', 'T', $started) . 'Z',
            'sales_header_baseline_hash' => $headers['manifest_hash'],
            'binding' => $boundary['binding'], 'checkpoint_sequence' => $boundary['sequence'], 'checkpoint_hash' => $boundary['stream_hash'],
            'external_checkpoint_matched_at_capture' => $boundary['external_checkpoint_matched'],
            'record_count' => 0, 'observed_absence_count' => 0, 'pages' => [],
        ];
        foreach ([true, false] as $present) {
            $this->rows($epoch, $present)->chunkById(self::PAGE_SIZE, function ($rows) use ($epoch, $present, &$manifest) {
                $page = count($manifest['pages']) + 1;
                $records = $rows->map(fn($row) => $this->record($row, $present))->all();
                $json = json_encode($records, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if ($page > self::MAX_PAGES || strlen($json) > self::MAX_PAGE_BYTES) {
                    throw new ApiProblem('NATIVE_SALES_PAYMENT_BASELINE_SCOPE', 'La línea base de cobros supera el tamaño admitido.', 413);
                }
                $hash = $this->pageHash($epoch, $page, $records);
                DB::table(Storage::PAYMENT_PAGES)->insert(['epoch' => $epoch, 'page' => $page, 'records' => $json, 'page_hash' => $hash]);
                $count = count($records);
                $manifest['pages'][] = ['page' => $page, 'count' => $count, 'kind' => $present ? 'present' : 'observed_absence', 'hash' => $hash];
                $manifest['record_count'] += $count;
                if (!$present) { $manifest['observed_absence_count'] += $count; }
            }, $present ? 'd.id' : 'h.native_id', 'native_id');
        }
        $hash = H::content($manifest);
        DB::table(Storage::PAYMENT_MANIFESTS)->where('epoch', $epoch)->update([
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'manifest_hash' => $hash,
        ]);
        return $this->summary($manifest, $hash);
    }

    private function rows(string $epoch, bool $present): Builder
    {
        if ($present) {
            $sql = $this->contract->salesPaymentBaselineProjections();
            $rows = DB::table('document_payments as d')->leftJoin('documents as p', 'p.id', '=', 'd.document_id')
                ->leftJoin('accounting_native_capture_heads as h', fn($join) => $join
                    ->on('h.native_id', '=', 'd.id')->where('h.resource_table', 'document_payments')->where('h.epoch', $epoch))
                ->selectRaw('d.id as native_id, COALESCE(h.revision, 0) as revision, ' . $sql['payment'] . ' as body, ' . $sql['parent'] . ' as parent_body');
        } else {
            $rows = DB::table('accounting_native_capture_heads as h')->leftJoin('document_payments as d', 'd.id', '=', 'h.native_id')
                ->where('h.epoch', $epoch)->where('h.resource_table', 'document_payments')->whereNull('d.id')
                ->selectRaw('h.native_id as native_id, h.revision as revision, NULL as body, NULL as parent_body');
        }
        return $rows->leftJoin('accounting_native_outbox as e', fn($join) => $join
            ->on('e.epoch', '=', 'h.epoch')->on('e.resource_table', '=', 'h.resource_table')
            ->on('e.native_id', '=', 'h.native_id')->on('e.revision', '=', 'h.revision'))
            ->addSelect(['e.action as last_action', 'e.body as last_body']);
    }

    private function record(object $row, bool $present): array
    {
        $record = [
            'native_id' => (string) $row->native_id, 'revision' => (string) $row->revision,
            'image' => $this->decodeRow($row->body), 'parent_at_observation' => $this->decodeRow($row->parent_body),
            'last_event_action' => $row->last_action, 'last_event_body_hash' => null,
        ];
        if ((int) $row->revision > 0) {
            $last = $this->decodeRow($row->last_body);
            if (!$last || !property_exists($last, 'after') ||
                ($present && H::content($last->after) !== H::content($record['image']))) {
                throw $this->integrity();
            }
            $record['last_event_body_hash'] = H::content($last);
        }
        $this->assertRecord((object) $record, $present, 0);
        return $record;
    }

    private function decodeRow(?string $body): ?\stdClass
    {
        if ($body === null) { return null; }
        if (strlen($body) > NativeChangeContract::MAX_BYTES) { throw $this->integrity(); }
        $row = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!$row instanceof \stdClass) { throw $this->integrity(); }
        return $row;
    }

    private function assertRecord(mixed $row, bool $present, int $last): void
    {
        if (!$row instanceof \stdClass || !is_string($row->native_id ?? null) || !ctype_digit($row->native_id) ||
            (int) $row->native_id <= $last || !is_string($row->revision ?? null) || !ctype_digit($row->revision) ||
            !property_exists($row, 'image') || !property_exists($row, 'parent_at_observation') ||
            !property_exists($row, 'last_event_action') || !property_exists($row, 'last_event_body_hash')) {
            throw $this->integrity();
        }
        $parent = $row->parent_at_observation;
        $revision = (int) $row->revision;
        if ($present ? (!$row->image instanceof \stdClass || ($row->image->id ?? null) !== $row->native_id ||
            ($parent !== null && (!$parent instanceof \stdClass || ($parent->id ?? null) !== ($row->image->document_id ?? null))))
            : ($row->image !== null || $parent !== null || $revision < 1)) {
            throw $this->integrity();
        }
        if ($revision > 0 ? (!in_array($row->last_event_action, ['insert', 'update', 'delete'], true) ||
            !$this->hash($row->last_event_body_hash) || ($present && $row->last_event_action === 'delete'))
            : ($row->last_event_action !== null || $row->last_event_body_hash !== null)) {
            throw $this->integrity();
        }
    }

    private function inspect(object $row, array $boundary, array $headers, ?callable $onPage = null): array
    {
        $manifest = is_string($row->manifest) ? json_decode($row->manifest, true, 512, JSON_THROW_ON_ERROR) : null;
        if (!is_array($manifest) || ($manifest['format'] ?? null) !== self::FORMAT || ($manifest['epoch'] ?? null) !== $row->epoch ||
            ($manifest['scope'] ?? null) !== self::SCOPE || ($manifest['basis'] ?? null) !== 'independent_observation' ||
            !is_string($manifest['observation_started_at'] ?? null) ||
            ($manifest['sales_header_baseline_hash'] ?? null) !== $headers['manifest_hash'] ||
            !$this->hash($row->manifest_hash) || !hash_equals($row->manifest_hash, H::content($manifest)) ||
            H::content($manifest['binding'] ?? null) !== H::content($boundary['binding']) ||
            !is_int($manifest['checkpoint_sequence'] ?? null) || $manifest['checkpoint_sequence'] < 0 ||
            $manifest['checkpoint_sequence'] > $boundary['sequence'] || !array_key_exists('checkpoint_hash', $manifest) ||
            !is_array($manifest['pages'] ?? null) || count($manifest['pages']) > self::MAX_PAGES) {
            throw $this->integrity();
        }
        $sequence = $manifest['checkpoint_sequence'];
        $hash = $sequence === 0 ? null : DB::table('accounting_native_inbox')->where('epoch', $row->epoch)
            ->where('stream_sequence', $sequence)->value('stream_hash');
        if ($hash !== $manifest['checkpoint_hash'] || ($sequence > 0 && $hash === null)) {
            throw $this->integrity();
        }
        $this->inspectPages($manifest, $onPage);
        return $this->summary($manifest, $row->manifest_hash);
    }

    private function inspectPages(array $manifest, ?callable $onPage): void
    {
        $page = $count = $absences = $last = 0;
        $absent = false;
        $epoch = $manifest['epoch'];
        foreach (DB::table(Storage::PAYMENT_PAGES)->where('epoch', $epoch)->lazyById(8, 'page') as $stored) {
            $descriptor = $manifest['pages'][$page++] ?? null;
            if (!is_string($stored->records) || strlen($stored->records) > self::MAX_PAGE_BYTES) { throw $this->integrity(); }
            $records = json_decode($stored->records, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            $kind = $descriptor['kind'] ?? null;
            if ((int) $stored->page !== $page || ($descriptor['page'] ?? null) !== $page ||
                !in_array($kind, ['present', 'observed_absence'], true) || ($absent && $kind === 'present') ||
                !is_array($records) || count($records) < 1 || count($records) > self::PAGE_SIZE ||
                ($descriptor['count'] ?? null) !== count($records) || ($descriptor['hash'] ?? null) !== $stored->page_hash ||
                !hash_equals($stored->page_hash, $this->pageHash($epoch, $page, $records))) {
                throw $this->integrity();
            }
            if (!$absent && $kind === 'observed_absence') { $absent = true; $last = 0; }
            foreach ($records as $record) {
                $this->assertRecord($record, !$absent, $last);
                $last = (int) $record->native_id;
            }
            $count += count($records);
            if ($absent) { $absences += count($records); }
            if ($onPage !== null) { $onPage($records); }
        }
        if ($page !== count($manifest['pages']) || $count !== ($manifest['record_count'] ?? null) ||
            $absences !== ($manifest['observed_absence_count'] ?? null)) {
            throw $this->integrity();
        }
    }

    private function summary(array $manifest, string $hash): array
    {
        $fields = ['epoch', 'scope', 'basis', 'observation_started_at', 'sales_header_baseline_hash', 'checkpoint_sequence',
            'checkpoint_hash', 'external_checkpoint_matched_at_capture', 'record_count', 'observed_absence_count'];
        $summary = [];
        foreach ($fields as $field) {
            $summary[$field] = $manifest[$field];
        }
        return [...$summary, 'manifest_hash' => $hash, 'page_count' => count($manifest['pages'])];
    }

    private function pageHash(string $epoch, int $page, array $records): string
    {
        return H::content(['format' => self::FORMAT, 'epoch' => $epoch, 'page' => $page, 'records' => $records]);
    }

    private function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
    }

    private function assertRoot(): void
    {
        if (DB::transactionLevel() !== 0) { throw $this->integrity(); }
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_SALES_PAYMENT_BASELINE_INTEGRITY', 'La línea base de cobros no coincide con su evidencia o su época.', 409);
    }
}
