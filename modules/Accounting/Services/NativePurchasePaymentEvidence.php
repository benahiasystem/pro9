<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeSalesChange};
use Modules\Accounting\Models\PurchaseClaimEvent;
use Modules\Accounting\Support\{NativeChangeContract, NativePaymentMovement, ReconciliationHash as H, TenantDB as DB};
use App\Support\Exact\Decimal as D;

/** Published images of purchase payments authorized by their historical accreditation. */
final class NativePurchasePaymentEvidence
{
    private const FORMAT = 'accounting.native-purchase-payment-evidence.v1';
    public const KIND = 'native_purchase_payment_history';
    private const BASIS = 'review_observed_at_capture';
    private const APPLICATION_REVIEW = NativeSalesPaymentEvidence::APPLICATION_REVIEW;

    public function __construct(private NativeChangeStream $stream, private PurchaseClaimLedger $claims)
    {
    }

    public function seal(array &$records, array $filters, string $sourceCompanyId): ?array
    {
        DB::assertReadSnapshot();
        $epoch = $this->stream->enabledEpoch();
        if ($epoch === null) { return null; }
        $hasBaseline = DB::getSchemaBuilder()->hasTable(NativePurchasePaymentBaseline::TABLE) &&
            DB::table(NativePurchasePaymentBaseline::TABLE)->where('epoch', $epoch)->exists();
        if (!$hasBaseline && !$this->stream->hasPublishedPurchasePayments($epoch, $filters)) { return null; }
        $boundary = $this->stream->verifiedSnapshot($epoch);
        $hasRemovals = DB::getSchemaBuilder()->hasTable(NativePurchasePaymentRemoval::TABLE);
        $cached = [];
        $count = count($records);
        $initialObservations = $hasBaseline
            ? $this->sealBaseline($records, $filters, $boundary, $sourceCompanyId, $cached)
            : [];
        foreach ($this->stream->publishedPurchasePayments($epoch, $boundary['sequence'], $filters) as $event) {
            $body = $this->decode($event->body);
            $isCascade = $event->resource_table === 'purchases';
            $before = $isCascade ? $this->cascadeImages($body, $event) : [$body->before];
            foreach ($before as $image) {
                if (!$image) { continue; }
                $paymentInCut = $this->inside($image->date_of_payment ?? null, $filters);
                if (!$paymentInCut && ($isCascade || $event->action !== 'delete')) { continue; }
                $review = $body->purchase_reviews->before;
                $purchase = $this->ownPurchase($image, $review, $event, $boundary, $sourceCompanyId, $cached);
                $prior = $purchase ? $this->continuousPredecessor($image, $review, $event, $boundary['sequence'], $isCascade) : null;
                $initialMatch = $purchase && !$prior && !$isCascade &&
                    $this->matchesInitialObservation($image, $review, $event, $boundary, $initialObservations);
                if ($prior || $initialMatch) {
                    $treasury = $prior && !$isCascade && $event->action === 'delete'
                        ? $this->purchaseTreasuryReversal($event, $body, $prior, $image, $boundary['sequence']) : null;
                    if ($treasury !== null) { $treasury['claim_event_hash'] = $purchase['claim_hash']; }
                    $application = $hasRemovals && ($prior || $initialMatch) && !$isCascade && $event->action === 'delete'
                        ? $this->documentApplicationReversal($event, $body, $image, $purchase['claim_hash']) : null;
                    if ($paymentInCut || $this->inside($treasury['date'] ?? null, $filters) ||
                        $this->inside($application['date'] ?? null, $filters)) {
                        if ($initialMatch && !$paymentInCut) {
                            $initial = $initialObservations[$image->id];
                            $this->append($records, (object) ['action' => 'baseline'], $image, $purchase,
                                'after', false, baseline: [...$initial['baseline'], 'reversal_date' => $application['date']]);
                        }
                        $this->append($records, $event, $image, $purchase, 'before', $isCascade, $treasury,
                            baselinePredecessor: $initialMatch ? $initialObservations[$image->id]['manifest_hash'] : null,
                            application: $application);
                    }
                }
            }
            $after = $isCascade ? null : $body->after;
            if ($after && $this->inside($after->date_of_payment ?? null, $filters)) {
                $purchase = $this->ownPurchase($after, $body->purchase_reviews->after, $event, $boundary, $sourceCompanyId, $cached);
                if ($purchase) {
                    $movement = $event->action === 'insert' && isset($body->treasury_xid, $body->treasury_purchase_currency)
                        ? $this->stream->treasuryMovementOnPaymentChange($event, $boundary['sequence'], $body->treasury_xid, 'purchases') : null;
                    $treasury = $movement ? NativePaymentMovement::historicalDestination($movement, 'purchases', $after,
                        $body->treasury_purchase_currency) : null;
                    $this->append($records, $event, $after, $purchase, 'after', false, $treasury);
                }
            }
        }
        $added = count($records) - $count;
        if (!$added) { return null; }
        usort($records, fn($a, $b) => strcmp($a['identity'], $b['identity']));
        return $this->summary($added);
    }

    private function sealBaseline(array &$records, array $filters, array $boundary, string $sourceCompanyId, array &$cached): array
    {
        $observations = [];
        $baseline = app(NativePurchasePaymentBaseline::class)->verifiedRecords($boundary,
            function (array $rows) use (&$observations, $filters, $boundary, $sourceCompanyId, &$cached) {
                $context = (object) ['epoch' => $boundary['epoch'], 'resource_table' => 'purchase_payments'];
                foreach ($rows as $row) {
                    if ($row['review'] === null || ($row['payment_revision'] !== 0 &&
                        !$this->inside($row['payment']['date_of_payment'] ?? null, $filters))) { continue; }
                    $payment = json_decode(json_encode($row['payment'], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
                    $review = (object) ['claim_event_id' => $row['review']['event_id'],
                        'claim_event_hash' => $row['review']['event_hash'], 'reviewed_revision' => (string) $row['review']['reviewed_purchase_revision'],
                        'purchase_id' => $payment->purchase_id, 'purchase_external_id' => $row['purchase_external_id']];
                    $purchase = $this->ownPurchase($payment, $review, $context, $boundary, $sourceCompanyId, $cached);
                    if ($purchase !== null) { $observations[] = [$row, $payment, $purchase, $review]; }
                }
            });
        $initialObservations = [];
        foreach ($observations as [$row, $payment, $purchase, $review]) {
            $projection = [
                'baseline_manifest_hash' => $baseline['manifest_hash'],
                'observation_started_at' => $baseline['observation_started_at'],
                'payment_revision' => $row['payment_revision'],
                'claim_event_hash' => $review->claim_event_hash,
            ];
            if ($row['payment_revision'] === 0 && $row['capture_order'] === null && $row['last_event_hash'] === null) {
                $initialObservations[$payment->id] = [
                    'image_hash' => H::content([$payment, $review]),
                    'manifest_hash' => $baseline['manifest_hash'],
                    'baseline' => $projection,
                ];
            }
            if ($this->inside($payment->date_of_payment ?? null, $filters)) {
                $this->append($records, (object) ['action' => 'baseline'], $payment, $purchase,
                    'after', false, baseline: $projection);
            }
        }
        return $initialObservations;
    }

    private function matchesInitialObservation(object $image, object $review, object $event, array $boundary, array $initialObservations): bool
    {
        return (int) $event->revision === 1 && in_array($event->action, ['update', 'delete'], true) &&
            ($initialObservations[$image->id]['image_hash'] ?? null) === H::content([$image, $review]) &&
            !$this->stream->purchasePaymentBefore($boundary['epoch'], $image->id, $event->capture_order) &&
            !$this->stream->interveningPurchaseDeletion($boundary['epoch'], $review->purchase_id, 0, $event->capture_order);
    }

    private function summary(int $count): array
    {
        return ['format' => self::FORMAT, 'basis' => self::BASIS, 'record_count' => $count,
            'history_complete' => false, 'financial_effects_evaluated' => false];
    }

    private function cascadeImages(object $body, object $event): array
    {
        $images = $body->cascaded_children->purchase_payments ?? null;
        if (!is_array($images) || !array_is_list($images)) { throw $this->integrity(); }
        $seen = [];
        foreach ($images as $image) {
            if (!is_object($image) || !$this->nativeId($image->id ?? null) ||
                ($image->purchase_id ?? null) !== (string) $event->native_id || isset($seen[$image->id])) {
                throw $this->integrity();
            }
            $seen[$image->id] = true;
        }
        return $images;
    }

    private function ownPurchase(object $image, ?object $review, object $event, array $boundary, string $sourceCompanyId, array &$cached): ?array
    {
        if (!$review) { return null; }
        $claim = $review->claim_event_id;
        if (!array_key_exists($claim, $cached)) {
            if (count($cached) >= 128) { $cached = []; }
            $cached[$claim] = null;
            // OwnedModel scopes this lookup to the requesting organization and book.
            // The unscoped decision chain is only read to verify an own decision.
            if (PurchaseClaimEvent::whereKey($claim)->exists()) {
                $ledger = $this->claims->state((int) $review->purchase_id);
                $decision = collect($ledger['events'])->firstWhere('id', $claim);
                if (!$decision || $decision['action'] !== 'accredit') { throw $this->integrity(); }
                $proof = $decision['evidence']['native_revision_observation'] ?? [];
                $case = $decision['evidence']['case_snapshot'];
                $book = app(CompanyContext::class);
                if (!in_array($proof['state'] ?? null, ['matched', 'without_revision'], true) ||
                    $case['organization_id'] !== $book->organizationId() || $case['company_id'] !== $book->id()) {
                    throw $this->integrity();
                }
                if ((string) $case['source_company_id'] === $sourceCompanyId) {
                    $cached[$claim] = ['id' => $proof['native_id'], 'external_id' => $proof['native_external_id'],
                        'number' => $case['native_number'], 'epoch' => $proof['epoch'], 'revision' => $proof['revision'],
                        'claim_hash' => $decision['integrity_hash'], 'contract_hash' => $proof['contract_hash']];
                }
            }
        }
        $verified = $cached[$claim];
        if (!$verified) { return null; }
        if (($image->purchase_id ?? null) !== $verified['id'] || $review->purchase_id !== $verified['id'] ||
            $review->purchase_external_id !== $verified['external_id'] || $review->reviewed_revision !== $verified['revision'] ||
            $review->claim_event_hash !== $verified['claim_hash'] || $event->epoch !== $verified['epoch'] ||
            ($event->resource_table === 'purchases' && (int) $review->reviewed_revision >= (int) $event->revision) ||
            $boundary['binding']['contract_hash'] !== $verified['contract_hash']) {
            throw $this->integrity();
        }
        return $verified;
    }

    private function continuousPredecessor(object $image, object $review, object $event, int $through, bool $isCascade): ?object
    {
        $prior = $this->stream->purchasePaymentBefore($event->epoch, $image->id, $event->capture_order);
        if (!$prior || !$prior->stream_sequence || (int) $prior->stream_sequence > $through ||
            (int) $prior->stream_sequence >= (int) $event->stream_sequence ||
            (int) $prior->contract_version !== NativeChangeContract::PURCHASE_REVIEW_VERSION ||
            (!$isCascade && (int) $prior->revision + 1 !== (int) $event->revision)) {
            return null;
        }
        $previous = $this->decode($prior->body);
        return $previous->after !== null && $previous->purchase_reviews->after !== null &&
            H::content($previous->after) === H::content($image) &&
            H::content($previous->purchase_reviews->after) === H::content($review) &&
            !$this->stream->interveningPurchaseDeletion($event->epoch, $review->purchase_id, $prior->id, $event->capture_order)
            ? $prior : null;
    }

    private function purchaseTreasuryReversal(object $event, object $body, object $prior, object $payment, int $through): ?array
    {
        if ($prior->action !== 'insert' || !isset($body->treasury_xid)) { return null; }
        $original = $this->decode($prior->body);
        if (!isset($original->treasury_xid, $original->treasury_purchase_currency)) { return null; }
        $insert = $this->stream->treasuryMovementOnPaymentChange($prior, $through, $original->treasury_xid, 'purchases');
        $update = $this->stream->treasuryMovementOnPaymentChange($event, $through, $body->treasury_xid, 'purchases');
        if (!$insert || !$update || (int) $update->revision !== (int) $insert->revision + 1) { return null; }
        $proof = NativePaymentMovement::historicalDestination($insert, 'purchases', $payment, $original->treasury_purchase_currency);
        $reversal = $this->decode($update->body);
        if (!$proof || H::content($this->decode($insert->body)->after) !== H::content($reversal->before)) { return null; }
        $context = $reversal->after->treasury_context;
        $reversal->after->report_context = json_encode($context, JSON_THROW_ON_ERROR);
        $observed = NativePaymentMovement::inspect([$reversal->after], 'purchases', $payment->payment_method_type_id ?? null,
            $original->treasury_purchase_currency, $payment->date_of_payment);
        $amount = NativeSalesChange::capturedAmounts($payment, ['payment'])['payment'];
        if (($payment->calculation_snapshot_sha256 ?? null) !== null
            && (($payment->calculation_snapshot_version ?? null) !== (string) D::VERSION || $amount['exact'] === null)) {
            return null;
        }
        if ($observed['state'] !== 'reversed' || $amount['recorded'] === null) { return null; }
        $principal = D::of($amount['exact'] ?? $amount['recorded']);
        if (!$principal->isPositive() || !D::of($amount['recorded'])->isEqualTo(D::of(D::represent($principal))) ||
            !NativePaymentMovement::reversalMatches($observed['movement'], D::fraction($principal), ['n' => '0', 'd' => '1'])) {
            return null;
        }
        // Only the reversal snapshot may change within the retained movement.
        $reversalDate = substr($context->reversal->date, 0, 10);
        unset($context->reversal, $reversal->before->treasury_context->reversal, $reversal->after->report_context,
            $reversal->before->report_context_sha256, $reversal->after->report_context_sha256);
        if (H::content($reversal->before) !== H::content($reversal->after)) { return null; }
        return [...$proof, 'event_id' => $update->event_uuid, 'date' => $reversalDate, 'currency' => $original->treasury_purchase_currency];
    }

    private function documentApplicationReversal(object $event, object $body, object $payment, string $claimHash): ?array
    {
        $removal = DB::table(NativePurchasePaymentRemoval::TABLE)->where('event_uuid', $event->event_uuid)->first();
        if (!$removal || !hash_equals($removal->event_body_hash, H::content($body)) ||
            !in_array($removal->currency, ['VES', 'USD'], true) ||
            !$this->inside($removal->effective_date, ['from' => $payment->date_of_payment, 'to' => '9999-12-31'])) {
            return null;
        }
        $amount = NativeSalesChange::capturedAmounts($payment, ['payment'])['payment'];
        if ($amount['recorded'] === null || (($payment->calculation_snapshot_sha256 ?? null) !== null &&
            $amount['exact'] === null)) { return null; }
        $principal = D::of($amount['exact'] ?? $amount['recorded']);
        if (!$principal->isPositive() || !D::of($amount['recorded'])->isEqualTo(D::of(D::represent($principal)))) { return null; }

        return ['event_id' => $event->event_uuid, 'date' => $removal->effective_date,
            'currency' => $removal->currency, 'claim_event_hash' => $claimHash];
    }

    private function append(array &$records, object $event, object $image, array $purchase, string $side, bool $isCascade, ?array $treasury = null, ?array $baseline = null, ?string $baselinePredecessor = null, ?array $application = null): void
    {
        if (count($records) >= ReconciliationDataset::MAX_RECORDS) {
            throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'El historial de pagos de compras supera el límite del corte.', 413);
        }
        $book = app(CompanyContext::class);
        $reference = H::content([$book->organizationId(), $book->id(),
            $baseline['baseline_manifest_hash'] ?? $event->event_uuid, $image->id, $side]);
        $evidence = ['reference' => $reference, 'purchase_id' => $purchase['id'], 'payment_id' => $image->id,
            'payment_date' => $image->date_of_payment,
            'recorded_at_utc' => $baseline['observation_started_at'] ?? (str_replace(' ', 'T', $event->recorded_at) . 'Z'),
            'action' => $event->action, 'side' => $side,
            'origin' => $baseline !== null ? 'baseline_observation' : ($isCascade ? 'purchase_delete' : 'payment_change'),
            'amount' => NativeSalesChange::capturedAmounts($image, ['payment'])['payment']];
        if ($baseline !== null) { $evidence['baseline'] = $baseline; }
        if ($baselinePredecessor !== null) { $evidence['baseline_predecessor_hash'] = $baselinePredecessor; }
        if ($treasury !== null) {
            $evidence[$event->action === 'insert' ? 'treasury_at_payment' : 'treasury_reversal'] = $treasury;
        }
        if ($application !== null) { $evidence['document_application_reversal'] = $application; }
        // A row and its digest contain exactly one authorized image.
        $records[] = ['identity' => self::KIND . ':' . $reference, 'kind' => self::KIND, 'source_kind' => 'purchases',
            'document' => ['native_id' => (int) $purchase['id'], 'source_id' => 'purchases:' . $purchase['id'],
                'source_document_id' => null, 'number' => $purchase['number']],
            'current' => null, 'received' => null,
            'issues' => !$isCascade && $event->action === 'delete' && $treasury === null ? [self::APPLICATION_REVIEW] : [],
            'metrics' => [],
            self::KIND => [...$evidence, 'projection_hash' => H::content($evidence)]];
    }

    public function verifySealed(array $manifest, array $records): void
    {
        $count = 0;
        $initialObservations = [];
        $recoveredObservations = [];
        $outsidePeriodObservations = [];
        $datedRecoveries = [];
        foreach ($records as $record) {
            $evidence = $record[self::KIND] ?? null;
            if ($evidence === null && ($record['kind'] ?? null) !== self::KIND) { continue; }
            if (count($record) !== 11 + (int) array_key_exists('purchase_cash_reversal_comparisons', $record) || !is_array($evidence) || ($record['kind'] ?? null) !== self::KIND ||
                !$this->hex($record['evidence_hash'] ?? null) ||
                ($record['source_kind'] ?? null) !== 'purchases' || $record['metrics'] !== [] ||
                !$this->validReviewState($record, $evidence) ||
                $record['current'] !== null || $record['received'] !== null ||
                !$this->validEvidence($evidence, $manifest['filters'])) {
                throw $this->integrity();
            }
            $document = $record['document'] ?? null;
            if (($record['identity'] ?? null) !== self::KIND . ':' . $evidence['reference'] ||
                !is_array($document) || count($document) !== 4 || !is_string($document['number'] ?? null) ||
                ($document['source_id'] ?? null) !== 'purchases:' . $evidence['purchase_id'] ||
                ($document['native_id'] ?? null) !== (int) $evidence['purchase_id'] ||
                !array_key_exists('source_document_id', $document) || $document['source_document_id'] !== null) {
                throw $this->integrity();
            }
            $manifestHash = $evidence['baseline_predecessor_hash'] ?? $evidence['baseline']['baseline_manifest_hash'] ?? null;
            if ($manifestHash !== null) {
                $observation = H::content([$manifestHash, $evidence['purchase_id'], $evidence['payment_id'],
                    $evidence['payment_date'], $evidence['amount']]);
                if (isset($evidence['baseline_predecessor_hash'])) {
                    $recoveredObservations[$observation] = true;
                    $application = $evidence['document_application_reversal'] ?? null;
                    if ($application !== null) {
                        $datedRecoveries[H::content([$observation, $application['date'], $application['claim_event_hash']])] = true;
                    }
                } elseif ($evidence['baseline']['payment_revision'] === 0) {
                    $initialObservations[$observation] = true;
                    $baselineDate = $evidence['baseline']['reversal_date'] ?? null;
                    if ($baselineDate !== null) {
                        $outsidePeriodObservations[H::content([$observation, $baselineDate, $evidence['baseline']['claim_event_hash']])] = true;
                    }
                }
            }
            ++$count;
        }
        if (array_diff_key($recoveredObservations, $initialObservations) !== [] ||
            array_diff_key($outsidePeriodObservations, $datedRecoveries) !== []) { throw $this->integrity(); }
        $expected = $count ? $this->summary($count) : null;
        if (H::content($manifest['native_purchase_payments'] ?? null) !== H::content($expected)) { throw $this->integrity(); }
    }

    private function validReviewState(array $record, array $evidence): bool
    {
        // Older sealed cuts did not open tasks for an unverified deletion.
        if ($record['issues'] === []) { return $record['task_id'] === null; }
        return $record['issues'] === [self::APPLICATION_REVIEW] && \Illuminate\Support\Str::isUuid($record['task_id'] ?? '') &&
            ($evidence['action'] ?? null) === 'delete' && ($evidence['origin'] ?? null) === 'payment_change' && !array_key_exists('treasury_reversal', $evidence);
    }

    private function validEvidence(array $evidence, array $filters): bool
    {
        $hasTreasury = array_key_exists('treasury_at_payment', $evidence);
        $hasReversal = array_key_exists('treasury_reversal', $evidence);
        $reversal = $evidence['treasury_reversal'] ?? null;
        $reversalDate = is_array($reversal) ? ($reversal['date'] ?? null) : null;
        if (is_array($reversal) && array_key_exists('date', $reversal)) {
            $paymentDate = $evidence['payment_date'] ?? null;
            if (!$this->inside($paymentDate, ['from' => '0001-01-01', 'to' => '9999-12-31']) ||
                !$this->inside($reversalDate, ['from' => $paymentDate, 'to' => '9999-12-31'])) {
                return false;
            }
            unset($reversal['date']);
        }
        $hasApplication = array_key_exists('document_application_reversal', $evidence);
        $application = $evidence['document_application_reversal'] ?? null;
        if ($hasApplication && (!$this->validDocumentApplication($application, $evidence))) { return false; }
        $hasBaseline = array_key_exists('baseline', $evidence);
        $hasBaselinePredecessor = array_key_exists('baseline_predecessor_hash', $evidence);
        if (is_array($reversal) && array_key_exists('currency', $reversal)) {
            if ($reversalDate === null || !in_array($reversal['currency'], ['VES', 'USD'], true)) { return false; }
            unset($reversal['currency']);
        }
        if (is_array($reversal) && array_key_exists('claim_event_hash', $reversal)) {
            if (!$this->hex($reversal['claim_event_hash']) || !isset($evidence['treasury_reversal']['currency'])) { return false; }
            unset($reversal['claim_event_hash']);
        }
        if (count($evidence) !== 10 + (int) $hasTreasury + (int) $hasReversal + (int) $hasApplication + (int) $hasBaseline + (int) $hasBaselinePredecessor || !$this->hex($evidence['reference'] ?? null) || !$this->hex($evidence['projection_hash'] ?? null) ||
            !$this->nativeId($evidence['purchase_id'] ?? null) || !$this->nativeId($evidence['payment_id'] ?? null) ||
            (!$this->inside($evidence['payment_date'] ?? null, $filters) && !$this->inside($reversalDate, $filters) && !$this->inside($application['date'] ?? null, $filters) &&
                !$this->inside($evidence['baseline']['reversal_date'] ?? null, $filters)) ||
            !is_string($evidence['recorded_at_utc'] ?? null) ||
            !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?Z$/D', $evidence['recorded_at_utc']) ||
            !in_array($evidence['action'] ?? null, ['insert', 'update', 'delete', 'baseline'], true) ||
            !in_array($evidence['side'] ?? null, ['before', 'after'], true) ||
            !in_array($evidence['origin'] ?? null, ['payment_change', 'purchase_delete', 'baseline_observation'], true) ||
            $evidence['action'] === 'insert' && $evidence['side'] !== 'after' ||
            $evidence['action'] === 'delete' && $evidence['side'] !== 'before' ||
            $evidence['origin'] === 'purchase_delete' && $evidence['action'] !== 'delete' ||
            ($hasTreasury && ($evidence['action'] !== 'insert' || !NativePaymentMovement::validHistoricalDestination($evidence['treasury_at_payment']))) ||
            ($hasReversal && ($evidence['action'] !== 'delete' || $evidence['origin'] !== 'payment_change'
                || !NativePaymentMovement::validHistoricalDestination($reversal))) ||
            ($evidence['action'] === 'baseline') !== $hasBaseline ||
            ($evidence['origin'] === 'baseline_observation') !== $hasBaseline ||
            ($hasBaseline && ($evidence['side'] !== 'after' || !$this->validBaseline($evidence))) ||
            ($hasBaselinePredecessor && (!$this->hex($evidence['baseline_predecessor_hash']) ||
                $evidence['origin'] !== 'payment_change' || $evidence['side'] !== 'before' ||
                !in_array($evidence['action'], ['update', 'delete'], true) || $hasReversal)) ||
            !$this->validAmount($evidence['amount'] ?? null)) {
            return false;
        }
        $hash = $evidence['projection_hash'];
        unset($evidence['projection_hash']);
        return hash_equals($hash, H::content($evidence));
    }

    private function validDocumentApplication(mixed $application, array $evidence): bool
    {
        return is_array($application) && count($application) === 4 &&
            ($evidence['action'] ?? null) === 'delete' && ($evidence['origin'] ?? null) === 'payment_change' &&
            \Illuminate\Support\Str::isUuid($application['event_id'] ?? '') &&
            $this->hex($application['claim_event_hash'] ?? null) && in_array($application['currency'] ?? null, ['VES', 'USD'], true) &&
            $this->inside($application['date'] ?? null, ['from' => $evidence['payment_date'] ?? '9999-12-31', 'to' => '9999-12-31']);
    }

    private function validBaseline(array $evidence): bool
    {
        $baseline = $evidence['baseline'];
        $dated = is_array($baseline) && array_key_exists('reversal_date', $baseline);
        return is_array($baseline) && count($baseline) === 4 + (int) $dated &&
            (!$dated || (($baseline['payment_revision'] ?? null) === 0 &&
                $this->inside($baseline['reversal_date'], ['from' => $evidence['payment_date'], 'to' => '9999-12-31']))) &&
            $this->hex($baseline['baseline_manifest_hash'] ?? null) && $this->hex($baseline['claim_event_hash'] ?? null) &&
            ($baseline['observation_started_at'] ?? null) === $evidence['recorded_at_utc'] &&
            is_int($baseline['payment_revision'] ?? null) && $baseline['payment_revision'] >= 0;
    }

    private function validAmount(mixed $amount): bool
    {
        if (!is_array($amount) || count($amount) !== 2 ||
            !array_key_exists('recorded', $amount) || !array_key_exists('exact', $amount)) { return false; }
        $recorded = $amount['recorded'];
        $exact = $amount['exact'];
        return ($recorded === null || is_string($recorded) && preg_match('/^-?[0-9]{1,38}(?:\.[0-9]{1,12})?$/D', $recorded)) &&
            ($exact === null || is_array($exact) && count($exact) === 2 &&
                is_string($exact['n'] ?? null) && preg_match('/^-?[0-9]{1,120}$/D', $exact['n']) &&
                is_string($exact['d'] ?? null) && preg_match('/^[1-9][0-9]{0,119}$/D', $exact['d']));
    }

    private function inside(mixed $date, array $filters): bool
    {
        if (!is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) { return false; }
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        return $parsed && $parsed->format('Y-m-d') === $date && $date >= $filters['from'] && $date <= $filters['to'];
    }

    private function nativeId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,9}$/D', $value);
    }

    private function hex(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value);
    }

    private function decode(string $body): object
    {
        return json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_PURCHASE_PAYMENT_EVIDENCE_INTEGRITY', 'El historial de pagos de compras no conserva la acreditación o la imagen publicados.', 409);
    }
}
