<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{ReconciliationHash as H, TenantDB as DB};

final class NativeSalesReplay
{
    public const BASIS = 'baseline_plus_published_events';
    private const MAX_ROWS = 102400;

    public function __construct(private NativeChangeStream $stream, private NativeSalesBaseline $baseline)
    {
    }

    public function verify(string $epoch, ?array $anchor = null): array
    {
        return DB::readSnapshot(fn() => $this->replaySnapshot($epoch, $anchor)['proof']);
    }

    /** Private replay. Callbacks and row digests belong to the current snapshot only. */
    public function replaySnapshot(string $epoch, ?array $anchor = null, ?callable $onEvent = null): array
    {
        DB::assertReadSnapshot();
        $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
        $state = [];
        $awaitingBaseline = 0;
        $baseline = $this->baseline->verifiedRecords($boundary, function (array $rows) use ($epoch, &$state, &$awaitingBaseline) {
            $awaitingBaseline += $this->loadBaselinePage($epoch, $rows, $state);
        });
        $applied = $reflected = 0;
        foreach ($this->stream->publishedSales($epoch, $baseline['checkpoint_sequence'], $boundary['sequence']) as $event) {
            $id = (int) $event->native_id;
            $revision = (int) $event->revision;
            $body = $this->decode($event->body);
            $before = $this->imageHash($body->before);
            $after = $this->imageHash($body->after);
            $prior = $state[$id] ?? ['revision' => 0, 'image_hash' => null, 'published' => true];
            if ($revision <= $prior['revision']) {
                // A writer may have committed before the baseline while its
                // event remained pending. Preserve the event without rewind.
                if ($revision > 1 && $before !== $this->previousImage($epoch, $id, $revision)) { throw $this->integrity(); }
                if ($revision === $prior['revision'] && $after !== $prior['image_hash']) { throw $this->integrity(); }
                ++$reflected;
                $effect = 'included_in_baseline';
            } else {
                if ($revision !== $prior['revision'] + 1 || $before !== $prior['image_hash']) { throw $this->integrity(); }
                $state[$id] = ['revision' => $revision, 'image_hash' => $after, 'published' => true];
                if (count($state) > self::MAX_ROWS) { $this->tooLarge(); }
                ++$applied;
                $effect = 'applied_after_baseline';
            }
            if ($onEvent !== null) { $onEvent($event, $body, $effect); }
        }
        ksort($state, SORT_NUMERIC);
        $digest = hash_init('sha256');
        foreach ($state as $id => $row) {
            hash_update($digest, H::content(['id' => $id, 'revision' => $row['revision'], 'image_hash' => $row['image_hash']]));
        }
        return ['rows' => $state, 'proof' => [
            'format' => 'accounting.native-sales-replay.v1', 'basis' => self::BASIS, 'epoch' => $epoch,
            'baseline_manifest_hash' => $baseline['manifest_hash'], 'baseline_sequence' => $baseline['checkpoint_sequence'],
            'published_through' => $boundary['sequence'], 'stream_hash' => $boundary['stream_hash'],
            'external_checkpoint_matched' => $boundary['external_checkpoint_matched'],
            'rows' => count($state), 'state_hash' => hash_final($digest),
            'applied_events' => $applied, 'already_reflected_events' => $reflected,
            'baseline_revisions_awaiting_publication' => $awaitingBaseline,
            'transactional_source_boundary' => false,
        ]];
    }

    private function loadBaselinePage(string $epoch, array $rows, array &$state): int
    {
        $revised = array_filter($rows, fn($row) => $row->revision !== '0');
        $evidence = $revised ? DB::table('accounting_native_outbox as e')
            ->leftJoin('accounting_native_inbox as i', 'i.event_uuid', '=', 'e.event_uuid')
            ->where('e.epoch', $epoch)->where('e.resource_table', 'documents')
            ->where(function ($query) use ($revised) {
                foreach ($revised as $row) {
                    $query->orWhere(fn($pair) => $pair->where('e.native_id', $row->native_id)->where('e.revision', $row->revision));
                }
            })->get(['e.native_id', 'e.body', 'i.stream_sequence'])->keyBy('native_id') : collect();
        $pending = 0;
        foreach ($rows as $row) {
            $id = (int) $row->native_id;
            $revision = (int) $row->revision;
            if ($id < 1 || (string) $id !== $row->native_id || (string) $revision !== $row->revision || isset($state[$id])) {
                throw $this->integrity();
            }
            $hash = $this->imageHash($row->image);
            $published = true;
            if ($revision > 0) {
                $copy = $evidence->get($id);
                if (!$copy || $this->imageHash($this->decode($copy->body)->after) !== $hash) { throw $this->integrity(); }
                $published = $copy->stream_sequence !== null;
                if (!$published) { ++$pending; }
            }
            $state[$id] = ['revision' => $revision, 'image_hash' => $hash, 'published' => $published];
        }
        return $pending;
    }

    private function previousImage(string $epoch, int $id, int $revision): ?string
    {
        $body = DB::table('accounting_native_inbox')->where('epoch', $epoch)->where('resource_table', 'documents')
            ->where('native_id', $id)->where('revision', $revision - 1)->value('body');
        if (!is_string($body)) { throw $this->integrity(); }
        return $this->imageHash($this->decode($body)->after);
    }

    private function decode(string $body): object
    {
        $value = json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!$value instanceof \stdClass || !property_exists($value, 'before') || !property_exists($value, 'after')) {
            throw $this->integrity();
        }
        return $value;
    }

    private function imageHash(?object $image): ?string
    {
        return $image === null ? null : H::content($image);
    }

    private function tooLarge(): never
    {
        throw new ApiProblem('NATIVE_SALES_REPLAY_SCOPE', 'La reproducción supera el límite de identidades de venta; no se emitió evidencia parcial.', 413);
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_SALES_REPLAY_INTEGRITY', 'Las revisiones publicadas no continúan la evidencia de cabeceras de la línea base.', 409);
    }
}
