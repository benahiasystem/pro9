<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Modules\Accounting\Domain\{ApiProblem, Exact};
use Modules\Accounting\Models\{Account, JournalEntry};
use Modules\Accounting\Support\ReconciliationHash;

final class ReceiptChangeJournalLines
{
    public const DESCRIPTION = 'Desembolso de vuelto acreditado en SAB.';

    public function build(array $changes, array $accounts, string $rate, string $party, string $reference, string $errorPrefix): array
    {
        $lines = [];
        $total = BigDecimal::zero();
        foreach ($changes as $change) {
            $id = $accounts[$change['id']] ?? null;
            $account = $id ? Account::find($id) : null;
            if (!$account) {
                throw new ApiProblem($errorPrefix . '_CHANGE_ACCOUNT_REQUIRED', 'Selecciona la cuenta contable de cada desembolso de vuelto.');
            }
            $this->assertDestination($account, $change['movement'], $errorPrefix);
            $amount = D::represent($change['amount']);
            $lineRate = $change['currency'] === 'VES' ? '1' : $rate;
            $credit = Exact::convert($amount, $lineRate);
            $lines[] = FinancialEffects::line($account->id, $party, $credit, false, self::DESCRIPTION,
                $change['currency'], $amount, $lineRate, $reference);
            $total = $total->plus($credit);
        }
        return ['lines' => $lines, 'book_total' => $total];
    }

    public function posted(JournalEntry $entry, ?JournalEntry $reversal, array $changes, array $accounts,
        string $sourceRate, string $reference): ?array
    {
        if (!$entry->posted_at || ($reversal && (!$reversal->posted_at || $reversal->reversal_of !== $entry->id))) {
            return null;
        }
        $expected = [];
        foreach ($changes as $change) {
            $account = $accounts[$change['id']] ?? null;
            if (!$account) { return null; }
            $amount = D::represent($change['amount']);
            $rate = $change['currency'] === 'VES' ? '1' : $sourceRate;
            $expected[] = $this->changeLineKey($account, $change['currency'], $amount, $rate, Exact::convert($amount, $rate));
        }
        $disbursements = [];
        $recorded = [];
        $journal = $reversal ?? $entry;
        foreach ($journal->lines()->where('description', ReceiptChangeJournalLines::DESCRIPTION)->get() as $line) {
            $amount = $reversal ? $line->debit : $line->credit;
            $other = $reversal ? $line->credit : $line->debit;
            if (!Exact::of($other)->isZero() || $line->original_amount === null || $line->exchange_rate === null ||
                $line->document_reference !== $reference) { return null; }
            $recorded[] = $this->changeLineKey($line->account_id, $line->original_currency, $line->original_amount,
                $line->exchange_rate, $amount);
            $disbursements[] = ['line_id' => $line->id, 'currency' => $line->original_currency,
                'amount' => D::fraction($line->original_amount)];
        }
        sort($expected, SORT_STRING);
        sort($recorded, SORT_STRING);
        return $expected === $recorded
            ? ['accounting_date' => $journal->accounting_date->toDateString(), 'lines' => $disbursements]
            : null;
    }

    private function changeLineKey(string $account, string $currency, string $amount, string $rate, string $credit): string
    {
        return ReconciliationHash::content([$account, $currency, D::fraction($amount), D::fraction($rate), D::fraction($credit)]);
    }

    public function assertDestination(Account $account, array $movement, string $errorPrefix): void
    {
        $auxiliary = match ($movement['method']['collection_kind'] ?? null) {
            'cash' => 'cash',
            'account' => 'bank',
            default => null,
        };
        if (!$auxiliary || !$account->active || !$account->posting || $account->auxiliary !== $auxiliary) {
            throw new ApiProblem($errorPrefix . '_DESTINATION_ACCOUNT', 'La cuenta elegida debe corresponder al destino confirmado de SAB.');
        }
    }
}
