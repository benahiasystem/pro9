<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{JournalEntry, OpenItem, OpeningBatch, SourceDocument};
use Modules\Accounting\Support\TenantDB as DB;

final class OpeningCorrection
{
    public function plan(string $cutoff, ?string $requested): ?array
    {
        $batches = OpeningBatch::where('status', 'reversed')->orderByDesc('created_at')->orderByDesc('id')->get();
        if ($batches->isEmpty()) {
            if ($requested !== null) { throw $this->changed(); }
            return null;
        }
        $ids = $batches->pluck('journal_entry_id');
        $originals = JournalEntry::whereIn('id', $ids)->get()->keyBy('id');
        $reversals = JournalEntry::whereIn('reversal_of', $ids)->whereNotNull('posted_at')->get()->keyBy('reversal_of');
        $retired = [];
        foreach ($batches as $batch) {
            $original = $originals->get($batch->journal_entry_id);
            $reverse = $reversals->get($batch->journal_entry_id);
            if (!$original?->posted_at || !$reverse || $original->entry_type !== 'opening' ||
                ($original->metadata['financial_effect']['kind'] ?? null) !== 'opening' ||
                $batch->cutoff_date->format('Y-m-d') !== $original->accounting_date->format('Y-m-d')) {
                throw $this->changed();
            }
            $first = $original->accounting_date->format('Y-m-d');
            $last = $reverse->accounting_date->format('Y-m-d');
            if ($last < $first || ($last > $cutoff && $last !== $first)) {
                throw new ApiProblem('OPENING_REPLACEMENT_DATE', 'El nuevo corte debe quedar desde el reverso contabilizado si este tiene otra fecha que la apertura original.', 409,
                    ['opening_date' => $first, 'reversal_date' => $last]);
            }
            FinancialEffects::sameLines($reverse->lines()->get(), $original->lines()->get()
                ->map(fn($line) => [...$line->toArray(), 'debit' => $line->credit, 'credit' => $line->debit])->all(), 'OPENING_CORRECTION_CHANGED');
            $retired[] = $original->id;
            $retired[] = $reverse->id;
        }
        $previous = $batches->first();
        $original = $originals->get($previous->journal_entry_id);
        $reverse = $reversals->get($previous->journal_entry_id);
        if ($requested !== null && $requested !== $original->id) { throw $this->changed(); }
        $documents = SourceDocument::where('status', 'opening_antecedent')->where('issue_date', '>=', $cutoff)
            ->whereIn('id', OpenItem::whereIn('opening_entry_id', $ids)->where('status', 'reversed')
                ->whereNotNull('source_document_id')->select('source_document_id'))
            ->orderBy('id')->pluck('version', 'id')->map(fn($value) => (int) $value)->all();
        return ['original_entry_id' => $original->id, 'reversal_entry_id' => $reverse->id,
            'original_cutoff_date' => $previous->cutoff_date->format('Y-m-d'),
            'reversal_date' => $reverse->accounting_date->format('Y-m-d'), 'retired_entries' => $retired,
            'documents_to_review' => $documents];
    }

    public function history(string $cutoff, ?array $correction): void
    {
        $prior = JournalEntry::whereNotNull('posted_at')->where('accounting_date', '<', $cutoff);
        if ($correction !== null) { $prior->whereNotIn('id', $correction['retired_entries']); }
        if ($prior->exists()) {
            throw new ApiProblem('OPENING_HISTORY_ALREADY_POSTED', 'Existen movimientos contables anteriores al inicio. Concílialos antes de cargar la apertura.');
        }
    }

    public function validate(string $cutoff, ?array $retained): void
    {
        $current = $this->plan($cutoff, $retained['original_entry_id'] ?? null);
        if ($current != $retained) { throw $this->changed(); }
        $this->history($cutoff, $current);
    }

    private function changed(): ApiProblem
    {
        return new ApiProblem('OPENING_CORRECTION_CHANGED', 'La apertura original, su reverso o sus antecedentes cambiaron. Regenera la propuesta y revisa su evidencia.', 409);
    }

    public function reversal(JournalEntry $original, string $date): void
    {
        if ($original->entry_type !== 'opening' || ($original->metadata['financial_effect']['kind'] ?? null) !== 'opening') { return; }
        if ($date < $original->accounting_date->format('Y-m-d')) {
            throw new ApiProblem('OPENING_REVERSAL_DATE', 'El reverso de apertura debe quedar en la fecha original o en un período abierto posterior.');
        }
        $items = OpenItem::where('origin_entry_id', $original->id)->select('id');
        $applications = DB::table('accounting_settlement_allocations as oa')->whereIn('oa.open_item_id', $items)
            ->leftJoin('accounting_journal_entries as rr', fn($join) => $join->on('rr.id', '=', 'oa.reversal_entry_id')
                ->on('rr.company_id', '=', 'oa.company_id')->on('rr.organization_id', '=', 'oa.organization_id'));
        if ($applications->where(fn($q) => $q->where('oa.settlement_date', '>', $date)
            ->orWhere('rr.accounting_date', '>', $date))->exists()) {
            throw new ApiProblem('OPENING_REVERSAL_APPLICATION_DATE', 'El reverso de apertura debe quedar desde la última aplicación o su reverso.');
        }
    }

    public function releaseDocuments(JournalEntry $entry, array $correction, int $actor): void
    {
        foreach ($correction['documents_to_review'] as $id => $version) {
            $document = SourceDocument::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($document->version !== $version || $document->status !== 'opening_antecedent') { throw $this->changed(); }
            $metadata = $document->metadata ?? [];
            $prior = $metadata['opening_antecedent'] ?? null;
            unset($metadata['opening_antecedent'], $metadata['validation']);
            $status = $document->origin === 'manual' ? 'draft' : 'received';
            $document->fill(['status' => $status, 'metadata' => $metadata, 'validated_by' => null,
                'validated_at' => null, 'validated_version' => null, 'version' => $version + 1])->save();
            app(AuditService::class)->record($actor, 'opening.antecedent_reclassified', 'source_document', $id,
                ['previous_antecedent' => $prior, 'previous_version' => $version, 'status' => $status, 'replacement_entry_id' => $entry->id]);
        }
    }
}
