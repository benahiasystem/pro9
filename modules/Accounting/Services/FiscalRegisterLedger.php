<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Models\JournalEntry;
use Modules\Accounting\Support\ReconciliationHash;

final class FiscalRegisterLedger
{
    /** Only posted entries scoped to the active book enter the projection. */
    public function evidence(array $rows, ?string $through = null): array
    {
        if (!$rows) { return []; }
        $entries = JournalEntry::whereIn('source_document_id', array_unique(array_column($rows, 'document_id')))
            ->whereNull('reversal_of')->whereNotNull('posted_at')
            ->when($through, fn($query) => $query->where('accounting_date', '<=', $through))
            ->orderBy('accounting_date')->orderBy('id')->get();
        $reversals = JournalEntry::whereIn('reversal_of', $entries->pluck('id'))
            ->whereNotNull('posted_at')
            ->when($through, fn($query) => $query->where('accounting_date', '<=', $through))
            ->with('lines')->orderBy('accounting_date')->orderBy('id')->get()->groupBy('reversal_of');
        $byDocument = $entries->groupBy('source_document_id');
        $documentEntries = $entries->filter(fn($entry) => $reversals->has($entry->id) || in_array($entry->metadata['template'] ?? null,
            ['sale_invoice', 'purchase_invoice'], true) || ($entry->metadata['financial_effect']['kind'] ?? null) === 'note' || ($entry->metadata['financial_effect']['igtf']['source']['mode'] ?? null) === 'subsequent');
        $documentEntries->load('lines');
        $result = [];
        foreach ($rows as $row) {
            $snapshot = $row['rule_snapshot'];
            $hash = ReconciliationHash::content($snapshot);
            $links = [];
            foreach ($byDocument->get($row['document_id'], []) as $entry) {
                $reversal = $reversals->get($entry->id, collect());
                $sameRevision = isset($snapshot['source_revision']) && (int) $entry->source_revision === (int) $snapshot['source_revision'];
                $sameSnapshot = $sameRevision && $entry->rule_snapshot && hash_equals($hash, ReconciliationHash::content($entry->rule_snapshot));
                $effect = $entry->metadata['financial_effect'] ?? [];
                $amounts = $sameSnapshot && $entry->relationLoaded('lines') && ($entry->metadata['template'] ?? null) === $row['kind']
                    ? app(FiscalDocumentLines::class)->compare($row, $entry->lines, ($effect['kind'] ?? null) === 'note' ? $effect : null)
                    : null;
                if ($sameSnapshot && $entry->relationLoaded('lines') && $row['kind'] === 'sale_debit_note' &&
                    ($effect['igtf']['source']['mode'] ?? null) === 'subsequent') {
                    $amounts = app(FiscalDocumentLines::class)->compareIgtfNote($row, $entry->lines, $effect['igtf']);
                }
                $links[] = ['entry_id' => $entry->id, 'reference' => $entry->reference,
                    'accounting_date' => $entry->accounting_date->toDateString(), 'same_snapshot' => $sameSnapshot,
                    'amount_comparison' => $amounts,
                    'reversals' => $reversal->map(fn($linked) => ['entry_id' => $linked->id, 'reference' => $linked->reference,
                        'accounting_date' => $linked->accounting_date->toDateString(),
                        'lines_match' => $this->reversalMatches($entry, $linked)])->all()];
            }
            $active = array_values(array_filter($links, fn($link) => !$link['reversals']));
            $status = match (true) {
                count($active) > 1 => 'multiple_posted_effects',
                count($active) === 1 && ($active[0]['amount_comparison']['status'] ?? null) === 'amounts_require_review' => 'requires_review',
                count($active) === 1 => $row['status'] === 'validated' && $active[0]['same_snapshot'] ? 'snapshot_linked' : 'requires_review',
                !$links => 'no_posted_effect',
                $row['status'] === 'voided' && count($links) === 1 && $links[0]['same_snapshot'] &&
                    count($links[0]['reversals']) === 1 && $links[0]['reversals'][0]['lines_match'] &&
                    ($links[0]['amount_comparison']['status'] ?? null) !== 'amounts_require_review' => 'reversed_effect_linked',
                default => 'requires_review',
            };
            $result[$row['id']] = ['status' => $status, 'entries' => $links];
        }
        return $result;
    }

    private function reversalMatches(JournalEntry $original, JournalEntry $reversal): bool
    {
        if ($original->lines->isEmpty() || $original->lines->count() !== $reversal->lines->count() ||
            $reversal->accounting_date->lt($original->accounting_date)) {
            return false;
        }
        $fields = ['position', 'account_id', 'third_party_id', 'cost_center_id', 'description',
            'document_reference', 'original_currency', 'original_amount', 'exchange_rate'];
        foreach ($original->lines as $index => $line) {
            $opposite = $reversal->lines[$index];
            if ($line->only($fields) !== $opposite->only($fields) ||
                $line->debit !== $opposite->credit || $line->credit !== $opposite->debit) {
                return false;
            }
        }
        return true;
    }
}
