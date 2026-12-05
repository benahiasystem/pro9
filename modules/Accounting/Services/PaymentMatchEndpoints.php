<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{SourceVersion, JournalEntry, Settlement, SettlementAllocation, OpenItem, Account};
use Modules\Accounting\Support\{TenantDB as DB, NativePaymentMovement, ReconciliationHash};

final class PaymentMatchEndpoints
{
    private function output(array $basis, array $issues): array
    {
        $issues = array_values(array_unique($issues)); $basis['validation_issues'] = $issues;
        return ['snapshot' => $basis, 'hash' => ReconciliationHash::content($basis), 'eligible' => !$issues, 'issues' => $issues];
    }

    private function movement(array $observation, string $kind): array
    {
        $current = $observation['record']['current'];
        $proof = NativePaymentMovement::inspect($observation['movements'], $kind, $observation['native_method_id'], $current['received_currency'], $current['date']);
        return ['count' => $proof['count'], 'movement' => $proof['movement'], 'verified' => $proof['state'] === 'active'];
    }

    public function source(string $kind, int $id, string $purpose, bool $lock = false, ?int $purchase = null): array
    {
        $o = app(ReconciliationDataset::class)->paymentObservation($kind, $id, $lock, $purchase); $record = $o['record']; $current = $record['current']; $document = $o['document']; $issues = [];
        if ($kind === 'sales' && (!$o['native_document'] || !\Modules\Accounting\Domain\NativeDocumentAttribution::matched(\Modules\Accounting\Domain\NativeDocumentAttribution::observe('sales', $o['native_document'], app(\Modules\Accounting\Domain\CompanyContext::class)->company()->tax_id)))) {
            // View can still expose/release its own frozen links, but must not
            // copy current amounts from an unproven or different issuer.
            throw new ApiProblem('SOURCE_ATTRIBUTION_UNVERIFIED', 'El origen actual no acredita pertenencia a este libro. Sus vínculos anteriores permanecen disponibles para revisión y desvinculación.', 409);
        }
        $nativeObservation = null;
        $version = $document ? SourceVersion::where('source_document_id', $document->id)->where('revision', $document->source_revision)->first() : null;
        $history = $version ? app(SourceHistoryService::class)->integrity($version) : null;
        if (!$document || !$version || ($history['state'] ?? '') !== 'verified' || !hash_equals((string) ($document->metadata['source_hash'] ?? ''), $version->hash)) { $issues[] = 'source_document_unverified'; }
        if (!$document?->third_party_id) { $issues[] = 'source_party_unverified'; }
        if ($document && $o['native_document']) {
            try {
                $reader = app(SabSourceReader::class);
                $nativeObservation = $kind === 'purchases' ? $o['native_observation'] : $reader->reconciliationSnapshot($kind, $o['native_document']);
                $reader->assertSalesObservationCurrent($document, $nativeObservation);
                $reader->assertPurchaseObservationCurrent($document, $nativeObservation);
                if (!hash_equals(app(SourceIncidentService::class)->effectiveHash($document), $nativeObservation['hash'])) { $issues[] = 'source_document_changed'; }
            }
            catch (\Throwable) { $issues[] = 'source_document_unverified'; }
        }
        if ($current['state'] !== 'active' || !$o['native_document'] || !in_array($o['native_document']->state_type_id ?? '', \App\Models\Tenant\ModelTenant::STATE_TYPES_ACCEPTED, true) || !empty($o['native_document']->deleted_at)) { $issues[] = 'source_not_active'; }
        if (!in_array($o['native_document']->document_type_id ?? '', ['01', '07', '08'], true)) { $issues[] = 'source_type_unverified'; }
        if ($kind === 'sales' && ($o['native_document']->fiscal_emission_mode ?? '') === 'digital') {
            $query = DB::table('document_emissions')->where('document_id', $o['native_document']->id); if ($lock) { $query->lockForUpdate(); }
            if ($query->value('status') !== 'confirmed') { $issues[] = 'source_emission_not_final'; }
        }
        $proof = $purpose === 'cash' ? $this->movement($o, $kind) : null;
        $amount = $purpose === 'application' ? $current['document_applied'] : $current['physical_cash'];
        $currency = $purpose === 'application' ? $current['document_currency'] : $current['received_currency'];
        if (!in_array($currency, ['VES', 'USD'], true) || !$amount || !D::of($amount)->isPositive()) { $issues[] = 'source_amount_unverified'; }
        if ($purpose === 'cash' && (!$proof['verified'] || $current['cash_state'] !== 'active' || $current['receipt_parent_id'] || $current['receipt_origin'])) { $issues[] = 'source_cash_not_proven'; }
        $basis = ['format' => 'accounting.payment-source.v1', 'purpose' => $purpose, 'identity' => $record['identity'], 'source_kind' => $kind, 'source_company_id' => $o['link']['id'], 'source_tax_id' => $o['link']['tax_id'], 'source_document_id' => $document?->id, 'source_document_version' => $document?->version, 'source_revision' => $document?->source_revision, 'source_version_hash' => $version?->hash, 'third_party_id' => $document?->third_party_id, 'document_source_id' => $current['document_source_id'], 'document_number' => $record['document']['number'], 'currency' => $currency, 'direction' => $kind === 'sales' ? 'receipt' : 'payment', 'date' => $current['date'], 'amount' => $amount, 'payment' => $current, 'movement_proof' => $purpose === 'cash' ? $proof : null, 'state_basis' => 'current_state_at_read'];
        if ($kind === 'sales' && is_array($nativeObservation) && \Modules\Accounting\Support\NativeSourceObservation::verified($nativeObservation)) {
            $basis['source_attribution'] = $nativeObservation['source_attribution']; $basis['source_observation_hash'] = $nativeObservation['observation']['hash'];
        }
        if ($kind === 'purchases' && isset($o['native_observation']['purchase_review'])) {
            $basis['purchase_review'] = $o['native_observation']['purchase_review'];
        }
        return $this->output($basis, $issues);
    }

    public function ledger(string $purpose, string $id, bool $lock = false): array
    {
        DB::assertReadSnapshot();
        if (!Str::isUuid($id)) { throw new ApiProblem('PAYMENT_MATCH_LEDGER_REQUIRED', 'Selecciona una aplicación o liquidación válida.'); }
        $id = strtolower($id);
        $allocation = null;
        if ($purpose === 'application') { $allocation = SettlementAllocation::findOrFail($id); $entryId = $allocation->journal_entry_id; }
        else { $settlement = Settlement::findOrFail($id); $entryId = $settlement->journal_entry_id; }
        $query = JournalEntry::whereKey($entryId); if ($lock) { $query->lockForUpdate(); } $entry = $query->firstOrFail();
        $query = Settlement::where('journal_entry_id', $entryId); if ($lock) { $query->lockForUpdate(); } $settlement = $query->firstOrFail();
        if ($allocation) { $query = SettlementAllocation::whereKey($id); if ($lock) { $query->lockForUpdate(); } $allocation = $query->firstOrFail(); }
        $reversal = JournalEntry::where('reversal_of', $entryId)->whereNotNull('posted_at')->first(['id', 'accounting_date']);
        $input = $entry->metadata['financial_effect']['input'] ?? []; $effect = $entry->metadata['financial_effect'] ?? []; $issues = [];
        if (!$entry->posted_at || $settlement->status !== 'posted' || $reversal || ($allocation && $allocation->reversal_entry_id)) { $issues[] = 'ledger_not_active'; }
        if (($effect['kind'] ?? '') !== 'settlement' || !in_array($input['direction'] ?? '', ['receipt', 'payment'], true)) { $issues[] = 'ledger_unverified'; }
        $allocations = SettlementAllocation::where('journal_entry_id', $entryId)->orderBy('id')->limit(1001)->get(); if ($allocations->count() > 1000) { throw new ApiProblem('PAYMENT_MATCH_SCOPE_TOO_LARGE', 'La liquidación supera mil aplicaciones para esta revisión.', 413); }
        $items = OpenItem::whereIn('id', $allocations->pluck('open_item_id'))->get()->keyBy('id'); $documents = []; $stableItems = [];
        foreach ($allocations as $a) {
            $item = $items->get($a->open_item_id); $frozen = collect($effect['allocations'] ?? [])->firstWhere('open_item_id', $a->open_item_id);
            $tax = $effect['igtf']['tax_item'] ?? null;
            if (!$frozen && $tax && $item && $item->source_document_id === $tax['source_document_id'] &&
                $item->origin_entry_id === $entry->id && $item->account_id === $tax['account_id']) {
                $frozen = [...$tax, 'settlement_amount' => $tax['book_amount'], 'exchange_difference' => '0'];
            }
            if (!$item || !$frozen || $item->status === 'reversed' || $item->third_party_id !== ($input['third_party_id'] ?? null) || $item->side !== (($input['direction'] ?? '') === 'receipt' ? 'receivable' : 'payable')) { $issues[] = 'ledger_application_unverified'; continue; }
            foreach (['original_amount', 'book_amount', 'settlement_amount', 'exchange_difference'] as $field) { try { if (!D::of($a->{$field})->isEqualTo(D::of($frozen[$field]))) { $issues[] = 'ledger_application_unverified'; } } catch (\Throwable) { $issues[] = 'ledger_application_unverified'; } }
            if ($item->source_document_id) { $documents[] = $item->source_document_id; }
            $stableItems[$a->id] = ['allocation_id' => $a->id, 'open_item_id' => $item->id, 'source_document_id' => $item->source_document_id, 'third_party_id' => $item->third_party_id, 'side' => $item->side, 'currency' => $item->currency, 'original_amount' => D::fraction($a->original_amount), 'book_amount' => D::fraction($a->book_amount), 'settlement_amount' => D::fraction($a->settlement_amount), 'reversal_entry_id' => $a->reversal_entry_id];
        }
        $selected = $allocation ? ($stableItems[$allocation->id] ?? null) : null;
        if ($allocation && !$selected) { $issues[] = 'ledger_application_unverified'; }
        $cash = Account::find($input['cash_account_id'] ?? ''); $cashKind = $cash?->auxiliary;
        if (!in_array($cashKind, ['cash', 'bank'], true)) { $issues[] = 'ledger_cash_account_unverified'; }
        try { $amount = $allocation ? ($selected['original_amount'] ?? null) : D::fraction($input['amount'] ?? null); }
        catch (\Throwable) { $amount = null; }
        $currency = $allocation ? ($selected['currency'] ?? null) : ($input['currency'] ?? null);
        if (!$amount || !D::of($amount)->isPositive() || !in_array($currency, ['VES', 'USD'], true)) { $issues[] = 'ledger_amount_unverified'; }
        $basis = ['format' => 'accounting.payment-ledger.v1', 'purpose' => $purpose, 'identity' => ($allocation ? 'allocation:' : 'settlement:') . $id, 'settlement_id' => $settlement->id, 'settlement_version' => $settlement->version, 'journal_entry_id' => $entry->id, 'entry_version' => $entry->version, 'entry_reference' => $entry->reference, 'posted_at' => $entry->posted_at?->format('Y-m-d H:i:s'), 'reversal_id' => $reversal?->id, 'allocation' => $selected, 'source_document_ids' => $allocation ? array_values(array_filter([$selected['source_document_id'] ?? null])) : array_values(array_unique($documents)), 'third_party_id' => $input['third_party_id'] ?? null, 'currency' => $currency, 'direction' => $input['direction'] ?? null, 'date' => $entry->accounting_date->format('Y-m-d'), 'amount' => $amount, 'cash_account_id' => $cash?->id, 'cash_account_code' => $cash?->code, 'cash_account_name' => $cash?->name, 'cash_kind' => $cashKind, 'allocations' => $allocation ? [$selected] : array_values($stableItems), 'financial_input' => array_intersect_key($input, array_flip(['direction', 'currency', 'amount', 'exchange_rate', 'reference', 'third_party_id', 'cash_account_id', 'exchange_date', 'exchange_source', 'evidence_reference', 'tax_review_reference']))];
        return $this->output($basis, $issues);
    }
}
