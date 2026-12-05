<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{ReconciliationHash as H, TenantDB as DB};

/** Reproduces native row evidence without assigning amounts to a book or a cash movement. */
final class NativeSalesPaymentReplay
{
    private const MAX_ROWS = 102400;

    public function __construct(private NativeChangeStream $stream, private NativeSalesPaymentBaseline $baseline)
    {
    }

    public function verify(string $epoch, ?array $anchor = null): array
    {
        return DB::readSnapshot(function () use ($epoch, $anchor) {
            $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
            $state = [];
            $baseline = $this->baseline->verifiedRecords($boundary, function (array $rows) use ($epoch, &$state) {
                $this->load($epoch, $rows, $state);
            });
            $applied = $reflected = $cascadeChanges = 0;
            foreach ($this->stream->publishedSalesPaymentReplay($epoch, $baseline['checkpoint_sequence'], $boundary['sequence']) as $event) {
                $body = $this->decode($event->body);
                if ($event->resource_table === 'documents') {
                    $cascadeChanges += $this->cascade($event, $body, $baseline['checkpoint_sequence'], $state);
                } elseif ($this->change($event, $body, $state)) {
                    ++$applied;
                } else {
                    ++$reflected;
                }
            }
            ksort($state, SORT_NUMERIC);
            $hash = hash_init('sha256');
            $counts = ['present' => 0, 'observed_absence' => 0, 'explicit_deletion' => 0, 'cascade_deletion' => 0, 'unverifiable' => 0];
            foreach ($state as $id => $row) {
                ++$counts[$row['state']];
                hash_update($hash, H::content(['id' => $id, ...$row]));
            }
            return [
                'format' => 'accounting.native-sales-payment-replay.v1', 'epoch' => $epoch,
                'baseline_manifest_hash' => $baseline['manifest_hash'], 'baseline_sequence' => $baseline['checkpoint_sequence'],
                'published_through' => $boundary['sequence'], 'stream_hash' => $boundary['stream_hash'],
                'external_checkpoint_matched' => $boundary['external_checkpoint_matched'],
                'row_states' => $counts, 'state_hash' => hash_final($hash), 'applied_child_events' => $applied,
                'already_observed_child_events' => $reflected, 'proved_cascade_transitions' => $cascadeChanges,
                'transactional_source_boundary' => false,
            ];
        });
    }

    private function load(string $epoch, array $rows, array &$state): void
    {
        $revised = array_filter($rows, fn($row) => $row->revision !== '0');
        $events = $revised ? DB::table('accounting_native_outbox')->where('epoch', $epoch)
            ->where('resource_table', 'document_payments')->where(function ($query) use ($revised) {
                foreach ($revised as $row) {
                    $query->orWhere(fn($pair) => $pair->where('native_id', $row->native_id)->where('revision', $row->revision));
                }
            })->get(['id', 'native_id', 'body'])->keyBy('native_id') : collect();
        foreach ($rows as $row) {
            $id = $this->id($row->native_id);
            if (isset($state[$id])) { throw $this->integrity(); }
            $image = $row->image;
            $status = 'present';
            if ($row->image === null) {
                $status = $row->last_event_action === 'delete' ? 'explicit_deletion' : 'observed_absence';
            }
            $order = null;
            if ($row->revision !== '0') {
                $event = $events->get($id);
                if (!$event || H::content($body = $this->decode($event->body)) !== $row->last_event_body_hash) {
                    throw $this->integrity();
                }
                $order = $this->id((string) $event->id);
                // A retained after image may corroborate an observed absence
                // through a matching parent event. It carries no active effect.
                if ($status === 'observed_absence') { $image = $body->after; }
            }
            $state[$id] = $this->row((int) $row->revision, $order, $status, $image, $row->last_event_body_hash);
        }
    }

    private function change(object $event, object $body, array &$state): bool
    {
        $id = $this->id((string) $event->native_id);
        $revision = $this->id((string) $event->revision);
        $order = $this->id((string) $event->capture_order);
        $prior = $state[$id] ?? null;
        $previousRevision = $prior['revision'] ?? 0;
        $eventHash = H::content($body);
        if ($revision <= $previousRevision) {
            if ($revision === $previousRevision && $prior['last_child_event_hash'] !== $eventHash) {
                throw $this->integrity();
            }
            return false;
        }

        if ($revision !== $previousRevision + 1 || (($prior['capture_order'] ?? null) !== null && $order <= $prior['capture_order'])) {
            throw $this->integrity();
        }
        $beforeMatches = $prior && $prior['state'] === 'present' && $this->imageHash($body->before) === $prior['image_hash'];
        if ($event->action === 'insert') {
            $proved = $prior === null || in_array($prior['state'], ['cascade_deletion', 'explicit_deletion', 'observed_absence', 'unverifiable'], true);
        } else {
            $proved = $beforeMatches;
        }
        $status = $proved ? ($body->after === null ? 'explicit_deletion' : 'present') : 'unverifiable';
        $this->save($state, $id, $this->row($revision, $order, $status, $proved ? $body->after : null, $eventHash));
        return true;
    }

    private function cascade(object $event, object $body, int $baselineSequence, array &$state): int
    {
        $order = $this->id((string) $event->capture_order);
        $precedesBaseline = (int) $event->stream_sequence <= $baselineSequence;
        $children = $body->cascaded_children->document_payments ?? null;
        if (!is_array($children)) { throw $this->integrity(); }
        $parent = (string) $event->native_id;
        $changed = 0;
        $seen = [];
        foreach ($children as $payment) {
            if (!$payment instanceof \stdClass || ($payment->document_id ?? null) !== $parent || !is_string($payment->id ?? null)) {
                throw $this->integrity();
            }
            $id = $this->id($payment->id);
            if (isset($seen[$id])) { throw $this->integrity(); }
            $seen[$id] = true;
            $prior = $state[$id] ?? null;
            if (!$prior) {
                // No observed row or revision establishes the initial generation.
                $this->save($state, $id, $this->row(0, $order, 'unverifiable', null, null));
                continue;
            }
            if (($prior['capture_order'] !== null && $prior['capture_order'] >= $order) ||
                !in_array($prior['state'], ['present', 'observed_absence'], true) ||
                ($precedesBaseline && $prior['state'] === 'present')) {
                continue;
            }
            if ($prior['image_hash'] !== $this->imageHash($payment) || $prior['parent_native_id'] !== $parent) {
                continue;
            }
            $prior['capture_order'] = $order;
            $prior['state'] = 'cascade_deletion';
            $prior['image_hash'] = null;
            $prior['parent_native_id'] = null;
            $state[$id] = $prior;
            ++$changed;
        }
        return $changed;
    }

    private function row(int $revision, ?int $order, string $state, ?object $image, ?string $lastChild): array
    {
        return ['revision' => $revision, 'capture_order' => $order, 'state' => $state,
            'image_hash' => $this->imageHash($image), 'parent_native_id' => $image->document_id ?? null, 'last_child_event_hash' => $lastChild];
    }

    private function save(array &$state, int $id, array $row): void
    {
        $state[$id] = $row;
        if (count($state) > self::MAX_ROWS) {
            throw new ApiProblem('NATIVE_SALES_PAYMENT_REPLAY_SCOPE', 'La reproducción supera el límite de identidades de cobro.', 413);
        }
    }

    private function decode(string $raw): \stdClass
    {
        $body = json_decode($raw, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!$body instanceof \stdClass || !property_exists($body, 'before') || !property_exists($body, 'after')) {
            throw $this->integrity();
        }
        return $body;
    }

    private function imageHash(?object $image): ?string
    {
        return $image === null ? null : H::content($image);
    }

    private function id(string $value): int
    {
        $id = (int) $value;
        if ($id < 1 || (string) $id !== $value) { throw $this->integrity(); }
        return $id;
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_SALES_PAYMENT_REPLAY_INTEGRITY', 'Las revisiones publicadas no continúan la evidencia de la línea base de cobros.', 409);
    }
}
