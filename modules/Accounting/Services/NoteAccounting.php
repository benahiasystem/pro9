<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Modules\Accounting\Domain\{ApiProblem, Exact, OpenItemNature};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, SettlementAllocation, SourceDocument};
use Modules\Accounting\Support\TenantDB as DB;

final class NoteAccounting
{
    public const TYPES = ['sale_credit_note', 'sale_debit_note', 'purchase_credit_note', 'purchase_debit_note'];

    public function relation(SourceDocument $note, ?SourceDocument $invoice, ?string $reference): array
    {
        $kind = str_starts_with($note->kind, 'purchase_') ? 'purchase_invoice' : 'sale_invoice';
        if (!$invoice || $invoice->id === $note->id || $invoice->kind !== $kind ||
            $invoice->third_party_id !== $note->third_party_id || $invoice->currency !== $note->currency ||
            $invoice->issue_date->format('Y-m-d') > $note->issue_date->format('Y-m-d')) {
            throw new ApiProblem('RELATED_DOCUMENT_REQUIRED', 'Selecciona una factura anterior o de la misma fecha, del mismo tipo de operación, tercero y moneda.');
        }
        $identity = ['invoice_id' => $invoice->id, 'invoice_revision' => $invoice->source_revision, 'reference' => $reference];
        if (SourceOrigin::isNative($invoice->origin)) { app(SabSourceReader::class)->assertCurrent($invoice); }
        if (!SourceOrigin::isNative($note->origin)) { return $identity; }

        if ($kind === 'sale_invoice' && preg_match('/^documents:([1-9][0-9]*)$/D', $note->source_id, $match)) {
            $rows = DB::table('notes')->where('document_id', $match[1])->orderBy('id')->limit(2)->lockForUpdate()
                ->get(['id', 'affected_document_id', 'note_type', 'note_debit_type_id']);
            if ($rows->count() > 1) {
                throw new ApiProblem('NOTE_NATIVE_RELATION_UNVERIFIABLE', 'SAB conserva varias relaciones para esta nota. Revisa primero su origen.', 409);
            }
            if ($native = $rows->first()) {
                $expected = str_ends_with($note->kind, '_credit_note') ? 'credit' : 'debit';
                if ($native->note_type !== $expected) {
                    throw new ApiProblem('NOTE_NATIVE_TYPE_CHANGED', 'El tipo de nota de SAB no coincide con el documento 07 u 08 recibido.', 409);
                }
                if ($native->note_debit_type_id === 'IGTF') { $identity['native_purpose'] = 'igtf'; }
                if ($native->affected_document_id) {
                    if (!SourceOrigin::isNative($invoice->origin) || $invoice->source_instance_id !== $note->source_instance_id ||
                        $invoice->source_company_id !== $note->source_company_id ||
                        $invoice->source_id !== 'documents:' . $native->affected_document_id) {
                        throw new ApiProblem('NOTE_NATIVE_RELATION_CHANGED', 'La factura seleccionada no coincide con la factura afectada que conserva SAB.', 409);
                    }
                    return [...$identity, 'native_note_id' => (string) $native->id,
                        'native_invoice_id' => (string) $native->affected_document_id, 'native_note_type' => $native->note_type];
                }
            }
        }
        if (mb_strlen(trim($reference ?? '')) < 10) {
            throw new ApiProblem('NOTE_RELATION_EVIDENCE_REQUIRED', 'Documenta el soporte que identifica la factura afectada por la nota de SAB.');
        }
        return $identity;
    }

    private function postedNotes(array $invoices): mixed
    {
        return JournalEntry::where('metadata->financial_effect->kind', 'note')
            ->whereIn('metadata->financial_effect->invoice_id', $invoices)
            ->whereNotNull('posted_at')->whereNull('reversal_of');
    }

    private function activeNotes(string $invoice): mixed
    {
        return $this->postedNotes([$invoice])->whereDoesntHave('reversal', fn($query) => $query->whereNotNull('posted_at'));
    }

    public function fiscalAmountAt(SourceDocument $invoice, string $field, string $date): BigDecimal
    {
        $value = $invoice->fiscal_amounts[$field] ?? null;
        if ($value === null) {
            throw new ApiProblem('RETENTION_INVOICE_FISCAL_REVIEW', 'Valida la base fiscal de la factura antes de registrar la retención.');
        }
        $amount = BigDecimal::of($value);
        $notes = $this->postedNotes([$invoice->id])->where('accounting_date', '<=', $date)
            ->whereDoesntHave('reversal', fn($reverse) => $reverse->whereNotNull('posted_at')->where('accounting_date', '<=', $date))
            ->limit(1001)->get();
        if ($notes->count() > 1000) {
            throw new ApiProblem('NOTE_AUXILIARY_SCOPE', 'Revisa el volumen de notas de esta factura antes de continuar.');
        }
        foreach ($notes as $note) {
            $original = $note->rule_snapshot['document']['original_amounts'][$field] ?? null;
            $rate = $note->rule_snapshot['rate']['value'] ?? null;
            if ($original === null || $rate === null) {
                throw new ApiProblem('NOTE_FISCAL_MEASUREMENT_REQUIRED', 'Una nota contabilizada carece de la medición fiscal necesaria.');
            }
            $book = BigDecimal::of(Exact::convert($original, $rate));
            $amount = $amount->plus($note->metadata['financial_effect']['credit'] ? $book->negated() : $book);
        }
        return BigDecimal::max($amount, '0');
    }

    private function eligibleItems(string $invoice): mixed
    {
        return OpenItem::where('nature', OpenItemNature::DEBT)->where('status', '!=', 'reversed')
            ->where(fn($query) => $query->where('source_document_id', $invoice)
                ->orWhereIn('origin_entry_id', $this->activeNotes($invoice)->select('id')))
            ->orderBy('issue_date')->orderBy('id');
    }

    public function itemIds(string $invoice): array
    {
        return $this->eligibleItems($invoice)->limit(1001)->pluck('id')->all();
    }

    public function validateReversal(JournalEntry $entry, string $date): void
    {
        $effect = $entry->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? '') === 'note') {
            if ($date < $entry->accounting_date->format('Y-m-d') || $date > now('America/Caracas')->format('Y-m-d')) {
                throw new ApiProblem('NOTE_REVERSAL_DATE', 'El reverso de la nota debe quedar desde la fecha del comprobante y hasta hoy.');
            }
            if ($this->postedNotes([$effect['invoice_id']])->where('reference', '>', $entry->reference)
                ->whereDoesntHave('reversal', fn($query) => $query->whereNotNull('posted_at')->where('accounting_date', '<=', $date))->exists()) {
                throw new ApiProblem('NOTE_REVERSAL_ORDER', 'Reversa primero las notas posteriores que afectan a la misma factura.', 409);
            }
            foreach (OpenItem::where('origin_entry_id', $entry->id)->get() as $item) {
                app(SettlementService::class)->validateItemDate($item, $date);
            }
            return;
        }
        $invoices = ($effect['kind'] ?? '') === 'opening'
            ? OpenItem::where('origin_entry_id', $entry->id)->whereNotNull('source_document_id')->distinct()->pluck('source_document_id')->all()
            : array_filter([$entry->source_document_id]);
        if ($invoices && $this->postedNotes($invoices)
            ->whereDoesntHave('reversal', fn($query) => $query->whereNotNull('posted_at')->where('accounting_date', '<=', $date))->exists()) {
            throw new ApiProblem('INVOICE_HAS_POSTED_NOTES', 'Reversa las notas que afectan la factura o apertura con una fecha igual o anterior a su reverso.', 409);
        }
    }

    public function plan(SourceDocument $note, string $date): array
    {
        $invoice = $note->related_document_id ? SourceDocument::find($note->related_document_id) : null;
        $reviewed = $note->metadata['validation']['note_relation'] ?? null;
        $related = $this->relation($note, $invoice, $reviewed['reference'] ?? null);
        if ($reviewed != $related) {
            throw new ApiProblem('NOTE_RELATION_CHANGED', 'Revisa nuevamente la factura afectada y su evidencia de origen.', 409);
        }
        $taxOnly = str_ends_with($note->kind, '_debit_note') && BigDecimal::of($note->amounts['base'])->isZero() &&
            in_array('IGTF', array_column($note->tax_components ?? [], 'tax'), true);
        if (($related['native_purpose'] ?? null) === 'igtf' || $taxOnly) {
            throw new ApiProblem('NOTE_TAX_EFFECT_REQUIRED', 'La nota de IGTF requiere su aplicación al cobro que originó el impuesto.', 409);
        }

        if ($date < $note->fiscal_date->format('Y-m-d') || $date > now('America/Caracas')->format('Y-m-d')) {
            throw new ApiProblem('NOTE_ACCOUNTING_DATE', 'La fecha contable de la nota debe quedar desde su fecha fiscal y hasta hoy.');
        }
        if ($this->postedNotes([$invoice->id])->where(fn($query) => $query->where('accounting_date', '>', $date)
            ->orWhereHas('reversal', fn($reverse) => $reverse->whereNotNull('posted_at')->where('accounting_date', '>', $date)))->exists()) {
            throw new ApiProblem('NOTE_BEFORE_ACTIVITY', 'La nota debe quedar desde la última nota contabilizada de la factura o su reverso.');
        }
        $items = $this->eligibleItems($invoice->id)->limit(1001)->get();
        $anchor = $items->firstWhere('source_document_id', $invoice->id);
        if (!$anchor) {
            throw new ApiProblem('NOTE_INVOICE_NOT_POSTED', 'Contabiliza primero la factura afectada o vincúlala a su partida de apertura.', 409);
        }
        if ($items->count() > 1000) {
            throw new ApiProblem('NOTE_AUXILIARY_SCOPE', 'La factura supera el alcance de partidas admitido para esta aplicación.');
        }

        $credit = str_ends_with($note->kind, '_credit_note');
        if ($credit) {
            app(RetentionAccounting::class)->checkCreditNote($invoice, $note->fiscal_amounts, $date);
        }
        $total = Exact::of($note->amounts['total'], 12);
        $capacity = Exact::of($invoice->amounts['total'], 12);
        foreach ($this->activeNotes($invoice->id)->get() as $previous) {
            $previousEffect = $previous->metadata['financial_effect'];
            $amount = BigDecimal::of($previousEffect['total_original']);
            $capacity = $capacity->plus($previousEffect['credit'] ? $amount->negated() : $amount);
        }
        if ($credit && $total->isGreaterThan($capacity)) {
            throw new ApiProblem('NOTE_EXCEEDS_INVOICE', 'La nota de crédito supera el importe que queda por ajustar de la factura y sus notas.');
        }

        $pending = $total;
        $allocations = [];
        $versions = [];
        $side = str_starts_with($note->kind, 'sale_') ? 'receivable' : 'payable';
        foreach ($items as $item) {
            if ($item->side !== $side || $item->third_party_id !== $note->third_party_id || $item->currency !== $note->currency) {
                throw new ApiProblem('NOTE_AUXILIARY_CHANGED', 'La factura conserva partidas incompatibles con la nota.', 409);
            }
            app(SettlementService::class)->validateItemDate($item, $date);
            $versions[$item->id] = (int) $item->version;
            if (!$credit || !$pending->isPositive() || $item->status !== 'open') { continue; }

            $available = BigDecimal::of($item->remaining_original);
            $book = BigDecimal::of($item->remaining_book)->toScale(2, RoundingMode::UNNECESSARY);
            $applied = BigDecimal::min($available, $pending);
            $carry = $applied->isEqualTo($available) ? $book :
                $book->multipliedBy($applied)->dividedBy($available, 2, RoundingMode::HALF_UP);
            if (!$carry->isPositive() || !$applied->isEqualTo($available) && $carry->isEqualTo($book)) {
                throw new ApiProblem('NOTE_APPLICATION_PRECISION', 'El importe parcial no se puede aplicar con el valor contable de la deuda.');
            }
            $measured = BigDecimal::of(Exact::convert((string) $applied, $note->exchange_rate));
            $pending = $pending->minus($applied);
            $allocations[] = ['open_item_id' => $item->id, 'origin_entry_id' => $item->origin_entry_id ?? $item->opening_entry_id,
                'account_id' => $item->account_id, 'reference' => $item->reference, 'currency' => $item->currency,
                'original_amount' => (string) $applied, 'book_amount' => (string) $carry,
                'settlement_amount' => (string) $measured, 'exchange_difference' => (string) $measured->minus($carry)];
        }
        $openItem = null;
        if ($pending->isPositive()) {
            $remainingBook = Exact::convert((string) $pending, $note->exchange_rate);
            if (!BigDecimal::of($remainingBook)->isPositive()) {
                throw new ApiProblem('NOTE_APPLICATION_PRECISION', 'La nueva partida requiere un importe representable en VES.');
            }
            $openItem = ['account_id' => $anchor->account_id, 'third_party_id' => $note->third_party_id,
                'source_document_id' => $note->id, 'side' => $side,
                'nature' => $credit ? OpenItemNature::CREDIT : OpenItemNature::DEBT, 'reference' => $note->number,
                'issue_date' => $note->issue_date->format('Y-m-d'), 'due_date' => $credit ? null : $invoice->due_date?->format('Y-m-d'),
                'currency' => $note->currency, 'original_amount' => (string) $pending, 'book_amount' => $remainingBook,
                'evidence_reference' => ($related['reference'] ?? null) ?: ('Nota ' . $note->number . ' vinculada a factura ' . $invoice->number)];
        }
        ksort($versions);
        return ['kind' => 'note', 'credit' => $credit, 'accounting_date' => $date, 'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->number, 'invoice_revision' => $invoice->source_revision, 'anchor_account_id' => $anchor->account_id,
            'total_original' => (string) $total, 'item_versions' => $versions, 'allocations' => $allocations, 'new_item' => $openItem];
    }

    public function journalLines(SourceDocument $note, array $plan): array
    {
        $debit = str_starts_with($note->kind, 'sale_') !== $plan['credit'];
        $lines = [];
        $difference = BigDecimal::zero();
        foreach ($plan['allocations'] as $allocation) {
            $carry = $allocation['book_amount'];
            $original = $allocation['original_amount'];
            $difference = $difference->plus($allocation['exchange_difference']);
            $lines[] = FinancialEffects::line($allocation['account_id'], $note->third_party_id, $carry, $debit,
                'Aplicación a ' . $allocation['reference'] . ' por su valor contable.', $note->currency, $original,
                FinancialEffects::carryingRate($carry, $original, $note->currency), $note->number);
        }
        if ($item = $plan['new_item']) {
            $lines[] = FinancialEffects::line($item['account_id'], $item['third_party_id'], $item['book_amount'], $debit,
                $plan['credit'] ? 'Saldo a favor originado por la nota.' : 'Deuda adicional originada por la nota.',
                $item['currency'], $item['original_amount'], $note->exchange_rate, $note->number);
        }
        if (!$difference->isZero()) {
            $gain = $debit !== $difference->isPositive();
            $type = $gain ? 'exchange_gain' : 'exchange_loss';
            $fx = Account::where('auxiliary', $type)->where('active', true)->where('posting', true)->orderBy('code')->first();
            if (!$fx) {
                throw new ApiProblem('FX_ACCOUNT_REQUIRED', 'Configura la cuenta para reconocer la diferencia de cambio de la nota.');
            }
            $lines[] = FinancialEffects::line($fx->id, $note->third_party_id, (string) $difference->abs(), !$gain,
                'Diferencia entre la nota y el valor contable aplicado.');
        }
        return $lines;
    }

    public function createdCredit(OpenItem $item): bool
    {
        if ($item->nature !== OpenItemNature::CREDIT || !$item->origin_entry_id) { return false; }
        $entry = JournalEntry::find($item->origin_entry_id);
        return $entry?->posted_at && ($entry->metadata['financial_effect']['kind'] ?? null) === 'note' &&
            $entry->source_document_id === $item->source_document_id;
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        if ($entry->accounting_date->format('Y-m-d') !== $effect['accounting_date']) {
            throw new ApiProblem('NOTE_ACCOUNTING_DATE', 'Regenera la propuesta desde la nota para cambiar su fecha contable.');
        }
        $note = SourceDocument::findOrFail($entry->source_document_id);
        $expected = array_diff_key($effect, ['lines' => true]);
        if ($this->plan($note, $effect['accounting_date']) != $expected) {
            throw new ApiProblem('NOTE_AUXILIARY_CHANGED', 'La factura o sus partidas cambiaron. Regenera la propuesta de la nota para revisarla otra vez.', 409);
        }
    }

    public function apply(JournalEntry $entry, array $effect): void
    {
        foreach ($effect['allocations'] as $allocation) {
            $item = OpenItem::whereKey($allocation['open_item_id'])->lockForUpdate()->firstOrFail();
            $item->remaining_original = (string) BigDecimal::of($item->remaining_original)->minus($allocation['original_amount']);
            $item->remaining_book = (string) BigDecimal::of($item->remaining_book)->minus($allocation['book_amount']);
            $item->status = BigDecimal::of($item->remaining_original)->isZero() ? 'settled' : 'open';
            $item->version++;
            $item->save();
            SettlementAllocation::create([...array_intersect_key($allocation, array_flip(['open_item_id', 'original_amount', 'book_amount', 'settlement_amount', 'exchange_difference'])),
                'journal_entry_id' => $entry->id, 'settlement_date' => $effect['accounting_date'], 'source_key' => $entry->id . '|' . $item->id]);
        }
        if ($item = $effect['new_item']) {
            OpenItem::create([...$item, 'origin_entry_id' => $entry->id,
                'remaining_original' => $item['original_amount'], 'remaining_book' => $item['book_amount']]);
        }
    }
}
