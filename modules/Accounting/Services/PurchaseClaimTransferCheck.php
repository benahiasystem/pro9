<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, SourceOrigin};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H};

/** All financial creators must hold the same native purchase head while this check runs. */
final class PurchaseClaimTransferCheck
{
    private const MAX_ROWS = 5000;
    private function unavailable(): ApiProblem { return new ApiProblem('PURCHASE_CLAIM_PRIOR_EFFECTS', 'La compra requiere revisar sus efectos anteriores antes de acreditar. No se modificó ningún otro libro.', 409); }
    private function rows($query): mixed
    {
        $rows = $query->limit(self::MAX_ROWS + 1)->lockForUpdate()->get();
        if ($rows->count() > self::MAX_ROWS) { throw new ApiProblem('PURCHASE_CLAIM_TRANSFER_SCOPE', 'Los antecedentes superan el alcance verificable de esta revisión. No se acreditó parcialmente.', 413); }
        return $rows;
    }
    private function foreign($query): mixed
    {
        $c = app(CompanyContext::class);
        return $query->where(fn($q) => $q->where('organization_id', '<>', $c->organizationId())->orWhere('company_id', '<>', $c->id()));
    }
    private function owner(object $a, object $b): bool { return $a->organization_id === $b->organization_id && $a->company_id === $b->company_id; }

    private function reversed(object $original, object $reversal): void
    {
        if (!$this->owner($original, $reversal) || $reversal->status !== 'posted' || $original->status !== 'posted') { throw $this->unavailable(); }
        $groups = [];
        foreach ($this->rows(DB::table('accounting_journal_lines')->whereIn('journal_entry_id', [$original->id, $reversal->id])->orderBy('journal_entry_id')->orderBy('id')) as $line) {
            if (!$this->owner($line, $original)) { throw $this->unavailable(); }
            $groups[$line->journal_entry_id][] = $line;
        }
        $signatures = function (array $lines, bool $swap, object $entry): array {
            if (count($lines) < 2) { throw $this->unavailable(); } $out = []; $debit = D::of(0); $credit = D::of(0);
            foreach ($lines as $line) {
                $d = D::of($line->debit); $c = D::of($line->credit);
                if ($d->isNegative() || $c->isNegative() || $d->isPositive() && $c->isPositive()) { throw $this->unavailable(); }
                $debit = $debit->plus($d); $credit = $credit->plus($c);
                $out[] = H::content([$line->account_id, $line->third_party_id, $line->cost_center_id, D::fraction($swap ? $c : $d), D::fraction($swap ? $d : $c), $line->original_currency, $line->original_amount === null ? null : D::fraction($line->original_amount), $line->exchange_rate === null ? null : D::fraction($line->exchange_rate)]);
            }
            if (!$debit->isPositive() || !$debit->isEqualTo($credit) || !$debit->isEqualTo(D::of($entry->total_debit)) || !$credit->isEqualTo(D::of($entry->total_credit))) { throw $this->unavailable(); }
            sort($out); return $out;
        };
        if ($signatures($groups[$original->id] ?? [], true, $original) !== $signatures($groups[$reversal->id] ?? [], false, $reversal)) { throw $this->unavailable(); }
    }

    public function requireClear(int $nativeId, ?array $previous): array
    {
        DB::assertReadSnapshot(); $identity = 'purchases:' . $nativeId;
        $docs = $this->rows($this->foreign(DB::table('accounting_source_documents')->where(fn($q) => $q->where('source_id', $identity)->orWhere('hint_source_purchase_id', (string) $nativeId)))->orderBy('id'))->keyBy('id');
        $links = $this->rows($this->foreign(DB::table('accounting_payment_match_events')->where(fn($q) => $q->where('native_document_identity', $identity)->orWhereIn('book_source_document_id', $docs->keys()))->where('action', 'link'))->select(['id', 'organization_id', 'company_id', 'purpose', 'source_identity', 'ledger_identity', 'book_source_document_id'])->orderBy('id'));
        $extraIds = $links->pluck('book_source_document_id')->filter()->diff($docs->keys())->unique();
        $extra = $this->rows(DB::table('accounting_source_documents')->whereIn('id', $extraIds)->orderBy('id'))->keyBy('id');
        foreach ($extra as $id => $doc) { $docs[$id] = $doc; }
        if ($docs->count() > self::MAX_ROWS) { throw new ApiProblem('PURCHASE_CLAIM_TRANSFER_SCOPE', 'Los antecedentes superan el alcance verificable de esta revisión. No se acreditó parcialmente.', 413); }
        foreach ($links as $link) {
            $document = $docs->get($link->book_source_document_id);
            if (!$document || !$this->owner($link, $document)) { throw $this->unavailable(); }
        }
        foreach ($docs as $doc) {
            $meta = json_decode($doc->metadata, true, 512, JSON_THROW_ON_ERROR);
            if ($doc->source_id !== $identity || !SourceOrigin::isNative($doc->origin) || $doc->source_instance_id !== SourceOrigin::INSTANCE || !$doc->source_company_id || ($meta['source_kind'] ?? '') !== 'purchases' || (string) ($meta['source_record_id'] ?? '') !== (string) $nativeId) { throw $this->unavailable(); }
        }
        $entries = $this->rows(DB::table('accounting_journal_entries')->whereIn('source_document_id', $docs->keys())->whereNotNull('posted_at')->whereNull('reversal_of')->orderBy('id'))->keyBy('id');
        $reversed = $this->rows(DB::table('accounting_journal_entries')->whereIn('reversal_of', $entries->keys())->whereNotNull('posted_at')->orderBy('id'))->groupBy('reversal_of');
        foreach ($entries as $entry) {
            if (!$this->owner($entry, $docs[$entry->source_document_id]) || $reversed->get($entry->id, collect())->count() !== 1) { throw $this->unavailable(); }
            $this->reversed($entry, $reversed[$entry->id][0]);
        }
        $items = $this->rows(DB::table('accounting_open_items')->whereIn('source_document_id', $docs->keys())->orderBy('id'));
        $originIds = [];
        foreach ($items as $item) {
            if (!$this->owner($item, $docs[$item->source_document_id]) || $item->status !== 'reversed' || !D::of($item->remaining_original)->isZero() || !D::of($item->remaining_book)->isZero()) { throw $this->unavailable(); }
            $origin = $item->origin_entry_id ?? $item->opening_entry_id;
            if (!$origin) { throw $this->unavailable(); } $originIds[$origin] = true;
        }
        $origins = $this->rows(DB::table('accounting_journal_entries')->whereIn('id', array_keys($originIds))->orderBy('id'))->keyBy('id');
        $itemReversals = $this->rows(DB::table('accounting_journal_entries')->whereIn('reversal_of', $origins->keys())->whereNotNull('posted_at')->orderBy('id'))->groupBy('reversal_of');
        foreach ($items as $item) {
            $id = $item->origin_entry_id ?? $item->opening_entry_id; $origin = $origins->get($id);
            if (!$origin || !$this->owner($item, $origin) || !$origin->posted_at || $origin->reversal_of || $itemReversals->get($id, collect())->count() !== 1 || !(bool) $item->is_opening && $origin->source_document_id !== $item->source_document_id) { throw $this->unavailable(); }
            $this->reversed($origin, $itemReversals[$id][0]);
        }
        $history = new PurchaseClaimMatchHistory();
        foreach ($links as $link) {
            $source = $history->endpoint($link->organization_id, $link->company_id, $link->purpose, 'source', $link->source_identity);
            $ledger = $history->endpoint($link->organization_id, $link->company_id, $link->purpose, 'ledger', $link->ledger_identity);
            if (!isset($source['seen'][$link->id], $ledger['seen'][$link->id]) || ($source['references'][$link->id]['native_identity'] ?? '') !== $identity || ($source['references'][$link->id]['source_kind'] ?? '') !== 'purchases' || isset($source['active'][$link->id]) || isset($ledger['active'][$link->id])) { throw $this->unavailable(); }
        }
        return ['state' => 'no_active_effects', 'prior_event_id' => $previous['id'] ?? null, 'prior_event_hash' => $previous['integrity_hash'] ?? null, 'documents_checked' => $docs->count(), 'originals_and_reversals_checked' => $entries->count() + $reversed->flatten(1)->count(), 'links_checked' => $links->count(), 'basis' => 'current_locking_reads_under_native_purchase_mutex'];
    }
}
