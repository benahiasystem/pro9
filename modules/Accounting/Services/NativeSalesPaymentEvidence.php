<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, NativeDocumentAttribution as Attribution, NativeSalesChange};
use Modules\Accounting\Support\{NativeChangeContract, NativePaymentMovement, ReconciliationHash as H, TenantDB as DB};

/** Historical payment images attributed to the document generation recorded in the journal. */
final class NativeSalesPaymentEvidence
{
    public const KIND = 'native_sales_payment_history';
    public const APPLICATION_REVIEW = 'native_application_reversal_requires_review';
    private const CASCADE_FORMAT = 'accounting.native-sales-payment-cascades.v1';
    private const CHANGE_FORMAT = 'accounting.native-sales-payment-changes.v1';
    private const AMOUNTS = ['payment', 'original_amount', 'tax_amount', 'change', 'exchange_rate'];

    public function __construct(private NativeChangeStream $stream)
    {
    }

    /** The caller verifies the stream through this sequence in the same read snapshot. */
    public function seal(array &$records, string $epoch, int $through, array $filters, string $taxId, array $ambiguous): array
    {
        DB::assertReadSnapshot();
        $summary = [];
        $cascades = $this->sealCascades($records, $epoch, $through, $filters, $taxId, $ambiguous);
        if ($cascades > 0) {
            $summary['cascade_payments'] = ['format' => self::CASCADE_FORMAT, 'record_count' => $cascades];
        }
        $changes = $this->sealChanges($records, $epoch, $through, $filters, $taxId, $ambiguous);
        if ($changes > 0) {
            $summary['payment_changes'] = ['format' => self::CHANGE_FORMAT, 'record_count' => $changes];
        }
        return $summary;
    }

    private function sealCascades(array &$records, string $epoch, int $through, array $filters, string $taxId, array $ambiguous): int
    {
        $count = 0;
        foreach ($this->stream->publishedSalesPaymentCascades($epoch, $through) as $event) {
            $body = $this->decode($event->body);
            $parent = $body->before;
            $id = (string) $event->native_id;
            $generation = $this->attributedGeneration($parent, $taxId, $ambiguous);
            if (!$generation || $this->stream->observedCascadeParentChange($epoch, $id, $event->capture_order)) {
                continue;
            }
            $payments = $body->cascaded_children->document_payments ?? null;
            if ($payments === null) {
                continue;
            }
            if (!is_array($payments) || ($parent->id ?? null) !== $id) {
                throw $this->integrity();
            }
            $seen = [];
            foreach ($payments as $payment) {
                $paymentId = $payment->id ?? null;
                if (!$payment instanceof \stdClass || !$this->nativeId($paymentId) ||
                    ($payment->document_id ?? null) !== $id || isset($seen[$paymentId])) {
                    throw $this->integrity();
                }
                $seen[$paymentId] = true;
                if ($this->inRange($payment->date_of_payment ?? null, $filters) &&
                    $this->provesCascade($epoch, $through, $event->capture_order, $parent, $payment, $generation, $taxId, $ambiguous)) {
                    $this->append($records, $event, $parent, $payment, $generation);
                    ++$count;
                }
            }
        }
        return $count;
    }

    private function provesCascade(string $epoch, int $through, int|string $captureOrder, object $parent, object $payment, string $generation, string $taxId, array $ambiguous): bool
    {
        $proof = null;
        foreach ($this->stream->paymentRevisionsBeforeCascade($epoch, $payment->id, $captureOrder) as $revision) {
            if ((int) $revision->contract_version !== NativeChangeContract::PAYMENT_CONTEXT_VERSION ||
                $revision->stream_sequence === null || (int) $revision->stream_sequence > $through) {
                $proof = null;
                continue;
            }
            [, $proof] = $this->paymentOwnership($revision, $this->decode($revision->body), $taxId, $ambiguous, $proof);
        }
        return $proof && $proof['parent'] === $parent->id && $proof['generation'] === $generation &&
            $proof['image'] === H::content($payment);
    }

    private function sealChanges(array &$records, string $epoch, int $through, array $filters, string $taxId, array $ambiguous): int
    {
        $count = 0;
        $previous = null;
        foreach ($this->stream->publishedSalesPaymentChanges($epoch, $through) as $event) {
            $body = $this->decode($event->body);
            [$before, $previous] = $this->paymentOwnership($event, $body, $taxId, $ambiguous, $previous);
            if ($previous && $event->action === 'insert') {
                $previous['original_treasury'] = $this->receiptTreasury($event, $body, $through);
            }
            if ($before && $this->inRange($body->before->date_of_payment ?? null, $filters)) {
                $this->append($records, $event, $body->payment_parents->before, $body->before, $before, 'before');
                ++$count;
            }
            $reversal = $event->action === 'update' && empty($body->before->reversed_at) && !empty($body->after->reversed_at);
            if ($previous && ($this->inRange($body->after->date_of_payment ?? null, $filters) ||
                ($reversal && $this->inRange(substr($body->after->reversed_at, 0, 10), $filters)))) {
                $treasury = $event->action === 'insert' || $reversal ? ($previous['original_treasury'] ?? null) : null;
                if ($reversal && $treasury !== null && !$this->stream->salesTreasuryUnchangedAtReversal($event, $treasury)) {
                    $treasury = null;
                }
                $application = $reversal && $before === $previous['generation'] &&
                    $body->payment_parents->before->id === $body->payment_parents->after->id &&
                    $body->before->date_of_payment === $body->after->date_of_payment
                    ? $this->verifiedDocumentApplication($event, $body, $epoch, $taxId, $filters)
                    : null;
                $this->append($records, $event, $body->payment_parents->after, $body->after,
                    $previous['generation'], 'after', $treasury, $application);
                ++$count;
            }
        }
        return $count;
    }

    private function paymentOwnership(object $event, object $body, string $taxId, array $ambiguous, ?array $previous): array
    {
        $before = $body->payment_parents->before;
        $after = $body->payment_parents->after;
        $beforeGeneration = $this->attributedGeneration($before, $taxId, $ambiguous);
        $afterGeneration = $this->attributedGeneration($after, $taxId, $ambiguous);
        $provedBefore = $beforeGeneration && $previous &&
            (string) $event->native_id === $previous['id'] && (int) $event->revision === $previous['revision'] + 1 &&
            $before->id === $previous['parent'] && $beforeGeneration === $previous['generation'] &&
            H::content($body->before) === $previous['image'];
        // A break in ownership leaves both sides unproved until a new insert.
        $provedAfter = $afterGeneration && ($event->action === 'insert' || $provedBefore);
        $originalTreasury = $previous['original_treasury'] ?? null;
        if ($originalTreasury && (!$provedBefore || $afterGeneration !== $beforeGeneration ||
            ($after->id ?? null) !== ($before->id ?? null) || !$this->sameTreasuryInputs($body->before, $body->after))) {
            $originalTreasury = null;
        }
        return [$provedBefore ? $beforeGeneration : null, $provedAfter ? [
            'id' => (string) $event->native_id, 'revision' => (int) $event->revision,
            'parent' => $after->id, 'generation' => $afterGeneration, 'image' => H::content($body->after),
            'original_treasury' => $originalTreasury,
        ] : null];
    }

    private function sameTreasuryInputs(object $before, ?object $after): bool
    {
        if (!$after) { return false; }
        foreach (['date_of_payment', 'currency_type_id', 'payment_method_type_id', 'receipt_parent_id',
            'payment_method_snapshot_sha256', 'calculation_snapshot_sha256', 'fiscal_context_sha256', ...self::AMOUNTS] as $field) {
            if (($before->$field ?? null) !== ($after->$field ?? null)) { return false; }
        }
        return true;
    }

    private function attributedGeneration(?object $parent, string $taxId, array $ambiguous): ?string
    {
        $id = $parent->id ?? null;
        $generation = NativeSalesChange::generation($parent->external_id ?? null);
        if (!$this->nativeId($id) || !$generation || isset($ambiguous[$id . ':' . $generation]) ||
            Attribution::canonicalTaxId($parent->issuer_number ?? null) !== $taxId) {
            return null;
        }
        return $generation;
    }

    private function verifiedDocumentApplication(object $event, object $body, string $epoch, string $taxId, array $filters): ?array
    {
        $payment = $body->after;
        $parent = $body->payment_parents->after;
        $date = substr($payment->reversed_at, 0, 10);
        if (!$this->inRange($date, $filters) || $date < $payment->date_of_payment) { return null; }
        $current = app(SabSourceReader::class)->attributedSalesQuery()->where('id', $parent->id)
            ->first(['external_id', 'currency_type_id']);
        if (!$current || NativeSalesChange::generation($current->external_id) !== NativeSalesChange::generation($parent->external_id) ||
            !in_array($current->currency_type_id, ['VES', 'USD'], true) ||
            Attribution::canonicalTaxId($parent->issuer_number ?? null) !== $taxId ||
            $this->stream->salesParentChangedAfterPayment($epoch, $parent->id, $event->event_uuid)) {
            return null;
        }
        $amount = $this->capturedApplication($payment);
        if ($amount === null || $this->capturedApplication($body->before) !== $amount) { return null; }

        return ['date' => $date, 'currency' => $current->currency_type_id, 'amount' => $amount];
    }

    private function capturedApplication(object $payment): ?array
    {
        $captured = NativeSalesChange::capturedAmounts($payment, ['payment'])['payment'];
        return ($payment->calculation_snapshot_sha256 ?? null) !== null && $captured['exact'] === null
            ? null : $this->applicationAmount($captured);
    }

    private function applicationAmount(array $captured): ?array
    {
        try {
            $amount = D::of($captured['exact'] ?? $captured['recorded']);
            return $amount->isPositive() && D::of($captured['recorded'])->isEqualTo(D::of(D::represent($amount)))
                ? D::fraction($amount) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function applicationMetrics(array $payment): array
    {
        $reversal = $payment['document_application_reversal'] ?? null;
        return $reversal === null ? [] : [[
            'scope' => 'native_application_reversals', 'basis' => 'reversal_date',
            'date' => $reversal['date'], 'currency' => $reversal['currency'], 'source_kind' => 'sales',
            'type' => 'receipt', 'state' => 'reversal', 'side' => 'source',
            'amounts' => ['applied' => D::fraction(D::of($reversal['amount'])->negated())],
        ]];
    }

    private function validDocumentApplication(array $payment, array $filters): bool
    {
        if (!array_key_exists('document_application_reversal', $payment)) { return true; }
        $reversal = $payment['document_application_reversal'];
        if (!is_array($reversal) || count($reversal) !== 3 ||
            ($payment['change']['action'] ?? null) !== 'update' || ($payment['change']['side'] ?? null) !== 'after' ||
            ($reversal['date'] ?? null) !== substr($payment['reversed_at'] ?? '', 0, 10) ||
            !$this->inRange($reversal['date'], $filters) || $reversal['date'] < $payment['payment_date'] ||
            !in_array($reversal['currency'] ?? null, ['VES', 'USD'], true)) {
            return false;
        }
        $amount = $this->applicationAmount($payment['amounts']['payment']);
        return $amount !== null && H::content($amount) === H::content($reversal['amount'] ?? null);
    }

    private function receiptTreasury(object $event, object $body, int $through): ?array
    {
        if (!isset($body->treasury_xid) || !empty($body->after->receipt_parent_id)
            || ($body->treasury_receipt_derived ?? null) !== false) {
            return null;
        }
        $movement = $this->stream->treasuryMovementOnPaymentChange($event, $through, $body->treasury_xid, 'sales');
        return $movement ? NativePaymentMovement::historicalDestination($movement, 'sales', $body->after,
            $body->after->currency_type_id ?? null) : null;
    }

    private function append(array &$records, object $event, object $parent, object $payment, string $generation, ?string $side = null, ?array $treasury = null, ?array $application = null): void
    {
        if (count($records) >= ReconciliationDataset::MAX_RECORDS) {
            throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'Los cobros históricos superan el límite del corte. Selecciona un intervalo menor.', 413);
        }
        $id = $parent->id;
        $number = trim(($parent->series ?? '') . '-' . ($parent->number ?? ''), '-');
        $image = [
            'parent_id' => $id,
            'parent_generation' => $generation,
            'payment_id' => $payment->id,
            'event_id' => $event->event_uuid,
            'recorded_at_utc' => str_replace(' ', 'T', $event->recorded_at) . 'Z',
            'payment_date' => $payment->date_of_payment,
            'currency' => $payment->currency_type_id ?? null,
            'reversed_at' => $payment->reversed_at ?? null,
            'amounts' => NativeSalesChange::capturedAmounts($payment, self::AMOUNTS),
        ];
        if ($side !== null) {
            $image['change'] = ['action' => $event->action, 'side' => $side];
        }
        if ($treasury !== null) {
            $image[$event->action === 'insert' ? 'treasury_at_receipt' : 'original_treasury_on_reversal'] = $treasury;
        }
        if ($application !== null) { $image['document_application_reversal'] = $application; }
        $records[] = [
            'identity' => self::KIND . ':' . $event->event_uuid . ':' . $payment->id . ($side !== null ? ':' . $side : ''),
            'kind' => self::KIND,
            'source_kind' => 'sales',
            'document' => [
                ...((string) (int) $id === $id ? ['native_id' => (int) $id] : []), 'source_id' => 'documents:' . $id,
                'source_document_id' => null, 'number' => $number, 'applied_revision' => null,
                'source_version_id' => null, 'status' => null,
            ],
            'current' => null,
            'received' => null,
            'issues' => $application === null ? [] : [self::APPLICATION_REVIEW],
            'metrics' => $this->applicationMetrics($image),
            // For a transfer, never publish a digest of the other book's side.
            self::KIND => [...$image, 'event_hash' => $side === null ? $event->event_hash : H::content($image)],
        ];
    }

    private function decode(string $body): object
    {
        return json_decode($body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    public function verifySealed(array $manifest, array $records): void
    {
        $summaries = $manifest['native_sales_replay'] ?? [];
        $counts = ['cascade_payments' => 0, 'payment_changes' => 0];
        foreach ($records as $record) {
            $payment = $record[self::KIND] ?? null;
            if ($payment === null && $record['kind'] !== self::KIND) {
                continue;
            }
            $change = is_array($payment) ? ($payment['change'] ?? null) : null;
            $category = $change === null ? 'cascade_payments' : 'payment_changes';
            if (!is_array($summaries[$category] ?? null) || $record['kind'] !== self::KIND || $record['source_kind'] !== 'sales' ||
                !is_array($payment) || $record['current'] !== null || $record['received'] !== null ||
                ($record['issues'] !== [] && (!isset($payment['document_application_reversal']) ||
                    $record['issues'] !== [self::APPLICATION_REVIEW])) ||
                ($record['document']['source_document_id'] ?? null) !== null ||
                !$this->nativeId($payment['parent_id'] ?? null) ||
                (isset($record['document']['native_id']) && (string) $record['document']['native_id'] !== $payment['parent_id']) ||
                ($record['document']['source_id'] ?? null) !== 'documents:' . $payment['parent_id'] ||
                !$this->nativeId($payment['payment_id'] ?? null) || !Str::isUuid($payment['event_id'] ?? '') ||
                !$this->validChange($payment) ||
                (array_key_exists('treasury_at_receipt', $payment) && (($change['action'] ?? null) !== 'insert'
                    || !NativePaymentMovement::validHistoricalDestination($payment['treasury_at_receipt']))) ||
                (array_key_exists('original_treasury_on_reversal', $payment) && (($change['action'] ?? null) !== 'update'
                    || ($change['side'] ?? null) !== 'after' || empty($payment['reversed_at'])
                    || !NativePaymentMovement::validHistoricalDestination($payment['original_treasury_on_reversal']))) ||
                $record['identity'] !== self::KIND . ':' . $payment['event_id'] . ':' . $payment['payment_id'] . ($change === null ? '' : ':' . $change['side']) ||
                !$this->hash($payment['parent_generation'] ?? null) || !$this->hash($payment['event_hash'] ?? null) ||
                !is_string($payment['recorded_at_utc'] ?? null) ||
                !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?Z$/D', $payment['recorded_at_utc']) ||
                (($payment['currency'] ?? null) !== null &&
                    (!is_string($payment['currency']) || !preg_match('/^[A-Z0-9]{1,8}$/D', $payment['currency']))) ||
                (($payment['reversed_at'] ?? null) !== null &&
                    (!is_string($payment['reversed_at']) || !preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?$/D', $payment['reversed_at']))) ||
                (!$this->inRange($payment['payment_date'] ?? null, $manifest['filters']) &&
                    (!is_string($payment['reversed_at'] ?? null) || ($change['action'] ?? null) !== 'update' ||
                    ($change['side'] ?? null) !== 'after' ||
                    !$this->inRange(substr($payment['reversed_at'], 0, 10), $manifest['filters']))) ||
                !$this->validAmounts($payment['amounts'] ?? null) ||
                !$this->validDocumentApplication($payment, $manifest['filters']) ||
                H::content($record['metrics']) !== H::content($this->applicationMetrics($payment))) {
                throw $this->integrity();
            }
            ++$counts[$category];
        }
        foreach (['cascade_payments' => self::CASCADE_FORMAT, 'payment_changes' => self::CHANGE_FORMAT] as $category => $format) {
            $summary = $summaries[$category] ?? null;
            if ($summary !== null && (!is_array($summary) || count($summary) !== 2 ||
                ($summary['format'] ?? null) !== $format || ($summary['record_count'] ?? null) !== $counts[$category] ||
                $counts[$category] === 0)) {
                throw $this->integrity();
            }
        }
    }

    private function validChange(array $payment): bool
    {
        if (!array_key_exists('change', $payment)) {
            return true;
        }
        $change = $payment['change'];
        if (!is_array($change) || count($change) !== 2 ||
            !in_array($change['action'] ?? null, ['insert', 'update', 'delete'], true) ||
            !in_array($change['side'] ?? null, ['before', 'after'], true) ||
            ($change['action'] === 'insert' && $change['side'] !== 'after') ||
            ($change['action'] === 'delete' && $change['side'] !== 'before')) {
            return false;
        }
        $digest = $payment['event_hash'] ?? null;
        unset($payment['event_hash']);
        return $digest === H::content($payment);
    }

    private function inRange(mixed $date, array $filters): bool
    {
        if (!is_string($date) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts)) {
            return false;
        }
        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) &&
            $date >= $filters['from'] && $date <= $filters['to'];
    }

    private function nativeId(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[1-9][0-9]{0,19}$/D', $value) === 1;
    }

    private function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-f0-9]{64}$/D', $value) === 1;
    }

    private function validAmounts(mixed $amounts): bool
    {
        if (!is_array($amounts) || count($amounts) !== count(self::AMOUNTS)) {
            return false;
        }
        foreach (self::AMOUNTS as $field) {
            $item = $amounts[$field] ?? null;
            if (!is_array($item) || count($item) !== 2 || !array_key_exists('recorded', $item) ||
                !array_key_exists('exact', $item)) {
                return false;
            }
            $recorded = $item['recorded'];
            $exact = $item['exact'];
            if (($recorded !== null && (!is_string($recorded) || !preg_match('/^-?[0-9]{1,50}(?:\.[0-9]{1,30})?$/D', $recorded))) ||
                ($exact !== null && (!is_array($exact) || count($exact) !== 2 ||
                    !is_string($exact['n'] ?? null) || !preg_match('/^-?[0-9]{1,120}$/D', $exact['n']) ||
                    !is_string($exact['d'] ?? null) || !preg_match('/^[1-9][0-9]{0,119}$/D', $exact['d'])))) {
                return false;
            }
        }
        return true;
    }

    private function integrity(): ApiProblem
    {
        return new ApiProblem('NATIVE_SALES_PAYMENT_HISTORY_INTEGRITY', 'La evidencia histórica del cobro no coincide con la eliminación conservada.', 409);
    }
}
