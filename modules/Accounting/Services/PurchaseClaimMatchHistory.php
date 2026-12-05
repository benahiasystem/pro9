<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, MatchAmount};
use Modules\Accounting\Models\PaymentMatchEvent;
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash as H};

/** Internal integrity reads of another book; never grants or changes its permissions/context. */
final class PurchaseClaimMatchHistory
{
    private array $cache = [];
    private int $bytes = 0;

    public function reset(): void { $this->cache = []; $this->bytes = 0; }
    public function invalid(): ApiProblem { return new ApiProblem('PURCHASE_CLAIM_PRIOR_HISTORY', 'No se pudo comprobar el historial anterior de esta compra. Revisa sus antecedentes antes de acreditar.', 409); }

    public function endpoint(string $organization, string $company, string $purpose, string $side, string $identity): array
    {
        DB::assertReadSnapshot(); $key = implode('|', [$organization, $company, $purpose, $side, $identity]);
        if (isset($this->cache[$key])) { return $this->cache[$key]; }
        if (!in_array($purpose, ['application', 'cash'], true) || !in_array($side, ['source', 'ledger'], true) || count($this->cache) >= 2000) { throw $this->invalid(); }
        $query = fn() => DB::table('accounting_payment_match_events')->where('organization_id', $organization)->where('company_id', $company)->where('purpose', $purpose)->where($side . '_identity', $identity);
        $meta = $query()->selectRaw('id, OCTET_LENGTH(CAST(source_snapshot AS text))+OCTET_LENGTH(CAST(ledger_snapshot AS text))+OCTET_LENGTH(CAST(evidence AS text))+OCTET_LENGTH(CAST(request_payload AS text))+OCTET_LENGTH(CAST(amount AS text)) AS payload_bytes')->orderBy($side . '_version_after')->limit(PaymentMatchBook::MAX_EVENTS + 1)->lockForUpdate()->get();
        $this->bytes += (int) $meta->sum('payload_bytes');
        if ($meta->count() > PaymentMatchBook::MAX_EVENTS || $this->bytes > 20 * 1024 * 1024) { throw new ApiProblem('PURCHASE_CLAIM_TRANSFER_SCOPE', 'El historial anterior supera el alcance verificable de esta revisión. No se acreditó parcialmente.', 413); }
        $head = DB::table('accounting_payment_match_heads')->where('organization_id', $organization)->where('company_id', $company)->where('purpose', $purpose)->where('endpoint_key', $side . ':' . $identity)->lockForUpdate()->first();
        $state = ['version' => 1, 'reserved' => D::fraction(0), 'last_id' => null, 'last_hash' => null, 'active' => [], 'seen' => [], 'references' => []];
        foreach ($query()->orderBy($side . '_version_after')->limit(PaymentMatchBook::MAX_EVENTS + 1)->lockForUpdate()->get() as $record) {
            $row = new PaymentMatchEvent(); $row->setRawAttributes((array) $record, true);
            try { app(PaymentMatchBook::class)->validateEvent($row); } catch (\Throwable) { throw $this->invalid(); }
            if ($row->{$side . '_version_before'} !== $state['version'] || $row->{$side . '_previous_id'} !== $state['last_id'] || $row->{$side . '_previous_hash'} !== $state['last_hash'] || H::content($row->evidence[$side . '_reserved_before']) !== H::content($state['reserved'])) { throw $this->invalid(); }
            $ref = $row->only(['purpose', 'source_identity', 'ledger_identity', 'source_hash', 'ledger_hash', 'amount']);
            if ($row->action === 'link') {
                if ($row->released_link_id !== null || isset($state['active'][$row->id])) { throw $this->invalid(); }
                $state['active'][$row->id] = $ref; $after = D::of($state['reserved'])->plus(D::of($row->amount));
                if ($after->isGreaterThan(D::of(($side === 'source' ? $row->source_snapshot : $row->ledger_snapshot)['amount']))) { throw $this->invalid(); }
            } else {
                if (!isset($state['active'][$row->released_link_id]) || H::content($state['active'][$row->released_link_id]) !== H::content($ref)) { throw $this->invalid(); }
                unset($state['active'][$row->released_link_id]); $after = D::of($state['reserved'])->minus(D::of($row->amount));
            }
            if ($after->isNegative() || H::content(MatchAmount::bounded($after)) !== H::content($row->evidence[$side . '_reserved_after'])) { throw $this->invalid(); }
            $state['version']++; $state['reserved'] = MatchAmount::bounded($after); $state['last_id'] = $row->id; $state['last_hash'] = $row->integrity_hash; $state['seen'][$row->id] = true;
            $state['references'][$row->id] = ['native_identity' => $row->source_snapshot['document_source_id'] ?? null, 'source_kind' => $row->source_snapshot['source_kind'] ?? null];
        }
        if (count($state['seen']) !== $meta->count() || !$head && $meta->count() || $head && ((int) $head->version !== $state['version'] || $head->head_event_id !== $state['last_id'] || $head->head_hash !== $state['last_hash'] || H::content(json_decode($head->reserved, true, 512, JSON_THROW_ON_ERROR)) !== H::content($state['reserved']))) { throw $this->invalid(); }
        return $this->cache[$key] = $state;
    }
}
