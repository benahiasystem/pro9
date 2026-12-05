<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{JournalEntry, PaymentMatchEvent};
use Modules\Accounting\Support\{PaymentMatchHash, ReconciliationHash};

final class PaymentApplicationReversal
{
    public function compare(array $link, array $source, array $ledger): ?array
    {
        $payment = $source['snapshot']['payment'] ?? [];
        if (($payment['state'] ?? null) !== 'reversed' || empty($payment['reversed_at']) ||
            $source['issues'] !== ['source_not_active'] || $ledger['issues'] !== ['ledger_not_active']) {
            return null;
        }

        $observed = $source['snapshot'];
        $observed['payment']['state'] = 'active';
        $observed['payment']['reversed_at'] = null;
        $observed['validation_issues'] = [];
        $event = PaymentMatchEvent::findOrFail($link['id']);
        app(PaymentMatchBook::class)->validateEvent($event);
        if (PaymentMatchHash::applicationBasis($observed) !== PaymentMatchHash::applicationBasis($event->source_snapshot)) {
            return null;
        }

        return $this->compareLedger($event, $link, $ledger, D::of($observed['amount']), substr($payment['reversed_at'], 0, 10));
    }

    public function comparePurchase(array $link, array $history, string $through): ?array
    {
        $event = PaymentMatchEvent::findOrFail($link['id']);
        app(PaymentMatchBook::class)->validateEvent($event);
        $source = $event->source_snapshot;
        $document = $history['document_application_reversal'] ?? $history['treasury_reversal'];
        $amount = $history['amount']['exact'] ?? $history['amount']['recorded'];
        if ($event->purpose !== 'application' || $source['document_source_id'] !== 'purchases:' . $history['purchase_id'] ||
            $source['date'] !== $history['payment_date'] || $event->currency !== $document['currency'] ||
            ($source['purchase_review']['event_hash'] ?? null) !== $document['claim_event_hash'] ||
            $amount === null || !D::of($amount)->isEqualTo(D::of($source['amount']))) {
            return null;
        }
        $ledgerId = substr($link['ledger_identity'], strlen('allocation:'));
        $ledger = app(PaymentMatchEndpoints::class)->ledger('application', $ledgerId);
        if ($ledger['issues'] !== ['ledger_not_active']) { return null; }

        $comparison = $this->compareLedger($event, $link, $ledger, D::of($amount), $document['date']);
        if ($comparison === null || $comparison['ledger_date'] > $through) { return null; }
        return [...$comparison, 'linked_amount' => $event->amount, 'currency' => $event->currency,
            'history_event_id' => $document['event_id']];
    }

    private function compareLedger(PaymentMatchEvent $event, array $link, array $ledger, \Brick\Math\BigRational $sourceAmount, string $sourceDate): ?array
    {
        $posted = $ledger['snapshot'];
        $allocation = $posted['allocation'] ?? null;
        $reversalId = $posted['reversal_id'] ?? null;
        $linkedAmount = D::of($link['amount']);
        $ledgerAmount = D::of($posted['amount']);
        if (!$allocation || !$reversalId || $allocation['reversal_entry_id'] !== $reversalId ||
            !$linkedAmount->isPositive() || $linkedAmount->isGreaterThan($sourceAmount) ||
            $linkedAmount->isGreaterThan($ledgerAmount)) {
            return null;
        }

        $original = $event->ledger_snapshot;
        $active = $posted;
        $active['validation_issues'] = [];
        $active['reversal_id'] = null;
        $active['allocation']['reversal_entry_id'] = null;
        $active['allocations'][0]['reversal_entry_id'] = null;
        $active['entry_version'] = $original['entry_version'];
        $active['settlement_version'] = $original['settlement_version'];
        if (ReconciliationHash::content($active) !== $event->ledger_hash) {
            return null;
        }

        $ledgerDate = self::verifiedLedgerReversal($posted['journal_entry_id'], $reversalId, $sourceDate);
        if ($ledgerDate === null) { return null; }
        $partial = !$linkedAmount->isEqualTo($sourceAmount) || !$linkedAmount->isEqualTo($ledgerAmount);
        return ['source_date' => $sourceDate, 'ledger_date' => $ledgerDate, 'ledger_reversal_id' => $reversalId,
            ...($partial ? ['linked_amount' => D::fraction($linkedAmount), 'currency' => $event->currency] : [])];
    }

    public static function verifiedLedgerReversal(string $entryId, string $reversalId, string $sourceDate): ?string
    {
        $entry = JournalEntry::with('lines')->findOrFail($entryId);
        $reverse = JournalEntry::with('lines')->whereKey($reversalId)->where('reversal_of', $entry->id)->whereNotNull('posted_at')->first();
        $ledgerDate = $reverse?->accounting_date->toDateString();
        if ($ledgerDate === null || $ledgerDate < $sourceDate) {
            return null;
        }
        try {
            FinancialEffects::sameLines($entry->lines, $entry->metadata['financial_effect']['lines'] ?? []);
            FinancialEffects::sameLines($reverse->lines, $entry->lines->map(fn($line) =>
                [...$line->toArray(), 'debit' => $line->credit, 'credit' => $line->debit])->all());
        } catch (ApiProblem) {
            return null;
        }
        return $ledgerDate;
    }
}
