<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\SaleNotePayment;
use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeSalesChange, OpenItemNature, SaleNoteConversion, SourceOrigin};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, SettlementAllocation, SourceDocument};
use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash, TenantDB as DB};

final class SaleNoteReceiptTransfer
{
    public function prepare(string $receiptId, string $invoiceId, string $date, string $accountId, int $user): JournalEntry
    {
        return DB::transaction(function () use ($receiptId, $invoiceId, $date, $accountId, $user) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $existing = $this->active($receiptId)->lockForUpdate()->first();
            $effect = $this->plan($receiptId, $invoiceId, $date, $accountId);
            if ($existing) {
                if ($existing->metadata['financial_effect'] == $effect) { return $existing; }
                throw new ApiProblem('SALE_NOTE_TRANSFER_EXISTS', 'El cobro ya tiene una reclasificación. Revisa el comprobante existente.', 409);
            }
            return app(EntryService::class)->create([
                'accounting_date' => $date, 'concept' => 'Reclasificación de cobro · ' . $effect['invoice_number'],
                'lines' => $effect['lines'], 'metadata' => ['financial_effect' => $effect],
            ], $user);
        }, 5);
    }

    private function active(string $receiptId)
    {
        return JournalEntry::where('metadata->financial_effect->kind', 'sale_note_receipt_transfer')
            ->where('metadata->financial_effect->receipt_entry_id', $receiptId)
            ->whereDoesntHave('reversal', fn($entry) => $entry->whereNotNull('posted_at'));
    }

    public function transferred(string $receiptId, string $date): bool
    {
        return JournalEntry::where('metadata->financial_effect->kind', 'sale_note_receipt_transfer')
            ->where('metadata->financial_effect->receipt_entry_id', $receiptId)->whereNotNull('posted_at')
            ->where('accounting_date', '<=', $date)->whereDoesntHave('reversal',
                fn($r) => $r->whereNotNull('posted_at')->where('accounting_date', '<=', $date))->exists();
    }

    public function assertNotTransferred(JournalEntry $receipt): void
    {
        if ($this->active($receipt->id)->whereNotNull('posted_at')->exists()) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_REVERSAL_REQUIRED', 'Revierte primero la reclasificación del cobro.', 409);
        }
    }

    private function plan(string $receiptId, string $invoiceId, string $date, string $accountId): array
    {
        $receipt = JournalEntry::whereKey($receiptId)->whereNotNull('posted_at')->lockForUpdate()->firstOrFail();
        $effect = $receipt->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'sale_note_direct_receipt' || $receipt->reversal?->posted_at) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_RECEIPT_REQUIRED', 'Selecciona un cobro directo contabilizado y vigente.', 409);
        }
        FinancialEffects::sameLines($receipt->lines()->get(), $effect['lines']);
        $posting = JournalEntry::whereKey($effect['note_entry_id'])->whereNotNull('posted_at')->lockForUpdate()->firstOrFail();
        $note = SourceDocument::whereKey($effect['note_id'])->where('kind', 'sale_note')->lockForUpdate()->firstOrFail();
        $invoice = SourceDocument::whereKey($invoiceId)->where('kind', 'sale_invoice')->lockForUpdate()->firstOrFail();
        if (!SourceOrigin::isNative($invoice->origin) || $note->third_party_id !== $invoice->third_party_id
            || $note->currency !== $invoice->currency || $note->source_company_id !== $invoice->source_company_id
            || $date < max($receipt->accounting_date->toDateString(), $invoice->issue_date->toDateString())
            || $date > now('America/Caracas')->toDateString() || $posting->reversal?->posted_at) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_CONTEXT', 'Revisa la factura, el cliente, la moneda y la fecha antes de reclasificar.', 409);
        }
        $reader = app(SabSourceReader::class);
        $reader->assertCurrent($invoice);
        $invoiceVersion = app(SourceHistoryService::class)->requireCurrent($invoice);
        $invoiceGeneration = $invoiceVersion->snapshot['source_generation_hash'] ?? null;
        if (!$invoiceGeneration) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_INVOICE_UNVERIFIED', 'La factura no conserva una generación de origen comprobable.', 409);
        }
        $nativeNote = $reader->snapshot('sale_notes', (int) $note->metadata['source_record_id'], true);
        $generation = $nativeNote['source_generation_hash'] ?? null;
        $version = app(SourceHistoryService::class)->requireCurrent($note);
        if (!$generation || $effect['note_identity'] !== 'sale-note:' . $nativeNote['id'] . ':' . $generation
            || !app(SaleNoteAccounting::class)->capturedPosting($note, $version, $posting, null, $generation, $date)) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_NOTE_UNVERIFIED', 'La nota no conserva un asiento verificable para esta generación.', 409);
        }
        $nativeInvoiceId = (int) $invoice->metadata['source_record_id'];
        $hasRelated = DB::getSchemaBuilder()->hasColumn('documents', 'sale_notes_relateds');
        $linked = DB::table('documents')->where('documents.id', $nativeInvoiceId)
            ->whereExists(fn($q) => $q->from('sale_notes')->selectRaw('1')->where('sale_notes.id', $nativeNote['id'])
                ->where(fn($q) => SaleNoteConversion::link($q, $hasRelated)))->exists();
        if (!$linked) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_INVOICE_UNVERIFIED', 'SAB no conserva el vínculo de esta factura con la nota.', 409);
        }
        $nativeReceipt = $this->nativeCopy($effect, $nativeInvoiceId);
        $this->assertCashMovement($effect);
        $clearing = Account::findOrFail($posting->rule_snapshot['accounts']['counterparty']);
        $auxiliary = Account::findOrFail($accountId);
        if (!$clearing->active || !$clearing->posting || $clearing->auxiliary !== null || !$auxiliary->active
            || !$auxiliary->posting || $auxiliary->auxiliary !== 'receivable') {
            throw new ApiProblem('SALE_NOTE_TRANSFER_ACCOUNT', 'Selecciona una cuenta de clientes activa y verifica la transitoria.');
        }
        $amount = $effect['note_original_amount'];
        $book = $effect['note_book_amount'];
        $rate = FinancialEffects::carryingRate($book, $amount, $invoice->currency);
        $reference = 'document_payments:' . $nativeReceipt['id'];
        return ['kind' => 'sale_note_receipt_transfer', 'receipt_entry_id' => $receiptId, 'note_entry_id' => $posting->id,
            'note_identity' => $effect['note_identity'], 'invoice_id' => $invoiceId, 'invoice_number' => $invoice->number,
            'invoice_payment' => $nativeReceipt, 'invoice_generation' => $invoiceGeneration, 'accounting_date' => $date, 'account_id' => $accountId,
            'lines' => [
                FinancialEffects::line($clearing->id, $invoice->third_party_id, $book, true, 'Liberación de la cuenta transitoria de la nota', $invoice->currency, $amount, $rate, $note->number),
                FinancialEffects::line($auxiliary->id, $invoice->third_party_id, $book, false, 'Anticipo para la factura de conversión', $invoice->currency, $amount, $rate, $invoice->number),
            ],
            'new_item' => ['reference' => $reference, 'third_party_id' => $invoice->third_party_id, 'account_id' => $auxiliary->id,
                'side' => 'receivable', 'nature' => OpenItemNature::ADVANCE, 'is_opening' => false, 'issue_date' => $date,
                'currency' => $invoice->currency, 'original_amount' => $amount, 'book_amount' => $book],
        ];
    }

    private function assertCashMovement(array $effect): void
    {
        $cash = DB::table('global_payments')->where('payment_type', SaleNotePayment::class)->where('payment_id', $effect['payment_id'])
            ->orderBy('id')->limit(2)->lockForUpdate()->get();
        $frozen = $effect['source_movement'];
        $proof = NativePaymentMovement::inspect($cash->all(), 'sales', $frozen['method']['id'], $frozen['currency'], $frozen['date']);
        if ($proof['state'] !== 'active' || ReconciliationHash::content($proof['movement']) !== ReconciliationHash::content($frozen)) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_CASH_UNVERIFIED', 'El movimiento original del cobro cambió en SAB.', 409);
        }
    }

    private function nativeCopy(array $effect, int $invoice): array
    {
        $source = DB::table('sale_note_payments')->where('id', $effect['payment_id'])->lockForUpdate()->first();
        $copies = DB::table('document_payments')->where('payment_method_snapshot->receipt_origin->type', SaleNotePayment::class)
            ->where('payment_method_snapshot->receipt_origin->id', $effect['payment_id'])
            ->whereNull('reversed_at')->orderBy('id')->limit(2)->lockForUpdate()->get();
        $copy = $copies->first();
        $origin = $copy ? (json_decode($copy->payment_method_snapshot, true)['receipt_origin'] ?? []) : [];
        if (!$source || $copies->count() !== 1 || (int) $copy->document_id !== $invoice
            || ($origin['sale_note_id'] ?? null) !== (string) $source->sale_note_id
            || $effect['note_identity'] !== 'sale-note:' . $source->sale_note_id . ':' . $this->nativeGeneration($source->sale_note_id)
            || $source->date_of_payment !== $copy->date_of_payment || $source->date_of_payment !== $effect['source_movement']['date']
            || $source->currency_type_id !== $copy->currency_type_id || $source->currency_type_id !== $effect['received_currency']
            || !empty(json_decode($source->payment_method_snapshot ?? 'null', true)['receipt_origin'])
            || (string) ($source->reference ?? '') !== (string) ($copy->reference ?? '')
            || $source->payment_method_type_id !== $copy->payment_method_type_id
            || (string) $source->payment_method_type_id !== (string) $effect['source_movement']['method']['id']
            || !D::readRequired($source, 'payment')->isEqualTo(D::of($effect['note_original_amount']))
            || !D::readRequired($source, 'original_amount')->isEqualTo(D::of($effect['original_amount']))) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_PAYMENT_UNVERIFIED', 'La factura debe reutilizar exactamente este cobro de la nota en SAB.', 409);
        }
        foreach (['payment', 'original_amount', 'exchange_rate'] as $field) {
            if (!D::readRequired($source, $field)->isEqualTo(D::readRequired($copy, $field))) {
                throw new ApiProblem('SALE_NOTE_TRANSFER_PAYMENT_UNVERIFIED', 'Los importes o la tasa del cobro reutilizado cambiaron.', 409);
            }
        }
        return ['id' => (string) $copy->id, 'invoice_native_id' => $invoice, 'date' => $copy->date_of_payment,
            'currency' => $copy->currency_type_id, 'document_amount' => D::fraction(D::readRequired($copy, 'payment')),
            'received_amount' => D::fraction(D::readRequired($copy, 'original_amount')),
            'exchange_rate' => D::fraction(D::readRequired($copy, 'exchange_rate'))];
    }

    private function nativeGeneration(int $id): ?string
    {
        return NativeSalesChange::generation(DB::table('sale_notes')->where('id', $id)->lockForUpdate()->value('external_id'));
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        if ($entry->accounting_date->toDateString() !== $effect['accounting_date']
            || ReconciliationHash::content($effect) !== ReconciliationHash::content(
                $this->plan($effect['receipt_entry_id'], $effect['invoice_id'], $effect['accounting_date'], $effect['account_id'])
            )) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_CHANGED', 'La evidencia de conversión cambió. Revisa la reclasificación.', 409);
        }
    }

    public function apply(JournalEntry $entry, array $effect): void
    {
        $item = $effect['new_item'];
        OpenItem::create([...$item, 'origin_entry_id' => $entry->id, 'remaining_original' => $item['original_amount'],
            'remaining_book' => $item['book_amount'], 'evidence_reference' => $item['reference']]);
    }

    public function observed(string $receiptId, string $through): ?array
    {
        $entry = JournalEntry::where('metadata->financial_effect->kind', 'sale_note_receipt_transfer')
            ->where('metadata->financial_effect->receipt_entry_id', $receiptId)->whereNotNull('posted_at')
            ->where('accounting_date', '<=', $through)->whereDoesntHave('reversal',
                fn($reverse) => $reverse->whereNotNull('posted_at')->where('accounting_date', '<=', $through))->first();
        if (!$entry) { return null; }
        $effect = $entry->metadata['financial_effect'];
        $item = OpenItem::where('origin_entry_id', $entry->id)->first();
        $balance = $item ? $this->observedCompensations($item, $effect['invoice_id'], $through)
            : ['compensated' => D::fraction(0), 'compensations' => []];
        return ['journal_entry_id' => $entry->id, 'reference' => $entry->reference,
            'accounting_date' => $entry->accounting_date->toDateString(), 'invoice_id' => $effect['invoice_id'],
            'invoice_number' => $effect['invoice_number'], 'invoice_payment_id' => $effect['invoice_payment']['id'],
            ...$balance];
    }

    public function observedCompensations(OpenItem $item, string $invoiceId, string $through, ?string $invoicePaymentId = null): array
    {
        $original = D::of(0);
        $applied = D::of(0);
        $settlements = [];
        $verifiedHistory = false;
        foreach (SettlementAllocation::where('open_item_id', $item->id)->where('settlement_date', '<=', $through)->get() as $allocation) {
            $reverse = $allocation->reversal_entry_id ? JournalEntry::find($allocation->reversal_entry_id) : null;
            $compensation = JournalEntry::find($allocation->journal_entry_id);
            $rule = $compensation?->metadata['financial_effect'] ?? [];
            $offset = SettlementAllocation::where('journal_entry_id', $allocation->journal_entry_id)
                ->where('open_item_id', '<>', $item->id)->get();
            $debt = $offset->count() === 1 ? OpenItem::find($offset->first()->open_item_id) : null;
            if (!$compensation?->posted_at || ($rule['input']['direction'] ?? null) !== 'compensation'
                || $debt?->source_document_id !== $invoiceId || $debt->nature !== OpenItemNature::DEBT) { continue; }
            $counterpart = $offset->first();
            if ($item->currency !== $debt->currency) {
                $binding = $rule['converted_advance'] ?? [];
                if (($binding['invoice_id'] ?? null) !== $invoiceId || ($binding['advance_item_id'] ?? null) !== $item->id
                    || !$invoicePaymentId || ($binding['invoice_payment_id'] ?? null) !== $invoicePaymentId
                    || ($binding['received_currency'] ?? null) !== $item->currency
                    || ($binding['document_currency'] ?? null) !== $debt->currency) { continue; }
                $parts = collect($rule['allocations'])->keyBy('open_item_id');
                if (!isset($parts[$item->id], $parts[$debt->id])
                    || !D::of($allocation->original_amount)->isEqualTo(D::of($parts[$item->id]['original_amount']))
                    || !D::of($counterpart->original_amount)->isEqualTo(D::of($parts[$debt->id]['original_amount']))) { continue; }
            } elseif (!D::of($allocation->original_amount)->isEqualTo(D::of($counterpart->original_amount))) { continue; }
            try { FinancialEffects::sameLines($compensation->lines()->get(), $rule['lines']); }
            catch (ApiProblem) { continue; }
            $verifiedHistory = true;
            if ($reverse?->posted_at && $reverse->accounting_date->toDateString() <= $through) { continue; }
            $original = $original->plus($allocation->original_amount);
            $applied = $applied->plus($counterpart->original_amount);
            $settlements[] = ['journal_entry_id' => $compensation->id, 'reference' => $compensation->reference,
                'accounting_date' => $compensation->accounting_date->toDateString()];
        }
        return ['compensated' => D::fraction($applied), 'compensations' => $settlements,
            ...($invoicePaymentId !== null ? ['compensated_original' => D::fraction($original),
                'has_verified_history' => $verifiedHistory] : [])];
    }

    public function destination(OpenItem $advance): ?string
    {
        $entry = $advance->origin_entry_id ? JournalEntry::find($advance->origin_entry_id) : null;
        $effect = $entry?->metadata['financial_effect'] ?? [];
        if (!$entry?->posted_at || ($effect['kind'] ?? null) !== 'sale_note_receipt_transfer') { return null; }
        $invoice = SourceDocument::findOrFail($effect['invoice_id']);
        app(SabSourceReader::class)->assertCurrent($invoice);
        $version = app(SourceHistoryService::class)->requireCurrent($invoice);
        if (($version->snapshot['source_generation_hash'] ?? null) !== $effect['invoice_generation']
            || $advance->reference !== $effect['new_item']['reference'] || $advance->third_party_id !== $effect['new_item']['third_party_id']
            || $advance->account_id !== $effect['new_item']['account_id']) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_PAYMENT_UNVERIFIED', 'El anticipo no coincide con la factura y su generación de origen.', 409);
        }
        $receipt = JournalEntry::findOrFail($effect['receipt_entry_id']);
        $receiptEffect = $receipt->metadata['financial_effect'];
        $copy = $this->nativeCopy($receiptEffect, $effect['invoice_payment']['invoice_native_id']);
        $this->assertCashMovement($receiptEffect);
        if (ReconciliationHash::content($copy) !== ReconciliationHash::content($effect['invoice_payment'])) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_PAYMENT_UNVERIFIED', 'El cobro reutilizado en la factura cambió en SAB.', 409);
        }
        return $effect['invoice_id'];
    }

    public function validateReversal(JournalEntry $entry, string $date): void
    {
        $effect = $entry->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'sale_note_receipt_transfer') { return; }
        $note = JournalEntry::findOrFail($effect['note_entry_id']);
        $item = OpenItem::where('origin_entry_id', $entry->id)->lockForUpdate()->sole();
        app(SettlementService::class)->validateItemDate($item, $date);
        if ($note->reversal?->posted_at || $item->status !== 'open'
            || !D::of($item->original_amount)->isEqualTo(D::of($item->remaining_original))
            || !D::of($item->book_amount)->isEqualTo(D::of($item->remaining_book))) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_IN_USE', 'La reclasificación ya sustenta el reverso de la nota o tiene aplicaciones vigentes.', 409);
        }
    }
}
