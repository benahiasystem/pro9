<?php

namespace Modules\Accounting\Services;

use App\Database\IntegerTransport;
use App\Support\Exact\Decimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution, NativeSalesChange, SaleNoteConversion, SourceOrigin};
use Modules\Accounting\Support\{TenantDB as DB, NativeSourceObservation, ReconciliationHash};
use Modules\Accounting\Models\{SourceDocument, SourceVersion, ThirdParty, Incident, JournalEntry};
final class SabSourceReader
{
    private const TABLES = ['sales' => 'documents', 'purchases' => 'purchases', 'sale_notes' => 'sale_notes'];
    private function company(bool $lock = false): ?object
    {
        $book = app(CompanyContext::class)->company();
        $id = $book->settings['source_company_id'] ?? null;
        if (!$id) {
            return null;
        }
        $source = DB::table('companies')->where('id', $id)->when($lock, fn($query) => $query->lockForUpdate())->first(['id', 'name', 'number']);
        $normalize = fn($s) => preg_replace('/[^A-Z0-9]/', '', strtoupper($s));
        return $source && $normalize($source->number) === $normalize($book->tax_id) ? $source : null;
    }
    private function requireLink(bool $lock = false): object
    {
        return $this->company($lock) ?? throw new ApiProblem('SAB_BOOK_NOT_LINKED', 'Este libro no está vinculado a la empresa de SAB del dominio actual.', 409);
    }

    /** Same bounded RIF normalization as the native evidence policy. */
    public function attributedSalesQuery(): \Illuminate\Database\Query\Builder
    {
        $query = DB::table('documents');
        $tax = NativeDocumentAttribution::canonicalTaxId(app(CompanyContext::class)->company()->tax_id);
        if ($tax === null) { return $query->whereRaw('1 = 0'); }
        $raw = "(issuer::jsonb ->> 'number')";
        $normalized = "translate($raw, '-. ' || chr(9) || chr(10) || chr(11) || chr(12) || chr(13), '')";
        return $query->whereRaw("jsonb_typeof(issuer::jsonb -> 'number') = 'string' AND char_length($raw) <= 128
            AND ($normalized COLLATE \"C\") ~ '^[VEJPGvejpg][0-9]{9}$' AND upper($normalized COLLATE \"C\") = ?", [$tax]);
    }

    public function reconciliationLink(): array
    {
        $source = $this->requireLink();
        return ['id' => (string) $source->id, 'name' => $source->name, 'tax_id' => $source->number];
    }
    /** Internal projection of a row already selected by a consistent reader. */
    public function reconciliationSnapshot(string $kind, object $row): array
    {
        if (!isset(self::TABLES[$kind])) { throw new ApiProblem('SOURCE_KIND_NOT_SUPPORTED', 'El tipo de origen no está disponible.', 404); }
        return $this->normalize($kind, $row);
    }
    public function status(): array
    {
        return DB::readSnapshot(fn() => $this->linkedStatus());
    }

    private function linkedStatus(): array
    {
        $source = $this->company();
        $pending = SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->where(fn($q) => $q->whereIn('status', ['received', 'changed'])->orWhereIn('id', Incident::where('kind', 'source_changed')->where('resource_type', 'source_document')->where('status', 'open')->select('resource_id')))->count();
        return ['linked' => (bool) $source, 'source' => $source ? ['name' => $source->name, 'tax_id' => $source->number] : null, 'available' => $source ? ['sales' => $this->attributedSalesQuery()->count(), 'purchases' => count($this->visiblePurchases($this->query('purchases')))] : null, 'available_scope' => ['sales' => 'historical_issuer_match', 'purchases' => 'current_reviewed_claim'], 'received' => SourceDocument::whereIn('origin', [SourceOrigin::LEGACY, SourceOrigin::CURRENT])->count(), 'pending' => $pending];
    }

    /** The SQL predicate bounds discovery; current authority is checked separately. */
    public function ownPurchaseCandidates(Builder $query, string $purchaseColumn): Builder
    {
        if (!in_array($purchaseColumn, ['purchases.id', 'purchase_payments.purchase_id'], true)) {
            throw new \InvalidArgumentException('La consulta requiere una identidad de compra nativa.');
        }
        $context = app(CompanyContext::class);
        return $query->whereExists(function ($scope) use ($context, $purchaseColumn) {
            $scope->selectRaw('1')->from('accounting_purchase_claim_heads as h')
                ->join('accounting_purchase_claim_events as e', function ($join) {
                    $join->on('e.id', '=', 'h.active_event_id')->on('e.head_id', '=', 'h.id');
                })
                ->whereRaw("h.source_identity = CONCAT('purchases:', $purchaseColumn)")
                ->where('e.organization_id', $context->organizationId())
                ->where('e.company_id', $context->id())
                ->where('e.action', 'accredit');
        });
    }

    public function visiblePurchase(int $id): ?array
    {
        return DB::readSnapshot(function () use ($id) {
            $candidate = $this->ownPurchaseCandidates($this->query('purchases')->where('purchases.id', $id), 'purchases.id')->exists();
            if (!$candidate) { return null; }
            try {
                return $this->snapshot('purchases', $id);
            } catch (ApiProblem $problem) {
                if (in_array($problem->errorCode, ['PURCHASE_ATTRIBUTION_REQUIRED', 'SAB_BOOK_NOT_LINKED'], true)) { return null; }
                throw $problem;
            }
        });
    }

    private function visiblePurchases(Builder $query): array
    {
        $ids = $this->ownPurchaseCandidates($query, 'purchases.id')
            ->orderByDesc('date_of_issue')->orderByDesc('id')->limit(ReconciliationDataset::MAX_RECORDS + 1)->pluck('id');
        if ($ids->count() > ReconciliationDataset::MAX_RECORDS) {
            throw new ApiProblem('PURCHASE_READ_SCOPE', 'La consulta supera 5.000 revisiones de compras. Selecciona un intervalo menor para consultar el listado completo.', 413);
        }
        $rows = [];
        foreach ($ids as $id) {
            if ($row = $this->visiblePurchase((int) $id)) { $rows[] = $row; }
        }
        return $rows;
    }
    private function query(string $kind): \Illuminate\Database\Query\Builder
    {
        $table = self::TABLES[$kind] ?? throw new ApiProblem('SOURCE_KIND_NOT_SUPPORTED', 'El tipo de documento de SAB no está disponible.', 404);
        $query = DB::table($table);
        if ($kind === 'sale_notes') {
            if (!DB::getSchemaBuilder()->hasColumn($table, 'issuer_rif')) {
                return $query->whereRaw('1 = 0');
            }
            $tax = NativeDocumentAttribution::canonicalTaxId(app(CompanyContext::class)->company()->tax_id);
            if ($tax === null) { return $query->whereRaw('1 = 0'); }
            return $query->whereRaw(
                <<<'SQL'
                char_length(issuer_rif) <= 128 AND upper(translate(issuer_rif, '-. ' || chr(9) || chr(10) || chr(11) || chr(12) || chr(13), '') COLLATE "C") = ?
                SQL,
                [$tax]
            )->whereIn('document_type_id', ['80', 'nv']);
        }
        if ($kind === 'purchases') {
            $query->whereNull('deleted_at');
        }
        return $query;
    }
    public function listing(string $kind, array $filters): array
    {
        $this->requireLink();
        $query = $kind === 'sales' ? $this->attributedSalesQuery() : $this->query($kind);
        if (!empty($filters['from'])) {
            $query->where('date_of_issue', '>=', $filters['from']);
        }
        if (!empty($filters['to'])) {
            $query->where('date_of_issue', '<=', $filters['to']);
        }
        if ($kind === 'purchases') {
            return DB::readSnapshot(function () use ($query, $filters) {
                $rows = $this->visiblePurchases($query);
                $number = $filters['page'] ?? 1;
                return (new LengthAwarePaginator(array_slice($rows, ($number - 1) * 25, 25), count($rows), 25, $number, [
                    'path' => LengthAwarePaginator::resolveCurrentPath(),
                ]))->toArray();
            });
        }
        $page = $query->orderByDesc('date_of_issue')->orderByDesc('id')->paginate(25, ['*'], 'page', $filters['page'] ?? 1);
        $page->setCollection($page->getCollection()->map(fn($row) => $this->normalize($kind, $row)));
        return $page->toArray();
    }
    public function snapshot(string $kind, int $id, bool $lock = false): array
    {
        if ($kind === 'purchases') {
            return DB::readSnapshot(function () use ($id, $lock) {
                $claim = app(PurchaseClaimDecisionService::class)->requireCurrent($id, $lock);
                $row = $this->query('purchases')->where('id', $id)->when($lock, fn($query) => $query->lockForUpdate())->first();
                if (!$row) { throw new ApiProblem('PURCHASE_ATTRIBUTION_REQUIRED', 'La compra no está disponible con una acreditación vigente para este libro.', 409); }
                return $this->withPurchaseReview($this->normalize('purchases', $row), $claim);
            });
        }
        $this->requireLink();
        $query = $this->query($kind)->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        if (!$row) {
            throw new ApiProblem('SOURCE_NOT_FOUND', 'El documento no está disponible en SAB.', 404);
        }
        return $this->normalize($kind, $row);
    }
    public function assertCurrent(SourceDocument $document): void
    {
        if (!SourceOrigin::isNative($document->origin)) {
            return;
        }
        app(SourceHistoryService::class)->requireCurrent($document);
        $kind = $document->metadata['source_kind'] ?? '';
        $id = $document->metadata['source_record_id'] ?? 0;
        $snapshot = $this->snapshot($kind, (int) $id, true);
        $this->assertSalesObservationCurrent($document, $snapshot);
        $this->assertPurchaseObservationCurrent($document, $snapshot);
        if ($kind === 'sale_notes') {
            $this->assertSaleNoteWithoutInvoice($snapshot);
        }
        if (!hash_equals(app(SourceIncidentService::class)->effectiveHash($document), $snapshot['hash'])) {
            throw new ApiProblem('SAB_SOURCE_CHANGED', 'El documento cambió en SAB. Recibe su versión actual y resuelve las observaciones antes de continuar.', 409);
        }
        if (in_array($snapshot['state'], \App\Models\Tenant\ModelTenant::VOIDED_REJECTED_IDS, true)) {
            throw new ApiProblem('SAB_SOURCE_NOT_ACTIVE', 'El documento está rechazado o anulado en SAB. Conserva su historial y revisa la corrección correspondiente.');
        }
        if (!in_array($snapshot['state'], \App\Models\Tenant\ModelTenant::STATE_TYPES_ACCEPTED, true)) {
            throw new ApiProblem('SAB_SOURCE_STATE_UNSUPPORTED', 'El estado del documento de SAB requiere revisión antes de preparar el efecto contable.');
        }
        if ($kind === 'sales') {
            $row = DB::table('documents')->where('id', $id)->lockForUpdate()->first();
            if (($row->fiscal_emission_mode ?? '') === 'digital') {
                $emission = DB::table('document_emissions')->where('document_id', $id)->lockForUpdate()->first();
                if (!$emission || $emission->status !== 'confirmed') {
                    throw new ApiProblem('SAB_SOURCE_NOT_FINAL', 'La emisión digital en SAB todavía no está confirmada. Conserva el documento recibido pendiente de validación.');
                }
            }
        }
    }
    /** The native note is locked by assertCurrent before reading conversion links. */
    private function assertSaleNoteWithoutInvoice(array $snapshot): void
    {
        $hasRelated = DB::getSchemaBuilder()->hasColumn('documents', 'sale_notes_relateds');
        $converted = ($snapshot['native_invoice_reference'] ?? null) !== null
            || DB::table('documents')->where('document_type_id', '01')
                ->whereExists(fn($notes) => $notes->selectRaw('1')->from('sale_notes')
                    ->where('sale_notes.id', $snapshot['id'])
                    ->where(fn($link) => SaleNoteConversion::link($link, $hasRelated)))->exists();
        if ($converted) {
            throw new ApiProblem('SAB_SALE_NOTE_HAS_INVOICE', 'La nota de venta está vinculada a una factura. Revisa la conversión antes de preparar un asiento propio.', 409);
        }
        if ($hasRelated) {
            SaleNoteConversion::rejectUnverifiableHistory($this->attributedSalesQuery()
                ->where('document_type_id', '01')->where('date_of_issue', '>=', $snapshot['issue_date']));
        }
    }

    /** The book and invoice are already locked by the posting flow. */
    public function assertNoPostedSaleNote(SourceDocument $invoice, string $accountingDate): void
    {
        if ($invoice->kind !== 'sale_invoice' || !SourceOrigin::isNative($invoice->origin)
            || ($invoice->metadata['source_kind'] ?? null) !== 'sales') {
            return;
        }

        $native = DB::table('documents')->where('id', $invoice->metadata['source_record_id'])->lockForUpdate()->first();
        $noteIds = isset($native->sale_note_id) ? [(int) $native->sale_note_id] : [];
        if (isset($native->sale_notes_relateds)) {
            $related = json_decode($native->sale_notes_relateds, true, 512, JSON_THROW_ON_ERROR) ?? [];
            if (!is_array($related) || !array_is_list($related)) {
                throw new ApiProblem('SAB_SALE_NOTE_LINK_UNVERIFIED', 'Revisa la relación de notas de venta de esta factura en SAB.', 409);
            }
            foreach ($related as $reference) {
                $id = IntegerTransport::positiveKey(is_array($reference) ? ($reference['id'] ?? null) : $reference);
                if ($id === null) {
                    throw new ApiProblem('SAB_SALE_NOTE_LINK_UNVERIFIED', 'Revisa la relación de notas de venta de esta factura en SAB.', 409);
                }
                $noteIds[] = $id;
            }
        }
        $schema = DB::getSchemaBuilder();
        if ($schema->hasColumn('sale_notes', 'document_id')) {
            $noteIds = array_merge($noteIds, DB::table('sale_notes')->where('document_id', $native->id)
                ->orderBy('id')->pluck('id')->all());
        }
        if (!$noteIds) { return; }

        $notes = SourceDocument::whereIn('origin', [SourceOrigin::CURRENT, SourceOrigin::LEGACY])
            ->where('source_instance_id', $invoice->source_instance_id)->where('source_company_id', $invoice->source_company_id)
            ->where('kind', 'sale_note')->whereIn('source_id', array_map(fn($id) => 'sale_notes:' . $id, array_unique($noteIds)))
            ->select('id');
        if (JournalEntry::whereIn('source_document_id', $notes)->whereNotNull('posted_at')->whereNull('reversal_of')
            ->whereDoesntHave('reversal', fn($entry) => $entry->whereNotNull('posted_at')->where('accounting_date', '<=', $accountingDate))->exists()) {
            throw new ApiProblem('SAB_CONVERTED_SALE_NOTE_POSTED', 'Una nota de venta vinculada ya tiene un asiento vigente. Resuelve su reverso antes de contabilizar la factura.', 409);
        }
    }

    private function normalize(string $kind, object $row): array
    {
        $party = json_decode(($kind !== 'purchases' ? $row->customer : $row->supplier) ?? '{}', true, 512, JSON_THROW_ON_ERROR);
        $fields = ['total', 'total_value', 'total_igv', 'total_taxes', 'exchange_rate_sale'];
        $amounts = [];
        $exact = [];
        foreach ($fields as $field) {
            $value = Decimal::readRequired($row, $field);
            $amounts[$field] = Decimal::represent($value, 12, true);
            $exact[$field] = Decimal::fraction($value);
        }
        $type = (string) $row->document_type_id;
        $prefix = $kind !== 'purchases' ? 'sale' : 'purchase';
        $snapshot = ['source_id' => self::TABLES[$kind] . ':' . $row->id, 'id' => $row->id, 'source_kind' => $kind, 'kind' => $prefix . match ($type) {
            '01' => '_invoice',
            '07' => '_credit_note',
            '08' => '_debit_note',
            '80', 'nv' => $kind === 'sale_notes' ? '_note' : '_unsupported',
            default => '_unsupported',
        }, 'number' => trim(($row->series ?? '') . '-' . $row->number, '-'), 'document_type' => $type, 'control_number' => $row->control_number ?? null, 'issue_date' => (string) $row->date_of_issue, 'state' => (string) $row->state_type_id, 'currency' => (string) $row->currency_type_id, 'party' => ['name' => $party['name'] ?? '', 'tax_id' => $party['number'] ?? ''], 'amounts' => $amounts, 'exact' => $exact, 'exchange_source' => $row->exchange_rate_source ?? null, 'exchange_date' => $row->exchange_rate_date ?? null, 'source_updated_at' => $row->updated_at ?? null];
        if ($kind === 'sale_notes') {
            $snapshot['native_invoice_reference'] = isset($row->document_id) ? (string) $row->document_id : null;
        }
        $snapshot['hash'] = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if (in_array($kind, ['sales', 'sale_notes'], true) && ($generation = NativeSalesChange::generation($row->external_id ?? null)) !== null) {
            $snapshot['source_generation_hash'] = $generation;
        }
        return NativeSourceObservation::seal($snapshot, NativeDocumentAttribution::observe($kind, $row, app(CompanyContext::class)->company()->tax_id));
    }

    public function assertSalesAttribution(array $snapshot): void
    {
        if (!in_array($snapshot['source_kind'] ?? '', ['sales', 'sale_notes'], true)) { return; }
        if (!NativeSourceObservation::verified($snapshot) || !NativeDocumentAttribution::matched($snapshot['source_attribution'] ?? null)) {
            throw new ApiProblem('SOURCE_ATTRIBUTION_UNVERIFIED', 'El emisor histórico no acredita que la venta pertenezca a este libro. Revisa el RIF de origen y conserva los antecedentes.', 409);
        }
    }

    /** Keep an own book's incident without disclosing a different issuer's data. */
    public function redactUnattributedSale(array $snapshot): array
    {
        if (!in_array($snapshot['source_kind'] ?? '', ['sales', 'sale_notes'], true) || ($snapshot['availability'] ?? '') === 'missing' || NativeDocumentAttribution::matched($snapshot['source_attribution'] ?? null)) { return $snapshot; }
        $state = $snapshot['source_attribution']['assessment']['state'] ?? 'unverifiable';
        $redacted = ['availability' => 'attribution_unverifiable', 'source_id' => $snapshot['source_id'], 'source_kind' => 'sales', 'id' => $snapshot['id'],
            'attribution_evidence' => ['format' => 'accounting.redacted-source-attribution.v1', 'state' => $state === 'native_mismatch' ? 'native_mismatch' : 'unverifiable', 'observation_hash' => NativeSourceObservation::identity($snapshot), 'financial_details_redacted' => true]];
        $redacted['hash'] = hash('sha256', json_encode($redacted, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        return $redacted;
    }

    /** Fresh actions check the actual observation, not just its commercial hash. */
    public function assertSalesObservationCurrent(SourceDocument $document, array $snapshot): void
    {
        if (!in_array($snapshot['source_kind'] ?? '', ['sales', 'sale_notes'], true)) { return; }
        $this->assertSalesAttribution($snapshot);
        $effective = app(SourceIncidentService::class)->effectiveObservation($document);
        if (!is_array($effective->snapshot) || !NativeSourceObservation::verified($effective->snapshot) || !hash_equals(ReconciliationHash::content($effective->snapshot['source_attribution'] ?? null), ReconciliationHash::content($snapshot['source_attribution'] ?? null))) {
            throw new ApiProblem('SOURCE_ATTRIBUTION_OBSERVATION_REQUIRED', 'Recibe y revisa una observación que conserve el emisor histórico. Los antecedentes anteriores no se acreditan con la empresa actual.', 409);
        }
        $generation = $effective->snapshot['source_generation_hash'] ?? null;
        if ($generation !== null && ($snapshot['source_generation_hash'] ?? null) !== $generation) {
            throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'El identificador de la venta de SAB ya no corresponde al origen recibido.', 409);
        }
        $latest = SourceVersion::where('source_document_id', $document->id)->orderByDesc('revision')->first();
        if ($latest && $latest->revision > $effective->revision) { throw new ApiProblem('SOURCE_RECONCILIATION_REQUIRED', 'Una observación posterior sigue pendiente de revisión. Volver al mismo importe no acredita su tratamiento.', 409); }
    }

    /** The ordinary journal conserves a reference, without the private case or support. */
    private function withPurchaseReview(array $snapshot, array $claim): array
    {
        if (($snapshot['source_kind'] ?? null) !== 'purchases' || ($snapshot['source_id'] ?? null) !== $claim['native_identity'] ||
            ($snapshot['source_attribution']['assessment']['book_tax_id'] ?? null) !== $claim['book_tax_id']) {
            throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'La acreditación no corresponde a la compra observada.', 409);
        }
        $snapshot['purchase_review'] = [
            'format' => 'accounting.purchase-review-reference.v1',
            'kind' => 'reviewed_claim',
            'native_buyer_recorded' => false,
            'event_id' => $claim['event_id'],
            'event_hash' => $claim['event_hash'],
            'observation_hash' => $claim['observation_hash'],
        ];
        unset($snapshot['observation']);
        return NativeSourceObservation::seal($snapshot, $snapshot['source_attribution']);
    }

    public function assertPurchaseObservationCurrent(SourceDocument $document, array $snapshot): void
    {
        if (($snapshot['source_kind'] ?? '') !== 'purchases') { return; }
        $context = app(CompanyContext::class);
        if ($document->source_id !== $snapshot['source_id'] || $document->source_instance_id !== SourceOrigin::INSTANCE ||
            (string) $document->source_company_id !== (string) ($context->company()->settings['source_company_id'] ?? '')) {
            throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'La compra registrada no corresponde al vínculo vigente de SAB.', 409);
        }
        $effective = app(SourceIncidentService::class)->effectiveObservation($document);
        if (!is_array($effective->snapshot) || !NativeSourceObservation::verified($effective->snapshot) ||
            !hash_equals(ReconciliationHash::content($effective->snapshot['purchase_review'] ?? null), ReconciliationHash::content($snapshot['purchase_review']))) {
            throw new ApiProblem('PURCHASE_ATTRIBUTION_OBSERVATION_REQUIRED', 'Recibe la observación de la acreditación vigente antes de continuar. Las observaciones anteriores conservan su evidencia original.', 409);
        }
        if (SourceVersion::where('source_document_id', $document->id)->where('revision', '>', $effective->revision)->exists()) {
            throw new ApiProblem('SOURCE_RECONCILIATION_REQUIRED', 'Una observación posterior sigue pendiente de revisión.', 409);
        }
    }

    public function receive(string $kind, int $id, int $user): array
    {
        return DB::transaction(function () use ($kind, $id, $user) {
            $context = app(CompanyContext::class);
            $book = DB::table('accounting_companies')->where('organization_id', $context->organizationId())
                ->where('id', $context->id())->where('active', true)->lockForUpdate()->first();
            if (!$book) {
                throw new ApiProblem('COMPANY_NOT_FOUND', 'La empresa no está disponible.', 404);
            }
            $context->company()->setRawAttributes((array) $book, true);
            $actor = \App\Models\Tenant\User::without('establishment')->whereKey($user)->where('active', true)->where('locked', false)->first();
            if (!$actor) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede recibir documentos de SAB.', 403); }
            app(\Modules\Accounting\Domain\Permissions::class)->require($actor, 'integration');
            $table = self::TABLES[$kind] ?? throw new ApiProblem('SOURCE_KIND_NOT_SUPPORTED', 'El tipo de documento de SAB no está disponible.', 404);
            if ($kind === 'purchases') { app(PurchaseClaimMutex::class)->native([$id]); }
            $source = $this->requireLink($kind === 'purchases');
            $doc = SourceDocument::where('source_instance_id', SourceOrigin::INSTANCE)->where('source_company_id', (string) $source->id)->where('source_id', $table . ':' . $id)->lockForUpdate()->first();
            try { $snapshot = $this->snapshot($kind, $id, true); }
            catch (ApiProblem $problem) {
                if ($kind === 'purchases' || !$doc || $problem->errorCode !== 'SOURCE_NOT_FOUND') { throw $problem; }
                // Absence is an observation, never an inferred fiscal annulment.
                $snapshot = ['availability' => 'missing', 'source_id' => $table . ':' . $id, 'source_kind' => $kind, 'id' => $id];
                $snapshot['hash'] = hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            }
            if ($doc) { $snapshot = $this->redactUnattributedSale($snapshot); }
            $issues = $this->projectionIssues($snapshot);
            if ($kind === 'sale_notes' && ($snapshot['availability'] ?? null) !== 'missing') {
                $generation = $snapshot['source_generation_hash'] ?? null;
                $received = $doc ? SourceVersion::where('source_document_id', $doc->id)
                    ->where('revision', $doc->source_revision)->first() : null;
                if ($generation === null || ($doc && ($received?->snapshot['source_generation_hash'] ?? null) !== $generation)) {
                    throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'La identidad de origen de la nota de venta requiere revisión.', 409);
                }
            }
            $latest = $doc ? SourceVersion::where('source_document_id', $doc->id)->orderByDesc('revision')->first() : null;
            if ($doc && ($latest?->hash ?? $doc->metadata['source_hash'] ?? null) === $snapshot['hash'] && is_array($latest?->snapshot) && NativeSourceObservation::same($latest->snapshot, $snapshot)) {
                $incident = Incident::where('resource_type', 'source_document')->where('resource_id', $doc->id)->where('kind', 'source_changed')->where('status', 'open')->orderByRaw("CAST(details ->> 'revision' AS bigint) DESC NULLS LAST")->orderByDesc('created_at')->orderByDesc('id')->first();
                return ['data' => $doc, 'unchanged' => true, 'requires_reconciliation' => (bool) $incident, 'observed_revision' => $latest?->revision ?? $doc->source_revision, 'incident_id' => $incident?->id];
            }
            $revision = $doc ? max((int) ($latest?->revision ?? 0), (int) $doc->source_revision) + 1 : 1;
            if ($doc && ($issues || JournalEntry::where('source_document_id', $doc->id)->whereNotNull('posted_at')->exists() || \Modules\Accounting\Models\OpenItem::where('source_document_id', $doc->id)->where('status', '!=', 'reversed')->where('is_opening', true)->exists())) {
                $version = app(SourceHistoryService::class)->append($doc, $snapshot, $snapshot['hash'], $user, $revision, 'pending_reconciliation');
                $this->invalidatePending($doc, $user, $version->id);
                $incident = Incident::create(['kind' => 'source_changed', 'resource_type' => 'source_document', 'resource_id' => $doc->id,
                    'title' => 'El origen de SAB requiere revisión', 'details' => ['revision' => $revision, 'source_version_id' => $version->id, 'applied_revision' => $doc->source_revision, 'projection_issues' => $issues,
                        'observed_hash' => $snapshot['hash'], 'applied_hash' => $doc->metadata['source_hash'] ?? null, 'has_posted_entry' => JournalEntry::where('source_document_id', $doc->id)->whereNotNull('posted_at')->exists(),
                        'has_opening_item' => \Modules\Accounting\Models\OpenItem::where('source_document_id', $doc->id)->where('is_opening', true)->where('status', '!=', 'reversed')->exists(), 'financial_projection_preserved' => true]]);
                app(AuditService::class)->record($user, 'pro9.source_change_observed', 'source_document', $doc->id, ['source_version_id' => $version->id, 'revision' => $revision, 'applied_revision' => $doc->source_revision, 'hash' => $snapshot['hash'], 'incident_id' => $incident->id, 'financial_projection_preserved' => true]);
                return ['data' => $doc, 'unchanged' => false, 'requires_reconciliation' => true, 'observed_revision' => $revision, 'incident_id' => $incident->id];
            }
            if ($issues) { throw new ApiProblem('SOURCE_PROJECTION_UNSUPPORTED', implode(' ', $issues)); }
            $tax = (string) $snapshot['party']['tax_id'];
            $naturalKey = app(DocumentService::class)->identity($snapshot['kind'], $snapshot['number'], $tax, $snapshot['control_number'], $snapshot['issue_date']);
            app(DocumentService::class)->ensureIdentity($naturalKey, $doc?->id);
            $party = ThirdParty::firstOrCreate(['tax_id' => $tax], ['name' => $snapshot['party']['name'], 'kind' => $kind !== 'purchases' ? 'customer' : 'supplier']);
            $changed = (bool) $doc;
            $values = ['origin' => $doc?->origin ?? SourceOrigin::CURRENT, 'source_instance_id' => SourceOrigin::INSTANCE, 'source_company_id' => (string) $source->id, 'source_id' => $snapshot['source_id'], 'kind' => $snapshot['kind'], 'number' => $snapshot['number'], 'fiscal_control' => $snapshot['control_number'], 'issue_date' => $snapshot['issue_date'], 'fiscal_date' => $snapshot['issue_date'], 'third_party_id' => $party->id, 'currency' => $snapshot['currency'], 'exchange_rate' => $snapshot['currency'] === 'VES' ? '1' : $snapshot['amounts']['exchange_rate_sale'], 'exchange_source' => $snapshot['exchange_source'] ?? 'SAB · pendiente de verificar', 'exchange_date' => $snapshot['exchange_date'] ?? $snapshot['issue_date'], 'amounts' => ['total' => $snapshot['amounts']['total'], 'base' => $snapshot['amounts']['total_value'], 'vat' => $snapshot['amounts']['total_igv'], 'taxes' => $snapshot['amounts']['total_taxes']], 'fiscal_amounts' => [], 'status' => $changed ? 'changed' : 'received', 'source_revision' => $revision, 'metadata' => ['source_hash' => $snapshot['hash'], 'source_kind' => $kind, 'source_record_id' => $id, 'source_state' => $snapshot['state'], 'exact' => $snapshot['exact']], 'issues' => [$kind === 'sale_notes'
                ? 'Nota de venta recibida. Selecciona su clasificación contable al preparar el asiento.'
                : 'Requiere validación contable y fiscal antes de preparar el asiento.']];
            if ($doc) {
                $values['validated_by'] = null;
                $values['validated_at'] = null;
                $values['validated_version'] = null;
                $doc->fill($values);
                $doc->version++;
                $doc->save();
            } else {
                $values['created_by'] = $user;
                $doc = SourceDocument::create($values);
            }
            $doc->natural_key = $naturalKey;
            $doc->save();
            $sourceVersion = app(SourceHistoryService::class)->append($doc, $snapshot, $snapshot['hash'], $user, $revision);
            $incident = null;
            if ($changed) {
                \Modules\Accounting\Models\FiscalRecord::where('source_document_id', $doc->id)->where('status', 'validated')->update(['status' => 'source_changed']);
                $this->invalidatePending($doc, $user);
                $incident = Incident::create(['kind' => 'source_changed', 'resource_type' => 'source_document', 'resource_id' => $doc->id, 'title' => 'El documento de SAB cambió', 'details' => ['revision' => $revision, 'source_version_id' => $sourceVersion->id, 'has_posted_entry' => JournalEntry::where('source_document_id', $doc->id)->whereNotNull('posted_at')->exists(), 'has_opening_item' => \Modules\Accounting\Models\OpenItem::where('source_document_id', $doc->id)->where('is_opening', true)->where('status', '!=', 'reversed')->exists()]]);
            }
            app(AuditService::class)->record($user, $changed ? 'pro9.source_changed' : 'pro9.received', 'source_document', $doc->id, ['source_id' => $snapshot['source_id'], 'revision' => $revision, 'hash' => $snapshot['hash']]);
            return ['data' => $doc, 'unchanged' => false, 'requires_reconciliation' => (bool) $incident, 'observed_revision' => $revision, 'incident_id' => $incident?->id];
        }, 5);
    }

    public function projectionIssues(array $snapshot): array
    {
        if (($snapshot['availability'] ?? '') === 'missing') { return ['El documento ya recibido no está disponible en SAB. Revisa su recuperación; no se infiere una anulación.']; }
        if (($snapshot['availability'] ?? '') === 'attribution_unverifiable') { return ['La venta observada no acredita pertenencia a este libro. Se preservó la incidencia sin copiar datos financieros de otro emisor.']; }
        $issues = [];
        if (in_array($snapshot['source_kind'] ?? '', ['sales', 'sale_notes'], true) && !NativeDocumentAttribution::matched($snapshot['source_attribution'] ?? null)) { $issues[] = 'El emisor histórico de la venta no acredita pertenencia al libro contable.'; }
        if (!in_array($snapshot['kind'] ?? '', ['sale_invoice', 'sale_credit_note', 'sale_debit_note', 'sale_note', 'purchase_invoice', 'purchase_credit_note', 'purchase_debit_note'], true)) { $issues[] = 'El tipo de documento necesita una equivalencia admitida.'; }
        if (!in_array($snapshot['currency'] ?? '', ['VES', 'USD', 'EUR'], true)) { $issues[] = 'La moneda del origen necesita revisión.'; }
        $party = is_array($snapshot['party'] ?? null) ? $snapshot['party'] : [];
        $tax = $party['tax_id'] ?? null;
        if (!is_string($tax) || $tax === '' || mb_strlen($tax) > 30) { $issues[] = 'Completa la identificación del tercero en SAB.'; }
        return $issues;
    }

    private function invalidatePending(SourceDocument $document, int $user, ?string $sourceVersion = null): void
    {
        foreach (JournalEntry::where('source_document_id', $document->id)->whereNull('posted_at')->where('status', '!=', 'withdrawn')->orderBy('id')->lockForUpdate()->get() as $entry) {
            $before = $entry->version;
            $entry->fill(['status' => 'observed', 'approved_by' => null, 'approved_at' => null, 'approved_version' => null, 'approval_reason' => null, 'version' => $before + 1]);
            $entry->save();
            app(AuditService::class)->record($user, 'entry.source_changed', 'journal_entry', $entry->id, ['before_version' => $before, 'version' => $entry->version, 'source_document_id' => $document->id, 'source_version_id' => $sourceVersion, 'approval_invalidated' => true]);
        }
    }

    /** Apply a received revision only after its former effects were reversed.
     * This does not validate, approve or post the replacement document.
     */
    public function applyObserved(SourceDocument $document, SourceVersion $observed, int $user): SourceDocument
    {
        $actor = \App\Models\Tenant\User::without('establishment')->whereKey($user)->where('active', true)->where('locked', false)->first();
        if (!$actor) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede aplicar una revisión de SAB.', 403); }
        foreach (['integration', 'review'] as $permission) { app(\Modules\Accounting\Domain\Permissions::class)->require($actor, $permission); }
        $source = $this->requireLink();
        if (!SourceOrigin::isNative($document->origin) || $observed->source_document_id !== $document->id || (string) $source->id !== (string) $document->source_company_id) { throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'La versión no corresponde al vínculo y documento actuales.', 409); }
        if ($document->source_revision === $observed->revision) { throw new ApiProblem('SOURCE_REVISION_ALREADY_APPLIED', 'Esta revisión de origen ya está recibida. Conserva su validación y confirma la revisión del documento.', 409); }
        if (app(SourceHistoryService::class)->integrity($observed)['state'] === 'failed') { throw new ApiProblem('SOURCE_HISTORY_INTEGRITY', 'El antecedente observado no conserva su integridad.', 409); }
        $kind = $document->metadata['source_kind'] ?? ''; $id = (int) ($document->metadata['source_record_id'] ?? 0); $snapshot = $this->snapshot($kind, $id, true);
        $this->assertSalesAttribution($snapshot);
        if ($kind === 'sale_notes') {
            $effective = app(SourceIncidentService::class)->effectiveObservation($document);
            if (!isset($snapshot['source_generation_hash']) || ($effective->snapshot['source_generation_hash'] ?? null) !== $snapshot['source_generation_hash']) {
                throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'La identidad de origen de la nota de venta requiere revisión.', 409);
            }
        }
        if (!hash_equals($observed->hash, $snapshot['hash']) || !is_array($observed->snapshot) || !NativeSourceObservation::same($observed->snapshot, $snapshot)) { throw new ApiProblem('SOURCE_REVIEW_STALE', 'SAB cambió desde la revisión recibida. Recibe su versión actual.', 409); }
        if (JournalEntry::where('source_document_id', $document->id)->whereNotNull('posted_at')->whereNull('reversal_of')->whereDoesntHave('reversal', fn($q) => $q->whereNotNull('posted_at'))->exists() || \Modules\Accounting\Models\OpenItem::where('source_document_id', $document->id)->where('is_opening', true)->where('status', '!=', 'reversed')->exists()) { throw new ApiProblem('SOURCE_EFFECTS_ACTIVE', 'Los efectos anteriores requieren reversos aprobados y contabilizados antes de aplicar otra revisión.', 409); }
        if (str_ends_with($snapshot['kind'], '_unsupported') || !in_array($snapshot['currency'], ['VES', 'USD', 'EUR'], true)) { throw new ApiProblem('SOURCE_KIND_NOT_SUPPORTED', 'Corrige la equivalencia y la moneda del origen antes de aplicar esta revisión.', 409); }
        $tax = (string) $snapshot['party']['tax_id'];
        if ($tax === '' || mb_strlen($tax) > 30) { throw new ApiProblem('PARTY_IDENTIFICATION_REQUIRED', 'Revisa la identificación del tercero en SAB.'); }
        $key = app(DocumentService::class)->identity($snapshot['kind'], $snapshot['number'], $tax, $snapshot['control_number'], $snapshot['issue_date']);
        app(DocumentService::class)->ensureIdentity($key, $document->id);
        $party = ThirdParty::firstOrCreate(['tax_id' => $tax], ['name' => $snapshot['party']['name'], 'kind' => $kind !== 'purchases' ? 'customer' : 'supplier']);
        $void = in_array($snapshot['state'], \App\Models\Tenant\ModelTenant::VOIDED_REJECTED_IDS, true);
        $document->fill(['kind' => $snapshot['kind'], 'number' => $snapshot['number'], 'natural_key' => $key, 'fiscal_control' => $snapshot['control_number'], 'issue_date' => $snapshot['issue_date'], 'fiscal_date' => $snapshot['issue_date'], 'received_on' => null, 'due_date' => null, 'related_document_id' => null,
            'third_party_id' => $party->id, 'currency' => $snapshot['currency'], 'exchange_rate' => $snapshot['currency'] === 'VES' ? '1' : $snapshot['amounts']['exchange_rate_sale'], 'exchange_source' => $snapshot['exchange_source'] ?? 'SAB · pendiente de verificar', 'exchange_date' => $snapshot['exchange_date'] ?? $snapshot['issue_date'], 'rate_evidence_reference' => null,
            'amounts' => ['total' => $snapshot['amounts']['total'], 'base' => $snapshot['amounts']['total_value'], 'vat' => $snapshot['amounts']['total_igv'], 'taxes' => $snapshot['amounts']['total_taxes']], 'fiscal_amounts' => [], 'tax_components' => [], 'source_revision' => $observed->revision, 'version' => $document->version + 1,
            'status' => $void ? 'excluded' : 'received', 'validated_by' => null, 'validated_at' => null, 'validated_version' => null,
            'metadata' => ['source_hash' => $snapshot['hash'], 'source_kind' => $kind, 'source_record_id' => $id, 'source_state' => $snapshot['state'], 'exact' => $snapshot['exact']],
            'issues' => [$void ? 'Origen anulado o rechazado. La corrección y sus reversos se conservan en el historial.' : 'Revisión recibida después de corregir los efectos anteriores. Requiere nueva validación contable y fiscal.']]);
        $document->save();
        \Modules\Accounting\Models\FiscalRecord::where('source_document_id', $document->id)->whereIn('status', ['validated', 'source_changed'])->update(['status' => 'superseded']);
        $this->invalidatePending($document, $user, $observed->id);
        return $document;
    }
}
