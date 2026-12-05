<?php

namespace Modules\Accounting\Services;

use Illuminate\Database\QueryException;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

/** Independent private observation. A captured review is a reference, not proof of earlier attribution. */
final class NativePurchasePaymentBaseline
{
    public const TABLE = 'accounting_native_purchase_payment_baselines';
    private const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(private NativeChangeStream $stream, private NativeChangeContract $contract)
    {
    }

    public function capture(string $epoch, ?array $anchor = null): array
    {
        $this->requireRoot();
        try {
            return DB::transaction(function () use ($epoch, $anchor) {
                $started = DB::selectOne("SELECT timezone('UTC', clock_timestamp()) AS observation_started_at")->observation_started_at;
                $boundary = $this->boundary($epoch, $anchor);
                $stored = DB::table(self::TABLE)->where('epoch', $epoch)->first();
                if ($stored) { return $this->verifyStored($stored, $boundary); }

                $records = [];
                $bytes = 2;
                foreach ($this->observations($epoch) as $row) {
                    $record = [
                        'payment' => json_decode($row->payment, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
                        'purchase_external_id' => $row->purchase_external_id,
                        'payment_revision' => (int) $row->payment_revision,
                        'capture_order' => $row->capture_order === null ? null : (int) $row->capture_order,
                        'last_event_hash' => $row->event_body === null ? null :
                            H::content(json_decode($row->event_body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)),
                        'review' => $row->claim_event_id === null ? null : [
                            'event_id' => $row->claim_event_id, 'event_hash' => $row->claim_event_hash,
                            'reviewed_purchase_revision' => (int) $row->reviewed_revision,
                        ],
                    ];
                    $bytes += strlen(json_encode($record, JSON_THROW_ON_ERROR)) + 1;
                    if ($bytes > self::MAX_BYTES || count($records) >= ReconciliationDataset::MAX_RECORDS) {
                        throw new ApiProblem('NATIVE_PURCHASE_PAYMENT_BASELINE_SCOPE', 'La línea base supera el límite de evidencia.', 413);
                    }
                    $records[] = $record;
                }
                $manifest = [
                    'format' => 'accounting.native-purchase-payment-baseline.v1', 'epoch' => $epoch,
                    'basis' => 'independent_observation', 'binding' => $boundary['binding'],
                    'observation_started_at' => str_replace(' ', 'T', $started) . 'Z',
                    'checkpoint_sequence' => $boundary['sequence'], 'checkpoint_hash' => $boundary['stream_hash'],
                    'record_count' => count($records), 'records_hash' => H::content($records),
                ];
                $hash = H::content($manifest);
                DB::table(self::TABLE)->insert(['epoch' => $epoch, 'manifest_hash' => $hash,
                    'manifest' => json_encode($manifest, JSON_THROW_ON_ERROR), 'records' => json_encode($records, JSON_THROW_ON_ERROR)]);
                return [...$manifest, 'manifest_hash' => $hash];
            });
        } catch (QueryException $error) {
            if (!\App\Database\SqlErrors::duplicate($error) ||
                !str_starts_with($error->getSql(), 'insert into ' . DB::getQueryGrammar()->wrapTable(self::TABLE))) {
                throw $error;
            }
            return $this->verify($epoch, $anchor);
        }
    }

    public function verify(string $epoch, ?array $anchor = null): array
    {
        $this->requireRoot();
        return DB::readSnapshot(fn() => $this->verifiedRecords($this->boundary($epoch, $anchor)));
    }

    /** Verified observations are available only inside the private tenant snapshot. */
    public function verifiedRecords(array $boundary, ?callable $consume = null): array
    {
        DB::assertReadSnapshot();
        $stored = DB::table(self::TABLE)->where('epoch', $boundary['epoch'])->first();
        if (!$stored) {
            throw new ApiProblem('NATIVE_PURCHASE_PAYMENT_BASELINE_MISSING', 'La época carece de línea base de pagos de compras.', 404);
        }
        return $this->verifyStored($stored, $boundary, $consume);
    }

    private function observations(string $epoch): iterable
    {
        $review = NativeChangeContract::PURCHASE_REVIEW_TABLE;
        yield from DB::table('purchase_payments as d')
            ->leftJoin('purchases as p', 'p.id', '=', 'd.purchase_id')
            ->leftJoin('accounting_native_capture_heads as h', fn($join) => $join
                ->on('h.native_id', '=', 'd.id')->where('h.resource_table', 'purchase_payments')->where('h.epoch', $epoch))
            ->leftJoin('accounting_native_outbox as e', fn($join) => $join
                ->on('e.epoch', '=', 'h.epoch')->on('e.resource_table', '=', 'h.resource_table')
                ->on('e.native_id', '=', 'h.native_id')->on('e.revision', '=', 'h.revision'))
            ->leftJoin($review . ' as review', fn($join) => $join
                ->on('review.native_id', '=', 'p.id')->on('review.native_external_id', '=', 'p.external_id')->where('review.epoch', $epoch))
            ->selectRaw('d.id, ' . $this->contract->purchasePaymentBaselineProjection() . ' as payment,
                p.external_id::text as purchase_external_id, coalesce(h.revision, 0) as payment_revision,
                review.claim_event_id, review.claim_event_hash, review.reviewed_revision, e.id as capture_order, e.body as event_body')
            ->lazyById(128, 'd.id', 'id');
    }

    private function verifyStored(object $stored, array $boundary, ?callable $consume = null): array
    {
        $manifest = json_decode($stored->manifest, true, 512, JSON_THROW_ON_ERROR);
        $records = json_decode($stored->records, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (($manifest['format'] ?? null) !== 'accounting.native-purchase-payment-baseline.v1' ||
            ($manifest['epoch'] ?? null) !== $boundary['epoch'] ||
            H::content($manifest['binding'] ?? null) !== H::content($boundary['binding']) ||
            !is_array($records) || !array_is_list($records) || count($records) !== ($manifest['record_count'] ?? null) ||
            !hash_equals($stored->manifest_hash, H::content($manifest)) ||
            !hash_equals($manifest['records_hash'], H::content($records))) {
            throw new ApiProblem('NATIVE_PURCHASE_PAYMENT_BASELINE_INTEGRITY', 'La línea base de pagos de compras no coincide con su evidencia.', 409);
        }
        $this->stream->verifiedSnapshot($boundary['epoch'], $manifest['checkpoint_sequence'] === 0 ? null :
            ['sequence' => $manifest['checkpoint_sequence'], 'hash' => $manifest['checkpoint_hash']]);
        if ($consume !== null) { $consume($records); }
        return [...$manifest, 'manifest_hash' => $stored->manifest_hash];
    }

    private function boundary(string $epoch, ?array $anchor): array
    {
        $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
        if ($boundary['capture_profile_version'] < NativeChangeContract::PURCHASE_REVIEW_VERSION) {
            throw new ApiProblem('NATIVE_PURCHASE_PAYMENT_BASELINE_PROFILE', 'La época debe capturar acreditaciones de compras.', 409);
        }
        return $boundary;
    }

    private function requireRoot(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new ApiProblem('NATIVE_PURCHASE_PAYMENT_BASELINE_SNAPSHOT', 'La línea base requiere una vista de lectura independiente.', 409);
        }
    }
}
