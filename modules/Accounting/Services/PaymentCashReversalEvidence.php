<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Models\PaymentMatchEvent;
use Modules\Accounting\Support\ReconciliationHash;

/** Comparable physical reversals require an attributed, published movement in the same cut. */
final class PaymentCashReversalEvidence
{
    public function seal(array &$records, array $filters): void
    {
        $history = [];
        foreach ($records as $record) {
            $row = $record[NativeSalesPaymentEvidence::KIND] ?? null;
            if (!isset($row['original_treasury_on_reversal'], $row['reversed_at'])) { continue; }
            $date = substr($row['reversed_at'], 0, 10);
            if ($date >= $filters['from'] && $date <= $filters['to']) {
                $history['document_payments:' . $row['payment_id']][] = $row;
            }
        }

        $proofs = [];
        $reviewedApplications = [];
        foreach ($records as $record) {
            if ($record['kind'] === 'source_payment' && $record['source_kind'] === 'sales') {
                foreach ($record['payment_matches']['summaries']['application']['links'] ?? [] as $link) {
                    $application = $link['application_reversal'] ?? null;
                    if ($application !== null) { $reviewedApplications[$record['identity']][] = $link; }
                }
            }
            $identity = $record['identity'];
            $candidates = $history[$identity] ?? [];
            if ($record['kind'] !== 'source_payment' || count($candidates) !== 1 ||
                ($record['current']['state'] ?? null) !== 'reversed' ||
                $record['current']['reversed_at'] !== $candidates[0]['reversed_at']) { continue; }
            foreach ($record['payment_matches']['summaries']['cash']['links'] ?? [] as $link) {
                if ($link['status'] !== 'stale') { continue; }
                $proof = $this->compare($link, $candidates[0], $filters['to']);
                if ($proof !== null) { $proofs[$link['id']] = $proof; }
            }
        }
        $purchaseHistory = [];
        $purchaseDocumentHistory = [];
        $purchaseComparisons = [];
        $purchaseApplications = [];
        $documentReversalAmounts = [];
        foreach ($records as $record) {
            $row = $record[NativePurchasePaymentEvidence::KIND] ?? [];
            $date = $row['treasury_reversal']['date'] ?? '';
            if (isset($row['treasury_reversal']['currency'], $row['treasury_reversal']['claim_event_hash']) && $date >= $filters['from'] && $date <= $filters['to']) {
                $purchaseHistory['purchase_payments:' . $row['payment_id']][] = $row;
            }
            $application = $row['document_application_reversal'] ?? $row['treasury_reversal'] ?? null;
            $documentDate = $application['date'] ?? '';
            if (isset($application['currency'], $application['claim_event_hash']) &&
                $documentDate >= $filters['from'] && $documentDate <= $filters['to']) {
                $purchaseDocumentHistory['purchase_payments:' . $row['payment_id']][] = $row;
            }
        }
        foreach ($records as $record) {
            if ($record['kind'] !== 'accounting_payment') { continue; }
            foreach ($record['payment_matches']['summaries']['applications'] ?? [] as $group) {
                foreach ($group['links'] as $link) {
                    $candidates = $purchaseDocumentHistory[$link['source_identity']] ?? [];
                    if ($link['status'] !== 'stale' || count($candidates) !== 1) { continue; }
                    $proof = app(PaymentApplicationReversal::class)->comparePurchase($link, $candidates[0], $filters['to']);
                    if ($proof !== null) {
                        $purchaseApplications[$link['id']] = $proof;
                        $historyId = $proof['history_event_id'];
                        $documentReversalAmounts[$historyId][$link['id']] = $proof['linked_amount'];
                    }
                }
            }
            foreach ($record['payment_matches']['summaries']['cash']['links'] ?? [] as $link) {
                $candidates = $purchaseHistory[$link['source_identity']] ?? [];
                if ($link['status'] !== 'stale' || count($candidates) !== 1) { continue; }
                $proof = $this->compare($link, $candidates[0], $filters['to']);
                if ($proof !== null) {
                    $proofs[$link['id']] = $proof;
                    $purchaseComparisons[$proof['history_event_id']][$link['id']] = [
                        'match_event_id' => $link['id'], 'accounting_identity' => $record['identity'], ...$proof,
                    ];
                }
            }
        }
        foreach ($records as &$record) {
            $history = $record[NativeSalesPaymentEvidence::KIND] ?? null;
            $reversed = $history['document_application_reversal'] ?? null;
            if ($reversed !== null) {
                $reviewed = D::of(0);
                foreach ($reviewedApplications['document_payments:' . $history['payment_id']] ?? [] as $link) {
                    $proof = $link['application_reversal'];
                    if ($proof['source_date'] === $reversed['date'] &&
                        ($proof['currency'] ?? $reversed['currency']) === $reversed['currency']) {
                        $reviewed = $reviewed->plus(D::of($link['amount']));
                    }
                }
                if ($reviewed->isEqualTo(D::of($reversed['amount']))) {
                    $record['issues'] = array_values(array_diff($record['issues'], [NativeSalesPaymentEvidence::APPLICATION_REVIEW]));
                }
            }
            if (isset($record['payment_matches']['summaries']['applications'])) {
                foreach ($record['payment_matches']['summaries']['applications'] as &$group) {
                    foreach ($group['links'] as &$link) {
                        if (isset($purchaseApplications[$link['id']])) {
                            $link['application_reversal'] = $purchaseApplications[$link['id']];
                        }
                    }
                    unset($link);
                }
                unset($group);
            }
            $purchase = $record[NativePurchasePaymentEvidence::KIND] ?? [];
            $documentEvent = $purchase['document_application_reversal']['event_id'] ?? null;
            $reviewed = $documentReversalAmounts[$documentEvent] ?? [];
            if ($reviewed && D::sum($reviewed)->isEqualTo(D::of($purchase['amount']['exact'] ?? $purchase['amount']['recorded']))) {
                $record['issues'] = array_values(array_diff($record['issues'], [NativeSalesPaymentEvidence::APPLICATION_REVIEW]));
            }
            $event = $purchase['treasury_reversal']['event_id'] ?? null;
            if (isset($purchaseComparisons[$event])) {
                ksort($purchaseComparisons[$event], SORT_STRING);
                $record['purchase_cash_reversal_comparisons'] = array_values($purchaseComparisons[$event]);
            }
            if (!isset($record['payment_matches']['summaries']['cash']['links'])) { continue; }
            foreach ($record['payment_matches']['summaries']['cash']['links'] as &$link) {
                if (isset($proofs[$link['id']])) { $link['cash_reversal'] = $proofs[$link['id']]; }
            }
            unset($link);
            $record['metrics'] = [...$record['metrics'], ...$this->reversalMetrics($record), ...$this->applicationReversalMetrics($record, $filters)];
        }
        unset($record);
    }

    private function reversalMetrics(array $record): array
    {
        if ($record['kind'] !== 'accounting_payment') { return []; }
        $metrics = [];
        foreach ($record['payment_matches']['summaries']['cash']['links'] ?? [] as $link) {
            $proof = $link['cash_reversal'] ?? null;
            if (!$proof) { continue; }
            $kind = str_starts_with($link['source_identity'], 'purchase_payments:') ? 'purchases' : 'sales';
            $common = ['scope' => 'reviewed_cash_reversals', 'basis' => 'reversal_date', 'source_kind' => $kind,
                'type' => $kind === 'sales' ? 'receipt' : 'payment', 'currency' => $proof['currency'],
                'state' => 'reversal', 'amounts' => ['cash' => D::fraction(D::of($proof['linked_amount'])->negated())]];
            // A link can appear on both records. Count it here only on its accounting endpoint.
            $metrics[] = [...$common, 'side' => 'source', 'date' => $proof['source_date']];
            $metrics[] = [...$common, 'side' => 'accounting', 'date' => $proof['ledger_date']];
        }
        return $metrics;
    }

    private function applicationReversalMetrics(array $record, array $filters): array
    {
        if ($record['kind'] !== 'accounting_payment') { return []; }
        $currencies = array_column($record['current']['allocations'], 'currency', 'id');
        $metrics = [];
        foreach ($record['payment_matches']['summaries']['applications'] ?? [] as $group) {
            $currency = $currencies[substr($group['ledger_identity'], strlen('allocation:'))] ?? null;
            if (!in_array($currency, ['VES', 'USD'], true)) { continue; }
            foreach ($group['links'] as $link) {
                $proof = $link['application_reversal'] ?? null;
                if (!$proof || (isset($proof['currency']) && $proof['currency'] !== $currency)) { continue; }
                $kind = str_starts_with($link['source_identity'], 'purchase_payments:') ? 'purchases' : 'sales';
                $common = ['scope' => 'reviewed_application_reversals', 'basis' => 'reversal_date', 'source_kind' => $kind,
                    'type' => $kind === 'sales' ? 'receipt' : 'payment', 'currency' => $currency, 'state' => 'reversal',
                    'amounts' => ['applied' => D::fraction(D::of($link['amount'])->negated())]];
                foreach (['source' => $proof['source_date'], 'accounting' => $proof['ledger_date']] as $side => $date) {
                    if ($date >= $filters['from'] && $date <= $filters['to']) {
                        $metrics[] = [...$common, 'side' => $side, 'date' => $date];
                    }
                }
            }
        }
        return $metrics;
    }

    public function coverage(array $records): array
    {
        $matched = ['sales' => ['cash' => [], 'application' => []], 'purchases' => ['cash' => [], 'application' => []]];
        foreach ($records as $record) {
            $summaries = $record['payment_matches']['summaries'] ?? null;
            if ($summaries === null) { continue; }
            $groups = [$summaries['cash'], ...($summaries['applications'] ?? (isset($summaries['application']) ? [$summaries['application']] : []))];
            foreach ($groups as $group) {
                foreach ($group['links'] as $link) {
                    if (isset($link['cash_reversal'])) {
                        $purpose = 'cash';
                    } elseif (isset($link['application_reversal'])) {
                        $purpose = 'application';
                    } else {
                        continue;
                    }
                    $kind = str_starts_with($link['source_identity'], 'purchase_payments:') ? 'purchases' : 'sales';
                    $matched[$kind][$purpose][$link['id']] = true;
                }
            }
        }
        return ['basis' => 'distinct_reviewed_links',
            'matched' => array_map(fn($purposes) => array_map('count', $purposes), $matched)];
    }

    public function verify(array $records, array $filters, bool $includesReversalMetrics = false, bool $includesApplicationMetrics = false): void
    {
        $history = [];
        $proofs = [];
        $comparisons = [];
        foreach ($records as $record) {
            $row = $record[NativeSalesPaymentEvidence::KIND] ?? null;
            if (isset($row['original_treasury_on_reversal'], $row['event_id'])) {
                $history[$row['event_id']] = $row;
            }
            $purchase = $record[NativePurchasePaymentEvidence::KIND] ?? null;
            if (isset($purchase['treasury_reversal']['currency'], $purchase['treasury_reversal']['event_id'])) {
                $history[$purchase['treasury_reversal']['event_id']] = $purchase;
            }
            if (isset($purchase['document_application_reversal']['event_id'])) {
                $history[$purchase['document_application_reversal']['event_id']] = $purchase;
            }
            if (array_key_exists('purchase_cash_reversal_comparisons', $record)) {
                $event = $purchase['treasury_reversal']['event_id'] ?? null;
                $rows = $record['purchase_cash_reversal_comparisons'];
                if (!$event || isset($comparisons[$event]) || !is_array($rows) || !$rows || !array_is_list($rows)) {
                    throw app(PaymentMatchBook::class)->invalid();
                }
                $comparisons[$event] = $rows;
            }
            foreach ($record['payment_matches']['summaries']['cash']['links'] ?? [] as $link) {
                if (array_key_exists('cash_reversal', $link)) { $proofs[] = [$record, $link]; }
            }
            foreach ($record['payment_matches']['summaries']['applications'] ?? [] as $group) {
                foreach ($group['links'] as $link) {
                    if (isset($link['application_reversal']['history_event_id'])) {
                        $proofs[] = [$record, $link];
                    }
                }
            }
        }
        $expected = [];
        foreach ($proofs as [$record, $link]) {
            $proof = $link['cash_reversal'] ?? $link['application_reversal'];
            $row = $history[$proof['history_event_id'] ?? ''] ?? null;
            $treasury = $row['treasury_reversal'] ?? null;
            $purchaseReversal = isset($link['cash_reversal']) ? $treasury : ($row['document_application_reversal'] ?? $treasury);
            $sourceDate = $purchaseReversal['date'] ?? substr($row['reversed_at'] ?? '', 0, 10);
            $sourceIdentity = ($purchaseReversal ? 'purchase_payments:' : 'document_payments:') . ($row['payment_id'] ?? '');
            $currency = $purchaseReversal['currency'] ?? $row['currency'] ?? null;
            if (!$row || !is_array($proof) || $link['status'] !== 'stale' ||
                $link['source_identity'] !== $sourceIdentity ||
                ($purchaseReversal !== null && $proof['history_event_id'] !== $purchaseReversal['event_id']) ||
                ($proof['source_date'] ?? null) !== $sourceDate || ($proof['currency'] ?? null) !== $currency ||
                !is_string($proof['ledger_date'] ?? null) || $proof['ledger_date'] < $sourceDate ||
                $sourceDate < $filters['from'] || $proof['ledger_date'] > $filters['to'] ||
                !\Illuminate\Support\Str::isUuid($proof['ledger_reversal_id'] ?? '') ||
                ReconciliationHash::content($proof['linked_amount'] ?? null) !== ReconciliationHash::content($link['amount']) ||
                ($record['kind'] === 'accounting_payment' && ($record['current']['reversal_id'] ?? null) !== $proof['ledger_reversal_id'])) {
                throw app(PaymentMatchBook::class)->invalid();
            }
            if ($treasury && $record['kind'] === 'accounting_payment' && isset($link['cash_reversal'])) {
                $expected[$proof['history_event_id']][$link['id']] = [
                    'match_event_id' => $link['id'], 'accounting_identity' => $record['identity'], ...$proof,
                ];
            }
        }
        if ($includesReversalMetrics) {
            foreach ($records as $record) {
                $actual = array_values(array_filter($record['metrics'], fn($metric) => $metric['scope'] === 'reviewed_cash_reversals'));
                if (ReconciliationHash::content($actual) !== ReconciliationHash::content($this->reversalMetrics($record))) {
                    throw app(PaymentMatchBook::class)->invalid();
                }
            }
        }
        if ($includesApplicationMetrics) {
            foreach ($records as $record) {
                $actual = array_values(array_filter($record['metrics'], fn($metric) => $metric['scope'] === 'reviewed_application_reversals'));
                if (ReconciliationHash::content($actual) !== ReconciliationHash::content($this->applicationReversalMetrics($record, $filters))) {
                    throw app(PaymentMatchBook::class)->invalid();
                }
            }
        }
        foreach ($comparisons as $event => $rows) {
            $links = $expected[$event] ?? [];
            ksort($links, SORT_STRING);
            if (ReconciliationHash::content($rows) !== ReconciliationHash::content(array_values($links))) {
                throw app(PaymentMatchBook::class)->invalid();
            }
        }
    }

    private function compare(array $link, array $row, string $through): ?array
    {
        $event = PaymentMatchEvent::findOrFail($link['id']);
        app(PaymentMatchBook::class)->validateEvent($event);
        $source = $event->source_snapshot;
        $isPurchase = isset($row['treasury_reversal']);
        $treasury = $isPurchase ? $row['treasury_reversal'] : $row['original_treasury_on_reversal'];
        $sourceDate = $isPurchase ? $treasury['date'] : substr($row['reversed_at'], 0, 10);
        $parentIdentity = $isPurchase ? 'purchases:' . $row['purchase_id'] : 'documents:' . $row['parent_id'];
        $currency = $isPurchase ? $treasury['currency'] : $row['currency'];
        $eventId = $isPurchase ? $treasury['event_id'] : $row['event_id'];
        $movement = $source['movement_proof']['movement'] ?? [];
        if ($currency !== $event->currency || $source['document_source_id'] !== $parentIdentity ||
            $row['payment_date'] !== $source['date'] || $treasury['movement_id'] !== ($movement['id'] ?? null) ||
            $treasury['destination_id'] !== ($movement['destination_id'] ?? null) ||
            $treasury['destination_type'] !== ($movement['destination_type'] ?? null)) {
            return null;
        }

        if ($isPurchase && $treasury['claim_event_hash'] !== ($source['purchase_review']['event_hash'] ?? null)) {
            return null;
        }

        $amounts = $row['amounts'] ?? [];
        $principal = $isPurchase ? ($row['amount']['exact'] ?? $row['amount']['recorded']) :
            ($amounts['original_amount']['exact'] ?? $amounts['original_amount']['recorded']);
        if (!$isPurchase) {
            $tax = $amounts['tax_amount']['exact'] ?? $amounts['tax_amount']['recorded'];
            $change = $amounts['change']['exact'] ?? $amounts['change']['recorded'];
            if (($source['payment']['cash_basis'] ?? null) !== 'net_without_change' ||
                $tax === null || $change === null || !D::of($tax)->isZero() || !D::of($change)->isZero()) {
                return null;
            }
        }
        if ($principal === null || !D::of($principal)->isEqualTo(D::of($source['amount']))) { return null; }

        $endpoint = app(PaymentMatchEndpoints::class)->ledger('cash', substr($link['ledger_identity'], strlen('settlement:')));
        $current = $endpoint['snapshot'];
        $reversalId = $current['reversal_id'] ?? null;
        if ($endpoint['issues'] !== ['ledger_not_active'] || !$reversalId ||
            $current['cash_account_id'] !== $event->ledger_snapshot['cash_account_id'] ||
            !D::of($current['amount'])->isEqualTo(D::of($event->ledger_snapshot['amount']))) {
            return null;
        }

        $original = $event->ledger_snapshot;
        $active = $current;
        $active['validation_issues'] = [];
        $active['reversal_id'] = null;
        $active['entry_version'] = $original['entry_version'];
        $active['settlement_version'] = $original['settlement_version'];
        foreach ($active['allocations'] as &$allocation) {
            if (($allocation['reversal_entry_id'] ?? null) !== $reversalId) { return null; }
            $allocation['reversal_entry_id'] = null;
        }
        unset($allocation);
        if (ReconciliationHash::content($active) !== $event->ledger_hash) { return null; }

        $ledgerDate = PaymentApplicationReversal::verifiedLedgerReversal($current['journal_entry_id'], $reversalId, $sourceDate);
        if ($ledgerDate === null || $ledgerDate > $through) { return null; }
        return ['source_date' => $sourceDate, 'ledger_date' => $ledgerDate, 'ledger_reversal_id' => $reversalId,
            'history_event_id' => $eventId, 'linked_amount' => $event->amount, 'currency' => $event->currency];
    }
}
