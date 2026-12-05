<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Collection;
use Modules\Accounting\Domain\{ApiProblem, NativeDocumentAttribution, NativeSalesChange, SourceOrigin};
use Modules\Accounting\Models\{JournalEntry, Retention, SettlementAllocation, SourceDocument, SourceVersion, ThirdParty};
use Modules\Accounting\Support\{NativeSourceObservation, ReconciliationHash as H, TenantDB as DB};

/** Compares received vouchers in one cut, using the currently observed source state. */
final class NativeRetentionReconciliation
{
    public const KIND = 'source_retention';
    private const OPERANDS = ['base', 'percentage', 'amount', 'applied_amount', 'subtrahend', 'taxable_base'];

    public function __construct(private SabSourceReader $reader, private NativeRetentionSource $source)
    {
    }

    public function capture(string $from, string $to, string $sourceCompanyId, array $previous): array
    {
        DB::assertReadSnapshot();
        $prior = array_filter($previous, fn($row) => ($row['kind'] ?? null) === self::KIND);
        $priorIds = array_values(array_filter(array_map(fn($row) => $row['document']['retention_id'] ?? null, $prior)));
        $range = [$from, $to];
        $sourceRows = $this->observedRows($range, $priorIds);
        $bookDocs = SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)
            ->where('source_company_id', $sourceCompanyId)->where('kind', 'sale_invoice');
        $eventEntries = JournalEntry::whereBetween('accounting_date', $range)->whereNotNull('posted_at')->select('id');
        $nativeIds = array_unique([...$sourceRows->pluck('id')->map(fn($id) => (string) $id)->all(), ...$priorIds]);
        $bookRows = $this->bounded(Retention::whereIn('direction', ['received', 'issued'])->whereIn('status', ['effective', 'applied', 'reversed'])
            ->where(fn($scope) => $scope->whereBetween('event_date', $range)
                ->orWhereIn('journal_entry_id', clone $eventEntries)->orWhereIn('reversal_entry_id', $eventEntries)
                ->orWhere(fn($native) => $native->where('direction', 'received')
                    ->whereIn('source_document_id', (clone $bookDocs)->select('id'))
                    ->whereIn('snapshot->native->id', $nativeIds))));
        if ($sourceRows->isEmpty() && $bookRows->isEmpty() && !$prior) { return []; }

        $nativeRows = $sourceRows->merge($this->observedRows(null, $bookRows->pluck('snapshot.native.id')->filter()->all()))->unique('id');
        $headers = $this->bounded($this->reader->attributedSalesQuery()->whereIn('id', $nativeRows->pluck('document_id')))->keyBy('id');
        $nativeDocuments = $this->bounded((clone $bookDocs)->whereIn('source_id',
            $headers->keys()->map(fn($id) => 'documents:' . $id)))->keyBy('source_id');
        $documents = $this->bounded(SourceDocument::whereIn('id', $bookRows->pluck('source_document_id')))->keyBy('id');
        $parties = $this->bounded(ThirdParty::whereIn('id', $bookRows->pluck('third_party_id')->unique())
            ->select('id', 'name', 'tax_id'))->keyBy('id');
        $versions = $this->bounded(SourceVersion::whereIn('source_document_id', $bookRows->pluck('source_document_id'))
            ->whereIn('revision', $bookRows->pluck('snapshot.invoice_revision')->filter()->unique()))->keyBy(fn($v) => $v->source_document_id . ':' . $v->revision);
        $nativeVersions = $this->bounded(SourceVersion::whereIn('source_document_id', $nativeDocuments->pluck('id'))
            ->whereIn('revision', $nativeDocuments->pluck('source_revision')->unique()))->keyBy(fn($v) => $v->source_document_id . ':' . $v->revision);
        $entryIds = $bookRows->pluck('journal_entry_id')->merge($bookRows->pluck('reversal_entry_id'))->filter()->unique();
        $entries = $this->bounded(JournalEntry::with('lines')->whereIn('id', $entryIds))->keyBy('id');
        $allocations = $this->bounded(SettlementAllocation::whereIn('journal_entry_id', $bookRows->pluck('journal_entry_id')->filter()->unique()))->groupBy('journal_entry_id');

        $records = [];
        foreach ($nativeRows as $row) {
            $invoice = $headers->get($row->document_id);
            if (!$invoice) { continue; }
            $nativeId = (string) $row->id;
            $generation = NativeSalesChange::generation($invoice->external_id ?? null);
            $identity = $this->identity($nativeId, $row->tax_kind, $generation, $row->document_id);
            try { $current = $this->source->observe($row, $invoice, $sourceCompanyId); }
            catch (ApiProblem) { continue; }
            $nativeDocument = $nativeDocuments->get('documents:' . $invoice->id);
            $version = $nativeDocument ? $nativeVersions->get($nativeDocument->id . ':' . $nativeDocument->source_revision) : null;
            $linkedDocument = $generation !== null && $this->ownGeneration($version) === $generation ? $nativeDocument?->id : null;
            $records[$identity] = $this->record($identity, $nativeId, (int) $row->document_id,
                trim($invoice->series . '-' . $invoice->number, '-'), $linkedDocument, $row->tax_kind);
            $records[$identity]['current'] = ['id' => $nativeId, 'voucher_date' => $row->voucher_date, ...$current];
        }
        foreach ($bookRows as $book) {
            $doc = $documents->get($book->source_document_id);
            if (!$doc) { continue; }
            $nativeInvoice = $book->direction === 'received' && SourceOrigin::isNative($doc->origin) &&
                $doc->source_instance_id === SourceOrigin::INSTANCE && (string) $doc->source_company_id === $sourceCompanyId &&
                $doc->kind === 'sale_invoice' && preg_match('/^documents:([1-9][0-9]{0,9})$/D', $doc->source_id, $matches);
            $id = $book->snapshot['native']['id'] ?? null;
            $version = $versions->get($doc->id . ':' . ($book->snapshot['invoice_revision'] ?? ''));
            $generation = $this->ownGeneration($version);
            $native = $nativeInvoice && is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) &&
                ($book->snapshot['native']['invoice_id'] ?? null) === $matches[1] &&
                ($book->snapshot['native']['source_company_id'] ?? null) === $sourceCompanyId && $generation !== null;
            $identity = $native ? $this->identity($id, $book->kind, $generation, (int) $matches[1]) : 'retention-book:' . $book->id;
            $records[$identity] ??= $this->record($identity, $native ? $id : null, $nativeInvoice ? (int) $matches[1] : null,
                $doc->number, $doc->id, $book->kind);
            if (!$native) {
                $records[$identity]['source_kind'] = $book->direction === 'issued' ? 'purchases' : 'sales';
                $records[$identity]['book_only'] = true;
                $records[$identity]['document']['third_party_id'] = $doc->third_party_id;
            }
            $records[$identity]['document']['source_document_id'] = $doc->id;
            $observation = $this->bookObservation($book, $entries, $allocations->get($book->journal_entry_id, collect()), $to);
            if ($party = $parties->get($book->third_party_id)) {
                $observation['party'] = ['name' => $party->name, 'tax_id' => $party->tax_id];
            }
            $records[$identity]['received'][] = $observation;
        }
        foreach ($prior as $identity => $row) {
            if (!empty($row['book_only'])) { continue; }
            $records[$identity] ??= $this->record($identity, $row['document']['retention_id'], $row['document']['native_id'],
                $row['document']['number'], $row['document']['source_document_id'], $row['tax']);
            $records[$identity]['previous_observation'] = $row['current'] ?? $row['previous_observation'] ?? null;
        }
        foreach ($records as &$record) {
            usort($record['received'], fn($a, $b) => strcmp($a['id'], $b['id']));
            $record['issues'] = $this->differences($record, $range);
            $record['metrics'] = $this->metrics($record, $range);
        }
        unset($record);
        return array_values($records);
    }

    private function observedRows(?array $range, array $included): Collection
    {
        if ($range === null && !$included || !DB::getSchemaBuilder()->hasTable('document_received_retentions')) { return collect(); }
        $invoices = $this->reader->attributedSalesQuery()->where('document_type_id', '01')->select('id');
        return $this->bounded(DB::table('document_received_retentions')->whereIn('document_id', $invoices)->whereIn('tax_kind', ['IVA', 'ISLR'])
            ->where(function ($scope) use ($range, $included) {
                $scope->whereIn('id', $included);
                if ($range !== null) {
                    $scope->orWhereBetween('voucher_date', $range)
                        ->orWhereBetween('reversed_at', [$range[0] . ' 00:00:00', $range[1] . ' 23:59:59.999999']);
                }
            }));
    }

    private function bounded($query): Collection
    {
        $rows = $query->limit(ReconciliationDataset::MAX_RECORDS + 1)->get();
        if ($rows->count() > ReconciliationDataset::MAX_RECORDS) {
            throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'El alcance de retenciones supera el límite del corte. Selecciona un intervalo menor.', 413);
        }
        return $rows;
    }

    private function ownGeneration(?SourceVersion $version): ?string
    {
        if (!$version || app(SourceHistoryService::class)->integrity($version)['state'] !== 'verified') { return null; }
        $facts = $version->snapshot;
        return NativeSourceObservation::verified($facts) && NativeDocumentAttribution::matched($facts['source_attribution'] ?? null)
            ? ($facts['source_generation_hash'] ?? null) : null;
    }

    private function identity(string $id, string $tax, ?string $generation, int $document): string
    {
        return 'retention-sab:' . H::content([$id, $tax, $generation, $document]);
    }

    public function removedSealedRecord(object $observation, string $generation): array
    {
        $voucher = $observation->voucher;
        $identity = $this->identity($voucher->id, $voucher->tax_kind, $generation, (int) $voucher->document_id);
        $record = $this->record($identity, $voucher->id, (int) $voucher->document_id,
            'Retención ' . $observation->voucher_number, null, $voucher->tax_kind);
        $record['issues'][] = 'retention_source_removed_after_seal';
        return $record;
    }

    private function record(string $identity, ?string $id, ?int $nativeDocument, string $number, ?string $document, string $tax): array
    {
        return ['identity' => $identity, 'kind' => self::KIND, 'source_kind' => 'sales', 'tax' => $tax,
            'document' => ['native_id' => $nativeDocument, 'source_id' => $nativeDocument ? 'documents:' . $nativeDocument : null,
                'source_document_id' => $document, 'number' => $number, 'retention_id' => $id],
            'current' => null, 'received' => [], 'issues' => [], 'metrics' => []];
    }

    private function bookObservation(Retention $book, Collection $entries, Collection $allocations, string $through): array
    {
        $snap = $book->snapshot ?? [];
        $entry = $entries->get($book->journal_entry_id);
        $reversal = $entries->get($book->reversal_entry_id);
        $effect = $entry?->metadata['financial_effect'] ?? [];
        $state = $book->status === 'effective' && $entry && !$entry->posted_at ? 'pending' : 'unverifiable';
        $applied = null;
        if ($entry?->posted_at && ($effect['kind'] ?? null) === 'retention' && ($effect['retention_id'] ?? null) === $book->id &&
            ($effect['invoice_id'] ?? null) === $book->source_document_id && ($effect['retention_kind'] ?? null) === $book->kind &&
            ($effect['direction'] ?? null) === $book->direction && $allocations->isNotEmpty()) {
            try {
                FinancialEffects::sameLines($entry->lines, $effect['lines']);
                if ($reversal?->posted_at) {
                    $inverse = $entry->lines->map(fn($line) => [...$line->toArray(), 'debit' => $line->credit, 'credit' => $line->debit])->all();
                    FinancialEffects::sameLines($reversal->lines, $inverse);
                }
                $amount = D::sum($allocations->pluck('original_amount'));
                $amountMatches = $amount->isEqualTo(D::of(D::represent($snap['exact']['applied_amount'])));
                $live = $book->status === 'applied' && !$reversal && !$book->reversal_entry_id &&
                    $allocations->every(fn($a) => $a->reversal_entry_id === null);
                $reversed = $book->status === 'reversed' && $reversal?->posted_at && $reversal->reversal_of === $entry->id &&
                    $allocations->every(fn($a) => $a->reversal_entry_id === $reversal->id);
                if ($amountMatches && ($live || $reversed)) {
                    $state = $live ? 'applied' : 'reversed';
                    $applied = D::fraction($amount);
                }
            } catch (\Throwable) {
                // The cut exposes the unverifiable effect as a difference.
            }
        }
        $observedState = $state;
        $postedOn = $entry?->accounting_date?->toDateString();
        $reversedOn = $reversal?->accounting_date?->toDateString();
        if (in_array($state, ['applied', 'reversed'], true)) {
            if ($postedOn > $through) {
                $state = 'pending';
                $applied = null;
            } elseif ($state === 'reversed' && $reversedOn > $through) {
                $state = 'applied';
            }
        }
        $voucher = array_intersect_key($snap, array_flip(['kind', 'number', 'event_date', 'currency', 'exchange_rate', 'concept', 'exact', 'native']));
        $voucher['exact'] = array_intersect_key($voucher['exact'] ?? [], array_flip(self::OPERANDS));
        return ['id' => $book->id, 'direction' => $book->direction, 'state' => $state, 'observed_state' => $observedState, 'voucher' => $voucher, 'invoice_currency' => $snap['invoice_currency'] ?? null,
            'entry_id' => $entry?->id, 'entry_reference' => $entry?->reference, 'accounting_date' => $postedOn,
            'reversal_entry_id' => $reversal?->id, 'reversal_date' => $reversedOn,
            'applied_original' => $applied];
    }

    private function differences(array $record, array $range): array
    {
        $observation = $record['current'];
        $previous = $record['previous_observation'] ?? null;
        $issues = [];
        if (!empty($record['book_only'])) {
            return in_array($record['received'][0]['state'], ['applied', 'reversed'], true)
                ? ['retention_native_evidence_missing']
                : ['retention_native_evidence_missing', 'retention_book_effect_differs'];
        }
        if ($observation === null) { return ['retention_source_unavailable']; }
        if ($previous && H::content($previous) !== H::content($observation)) { $issues[] = 'retention_source_changed'; }
        if ($observation['reversal_requested']) { $issues[] = 'retention_source_reversal_pending'; }
        if (in_array($observation['status'], ['pending_validation', 'invalid'], true)) { $issues[] = 'retention_source_pending_or_invalid'; }
        $sourceReversal = $this->nativeReversalDate($observation);
        if ($sourceReversal !== null && $sourceReversal > $range[1] && $observation['voucher_date'] <= $range[1]) {
            $issues[] = 'retention_source_cut_state_unverified';
        }
        if ($this->inRange($sourceReversal, $range) && !isset($observation['reversed_applied_original'])) {
            $issues[] = 'retention_reversal_amount_unverified';
        }
        if (!$observation['voucher']) { return [...$issues, 'retention_source_unverifiable']; }
        if (!$record['received']) {
            if (in_array($observation['status'], ['applied', 'reversed'], true)) { $issues[] = 'retention_book_effect_missing'; }
            return $issues;
        }
        if (count($record['received']) !== 1) { return [...$issues, 'retention_book_effect_ambiguous']; }
        $book = $record['received'][0];
        if ($book['state'] === 'pending' && in_array($book['observed_state'], ['applied', 'reversed'], true)) {
            $issues[] = 'retention_book_application_after_cut';
        }
        $voucher = $observation['voucher'];
        $frozen = $book['voucher'];
        if ($observation['status'] === 'reversed') {
            unset($voucher['exact']['applied_amount'], $frozen['exact']['applied_amount']);
        }
        if ($book['observed_state'] !== $observation['status'] || $book['invoice_currency'] !== $observation['invoice_currency'] ||
            H::content($frozen) !== H::content($voucher)) {
            $issues[] = 'retention_book_effect_differs';
        }
        $bookReversal = $book['reversal_date'] ?? null;
        if ($book['observed_state'] === 'reversed' && $sourceReversal !== null &&
            ($this->inRange($sourceReversal, $range) || $this->inRange($bookReversal, $range))) {
            if ($bookReversal !== $sourceReversal) {
                $issues[] = 'retention_reversal_dates_differ';
            }
            if (isset($observation['reversed_applied_original'], $book['applied_original']) &&
                $book['invoice_currency'] === $observation['invoice_currency'] &&
                !D::of($observation['reversed_applied_original'])->isEqualTo(D::of($book['applied_original']))) {
                $issues[] = 'retention_reversal_amount_differs';
            }
        }
        return $issues;
    }

    private function nativeReversalDate(?array $observation): ?string
    {
        if (($observation['status'] ?? null) !== 'reversed') { return null; }
        return substr((string) ($observation['reversed_at'] ?? ''), 0, 10) ?: null;
    }

    private function inRange(?string $date, array $range): bool
    {
        return $date !== null && $date >= $range[0] && $date <= $range[1];
    }

    private function reversalMetric(array $record, string $side, string $date, ?string $currency, ?array $amount): array
    {
        return ['scope' => 'retention_reversals', 'basis' => 'reversal_date', 'date' => $date,
            'currency' => $currency, 'source_kind' => $record['source_kind'], 'type' => $record['tax'],
            'state' => 'reversed', 'side' => $side, 'amounts' => [
                'applied' => $amount === null ? null : D::fraction(D::of($amount)->negated()),
            ]];
    }

    private function metrics(array $record, array $range): array
    {
        $out = [];
        $current = $record['current'];
        $voucher = $current['voucher'] ?? null;
        $date = $current['voucher_date'] ?? '';
        if ($date >= $range[0] && $date <= $range[1]) {
            $out[] = ['scope' => 'retention_vouchers', 'basis' => 'voucher_date', 'date' => $date,
                'currency' => $voucher['currency'] ?? null, 'source_kind' => 'sales', 'type' => $record['tax'],
                'state' => $voucher ? $current['status'] : 'unverifiable',
                'side' => 'source', 'amounts' => ['base' => $voucher['exact']['base'] ?? null, 'retained' => $voucher['exact']['amount'] ?? null]];
        }
        $sourceReversal = $this->nativeReversalDate($current);
        if ($this->inRange($sourceReversal, $range)) {
            $out[] = $this->reversalMetric($record, 'source', $sourceReversal,
                $voucher ? $current['invoice_currency'] : null, $current['reversed_applied_original'] ?? null);
        }
        foreach ($record['received'] as $book) {
            if ($book['state'] === 'reversed' && $this->inRange($book['reversal_date'], $range)) {
                $out[] = $this->reversalMetric($record, 'accounting', $book['reversal_date'],
                    $book['invoice_currency'], $book['applied_original']);
            }
            $voucher = $book['voucher'];
            $date = $voucher['event_date'] ?? '';
            if (!in_array($book['state'], ['applied', 'reversed'], true) || $date < $range[0] || $date > $range[1]) { continue; }
            $out[] = ['scope' => 'retention_vouchers', 'basis' => 'voucher_date', 'date' => $date,
                'currency' => $voucher['currency'], 'source_kind' => $record['source_kind'], 'type' => $record['tax'], 'state' => $book['state'],
                'side' => 'accounting', 'amounts' => ['base' => $voucher['exact']['base'], 'retained' => $voucher['exact']['amount']]];
        }
        return $out;
    }
}
