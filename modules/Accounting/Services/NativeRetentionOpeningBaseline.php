<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

final class NativeRetentionOpeningBaseline
{
    public const MANIFESTS = 'accounting_native_retention_openings';
    public const ROWS = 'accounting_native_retention_open_rows';
    private const FORMAT = 'accounting.native-retention-opening.v1';
    private const RETENTIONS = 'document_received_retentions';

    public function __construct(private NativeChangeContract $contract) {}

    /** Called within activation while both source tables are locked. */
    public function capture(string $epoch, array $binding): array
    {
        DB::assertReadSnapshot();
        DB::table(self::MANIFESTS)->insert(['epoch' => $epoch]);
        $projections = $this->contract->retentionOpeningProjections();
        $vouchers = DB::table(self::RETENTIONS . ' as r')->whereIn('r.tax_kind', ['IVA', 'ISLR']);
        DB::table(self::ROWS)->insertUsing(['epoch', 'resource', 'native_id', 'image'],
            (clone $vouchers)->selectRaw("?::uuid, ?, r.id, {$projections[self::RETENTIONS]}", [$epoch, self::RETENTIONS]));
        DB::table(self::ROWS)->insertUsing(['epoch', 'resource', 'native_id', 'image'],
            DB::table('documents as d')->whereIn('d.id', $vouchers->select('r.document_id'))
                ->selectRaw("?::uuid, 'documents', d.id, {$projections['documents']}", [$epoch]));
        [$count, $rowsHash] = $this->inventory($epoch);
        $manifest = ['format' => self::FORMAT, 'epoch' => $epoch, 'binding' => $binding,
            'checkpoint_sequence' => 0, 'row_count' => $count, 'rows_hash' => $rowsHash];
        $hash = H::content($manifest);
        DB::table(self::MANIFESTS)->where('epoch', $epoch)->update([
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'manifest_hash' => $hash,
        ]);
        return ['manifest_hash' => $hash, 'row_count' => $count];
    }

    public function selected(array $boundary, array $ids = []): ?array
    {
        DB::assertReadSnapshot();
        $epoch = $boundary['epoch'];
        $stored = DB::table(self::MANIFESTS)->where('epoch', $epoch)->first();
        if (!$stored) { return null; }
        $manifest = json_decode($stored->manifest ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if (($manifest['format'] ?? null) !== self::FORMAT || ($manifest['epoch'] ?? null) !== $epoch ||
            ($manifest['checkpoint_sequence'] ?? null) !== 0 ||
            H::content($manifest['binding'] ?? null) !== H::content($boundary['binding']) ||
            !hash_equals((string) $stored->manifest_hash, H::content($manifest))) {
            throw $this->integrity();
        }
        [$count, $rowsHash, $selected] = $this->inventory($epoch, $ids);
        if ($count !== $manifest['row_count'] || $rowsHash !== $manifest['rows_hash']) { throw $this->integrity(); }
        return ['manifest_hash' => $stored->manifest_hash, 'rows' => $selected];
    }

    public function requireSelected(array $boundary, string $hash, array $ids): array
    {
        $baseline = $this->selected($boundary, $ids);
        if (!$baseline || !hash_equals($hash, $baseline['manifest_hash'])) { throw $this->integrity(); }
        return $baseline['rows'];
    }

    private function inventory(string $epoch, array $ids = []): array
    {
        $count = 0;
        $selected = [];
        $digest = hash_init('sha256');
        foreach (['documents', self::RETENTIONS] as $resource) {
            $wanted = array_fill_keys($ids[$resource] ?? [], true);
            foreach (DB::table(self::ROWS)->where('epoch', $epoch)->where('resource', $resource)
                ->lazyById(128, 'native_id') as $row) {
                $image = json_decode($row->image, false, 512, JSON_THROW_ON_ERROR);
                if (!$image instanceof \stdClass || ($image->id ?? null) !== (string) $row->native_id) {
                    throw $this->integrity();
                }
                hash_update($digest, H::content([$resource, $image]));
                ++$count;
                if (isset($wanted[$row->native_id])) { $selected[$resource][$row->native_id] = $image; }
            }
        }
        return [$count, hash_final($digest), $selected];
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_RETENTION_OPENING_INTEGRITY', 'La línea base de retenciones difiere de la evidencia sellada.', 409);
    }
}
