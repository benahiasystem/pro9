<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash as H, TenantDB as DB};

/** Checks a sealed opening tuple against the complete published sequence of its native rows. */
final class NativeIgtfJointReplay
{
    private const LIMIT = 1000;

    public function __construct(private NativeIgtfTaxBaseline $baseline)
    {
    }

    public function verify(object $opening, object $tax, string $epoch, int $through, ?array $insertion = null): array
    {
        DB::assertReadSnapshot();
        $initial = $this->baseline->jointEvidence($opening);
        if ($initial['status'] !== 'linked' || count($opening->movements) !== 1 || !isset($opening->movements[0]->id)) {
            return ['status' => 'requires_review', 'reason' => 'opening_links_unverified'];
        }

        $receipt = clone $opening->receipt;
        $application = clone $opening->applications[0];
        $movement = $opening->movements[0];
        $owners = [$receipt->owner->id => $receipt->owner, $application->owner->id => $application->owner];
        $events = $this->events($epoch, $through, $receipt->payment->id, $application->payment->id, $movement->id,
            array_keys($owners), $insertion['capture_order'] ?? null);
        $initialRevision = $insertion === null ? 0 : 1;
        $counts = ['receipt' => 0, 'application' => 0, 'movement' => 0, 'documents' => 0];
        $processed = 0;
        foreach ($events as $event) {
            if (in_array($event->event_uuid, $insertion['seed_events'] ?? [], true)) { continue; }
            if (++$processed > self::LIMIT) {
                throw new ApiProblem('NATIVE_IGTF_REPLAY_LIMIT', 'La secuencia de cobro y tesorería supera el límite de verificación.', 413);
            }
            $beforeAfter = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR);
            if ($event->resource_table === 'documents') {
                $owner = $owners[$event->native_id];
                if ($event->action !== 'update' ||
                    !$this->sameOwner($owner, $beforeAfter->before) || !$this->sameOwner($owner, $beforeAfter->after)) {
                    return $this->review('owner_changed', $event);
                }
                ++$counts['documents'];
                continue;
            }

            if ($event->resource_table === 'global_payments') {
                if ((string) $event->native_id !== $movement->id || $event->action !== 'update' ||
                    $beforeAfter->after->payment_type !== NativePaymentMovement::TYPES['sales'] ||
                    $beforeAfter->after->payment_id !== $receipt->payment->id) {
                    return $this->review('treasury_links_changed', $event);
                }
                if ((int) $event->revision !== $initialRevision + $counts['movement'] + 1 ||
                    H::content($movement) !== H::content($beforeAfter->before)) {
                    return $this->review('treasury_image_gap', $event);
                }
                $movement = $beforeAfter->after;
                ++$counts['movement'];
                continue;
            }

            $isReceipt = (string) $event->native_id === $receipt->payment->id;
            $role = $isReceipt ? 'receipt' : 'application';
            $bound = $isReceipt ? $receipt : $application;
            if ((string) $event->native_id !== $bound->payment->id || $event->action !== 'update' ||
                ($beforeAfter->after->receipt_parent_id ?? null) !== ($isReceipt ? null : $receipt->payment->id)) {
                return $this->review('payment_links_changed', $event);
            }
            if ((int) $event->revision !== $initialRevision + $counts[$role] + 1 ||
                H::content($bound->payment) !== H::content($beforeAfter->before)) {
                return $this->review('payment_image_gap', $event);
            }
            if (!$this->sameOwner($bound->owner, $beforeAfter->payment_parents->before ?? null) ||
                !$this->sameOwner($bound->owner, $beforeAfter->payment_parents->after ?? null)) {
                return $this->review('payment_owner_changed', $event);
            }
            if ($isReceipt && ($bound->payment->calculation_snapshot_sha256 ?? null) !==
                ($beforeAfter->after->calculation_snapshot_sha256 ?? null)) {
                $receipt->tax_base_exact = null;
            }
            $bound->payment = $beforeAfter->after;
            ++$counts[$role];
        }

        $current = (object) ['tax' => $tax, 'receipt' => $receipt, 'applications' => [$application], 'movements' => [$movement]];
        $result = $this->baseline->jointEvidence($current);
        return ['status' => $result['status'] === 'linked' ? 'continuous' : 'requires_review',
            'events' => $counts, 'treasury_state' => $result['treasury_state'],
            'tax_base_exact_preserved' => $result['tax_base_exact_preserved'], 'state_hash' => $result['evidence_hash']];
    }

    private function sameOwner(object $expected, ?object $observed): bool
    {
        return $observed && ($observed->id ?? null) === $expected->id &&
            ($observed->external_id ?? null) === $expected->external_id &&
            ($observed->issuer_number ?? null) === $expected->issuer_number;
    }

    private function review(string $reason, object $event): array
    {
        return ['status' => 'requires_review', 'reason' => $reason, 'event_id' => $event->event_uuid];
    }

    private function events(string $epoch, int $through, string $receipt, string $application, string $movement,
        array $owners, ?string $afterCapture): iterable
    {
        $events = DB::table('accounting_native_inbox')->where('epoch', $epoch)->where('stream_sequence', '<=', $through);
        if ($afterCapture !== null) {
            // The outbox order locates the birth. The inbox sequence still orders the verified revisions.
            $events->whereIn('event_uuid', DB::table('accounting_native_outbox')->where('epoch', $epoch)
                ->where('id', '>', $afterCapture)->select('event_uuid'));
        }
        return $events->where(fn($query) => $query
                ->where(fn($documents) => $documents->where('resource_table', 'documents')->whereIn('native_id', $owners))
                ->orWhere(fn($payments) => $payments->where('resource_table', 'document_payments')->where(fn($linked) => $linked
                    ->whereIn('native_id', [$receipt, $application])
                    ->orWhereRaw("(body::json #>> '{before,receipt_parent_id}') = ? OR (body::json #>> '{after,receipt_parent_id}') = ?", [$receipt, $receipt])))
                ->orWhere(fn($treasury) => $treasury->where('resource_table', 'global_payments')->where(fn($linked) => $linked
                    ->where('native_id', $movement)
                    ->orWhereRaw("(body::json #>> '{before,payment_type}') = ? AND (body::json #>> '{before,payment_id}') IN (?, ?)",
                        [NativePaymentMovement::TYPES['sales'], $receipt, $application])
                    ->orWhereRaw("(body::json #>> '{after,payment_type}') = ? AND (body::json #>> '{after,payment_id}') IN (?, ?)",
                        [NativePaymentMovement::TYPES['sales'], $receipt, $application]))))
            ->lazyById(16, 'stream_sequence')->take(self::LIMIT + 1);
    }
}
