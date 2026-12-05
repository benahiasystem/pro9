<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

/** Preserves the fiscal fields missing from the native retention event contract. */
final class NativeRetentionVoucherObservation
{
    public const MANIFESTS = 'accounting_native_retention_observations';
    public const ROWS = 'accounting_native_retention_obs_rows';
    private const FORMAT = 'accounting.native-retention-voucher-observation.v1';

    public function __construct(private NativeChangeContract $contract) {}

    public function capture(array $boundary): array
    {
        DB::assertReadSnapshot();
        $id = (string) Str::uuid();
        DB::table(self::MANIFESTS)->insert(['id' => $id, 'epoch' => $boundary['epoch']]);
        $projection = $this->contract->retentionOpeningProjections()['document_received_retentions'];
        $image = "json_build_object('voucher', $projection, 'voucher_currency', r.currency_type_id::text,
            'voucher_number', r.voucher_number::text, 'voucher_date', r.voucher_date::text,
            'owner_generation', d.external_id::text, 'issuer_number', d.issuer::json ->> 'number',
            'customer_number', d.customer::json ->> 'number', 'customer_id', to_json(d)->>'customer_id',
            'agent_number', r.agent_number::text, 'agent_id', r.agent_id::text, 'subtrahend', r.subtrahend::text)";
        DB::table(self::ROWS)->insertUsing(['observation_id', 'native_id', 'image'],
            DB::table('document_received_retentions as r')->join('documents as d', 'd.id', '=', 'r.document_id')
                ->where('d.document_type_id', '01')->whereIn('r.tax_kind', ['IVA', 'ISLR'])
                ->selectRaw("?::uuid, r.id, $image", [$id]));
        [$count, $hash] = $this->inventory($id, []);
        $manifest = [...$this->identity($id, $boundary), 'count' => $count, 'rows_hash' => $hash];
        $digest = H::content($manifest);
        DB::table(self::MANIFESTS)->where('id', $id)->update([
            'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'manifest_hash' => $digest,
        ]);
        return ['id' => $id, 'manifest_hash' => $digest];
    }

    public function selected(array $boundary, array $reference, array $ids, ?callable $additional = null): array
    {
        DB::assertReadSnapshot();
        $id = $reference['id'];
        $stored = DB::table(self::MANIFESTS)->where('id', $id)->where('epoch', $boundary['epoch'])->first();
        $identity = $this->identity($id, $boundary);
        $manifest = json_decode($stored->manifest ?? 'null', true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) ||
            H::content(array_intersect_key($manifest, $identity)) !== H::content($identity) ||
            !hash_equals($reference['manifest_hash'], (string) $stored->manifest_hash) ||
            !hash_equals($reference['manifest_hash'], H::content($manifest))) {
            throw $this->integrity();
        }
        [$count, $hash, $selected] = $this->inventory($id, $ids, $additional);
        if ($count !== ($manifest['count'] ?? null) || $hash !== ($manifest['rows_hash'] ?? null)) {
            throw $this->integrity();
        }
        return $selected;
    }

    private function identity(string $id, array $boundary): array
    {
        return ['format' => self::FORMAT, 'id' => $id, 'epoch' => $boundary['epoch'],
            'binding' => $boundary['binding'], 'sequence' => $boundary['sequence'], 'stream_hash' => $boundary['stream_hash']];
    }

    private function inventory(string $id, array $ids, ?callable $additional = null): array
    {
        $wanted = array_fill_keys($ids, true);
        $selected = [];
        $digest = hash_init('sha256');
        $count = 0;
        foreach (DB::table(self::ROWS)->where('observation_id', $id)->lazyById(128, 'native_id') as $row) {
            $image = json_decode($row->image, false, 512, JSON_THROW_ON_ERROR);
            if (($image->voucher->id ?? null) !== (string) $row->native_id) { throw $this->integrity(); }
            hash_update($digest, H::content($image));
            ++$count;
            if (isset($wanted[$row->native_id]) || ($additional && $additional($image))) {
                $selected[$row->native_id] = $image;
                if (count($selected) > ReconciliationDataset::MAX_RECORDS) {
                    throw new ApiProblem('RETENTION_HISTORY_TOO_LARGE', 'La historia de retenciones supera el límite del corte.', 413);
                }
            }
        }
        return [$count, hash_final($digest), $selected];
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_RETENTION_VOUCHER_OBSERVATION_INTEGRITY',
            'El inventario de comprobantes de retención difiere del sello fiscal.', 409);
    }
}
