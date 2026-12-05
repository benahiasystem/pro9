<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\MatchAmount;
use Modules\Accounting\Models\PaymentMatchHead;
use Modules\Accounting\Support\ReconciliationHash;

/** Freeze reviewed associations in a cut, preserving the head versions it saw. */
final class PaymentMatchReconciliation
{
    private array $heads = [];
    private array $sources = [];
    private const CACHE_SIZE = 8;
    private const MAX_LINK_REFS = 10000;
    private const LINK_FIELDS = ['id', 'integrity_hash', 'purpose', 'source_identity', 'ledger_identity', 'amount', 'source_hash', 'ledger_hash', 'source_current_hash', 'source_application_hash', 'ledger_current_hash', 'status', 'source_date', 'ledger_date', 'ledger_head_ref', 'application_reversal'];

    private function wanted(array $record, string $purpose): ?array
    {
        $c = $record['current'] ?? null;
        if (!$c) { return null; }
        if ($record['kind'] === 'source_payment') {
            if ($purpose === 'application') {
                $inactive = !isset($record['application_reversal_after_cut']) &&
                    in_array($c['state'], ['reversed', 'document_voided_or_rejected'], true);
                $value = $inactive ? D::fraction(0) : $c['document_applied'];
            }
            elseif (isset($record['cash_reversal_after_cut'])) { $value = $record['cash_reversal_after_cut']['amount']; }
            else { $value = in_array($c['cash_state'], ['reversed', 'derived_application', 'reused_application', 'document_voided_or_rejected'], true) ? D::fraction(0) : $c['physical_cash']; }
        } else { $value = $c['state'] === 'reversed' ? D::fraction(0) : ($c['amount'] ?? null); }
        try { return $value === null || D::of($value)->isNegative() ? null : D::fraction($value); } catch (\Throwable) { return null; }
    }

    private function source(string $identity, string $purpose, string $through): array
    {
        $key = $purpose . '|' . $identity;
        if (isset($this->sources[$key])) { return $this->sources[$key]; }
        if (!preg_match('/^(document_payments|purchase_payments):([1-9][0-9]*)$/D', $identity, $m)) { throw app(PaymentMatchBook::class)->invalid(); }
        $view = app(PaymentMatchService::class)->view($m[1] === 'document_payments' ? 'sales' : 'purchases', (int) $m[2], $purpose, 1, false);
        $view = [...\Illuminate\Support\Arr::only($view, ['reserved', 'verified_linked', 'head_ref']), 'links' => array_map(fn($link) => \Illuminate\Support\Arr::only($link, self::LINK_FIELDS), $view['links'])];
        $valid = D::of(0);
        foreach ($view['links'] as &$link) {
            if ($link['status'] === 'valid') {
                if (max($link['source_date'], $link['ledger_date']) > $through) {
                    $link['status'] = 'outside_cut';
                } else {
                    $valid = $valid->plus(D::of($link['amount']));
                }
            }
            if (isset($link['application_reversal']) && $link['application_reversal']['ledger_date'] > $through) {
                unset($link['application_reversal']);
            }
        }
        unset($link);
        $view['verified_linked'] = MatchAmount::bounded($valid);
        if (count($this->sources) >= self::CACHE_SIZE) { array_shift($this->sources); }
        return $this->sources[$key] = $view;
    }

    private function result(?array $wanted, array $reserved, array $valid, array $head, array $links): array
    {
        $unknown = MatchAmount::bounded(D::of($reserved)->minus(D::of($valid)));
        return ['wanted' => $wanted, 'reserved' => $reserved, 'verified_linked' => $valid, 'unverified_reserved' => $unknown, 'remaining' => $wanted !== null ? MatchAmount::bounded(D::of($wanted)->minus(D::of($valid))) : null, 'complete' => $wanted !== null && D::of($wanted)->isEqualTo(D::of($valid)) && D::of($unknown)->isZero(), 'head_ref' => $head, 'links' => $links];
    }

    private function sourceResult(array $record, string $purpose, string $through): array
    {
        $identity = $record['identity']; $head = $this->heads[$purpose . '|source:' . $identity] ?? null; $wanted = $this->wanted($record, $purpose);
        if (!$head) { return $this->result($wanted, D::fraction(0), D::fraction(0), ['version' => 1, 'reserved' => D::fraction(0), 'last_id' => null, 'last_hash' => null], []); }
        $view = $this->source($identity, $purpose, $through); $refs = [];
        foreach ($view['links'] as $link) {
            $refs[] = [...$link, 'source_head_ref' => $view['head_ref']];
        }
        return $this->result($wanted, $view['reserved'], $view['verified_linked'], $view['head_ref'], $refs);
    }

    private function ledgerResult(string $identity, string $purpose, ?array $wanted, string $through): array
    {
        $head = $this->heads[$purpose . '|ledger:' . $identity] ?? null;
        if (!$head) { return $this->result($wanted, D::fraction(0), D::fraction(0), ['version' => 1, 'reserved' => D::fraction(0), 'last_id' => null, 'last_hash' => null], []); }
        $state = app(PaymentMatchBook::class)->endpoint($purpose, 'ledger', $identity); $valid = D::of(0); $refs = [];
        $headRef = ['version' => $state['version'], 'reserved' => $state['reserved'], 'last_id' => $state['last_id'], 'last_hash' => $state['last_hash']];
        foreach ($state['active'] as $link) {
            $view = $this->source($link['source_identity'], $purpose, $through); $match = collect($view['links'])->firstWhere('id', $link['id']);
            if (!$match) { throw app(PaymentMatchBook::class)->invalid(); }
            if ($match['status'] === 'valid') { $valid = $valid->plus(D::of($match['amount'])); }
            $refs[] = [...$match, 'source_head_ref' => $view['head_ref'], 'ledger_head_ref' => $headRef];
        }
        return $this->result($wanted, $state['reserved'], MatchAmount::bounded($valid), $headRef, $refs);
    }

    public function annotate(array $records, string $through): array
    {
        $keys = [];
        foreach ($records as $record) {
            if ($record['kind'] === 'source_payment') { $keys[] = 'source:' . $record['identity']; }
            if ($record['kind'] === 'accounting_payment') { $keys[] = 'ledger:settlement:' . $record['current']['settlement_id']; foreach ($record['current']['allocations'] as $a) { $keys[] = 'ledger:allocation:' . $a['id']; } }
        }
        $this->heads = PaymentMatchHead::whereIn('endpoint_key', $keys)->get()->keyBy(fn($head) => $head->purpose . '|' . $head->endpoint_key)->all(); $this->sources = [];
        $bytes = 0; $linkRefs = 0;
        try {
            foreach ($records as &$record) {
                if (!in_array($record['kind'], ['source_payment', 'accounting_payment'], true)) { $bytes += strlen(json_encode($record, JSON_THROW_ON_ERROR)); continue; }
                $issues = array_values(array_diff($record['issues'], ['payment_accounting_link_missing', 'accounting_payment_source_link_missing'])); $summaries = [];
                if ($record['kind'] === 'source_payment') {
                    foreach (['application', 'cash'] as $purpose) { $summaries[$purpose] = $this->sourceResult($record, $purpose, $through); }
                    // A disappeared row is an unavailable observation. Without
                    // a current amount we cannot infer a new missing movement.
                    if ($record['current'] && !$summaries['application']['complete']) { $issues[] = 'payment_accounting_link_missing'; }
                    if ($record['current'] && !$summaries['cash']['complete']) { $issues[] = 'payment_cash_link_missing'; }
                } else {
                    $applications = [];
                    foreach ($record['current']['allocations'] as $a) {
                        $wanted = $record['current']['state'] === 'reversed' ? D::fraction(0) : D::fraction($a['original_amount']);
                        $applications[] = ['ledger_identity' => 'allocation:' . $a['id'], ...$this->ledgerResult('allocation:' . $a['id'], 'application', $wanted, $through)];
                    }
                    $summaries['applications'] = $applications; $summaries['cash'] = $this->ledgerResult('settlement:' . $record['current']['settlement_id'], 'cash', $this->wanted($record, 'cash'), $through);
                    if (in_array(false, array_column($applications, 'complete'), true) || !$summaries['cash']['complete'] || $record['current']['state'] === 'draft') { $issues[] = 'accounting_payment_source_link_missing'; }
                }
                $flat = [$summaries['cash'], ...($record['kind'] === 'source_payment' ? [$summaries['application']] : $summaries['applications'])];
                foreach ($flat as $summary) {
                    $linkRefs += count($summary['links']);
                    if (collect($summary['links'])->contains(fn($link) => in_array($link['status'], ['stale', 'unverifiable'], true))) {
                        $issues[] = 'payment_links_need_review';
                    }
                    foreach ($summary['links'] as $ref) {
                        if ($ref['status'] === 'outside_cut') { $issues[] = 'payment_link_outside_cut'; }
                        if ($ref['source_date'] !== $ref['ledger_date']) { $issues[] = 'payment_dates_differ'; }
                    }
                }
                $record['payment_matches'] = ['format' => 'accounting.payment-match-evaluation.v1', 'summaries' => $summaries]; $record['issues'] = array_values(array_unique($issues));
                $bytes += strlen(json_encode($record, JSON_THROW_ON_ERROR));
                if ($linkRefs > self::MAX_LINK_REFS || $bytes > 20 * 1024 * 1024) { throw new \Modules\Accounting\Domain\ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'La evidencia de asociaciones supera el límite de la captura. Selecciona un intervalo menor; no se publicará un corte parcial.', 413); }
            }
            unset($record); return $records;
        } finally { $this->heads = []; $this->sources = []; }
    }

    public function verify(array $records, ?string $through = null): void
    {
        $checked = []; $book = app(PaymentMatchBook::class);
        foreach ($records as $record) {
            if (!isset($record['payment_matches'])) { continue; }
            if (($record['payment_matches']['format'] ?? '') !== 'accounting.payment-match-evaluation.v1') { throw $book->invalid(); }
            $s = $record['payment_matches']['summaries']; $groups = [['cash', $s['cash']]];
            if ($record['kind'] === 'source_payment') { $groups[] = ['application', $s['application']]; }
            else { foreach ($s['applications'] as $application) { $groups[] = ['application', $application]; } }
            foreach ($groups as [$purpose, $group]) {
                $side = $record['kind'] === 'source_payment' ? 'source' : 'ledger';
                $identity = $side === 'source' ? $record['identity'] : ($group['ledger_identity'] ?? 'settlement:' . $record['current']['settlement_id']);
                $prefix = $book->endpoint($purpose, $side, $identity, false, $group['head_ref']);
                if (ReconciliationHash::content($prefix['reserved']) !== ReconciliationHash::content($group['reserved'])) { throw $book->invalid(); }
                $expectedIds = array_keys($prefix['active']); $givenIds = array_column($group['links'], 'id'); sort($expectedIds); sort($givenIds);
                if ($expectedIds !== $givenIds) { throw $book->invalid(); }
                $verified = D::of(0);
                foreach ($group['links'] as $link) {
                    if (($link['purpose'] ?? '') !== $purpose || ($link[$side . '_identity'] ?? '') !== $identity || !in_array($link['status'], ['valid', 'stale', 'unverifiable', 'outside_cut'], true)) { throw $book->invalid(); }
                    $frozenApplicationHash = null;
                    foreach (['source', 'ledger'] as $which) {
                        $cacheKey = $purpose . '|' . $which . '|' . $link[$which . '_identity'] . '|' . ReconciliationHash::content($link[$which . '_head_ref']);
                        if (!isset($checked[$cacheKey])) {
                            $state = $book->endpoint($purpose, $which, $link[$which . '_identity'], false, $link[$which . '_head_ref']);
                            $active = array_map(fn($event) => \Illuminate\Support\Arr::only($event, ['id', 'integrity_hash', 'source_hash', 'source_application_hash', 'ledger_hash', 'amount', 'source_identity', 'ledger_identity', 'source_date', 'ledger_date']), $state['active']); unset($state);
                            if (count($checked) >= self::CACHE_SIZE) { array_shift($checked); }
                            $checked[$cacheKey] = ['active' => $active];
                        }
                        $state = $checked[$cacheKey];
                        $stored = $state['active'][$link['id']] ?? null;
                        if (!$stored || $stored['source_identity'] !== $link['source_identity'] || $stored['ledger_identity'] !== $link['ledger_identity'] || $stored['integrity_hash'] !== $link['integrity_hash'] || $stored['source_hash'] !== $link['source_hash'] || $stored['ledger_hash'] !== $link['ledger_hash'] || ReconciliationHash::content($stored['amount']) !== ReconciliationHash::content($link['amount'])) { throw $book->invalid(); }
                        if ($through !== null && ($stored['source_date'] !== $link['source_date'] || $stored['ledger_date'] !== $link['ledger_date'])) {
                            throw $book->invalid();
                        }
                        if ($which === 'source') { $frozenApplicationHash = $stored['source_application_hash'] ?? null; }
                    }
                    if (isset($link['application_reversal'])) {
                        $reversal = $link['application_reversal'];
                        if ($purpose !== 'application' || $link['status'] !== 'stale' || !is_array($reversal) ||
                            !\Illuminate\Support\Str::isUuid($reversal['ledger_reversal_id'] ?? '') ||
                            !is_string($reversal['source_date'] ?? null) || !is_string($reversal['ledger_date'] ?? null) ||
                            $reversal['ledger_date'] < $reversal['source_date'] ||
                            (array_key_exists('linked_amount', $reversal) &&
                                (ReconciliationHash::content($reversal['linked_amount']) !== ReconciliationHash::content($link['amount']) ||
                                    !in_array($reversal['currency'] ?? null, ['VES', 'USD'], true))) ||
                            (!array_key_exists('linked_amount', $reversal) && array_key_exists('currency', $reversal)) ||
                            ($side === 'source'
                                ? substr($record['current']['reversed_at'] ?? '', 0, 10) !== $reversal['source_date']
                                : ($record['current']['reversal_id'] ?? null) !== $reversal['ledger_reversal_id'])) {
                            throw $book->invalid();
                        }
                    }
                    if (in_array($link['status'], ['valid', 'outside_cut'], true)) {
                        if ($through !== null && ($link['status'] === 'outside_cut') !== (max($link['source_date'], $link['ledger_date']) > $through)) {
                            throw $book->invalid();
                        }
                        $sameApplication = $purpose === 'application' && $frozenApplicationHash !== null && ($link['source_application_hash'] ?? null) === $frozenApplicationHash;
                        if ($link['ledger_hash'] !== $link['ledger_current_hash'] || ($link['source_hash'] !== $link['source_current_hash'] && !$sameApplication)) { throw $book->invalid(); }
                        if ($link['status'] === 'valid') { $verified = $verified->plus(D::of($link['amount'])); }
                    }
                }
                $wanted = $this->wanted($record, $purpose);
                if ($side === 'ledger' && $purpose === 'application') {
                    $allocation = collect($record['current']['allocations'])->first(fn($a) => 'allocation:' . $a['id'] === $identity);
                    if (!$allocation) { throw $book->invalid(); }
                    $wanted = D::fraction($record['current']['state'] === 'reversed' ? 0 : $allocation['original_amount']);
                }
                $expected = $this->result($wanted, $prefix['reserved'], MatchAmount::bounded($verified), $group['head_ref'], $group['links']);
                foreach (['wanted', 'verified_linked', 'unverified_reserved', 'remaining', 'complete'] as $field) { if (ReconciliationHash::content($group[$field]) !== ReconciliationHash::content($expected[$field])) { throw $book->invalid(); } }
            }
        }
    }
}
