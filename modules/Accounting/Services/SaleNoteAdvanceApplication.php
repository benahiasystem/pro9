<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact, OpenItemNature};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, SettlementAllocation};
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};

final class SaleNoteAdvanceApplication
{
    public function prepare(string $noteId, int $paymentId, string $date, int $user, ?string $requested = null, ?string $gain = null, ?string $loss = null): JournalEntry
    {
        return DB::transaction(function () use ($noteId, $paymentId, $date, $user, $requested, $gain, $loss) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $entries = app(EntryService::class);
            $existing = $this->active()->where('metadata->financial_effect->payment_id', (string) $paymentId)
                ->whereNull('posted_at')->lockForUpdate()->first();
            $effect = $this->plan($noteId, $paymentId, $date, $requested, $gain, $loss);
            if ($existing) {
                if ($existing->metadata['financial_effect'] == $effect) { return $existing; }
                if (($existing->metadata['financial_effect']['note_identity'] ?? null) !== $effect['note_identity']
                    || !in_array($existing->status, ['draft', 'observed'], true)) {
                    throw new ApiProblem('SALE_NOTE_ADVANCE_ALREADY_IN_REVIEW', 'Revisa la aplicación pendiente antes de preparar otra para este cobro.', 409);
                }
            }
            $data = ['accounting_date' => $date, 'concept' => 'Aplicación de anticipo a nota de venta · ' . $effect['note_number'],
                'lines' => $effect['lines'], 'metadata' => ['financial_effect' => $effect]];
            if (!$existing) { return $entries->create($data, $user); }
            $entry = $entries->edit($existing->id, $data, $existing->version, $user);
            $entry->metadata = [...$entry->metadata, 'financial_effect' => $effect];
            $entry->save();
            return $entry;
        }, 5);
    }

    private function active()
    {
        return JournalEntry::where('metadata->financial_effect->kind', 'sale_note_advance_application')
            ->whereDoesntHave('reversal', fn($entry) => $entry->whereNotNull('posted_at'));
    }

    private function plan(string $noteId, int $paymentId, string $date, ?string $requested, ?string $gain, ?string $loss): array
    {
        [$note, $posting, $payment, $dataset, $identity, $observation, $receipt] =
            app(SaleNoteAccounting::class)->receiptContext($noteId, $paymentId, $date);
        $funding = $receipt['funding'] ?? [];
        if (($funding['status'] ?? null) !== 'verified_posted_advance' || ($receipt['state'] ?? null) !== 'recorded'
            || ($observation['current']['invoices'] ?? []) || !$receipt['applied_to_note']) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_LINK_UNVERIFIED', 'El cobro debe conservar un anticipo contabilizado y una aplicación única en SAB.', 409);
        }
        $root = $dataset->commercialAdvanceReceipt($funding['source_identity'], lock: true);
        $item = OpenItem::where('origin_entry_id', $funding['journal_entry_id'])->where('nature', OpenItemNature::ADVANCE)
            ->lockForUpdate()->firstOrFail();
        app(SettlementService::class)->validateItemDate($item, $date);
        $nativeAmount = D::of($receipt['applied_to_note']);
        $received = $receipt['received_amount'] === null ? D::of(0) : D::of($receipt['received_amount']);
        $rate = $receipt['exchange_rate'];
        $crossCurrency = $item->currency !== $note->currency;
        $conversionVerified = !$crossCurrency ? $received->isEqualTo($nativeAmount)
            : $this->verifiedConversion($payment, $received, $nativeAmount, $item->currency, $note->currency, $rate);
        if ($root['current']['state'] !== 'active' || $note->third_party_id !== $item->third_party_id
            || $receipt['received_currency'] !== $item->currency || $root['current']['currency'] !== $item->currency
            || $item->status !== 'open' || !$nativeAmount->isPositive() || !$received->isPositive() || !$conversionVerified
            || !$received->isEqualTo(D::of($root['current']['cash']))
            || !$received->isEqualTo(D::of($item->original_amount))) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_BALANCE_MISMATCH', 'Revisa cliente, monedas, tasa e importes de origen del anticipo.', 409);
        }
        [$used, $usedBook, $usedOnPayment, $usedReceived] =
            app(SaleNoteAccounting::class)->receiptApplications($posting, $paymentId, $date);
        $paymentRemaining = $nativeAmount->minus($usedOnPayment);
        $advanceRemaining = D::of($item->remaining_original);
        $noteRemaining = D::of($posting->lines()->where('position', 1)->firstOrFail()->original_amount)->minus($used);
        $amount = $requested !== null ? D::of(Exact::of($requested, 12)) : $paymentRemaining;
        if (!$amount->isPositive() || $amount->isGreaterThan($paymentRemaining) || $amount->isGreaterThan($noteRemaining)) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_EXCEEDS_NOTE', 'El importe supera el saldo del cobro, del anticipo o de la nota.', 409);
        }
        $receivedRemaining = $received->minus($usedReceived);
        $fullPayment = $amount->isEqualTo($paymentRemaining);
        $advanceAmount = !$crossCurrency ? $amount : ($fullPayment ? $receivedRemaining
            : D::of(D::represent($receivedRemaining->multipliedBy($amount)->dividedBy($paymentRemaining))));
        if (!$advanceAmount->isPositive() || $advanceAmount->isGreaterThan($advanceRemaining)
            || (!$fullPayment && $advanceAmount->isEqualTo($receivedRemaining))) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_EXCEEDS_BALANCE', 'El importe convertido excede el saldo disponible del anticipo o agota su precisión.', 409);
        }
        $advanceBook = $this->carryingValue($advanceAmount, $advanceRemaining, D::of($item->remaining_book));
        $noteBook = $this->carryingValue($amount, $noteRemaining, D::of($posting->total_debit)->minus($usedBook));
        $difference = D::of($advanceBook)->minus($noteBook);
        $clearing = Account::findOrFail($posting->rule_snapshot['accounts']['counterparty']);
        if (!$clearing->active || !$clearing->posting || $clearing->kind !== 'asset' || $clearing->auxiliary !== null) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_CLEARING_CHANGED', 'Revisa la cuenta transitoria del asiento de la nota.', 409);
        }
        $original = D::represent($advanceAmount);
        $noteOriginal = D::represent($amount);
        $lines = [
            FinancialEffects::line($item->account_id, $item->third_party_id, $advanceBook, true, 'Aplicación del anticipo',
                $item->currency, $original, FinancialEffects::carryingRate($advanceBook, $original, $item->currency), $note->number),
            FinancialEffects::line($clearing->id, $item->third_party_id, $noteBook, false, 'Compensación de la nota de venta',
                $note->currency, $noteOriginal, FinancialEffects::carryingRate($noteBook, $noteOriginal, $note->currency), $note->number),
        ];
        if (!$difference->isZero()) {
            $account = Account::find($difference->isPositive() ? $gain : $loss);
            $role = $difference->isPositive() ? 'exchange_gain' : 'exchange_loss';
            if (!$account || !$account->active || !$account->posting || $account->auxiliary !== $role) {
                throw new ApiProblem('FX_ACCOUNT_REQUIRED', 'Selecciona la cuenta activa de ganancia o pérdida por diferencia de cambio que corresponda.', 422, ['mapping' => $role]);
            }
            $lines[] = FinancialEffects::line($account->id, $item->third_party_id, D::represent($difference->abs(), 2),
                $difference->isNegative(), 'Diferencia de cambio de la aplicación');
        }
        return ['kind' => 'sale_note_advance_application', 'note_id' => $note->id, 'note_number' => $note->number,
            'note_entry_id' => $posting->id, 'note_revision' => $note->source_revision, 'note_identity' => $identity,
            'payment_id' => (string) $paymentId, 'root_identity' => $root['identity'], 'accounting_date' => $date,
            'funding_hash' => ReconciliationHash::content(['receipt' => array_diff_key($receipt, ['note_book_application' => true]), 'root' => $root]),
            'advance_item_id' => $item->id, 'advance_version' => $item->version,
            'note_remaining' => D::fraction($noteRemaining), 'payment_remaining' => D::fraction($paymentRemaining),
            'original_amount' => $original, 'book_amount' => $advanceBook, 'note_book_amount' => $noteBook,
            'note_original_amount' => $noteOriginal, 'note_currency' => $note->currency,
            'received_currency' => $item->currency, 'receipt_received_total' => $receipt['received_amount'],
            'receipt_note_total' => $receipt['applied_to_note'], 'receipt_exchange_rate' => $rate,
            'exchange_difference' => D::represent($difference, 2),
            'requested_amount' => $requested, 'gain_account_id' => $gain, 'loss_account_id' => $loss,
            'lines' => $lines,
        ];
    }

    public function verifiedConversion(object $payment, \Brick\Math\BigRational $received,
        \Brick\Math\BigRational $applied, string $from, string $to, ?array $rate): bool
    {
        if ($rate === null || !in_array($from, ['VES', 'USD'], true) || !in_array($to, ['VES', 'USD'], true)) { return false; }
        try {
            $converted = D::convert($received, $from, $to, D::represent($rate));
            $rounded = D::represent($converted, 2);
            if ($applied->isEqualTo($rounded)) { return true; }
            $exact = json_decode($payment->calculation_snapshot ?? 'null', true, 512, JSON_THROW_ON_ERROR);
            $principal = $exact['values']['converted_principal'] ?? null;
            $adjustment = $exact['values']['payment_adjustment'] ?? null;
            return ($exact['version'] ?? null) === D::VERSION && $principal !== null && $adjustment !== null
                && $converted->isEqualTo(D::of($principal))
                && $applied->isEqualTo($converted->plus(D::of($adjustment)))
                && D::represent($applied, 2) === $rounded;
        } catch (\Illuminate\Validation\ValidationException | \JsonException | \Brick\Math\Exception\MathException) {
            return false;
        }
    }

    private function carryingValue(\Brick\Math\BigRational $amount, \Brick\Math\BigRational $remaining, \Brick\Math\BigRational $book): string
    {
        $full = $amount->isEqualTo($remaining);
        $value = $full ? D::represent($book, 2) : D::represent($book->multipliedBy($amount)->dividedBy($remaining), 2);
        if (!D::of($value)->isPositive() || (!$full && D::of($value)->isEqualTo($book))) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_PRECISION', 'El parcial agota los céntimos disponibles. Ajusta el importe o aplica el remanente completo.');
        }
        return $value;
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        if ($entry->accounting_date->toDateString() !== $effect['accounting_date']
            || !hash_equals(ReconciliationHash::content($effect), ReconciliationHash::content(
                $this->plan($effect['note_id'], (int) $effect['payment_id'], $effect['accounting_date'],
                    $effect['requested_amount'] ?? null, $effect['gain_account_id'] ?? null, $effect['loss_account_id'] ?? null)
            ))) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_CHANGED', 'El anticipo o la nota cambiaron. Regenera la aplicación.', 409);
        }
    }

    public function apply(JournalEntry $entry, array $effect): void
    {
        $item = OpenItem::whereKey($effect['advance_item_id'])->lockForUpdate()->firstOrFail();
        $item->remaining_original = D::represent(D::of($item->remaining_original)->minus($effect['original_amount']));
        $item->remaining_book = D::represent(D::of($item->remaining_book)->minus($effect['book_amount']), 2);
        $item->status = D::of($item->remaining_original)->isZero() ? 'settled' : 'open';
        $item->version++;
        $item->save();
        SettlementAllocation::create(['open_item_id' => $item->id, 'journal_entry_id' => $entry->id,
            'settlement_date' => $effect['accounting_date'], 'original_amount' => $effect['original_amount'],
            'book_amount' => $effect['book_amount'], 'settlement_amount' => $effect['note_book_amount'],
            'exchange_difference' => $effect['exchange_difference'], 'source_key' => $entry->id . '|' . $item->id]);
    }

    public function compare(JournalEntry $entry, SettlementAllocation $allocation, array $note, array $receipt, string $through): array
    {
        $effect = $entry->metadata['financial_effect'];
        $reversal = $entry->reversal;
        $reversed = $reversal?->posted_at && $reversal->accounting_date->toDateString() <= $through;
        $originLinked = collect($note['book_effects'] ?? [])->contains(fn($posting) =>
            $posting['journal_entry_id'] === $effect['note_entry_id'] && $posting['source_revision'] === $effect['note_revision']);
        try {
            FinancialEffects::sameLines($entry->lines, $effect['lines']);
            if ($reversed) {
                $opposite = array_map(function (array $line) {
                    [$line['debit'], $line['credit']] = [$line['credit'], $line['debit']];
                    return $line;
                }, $effect['lines']);
                FinancialEffects::sameLines($reversal->lines, $opposite);
            }
            $valid = $originLinked && $allocation->open_item_id === $effect['advance_item_id']
                && D::of($allocation->original_amount)->isEqualTo(D::of($effect['original_amount']))
                && D::of($allocation->book_amount)->isEqualTo(D::of($effect['book_amount']))
                && D::of($allocation->settlement_amount)->isEqualTo(D::of($effect['note_book_amount'] ?? $effect['book_amount']))
                && D::of($allocation->exchange_difference)->isEqualTo(D::of($effect['exchange_difference'] ?? '0'))
                && ($reversed
                    ? $allocation->reversal_entry_id === $reversal->id
                    : ($receipt['state'] === 'recorded'
                        && ($receipt['funding']['source_identity'] ?? null) === $effect['root_identity']
                        && ($receipt['funding']['status'] ?? null) === 'verified_posted_advance'
                        && !D::of($effect['note_original_amount'] ?? $effect['original_amount'])->isGreaterThan(D::of($receipt['applied_to_note']))
                        && (!isset($effect['receipt_received_total']) || (
                            $effect['receipt_received_total'] === $receipt['received_amount']
                            && $effect['receipt_note_total'] === $receipt['applied_to_note']
                            && $effect['receipt_exchange_rate'] === $receipt['exchange_rate']
                            && $effect['received_currency'] === $receipt['received_currency']
                        ))));
        } catch (\Throwable) {
            $valid = false;
        }
        return ['status' => $valid ? ($reversed ? 'reversed' : 'matched') : 'requires_review',
            'journal_entry_id' => $entry->id, 'reference' => $entry->reference,
            'accounting_date' => $entry->accounting_date->toDateString(), 'amount' => D::fraction($effect['note_original_amount'] ?? $effect['original_amount']),
            'advance_amount' => D::fraction($effect['original_amount']),
            'advance_currency' => $effect['received_currency'] ?? $note['currency'],
            'reversal_id' => $reversed ? $reversal->id : null];
    }

    public function validateReversal(JournalEntry $entry, string $date): void
    {
        $applications = JournalEntry::whereIn('metadata->financial_effect->kind', ['sale_note_advance_application', 'sale_note_direct_receipt'])
            ->where('metadata->financial_effect->note_entry_id', $entry->id)->whereNotNull('posted_at');
        $active = $applications->whereDoesntHave('reversal', fn($entry) => $entry->whereNotNull('posted_at')
            ->where('accounting_date', '<=', $date))->get();
        foreach ($active as $application) {
            if ($application->accounting_date->toDateString() <= $date
                && ($application->metadata['financial_effect']['kind'] ?? null) === 'sale_note_direct_receipt'
                && app(SaleNoteReceiptTransfer::class)->transferred($application->id, $date)) { continue; }
            throw new ApiProblem('SALE_NOTE_ADVANCE_REVERSAL_REQUIRED', 'Revierte las aplicaciones o reclasifica los cobros directos antes de revertir la nota.', 409);
        }
        $effect = $entry->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'sale_note_advance_application') { return; }
        $later = JournalEntry::whereIn('metadata->financial_effect->kind', ['sale_note_advance_application', 'sale_note_direct_receipt'])
            ->where('metadata->financial_effect->note_entry_id', $effect['note_entry_id'])->whereNotNull('posted_at')
            ->where(fn($query) => $query->where('accounting_date', '>', $date)
                ->orWhereHas('reversal', fn($reverse) => $reverse->whereNotNull('posted_at')->where('accounting_date', '>', $date)))->exists();
        if ($later) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_BEFORE_ACTIVITY', 'Fecha el reverso desde la última aplicación o reverso de la nota.', 409);
        }
        app(SettlementService::class)->validateItemDate(OpenItem::findOrFail($effect['advance_item_id']), $date);
    }
}
