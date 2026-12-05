<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{ReconciliationHash as H, TenantDB as DB};

/** Verifies the native payment chain privately, before any attribution or accounting comparison. */
final class NativePurchasePaymentReplay
{
    public function __construct(private NativeChangeStream $stream, private NativePurchasePaymentBaseline $baseline)
    {
    }

    public function verify(string $epoch, ?array $anchor = null): array
    {
        return DB::readSnapshot(function () use ($epoch, $anchor) {
            $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
            $state = [];
            $baseline = $this->baseline->verifiedRecords($boundary, function (array $rows) use (&$state) {
                foreach ($rows as $row) {
                    $id = $row['payment']['id'];
                    if (isset($state[$id])) { throw $this->integrity(); }
                    if ($row['payment_revision'] > 0 && !isset($row['capture_order'], $row['last_event_hash'])) {
                        throw $this->integrity();
                    }
                    $state[$id] = $this->row($row['payment_revision'], $row['capture_order'], 'present',
                        H::content($row['payment']), $row['last_event_hash']);
                }
            });

            foreach ($this->stream->publishedPurchasePaymentReplay($epoch, $baseline['checkpoint_sequence'], $boundary['sequence']) as $event) {
                $body = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                $order = (int) $event->capture_order;
                if ($event->resource_table === 'purchases') {
                    foreach ($body->cascaded_children->purchase_payments as $image) {
                        if ($image->purchase_id !== (string) $event->native_id) { throw $this->integrity(); }
                        $prior = $state[$image->id] ?? null;
                        if ($prior && $prior['order'] !== null && $prior['order'] >= $order) { continue; }
                        $proved = $prior && $prior['state'] === 'present' && H::content($image) === $prior['image_hash'];
                        $this->save($state, $image->id, $this->row($prior['revision'] ?? 0, $order,
                            $proved ? 'cascade_deletion' : 'unverifiable', null, null));
                    }
                    continue;
                }
                $id = (string) $event->native_id;
                $prior = $state[$id] ?? null;
                $revision = (int) $event->revision;
                $eventHash = H::content($body);
                if ($prior && $prior['order'] !== null && $prior['order'] >= $order) {
                    if ($prior['order'] === $order && $prior['event_hash'] !== $eventHash) { throw $this->integrity(); }
                    continue;
                }
                $contiguous = $revision === ($prior['revision'] ?? 0) + 1;
                $proved = $contiguous && ($event->action === 'insert'
                    ? (!$prior || in_array($prior['state'], ['explicit_deletion', 'cascade_deletion'], true))
                    : ($prior && $prior['state'] === 'present' && H::content($body->before) === $prior['image_hash']));
                $next = !$proved ? 'unverifiable' : ($body->after === null ? 'explicit_deletion' : 'present');
                $this->save($state, $id, $this->row($revision, $order, $next,
                    $next === 'present' ? H::content($body->after) : null, $eventHash));
            }

            ksort($state, SORT_NUMERIC);
            $counts = ['present' => 0, 'explicit_deletion' => 0, 'cascade_deletion' => 0, 'unverifiable' => 0];
            $digest = hash_init('sha256');
            foreach ($state as $id => $row) {
                ++$counts[$row['state']];
                hash_update($digest, H::content(['id' => $id, ...$row]));
            }
            return ['format' => 'accounting.native-purchase-payment-replay.v1', 'epoch' => $epoch,
                'baseline_manifest_hash' => $baseline['manifest_hash'], 'baseline_sequence' => $baseline['checkpoint_sequence'],
                'published_through' => $boundary['sequence'], 'stream_hash' => $boundary['stream_hash'],
                'row_states' => $counts, 'state_hash' => hash_final($digest),
                'transactional_source_boundary' => false, 'financial_effects_evaluated' => false];
        });
    }

    private function row(int $revision, ?int $order, string $state, ?string $image, ?string $event): array
    {
        return ['revision' => $revision, 'order' => $order, 'state' => $state, 'image_hash' => $image, 'event_hash' => $event];
    }

    private function save(array &$state, string $id, array $row): void
    {
        if (!isset($state[$id]) && count($state) >= ReconciliationDataset::MAX_RECORDS) {
            throw new ApiProblem('NATIVE_PURCHASE_PAYMENT_REPLAY_SCOPE', 'La reconstrucción supera el límite de evidencia.', 413);
        }
        $state[$id] = $row;
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_PURCHASE_PAYMENT_REPLAY_INTEGRITY', 'La reconstrucción de pagos de compras no conserva su evidencia.', 409);
    }
}
