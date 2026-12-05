<?php

namespace Modules\Accounting\Services;

use Modules\Accounting\Domain\SourceOrigin;

use Brick\Math\BigDecimal;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact, OpenItemNature};
use Modules\Accounting\Models\{Account, ThirdParty, OpenItem, OpeningBatch, SourceDocument, FiscalRecord, JournalEntry};
use Modules\Accounting\Support\TenantDB as DB;
final class OpeningService
{
    public function prepare(array $input, int $user, ?int $version = null): JournalEntry
    {
        return DB::transaction(function () use ($input, $user, $version) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $batch = OpeningBatch::where('active_key', 'migration')->lockForUpdate()->first();
            if ($batch) {
                $old = JournalEntry::whereKey($batch->journal_entry_id)->lockForUpdate()->firstOrFail();
                if ($batch->data_hash === $hash && ($version === null || $old->posted_at)) {
                    if (!$old->posted_at) {
                        app(PurchaseClaimMutex::class)->entry($old);
                        $this->validate($old, $old->metadata['financial_effect']);
                    }
                    return $old;
                }
                if ($old->posted_at) {
                    throw new ApiProblem('OPENING_ALREADY_POSTED', 'La apertura ya fue contabilizada. Su corrección requiere un reverso y una apertura de reemplazo.', 409, ['entry_id' => $old->id]);
                }
                if ($version === null) {
                    throw new ApiProblem('OPENING_EXISTS', 'Revisa la versión de la apertura antes de modificarla.', 409, ['entry_id' => $old->id, 'version' => $old->version]);
                }
                app(EntryService::class)->version($old, $version);
            }
            $cutoff = $input['cutoff_date'];
            $correctionService = app(OpeningCorrection::class);
            $correction = $correctionService->plan($cutoff, $input['replaces_entry_id'] ?? null);
            if ($correction !== null) { $correctionService->history($cutoff, $correction); }
            $documentIds = array_filter(array_column($input['open_items'] ?? [], 'source_document_id'));
            $documents = app(PurchaseClaimMutex::class)->documents(array_merge($documentIds, array_keys($correction['documents_to_review'] ?? [])))->keyBy('id');
            if ($correction !== null) {
                foreach ($correction['documents_to_review'] as $id => $known) {
                    if ($documents->get($id)->version !== $known) {
                        throw new ApiProblem('OPENING_CORRECTION_CHANGED', 'Un antecedente cambió. Regenera la propuesta y revisa su evidencia.', 409);
                    }
                }
            }
            $lines = [];
            $controls = [];
            $items = [];
            $seen = [];
            foreach ($input['balances'] as $balance) {
                $account = Account::findOrFail($balance['account_id']);
                if (!$account->posting || !$account->active) {
                    throw new ApiProblem('NON_POSTING_ACCOUNT', 'La apertura requiere cuentas activas de movimiento.');
                }
                if (isset($seen[$account->id])) {
                    throw new ApiProblem('DUPLICATE_OPENING_ACCOUNT', 'Registra un solo saldo de control por cuenta.');
                }
                $seen[$account->id] = true;
                $debit = Exact::of($balance['debit'], 2);
                $credit = Exact::of($balance['credit'], 2);
                $auxiliary = in_array($account->auxiliary, ['receivable', 'payable'], true);
                if ($debit->isNegative() || $credit->isNegative() || $debit->isPositive() && $credit->isPositive() ||
                    !$auxiliary && $debit->isZero() && $credit->isZero()) {
                    throw new ApiProblem('INVALID_OPENING_BALANCE', 'Registra un saldo en Debe o Haber. Las cuentas auxiliares admiten cero si su detalle se compensa.');
                }
                if ($auxiliary) {
                    $controls[$account->id] = $debit->minus($credit);
                } else {
                    $lines[] = ['account_id' => $account->id, 'third_party_id' => $balance['third_party_id'] ?? null, 'debit' => (string) $debit, 'credit' => (string) $credit, 'original_currency' => 'VES', 'description' => 'Saldo de apertura conciliado; el soporte se conserva en la propuesta.'];
                }
            }
            $totals = [];
            $identities = [];
            $sourceTotals = [];
            foreach ($input['open_items'] ?? [] as $item) {
                $account = Account::findOrFail($item['account_id']);
                $party = ThirdParty::whereKey($item['third_party_id'])->where('active', true)->firstOrFail();
                if (!array_key_exists($account->id, $controls)) {
                    throw new ApiProblem('OPENING_CONTROL_REQUIRED', 'Incluye el saldo de control de cada cuenta de clientes o proveedores.');
                }
                if ($item['issue_date'] >= $cutoff) {
                    throw new ApiProblem('OPENING_DOCUMENT_DATE', 'Las partidas iniciales deben proceder de documentos anteriores al inicio.');
                }
                $identity = $account->id . '|' . $party->id . '|' . $item['currency'] . '|' . mb_strtoupper(trim($item['reference']));
                if (isset($identities[$identity])) {
                    throw new ApiProblem('DUPLICATE_OPENING_ITEM', 'No repitas una partida inicial del mismo tercero, documento y moneda.');
                }
                $identities[$identity] = true;
                $original = Exact::of($item['original_amount'], 12);
                $book = Exact::of($item['book_amount'], 2);
                $rate = FinancialEffects::rate($item['exchange_rate']);
                if (!$original->isPositive() || !$book->isPositive() || Exact::convert((string) $original, $rate) !== (string) $book || $item['currency'] === 'VES' && !BigDecimal::of($rate)->isEqualTo(1)) {
                    throw new ApiProblem('OPENING_CONVERSION_MISMATCH', 'El saldo original, la tasa histórica y el valor contable de la partida deben conciliar.');
                }
                if ($item['exchange_date'] > $cutoff) {
                    throw new ApiProblem('FUTURE_OPENING_RATE', 'La tasa de apertura no puede ser posterior al inicio.');
                }
                $nature = $item['nature'] ?? OpenItemNature::DEBT;
                $side = $account->auxiliary;
                $this->validateNature($nature, $side, $party, $item);
                if (!empty($item['source_document_id'])) {
                    $source = $item['source_document_id'];
                    $sourceTotals[$source] = ($sourceTotals[$source] ?? BigDecimal::zero())->plus($original);
                    $this->checkAntecedent($documents->get($source), $party->id, $item['currency'], $side, (string) $sourceTotals[$source], $cutoff);
                }
                $partySnapshot = $party->only(['id', 'name', 'tax_id']);
                $documentSnapshot = !empty($item['source_document_id']) ? $documents->get($item['source_document_id'])->toArray() : null;
                $debit = OpenItemNature::debit($side, $nature);
                $totals[$account->id] = ($totals[$account->id] ?? BigDecimal::zero())->plus($debit ? $book : $book->negated());
                $description = $nature === OpenItemNature::DEBT ? 'Partida inicial ' . $item['reference'] . '; su liquidación no repetirá la operación histórica.' :
                    OpenItemNature::label($nature) . ' de apertura ' . $item['reference'];
                $lines[] = FinancialEffects::line($account->id, $party->id, (string) $book, $debit, $description, $item['currency'], (string) $original, $rate, $item['reference']);
                $items[] = [...$item, 'original_amount' => (string) $original, 'book_amount' => (string) $book, 'side' => $side, 'nature' => $nature, 'exchange_rate' => $rate, 'party_snapshot' => $partySnapshot, 'source_snapshot' => $documentSnapshot];
            }
            foreach ($controls as $account => $amount) {
                if (!isset($totals[$account]) || !$totals[$account]->isEqualTo($amount)) {
                    throw new ApiProblem('OPENING_AUXILIARY_MISMATCH', 'El detalle de clientes y proveedores no concilia con el saldo de control.', 422, ['account_id' => $account, 'control' => (string) $amount, 'detail' => (string) ($totals[$account] ?? BigDecimal::zero())]);
                }
            }
            $effect = ['kind' => 'opening', 'cutoff_date' => $cutoff, 'input' => $input, 'open_items' => $items, 'lines' => $lines, 'evidence_reference' => $input['evidence_reference']];
            if ($correction !== null) { $effect['correction'] = $correction; }
            $data = ['accounting_date' => $cutoff, 'concept' => 'Apertura al ' . $cutoff . ' · ' . $input['reason'], 'entry_type' => 'opening', 'lines' => $lines, 'metadata' => ['financial_effect' => $effect]];
            if (isset($old)) {
                app(AuditService::class)->record($user, 'opening.proposal_replaced', 'journal_entry', $old->id, ['prior_entry' => app(EntryService::class)->resource($old)]);
                $entry = app(EntryService::class)->edit($old->id, $data, $old->version, $user);
                $entry->metadata = [...$data['metadata'], 'prepared_by' => $user];
                $entry->save();
                $batch->cutoff_date = $cutoff;
                $batch->data_hash = $hash;
                $batch->version++;
                $batch->save();
            } else {
                $entry = app(EntryService::class)->create($data, $user);
                $batch = OpeningBatch::create(['journal_entry_id' => $entry->id, 'cutoff_date' => $cutoff, 'active_key' => 'migration', 'data_hash' => $hash]);
            }
            app(AuditService::class)->record($user, 'opening.proposed', 'opening_batch', $batch->id, ['journal_entry_id' => $entry->id, 'cutoff_date' => $cutoff, 'items' => count($items), 'replaces_entry_id' => $correction['original_entry_id'] ?? null]);
            return $entry;
        }, 5);
    }
    private function validateNature(string $nature, string $side, ThirdParty $party, array $item): void
    {
        if (!in_array($nature, OpenItemNature::VALUES, true)) {
            throw new ApiProblem('INVALID_OPENING_NATURE', 'Selecciona deuda, saldo a favor o anticipo.');
        }
        if ($nature === OpenItemNature::DEBT) { return; }
        if (!in_array($party->kind, [$side === 'receivable' ? 'customer' : 'supplier', 'both'], true)) {
            throw new ApiProblem('OPENING_PARTY_DIRECTION', 'Selecciona un tercero habilitado para el auxiliar de clientes o proveedores.');
        }
        if (!empty($item['source_document_id'])) {
            throw new ApiProblem('OPENING_CONTRARY_ANTECEDENT', 'Documenta el saldo a favor o anticipo con su propio soporte. Las facturas se enlazan desde las deudas.');
        }
    }
    private function checkAntecedent(SourceDocument $document, string $party, string $currency, string $side, string $original, string $cutoff): void
    {
        if (SourceOrigin::isNative($document->origin) && str_starts_with($document->kind, 'purchase_')) {
            app(SabSourceReader::class)->assertCurrent($document);
        }
        if (SourceOrigin::isNative($document->origin) && str_starts_with($document->kind, 'sale_')) {
            if (($document->metadata['source_kind'] ?? '') !== 'sales') { throw new ApiProblem('SOURCE_CONTEXT_CHANGED', 'El antecedente no conserva el tipo de origen esperado.', 409); }
            $reader = app(SabSourceReader::class);
            $reader->assertSalesObservationCurrent($document, $reader->snapshot('sales', (int) ($document->metadata['source_record_id'] ?? 0), true));
        }
        if ($document->third_party_id !== $party || $document->currency !== $currency || $document->kind !== ($side === 'receivable' ? 'sale_invoice' : 'purchase_invoice') || $document->issue_date->format('Y-m-d') >= $cutoff || BigDecimal::of($original)->isGreaterThan($document->amounts['total'])) {
            throw new ApiProblem('INVALID_OPENING_ANTECEDENT', 'El antecedente debe ser una factura anterior al inicio, del mismo tercero y moneda, suficiente para el saldo inicial.');
        }
        if (JournalEntry::where('source_document_id', $document->id)->whereNotNull('posted_at')->exists()) {
            throw new ApiProblem('OPENING_HISTORY_ALREADY_POSTED', 'El documento histórico ya tiene efectos contables. Concílialos antes de cargar la apertura.');
        }
    }
    public function validate(JournalEntry $entry, array $effect): void
    {
        $batch = OpeningBatch::where('journal_entry_id', $entry->id)->firstOrFail();
        if ($batch->status !== 'draft' || $entry->accounting_date->format('Y-m-d') !== $effect['cutoff_date']) {
            throw new ApiProblem('OPENING_STATE', 'Revisa la fecha y el estado de la apertura.');
        }
        app(OpeningCorrection::class)->validate($effect['cutoff_date'], $effect['correction'] ?? null);
        $sourceTotals = [];
        foreach ($effect['open_items'] as $item) {
            if (!empty($item['source_document_id'])) {
                $source = $item['source_document_id'];
                $document = SourceDocument::whereKey($source)->lockForUpdate()->firstOrFail();
                if ($document->version !== ($item['source_snapshot']['version'] ?? null)) {
                    throw new ApiProblem('OPENING_ANTECEDENT_CHANGED', 'El antecedente cambió. Regenera la propuesta de apertura y revisa su evidencia.');
                }
                $sourceTotals[$source] = ($sourceTotals[$source] ?? BigDecimal::zero())->plus($item['original_amount']);
                $this->checkAntecedent($document, $item['third_party_id'], $item['currency'], $item['side'], (string) $sourceTotals[$source], $effect['cutoff_date']);
            }
        }
    }
    public function apply(JournalEntry $entry, array $effect): void
    {
        $batch = OpeningBatch::where('journal_entry_id', $entry->id)->lockForUpdate()->firstOrFail();
        foreach ($effect['open_items'] as $item) {
            OpenItem::create([...array_intersect_key($item, array_flip(['third_party_id', 'account_id', 'source_document_id', 'side', 'nature', 'reference', 'evidence_reference', 'issue_date', 'due_date', 'currency', 'original_amount', 'book_amount'])), 'opening_entry_id' => $entry->id, 'origin_entry_id' => $entry->id, 'remaining_original' => $item['original_amount'], 'remaining_book' => $item['book_amount'], 'is_opening' => true]);
        }
        foreach (array_unique(array_filter(array_column($effect['open_items'], 'source_document_id'))) as $source) {
            $this->markAntecedent(SourceDocument::findOrFail($source), $entry->id, $effect['cutoff_date']);
        }
        if (isset($effect['correction'])) {
            app(OpeningCorrection::class)->releaseDocuments($entry, $effect['correction'], (int) $entry->posted_by);
            app(AuditService::class)->record((int) $entry->posted_by, 'opening.corrected', 'opening_batch', $batch->id,
                ['replacement_entry_id' => $entry->id, 'cutoff_date' => $effect['cutoff_date'], 'correction' => $effect['correction']]);
        }
        $company = app(CompanyContext::class)->company();
        $company->migration_date = $effect['cutoff_date'];
        $company->save();
        $batch->status = 'posted';
        $batch->version++;
        $batch->save();
    }
    private function markAntecedent(SourceDocument $document, string $entry, string $cutoff): void
    {
        $document->metadata = [...$document->metadata ?? [], 'opening_antecedent' => ['entry_id' => $entry, 'cutoff_date' => $cutoff]];
        $document->status = 'opening_antecedent';
        $document->version++;
        $document->save();
        FiscalRecord::where('source_document_id', $document->id)->whereDate('event_date', '<', $cutoff)->whereIn('status', ['validated', 'source_changed'])->update(['status' => 'opening_antecedent']);
    }
    public function linkAntecedent(string $itemId, string $documentId, int $version, int $user, string $reason): OpenItem
    {
        return DB::transaction(function () use ($itemId, $documentId, $version, $user, $reason) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $document = app(PurchaseClaimMutex::class)->items([$itemId], [$documentId])->find($documentId);
            $item = OpenItem::whereKey($itemId)->lockForUpdate()->firstOrFail();
            if ($item->version !== $version) {
                throw new ApiProblem('VERSION_CONFLICT', 'La partida cambió. Revisa su versión actual.', 412);
            }
            if (!$item->is_opening || $item->status === 'reversed') {
                throw new ApiProblem('NOT_AN_OPENING_ITEM', 'Selecciona una partida de apertura vigente.');
            }
            if ($item->nature !== OpenItemNature::DEBT) {
                throw new ApiProblem('OPENING_CONTRARY_ANTECEDENT', 'Las facturas se enlazan desde las deudas de apertura.');
            }
            if ($item->source_document_id && $item->source_document_id !== $documentId) {
                throw new ApiProblem('ANTECEDENT_ALREADY_LINKED', 'Conserva el antecedente enlazado y revisa su corrección.');
            }
            if ($item->source_document_id === $documentId) { return $item; }
            $cutoff = JournalEntry::findOrFail($item->opening_entry_id)->accounting_date->format('Y-m-d');
            $original = BigDecimal::of($item->original_amount);
            foreach (OpenItem::where('source_document_id', $documentId)->where('is_opening', true)->where('status', '!=', 'reversed')->lockForUpdate()->pluck('original_amount') as $occupied) {
                $original = $original->plus($occupied);
            }
            $this->checkAntecedent($document, $item->third_party_id, $item->currency, $item->side, (string) $original, $cutoff);
            $item->source_document_id = $document->id;
            $item->version++;
            $item->save();
            $this->markAntecedent($document, $item->opening_entry_id, $cutoff);
            app(AuditService::class)->record($user, 'opening.antecedent_linked', 'open_item', $item->id, ['document_id' => $documentId, 'reason' => $reason, 'version' => $item->version]);
            return $item;
        }, 5);
    }
}
