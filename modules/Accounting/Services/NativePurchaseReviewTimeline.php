<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Support\{NativeChangeContract, ReconciliationHash as H, TenantDB as DB};

final class NativePurchaseReviewTimeline
{
    public function __construct(
        private NativeChangeStream $stream,
        private PurchaseClaimLedger $claims
    ) {}

    /** A tenant-level proof. Purchase, claim and book details stay private. */
    public function verify(string $epoch, ?array $anchor = null): array
    {
        return DB::readSnapshot(function () use ($epoch, $anchor) {
            $boundary = $this->stream->verifiedSnapshot($epoch, $anchor);
            $profile = $boundary['capture_profile_version'];
            $events = $linked = $unknown = 0;
            $cached = [];
            $digest = hash_init('sha256');
            foreach ($this->stream->publishedPurchaseReviewContexts($epoch, $boundary['sequence']) as $event) {
                $body = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
                ++$events;
                foreach (['before', 'after'] as $side) {
                    if ($body->$side === null) { continue; }
                    $review = $body->purchase_reviews->$side;
                    if ($review === null) {
                        ++$unknown;
                        continue;
                    }
                    $this->assertReference($event, $review, $cached);
                    ++$linked;
                }
                hash_update($digest, H::content(['event' => $event->event_hash, 'context' => $body->purchase_reviews]));
            }
            return [
                'format' => 'accounting.native-purchase-review-timeline.v1', 'epoch' => $epoch,
                'basis' => 'observed_review_decision_at_capture', 'capture_profile' => $profile,
                'capture_available' => $profile >= NativeChangeContract::PURCHASE_REVIEW_VERSION,
                'published_through' => $boundary['sequence'], 'external_checkpoint_matched' => $boundary['external_checkpoint_matched'],
                'events' => $events, 'verified_references' => $linked, 'unattributed_images' => $unknown,
                'timeline_hash' => hash_final($digest), 'transactional_source_boundary' => false,
                'native_buyer_recorded' => false, 'financial_effects_evaluated' => false,
            ];
        });
    }

    private function assertReference(object $event, object $review, array &$cached): void
    {
        $id = (int) $review->purchase_id;
        if ($id < 1 || (string) $id !== $review->purchase_id) { throw $this->integrity(); }
        if (!isset($cached[$review->claim_event_id])) {
            $events = $this->claims->state($id)['events'];
            $decision = collect($events)->firstWhere('id', $review->claim_event_id);
            if (!$decision || $decision['action'] !== 'accredit') { throw $this->integrity(); }
            $proof = $decision['evidence']['native_revision_observation'] ?? null;
            if (!in_array($proof['state'] ?? null, ['matched', 'without_revision'], true)) { throw $this->integrity(); }
            if (count($cached) >= 128) { $cached = []; }
            $cached[$review->claim_event_id] = [
                'claim_event_hash' => $decision['integrity_hash'], 'purchase_id' => $proof['native_id'],
                'purchase_external_id' => $proof['native_external_id'], 'reviewed_revision' => $proof['revision'],
                'epoch' => $proof['epoch'],
            ];
        }
        $reference = $cached[$review->claim_event_id];
        if ($reference['epoch'] !== $event->epoch ||
            ($event->resource_table === 'purchases' && (int) $review->reviewed_revision >= (int) $event->revision)) {
            throw $this->integrity();
        }
        unset($reference['epoch']);
        foreach ($reference as $field => $value) {
            if ($value !== $review->$field) { throw $this->integrity(); }
        }
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_PURCHASE_REVIEW_CONTEXT_INTEGRITY', 'La referencia a la decisión revisada no coincide con la evidencia conservada.', 409);
    }
}
