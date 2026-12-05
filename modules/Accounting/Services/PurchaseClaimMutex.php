<?php

namespace Modules\Accounting\Services;

use Illuminate\Database\Eloquent\{Collection, ModelNotFoundException};
use Modules\Accounting\Domain\{ApiProblem, SourceOrigin};
use Modules\Accounting\Models\{JournalEntry, OpenItem, SettlementAllocation, SourceDocument};
use Modules\Accounting\Support\{OpeningInput, TenantDB as DB, ReconciliationHash as H};

/** Serialization only: holding a head is not proof of an accredited purchase. */
final class PurchaseClaimMutex
{
    private const MAX_DOCUMENTS = 1000;

    private function conflict(): ApiProblem
    {
        return new ApiProblem('SOURCE_CONTEXT_CHANGED', 'La identidad del origen cambió. Consulta nuevamente sus antecedentes antes de continuar.', 409);
    }

    /** Call once with the complete set, before any native/document/financial row lock. */
    public function native(array $ids): void
    {
        DB::assertReadSnapshot();
        $unique = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id)) { throw $this->conflict(); }
            $unique[(int) $id] = true;
        }
        if (count($unique) > self::MAX_DOCUMENTS) { throw new ApiProblem('PURCHASE_MUTEX_SCOPE', 'Selecciona menos antecedentes; no se reservará un conjunto parcial.', 413); }
        $ids = array_keys($unique); sort($ids, SORT_NUMERIC);
        foreach ($ids as $id) { app(PurchaseClaimLedger::class)->lockHead($id); }
    }

    private function identity(SourceDocument $document): array
    {
        $meta = $document->metadata ?? [];
        if (!is_array($meta)) { throw $this->conflict(); }
        return [$document->organization_id, $document->company_id, $document->origin, $document->source_instance_id, $document->source_company_id, $document->source_id, $document->kind, $meta['source_kind'] ?? null, $meta['source_record_id'] ?? null];
    }

    private function purchase(SourceDocument $document): ?int
    {
        $meta = $document->metadata ?? [];
        if (!is_array($meta)) { throw $this->conflict(); }
        $nativeHint = str_starts_with($document->source_id ?? '', 'purchases:') || ($meta['source_kind'] ?? '') === 'purchases';
        $nativeKind = (SourceOrigin::isNative($document->origin) || $document->source_instance_id === SourceOrigin::INSTANCE) && str_starts_with($document->kind, 'purchase_');
        if (!$nativeHint && !$nativeKind) { return null; }
        if (!SourceOrigin::isNative($document->origin) || $document->source_instance_id !== SourceOrigin::INSTANCE || !$document->source_company_id || !str_starts_with($document->kind, 'purchase_') || ($meta['source_kind'] ?? '') !== 'purchases' ||
            !preg_match('/^purchases:([1-9][0-9]{0,9})$/D', $document->source_id ?? '', $match) || (!is_int($meta['source_record_id'] ?? null) && !is_string($meta['source_record_id'] ?? null)) || (string) $meta['source_record_id'] !== $match[1]) { throw $this->conflict(); }
        return (int) $match[1];
    }

    /** Scoped hints are reread under locks; no transaction-local lock cache is retained. */
    public function documents(array $ids): Collection
    {
        if (!$ids) { return new Collection(); }
        DB::assertReadSnapshot();
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        if (count($ids) > self::MAX_DOCUMENTS) { throw new ApiProblem('PURCHASE_MUTEX_SCOPE', 'Selecciona menos antecedentes; no se reservará un conjunto parcial.', 413); }
        $hints = SourceDocument::whereIn('id', $ids)->orderBy('id')->get()->keyBy('id');
        if ($hints->count() !== count($ids)) { throw (new ModelNotFoundException())->setModel(SourceDocument::class); }
        $native = [];
        foreach ($hints as $hint) { if (($id = $this->purchase($hint)) !== null) { $native[] = $id; } }
        if ($native) { $this->native($native); }
        $locked = new Collection();
        foreach ($ids as $id) {
            $hint = $hints->get($id);
            $document = SourceDocument::whereKey($id)->lockForUpdate()->first();
            if (!$document || $this->identity($hint) !== $this->identity($document)) { throw $this->conflict(); }
            $locked->push($document);
        }
        return $locked;
    }

    public function items(array $ids, array $documentIds = [], int $maxItems = self::MAX_DOCUMENTS): Collection
    {
        if (!$ids) { return $this->documents($documentIds); }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_STRING);
        if (count($ids) > $maxItems) {
            throw new ApiProblem('PURCHASE_MUTEX_SCOPE', 'Selecciona menos partidas antes de continuar.', 413);
        }
        $hints = OpenItem::whereIn('id', $ids)->pluck('source_document_id', 'id');
        if ($hints->count() !== count($ids)) { throw (new ModelNotFoundException())->setModel(OpenItem::class); }
        $documents = $this->documents(array_merge($documentIds, $hints->filter()->values()->all()));
        foreach ($ids as $id) {
            $item = OpenItem::whereKey($id)->lockForUpdate()->first();
            if (!$item || $hints->get($id) !== $item->source_document_id) { throw $this->conflict(); }
        }
        return $documents;
    }

    public function entry(JournalEntry $hint): void
    {
        $documents = array_filter([$hint->source_document_id]);
        $items = [];
        $maxItems = self::MAX_DOCUMENTS;
        if ($hint->reversal_of) {
            $original = JournalEntry::findOrFail($hint->reversal_of);
            if (($original->metadata['financial_effect']['kind'] ?? '') === 'opening') { $maxItems = OpeningInput::MAX_ITEMS; }
            if ($original->source_document_id) { $documents[] = $original->source_document_id; }
            $invoice = $original->metadata['financial_effect']['invoice_id'] ?? null;
            if ($invoice) { $documents[] = $invoice; }
            $origin = OpenItem::where('origin_entry_id', $original->id);
            if (OpenItem::where('opening_entry_id', $original->id)->where(fn($q) => $q->whereNull('origin_entry_id')->orWhere('origin_entry_id', '!=', $original->id))->exists()) {
                throw $this->conflict();
            }
            $items = $origin->limit($maxItems + 1)->pluck('id')->merge(
                SettlementAllocation::where('journal_entry_id', $original->id)->whereNull('reversal_entry_id')->limit(self::MAX_DOCUMENTS + 1)->pluck('open_item_id')
            )->all();
        } else {
            $effect = $hint->metadata['financial_effect'] ?? [];
            if (($effect['kind'] ?? '') === 'opening') {
                $documents = array_merge($documents, array_filter(array_column($effect['open_items'], 'source_document_id')),
                    array_keys($effect['correction']['documents_to_review'] ?? []));
            } elseif (($effect['kind'] ?? '') === 'settlement') {
                $items = array_column($effect['allocations'], 'open_item_id');
            } elseif (($effect['kind'] ?? '') === 'note') {
                $documents[] = $effect['invoice_id'];
                $items = array_keys($effect['item_versions']);
            } elseif (($effect['kind'] ?? '') === 'retention') {
                $documents[] = $effect['invoice_id'];
                $items = $effect['item_ids'];
            }
        }
        $this->items($items, $documents, $maxItems);
    }

    public function checkEntry(JournalEntry $hint, JournalEntry $locked): void
    {
        if ($hint->id !== $locked->id || $hint->version !== $locked->version || $hint->source_document_id !== $locked->source_document_id ||
            $hint->reversal_of !== $locked->reversal_of || H::content($hint->metadata['financial_effect'] ?? null) !== H::content($locked->metadata['financial_effect'] ?? null)) {
            throw $this->conflict();
        }
    }
}
