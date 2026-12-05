<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, MatchAmount};
use Modules\Accounting\Models\{PaymentMatchHead, PaymentMatchEvent};
use Modules\Accounting\Support\{TenantDB as DB, PaymentMatchHash, ReconciliationHash};

/** Verify endpoint journals and reservations without SQL SUM or rounded amounts. */
final class PaymentMatchBook
{
    public const MAX_EVENTS = 1000;

    public function invalid(): ApiProblem { return new ApiProblem('PAYMENT_MATCH_INTEGRITY', 'La historia o sus reservas no conservan la evidencia completa. Mantén la identidad del envío y revisa la recuperación.', 409); }
    private function same(mixed $a, mixed $b): bool { return ReconciliationHash::content($a) === ReconciliationHash::content($b); }

    public function validateEvent(PaymentMatchEvent $row): void
    {
        try {
            $s = $row->source_snapshot; $l = $row->ledger_snapshot; $operation = $row->evidence['operation'] ?? null;
            if (($s['format'] ?? '') !== 'accounting.payment-source.v1' || ($l['format'] ?? '') !== 'accounting.payment-ledger.v1' || ($s['validation_issues'] ?? null) !== [] || ($l['validation_issues'] ?? null) !== []) { throw new \RuntimeException(); }
            if (array_key_exists('source_attribution', $s) && (!\Modules\Accounting\Domain\NativeDocumentAttribution::matched($s['source_attribution']) || ($s['source_kind'] ?? '') !== 'sales' || $s['source_attribution']['assessment']['book_tax_id'] !== \Modules\Accounting\Domain\NativeDocumentAttribution::canonicalTaxId($s['source_tax_id'] ?? null) || !is_string($s['source_observation_hash'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $s['source_observation_hash']))) { throw new \RuntimeException(); }
            if (!hash_equals($row->integrity_hash, PaymentMatchHash::digest($row->getRawOriginal())) || !hash_equals($row->source_hash, ReconciliationHash::content($s)) || !hash_equals($row->ledger_hash, ReconciliationHash::content($l)) || !in_array($row->purpose, ['application', 'cash'], true) || !in_array($row->action, ['link', 'unlink'], true) || $s['identity'] !== $row->source_identity || $l['identity'] !== $row->ledger_identity || $s['purpose'] !== $row->purpose || $l['purpose'] !== $row->purpose || $s['currency'] !== $row->currency || $l['currency'] !== $row->currency || $s['direction'] !== $row->direction || $l['direction'] !== $row->direction || !$s['third_party_id'] || $s['third_party_id'] !== $l['third_party_id'] || !in_array($s['source_document_id'], $l['source_document_ids'], true)) { throw new \RuntimeException(); }
            $amount = MatchAmount::positive($row->amount);
            if (!D::of($amount)->isLessThanOrEqualTo(D::of($s['amount'])) || !D::of($amount)->isLessThanOrEqualTo(D::of($l['amount'])) || !in_array($row->currency, ['VES', 'USD'], true) || !in_array($row->direction, ['receipt', 'payment'], true) || $row->created_at->format('Y-m-d H:i:s') !== $row->updated_at->format('Y-m-d H:i:s') || mb_strlen($row->reason) < 10 || mb_strlen($row->reason) > 2000) { throw new \RuntimeException(); }
            if (($s['date'] !== $l['date']) && (mb_strlen($row->date_difference_reason ?? '') < 10 || mb_strlen($row->date_difference_reason) > 2000)) { throw new \RuntimeException(); }
            if ($row->purpose === 'cash' && (empty($s['movement_proof']['verified']) || ($s['movement_proof']['movement']['method']['collection_kind'] === 'cash' ? 'cash' : 'bank') !== $l['cash_kind'])) { throw new \RuntimeException(); }
            $destination = $row->evidence['destination_attestation'] ?? null;
            if ($row->purpose === 'cash') {
                $movement = $s['movement_proof']['movement'];
                if (!is_array($destination) || count($destination) !== 5 || $destination['confirmed'] !== true || $destination['source_type'] !== $movement['destination_type'] || $destination['source_id'] !== $movement['destination_id'] || $destination['ledger_account_id'] !== $l['cash_account_id'] || !is_string($destination['reference']) || mb_strlen($destination['reference']) < 10 || mb_strlen($destination['reference']) > 500) { throw new \RuntimeException(); }
            } elseif ($destination !== null) { throw new \RuntimeException(); }
            if (!is_array($operation) || !is_string($operation['key'] ?? null) || !preg_match('/^[a-zA-Z0-9_.:-]{8,100}$/D', $operation['key']) || !$this->same($operation, ['key' => $operation['key'], 'action' => 'payment.match.' . $row->action, 'user_id' => $row->reviewed_by])) { throw new \RuntimeException(); }
            foreach (['source', 'ledger'] as $side) {
                if ($row->{$side . '_version_before'} < 1 || $row->{$side . '_version_after'} !== $row->{$side . '_version_before'} + 1 || (($row->{$side . '_version_before'} === 1) !== ($row->{$side . '_previous_id'} === null && $row->{$side . '_previous_hash'} === null))) { throw new \RuntimeException(); }
                foreach (['before', 'after'] as $point) { $reserved = MatchAmount::bounded($row->evidence[$side . '_reserved_' . $point]); if (D::of($reserved)->isNegative()) { throw new \RuntimeException(); } }
            }
            $request = $row->request_payload;
            if ($request['action'] !== $row->action || $request['purpose'] !== $row->purpose || $request['source_identity'] !== $row->source_identity || $request['source_version'] !== $row->source_version_before || $request['ledger_identity'] !== $row->ledger_identity || $request['ledger_version'] !== $row->ledger_version_before || $request['reason'] !== $row->reason || $request['date_difference_reason'] !== $row->date_difference_reason || $request['link_id'] !== $row->released_link_id || !$this->same($request['amount'], $row->amount) || !$this->same($request['destination_attestation'], $destination) || $request['source_hash'] !== $row->source_hash || $request['ledger_hash'] !== $row->ledger_hash) { throw new \RuntimeException(); }
        } catch (\Throwable) { throw $this->invalid(); }
    }

    private function meta(PaymentMatchEvent $row): array
    {
        return [...$row->only(['id', 'purpose', 'action', 'book_sequence', 'source_identity', 'ledger_identity', 'source_hash', 'ledger_hash', 'amount', 'currency', 'direction', 'released_link_id', 'source_version_before', 'source_version_after', 'ledger_version_before', 'ledger_version_after', 'reason', 'date_difference_reason', 'reviewed_by_name', 'integrity_hash']), 'operation_key' => $row->evidence['operation']['key'], 'destination_attestation' => $row->evidence['destination_attestation'], 'source_date' => $row->source_snapshot['date'], 'ledger_date' => $row->ledger_snapshot['date'], 'source_document_id' => $row->source_snapshot['source_document_id'], 'settlement_id' => $row->ledger_snapshot['settlement_id'], 'journal_entry_id' => $row->ledger_snapshot['journal_entry_id'], 'entry_reference' => $row->ledger_snapshot['entry_reference'], 'created_at' => $row->created_at->setTimezone('America/Caracas')->toIso8601String()];
    }

    public function endpoint(string $purpose, string $side, string $identity, bool $create = false, ?array $at = null): array
    {
        DB::assertReadSnapshot();
        $head = PaymentMatchHead::where('purpose', $purpose)->where('endpoint_key', $side . ':' . $identity)->first();
        if ($at !== null && (!is_int($at['version'] ?? null) || $at['version'] < 1 || !array_key_exists('reserved', $at) || !array_key_exists('last_id', $at) || !array_key_exists('last_hash', $at))) { throw $this->invalid(); }
        $query = fn() => PaymentMatchEvent::where('purpose', $purpose)->where($side . '_identity', $identity)->when($at !== null, fn($q) => $q->where($side . '_version_after', '<=', $at['version']));
        if ($query()->count() > self::MAX_EVENTS) { throw new ApiProblem('PAYMENT_MATCH_HISTORY_LIMIT', 'El extremo supera mil decisiones conservadas. No se utilizaron reservas parciales.', 413); }
        $state = ['version' => 1, 'reserved' => D::fraction(0), 'last_id' => null, 'last_hash' => null, 'active' => [], 'history' => []]; $last = 1; $seen = 0;
        foreach (range(0, intdiv(self::MAX_EVENTS, 25)) as $_) {
            $rows = $query()->where($side . '_version_after', '>', $last)->orderBy($side . '_version_after')->limit(25)->get();
            if ($rows->isEmpty()) { break; }
            foreach ($rows as $row) {
                $this->validateEvent($row); $seen++;
                if ($row->{$side . '_version_before'} !== $state['version'] || $row->{$side . '_previous_id'} !== $state['last_id'] || $row->{$side . '_previous_hash'} !== $state['last_hash'] || !$this->same($state['reserved'], $row->evidence[$side . '_reserved_before'])) { throw $this->invalid(); }
                if ($row->action === 'link') {
                    if ($row->released_link_id !== null || isset($state['active'][$row->id])) { throw $this->invalid(); }
                    $state['active'][$row->id] = $this->meta($row); $reserved = D::of($state['reserved'])->plus(D::of($row->amount));
                    if ($side === 'source' && $purpose === 'application') {
                        $state['active'][$row->id]['source_application_hash'] = PaymentMatchHash::applicationBasis($row->source_snapshot);
                    }
                    $capacity = $side === 'source' ? $row->source_snapshot['amount'] : $row->ledger_snapshot['amount'];
                    if ($reserved->isGreaterThan(D::of($capacity))) { throw $this->invalid(); }
                } else {
                    $old = $state['active'][$row->released_link_id] ?? null;
                    if (!$old || $old['purpose'] !== $row->purpose || $old['source_identity'] !== $row->source_identity || $old['ledger_identity'] !== $row->ledger_identity || $old['source_hash'] !== $row->source_hash || $old['ledger_hash'] !== $row->ledger_hash || !$this->same($old['amount'], $row->amount)) { throw $this->invalid(); }
                    unset($state['active'][$row->released_link_id]); $reserved = D::of($state['reserved'])->minus(D::of($row->amount));
                }
                $reserved = MatchAmount::bounded($reserved);
                if (D::of($reserved)->isNegative() || !$this->same($reserved, $row->evidence[$side . '_reserved_after'])) { throw $this->invalid(); }
                $state = [...$state, 'version' => $row->{$side . '_version_after'}, 'reserved' => $reserved, 'last_id' => $row->id, 'last_hash' => $row->integrity_hash];
                $state['history'][] = $this->meta($row); $last = $state['version'];
            }
        }
        $projection = $at ?? ($head ? ['version' => $head->version, 'last_id' => $head->head_event_id, 'last_hash' => $head->head_hash, 'reserved' => $head->reserved] : null);
        if ($seen !== $query()->count() || (!$projection && $seen) || ($projection && ($projection['version'] !== $state['version'] || $projection['last_id'] !== $state['last_id'] || $projection['last_hash'] !== $state['last_hash'] || !$this->same($projection['reserved'], $state['reserved'])))) { throw $this->invalid(); }
        if (!$head && $create && $at === null) { $head = PaymentMatchHead::create(['purpose' => $purpose, 'endpoint_key' => $side . ':' . $identity, 'version' => 1, 'reserved' => D::fraction(0)]); }
        return ['head' => $head, ...$state];
    }
}
