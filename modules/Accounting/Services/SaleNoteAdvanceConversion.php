<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\SaleNotePayment;
use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, SaleNoteConversion, SourceOrigin};
use Modules\Accounting\Models\{JournalEntry, OpenItem, SettlementAllocation, SourceDocument};
use Modules\Accounting\Support\TenantDB as DB;

final class SaleNoteAdvanceConversion
{
    /** Resolve the live conversion from the immutable history of the very same advance. */
    public function binding(OpenItem $advance): ?array
    {
        $origin = $advance->origin_entry_id ? JournalEntry::find($advance->origin_entry_id) : null;
        $root = $origin?->metadata['financial_effect'] ?? [];
        if (($root['kind'] ?? null) !== 'commercial_advance') { return null; }
        $allocationEntries = SettlementAllocation::where('open_item_id', $advance->id)->select('journal_entry_id');
        $effects = JournalEntry::whereIn('id', $allocationEntries)->whereNotNull('posted_at')
            ->where('metadata->financial_effect->kind', 'sale_note_advance_application')->get()
            ->map(fn($entry) => $entry->metadata['financial_effect']);
        if ($effects->isEmpty()) { return null; }
        $sources = $effects->unique(fn($effect) => $effect['note_identity'] . ':' . $effect['payment_id']);
        if ($sources->count() !== 1) { $this->unverified(); }
        $effect = $sources->first();
        if ($advance->reference !== $root['source_identity'] || $root['source_identity'] !== $effect['root_identity']) {
            $this->unverified();
        }
        $note = SourceDocument::whereKey($effect['note_id'])->where('kind', 'sale_note')->lockForUpdate()->firstOrFail();
        $reader = app(SabSourceReader::class);
        $native = $reader->snapshot('sale_notes', (int) $note->metadata['source_record_id'], true);
        $generation = $native['source_generation_hash'] ?? null;
        if (!$generation || $effect['note_identity'] !== 'sale-note:' . $native['id'] . ':' . $generation
            || $note->third_party_id !== $advance->third_party_id) {
            $this->unverified();
        }
        $hasRelated = DB::getSchemaBuilder()->hasColumn('documents', 'sale_notes_relateds');
        $invoices = DB::table('documents')->where('document_type_id', '01')->whereExists(fn($query) =>
            $query->from('sale_notes')->selectRaw('1')->where('sale_notes.id', $native['id'])
                ->where(fn($query) => SaleNoteConversion::link($query, $hasRelated)))
            ->orderBy('id')->limit(2)->lockForUpdate()->get(['id']);
        if ($invoices->isEmpty() && ($native['native_invoice_reference'] ?? null) === null) { return null; }
        if ($invoices->count() !== 1) { $this->unverified(); }
        $invoiceId = $invoices->first()->id;
        $payment = DB::table('sale_note_payments')->where('id', $effect['payment_id'])
            ->where('sale_note_id', $native['id'])->lockForUpdate()->first();
        if (!$payment) { $this->unverified(); }
        $copies = DB::table('document_payments')->whereNull('reversed_at')
            ->where('payment_method_snapshot->receipt_origin->type', SaleNotePayment::class)
            ->where('payment_method_snapshot->receipt_origin->id', $effect['payment_id'])
            ->orderBy('id')->limit(2)->lockForUpdate()->get(['id', 'document_id']);
        if ($copies->count() !== 1 || (string) $copies->first()->document_id !== (string) $invoiceId) { $this->unverified(); }

        $dataset = app(ReconciliationDataset::class);
        $rootReceipt = $dataset->commercialAdvanceReceipt($root['source_identity'], lock: true);
        $link = $reader->reconciliationLink();
        $cut = collect($dataset->capture($payment->date_of_payment, $payment->date_of_payment, $link));
        $record = $cut->firstWhere('identity', $effect['note_identity']);
        $receipt = collect($record['current']['receipt_links'] ?? [])->firstWhere('id', $effect['payment_id']);
        $copy = collect($receipt['applications'] ?? [])->firstWhere('id', (string) $copies->first()->id);
        if (($rootReceipt['current']['state'] ?? null) !== 'active'
            || ($receipt['funding']['status'] ?? null) !== 'verified_posted_advance'
            || ($receipt['funding']['journal_entry_id'] ?? null) !== $origin->id
            || ($receipt['funding']['source_identity'] ?? null) !== $root['source_identity']
            || ($copy['state'] ?? null) !== 'reused_application'
            || !D::of($receipt['received_amount'])->isEqualTo(D::of($advance->original_amount))) {
            $this->unverified();
        }
        $invoice = SourceDocument::whereIn('origin', [SourceOrigin::CURRENT, SourceOrigin::LEGACY])
            ->where('source_instance_id', $note->source_instance_id)->where('source_company_id', $note->source_company_id)
            ->where('source_id', 'documents:' . $invoiceId)->where('kind', 'sale_invoice')->lockForUpdate()->first();
        if (!$invoice || $invoice->third_party_id !== $advance->third_party_id) { $this->unverified(); }
        $reader->assertCurrent($invoice);
        $evidence = collect($record['current']['invoices'] ?? [])->firstWhere('source_document_id', $invoice->id);
        if (($evidence['book_link'] ?? null) !== 'verified') { $this->unverified(); }
        if ($receipt['received_currency'] !== $record['current']['currency']
            && !app(SaleNoteAdvanceApplication::class)->verifiedConversion($payment, D::of($receipt['received_amount']),
                D::of($receipt['applied_to_note']), $receipt['received_currency'], $record['current']['currency'], $receipt['exchange_rate'])) {
            $this->unverified();
        }
        return [
            'note_identity' => $effect['note_identity'],
            'note_payment_id' => $receipt['id'],
            'invoice_id' => $invoice->id,
            'invoice_payment_id' => $copy['id'],
            'advance_item_id' => $advance->id,
            'received_currency' => $receipt['received_currency'],
            'document_currency' => $record['current']['currency'],
            'received_amount' => $receipt['received_amount'],
            'document_amount' => $receipt['applied_to_note'],
            'exchange_rate' => $receipt['exchange_rate'],
        ];
    }

    private function unverified(): never
    {
        throw new ApiProblem('SALE_NOTE_ADVANCE_CONVERSION_UNVERIFIED',
            'Verifica la nota, el cobro original y la factura que lo reutilizó antes de compensar el anticipo.', 409);
    }
}
