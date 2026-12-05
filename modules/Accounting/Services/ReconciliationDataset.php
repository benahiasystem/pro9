<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, SourceOrigin};
use Modules\Accounting\Models\{FiscalRecord, SourceDocument, SourceVersion, JournalEntry, OpenItem, Settlement, SettlementAllocation};
use Modules\Accounting\Support\{NativePaymentMovement, TenantDB as DB, ReconciliationHash};

/** Reads one tenant snapshot; never receives documents or changes the ledger. */
final class ReconciliationDataset
{
    public const MAX_RECORDS = 5000;
    private const SOURCES = ['sales' => ['documents', 'document_payments', 'document_id'], 'purchases' => ['purchases', 'purchase_payments', 'purchase_id']];

    private const COMMERCIAL_PAYMENT_SOURCES = [
        'quotations' => ['quotation_payments', 'quotation_id', \Modules\Sale\Models\QuotationPayment::class],
        'technical_services' => ['technical_service_payments', 'technical_service_id', \Modules\Sale\Models\TechnicalServicePayment::class],
    ];

    private function bounded($query): mixed
    {
        $rows = $query->limit(self::MAX_RECORDS + 1)->get();
        if ($rows->count() > self::MAX_RECORDS) { throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'La captura supera 5.000 registros. Selecciona un intervalo menor; no se publicará una conciliación parcial.', 413); }
        return $rows;
    }

    private function inside(?string $date, string $from, string $to): bool
    {
        return $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && $date >= $from && $date <= $to;
    }

    private function fraction(mixed $value): ?array
    {
        try { if ($value === null || is_float($value)) { return null; } return D::fraction($value); }
        catch (\Throwable) { return null; }
    }

    private function operand(object $row, string $field): ?array
    {
        try { return D::fraction(D::readRequired($row, $field)); }
        catch (\Throwable) { return null; }
    }

    private function metric(string $scope, string $basis, ?string $date, ?string $currency, string $kind, string $type, string $state, string $side, array $amounts, string $from, string $to): ?array
    {
        if (!$this->inside($date, $from, $to)) { return null; }
        if (!$currency) { $amounts = array_fill_keys(array_keys($amounts), null); }
        return compact('scope', 'basis', 'date', 'currency', 'type', 'state', 'side', 'amounts') + ['source_kind' => $kind];
    }

    private function headerAmounts(array $snapshot): array
    {
        $fields = ['base' => 'total_value', 'vat' => 'total_igv', 'taxes' => 'total_taxes', 'total' => 'total']; $out = [];
        foreach ($fields as $name => $native) { $out[$name] = $this->fraction($snapshot['exact'][$native] ?? $snapshot['amounts'][$native] ?? null); }
        return $out;
    }

    private function state(?array $snapshot): string
    {
        if (!$snapshot || ($snapshot['availability'] ?? null) === 'missing') { return 'unavailable'; }
        if (!empty($snapshot['deleted_at'])) { return 'deleted'; }
        $state = $snapshot['state'] ?? '';
        if (in_array($state, \App\Models\Tenant\ModelTenant::VOIDED_REJECTED_IDS, true)) { return 'voided_or_rejected'; }
        return in_array($state, \App\Models\Tenant\ModelTenant::STATE_TYPES_ACCEPTED, true) ? 'active' : 'requires_review';
    }

    private function nativeHeader(string $kind, object $row): array
    {
        try { $snapshot = app(SabSourceReader::class)->reconciliationSnapshot($kind, $row); }
        catch (\Throwable) {
            // Keep identifiable source evidence without inventing operands or
            // copying arbitrary customer JSON/credentials into the manifest.
            $snapshot = ['source_id' => self::SOURCES[$kind][0] . ':' . $row->id, 'id' => $row->id, 'source_kind' => $kind, 'number' => trim(($row->series ?? '') . '-' . ($row->number ?? ''), '-'), 'document_type' => (string) ($row->document_type_id ?? ''), 'issue_date' => (string) ($row->date_of_issue ?? ''), 'currency' => $row->currency_type_id ?? null, 'state' => (string) ($row->state_type_id ?? ''), 'unverifiable' => true, 'exact' => []];
            foreach (['total', 'total_value', 'total_igv', 'total_taxes', 'exchange_rate_sale'] as $field) { $snapshot['exact'][$field] = $this->operand($row, $field); }
            $snapshot['hash'] = ReconciliationHash::content($snapshot);
        }
        if (!empty($row->deleted_at)) { $snapshot['deleted_at'] = (string) $row->deleted_at; }
        if (!isset($snapshot['source_attribution'])) {
            $snapshot = \Modules\Accounting\Support\NativeSourceObservation::seal($snapshot, \Modules\Accounting\Domain\NativeDocumentAttribution::observe($kind, $row, app(\Modules\Accounting\Domain\CompanyContext::class)->company()->tax_id));
        } elseif (!empty($row->deleted_at)) {
            // The deletion marker is part of this observation, even though the
            // historical commercial digest has its original bounded contract.
            $attribution = $snapshot['source_attribution']; unset($snapshot['source_attribution'], $snapshot['observation']);
            $snapshot = \Modules\Accounting\Support\NativeSourceObservation::seal($snapshot, $attribution);
        }
        return app(SabSourceReader::class)->redactUnattributedSale($snapshot);
    }

    /** Previous records are verified immutable observations, not applied payments. */
    public function capture(string $from, string $to, array $link, array $previous = [], bool $fiscalCut = false): array
    {
        DB::assertReadSnapshot(); $records = []; $native = []; $paymentRows = []; $candidateIds = ['sales' => [], 'purchases' => []];
        $reader = app(SabSourceReader::class);
        foreach (self::SOURCES as $kind => [$table, $payments, $parent]) {
            $headers = DB::table($table)->select('id')->where(function ($range) use ($kind, $from, $to, $reader) {
                $range->whereBetween('date_of_issue', [$from, $to]);
                if ($kind === 'sales') {
                    foreach ($this->commercialPaymentDates('documents', $from, $to) as $field => $paymentsInRange) {
                        $range->orWhere(fn($commercial) => $commercial->whereIn($field, $paymentsInRange)
                            ->where('document_type_id', '01')->whereIn('id', $reader->attributedSalesQuery()->select('id')));
                    }
                }
            });
            $flows = DB::table($payments);
            if ($kind === 'purchases') {
                $flows->whereBetween('date_of_payment', [$from, $to]);
                $reader->ownPurchaseCandidates($headers, 'purchases.id');
                $reader->ownPurchaseCandidates($flows, 'purchase_payments.purchase_id');
            } else {
                $postings = JournalEntry::whereBetween('accounting_date', [$from, $to])->whereNotNull('posted_at');
                $datedOrdinary = Settlement::whereNotNull('ordinary_change_payment_id')
                    ->where(fn($entries) => $entries->whereIn('journal_entry_id', (clone $postings)->select('id'))
                        ->orWhereIn('journal_entry_id', $postings->whereNotNull('reversal_of')->select('reversal_of')));
                $flows->where(fn($rows) => $rows->whereBetween('date_of_payment', [$from, $to])
                    ->orWhere(fn($reversals) => $reversals
                        ->whereBetween('reversed_at', [$from . ' 00:00:00', $to . ' 23:59:59.999999'])
                        ->whereIn('document_id', $reader->attributedSalesQuery()->select('id')))
                    ->orWhereIn('id', $datedOrdinary->select('ordinary_change_payment_id')));
            }
            foreach ($this->bounded($headers) as $row) { $candidateIds[$kind][(int) $row->id] = true; }
            $paymentRows[$kind] = $this->bounded($flows)->keyBy('id')->all();
            foreach ($paymentRows[$kind] as $row) { $candidateIds[$kind][(int) $row->{$parent}] = true; }
        }
        $datedDocuments = $this->bounded(SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', $link['id'])->whereBetween('issue_date', [$from, $to]));
        $bookDocumentIds = SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])
            ->where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', $link['id'])->select('id');
        $datedPostings = JournalEntry::whereBetween('accounting_date', [$from, $to])->whereNotNull('posted_at');
        $datedReversals = (clone $datedPostings)->whereNotNull('reversal_of');
        $datedEntries = $this->bounded(JournalEntry::whereNotNull('posted_at')->whereIn('source_document_id', clone $bookDocumentIds)
            ->where(fn($entries) => $entries->whereBetween('accounting_date', [$from, $to])
                ->orWhereIn('id', (clone $datedReversals)->select('reversal_of'))));
        $openingEntries = JournalEntry::whereNotNull('posted_at')->where(fn($query) =>
            $query->whereBetween('accounting_date', [$from, $to])
                ->orWhereIn('id', (clone $datedReversals)->select('reversal_of')));
        $datedApplications = SettlementAllocation::where(fn($query) =>
            $query->whereIn('journal_entry_id', (clone $datedPostings)->select('id'))
                ->orWhereIn('reversal_entry_id', (clone $datedReversals)->select('id')))
            ->select('open_item_id');
        $changedItems = OpenItem::whereIn('source_document_id', clone $bookDocumentIds)
            ->where(fn($query) => $query->whereIn('id', $datedApplications)
                ->orWhere(fn($opening) => $opening->where('is_opening', true)
                    ->whereIn('opening_entry_id', $openingEntries->select('id'))))
            ->select('source_document_id');
        $postedDocuments = $this->bounded(SourceDocument::where(fn($query) =>
            $query->whereIn('id', $datedEntries->pluck('source_document_id'))->orWhereIn('id', $changedItems)));
        $fiscalDocuments = $this->bounded(SourceDocument::whereIn('id', (clone $bookDocumentIds))
            ->whereIn('id', FiscalRecord::whereBetween('event_date', [$from, $to])
                ->whereIn('status', ['validated', 'voided', 'source_changed'])->select('source_document_id')));
        foreach ($datedDocuments->merge($postedDocuments)->merge($fiscalDocuments) as $document) {
            foreach (self::SOURCES as $kind => [$table]) { if (preg_match('/^' . $table . ':([0-9]+)$/D', $document->source_id, $match)) { $candidateIds[$kind][(int) $match[1]] = true; } }
        }
        $previousById = [];
        foreach ($previous as $record) {
            $previousById[$record['identity']] = $record;
            foreach (self::SOURCES as $kind => [$table, $payments, $parent]) {
                if (preg_match('/^' . $table . ':([0-9]+)$/D', $record['identity'], $match)) { $candidateIds[$kind][(int) $match[1]] = true; }
                if (preg_match('/^' . $payments . ':([0-9]+)$/D', $record['identity'], $match)) {
                    $query = DB::table($payments)->where('id', (int) $match[1]);
                    if ($kind === 'purchases') { $reader->ownPurchaseCandidates($query, 'purchase_payments.purchase_id'); }
                    $current = $query->first();
                    if ($current) { $paymentRows[$kind][$current->id] = $current; $candidateIds[$kind][(int) $current->{$parent}] = true; }
                    elseif (isset($record['document']['native_id'])) { $candidateIds[$kind][(int) $record['document']['native_id']] = true; }
                }
            }
        }
        $sourceIds = [];
        foreach (self::SOURCES as $kind => [$table]) {
            if (count($candidateIds[$kind]) > self::MAX_RECORDS) { throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'El conjunto de documentos supera el límite de captura.', 413); }
            if ($kind === 'purchases') {
                foreach (array_keys($candidateIds[$kind]) as $id) {
                    if ($snapshot = $reader->visiblePurchase($id)) { $native[$table . ':' . $id] = $snapshot; }
                }
            } else {
                foreach ($this->bounded(DB::table($table)->whereIn('id', array_keys($candidateIds[$kind]))) as $row) { $native[$table . ':' . $row->id] = $this->nativeHeader($kind, $row); }
            }
            foreach (array_keys($candidateIds[$kind]) as $id) { $sourceIds[] = $table . ':' . $id; }
        }
        $documents = $this->bounded(SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', $link['id'])->whereIn('source_id', $sourceIds))->keyBy('source_id');
        $versions = $this->bounded(SourceVersion::join('accounting_source_documents as d', function ($join) { $join->on('d.id', '=', 'accounting_source_versions.source_document_id')->on('d.organization_id', '=', 'accounting_source_versions.organization_id')->on('d.company_id', '=', 'accounting_source_versions.company_id')->on('d.source_revision', '=', 'accounting_source_versions.revision'); })->whereIn('accounting_source_versions.source_document_id', $documents->pluck('id'))->select('accounting_source_versions.*'))->keyBy('source_document_id');
        $entries = $this->bounded(JournalEntry::whereIn('source_document_id', $documents->pluck('id'))->whereNotNull('posted_at'));
        $reversals = $this->bounded(JournalEntry::whereIn('reversal_of', $entries->pluck('id'))->whereNotNull('posted_at'))->keyBy('reversal_of');
        $entriesByDocument = $entries->groupBy('source_document_id');
        $openingItems = $this->openingEvidence($documents->pluck('id')->all(), $to);
        $fiscalRows = $this->bounded(FiscalRecord::whereIn('source_document_id', $documents->pluck('id'))
            ->whereBetween('event_date', [$from, $to])->whereIn('status', ['validated', 'voided', 'source_changed'])
            ->orderBy('event_date')->orderBy('id'))->map(function (FiscalRecord $record) {
                return ['id' => $record->id, 'document_id' => $record->source_document_id,
                    'kind' => $record->kind, 'status' => $record->status, 'version' => $record->version, 'profile' => $record->profile,
                    'fiscal_date' => $record->event_date->toDateString(),
                    'number' => $record->rule_snapshot['document']['number'] ?? null, 'rule_snapshot' => $record->rule_snapshot,
                    ...$record->projectedAmounts()];
            })->all();
        $fiscalEvidence = app(FiscalRegisterLedger::class)->evidence($fiscalRows, $to);
        $fiscalByDocument = [];
        $fiscalSnapshots = [];
        foreach ($fiscalRows as $row) {
            $evidence = $fiscalEvidence[$row['id']];
            $fiscalSnapshots[$row['id']] = $row['rule_snapshot'];
            $fiscalByDocument[$row['document_id']][] = [
                ...array_diff_key($row, ['rule_snapshot' => true]),
                'snapshot_sha256' => ReconciliationHash::content($row['rule_snapshot']), 'ledger' => $evidence,
            ];
        }
        $vatComparison = app(NativeVatComparison::class);
        $vatSales = $documents->filter(fn($document, $identity) => str_starts_with($identity, 'documents:')
            && isset($fiscalByDocument[$document->id]))->keys()->map(fn($identity) => (int) substr($identity, 10))->all();
        $nativeVat = $vatComparison->observeSales($vatSales, self::MAX_RECORDS);
        $commercialOrigins = $this->commercialOrigins(array_keys($candidateIds['sales']));
        foreach (self::SOURCES as $kind => [$table]) {
            foreach (array_keys($candidateIds[$kind]) as $id) {
                $identity = $table . ':' . $id; $current = $native[$identity] ?? null; $document = $documents->get($identity); $version = $document ? $versions->get($document->id) : null;
                if ($kind === 'purchases' && !$current && !$document && !isset($previousById[$identity])) { continue; }
                if (($current['attribution_evidence']['state'] ?? '') === 'native_mismatch' && !$document && !isset($previousById[$identity])) { continue; }
                $applied = $version?->snapshot; $issues = []; $metrics = []; $integrity = $version ? app(SourceHistoryService::class)->integrity($version) : null;
                if (($current['availability'] ?? '') === 'attribution_unverifiable') { $issues[] = 'source_attribution_unverifiable'; }
                if ($kind === 'purchases' && !$current) { $issues[] = 'purchase_attribution_unverifiable'; }
                if (!$current || $this->state($current) === 'deleted') { $issues[] = 'source_unavailable'; }
                if (!$document) { $issues[] = 'document_not_received'; }
                elseif (!$version || ($integrity['state'] ?? '') !== 'verified' || !hash_equals((string) ($document->metadata['source_hash'] ?? ''), $version->hash)) { $issues[] = 'applied_history_unverifiable'; }
                if ($kind === 'sales' && $version && (!is_array($applied) || !\Modules\Accounting\Support\NativeSourceObservation::verified($applied) || !\Modules\Accounting\Domain\NativeDocumentAttribution::matched($applied['source_attribution'] ?? null))) {
                    // Integrity of an old commercial snapshot is not evidence
                    // of its issuer. Keep its own book amounts, with the gap
                    // explicitly identified; today's issuer cannot fill it.
                    $issues[] = 'applied_attribution_unverifiable';
                }
                if ($kind === 'sales' && $document && $current && ($current['availability'] ?? '') !== 'attribution_unverifiable') {
                    try { app(SabSourceReader::class)->assertSalesObservationCurrent($document, $current); }
                    catch (ApiProblem) { $issues[] = 'source_attribution_review_required'; }
                }
                if ($kind === 'purchases' && $version && (!is_array($applied) ||
                        !\Modules\Accounting\Support\NativeSourceObservation::verified($applied) || !isset($applied['purchase_review']))) {
                    $issues[] = 'applied_attribution_unverifiable';
                }
                if ($kind === 'purchases' && $document && $current) {
                    try { $reader->assertPurchaseObservationCurrent($document, $current); }
                    catch (ApiProblem) { $issues[] = 'source_attribution_review_required'; }
                }
                if ($current && (!empty($current['unverifiable']) || array_filter($this->headerAmounts($current), fn($x) => $x === null))) { $issues[] = 'source_amounts_unverifiable'; }
                if ($current && !in_array($current['document_type'] ?? '', ['01', '07', '08'], true)) { $issues[] = 'source_type_requires_review'; }
                if ($current && !in_array($current['currency'] ?? '', ['VES', 'USD'], true)) { $issues[] = 'source_currency_requires_review'; }
                if ($this->state($current) === 'requires_review') { $issues[] = 'source_state_requires_review'; }
                if ($current && $document && $version) {
                    try { if (!hash_equals(app(SourceIncidentService::class)->effectiveHash($document), $current['hash'])) { $issues[] = 'source_revision_differs'; } }
                    catch (\Throwable) { $issues[] = 'source_decision_unverifiable'; }
                }
                foreach (['source' => $current, 'received' => $applied] as $side => $snapshot) {
                    if ($snapshot) { $m = $this->metric('documents', 'issue_date', $snapshot['issue_date'] ?? null, $snapshot['currency'] ?? null, $kind, $snapshot['document_type'] ?? 'unknown', $this->state($snapshot), $side, $this->headerAmounts($snapshot), $from, $to); if ($m) { $metrics[] = $m; } }
                }
                $book = [];
                $documentEntries = $entriesByDocument->get($document?->id, collect());
                $linkedReversals = $reversals->toBase()->only($documentEntries->pluck('id')->all());
                foreach ($documentEntries->concat($linkedReversals)->unique('id')->sortBy('id') as $entry) {
                    $accountingDate = $entry->accounting_date->toDateString();
                    $reversal = $reversals->get($entry->id);
                    $reversedThroughCut = $reversal && $reversal->accounting_date->toDateString() <= $to;
                    $active = !$entry->reversal_of && $accountingDate <= $to && !$reversedThroughCut;
                    $book[] = [...$entry->only(['id', 'reference', 'source_revision', 'status', 'reversal_of', 'total_debit', 'total_credit']), 'accounting_date' => $accountingDate, 'active_effect' => $active, 'reversal_id' => $reversal?->id];
                    if ($active && $entry->source_revision !== $document->source_revision) { $issues[] = 'posted_revision_differs'; }
                    $m = $this->metric('ledger', 'accounting_date', $accountingDate, 'VES', $kind, 'journal_entry', $active ? 'active' : 'reversed', 'accounting', ['debit' => $this->fraction($entry->total_debit), 'credit' => $this->fraction($entry->total_credit)], $from, $to); if ($m) { $metrics[] = $m; }
                }
                $activeEntries = array_filter($book, fn($entry) => $entry['active_effect']); $openings = $openingItems->get($document?->id, collect())->all();
                if ($this->state($current) === 'active' && $document && !$activeEntries && !$openings) { $issues[] = 'document_not_posted'; }
                if ($this->state($current) === 'voided_or_rejected' && ($activeEntries || $openings)) { $issues[] = 'inactive_source_has_active_effect'; }
                if (count($activeEntries) > 1 || ($activeEntries && $openings)) { $issues[] = 'multiple_active_source_effects'; }
                $fiscal = $fiscalByDocument[$document?->id] ?? [];
                foreach ($fiscal as &$event) {
                    $attributionVerified = !array_intersect($issues, [
                        'source_unavailable', 'source_attribution_unverifiable', 'source_attribution_review_required',
                        'purchase_attribution_unverifiable', 'applied_attribution_unverifiable', 'applied_history_unverifiable',
                    ]);
                    $event['native_comparison'] = $this->compareFiscalHeader($event, $fiscalSnapshots[$event['id']],
                        $attributionVerified ? $current : null);
                    if ($event['native_comparison']['status'] === 'different') { $issues[] = 'fiscal_native_header_differs'; }
                    $frozen = $fiscalSnapshots[$event['id']];
                    $sameRevision = $version && (int) ($frozen['source_revision'] ?? 0) === (int) $version->revision
                        && !in_array('source_revision_differs', $issues, true)
                        && !in_array('source_decision_unverifiable', $issues, true);
                    $event['native_vat_comparison'] = ['status' => 'unverified'];
                    if ($sameRevision && $event['native_comparison']['status'] === 'matched') {
                        if ($kind === 'purchases') {
                            $event['native_vat_comparison'] = $vatComparison->comparePurchase($current, $frozen, $this->headerAmounts($current));
                        } elseif (isset($nativeVat[$id])) {
                            $event['native_vat_comparison'] = $vatComparison->compareSale($nativeVat[$id], $frozen, $this->headerAmounts($current));
                        }
                    }
                    if ($event['native_comparison']['status'] === 'matched' &&
                        $event['native_vat_comparison']['status'] !== 'matched') {
                        $issues[] = 'fiscal_native_vat_requires_review';
                    }

                    $metric = $this->metric('fiscal_documents', 'fiscal_event_date', $event['fiscal_date'], 'VES',
                        $kind, $event['kind'], $event['status'], 'received',
                        array_map(fn($amount) => $this->fraction($amount), $event['amounts_ves_exact']), $from, $to);
                    if ($metric) {
                        $posted = $this->fiscalPostedAmounts($event, $to);
                        $metrics[] = [...$metric, 'profile' => $event['profile']];
                        $metrics[] = [...$metric, 'profile' => $event['profile'], 'side' => 'accounting', 'amounts' => $posted];
                        $event['unverified_ledger_fields'] = [];
                        $event['different_ledger_fields'] = [];
                        foreach ($metric['amounts'] as $field => $expected) {
                            if ($posted[$field] === null || $expected === null) {
                                $event['unverified_ledger_fields'][] = $field;
                            } elseif (!D::of($posted[$field])->isEqualTo(D::of($expected))) {
                                $event['different_ledger_fields'][] = $field;
                            }
                        }
                        if ($event['different_ledger_fields'] ||
                            ($event['unverified_ledger_fields'] && ($event['status'] === 'validated' || $book))) {
                            $issues[] = 'fiscal_posting_requires_review';
                        }
                    }
                    if (in_array($event['ledger']['status'], ['requires_review', 'multiple_posted_effects'], true) ||
                        ($event['status'] === 'voided' && $event['ledger']['status'] === 'no_posted_effect' && $book)) {
                        $issues[] = 'fiscal_posting_requires_review';
                    }
                }
                unset($event);
                $origins = $kind === 'sales' ? ($commercialOrigins[$id] ?? []) : [];
                $previousOrigins = $previousById[$identity]['commercial_origins'] ?? $previousById[$identity]['previous_commercial_origins'] ?? [];
                if ($previousOrigins && ReconciliationHash::content($origins) !== ReconciliationHash::content($previousOrigins)) {
                    $issues[] = 'commercial_origin_changed';
                }
                $records[] = ['identity' => $identity, 'kind' => 'document', 'source_kind' => $kind, 'document' => ['native_id' => $id, 'source_id' => $identity, 'source_document_id' => $document?->id, 'number' => $current['number'] ?? $document?->number ?? $previousById[$identity]['document']['number'] ?? $identity, 'applied_revision' => $document?->source_revision, 'source_version_id' => $version?->id, 'status' => $document?->status], 'current' => $current, 'received' => $applied, 'received_integrity' => $integrity, 'posted_entries' => $book, 'opening_items' => $openings,
                    ...($origins ? ['commercial_origins' => $origins] : []),
                    ...($previousOrigins && $origins !== $previousOrigins ? ['previous_commercial_origins' => $previousOrigins] : []), ...($fiscal ? ['fiscal_events' => $fiscal] : []), 'issues' => array_values(array_unique($issues)), 'metrics' => $metrics];
            }
        }
        // A prior payment identity does not authorize its current parent.
        foreach ($paymentRows['purchases'] as $id => $row) {
            if (!isset($native['purchases:' . $row->purchase_id])) { unset($paymentRows['purchases'][$id]); }
        }
        foreach (self::SOURCES as $kind => [$table, $payments, $parent]) {
            $ownPaymentIds = [];
            foreach ($paymentRows[$kind] as $row) {
                $header = $native[$table . ':' . $row->{$parent}] ?? null;
                if ($header && ($header['availability'] ?? '') !== 'attribution_unverifiable') { $ownPaymentIds[] = $row->id; }
            }
            $movementsByPayment = $this->bounded(DB::table('global_payments')->where('payment_type', NativePaymentMovement::TYPES[$kind])
                ->whereIn('payment_id', $ownPaymentIds))->groupBy('payment_id');
            foreach ($paymentRows[$kind] as $row) {
                $identity = $payments . ':' . $row->id; $sourceIdentity = $table . ':' . $row->{$parent}; $header = $native[$sourceIdentity] ?? null; $document = $documents->get($sourceIdentity);
                if (($header['attribution_evidence']['state'] ?? '') === 'native_mismatch' && !$document && !isset($previousById[$identity])) { continue; }
                $record = $this->payment($kind, $row, $header, $document, $from, $to, $previousById[$identity] ?? null, $movementsByPayment->get($row->id, collect())->all());
                if ($kind === 'sales' && empty($record['current']['unverifiable']) &&
                    (($record['current']['cash_basis'] ?? null) === 'net_plus_separate_change' ||
                        (!empty($row->reversed_at) && empty($row->receipt_parent_id) && empty($record['current']['receipt_origin']) &&
                            ($this->jsonObject($row->fiscal_context ?? null)['change_disbursement']['version'] ?? null) === 1))) {
                    $this->captureChangeDisbursements($record, $row, $from, $to);
                }
                $records[] = $record;
            }
        }
        foreach ($previousById as $identity => $prior) {
            if (($prior['kind'] ?? '') !== 'source_payment') { continue; }
            $kind = $prior['source_kind']; $id = (int) substr($identity, strpos($identity, ':') + 1);
            if (!isset($paymentRows[$kind][$id])) { $records[] = ['identity' => $identity, 'kind' => 'source_payment', 'source_kind' => $kind, 'document' => $prior['document'], 'current' => null, 'previous_observation' => $prior['current'] ?? $prior['previous_observation'] ?? null, 'issues' => $kind === 'purchases' ? ['source_payment_unavailable', 'purchase_attribution_unverifiable'] : ['source_payment_unavailable'], 'metrics' => []]; }
        }
        foreach ($this->nativeReceiptRefunds($from, $to, $previousById) as $record) { $records[] = $record; }
        $igtfRefunds = $this->nativeIgtfRefunds($from, $to, $previousById);
        foreach ($igtfRefunds as $record) { $records[] = $record; }
        foreach ($this->nativeIgtfAdjustments($from, $to, $previousById, $igtfRefunds) as $record) { $records[] = $record; }
        foreach ($this->nativeIgtfReceipts($from, $to, $previousById, $fiscalCut) as $record) { $records[] = $record; }
        $datedReceiptEntries = $this->bounded(JournalEntry::whereIn('metadata->financial_effect->kind',
            ['sale_note_direct_receipt', 'sale_note_advance_application', 'sale_note_receipt_transfer'])->whereNotNull('posted_at')
            ->where(fn($query) => $query->whereBetween('accounting_date', [$from, $to])
                ->orWhereHas('reversal', fn($r) => $r->whereNotNull('posted_at')->whereBetween('accounting_date', [$from, $to]))
                ->orWhereExists(fn($application) => $application->selectRaw('1')->from('accounting_open_items as item')
                    ->join('accounting_settlement_allocations as allocation', fn($join) => $join
                        ->on('allocation.open_item_id', '=', 'item.id')
                        ->on('allocation.organization_id', '=', 'item.organization_id')
                        ->on('allocation.company_id', '=', 'item.company_id'))
                    ->where(fn($item) => $item->whereColumn('item.origin_entry_id', 'accounting_journal_entries.id')
                        ->orWhereRaw("item.id::text = accounting_journal_entries.metadata #>> '{financial_effect,advance_item_id}'"))
                    ->whereColumn('item.organization_id', 'accounting_journal_entries.organization_id')
                    ->whereColumn('item.company_id', 'accounting_journal_entries.company_id')
                    ->where(fn($dates) => $dates->whereBetween('allocation.settlement_date', [$from, $to])
                        ->orWhereExists(fn($reversal) => $reversal->selectRaw('1')->from('accounting_journal_entries as reverse')
                            ->whereColumn('reverse.id', 'allocation.reversal_entry_id')
                            ->whereColumn('reverse.organization_id', 'allocation.organization_id')
                            ->whereColumn('reverse.company_id', 'allocation.company_id')
                            ->whereNotNull('reverse.posted_at')->whereBetween('reverse.accounting_date', [$from, $to]))))
                ->orWhereExists(fn($movement) => $movement->selectRaw('1')->from('global_payments as g')
                    ->whereRaw("g.id::text = accounting_journal_entries.metadata #>> '{financial_effect,source_movement,id}'")
                    ->whereBetween('g.report_context->reversal->date', [$from . ' 00:00:00', $to . ' 23:59:59']))));
        $datedNoteIds = $postedDocuments->where('kind', 'sale_note')->pluck('source_id')
            ->map(fn($id) => \App\Database\IntegerTransport::positiveKey(substr($id, strlen('sale_notes:'))));
        $datedNoteIds = $datedNoteIds->merge($datedReceiptEntries->map(fn($entry) =>
            \App\Database\IntegerTransport::positiveKey(explode(':', $entry->metadata['financial_effect']['note_identity'])[1] ?? null)));
        $saleNotes = $this->linkedSaleNotes($from, $to, $link['id'], $datedNoteIds->filter()->unique()->values()->all());
        $saleNoteIds = array_fill_keys(array_column($saleNotes, 'identity'), true);
        foreach ($previousById as $identity => $prior) {
            if (($prior['kind'] ?? null) !== 'source_sale_note_lineage' || isset($saleNoteIds[$identity])) { continue; }
            $saleNotes[] = ['identity' => $identity, 'kind' => 'source_sale_note_lineage', 'source_kind' => 'sales',
                'document' => ['number' => $prior['document']['number'], 'source_document_id' => null],
                'current' => null, 'previous_observation' => $prior['current'] ?? $prior['previous_observation'] ?? null,
                'issues' => ['sale_note_source_unavailable'], 'metrics' => []];
        }
        foreach ($saleNotes as $record) {
            $older = $previousById[$record['identity']] ?? [];
            $priorOrigins = $older['current']['commercial_origins'] ?? $older['previous_commercial_origins'] ?? [];
            if ($record['current'] !== null && $priorOrigins &&
                ReconciliationHash::content($priorOrigins) !== ReconciliationHash::content($record['current']['commercial_origins'] ?? [])) {
                $record['previous_commercial_origins'] = $priorOrigins;
                $record['issues'][] = 'commercial_origin_changed';
            }
            $records[] = $record;
        }

        foreach ($this->commercialReceipts($records, $from, $to, $link, $previousById) as $record) { $records[] = $record; }
        foreach (app(NativeRetentionReconciliation::class)->capture($from, $to, $link['id'], $previousById) as $record) { $records[] = $record; }
        foreach ($this->bookPayments($from, $to) as $record) { $records[] = $record; }
        if (count($records) > self::MAX_RECORDS) { throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'El manifiesto supera 5.000 documentos y movimientos. No se publicaron resultados parciales.', 413); }
        usort($records, fn($a, $b) => strcmp($a['identity'], $b['identity']));
        $records = app(PaymentMatchReconciliation::class)->annotate($records, $to);
        return $this->linkReusedPaymentComparisons($records, $from, $to);
    }

    private function openingEvidence(array $documentIds, string $through): \Illuminate\Support\Collection
    {
        if (!$documentIds) { return collect(); }
        $posted = JournalEntry::whereNotNull('posted_at')->where('accounting_date', '<=', $through);
        $reversals = (clone $posted)->whereNotNull('reversal_of')->select('id');
        $openings = (clone $posted)->whereNull('reversal_of')
            ->whereDoesntHave('reversal', fn($query) => $query->whereNotNull('posted_at')->where('accounting_date', '<=', $through));
        $items = $this->bounded(OpenItem::whereIn('source_document_id', $documentIds)->where('is_opening', true)
            ->whereIn('opening_entry_id', $openings->select('id'))->orderBy('id'));
        if ($items->isEmpty()) { return collect(); }
        $applications = SettlementAllocation::whereIn('open_item_id', $items->pluck('id'))
            ->whereIn('journal_entry_id', $posted->select('id'))
            ->where(fn($query) => $query->whereNull('reversal_entry_id')->orWhereNotIn('reversal_entry_id', $reversals))
            ->selectRaw('open_item_id, SUM(original_amount) as original_applied, SUM(book_amount) as book_applied')
            ->groupBy('open_item_id')->get()->keyBy('open_item_id');
        return $items->groupBy('source_document_id')->map(fn($group) => $group->map(function (OpenItem $item) use ($applications) {
            $applied = $applications->get($item->id);
            return [
                ...$item->only(['id', 'opening_entry_id', 'reference', 'currency', 'original_amount', 'book_amount']),
                'remaining_original' => D::represent(D::of($item->original_amount)->minus(D::of($applied?->original_applied ?? 0)), 12, true),
                'remaining_book' => D::represent(D::of($item->book_amount)->minus(D::of($applied?->book_applied ?? 0)), 8, true),
            ];
        }));
    }

    private function compareFiscalHeader(array $event, array $snapshot, ?array $native): array
    {
        if (!$native || !empty($native['unverifiable']) || $this->state($native) !== 'active'
            || $event['status'] !== 'validated' || ($native['kind'] ?? null) !== $event['kind']
            || ($snapshot['source_confirmed'] ?? false) !== true) {
            return ['status' => 'unverified'];
        }
        $document = $snapshot['document'] ?? [];
        $currency = $native['currency'] ?? null;
        if (!in_array($currency, ['VES', 'USD'], true) || !isset($document['currency'])) {
            return ['status' => 'unverified'];
        }
        if ($currency !== $document['currency']) { return ['status' => 'different', 'different_fields' => ['currency']]; }
        $nativeAmounts = $this->headerAmounts($native);
        $frozenAmounts = $document['original_amounts'] ?? [];
        $fields = [];
        $differences = [];
        $unknown = [];
        foreach (['base', 'vat', 'taxes', 'total'] as $field) {
            $observed = $nativeAmounts[$field];
            $validated = $this->fraction($frozenAmounts[$field] ?? null);
            if ($observed === null || $validated === null) { $unknown[] = $field; }
            elseif (!D::of(D::represent($observed, 12))->isEqualTo(D::of($validated))) { $differences[] = $field; }
            $fields[$field] = ['native' => $observed, 'validated' => $validated];
        }
        if ($currency === 'USD') {
            $observed = $this->fraction($native['exact']['exchange_rate_sale'] ?? null);
            $validated = $this->fraction($snapshot['rate']['value'] ?? null);
            if ($observed === null || $validated === null || !D::of($observed)->isPositive() || !D::of($validated)->isPositive()) {
                $unknown[] = 'exchange_rate';
            } elseif (!D::of($observed)->isEqualTo(D::of($validated))) { $differences[] = 'exchange_rate'; }
            $fields['exchange_rate'] = ['native' => $observed, 'validated' => $validated];
        }
        return ['status' => $differences ? 'different' : ($unknown ? 'unverified' : 'matched'),
            'basis' => 'current_native_document_header_and_frozen_validation', 'currency' => $currency,
            'amount_comparison_scale' => 12,
            'fields' => $fields, 'different_fields' => $differences, 'unverified_fields' => $unknown];
    }

    private function fiscalPostedAmounts(array $event, string $through): array
    {
        $amounts = array_fill_keys(array_keys($event['amounts_ves_exact']), null);
        $ledger = $event['ledger'];
        $links = collect($ledger['entries'])->filter(fn($entry) => $entry['accounting_date'] <= $through);
        if ($event['status'] === 'voided' && $ledger['status'] === 'reversed_effect_linked' && $links->count() === 1) {
            $entry = $links->first();
            if ($entry['reversals'][0]['accounting_date'] <= $through &&
                ($entry['amount_comparison']['status'] ?? null) === 'matched') {
                return array_fill_keys(array_keys($amounts), D::fraction(0));
            }
        }
        if ($event['status'] !== 'validated') { return $amounts; }
        $active = $links->filter(fn($entry) =>
            !collect($entry['reversals'])->contains(fn($reverse) => $reverse['accounting_date'] <= $through));
        if ($active->count() !== 1 || !$active->first()['same_snapshot']) { return $amounts; }
        $comparison = $active->first()['amount_comparison'];
        foreach (array_keys($amounts) as $field) {
            // A cost line that includes VAT cannot independently substantiate either fiscal component.
            if (!empty($comparison['purchase_vat_in_cost']) && in_array($field, ['base', 'vat'], true)) { continue; }
            $amounts[$field] = $this->fraction($comparison['fields'][$field]['posted_ves'] ?? null);
        }
        return $amounts;
    }

    /** Observe only direct conversion links from an invoice with its own historical issuer. */
    private function commercialOrigins(array $invoiceIds): array
    {
        if (!$invoiceIds) { return []; }
        $schema = DB::getSchemaBuilder();
        $owned = app(SabSourceReader::class)->attributedSalesQuery()->where('document_type_id', '01')->select('id');
        $origins = [];
        foreach (['quotations' => 'quotation_id', 'technical_services' => 'technical_service_id'] as $table => $column) {
            if (!$schema->hasTable($table) || !$schema->hasColumn('documents', $column)) { continue; }
            $query = DB::table('documents')
                ->join($table . ' as origin', 'origin.id', '=', 'documents.' . $column)
                ->whereIn('documents.id', $invoiceIds)->whereIn('documents.id', clone $owned)
                ->whereNotExists(fn($other) => $other->selectRaw('1')->from('documents as linked')
                    ->whereColumn('linked.' . $column, 'origin.id')->where('linked.document_type_id', '01')
                    ->whereNotIn('linked.id', clone $owned))
                ->select('documents.id as invoice_id', 'origin.id', 'origin.date_of_issue');
            if ($schema->hasTable('sale_notes') && $schema->hasColumn('sale_notes', $column)) {
                // An origin also used by a note needs a separate attribution proof for that conversion.
                $query->whereNotExists(fn($notes) => $notes->selectRaw('1')->from('sale_notes')
                    ->whereColumn('sale_notes.' . $column, 'origin.id'));
            }
            foreach ($this->bounded($query) as $row) {
                $origins[(int) $row->invoice_id][$table] = ['source_id' => $table . ':' . $row->id,
                    'issue_date' => $row->date_of_issue, 'basis' => 'direct_link_to_attributed_invoice'];
            }
        }
        return $origins;
    }

    /** Note ids come from the existing issuer and linked-invoice attribution query. */
    private function saleNoteCommercialOrigins(array $noteIds): array
    {
        if (!$noteIds) { return []; }
        $schema = DB::getSchemaBuilder();
        $owned = app(SabSourceReader::class)->attributedSalesQuery()->where('document_type_id', '01')->select('id');
        $origins = [];
        foreach (['quotations' => 'quotation_id', 'technical_services' => 'technical_service_id'] as $table => $column) {
            if (!$schema->hasTable($table) || !$schema->hasColumn('sale_notes', $column)) { continue; }
            $query = DB::table('sale_notes as note')->join($table . ' as origin', 'origin.id', '=', 'note.' . $column)
                ->whereIn('note.id', $noteIds)
                ->whereNotExists(fn($other) => $other->selectRaw('1')->from('sale_notes as linked')
                    ->whereColumn('linked.' . $column, 'origin.id')->whereColumn('linked.id', '!=', 'note.id'))
                ->select('note.id as note_id', 'origin.id', 'origin.date_of_issue');
            if ($schema->hasColumn('documents', $column)) {
                $query->whereNotExists(fn($other) => $other->selectRaw('1')->from('documents as linked')
                    ->whereColumn('linked.' . $column, 'origin.id')->where('linked.document_type_id', '01')
                    ->whereNotIn('linked.id', clone $owned));
            }
            foreach ($this->bounded($query) as $row) {
                $origins[(int) $row->note_id][$table] = ['source_id' => $table . ':' . $row->id,
                    'issue_date' => $row->date_of_issue, 'basis' => 'direct_link_to_attributed_sale_note'];
            }
        }
        return $origins;
    }

    private function commercialPaymentDates(string $target, string $from, string $to): array
    {
        $schema = DB::getSchemaBuilder();
        $payments = [];
        foreach (self::COMMERCIAL_PAYMENT_SOURCES as $owner => [$table, $field]) {
            if ($schema->hasColumn($target, $field) && $schema->hasTable($owner) && $schema->hasTable($table)) {
                $payments[$field] = DB::table($table)->whereBetween('date_of_payment', [$from, $to])->select($field);
            }
        }
        return $payments;
    }

    private function commercialReceipts(array $records, string $from, string $to, array $link, array $previous): array
    {
        $origins = [];
        $parents = [];
        $rootPayments = [];
        foreach ($records as $record) {
            if ($record['kind'] === 'source_sale_note_lineage') {
                foreach ($record['current']['receipt_links'] ?? [] as $receipt) {
                    $identity = $receipt['commercial_origin_identity'] ?? null;
                    if ($identity !== null) {
                        [$table, $id] = explode(':', $identity, 2);
                        $rootPayments[$table][] = $id;
                    }
                }
            }
            foreach ($record['commercial_origins'] ?? $record['current']['commercial_origins'] ?? [] as $kind => $origin) {
                $owner = substr($origin['source_id'], strpos($origin['source_id'], ':') + 1);
                $origins[$kind][$owner][] = $record['identity'];
                $parent = $record['kind'] === 'document' ? 'document_id' : 'sale_note_id';
                $parents[$kind][$parent][$record['document']['native_id']] = ['owner' => (string) $owner,
                    'identity' => $record['identity'],
                    'receipt_links' => $parent === 'sale_note_id'
                        ? array_column($record['current']['receipt_links'], 'applications', 'id') : []];
            }
        }
        $observed = [];
        foreach (self::COMMERCIAL_PAYMENT_SOURCES as $kind => [$table, $field, $type]) {
            if (!DB::getSchemaBuilder()->hasTable($table)) { continue; }
            $direct = DB::table('global_payments')->where('payment_type', $type)
                ->where('report_context->commercial_origin->company_id', (string) $link['id'])
                ->whereBetween('report_context->date', [$from, $to])->select('payment_id');
            $rows = $this->bounded(DB::table($table)
                ->where(fn($dates) => $dates->whereBetween('date_of_payment', [$from, $to])
                    ->orWhereIn('id', $rootPayments[$table] ?? []))
                ->where(fn($scope) => $scope->whereIn($field, array_keys($origins[$kind] ?? []))->orWhereIn('id', $direct)
                    ->orWhereIn('id', $rootPayments[$table] ?? [])));
            $movements = $this->bounded(DB::table('global_payments')->where('payment_type', $type)
                ->whereIn('payment_id', $rows->pluck('id')))->groupBy('payment_id');
            $applications = $this->commercialApplications($parents[$kind] ?? [], $rows->keyBy('id'), $field, $type);
            foreach ($rows as $row) {
                $reuse = $applications[$row->id] ?? [];
                $identity = $table . ':' . $row->id;
                $nativeMovements = $movements->get($row->id, collect());
                $conversionRecords = $origins[$kind][$row->{$field}] ?? [];
                $authority = $this->commercialReceiptAuthority($nativeMovements, $row, $field, $link);
                if ($authority['state'] === 'conflict' ||
                    ($authority['state'] !== 'recorded' && !$conversionRecords)) { continue; }
                $evidence = $this->commercialCashEvidence($row, $nativeMovements->all(), $to);
                $currency = $evidence['currency'];
                $state = $evidence['state'];
                $basis = $evidence['cash'];
                $metric = $this->metric('physical_cash', 'payment_date', $row->date_of_payment, $currency, 'sales',
                    $table === 'quotation_payments' ? 'quotation_receipt' : 'technical_service_receipt',
                    $state, 'source', ['cash' => $basis], $from, $to);
                $observed[$identity] = ['identity' => $identity, 'kind' => 'source_commercial_receipt', 'source_kind' => 'sales',
                    'document' => ['number' => $identity, 'source_document_id' => null],
                    'current' => [...$evidence,
                        'origin' => $kind . ':' . $row->{$field},
                        'conversion_records' => $conversionRecords, 'applications' => $reuse,
                        'attribution' => $authority['record'] ?? ['basis' => 'attributed_conversion']],
                    'previous_observation' => $previous[$identity]['current'] ?? $previous[$identity]['previous_observation'] ?? null,
                    'issues' => [$state === 'requires_review' ? 'commercial_receipt_cash_unverified' : 'commercial_receipt_accounting_link_missing'],
                    'metrics' => $metric ? [$metric] : []];
                $states = array_column($reuse, 'state');
                $invoiceStates = collect($reuse)->flatMap(fn($application) => $application['invoice_applications'] ?? [])
                    ->pluck('state')->all();
                if (in_array('unverifiable', [...$states, ...$invoiceStates], true) ||
                    count(array_keys($states, 'reused_application', true)) > 1 ||
                    count(array_keys($invoiceStates, 'reused_application', true)) > 1) {
                    $observed[$identity]['issues'][] = 'commercial_receipt_application_unverified';
                }
            }
        }
        $this->compareCommercialAdvanceEntries($observed, $from, $to, $link, $previous);
        foreach (array_diff_key($previous, $observed) as $identity => $old) {
            if (($old['kind'] ?? null) !== 'source_commercial_receipt') { continue; }
            $observed[$identity] = ['identity' => $identity, 'kind' => 'source_commercial_receipt', 'source_kind' => 'sales',
                'document' => $old['document'], 'current' => null,
                'previous_observation' => $old['current'] ?? $old['previous_observation'] ?? null,
                'issues' => ['commercial_receipt_source_unavailable'], 'metrics' => []];
        }
        return array_values($observed);
    }

    private function compareCommercialAdvanceEntries(array &$observed, string $from, string $through, array $link, array $previous): void
    {
        $entries = $this->bounded(JournalEntry::with(['lines', 'reversal.lines'])
            ->whereNotNull('posted_at')->where('accounting_date', '<=', $through)
            ->where('metadata->financial_effect->kind', 'commercial_advance')
            ->where(fn($scope) => $scope->whereIn('metadata->financial_effect->source_identity', array_keys($observed))
                ->orWhereBetween('accounting_date', [$from, $through])
                ->orWhereHas('reversal', fn($reversal) => $reversal->whereNotNull('posted_at')->whereBetween('accounting_date', [$from, $through]))
                ->orWhereExists(fn($movement) => $movement->selectRaw('1')->from('global_payments as g')
                    ->whereRaw("g.id::text = accounting_journal_entries.metadata #>> '{financial_effect,source_movement,id}'")
                    ->whereBetween('g.report_context->reversal->date', [$from . ' 00:00:00', $through . ' 23:59:59']))))
            ->groupBy(fn(JournalEntry $entry) => $entry->metadata['financial_effect']['source_identity']);
        foreach ($entries as $identity => $candidates) {
            $entry = $candidates->first();
            $effect = $entry->metadata['financial_effect'];
            $authority = $effect['source_attribution'];
            if ($authority['company_id'] !== (string) $link['id'] ||
                $authority['issuer_rif'] !== \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId($link['tax_id'] ?? null)) { continue; }

            $sourceReversed = ($observed[$identity]['current']['state'] ?? 'reversed') === 'reversed'
                ? app(CommercialAdvanceAccounting::class)->nativeReversalDate($effect) : null;
            if (!isset($observed[$identity])) {
                if (!$sourceReversed || $sourceReversed > $through) { continue; }
                $observed[$identity] = $this->reversedCommercialReceipt($entry, $effect, $sourceReversed, $previous[$identity] ?? []);
            }
            $record = &$observed[$identity];
            $current = $record['current'];
            $expected = $current['movement'];
            $frozen = $effect['source_movement'] ?? [];
            $observedRate = $current['exchange_rate'];
            $rateMatches = $current['currency'] === 'VES' ||
                ($observedRate && D::of($observedRate)->isEqualTo(D::of($effect['lines'][0]['exchange_rate'])));
            if ($expected && ($expected['reversed_on'] ?? null) > $through) {
                $expected['reversed_on'] = null;
            }
            $reversal = $entry->reversal;
            $reversed = $reversal?->posted_at && $reversal->accounting_date->toDateString() <= $through;
            $matched = $candidates->count() === 1 && $current['state'] === 'active' && $expected && $rateMatches &&
                $entry->accounting_date->toDateString() === $current['date'] && !$reversed &&
                ReconciliationHash::content($expected) === ReconciliationHash::content($frozen) &&
                ReconciliationHash::content($current['attribution']) === ReconciliationHash::content($effect['source_attribution'] ?? []);
            if ($matched) {
                try { FinancialEffects::sameLines($entry->lines, $effect['lines']); }
                catch (ApiProblem) { $matched = false; }
            }
            $reversalMatched = $candidates->count() === 1 && $current['state'] === 'reversed' &&
                $sourceReversed && $reversed && $reversal->accounting_date->toDateString() >= $sourceReversed;
            if ($reversalMatched) {
                try {
                    FinancialEffects::sameLines($entry->lines, $effect['lines']);
                    $opposite = $entry->lines->map(fn($line) =>
                        [...$line->toArray(), 'debit' => $line->credit, 'credit' => $line->debit])->all();
                    FinancialEffects::sameLines($reversal->lines, $opposite);
                } catch (ApiProblem) { $reversalMatched = false; }
            }
            $record['current']['book_comparison'] = [
                'status' => $matched || $reversalMatched ? 'matched' : 'review_required',
                'entry_id' => $entry->id, 'entry_reference' => $entry->reference,
                'reversal_id' => $reversed ? $reversal->id : null,
            ];
            if ($matched || $reversalMatched) {
                $record['issues'] = array_values(array_diff($record['issues'], ['commercial_receipt_accounting_link_missing']));
            }
            unset($record);
        }
    }

    private function reversedCommercialReceipt(JournalEntry $entry, array $effect, string $reversedOn, array $previous): array
    {
        $identity = $effect['source_identity'];
        $movement = [...$effect['source_movement'], 'reversed_on' => $reversedOn];
        return ['identity' => $identity, 'kind' => 'source_commercial_receipt', 'source_kind' => 'sales',
            'document' => ['number' => $identity, 'source_document_id' => null],
            'current' => ['date' => $entry->accounting_date->toDateString(), 'state' => 'reversed',
                'currency' => $movement['currency'], 'cash' => D::fraction(0), 'recorded_change' => null,
                'exchange_rate' => D::fraction($effect['lines'][0]['exchange_rate']),
                'movement' => $movement, 'attribution' => $effect['source_attribution'], 'applications' => [],
                'origin' => str_starts_with($identity, 'quotation_payments:') ? 'quotations' : 'technical_services'],
            'previous_observation' => $previous['current'] ?? $previous['previous_observation'] ?? null,
            'issues' => ['commercial_receipt_accounting_link_missing'], 'metrics' => []];
    }

    public function commercialAdvanceReceipt(string $identity, bool $lock = false): array
    {
        DB::assertReadSnapshot();
        [$source, $id] = array_pad(explode(':', $identity, 2), 2, '');
        foreach (self::COMMERCIAL_PAYMENT_SOURCES as [$table, $owner, $type]) {
            if ($table !== $source || !preg_match('/^[1-9][0-9]{0,18}$/D', $id)) { continue; }
            if (!DB::getSchemaBuilder()->hasTable($table)) { break; }
            $link = app(SabSourceReader::class)->reconciliationLink();
            $payment = DB::table($table)->where('id', $id)->when($lock, fn($query) => $query->lockForUpdate())->first();
            if (!$payment) { break; }
            $movements = $this->bounded(DB::table('global_payments')->where('payment_type', $type)->where('payment_id', $id)
                ->when($lock, fn($query) => $query->lockForUpdate()));
            $authority = $this->commercialReceiptAuthority($movements, $payment, $owner, $link);
            if ($authority['state'] !== 'recorded') { break; }
            return ['identity' => $identity, 'kind' => 'source_commercial_receipt',
                'current' => [...$this->commercialCashEvidence($payment, $movements->all(), '9999-12-31'),
                    'attribution' => $authority['record']]];
        }
        throw new ApiProblem('COMMERCIAL_ADVANCE_SOURCE_UNVERIFIED',
            'El cobro no conserva evidencia verificable de pertenencia a este libro.', 409);
    }

    private function commercialCashEvidence(object $row, array $movements, string $through): array
    {
        $currency = $row->currency_type_id ?? null;
        $proof = NativePaymentMovement::inspect($movements, 'sales',
            $row->payment_method_type_id, $currency, $row->date_of_payment);
        $amount = $this->operand($row, 'original_amount');
        $change = $this->operand($row, 'change');
        $state = 'requires_review';
        // In SAB a recorded change value alone does not prove another physical movement.
        $changeMatchesMethod = $change !== null && !D::of($change)->isNegative() &&
            (D::of($change)->isZero() || ($proof['movement']['method']['collection_kind'] ?? null) === 'cash');
        $reversedOn = null;
        if ($amount !== null && D::of($amount)->isPositive() && $changeMatchesMethod) {
            if ($proof['state'] === 'active') {
                $state = 'active';
            } elseif ($proof['state'] === 'reversed' && NativePaymentMovement::reversalMatches($proof['movement'], $amount, D::fraction(0))) {
                $reversedOn = substr($proof['movement']['reversal']['date'], 0, 10);
                $state = $reversedOn <= $through ? 'reversed' : 'active';
            }
        }
        $cash = $state === 'reversed' ? D::fraction(0) : ($state === 'active' ? $amount : null);
        $movement = null;
        if ($state !== 'requires_review') {
            $movement = array_intersect_key($proof['movement'], array_flip([
                'id', 'destination_type', 'destination_id', 'currency', 'date', 'direction',
            ]));
            $movement['kind'] = $proof['movement']['method']['collection_kind'];
            $movement['amount'] = $amount;
            $movement['reversed_on'] = $reversedOn;
        }
        return ['date' => $row->date_of_payment, 'state' => $state, 'currency' => $currency,
            'cash' => $cash, 'recorded_change' => $state !== 'requires_review' ? $change : null,
            'movement' => $movement, 'exchange_rate' => $movement ? $this->operand($row, 'exchange_rate') : null];
    }

    private function commercialReceiptAuthority(iterable $movements, object $payment, string $ownerField, array $link): array
    {
        $authority = null;
        $taxId = \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId($link['tax_id'] ?? null);
        foreach ($movements as $movement) {
            $context = json_decode($movement->report_context ?? '', true);
            if (!is_array($context) || !array_key_exists('commercial_origin', $context)) { continue; }
            $origin = $context['commercial_origin'];
            if (!is_array($origin) || ($origin['version'] ?? null) !== 1 || $taxId === null ||
                ($origin['company_id'] ?? null) !== (string) $link['id'] ||
                \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId($origin['issuer_rif'] ?? null) !== $taxId ||
                ($origin['payment_id'] ?? null) !== (string) $payment->id ||
                ($origin['owner_id'] ?? null) !== (string) $payment->{$ownerField} ||
                !is_string($origin['customer_id'] ?? null) || !preg_match('/^[1-9][0-9]*$/D', $origin['customer_id']) ||
                ($authority !== null && $authority['customer_id'] !== $origin['customer_id'])) {
                return ['state' => 'conflict'];
            }
            $authority = ['basis' => 'recorded_commercial_issuer', 'company_id' => $origin['company_id'],
                'issuer_rif' => $taxId, 'customer_id' => $origin['customer_id']];
        }
        return $authority ? ['state' => 'recorded', 'record' => $authority] : ['state' => 'missing'];
    }

    private function commercialApplications(array $parents, \Illuminate\Support\Collection $sources,
        string $ownerField, string $type): array
    {
        $matches = [];
        foreach (['document_payments' => 'document_id', 'sale_note_payments' => 'sale_note_id'] as $table => $parentField) {
            if (empty($parents[$parentField]) || $sources->isEmpty() ||
                !DB::getSchemaBuilder()->hasColumn($table, 'payment_method_snapshot')) { continue; }
            $rows = $this->bounded(DB::table($table)->whereIn($parentField, array_keys($parents[$parentField]))
                ->where('payment_method_snapshot->receipt_origin->type', $type)
                ->whereIn('payment_method_snapshot->receipt_origin->id', $sources->keys()->map(fn($id) => (string) $id))
                ->orderBy('id'));
            foreach ($rows as $row) {
                $origin = json_decode($row->payment_method_snapshot, true)['receipt_origin'] ?? [];
                $sourceId = $origin['id'] ?? null;
                if (!is_string($sourceId) || !$sources->has($sourceId)) { continue; }
                $source = $sources->get($sourceId);
                $parent = $parents[$parentField][$row->{$parentField}];
                $verified = ($origin[$ownerField] ?? null) === $parent['owner'] &&
                    (string) $source->{$ownerField} === $parent['owner'] &&
                    $row->date_of_payment === $source->date_of_payment &&
                    $row->currency_type_id === $source->currency_type_id &&
                    (string) $row->payment_method_type_id === (string) $source->payment_method_type_id &&
                    (string) ($row->reference ?? '') === (string) ($source->reference ?? '');
                foreach (['payment', 'original_amount', 'exchange_rate'] as $operand) {
                    $value = $this->operand($source, $operand);
                    $verified = $verified && $value !== null && $value === $this->operand($row, $operand);
                }
                $matches[$sourceId][] = ['payment_source_id' => $table . ':' . $row->id,
                    'conversion_record' => $parent['identity'],
                    'state' => !$verified ? 'unverifiable' : (!empty($row->reversed_at) ? 'reversed' : 'reused_application'),
                    ...($parentField === 'sale_note_id' ? ['invoice_applications' => array_map(
                        function ($invoice) use ($verified) {
                            if (!$verified) { $invoice['state'] = 'unverifiable'; }
                            return $invoice;
                        }, $parent['receipt_links'][$row->id] ?? [])] : [])];
            }
        }
        return $matches;
    }

    private function captureChangeDisbursements(array &$record, object $receipt, string $from, string $to): void
    {
        $current = $record['current'];
        if (!D::of($current['change'])->isPositive()) { return; }
        try {
            $rate = FinancialEffects::rate((string) ($receipt->exchange_rate ?? ''));
            $changes = app(NativeChangeDisbursements::class)->observe($receipt, $current, $rate, forReconciliation: true);
        } catch (ApiProblem | \InvalidArgumentException | \UnexpectedValueException | \JsonException |
            \Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
            $record['issues'][] = 'change_disbursement_source_unverified';
            return;
        }
        $record['change_disbursements'] = $changes;
        if ($changes && $current['received_tax'] !== null && D::of($current['received_tax'])->isZero()) {
            $posted = app(NativeOrdinaryReceiptWithChange::class)->comparePostedChange($record);
            if (!$posted) {
                $record['issues'][] = 'change_disbursement_accounting_unverified';
            } else {
                $record['posted_change_history'] = $posted;
                if ($posted['original']['accounting_date'] !== $current['date']) {
                    $record['issues'][] = 'change_disbursement_dates_differ';
                }
                foreach ($posted as $kind => $posting) {
                    foreach ($posting['lines'] as $line) {
                        $reversal = $kind === 'reversal';
                        $amount = $reversal ? D::fraction(D::of($line['amount'])->negated()) : $line['amount'];
                        $metric = $this->metric('change_disbursements', 'accounting_date', $posting['accounting_date'],
                            $line['currency'], 'sales', 'change', $reversal ? 'reversal' : 'active', 'accounting',
                            ['cash' => $amount], $from, $to);
                        if ($metric) { $record['metrics'][] = $metric; }
                    }
                }
            }
        }
        foreach ($changes as $change) {
            $reversed = isset($change['reversed_on']) && $change['reversed_on'] <= $to;
            $metric = $this->metric('change_disbursements', 'payment_date', $change['date'], $change['currency'],
                'sales', 'change', $reversed ? 'reversed' : 'active', 'source',
                ['cash' => $reversed ? D::fraction(0) : $change['amount']], $from, $to);
            if ($metric) { $record['metrics'][] = $metric; }
        }
    }

    private function jsonObject(mixed $raw): ?array
    {
        try {
            $value = is_string($raw) ? json_decode($raw, false, 512, JSON_THROW_ON_ERROR) : $raw;
            if (!$value instanceof \stdClass && (!is_array($value) || array_is_list($value))) { return null; }
            return json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) { return null; }
    }

    /** One current observation, shared by matching and captured evidence. */
    public function paymentObservation(string $kind, int $id, bool $lock = false, ?int $purchase = null): array
    {
        DB::assertReadSnapshot();
        if (!isset(self::SOURCES[$kind]) || $id < 1) { throw new ApiProblem('SOURCE_KIND_NOT_SUPPORTED', 'El pago de origen no está disponible.', 404); }
        [$table, $payments, $parent] = self::SOURCES[$kind]; $link = app(SabSourceReader::class)->reconciliationLink();
        $first = DB::table($payments)->where('id', $id)->first();
        if (!$first) { throw new ApiProblem('SOURCE_PAYMENT_NOT_FOUND', 'El pago ya no está disponible en SAB.', 404); }
        if ($kind === 'purchases' && $lock && $purchase !== (int) $first->{$parent}) {
            throw new ApiProblem('SOURCE_PAYMENT_CHANGED', 'La compra asociada al pago cambió. Consulta nuevamente.', 409);
        }
        $header = null;
        if ($kind === 'purchases') {
            $reader = app(SabSourceReader::class);
            $header = $lock ? $reader->snapshot('purchases', (int) $first->{$parent}, true) : $reader->visiblePurchase((int) $first->{$parent});
            if (!$header) { throw new ApiProblem('SOURCE_PAYMENT_NOT_FOUND', 'El pago no está disponible para este libro.', 404); }
        }
        $query = DB::table($table)->where('id', $first->{$parent}); if ($lock) { $query->lockForUpdate(); } $native = $query->first();
        $query = DB::table($payments)->where('id', $id); if ($lock) { $query->lockForUpdate(); } $row = $query->first();
        if (!$row || $row->{$parent} !== $first->{$parent}) { throw new ApiProblem('SOURCE_PAYMENT_CHANGED', 'El pago cambió mientras se revisaba. Consulta nuevamente.', 409); }
        $document = SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', $link['id'])->where('source_id', $table . ':' . $row->{$parent})->first();
        if ($kind === 'sales') { $header = $native ? $this->nativeHeader($kind, $native) : null; }
        $type = NativePaymentMovement::TYPES[$kind];
        $query = DB::table('global_payments')->where('payment_type', $type)->where('payment_id', $id)->orderBy('id')->limit(3); if ($lock) { $query->lockForUpdate(); }
        $movements = $query->get()->all();
        return ['link' => $link, 'record' => $this->payment($kind, $row, $header, $document, '2000-01-01', '2100-12-31', null, $movements), 'document' => $document, 'native_document' => $native, 'native_observation' => $header, 'native_payment' => $row, 'native_method_id' => $row->payment_method_type_id ?? null, 'movements' => $movements];
    }

    private function payment(string $kind, object $row, ?array $header, ?SourceDocument $document, string $from, string $to, ?array $previous, array $movements): array
    {
        [$table, $payments, $parent] = self::SOURCES[$kind]; $identity = $payments . ':' . $row->id; $issues = [];
        $application = $this->operand($row, 'payment'); $received = $kind === 'sales' ? $this->operand($row, 'original_amount') : null; $tax = $kind === 'sales' ? $this->operand($row, 'tax_amount') : null;
        $method = $kind === 'sales' ? $this->jsonObject($row->payment_method_snapshot ?? null) : null;
        $flagsKnown = property_exists($row, 'receipt_parent_id') && property_exists($row, 'reversed_at');
        if ($kind === 'sales' && ($method === null || !$flagsKnown)) { $issues[] = 'payment_provenance_unverifiable'; }
        $derived = !empty($row->receipt_parent_id); $reused = $method !== null && !empty($method['receipt_origin']); $reversed = !empty($row->reversed_at);
        $documentState = $this->state($header);
        $state = $reversed ? 'reversed' : ($documentState === 'active' ? 'active' : ($documentState === 'voided_or_rejected' ? 'document_voided_or_rejected' : 'document_unavailable_or_unverified'));
        $inactive = $reversed || $documentState === 'voided_or_rejected'; $suppressed = $inactive || $derived || $reused;
        $cashState = $derived ? 'derived_application' : ($reused ? 'reused_application' : $state);
        $net = $suppressed ? D::fraction(0) : ($kind === 'sales' && $flagsKnown && $method !== null && $state === 'active' && $received !== null && $tax !== null ? D::fraction(D::of($received)->plus(D::of($tax))) : null);
        $currency = $kind === 'sales' ? ($row->currency_type_id ?? null) : null;
        $change = $kind === 'sales' ? $this->operand($row, 'change') : null;
        $fiscal = $this->jsonObject($row->fiscal_context ?? null); $separateChange = ($fiscal['change_disbursement']['version'] ?? null) === 1;
        $cash = $suppressed ? D::fraction(0) : null; $cashBasis = $suppressed ? 'suppressed' : 'unverifiable';
        $expectedCurrency = $kind === 'sales' ? $currency : ($row->currency_type_id ?? $header['currency'] ?? null);
        $proof = NativePaymentMovement::inspect($movements, $kind, $row->payment_method_type_id ?? null,
            $expectedCurrency, (string) $row->date_of_payment);
        $movement = null;
        if ($kind === 'purchases' && $proof['movement'] !== null) {
            $recorded = $proof['movement'];
            $context = $this->jsonObject($movements[0]->report_context ?? null);
            $movement = ['id' => (int) $recorded['id'], 'context' => $context ? array_intersect_key($context, array_flip(['version', 'currency_type_id', 'date', 'direction', 'method', 'destination_label', 'exchange_rate', 'reversal'])) : null];
            if ($proof['state'] !== 'unverified') {
                $currency = $recorded['currency'];
                $received = isset($row->original_amount) ? $this->operand($row, 'original_amount') : $application;
                $tax = D::fraction(0);
            }
        }
        if (!$suppressed && $state === 'active' && $proof['state'] !== 'unverified') {
            $amount = null; $amountBasis = 'unverifiable';
            if ($kind === 'purchases' && $received !== null) {
                $amount = $received;
                $amountBasis = 'purchase_movement_v2';
            } elseif ($net !== null && $change !== null) {
                if ($separateChange) {
                    $amount = D::fraction(D::of($net)->plus(D::of($change)));
                    $amountBasis = 'net_plus_separate_change';
                } elseif (D::of($change)->isZero()) {
                    $amount = $net;
                    $amountBasis = 'net_without_change';
                }
            }
            if ($amount !== null && !D::of($amount)->isNegative()) {
                if ($proof['state'] === 'active') {
                    $cash = $amount; $cashBasis = $amountBasis;
                    if ($kind === 'purchases') { $net = $amount; }
                } elseif ($tax !== null && NativePaymentMovement::reversalMatches($proof['movement'], $amount, $tax)) {
                    $cashState = 'reversed';
                    $net = $cash = D::fraction(0);
                    $cashBasis = 'recorded_reversal';
                }
            }
        }
        if (!$suppressed && $cash === null && ($proof['movement']['reversal'] ?? null) !== null) { $net = null; }
        if (!$header) { $issues[] = 'payment_document_unavailable'; }
        if ($application === null) { $issues[] = 'payment_application_unverifiable'; }
        if (!$suppressed && $cash === null) { $issues[] = 'physical_payment_unverifiable'; }
        $issues[] = 'payment_accounting_link_missing';
        $current = ['id' => (int) $row->id, 'document_source_id' => $table . ':' . $row->{$parent}, 'date' => (string) $row->date_of_payment, 'document_currency' => $header['currency'] ?? null, 'received_currency' => $currency, 'document_applied' => $application, 'received_principal' => $received, 'received_tax' => $tax, 'net_received' => $net, 'change' => $change, 'physical_cash' => $cash, 'cash_basis' => $cashBasis, 'receipt_parent_id' => isset($row->receipt_parent_id) ? (string) $row->receipt_parent_id : null, 'receipt_origin' => $method['receipt_origin'] ?? null, 'method' => $method ? array_intersect_key($method, array_flip(['catalog', 'id', 'collection_kind', 'cash_currency_type_id'])) : null, 'purchase_movement' => $movement, 'purchase_movement_count' => $kind === 'purchases' ? count($movements) : 0, 'purchase_movement_ids' => $kind === 'purchases' ? array_map(fn($global) => (int) $global->id, $movements) : [], 'reversed_at' => $row->reversed_at ?? null, 'state' => $state, 'cash_state' => $cashState, 'reference' => $row->reference ?? null, 'exchange_rate' => $this->operand($row, 'exchange_rate'), 'exchange_source' => $row->exchange_rate_source ?? null, 'exchange_date' => $row->exchange_rate_date ?? null];
        foreach (['converted_principal', 'payment_adjustment', 'requested_amount', 'cash_adjustment'] as $field) { $current[$field] = $this->operand($row, $field); }
        $current['hash'] = ReconciliationHash::content($current);
        $unattributed = $kind === 'sales' && (!$header || ($header['availability'] ?? '') === 'attribution_unverifiable');
        if ($unattributed) {
            // The same projection protects both capture and direct matching.
            // Preserve only an opaque change marker, never current foreign
            // amounts, bank references or method details. Frozen book links
            // remain independently available for review and release.
            $current = ['id' => (string) $row->id, 'document_source_id' => $table . ':' . $row->{$parent}, 'state' => 'document_attribution_unverifiable', 'cash_state' => 'document_attribution_unverifiable', 'document_applied' => null, 'physical_cash' => null,
                'date' => (string) $row->date_of_payment, 'document_currency' => null, 'received_currency' => null, 'unverifiable' => true, 'unattributed_observation_hash' => $current['hash'],
                'attribution_evidence' => $header['attribution_evidence'] ?? ['format' => 'accounting.redacted-source-attribution.v1', 'state' => 'unverifiable', 'financial_details_redacted' => true]];
            $current['hash'] = ReconciliationHash::content($current); $issues[] = 'source_attribution_unverifiable';
        }
        $cashMovement = !$unattributed && $cash !== null && !$suppressed
            ? array_intersect_key($proof['movement'], array_flip(['id', 'destination_type', 'destination_id', 'currency', 'date', 'direction'])) : null;
        if ($previous && (($previous['current']['hash'] ?? null) !== $current['hash'] ||
            (isset($previous['cash_movement']) && ReconciliationHash::content($previous['cash_movement']) !== ReconciliationHash::content($cashMovement)))) {
            $issues[] = 'payment_changed_since_observation';
        }
        $metrics = [];
        $reversalDate = $reversed ? substr((string) $row->reversed_at, 0, 10) : null;
        $reversalAfterCut = !$unattributed && $documentState === 'active' &&
            $this->inside($current['date'], $from, $to) && $this->inside($reversalDate, $to, '9999-12-31') &&
            $reversalDate > $to;
        $applicationState = $reversalAfterCut ? 'active' : $state;
        $effectiveApplication = $applicationState === 'active' ? $application : ($inactive ? D::fraction(0) : null);
        $m = $this->metric('payment_applications', 'payment_date', $current['date'], $current['document_currency'], $kind,
            $kind === 'sales' ? 'receipt' : 'payment', $applicationState, 'source', ['applied' => $effectiveApplication], $from, $to);
        if ($m) { $metrics[] = $m; }
        $reversalInCut = $this->inside($reversalDate, $from, $to);
        $reversalCash = $kind === 'sales' && !$unattributed && !$derived && !$reused &&
            ($reversalAfterCut || $reversalInCut)
            ? $this->verifiedSaleCashReversal($proof, $reversalDate,
                $flagsKnown && $method !== null ? $received : null, $tax, $change, $separateChange)
            : null;
        $cutCash = $reversalAfterCut ? $reversalCash : null;
        $datedReversal = $reversalInCut && isset($reversalCash['movement_id']) ? $reversalCash : null;
        if ($datedReversal !== null) {
            $metrics[] = $this->metric('native_cash_reversals', 'reversal_date', $reversalDate, $currency,
                'sales', 'receipt', 'reversal', 'source',
                ['cash' => D::fraction(D::of($datedReversal['amount'])->negated())], $from, $to);
        }
        if ($cutCash !== null && $cutCash['amount'] === null) { $issues[] = 'physical_payment_unverifiable'; }
        $cashMetricState = $cutCash === null ? $cashState : 'active';
        $cashMetrics = $cutCash === null ? ['net_receipts' => ['net' => $net], 'physical_cash' => ['cash' => $cash]]
            : ['net_receipts' => ['net' => $cutCash['net']], 'physical_cash' => ['cash' => $cutCash['amount']]];
        foreach ($cashMetrics as $scope => $amounts) {
            $m = $this->metric($scope, 'payment_date', $current['date'], $currency, $kind, $kind === 'sales' ? 'receipt' : 'payment', $cashMetricState, 'source', $amounts, $from, $to); if ($m) { $metrics[] = $m; }
        }
        return ['identity' => $identity, 'kind' => 'source_payment', 'source_kind' => $kind, 'document' => ['native_id' => (int) $row->{$parent}, 'source_id' => $table . ':' . $row->{$parent}, 'source_document_id' => $document?->id, 'number' => $header['number'] ?? $document?->number ?? $previous['document']['number'] ?? $table . ':' . $row->{$parent}], 'current' => $current, 'previous_observation' => $previous['current'] ?? $previous['previous_observation'] ?? null, 'issues' => array_values(array_unique($issues)), 'metrics' => $unattributed ? [] : $metrics,
            ...($reversalAfterCut ? ['application_reversal_after_cut' => $reversalDate] : []),
            ...($cutCash !== null ? ['cash_reversal_after_cut' => $cutCash] : []),
            ...($datedReversal !== null ? ['native_cash_reversal' => $datedReversal] : []),
            ...($cashMovement !== null ? ['cash_movement' => $cashMovement] : [])];
    }

    private function verifiedSaleCashReversal(array $proof, string $reversalDate, ?array $principal,
        ?array $tax, ?array $change, bool $separateChange): array
    {
        $unknown = ['date' => $reversalDate, 'amount' => null, 'net' => null];
        $movement = $proof['movement'];
        if ($proof['state'] !== 'reversed' || substr($movement['reversal']['date'], 0, 10) !== $reversalDate ||
            $principal === null || $tax === null || $change === null || (!$separateChange && !D::of($change)->isZero())) {
            return $unknown;
        }
        $net = D::of($principal)->plus(D::of($tax));
        $amount = D::fraction($net->plus(D::of($change)));
        if (D::of($amount)->isNegative() || !NativePaymentMovement::reversalMatches($movement, $amount, $tax)) {
            return $unknown;
        }

        return ['date' => $reversalDate, 'amount' => $amount, 'net' => D::fraction($net),
            'movement_id' => $movement['id'], 'movement_hash' => ReconciliationHash::content($movement)];
    }

    private function nativeIgtfAdjustments(string $from, string $to, array $previous, array $refunds): array
    {
        $refundEvidence = [];
        $observedAdjustmentIds = [];
        foreach ($refunds as $refund) {
            $current = $refund['current'];
            $adjustmentId = $current['adjustment']['adjustment_id'] ?? null;
            $comparison = $current['comparison'] ?? [];
            if ($adjustmentId === null || $current['date'] > $to) {
                continue;
            }
            $observedAdjustmentIds[$adjustmentId] = true;
            if (!in_array($comparison['status'] ?? null, ['matched', 'reversed'], true)) {
                continue;
            }
            $refundEvidence[$adjustmentId][$refund['identity']] = [
                'refund_identity' => $refund['identity'],
                'refund_date' => $current['date'],
                'document_amount' => $current['document_amount'],
                'document_currency' => $current['document_currency'],
                'evidence_hash' => $current['evidence_hash'],
                'comparison' => $comparison,
            ];
        }
        $prior = array_filter($previous, fn($record) => ($record['kind'] ?? '') === 'source_igtf_adjustment');
        $rows = collect();
        if (DB::getSchemaBuilder()->hasTable('document_note_adjustments')) {
            $owned = app(SabSourceReader::class)->attributedSalesQuery()->select('id');
            $rows = $this->bounded(DB::table('document_note_adjustments as adjustment')
                ->join('documents as credit', 'credit.id', '=', 'adjustment.document_id')
                ->join('documents as invoice', 'invoice.id', '=', 'adjustment.affected_document_id')
                ->join('notes as relation', function ($join) {
                    $join->on('relation.document_id', '=', 'credit.id')->on('relation.affected_document_id', '=', 'invoice.id');
                })
                ->where('adjustment.kind', 'IGTF')->where('relation.note_type', 'credit')->where('credit.document_type_id', '07')->where('invoice.document_type_id', '01')
                ->whereIn('credit.id', clone $owned)->whereIn('invoice.id', $owned)
                ->where(fn($query) => $query->whereBetween('adjustment.created_at', [$from . ' 00:00:00', $to . ' 23:59:59.999999'])
                    ->orWhereBetween('adjustment.reversed_at', [$from . ' 00:00:00', $to . ' 23:59:59.999999'])
                    ->orWhereIn('adjustment.id', array_keys($observedAdjustmentIds)))
                ->select('adjustment.id', 'adjustment.amount', 'adjustment.calculation_snapshot', 'adjustment.status',
                    'adjustment.created_at', 'adjustment.reversed_at', 'credit.id as note_id', 'credit.series', 'credit.number',
                    'invoice.id as invoice_id', 'invoice.currency_type_id as currency'));
        }
        $unverifiedRefunds = [];
        if ($rows->isNotEmpty() && DB::getSchemaBuilder()->hasTable('document_note_refunds')) {
            $history = $this->bounded(DB::table('document_note_refunds as refund')
                ->join('document_note_adjustments as adjustment', fn($join) => $join
                    ->on('adjustment.id', '=', 'refund.adjustment_id')
                    ->on('adjustment.document_id', '=', 'refund.document_id')
                    ->on('adjustment.affected_document_id', '=', 'refund.affected_document_id'))
                ->where('refund.component', 'IGTF')->whereIn('refund.adjustment_id', $rows->pluck('id'))
                ->where('refund.date_of_payment', '<=', $to)->select('refund.id', 'refund.adjustment_id'));
            foreach ($history as $refund) {
                $identity = 'igtf-refund:' . $refund->id;
                if (isset($refundEvidence[$refund->adjustment_id][$identity])) { continue; }
                try {
                    $proof = app(NativeReceiptRefund::class)->observeIgtf((int) $refund->id);
                    $comparison = app(IgtfReceiptAccounting::class)->refundEntryComparison($proof, $to);
                    if (in_array($comparison['status'], ['matched', 'reversed'], true)) {
                        $refundEvidence[$refund->adjustment_id][$identity] = [
                            'refund_identity' => $identity, 'refund_date' => $proof['date'],
                            'document_amount' => $proof['document_amount'], 'document_currency' => $proof['document_currency'],
                            'evidence_hash' => ReconciliationHash::content($proof), 'comparison' => $comparison,
                        ];
                        continue;
                    }
                } catch (ApiProblem) {
                    // An unavailable or changed source does not prove a historical amount.
                }
                $unverifiedRefunds[$refund->adjustment_id][$identity] = true;
            }
        }
        foreach ($refundEvidence as &$links) { ksort($links, SORT_STRING); }
        unset($links);
        $records = [];
        foreach ($rows as $row) {
            $identity = 'document_note_adjustments:' . $row->id;
            $amount = in_array($row->currency, ['VES', 'USD'], true) ? $this->operand($row, 'amount') : null;
            $validAmount = $amount !== null && D::of($amount)->isPositive();
            $reversalAfterCut = $row->reversed_at !== null && substr($row->reversed_at, 0, 10) > $to;
            $state = match (true) {
                $reversalAfterCut => 'requires_review',
                $row->reversed_at !== null => 'reversed',
                in_array($row->status, ['blocked', 'confirmed'], true) => $row->status,
                default => 'requires_review',
            };
            $links = array_values($refundEvidence[$row->id] ?? []);
            $issues = [$state === 'blocked' ? 'igtf_adjustment_blocked' : 'igtf_adjustment_accounting_unverified'];
            if (!$validAmount) { $issues[] = 'igtf_adjustment_amount_unverified'; }
            $refundComparison = null;
            $unverified = array_keys($unverifiedRefunds[$row->id] ?? []);
            if ($validAmount && ($links !== [] || $unverified !== [])) {
                $active = D::of(0);
                $reversed = D::of(0);
                $activeCarrying = D::of(0);
                $reversedCarrying = D::of(0);
                $unverifiedCarrying = $unverified;
                foreach ($links as $link) {
                    if ($link['document_currency'] !== $row->currency) {
                        $unverified[] = $link['refund_identity'];
                        $unverifiedCarrying[] = $link['refund_identity'];
                        continue;
                    }
                    $wasReversed = $link['comparison']['status'] === 'reversed';
                    if ($wasReversed) {
                        $reversed = $reversed->plus(D::of($link['document_amount']));
                    } else {
                        $active = $active->plus(D::of($link['document_amount']));
                    }
                    $taxProof = $link['comparison']['tax_carrying_comparison'] ?? [];
                    $carrying = $this->fraction($taxProof['original_receipt']['refund_measurement']['carrying_amount_ves'] ?? null);
                    if (($taxProof['status'] ?? null) !== 'matched' || $carrying === null || !D::of($carrying)->isPositive()) {
                        $unverifiedCarrying[] = $link['refund_identity'];
                    } elseif ($wasReversed) {
                        $reversedCarrying = $reversedCarrying->plus(D::of($carrying));
                    } else {
                        $activeCarrying = $activeCarrying->plus(D::of($carrying));
                    }
                }
                sort($unverified, SORT_STRING);
                sort($unverifiedCarrying, SORT_STRING);
                $remaining = D::of($amount)->minus($active);
                if ($remaining->isNegative()) { $issues[] = 'igtf_adjustment_refunds_exceed_amount'; }
                $refundComparison = [
                    'basis' => 'verified_refunds_through_cut_end',
                    'unverified_refund_identities' => $unverified,
                    'currency' => $row->currency,
                    'active' => D::fraction($active),
                    'reversed' => D::fraction($reversed),
                    'amount_not_covered_by_verified_refunds' => $remaining->isNegative() || $unverified !== [] ? null : D::fraction($remaining),
                    'verified_tax_carrying_ves' => [
                        'active' => D::fraction($activeCarrying),
                        'reversed' => D::fraction($reversedCarrying),
                        'unverified_refund_identities' => $unverifiedCarrying,
                    ],
                ];
            }
            $records[$identity] = ['identity' => $identity, 'kind' => 'source_igtf_adjustment', 'source_kind' => 'sales',
                'document' => ['source_document_id' => null, 'source_id' => 'documents:' . $row->note_id,
                    'number' => trim($row->series . '-' . $row->number, '-')],
                'current' => ['id' => (string) $row->id, 'state' => $state, 'created_at' => $row->created_at,
                    'reversed_at' => $row->reversed_at,
                    ...($reversalAfterCut ? ['observed_status' => $row->status, 'reversal_after_cut' => true] : []),
                    'invoice_source_id' => 'documents:' . $row->invoice_id,
                    'amount' => $validAmount ? $amount : null, 'currency' => $validAmount ? $row->currency : null,
                    'verified_refund_effects' => $links,
                    'refund_comparison' => $refundComparison],
                'previous_observation' => $prior[$identity]['current'] ?? $prior[$identity]['previous_observation'] ?? null,
                'issues' => $issues, 'metrics' => []];
        }
        foreach (array_diff_key($prior, $records) as $identity => $old) {
            $records[$identity] = ['identity' => $identity, 'kind' => 'source_igtf_adjustment', 'source_kind' => 'sales',
                'document' => $old['document'], 'current' => null,
                'previous_observation' => $old['current'] ?? $old['previous_observation'] ?? null,
                'issues' => ['igtf_adjustment_source_unavailable'], 'metrics' => []];
        }
        return array_values($records);
    }

    private function nativeIgtfRefunds(string $from, string $to, array $previous): array
    {
        $prior = array_filter($previous, fn($record) => ($record['kind'] ?? '') === 'source_igtf_refund');
        $datedReversals = JournalEntry::whereBetween('accounting_date', [$from, $to])
            ->whereNotNull('posted_at')->whereNotNull('reversal_of')->select('reversal_of');
        $datedEntries = JournalEntry::whereNotNull('posted_at')->where('metadata->financial_effect->kind', 'igtf_refund')
            ->where(fn($entries) => $entries->whereBetween('accounting_date', [$from, $to])->orWhereIn('id', $datedReversals))
            ->selectRaw("(metadata #>> '{financial_effect,refund_id}')::numeric AS refund_id")->distinct();
        $postedRefunds = $this->bounded(clone $datedEntries)
            ->pluck('refund_id')->filter()->mapWithKeys(fn($id) => ['igtf-refund:' . $id => []])->all();
        $rows = collect();
        if (DB::getSchemaBuilder()->hasTable('document_note_refunds')) {
            $owned = app(SabSourceReader::class)->attributedSalesQuery()->select('id');
            $rows = $this->bounded(DB::table('document_note_refunds as refund')
                ->join('documents as credit', 'credit.id', '=', 'refund.document_id')
                ->join('documents as invoice', 'invoice.id', '=', 'refund.affected_document_id')
                ->join('notes as relation', function ($join) {
                    $join->on('relation.document_id', '=', 'credit.id')->on('relation.affected_document_id', '=', 'invoice.id');
                })
                ->where('refund.component', 'IGTF')->where('relation.note_type', 'credit')->where('credit.document_type_id', '07')->where('invoice.document_type_id', '01')
                ->whereIn('credit.id', clone $owned)->whereIn('invoice.id', $owned)
                ->where(fn($query) => $query->whereBetween('refund.date_of_payment', [$from, $to])
                    ->orWhereBetween('refund.reversed_at', [$from . ' 00:00:00', $to . ' 23:59:59.999999'])
                    ->orWhereIn('refund.id', $datedEntries))
                ->select('refund.id', 'refund.date_of_payment', 'credit.id as note_id', 'credit.series', 'credit.number',
                    'invoice.id as invoice_id'));
        }
        $records = [];
        foreach ($rows as $row) {
            $identity = 'igtf-refund:' . $row->id;
            $records[$identity] = ['identity' => $identity, 'kind' => 'source_igtf_refund', 'source_kind' => 'sales',
                'document' => ['source_document_id' => null, 'source_id' => 'documents:' . $row->note_id,
                    'number' => trim($row->series . '-' . $row->number, '-')],
                'current' => ['id' => (string) $row->id, 'state' => 'requires_review', 'date' => $row->date_of_payment,
                    'invoice_source_id' => 'documents:' . $row->invoice_id],
                'previous_observation' => $prior[$identity]['current'] ?? $prior[$identity]['previous_observation'] ?? null,
                'issues' => ['igtf_refund_requires_review'], 'metrics' => []];
            try {
                $proof = app(NativeReceiptRefund::class)->observeIgtf((int) $row->id);
                $records[$identity]['document']['source_document_id'] = $proof['note_id'];
                $records[$identity]['current'] += [
                    'cash_amount' => $proof['cash_amount'], 'cash_currency' => $proof['cash_currency'],
                    'document_amount' => $proof['document_amount'], 'document_currency' => $proof['document_currency'],
                    'movement' => $proof['movement'], 'adjustment' => $proof['igtf'], 'reversal' => $proof['reversal'],
                    'evidence_hash' => ReconciliationHash::content($proof),
                    'original_receipt' => app(IgtfReceiptAccounting::class)->refundOriginalReceipt($proof, $to),
                ];
                $reversedAtCut = isset($proof['reversal']['date']) && $proof['reversal']['date'] <= $to;
                $records[$identity]['current']['state'] = $reversedAtCut ? 'reversed' : 'disbursement_verified';
                $comparison = app(IgtfReceiptAccounting::class)->refundEntryComparison($proof, $to);
                $records[$identity]['current']['comparison'] = $comparison;
                $records[$identity]['issues'] = match ($comparison['status']) {
                    'matched', 'reversed' => [],
                    'requires_review' => ['igtf_refund_accounting_link_unverified'],
                    default => ['igtf_refund_accounting_link_missing'],
                };
                if (in_array($comparison['status'], ['matched', 'reversed'], true)) {
                    if (($comparison['tax_carrying_comparison']['status'] ?? null) !== 'matched') {
                        $records[$identity]['issues'][] = 'igtf_refund_tax_carrying_evidence_pending';
                    }
                    $records[$identity]['metrics'] = $this->igtfRefundCashMetrics($proof, $comparison, $from, $to);
                    $this->flagRefundDateDifferences($records[$identity], $proof, $comparison, $from, $to);
                }
            } catch (ApiProblem) {
                // Preserve the occurrence and task without projecting unverified amounts.
            }
        }
        foreach (array_diff_key($prior + $postedRefunds, $records) as $identity => $old) {
            $records[$identity] = ['identity' => $identity, 'kind' => 'source_igtf_refund', 'source_kind' => 'sales',
                'document' => $old['document'] ?? ['source_document_id' => null, 'number' => $identity], 'current' => null,
                'previous_observation' => $old['current'] ?? $old['previous_observation'] ?? null,
                'issues' => ['igtf_refund_source_unavailable'], 'metrics' => []];
        }
        return array_values($records);
    }

    private function igtfRefundCashMetrics(array $refund, array $comparison, string $from, string $to): array
    {
        $dates = [
            ['source', 'payment_date', $refund['date'], 'active', $refund['cash_amount']],
            ['accounting', 'accounting_date', $comparison['accounting_date'], 'active', $refund['cash_amount']],
        ];
        if ($comparison['status'] === 'reversed') {
            $offset = D::fraction(D::of($refund['cash_amount'])->negated());
            $dates[] = ['source', 'payment_date', $refund['reversal']['date'], 'reversal', $offset];
            $dates[] = ['accounting', 'accounting_date', $comparison['reversal_accounting_date'], 'reversal', $offset];
        }
        $metrics = [];
        foreach ($dates as [$side, $basis, $date, $state, $amount]) {
            $metric = $this->metric('physical_cash', $basis, $date, $refund['cash_currency'], 'sales',
                'igtf_refund', $state, $side, ['cash' => $amount], $from, $to);
            if ($metric) { $metrics[] = $metric; }
        }
        return $metrics;
    }

    private function flagRefundDateDifferences(array &$record, array $source, array $comparison, string $from, string $to): void
    {
        $dates = [
            'disbursement' => [$source['date'], $comparison['accounting_date']],
            'reversal' => [$source['reversal']['date'] ?? null, $comparison['reversal_accounting_date'] ?? null],
        ];
        $differences = [];
        foreach ($dates as $event => [$sourceDate, $bookDate]) {
            if ($sourceDate && $bookDate && $sourceDate !== $bookDate &&
                ($this->inside($sourceDate, $from, $to) || $this->inside($bookDate, $from, $to))) {
                $differences[$event] = ['source_date' => $sourceDate, 'accounting_date' => $bookDate];
            }
        }
        if ($differences) {
            $record['current']['date_differences'] = $differences;
            $record['issues'][] = 'refund_dates_differ';
        }
    }

    private function nativeReceiptRefunds(string $from, string $to, array $previous): array
    {
        $previous = array_filter($previous, fn($record) => ($record['kind'] ?? '') === 'source_receipt_refund');
        $priorIds = [];
        foreach (array_keys($previous) as $identity) {
            if (preg_match('/^document_note_refunds:([1-9][0-9]{0,9})$/D', $identity, $match)) {
                $priorIds[] = (int) $match[1];
            }
        }
        $datedReversals = JournalEntry::whereBetween('accounting_date', [$from, $to])
            ->whereNotNull('posted_at')->whereNotNull('reversal_of')->select('reversal_of');
        $datedEntries = JournalEntry::whereNotNull('posted_at')
            ->where(fn($range) => $range->whereBetween('accounting_date', [$from, $to])->orWhereIn('id', $datedReversals))
            ->select('id');
        $bookRefundIds = Settlement::whereNotNull('native_refund_id')
            ->whereIn('journal_entry_id', $datedEntries)->select('native_refund_id');
        $ids = [];
        if (DB::getSchemaBuilder()->hasTable('document_note_refunds')) {
            $owned = app(SabSourceReader::class)->attributedSalesQuery()->select('id');
            $ids = $this->bounded(DB::table('document_note_refunds')->select('id')->where('component', 'principal')
                ->whereIn('document_id', clone $owned)->whereIn('affected_document_id', $owned)
                ->where(fn($query) => $query->whereBetween('date_of_payment', [$from, $to])
                    ->orWhereBetween('reversed_at', [$from . ' 00:00:00', $to . ' 23:59:59.999999'])
                    ->orWhereIn('id', $bookRefundIds)->orWhereIn('id', $priorIds)))
                ->pluck('id')->all();
        }
        $records = [];
        $source = app(NativeReceiptRefund::class);
        $accounting = app(ReceiptRefundAccounting::class);
        // A posted refund is a book-owned lead even when SAB no longer has the source row.
        $postedIds = $this->bounded((clone $bookRefundIds)->distinct())->pluck('native_refund_id')->all();
        foreach (array_unique([...$ids, ...$priorIds, ...$postedIds]) as $id) {
            $identity = 'document_note_refunds:' . $id;
            $prior = $previous[$identity] ?? [];
            $record = ['identity' => $identity, 'kind' => 'source_receipt_refund', 'source_kind' => 'sales',
                'document' => $prior['document'] ?? ['source_document_id' => null, 'number' => $identity],
                'current' => null, 'previous_observation' => $prior['current'] ?? $prior['previous_observation'] ?? null,
                'issues' => ['receipt_refund_source_unverified'], 'metrics' => []];
            try {
                $evidence = $source->observe((int) $id, allowReversed: true);
                $state = !empty($evidence['reversal']) && $evidence['reversal']['date'] <= $to ? 'reversed' : 'active';
                $comparison = $accounting->comparison($evidence, $to);
                $metrics = [$this->metric('physical_cash', 'payment_date', $evidence['date'], $evidence['cash_currency'],
                    'sales', 'receipt_refund', 'active', 'source', ['cash' => $evidence['cash_amount']], $from, $to)];
                if ($state === 'reversed') {
                    $metrics[] = $this->metric('physical_cash', 'payment_date', $evidence['reversal']['date'],
                        $evidence['cash_currency'], 'sales', 'receipt_refund', 'reversal', 'source',
                        ['cash' => D::fraction(D::of($evidence['cash_amount'])->negated())], $from, $to);
                }
                $record['document'] = ['source_document_id' => $evidence['note_id'], 'number' => $evidence['note_number']];
                $record['current'] = ['id' => $evidence['id'], 'date' => $evidence['date'], 'state' => $state,
                    'currency' => $evidence['cash_currency'], 'amount' => $evidence['cash_amount'], 'cash_flow' => 'outflow',
                    'invoice_id' => $evidence['invoice_id'], 'receipt_id' => $evidence['receipt']['id'],
                    'document_amount' => $evidence['document_amount'], 'document_currency' => $evidence['document_currency'],
                    'reversal' => $evidence['reversal'], 'evidence_hash' => $accounting->evidenceHash($evidence),
                    'comparison' => $comparison];
                $record['metrics'] = array_values(array_filter($metrics));
                $record['issues'] = match ($comparison['status']) {
                    'pending' => ['receipt_refund_accounting_link_missing'],
                    'review_required' => ['receipt_refund_link_needs_review'],
                    default => [],
                };
                if ($comparison['status'] === 'matched') {
                    $this->flagRefundDateDifferences($record, $evidence, $comparison, $from, $to);
                }
            } catch (ApiProblem) {
                // Keep prior own evidence without projecting amounts from unverified current rows.
            }
            $records[] = $record;
        }
        return $records;
    }

    private function linkedSaleNotes(string $from, string $to, string $sourceCompanyId, array $datedNoteIds): array
    {
        if (!DB::getSchemaBuilder()->hasTable('sale_notes')) { return []; }
        $reader = app(SabSourceReader::class);
        $owned = $reader->attributedSalesQuery()->where('document_type_id', '01');
        $hasRelated = DB::getSchemaBuilder()->hasColumn('documents', 'sale_notes_relateds');
        $invoiceLink = fn($link) => \Modules\Accounting\Domain\SaleNoteConversion::link($link, $hasRelated);
        $hasIssuer = DB::getSchemaBuilder()->hasColumn('sale_notes', 'issuer_rif');
        $hasPayments = DB::getSchemaBuilder()->hasTable('sale_note_payments');
        $bookTaxId = \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId(
            app(\Modules\Accounting\Domain\CompanyContext::class)->company()->tax_id
        );
        $removedReceipts = $hasPayments ? $this->removedSaleNoteMovements($from, $to) : null;
        $query = DB::table('sale_notes')->select('id', 'external_id', 'document_id', 'date_of_issue', 'series', 'number',
            'state_type_id', 'currency_type_id', 'exchange_rate_sale', 'total_value', 'total_igv', 'total_taxes',
            'total', 'total_payable', 'calculation_snapshot', 'customer_id')
            ->where(function ($scope) use ($from, $to, $hasPayments, $datedNoteIds, $removedReceipts) {
                $scope->whereBetween('date_of_issue', [$from, $to])->orWhereIn('id', $datedNoteIds);
                foreach ($this->commercialPaymentDates('sale_notes', $from, $to) as $field => $paymentsInRange) {
                    $scope->orWhereIn($field, $paymentsInRange);
                }
                if ($removedReceipts !== null) {
                    $scope->orWhereIn(DB::raw('sale_notes.id::text'), (clone $removedReceipts)
                        ->selectRaw("g.report_context #>> '{sale_note_origin,note_id}'"));
                }
                if ($hasPayments) {
                    $scope->orWhereIn('id', DB::table('sale_note_payments')->select('sale_note_id')
                        ->where(fn($payment) => $payment->whereBetween('date_of_payment', [$from, $to])
                            ->orWhereExists(fn($movement) => $movement->selectRaw('1')->from('global_payments as g')
                                ->whereColumn('g.payment_id', 'sale_note_payments.id')
                                ->where('g.payment_type', \App\Models\Tenant\SaleNotePayment::class)
                                ->whereBetween('g.report_context->reversal->date', [$from . ' 00:00:00', $to . ' 23:59:59']))));
                }
            })
            ->where(function ($query) use ($owned, $hasIssuer, $bookTaxId, $invoiceLink) {
                $query->where(function ($linked) use ($owned, $hasIssuer, $invoiceLink) {
                    if ($hasIssuer) { $linked->whereNull('issuer_rif'); }
                    $linked->whereExists((clone $owned)->selectRaw('1')->where($invoiceLink));
                });
                if ($hasIssuer && $bookTaxId !== null) {
                    $rif = "translate(issuer_rif, '-. ' || chr(9) || chr(10) || chr(11) || chr(12) || chr(13), '')";
                    $query->orWhereRaw("upper($rif COLLATE \"C\") = ?", [$bookTaxId]);
                }
            })
            ->whereNotExists(fn($query) => $query->selectRaw('1')->from('documents')
                ->where('document_type_id', '01')->whereNotIn('id', (clone $owned)->select('id'))
                ->where($invoiceLink));
        if ($hasIssuer) { $query->addSelect('issuer_rif'); }
        $notes = $this->bounded($query);
        if ($notes->isEmpty()) { return []; }
        $origins = $this->saleNoteCommercialOrigins($notes->pluck('id')->all());
        $removedByNote = $removedReceipts === null ? collect() : $this->bounded($removedReceipts
            ->whereIn('g.report_context->sale_note_origin->note_id', $notes->pluck('id')->map(fn($id) => (string) $id))
            ->select('g.*')->selectRaw('EXISTS (SELECT 1 FROM global_payments AS other
                WHERE other.payment_type = g.payment_type AND other.payment_id = g.payment_id
                  AND other.id <> g.id) AS duplicate_movement'))
            ->groupBy(fn($movement) => $this->jsonObject($movement->report_context)['sale_note_origin']['note_id']);
        $noteInvoicePairs = $this->bounded(DB::table('documents')
            ->whereIn('documents.id', (clone $owned)->select('id'))
            ->join('sale_notes', $invoiceLink)
            ->whereIn('sale_notes.id', $notes->pluck('id'))
            ->select('documents.id', 'documents.external_id', 'documents.series', 'documents.number',
                'documents.state_type_id', 'documents.currency_type_id', 'sale_notes.id as linked_note_id'));
        $ownedInvoices = $noteInvoicePairs->keyBy('id');
        $invoicesByNote = $noteInvoicePairs->groupBy('linked_note_id');
        $documents = $this->bounded(SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])
            ->where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', $sourceCompanyId)
            ->whereIn('source_id', $ownedInvoices->keys()->map(fn($id) => 'documents:' . $id)))->keyBy('source_id');
        $versions = $this->bounded(SourceVersion::join('accounting_source_documents as d', function ($join) {
            $join->on('d.id', '=', 'accounting_source_versions.source_document_id')
                ->on('d.organization_id', '=', 'accounting_source_versions.organization_id')
                ->on('d.company_id', '=', 'accounting_source_versions.company_id')
                ->on('d.source_revision', '=', 'accounting_source_versions.revision');
        })->whereIn('accounting_source_versions.source_document_id', $documents->pluck('id'))
            ->select('accounting_source_versions.*'))->keyBy('source_document_id');
        $ownNotes = $this->bounded(SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])
            ->where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', $sourceCompanyId)
            ->where('kind', 'sale_note')->whereIn('source_id', $notes->pluck('id')->map(fn($id) => 'sale_notes:' . $id)))
            ->keyBy('source_id');
        $noteEntries = $this->bounded(JournalEntry::whereIn('source_document_id', $ownNotes->pluck('id'))
            ->whereNotNull('posted_at')->whereNull('reversal_of')->orderBy('accounting_date')->orderBy('id'));
        $noteVersions = $this->bounded(SourceVersion::whereIn('source_document_id', $noteEntries->pluck('source_document_id'))
            ->whereIn('revision', $noteEntries->pluck('source_revision')))->keyBy(fn($v) => $v->source_document_id . ':' . $v->revision);
        $noteReversals = $this->bounded(JournalEntry::whereIn('reversal_of', $noteEntries->pluck('id'))
            ->whereNotNull('posted_at'))->keyBy('reversal_of');
        $noteEntries = $noteEntries->groupBy('source_document_id');
        $payments = $hasPayments
            ? $this->bounded(DB::table('sale_note_payments')->whereIn('sale_note_id', $notes->pluck('id'))
                ->orderBy('id'))->groupBy('sale_note_id') : collect();
        $converted = $payments->isEmpty() ? collect() : $this->bounded(DB::table('document_payments')
            ->whereIn('document_id', $ownedInvoices->keys())
            ->where('payment_method_snapshot->receipt_origin->type', \App\Models\Tenant\SaleNotePayment::class)
            ->orderBy('id'))->groupBy('document_id');
        $movements = $payments->isEmpty() ? collect() : $this->bounded(DB::table('global_payments')
            ->where('payment_type', \App\Models\Tenant\SaleNotePayment::class)
            ->whereIn('payment_id', $payments->flatten(1)->pluck('id')))->groupBy('payment_id');
        $records = [];
        foreach ($notes as $note) {
            $links = $invoicesByNote->get($note->id, collect());
            $generation = \Modules\Accounting\Domain\NativeSalesChange::generation($note->external_id);
            if ($generation === null) { continue; }
            $invoices = $links->sortBy('id')->values()->map(function ($invoice) use ($documents, $versions) {
                $document = $documents->get('documents:' . $invoice->id);
                $version = $document ? $versions->get($document->id) : null;
                $generation = \Modules\Accounting\Domain\NativeSalesChange::generation($invoice->external_id);
                $verified = $generation !== null && $version &&
                    ($version->snapshot['source_generation_hash'] ?? null) === $generation &&
                    hash_equals((string) ($document->metadata['source_hash'] ?? ''), $version->hash) &&
                    app(SourceHistoryService::class)->integrity($version)['state'] === 'verified';
                return ['source_id' => 'documents:' . $invoice->id, 'source_document_id' => $verified ? $document->id : null,
                    'book_link' => $verified ? 'verified' : ($document ? 'requires_review' : 'not_received'),
                    'number' => trim($invoice->series . '-' . $invoice->number, '-'),
                    'state' => $this->state(['state' => $invoice->state_type_id])];
            })->all();
            $currency = in_array($note->currency_type_id, ['VES', 'USD'], true) ? $note->currency_type_id : null;
            $fields = ['base' => 'total_value', 'vat' => 'total_igv', 'taxes' => 'total_taxes',
                'total' => 'total', 'payable' => $note->total_payable === null ? 'total' : 'total_payable'];
            $amounts = [];
            foreach ($fields as $name => $field) {
                $amounts[$name] = $currency ? $this->operand($note, $field) : null;
            }
            $state = $this->state(['state' => $note->state_type_id]);
            $metric = $this->metric('sale_note_lineage', 'issue_date', $note->date_of_issue, $currency,
                'sales', 'sale_note', $state, 'source', $amounts, $from, $to);
            $receiptLinks = $this->saleNoteReceiptLinks($note, $payments->get($note->id, collect()),
                $links->pluck('id')->flatMap(fn($id) => $converted->get($id, collect())), $ownedInvoices, $movements);
            $metrics = $metric ? [$metric] : [];
            $issues = $metric && in_array(null, $amounts, true) ? ['sale_note_amount_unverified'] : [];
            foreach ($removedByNote->get($note->id, []) as $movement) {
                $receipt = $this->removedSaleNoteReceipt($note, $generation, $movement);
                if ($receipt === null) { continue; }
                if ($receipt === []) {
                    $issues[] = 'sale_note_cash_unverified';
                    continue;
                }
                $receiptLinks[] = $receipt;
            }
            $bookEffects = [];
            $own = $ownNotes->get('sale_notes:' . $note->id);
            foreach ($own ? $noteEntries->get($own->id, []) : [] as $entry) {
                $version = $noteVersions->get($own->id . ':' . $entry->source_revision);
                $effect = $version ? app(SaleNoteAccounting::class)->capturedPosting($own, $version, $entry,
                    $noteReversals->get($entry->id), $generation, $to) : null;
                if (!$effect) {
                    $issues[] = 'sale_note_book_effect_unverified';
                    continue;
                }
                $bookEffects[] = $effect;
                foreach ([[$effect['accounting_date'], false], [$effect['reversal']['accounting_date'] ?? null, true]] as [$date, $reversed]) {
                    $bookAmounts = $reversed ? array_map(fn($value) => D::fraction(D::of($value)->negated()), $effect['amounts']) : $effect['amounts'];
                    $event = $this->metric('sale_note_book_effects', 'accounting_date', $date, $effect['currency'],
                        'sales', 'sale_note', $reversed ? 'reversed' : 'active', 'book', $bookAmounts, $from, $to);
                    if ($event) { $metrics[] = $event; }
                }
            }
            $active = array_values(array_filter($bookEffects, fn($effect) => $effect['state_at_interval_end'] === 'active'));
            $bookComparison = null;
            if (count($active) > 1) {
                $issues[] = 'sale_note_multiple_book_effects';
                $bookComparison = ['status' => 'multiple_book_effects'];
            } elseif ($active) {
                $effect = $active[0];
                $differences = [];
                $unknown = [];
                if ($currency === null) { $unknown[] = 'currency'; }
                elseif ($currency !== $effect['currency']) { $differences[] = 'currency'; }
                if ($state !== 'active') { $differences[] = 'state'; }
                if ($invoices !== []) { $differences[] = 'conversion'; }
                foreach ($effect['amounts'] as $key => $value) {
                    if ($amounts[$key] === null || $currency === null) { $unknown[] = $key; }
                    elseif ($currency === $effect['currency'] && !D::of($value)->isEqualTo(D::of($amounts[$key]))) {
                        $differences[] = $key;
                    }
                }
                $status = $differences !== [] ? 'different' : ($unknown !== [] ? 'unverified' : 'matched');
                $bookComparison = ['status' => $status, 'journal_entry_id' => $effect['journal_entry_id'],
                    'different_fields' => $differences, 'unverified_fields' => $unknown];
                if ($status !== 'matched') { $issues[] = 'sale_note_book_effect_requires_review'; }
            } elseif ($metrics && $state === 'active' && $invoices === []) {
                $issues[] = 'sale_note_book_effect_missing';
                $bookComparison = ['status' => 'no_active_book_effect'];
            }
            foreach ($receiptLinks as $receipt) {
                if (!$this->inside($receipt['date'], $from, $to)) { continue; }
                $receiptState = $receipt['state'] === 'reversed' ? 'reversed' : $state;
                if ($receiptState === 'active' && !$invoices) { $issues[] = 'sale_note_receipt_book_application_pending'; }
                $amount = $receiptState === 'active' ? $receipt['applied_to_note'] : null;
                if ($receiptState === 'active' && ($amount === null || $currency === null)) { $issues[] = 'sale_note_receipt_amount_unverified'; }
                $application = $this->metric('sale_note_applications', 'payment_date', $receipt['date'], $currency,
                    'sales', 'sale_note_receipt', $receiptState, 'source', ['applied' => $amount], $from, $to);
                if ($application) { $metrics[] = $application; }
                $cash = $receipt['cash'];
                if ($cash['state'] === 'unverifiable') { $issues[] = 'sale_note_cash_unverified'; }
                if (in_array('unverifiable', array_column($receipt['applications'], 'state'), true)) {
                    $issues[] = 'sale_note_receipt_reuse_unverified';
                }
            }
            $records[] = ['identity' => 'sale-note:' . $note->id . ':' . $generation,
                'kind' => 'source_sale_note_lineage', 'source_kind' => 'sales',
                'document' => ['native_id' => $note->id, 'number' => trim($note->series . '-' . $note->number, '-'),
                    'source_document_id' => $bookEffects ? $own->id : (count($invoices) === 1 ? $invoices[0]['source_document_id'] : null)],
                'current' => ['date' => $note->date_of_issue, 'invoices' => $invoices, 'state' => $state,
                    'customer_id' => (string) $note->customer_id,
                    'currency' => $currency, 'amounts' => $amounts, 'receipt_links' => $receiptLinks,
                    ...($bookEffects ? ['book_effects' => $bookEffects] : []),
                    ...($bookComparison !== null ? ['book_comparison' => $bookComparison] : []),
                    'attribution_basis' => isset($note->issuer_rif) ? 'recorded_issuer' : 'attributed_invoice_link',
                    ...(!empty($origins[$note->id]) ? ['commercial_origins' => $origins[$note->id]] : [])],
                'issues' => array_values(array_unique($issues)),
                'metrics' => $metrics];
        }
        return $records;
    }

    private function removedSaleNoteMovements(string $from, string $to)
    {
        return DB::table('global_payments as g')
            ->where('g.payment_type', \App\Models\Tenant\SaleNotePayment::class)
            ->whereNotNull('g.report_context->sale_note_origin->note_id')
            ->whereNotNull('g.report_context->reversal->date')
            ->where(fn($dates) => $dates->whereBetween('g.report_context->date', [$from, $to])
                ->orWhereBetween('g.report_context->reversal->date', [$from . ' 00:00:00', $to . ' 23:59:59']))
            ->whereNotExists(fn($payment) => $payment->selectRaw('1')->from('sale_note_payments')
                ->whereColumn('sale_note_payments.id', 'g.payment_id'));
    }

    /** Null means unrelated. An empty result identifies the note but leaves the cash effect unverified. */
    private function removedSaleNoteReceipt(object $note, string $generation, object $row): ?array
    {
        $context = $this->jsonObject($row->report_context);
        $origin = $context['sale_note_origin'] ?? null;
        $rif = \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId($note->issuer_rif ?? null);
        $applied = $this->fraction($origin['applied'] ?? null);
        $received = $this->fraction($origin['received'] ?? null);
        if (($origin['version'] ?? null) !== 1 || $rif === null ||
            \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId($origin['issuer_rif'] ?? null) !== $rif ||
            ($origin['note_generation'] ?? null) !== $generation || ($origin['note_id'] ?? null) !== (string) $note->id ||
            ($origin['payment_id'] ?? null) !== (string) $row->payment_id) { return null; }
        $date = $context['date'] ?? null;
        $currency = $context['currency_type_id'] ?? null;
        if ($row->duplicate_movement || $applied === null || $received === null ||
            !D::of($applied)->isPositive() || !D::of($received)->isPositive() ||
            ($origin['note_currency'] ?? null) !== $note->currency_type_id ||
            !is_string($date) || !in_array($currency, ['VES', 'USD'], true)) { return []; }
        $proof = NativePaymentMovement::inspect([$row], 'sales', $context['method']['id'] ?? null, $currency, $date);
        if ($proof['state'] !== 'reversed' || !NativePaymentMovement::reversalMatches($proof['movement'], $received, D::fraction(0))) {
            return [];
        }
        return ['id' => (string) $row->payment_id, 'date' => $date, 'state' => 'reversed', 'receipt_kind' => 'direct',
            'applied_to_note' => $applied, 'received_amount' => $received, 'received_currency' => $currency,
            'cash' => ['state' => 'reversed', 'currency' => $currency, 'amount' => D::fraction(0), 'movement' => $proof['movement']],
            'applications' => [], 'origin_preserved_after_removal' => true,
            'source_context_sha256' => hash('sha256', $row->report_context)];
    }

    private function saleNoteReceiptLinks(object $note, iterable $payments, iterable $converted,
        \Illuminate\Support\Collection $invoices, \Illuminate\Support\Collection $movements): array
    {
        $applications = [];
        foreach ($converted as $row) {
            $origin = json_decode($row->payment_method_snapshot, true)['receipt_origin'] ?? [];
            if (($origin['sale_note_id'] ?? null) === (string) $note->id && is_string($origin['id'] ?? null)) {
                $applications[$origin['id']][] = $row;
            }
        }
        $links = [];
        foreach ($payments as $payment) {
            $amount = $this->operand($payment, 'payment');
            $original = $payment->original_amount === null ? $amount : $this->operand($payment, 'original_amount');
            $rate = $payment->exchange_rate === null ? $this->operand($note, 'exchange_rate_sale') : $this->operand($payment, 'exchange_rate');
            $matches = [];
            foreach ($applications[$payment->id] ?? [] as $row) {
                $verified = $amount !== null && $this->operand($row, 'payment') === $amount &&
                    $invoices->get($row->document_id)?->currency_type_id === $note->currency_type_id &&
                    $original !== null && $this->operand($row, 'original_amount') === $original &&
                    $rate !== null && $this->operand($row, 'exchange_rate') === $rate &&
                    $row->date_of_payment === $payment->date_of_payment &&
                    $row->payment_method_type_id === $payment->payment_method_type_id &&
                    $row->currency_type_id === ($payment->currency_type_id ?? $note->currency_type_id);
                $matches[] = ['id' => (string) $row->id, 'invoice_source_id' => 'documents:' . $row->document_id,
                    'state' => !$verified ? 'unverifiable' : (!empty($row->reversed_at) ? 'reversed' : 'reused_application')];
            }
            $method = $this->jsonObject($payment->payment_method_snapshot);
            $origin = $method['receipt_origin'] ?? null;
            $hasOrigin = $method !== null && array_key_exists('receipt_origin', $method) && $origin !== null;
            $commercialTable = match ($origin['type'] ?? null) {
                \Modules\Sale\Models\QuotationPayment::class => 'quotation_payments',
                \Modules\Sale\Models\TechnicalServicePayment::class => 'technical_service_payments',
                default => null,
            };
            $originId = \App\Database\IntegerTransport::positiveKey($origin['id'] ?? null);
            $links[] = ['id' => (string) $payment->id, 'date' => $payment->date_of_payment,
                'applied_to_note' => $amount, 'received_amount' => $original,
                'received_currency' => $payment->currency_type_id ?? $note->currency_type_id,
                'exchange_rate' => $rate, 'applications' => $matches,
                'receipt_kind' => $method === null ? 'unverifiable' : ($hasOrigin ? 'reused' : 'direct'),
                ...($commercialTable && $originId !== null ? ['commercial_origin_identity' => $commercialTable . ':' . $originId] : []),
                'cash' => $this->saleNoteCash($note, $payment, $movements->get($payment->id, collect())->all()),
                'state' => empty($payment->reversed_at) ? 'recorded' : 'reversed'];
        }
        return $links;
    }

    private function saleNoteCash(object $note, object $payment, array $movements): array
    {
        $currency = $payment->currency_type_id ?? $note->currency_type_id;
        $cash = ['state' => 'unverifiable', 'currency' => $currency, 'amount' => null];
        $method = $this->jsonObject($payment->payment_method_snapshot);
        if ($method === null) { return $cash; }
        if (array_key_exists('receipt_origin', $method) && $method['receipt_origin'] !== null) {
            return is_array($method['receipt_origin']) && $method['receipt_origin']
                ? [...$cash, 'state' => 'reused_application'] : $cash;
        }
        $proof = NativePaymentMovement::inspect($movements, 'sales', $payment->payment_method_type_id, $currency, $payment->date_of_payment);
        $amount = $this->operand($payment, 'original_amount');
        $change = $this->operand($payment, 'change');
        if ($amount === null || $change === null || !D::of($amount)->isPositive() || D::of($change)->isNegative()) { return $cash; }
        if (D::of($change)->isPositive()) {
            $snapshot = $this->jsonObject($payment->calculation_snapshot);
            $tendered = $this->fraction($snapshot['values']['tendered_original_amount'] ?? null);
            $receivedChange = $this->fraction($snapshot['values']['received_change'] ?? null);
            $rate = $this->operand($payment, 'exchange_rate');
            if (($snapshot['version'] ?? null) !== D::VERSION || $tendered === null || $receivedChange === null ||
                $rate === null || !D::of($rate)->isPositive() || !in_array($note->currency_type_id, ['VES', 'USD'], true) ||
                !in_array($currency, ['VES', 'USD'], true) || !D::of($receivedChange)->isPositive() ||
                !D::of($tendered)->minus(D::of($receivedChange))->isEqualTo(D::of($amount)) ||
                !D::convert($change, $note->currency_type_id, $currency, D::represent($rate))->isEqualTo(D::of($receivedChange))) {
                return $cash;
            }
            $cash['tendered'] = $tendered;
            $cash['change'] = $receivedChange;
        }
        if ($proof['state'] === 'reversed' && NativePaymentMovement::reversalMatches($proof['movement'], $amount, D::fraction(0))) {
            return [...$cash, 'state' => 'reversed', 'amount' => D::fraction(0), 'movement' => $proof['movement']];
        }
        if ($proof['state'] === 'active' && empty($payment->reversed_at)) {
            return [...$cash, 'state' => 'active', 'amount' => $amount, 'movement' => $proof['movement']];
        }
        return $cash;
    }

    private function linkReusedPaymentComparisons(array $records, string $from, string $through): array
    {
        $applications = [];
        $noteFunding = [];
        foreach ($records as $record) {
            if ($record['kind'] === 'source_commercial_receipt' && $record['current'] !== null) {
                $current = $record['current'];
                $comparison = $current['book_comparison'] ?? [];
                $verifiedUses = array_filter($current['applications'], fn($app) => $app['state'] === 'reused_application');
                foreach ($current['applications'] as $app) {
                    if (!str_starts_with($app['payment_source_id'], 'sale_note_payments:')) { continue; }
                    $verified = $app['state'] === 'reused_application' && count($verifiedUses) === 1
                        && count($current['applications']) === 1 && $current['state'] === 'active';
                    $posted = $verified && ($comparison['status'] ?? null) === 'matched' && empty($comparison['reversal_id']);
                    $noteFunding[$app['conversion_record']][$app['payment_source_id']][] = [
                        'source_identity' => $record['identity'],
                        'customer_id' => $current['attribution']['customer_id'] ?? null,
                        'status' => $posted ? 'verified_posted_advance' : ($verified ? 'source_verified' : 'requires_review'),
                        'journal_entry_id' => $posted ? $comparison['entry_id'] : null,
                        'reference' => $posted ? $comparison['entry_reference'] : null,
                    ];
                }
            }
            if ($record['kind'] !== 'source_payment' || ($record['current']['cash_state'] ?? null) !== 'reused_application') { continue; }
            $summary = $record['payment_matches']['summaries']['application'];
            $applications[$record['identity']] = [
                'status' => $summary['complete'] ? 'matched' : 'review_required',
                'verified_linked' => $summary['verified_linked'], 'remaining' => $summary['remaining'],
                'currency' => $record['current']['document_currency'] ?? null,
            ];
        }
        $noteIdentities = array_column(array_filter($records, fn($record) => $record['kind'] === 'source_sale_note_lineage'), 'identity');
        $noteApplications = $this->bounded(JournalEntry::with(['lines', 'reversal.lines'])
            ->whereIn('metadata->financial_effect->kind', ['sale_note_advance_application', 'sale_note_direct_receipt'])
            ->whereIn('metadata->financial_effect->note_identity', $noteIdentities)
            ->whereNotNull('posted_at')->where('accounting_date', '<=', $through)
            ->orderByDesc('accounting_date')->orderByDesc('id'));
        $noteAllocations = $this->bounded(SettlementAllocation::whereIn('journal_entry_id', $noteApplications->pluck('id')))
            ->groupBy('journal_entry_id');
        $noteApplications = $noteApplications->groupBy(fn($entry) => $entry->metadata['financial_effect']['note_identity']);
        foreach ($records as &$record) {
            if ($record['current'] === null) { continue; }
            if ($record['kind'] === 'source_commercial_receipt') {
                foreach ($record['current']['applications'] as &$application) {
                    if ($application['state'] !== 'reused_application') { continue; }
                    $identity = $application['payment_source_id'];
                    if (str_starts_with($identity, 'document_payments:')) {
                        $application['book_comparison'] = isset($applications[$identity])
                            ? ['source_identity' => $identity, ...$applications[$identity]]
                            : ['status' => 'outside_cut'];
                    }
                    foreach ($application['invoice_applications'] ?? [] as $index => $invoice) {
                        if ($invoice['state'] !== 'reused_application') { continue; }
                        $identity = 'document_payments:' . $invoice['id'];
                        $application['invoice_applications'][$index]['book_comparison'] = isset($applications[$identity])
                            ? ['source_identity' => $identity, ...$applications[$identity]]
                            : ['status' => 'outside_cut'];
                    }
                }
                unset($application);
            }
            if ($record['kind'] !== 'source_sale_note_lineage') { continue; }
            $entries = $noteApplications->get($record['identity'], collect());
            $known = array_fill_keys(array_column($record['current']['receipt_links'], 'id'), true);
            foreach ($entries as $entry) {
                $effect = $entry->metadata['financial_effect'];
                if ($effect['kind'] !== 'sale_note_direct_receipt' || isset($known[$effect['payment_id']])) { continue; }
                if ($prior = app(SaleNoteDirectReceipt::class)->capturedReversedReceipt($entry)) {
                    $record['current']['receipt_links'][] = $prior;
                    $known[$effect['payment_id']] = true;
                } else {
                    $record['issues'][] = 'sale_note_receipt_book_application_unverified';
                }
            }
            foreach ($record['current']['receipt_links'] as &$receipt) {
                $funding = $noteFunding[$record['identity']]['sale_note_payments:' . $receipt['id']] ?? [];
                $receipt['funding'] = $receipt['receipt_kind'] === 'reused' && count($funding) === 1
                    && $funding[0]['customer_id'] !== null && $funding[0]['customer_id'] === $record['current']['customer_id']
                    ? array_diff_key($funding[0], ['customer_id' => true]) : ['status' => $receipt['cash']['state'] === 'active' ? 'direct_receipt' : 'requires_review'];
                $receipt['note_book_application'] = ['status' => $receipt['state'] === 'reversed'
                    ? 'native_reversed' : 'pending'];
                $candidates = $entries
                    ->filter(fn($entry) => $entry->metadata['financial_effect']['payment_id'] === $receipt['id']);
                if ($candidates->isNotEmpty()) {
                    $comparisons = $candidates->map(function ($entry) use ($noteAllocations, $record, $receipt, $through) {
                        if ($entry->metadata['financial_effect']['kind'] === 'sale_note_direct_receipt') {
                            return app(SaleNoteDirectReceipt::class)->compare($entry, $record['current'], $receipt, $through);
                        }
                        $allocation = $noteAllocations->get($entry->id, collect());
                        return $allocation->count() !== 1 ? ['status' => 'requires_review']
                            : app(SaleNoteAdvanceApplication::class)->compare($entry, $allocation->first(),
                                $record['current'], $receipt, $through);
                    })->values();
                    $active = $comparisons->where('status', 'matched');
                    $applied = $active->reduce(fn($sum, $effect) => $sum->plus(D::of($effect['amount'])), D::of(0));
                    $remaining = $receipt['applied_to_note'] ? D::of($receipt['applied_to_note'])->minus($applied) : null;
                    $status = $comparisons->contains('status', 'requires_review') || $remaining === null || $remaining->isNegative()
                        ? 'requires_review' : ($active->isEmpty() ? 'reversed' : ($remaining->isZero() ? 'matched' : 'partial'));
                    $receipt['note_book_application'] = [...($active->first() ?? $comparisons->first()),
                        'status' => $status, 'applied' => D::fraction($applied),
                        'remaining' => $remaining !== null && !$remaining->isNegative() ? D::fraction($remaining) : null,
                        'entries' => $comparisons->all()];
                }
                $cash = $receipt['cash'];
                if ($cash['state'] === 'reversed') {
                    $reversedOn = substr($cash['movement']['reversal']['date'], 0, 10);
                    if ($this->inside($reversedOn, $from, $through)) {
                        $record['metrics'][] = $this->metric('physical_cash', 'payment_date', $reversedOn,
                            $cash['currency'], 'sales', 'sale_note_receipt', 'reversal', 'source',
                            ['cash' => D::fraction(D::of($receipt['received_amount'])->negated())], $from, $through);
                        if ($receipt['note_book_application']['status'] !== 'reversed') {
                            $record['issues'][] = 'sale_note_receipt_book_application_unverified';
                        }
                    }
                }
                if ($cash['state'] !== 'reused_application' && $this->inside($receipt['date'], $from, $through)) {
                    $record['metrics'][] = $this->metric('physical_cash', 'payment_date', $receipt['date'],
                        $cash['currency'], 'sales', 'sale_note_receipt', $cash['state'] === 'reversed' ? 'active' : $cash['state'], 'source',
                        ['cash' => $cash['state'] === 'reversed' ? $receipt['received_amount'] : $cash['amount']], $from, $through);
                }
                foreach ($receipt['applications'] as &$application) {
                    if ($application['state'] !== 'reused_application') { continue; }
                    $identity = 'document_payments:' . $application['id'];
                    $comparison = $applications[$identity] ?? null;
                    $transfer = $receipt['note_book_application']['transfer'] ?? null;
                    if (!$transfer && ($receipt['funding']['status'] ?? null) === 'verified_posted_advance'
                        && $candidates->contains(fn($entry) => ($entry->metadata['financial_effect']['kind'] ?? null) === 'sale_note_advance_application')) {
                        $invoice = collect($record['current']['invoices'])->firstWhere('source_id', $application['invoice_source_id']);
                        $advance = OpenItem::where('origin_entry_id', $receipt['funding']['journal_entry_id'])->where('nature', 'advance')->first();
                        if ($advance && ($invoice['book_link'] ?? null) === 'verified' && !empty($invoice['source_document_id'])) {
                            $observed = app(SaleNoteReceiptTransfer::class)->observedCompensations($advance, $invoice['source_document_id'], $through, $application['id']);
                            if ($observed['has_verified_history']) {
                                $transfer = ['invoice_payment_id' => $application['id'], ...$observed];
                            }
                        }
                    }
                    if ($transfer && $transfer['invoice_payment_id'] === $application['id']) {
                        $applied = D::of($transfer['compensated']);
                        $remaining = D::of($receipt['applied_to_note'])->minus($applied);
                        if (!$remaining->isNegative()) {
                            $comparison = ['status' => $remaining->isZero() ? 'matched' : 'review_required',
                                'verified_linked' => D::fraction($applied), 'remaining' => D::fraction($remaining),
                                'currency' => $record['current']['currency'],
                                'basis' => isset($transfer['journal_entry_id']) ? 'reclassified_receipt_compensation' : 'restored_advance_compensation'];
                        }
                    }
                    $application['book_comparison'] = $comparison && $comparison['currency'] === $record['current']['currency']
                        ? ['source_identity' => $identity, ...$comparison]
                        : ['status' => 'outside_cut'];
                }
                unset($application);
            }
            $receiptsThroughCut = collect($record['current']['receipt_links'])
                ->filter(fn($receipt) => $receipt['date'] <= $through);
            $pending = $receiptsThroughCut->pluck('note_book_application.status');
            $reversedButStillAppliedInSab = $receiptsThroughCut->contains(
                fn($receipt) => $receipt['state'] === 'recorded' && $receipt['note_book_application']['status'] === 'reversed'
            );
            $applicationPending = 'sale_note_receipt_book_application_pending';
            if ($reversedButStillAppliedInSab && !in_array($applicationPending, $record['issues'], true)) {
                $record['issues'][] = $applicationPending;
            } elseif (!$reversedButStillAppliedInSab && !$pending->contains('pending')
                && !$pending->contains('partial') && !$pending->contains('requires_review')) {
                $record['issues'] = array_values(array_diff($record['issues'], [$applicationPending]));
            }
            if ($pending->contains('requires_review')) { $record['issues'][] = 'sale_note_receipt_book_application_unverified'; }
            unset($receipt);
        }
        unset($record);
        return $records;
    }

    private function nativeIgtfReceipts(string $from, string $to, array $previous, bool $fiscalCut): array
    {
        $prior = array_filter($previous, fn($record) => ($record['kind'] ?? '') === 'source_igtf_receipt');
        $bookEntries = JournalEntry::whereBetween('accounting_date', [$from, $to])->whereNotNull('posted_at');
        $bookReceipts = Settlement::whereNotNull('igtf_parent_id')
            ->whereIn('journal_entry_id', (clone $bookEntries)->select('id'));
        $bookReversals = Settlement::whereNotNull('igtf_parent_id')
            ->whereIn('journal_entry_id', $bookEntries->whereNotNull('reversal_of')->select('reversal_of'));
        $ids = $this->bounded(DB::table('document_payments')->select('id')
            ->whereIn('document_id', app(SabSourceReader::class)->attributedSalesQuery()->select('id'))
            ->whereNull('receipt_parent_id')->where('tax_amount', '>', 0)
            ->where(fn($query) => $query->whereBetween('date_of_payment', [$from, $to])
                ->orWhereBetween('reversed_at', [$from . ' 00:00:00', $to . ' 23:59:59.999999'])
                ->orWhereIn('id', $bookReceipts->select('igtf_parent_id'))
                ->orWhereIn('id', $bookReversals->select('igtf_parent_id'))))->pluck('id')->all();
        $records = [];
        foreach (array_unique([...$ids, ...array_column($prior, 'payment_id')]) as $id) {
            $identity = 'igtf-receipt:' . $id;
            $old = $prior[$identity] ?? [];
            $record = ['identity' => $identity, 'kind' => 'source_igtf_receipt', 'source_kind' => 'sales', 'payment_id' => (int) $id,
                'document' => $old['document'] ?? ['source_document_id' => null, 'number' => 'Cobro con IGTF #' . $id],
                'current' => null, 'previous_observation' => $old['current'] ?? $old['previous_observation'] ?? null,
                'issues' => ['igtf_receipt_unverified'], 'metrics' => []];
            $history = $fiscalCut ? app(IgtfReceiptAccounting::class)->receiptBookHistory((int) $id) : null;
            if (isset($history['source']) && $history['postings']['original']['accounting_date'] <= $to) {
                $record['fiscal_cut_operand'] = $history['source'];
            }
            try {
                $preview = app(IgtfReceiptAccounting::class)->preview((int) $id, $to);
                $source = $preview['source'];
                $comparison = $preview['comparison'];
                $record['document'] = ['source_document_id' => $source['principal_document_id'], 'number' => $source['principal_number']];
                $record['current'] = array_intersect_key($source, array_flip(['date', 'received_currency', 'received_tax',
                    'document_currency', 'tax_application', 'tax_document_id', 'tax_document_number', 'mode']));
                $record['current']['comparison'] = $comparison;
                $record['current']['source_hash'] = $preview['source_hash'];
                $record['issues'] = match ($comparison['status']) {
                    'matched' => [],
                    'missing', 'pending' => ['igtf_receipt_accounting_pending'],
                    default => ['igtf_receipt_accounting_review'],
                };
                $metric = $this->metric('igtf_receipts', 'payment_date', $source['date'], $source['received_currency'],
                    'sales', 'IGTF', 'active', 'source', ['igtf' => $source['received_tax']], $from, $to);
                if ($metric) { $record['metrics'][] = $metric; }
                if ($comparison['status'] === 'matched') {
                    $bookDate = $comparison['accounting_date'];
                    $bookMetric = $this->metric('igtf_receipts', 'accounting_date', $bookDate, $source['received_currency'],
                        'sales', 'IGTF', 'active', 'accounting', ['igtf' => $source['received_tax']], $from, $to);
                    if ($bookMetric) { $record['metrics'][] = $bookMetric; }
                    if (($metric || $bookMetric) && $bookDate !== $source['date']) {
                        $record['issues'][] = 'igtf_receipt_dates_differ';
                    }
                }
                if ($source['change'] && $comparison['status'] === 'matched') {
                    $posted = app(IgtfReceiptAccounting::class)->postedChange($source, $comparison['entry_id']);
                    if (!$posted) {
                        $record['issues'][] = 'change_disbursement_accounting_unverified';
                    } else {
                        $record['current']['posted_change_disbursements'] = $posted;
                        if ($posted['accounting_date'] !== $source['date']) {
                            $record['issues'][] = 'change_disbursement_dates_differ';
                        }
                        foreach ($posted['lines'] as $line) {
                            $change = $this->metric('change_disbursements', 'accounting_date', $posted['accounting_date'],
                                $line['currency'], 'sales', 'change', 'active', 'accounting',
                                ['cash' => $line['amount']], $from, $to);
                            if ($change) { $record['metrics'][] = $change; }
                        }
                    }
                }
            } catch (ApiProblem) {
                $history ??= app(IgtfReceiptAccounting::class)->receiptBookHistory((int) $id);
                if ($history === []) {
                    $record['issues'][] = 'igtf_receipt_accounting_review';
                } elseif ($history !== null) {
                    $bookEffects = [];
                    foreach ($history['postings'] as $kind => $posting) {
                        $reversal = $kind === 'reversal';
                        $state = $reversal ? 'reversal' : 'active';
                        $amount = D::of($history['received_tax']);
                        $metric = $this->metric('igtf_receipts', 'accounting_date', $posting['accounting_date'],
                            $history['currency'], 'sales', 'IGTF', $state, 'accounting',
                            ['igtf' => D::fraction($reversal ? $amount->negated() : $amount)], $from, $to);
                        if (!$metric) { continue; }
                        $record['metrics'][] = $metric;
                        $bookEffects[$kind] = $posting;
                        if (!array_key_exists($kind, $history['change'])) { continue; }
                        $change = $history['change'][$kind];
                        if (!$change) {
                            $record['issues'][] = 'change_disbursement_accounting_unverified';
                            continue;
                        }
                        foreach ($change['lines'] as $line) {
                            $amount = D::of($line['amount']);
                            $metric = $this->metric('change_disbursements', 'accounting_date', $posting['accounting_date'],
                                $line['currency'], 'sales', 'change', $state, 'accounting',
                                ['cash' => D::fraction($reversal ? $amount->negated() : $amount)], $from, $to);
                            if ($metric) { $record['metrics'][] = $metric; }
                        }
                    }
                    if ($nativeReversal = $history['native_reversal']) {
                        $this->addHistoricalIgtfSource($record, $nativeReversal, $history['postings'], $from, $to);
                    }
                    if ($bookEffects) {
                        $record['posted_igtf_history'] = $bookEffects;
                        $changes = array_filter(array_intersect_key($history['change'], $bookEffects));
                        if ($changes) { $record['posted_change_history'] = $changes; }
                    }
                    $record['issues'] = array_values(array_unique($record['issues']));
                }
            }
            $records[] = $record;
        }
        return $records;
    }

    private function addHistoricalIgtfSource(array &$record, array $native, array $postings, string $from, string $to): void
    {
        $reversedAtCut = $native['date'] <= $to;
        $bookReversedAtCut = isset($postings['reversal']) && $postings['reversal']['accounting_date'] <= $to;
        $bookActiveAtCut = $postings['original']['accounting_date'] <= $to;
        $record['native_igtf_reversal'] = $native;
        $record['issues'] = !$bookActiveAtCut || $reversedAtCut !== $bookReversedAtCut
            ? ['igtf_receipt_accounting_pending'] : [];
        $datePairs = [];
        if ($bookActiveAtCut) { $datePairs[] = [$native['payment_date'], $postings['original']['accounting_date']]; }
        if ($bookReversedAtCut) { $datePairs[] = [$native['date'], $postings['reversal']['accounting_date']]; }
        foreach ($datePairs as [$sourceDate, $bookDate]) {
            if ($sourceDate !== $bookDate &&
                ($this->inside($sourceDate, $from, $to) || $this->inside($bookDate, $from, $to))) {
                $record['issues'][] = 'igtf_receipt_dates_differ';
                break;
            }
        }
        $amount = D::of($native['received_tax']);
        $events = [['active', $native['payment_date'], $amount]];
        if ($reversedAtCut) { $events[] = ['reversal', $native['date'], $amount->negated()]; }
        foreach ($events as [$state, $date, $signedAmount]) {
            $metric = $this->metric('igtf_receipts', 'payment_date', $date, $native['currency'], 'sales',
                'IGTF', $state, 'source', ['igtf' => D::fraction($signedAmount)], $from, $to);
            if ($metric) { $record['metrics'][] = $metric; }
        }
    }

    private function bookPayments(string $from, string $to): array
    {
        $directionPath = 'metadata->financial_effect->input->direction';
        $postedReversals = JournalEntry::whereNotNull('reversal_of')->whereNotNull('posted_at')
            ->whereBetween('accounting_date', [$from, $to])->select('reversal_of');
        $entries = $this->bounded(JournalEntry::whereIn('id', Settlement::select('journal_entry_id'))
            ->where(fn($range) => $range->whereBetween('accounting_date', [$from, $to])->orWhereIn('id', $postedReversals))
            ->where(fn($row) => $row->whereNull($directionPath)->orWhere($directionPath, '!=', 'compensation')))
            ->keyBy('id');
        $settlements = $this->bounded(Settlement::whereIn('journal_entry_id', $entries->keys()));
        $reversals = $this->bounded(JournalEntry::whereIn('reversal_of', $entries->keys())->whereNotNull('posted_at'))->keyBy('reversal_of');
        $allocations = $this->bounded(SettlementAllocation::whereIn('journal_entry_id', $entries->keys()))->groupBy('journal_entry_id');
        $items = $this->bounded(OpenItem::whereIn('id', $allocations->flatten(1)->pluck('open_item_id')))->keyBy('id');
        $records = [];
        foreach ($settlements as $settlement) {
            $entry = $entries->get($settlement->journal_entry_id);
            $input = $entry->metadata['financial_effect']['input'] ?? [];
            $direction = $input['direction'] ?? null;
            $refund = in_array($direction, Settlement::REFUNDS, true);
            $kind = match ($direction) {
                'receipt', 'refund_receivable' => 'sales',
                'payment', 'refund_payable' => 'purchases',
                default => 'unknown',
            };
            $type = $settlement->native_refund_id ? 'receipt_refund' : ($kind === 'unknown' ? 'unknown' : $direction);
            $day = $entry->accounting_date->format('Y-m-d');
            $observedReverse = $reversals->get($entry->id);
            $reversalDate = $observedReverse?->accounting_date->toDateString();
            $reverse = $reversalDate !== null && $reversalDate <= $to ? $observedReverse : null;
            $state = !$entry->posted_at ? 'draft' : ($reverse ? 'reversed' : 'active');
            $metrics = [];
            $applications = [];
            foreach ($allocations->get($entry->id, collect()) as $allocation) {
                $item = $items->get($allocation->open_item_id);
                $applications[] = [...$allocation->only(['id', 'open_item_id', 'original_amount', 'book_amount', 'settlement_amount', 'exchange_difference', 'reversal_entry_id']), 'source_document_id' => $item?->source_document_id, 'currency' => $item?->currency, 'reference' => $item?->reference];
                if (!$reverse) { $applications[array_key_last($applications)]['reversal_entry_id'] = null; }
                if (!$refund) {
                    $metric = $this->metric('payment_applications', 'payment_date', $day, $item?->currency, $kind, $type, $state,
                        'accounting', ['applied' => $state === 'active' ? $this->fraction($allocation->original_amount) : D::fraction(0)], $from, $to);
                    if ($metric) { $metrics[] = $metric; }
                }
            }
            $amount = $this->fraction($input['amount'] ?? null);
            if ($settlement->native_refund_id && $entry->posted_at) {
                $metric = $this->metric('physical_cash', 'accounting_date', $day, $input['currency'] ?? null, $kind, $type,
                    'active', 'accounting', ['cash' => $amount], $from, $to);
                if ($metric) { $metrics[] = $metric; }
                if ($reverse) {
                    $offset = $amount === null ? null : D::fraction(D::of($amount)->negated());
                    $metric = $this->metric('physical_cash', 'accounting_date', $reverse->accounting_date->toDateString(),
                        $input['currency'] ?? null, $kind, $type, 'reversal', 'accounting', ['cash' => $offset], $from, $to);
                    if ($metric) { $metrics[] = $metric; }
                }
            } elseif (!$settlement->native_refund_id) {
                $metric = $this->metric('physical_cash', 'payment_date', $day, $input['currency'] ?? null, $kind, $type, $state,
                    'accounting', ['cash' => $state === 'active' ? $amount : D::fraction(0)], $from, $to);
                if ($metric) { $metrics[] = $metric; }
            }
            $issues = $refund ? [] : ['accounting_payment_source_link_missing'];
            if ($kind === 'unknown') { $issues[] = 'accounting_payment_direction_unverifiable'; }
            $current = ['settlement_id' => $settlement->id, 'journal_entry_id' => $entry->id, 'reference' => $input['reference'] ?? null,
                'direction' => $direction, 'state' => $state, 'currency' => $input['currency'] ?? null, 'amount' => $amount,
                'reversal_id' => $reverse?->id, 'reversal_date' => $reverse?->accounting_date->toDateString(), 'allocations' => $applications];
            if (!$refund && $observedReverse && !$reverse) {
                $current['reversal_after_cut'] = ['id' => $observedReverse->id, 'accounting_date' => $reversalDate];
            }
            if ($refund) {
                $current['cash_flow'] = $direction === 'refund_receivable' ? 'outflow' : 'inflow';
            }
            if ($settlement->native_refund_id) {
                $current['native_refund_id'] = (string) $settlement->native_refund_id;
            }
            $records[] = ['identity' => 'accounting:settlement:' . $settlement->id, 'kind' => $refund ? 'accounting_refund' : 'accounting_payment',
                'source_kind' => $kind, 'document' => ['source_document_id' => null, 'number' => $entry->reference],
                'current' => $current, 'issues' => $issues, 'metrics' => $metrics];
        }
        return $records;
    }
}
