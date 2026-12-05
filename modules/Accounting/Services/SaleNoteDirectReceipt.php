<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\SaleNotePayment;
use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact};
use Modules\Accounting\Models\{Account, JournalEntry};
use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash, TenantDB as DB};

/** Book a single native movement against an already posted sale-note clearing account. */
final class SaleNoteDirectReceipt
{
    public function prepare(string $noteId, int $paymentId, string $date, string $cashId, int $user, ?string $gain = null, ?string $loss = null): JournalEntry
    {
        return DB::transaction(function () use ($noteId, $paymentId, $date, $cashId, $user, $gain, $loss) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $effect = $this->plan($noteId, $paymentId, $date, $cashId, $gain, $loss);
            $draft = JournalEntry::where('metadata->financial_effect->kind', 'sale_note_direct_receipt')
                ->where('metadata->financial_effect->payment_id', (string) $paymentId)->whereNull('posted_at')->lockForUpdate()->first();
            if ($draft && $draft->metadata['financial_effect'] == $effect) { return $draft; }
            if ($draft && (!in_array($draft->status, ['draft', 'observed'], true)
                || ($draft->metadata['financial_effect']['note_identity'] ?? null) !== $effect['note_identity'])) {
                throw new ApiProblem('SALE_NOTE_RECEIPT_DRAFT_PENDING', 'Revisa la propuesta existente antes de preparar otro asiento.', 409);
            }
            $entries = app(EntryService::class);
            $data = ['accounting_date' => $date, 'concept' => 'Cobro directo de nota de venta · ' . $effect['note_number'],
                'lines' => $effect['lines'], 'metadata' => ['financial_effect' => $effect]];
            if (!$draft) { return $entries->create($data, $user); }
            $entry = $entries->edit($draft->id, $data, $draft->version, $user);
            $entry->metadata = [...$entry->metadata, 'financial_effect' => $effect];
            $entry->save();
            return $entry;
        }, 5);
    }

    private function plan(string $noteId, int $paymentId, string $date, string $cashId, ?string $gain, ?string $loss): array
    {
        $accounting = app(SaleNoteAccounting::class);
        [$note, $posting, $payment, , $identity, $observation, $receipt] = $accounting->receiptContext($noteId, $paymentId, $date);
        $observed = $receipt['cash']['movement'] ?? null;
        if (($receipt['receipt_kind'] ?? null) !== 'direct' || ($receipt['cash']['state'] ?? null) !== 'active'
            || ($receipt['state'] ?? null) !== 'recorded' || !$observed || ($observation['current']['invoices'] ?? [])) {
            throw new ApiProblem('SALE_NOTE_DIRECT_MOVEMENT_UNVERIFIED', 'El cobro directo requiere un movimiento vigente y verificable en SAB.', 409);
        }
        $rows = DB::table('global_payments')->where('payment_type', SaleNotePayment::class)->where('payment_id', $paymentId)
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        $currency = $receipt['received_currency'];
        $proof = NativePaymentMovement::inspect($rows->all(), 'sales', $payment->payment_method_type_id, $currency, $payment->date_of_payment);
        if ($proof['state'] !== 'active' || $proof['movement'] !== $observed) {
            throw new ApiProblem('SALE_NOTE_DIRECT_MOVEMENT_CHANGED', 'El movimiento cambió en SAB. Vuelve a consultar el corte.', 409);
        }
        $registered = DB::table('accounting_journal_entries as e')->whereNotNull('e.posted_at')
            ->where('e.metadata->financial_effect->kind', 'sale_note_direct_receipt')
            ->where('e.metadata->financial_effect->source_movement->id', $observed['id'])
            ->whereNotExists(fn($r) => $r->selectRaw('1')->from('accounting_journal_entries as r')->whereNotNull('r.posted_at')
                ->whereColumn('r.reversal_of', 'e.id')->whereColumn('r.company_id', 'e.company_id')
                ->whereColumn('r.organization_id', 'e.organization_id'))->exists();
        if ($registered) {
            throw new ApiProblem('SALE_NOTE_DIRECT_ALREADY_POSTED', 'Este movimiento de SAB ya tiene un asiento vigente.', 409);
        }
        $cash = Account::findOrFail($cashId);
        $aux = $observed['method']['collection_kind'] === 'cash' ? 'cash' : 'bank';
        $clearing = Account::findOrFail($posting->rule_snapshot['accounts']['counterparty']);
        if (!$cash->active || !$cash->posting || $cash->auxiliary !== $aux
            || !$clearing->active || !$clearing->posting || $clearing->kind !== 'asset' || $clearing->auxiliary !== null) {
            throw new ApiProblem('SALE_NOTE_DIRECT_ACCOUNTS', 'Selecciona la cuenta compatible con el destino verificado del cobro.');
        }

        $rate = $receipt['exchange_rate'];
        $amount = D::of($receipt['cash']['amount']);
        $applied = D::of($receipt['applied_to_note'] ?? '0');
        $verified = $currency === $note->currency ? $amount->isEqualTo($applied)
            : app(SaleNoteAdvanceApplication::class)->verifiedConversion($payment, $amount, $applied, $currency, $note->currency, $rate);
        if (!$verified || !$amount->isPositive() || !$applied->isPositive() || ($currency === 'USD' && $rate === null)) {
            throw new ApiProblem('SALE_NOTE_DIRECT_AMOUNT_UNVERIFIED', 'Comprueba el importe recibido, el importe aplicado y la tasa del cobro.', 409);
        }
        [$used, $usedBook] = $accounting->receiptApplications($posting, $paymentId, $date);
        $originalLine = $posting->lines()->where('position', 1)->firstOrFail();
        $remaining = D::of($originalLine->original_amount)->minus($used);
        $remainingBook = D::of($posting->total_debit)->minus($usedBook);
        if ($applied->isGreaterThan($remaining)) {
            throw new ApiProblem('SALE_NOTE_DIRECT_EXCEEDS_NOTE', 'El cobro supera el importe pendiente en la cuenta transitoria.', 409);
        }
        $full = $applied->isEqualTo($remaining);
        $noteBook = $full ? D::represent($remainingBook, 2)
            : D::represent($remainingBook->multipliedBy($applied)->dividedBy($remaining), 2);
        $cashRate = $currency === 'VES' ? '1' : D::represent($rate);
        $cashBook = Exact::convert(D::represent($amount), $cashRate);
        if (!D::of($cashBook)->isPositive() || !D::of($noteBook)->isPositive()
            || (!$full && D::of($noteBook)->isEqualTo($remainingBook))) {
            throw new ApiProblem('SALE_NOTE_DIRECT_PRECISION', 'El importe no permite representar el saldo contable en céntimos.', 409);
        }

        $lines = [
            FinancialEffects::line($cash->id, $note->third_party_id, $cashBook, true, 'Ingreso de caja o banco por cobro directo',
                $currency, D::represent($amount), $cashRate, $note->number),
            FinancialEffects::line($clearing->id, $note->third_party_id, $noteBook, false, 'Compensación de la nota de venta',
                $note->currency, D::represent($applied), FinancialEffects::carryingRate($noteBook, D::represent($applied), $note->currency), $note->number),
        ];
        $difference = D::of($cashBook)->minus($noteBook);
        if (!$difference->isZero()) {
            $positive = $difference->isPositive();
            $account = Account::find($positive ? $gain : $loss);
            if (!$account || !$account->active || !$account->posting || $account->auxiliary !== ($positive ? 'exchange_gain' : 'exchange_loss')) {
                throw new ApiProblem('FX_ACCOUNT_REQUIRED', 'Selecciona la cuenta activa de ganancia o pérdida por diferencia de cambio que corresponda.');
            }
            $lines[] = FinancialEffects::line($account->id, $note->third_party_id, D::represent($difference->abs(), 2),
                !$positive, 'Diferencia de cambio del cobro');
        }

        return ['kind' => 'sale_note_direct_receipt', 'note_id' => $note->id, 'note_number' => $note->number,
            'note_entry_id' => $posting->id, 'note_revision' => $note->source_revision, 'note_identity' => $identity,
            'payment_id' => (string) $paymentId, 'source_movement' => $observed, 'accounting_date' => $date,
            'original_amount' => D::represent($amount), 'note_original_amount' => D::represent($applied),
            'book_amount' => $cashBook, 'note_book_amount' => $noteBook, 'received_currency' => $currency,
            'note_currency' => $note->currency, 'cash_account_id' => $cashId,
            'gain_account_id' => $gain, 'loss_account_id' => $loss, 'lines' => $lines];
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        if ($entry->accounting_date->toDateString() !== $effect['accounting_date'] ||
            ReconciliationHash::content($effect) !== ReconciliationHash::content(
                $this->plan($effect['note_id'], (int) $effect['payment_id'], $effect['accounting_date'],
                    $effect['cash_account_id'], $effect['gain_account_id'], $effect['loss_account_id']))) {
            throw new ApiProblem('SALE_NOTE_DIRECT_RECEIPT_CHANGED', 'El cobro cambió. Regenera el asiento antes de volver a aprobarlo.', 409);
        }
    }

    public function reversalEvidence(array $effect, bool $lock = false): ?array
    {
        $source = $effect['source_movement'];
        $rows = DB::table('global_payments')->where('payment_type', SaleNotePayment::class)->where('payment_id', $effect['payment_id'])
            ->orderBy('id')->limit(2)->when($lock, fn($query) => $query->lockForUpdate())->get();
        $proof = NativePaymentMovement::inspect($rows->all(), 'sales', $source['method']['id'], $source['currency'], $source['date']);
        $movement = $proof['movement'];
        if ($proof['state'] !== 'reversed' || !NativePaymentMovement::reversalMatches($movement, D::fraction($effect['original_amount']), D::fraction(0))
            || ReconciliationHash::content(array_diff_key($movement, ['reversal' => true]))
                !== ReconciliationHash::content(array_diff_key($source, ['reversal' => true]))) { return null; }
        return $movement;
    }

    public function capturedReversedReceipt(JournalEntry $entry): ?array
    {
        $effect = $entry->metadata['financial_effect'];
        $movement = $this->reversalEvidence($effect);
        if (!$movement) { return null; }
        return ['id' => $effect['payment_id'], 'date' => $movement['date'], 'state' => 'reversed',
            'receipt_kind' => 'direct', 'applied_to_note' => D::fraction($effect['note_original_amount']),
            'received_amount' => D::fraction($effect['original_amount']), 'received_currency' => $effect['received_currency'],
            'cash' => ['state' => 'reversed', 'currency' => $effect['received_currency'], 'amount' => D::fraction(0), 'movement' => $movement],
            'applications' => [], 'origin_preserved_after_removal' => true];
    }

    public function compare(JournalEntry $entry, array $note, array $receipt, string $through): array
    {
        $effect = $entry->metadata['financial_effect'];
        $reversal = $entry->reversal;
        $reversed = $reversal?->posted_at && $reversal->accounting_date->toDateString() <= $through;
        $linked = collect($note['book_effects'] ?? [])->contains(fn($posting) =>
            $posting['journal_entry_id'] === $effect['note_entry_id'] && $posting['source_revision'] === $effect['note_revision']);
        try {
            FinancialEffects::sameLines($entry->lines, $effect['lines']);
            $sourceReversal = $this->reversalEvidence($effect);
            if ($reversed) {
                $opposite = array_map(function (array $line) {
                    [$line['debit'], $line['credit']] = [$line['credit'], $line['debit']];
                    return $line;
                }, $effect['lines']);
                FinancialEffects::sameLines($reversal->lines, $opposite);
                $matched = $sourceReversal && substr($sourceReversal['reversal']['date'], 0, 10) <= $reversal->accounting_date->toDateString();
            } else {
                $matched = ($receipt['cash']['state'] === 'active'
                    && ReconciliationHash::content($receipt['cash']['movement'] ?? []) === ReconciliationHash::content($effect['source_movement']))
                    || ($sourceReversal && substr($sourceReversal['reversal']['date'], 0, 10) > $through);
            }
            $valid = $linked && $matched && D::of($receipt['applied_to_note'])->isEqualTo(D::of($effect['note_original_amount']))
                && D::of($receipt['received_amount'])->isEqualTo(D::of($effect['original_amount']));
        } catch (\Throwable) {
            $valid = false;
        }
        return ['status' => $valid ? ($reversed ? 'reversed' : 'matched') : 'requires_review',
            'journal_entry_id' => $entry->id, 'reference' => $entry->reference,
            'accounting_date' => $entry->accounting_date->toDateString(),
            'amount' => D::fraction($effect['note_original_amount']), 'advance_amount' => D::fraction($effect['original_amount']),
            'advance_currency' => $effect['received_currency'], 'reversal_id' => $reversed ? $reversal->id : null,
            'transfer' => $valid && !$reversed ? app(SaleNoteReceiptTransfer::class)->observed($entry->id, $through) : null];
    }

    public function validateReversal(JournalEntry $entry, string $date): void
    {
        $effect = $entry->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'sale_note_direct_receipt') { return; }
        app(SaleNoteReceiptTransfer::class)->assertNotTransferred($entry);
        $posting = JournalEntry::findOrFail($effect['note_entry_id']);
        app(SaleNoteAccounting::class)->receiptApplications($posting, (int) $effect['payment_id'], $date);
        $movement = $this->reversalEvidence($effect, lock: true);
        if (!$movement || $date < substr($movement['reversal']['date'], 0, 10)
            || $date < $entry->accounting_date->toDateString() || $date > now('America/Caracas')->toDateString()) {
            throw new ApiProblem('SALE_NOTE_DIRECT_REVERSAL_UNVERIFIED', 'El reverso requiere evidencia del mismo movimiento en SAB y una fecha contable válida.', 409);
        }
    }
}
