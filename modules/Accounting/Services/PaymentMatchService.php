<?php

namespace Modules\Accounting\Services;

use App\Models\Tenant\User;
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions, MatchAmount};
use Modules\Accounting\Models\{PaymentMatchEvent, SettlementAllocation, Settlement, OpenItem, JournalEntry, OperationResult};
use Modules\Accounting\Support\{TenantDB as DB, ReconciliationHash, PaymentMatchHash};

final class PaymentMatchService
{
    private function identity(string $kind, int $id): string
    {
        if (!in_array($kind, ['sales', 'purchases'], true) || $id < 1) { throw new ApiProblem('SOURCE_KIND_NOT_SUPPORTED', 'Selecciona un pago de ventas o compras.', 404); }
        return ($kind === 'sales' ? 'document_payments:' : 'purchase_payments:') . $id;
    }

    private function actor(int $id): User
    {
        $user = User::without('establishment')->whereKey($id)->where('active', true)->where('locked', false)->first();
        if (!$user) { throw new ApiProblem('FORBIDDEN_ACTION', 'La cuenta no puede revisar asociaciones de pagos.', 403); }
        foreach (['review', 'audit'] as $permission) { app(Permissions::class)->require($user, $permission); }
        return $user;
    }

    private function compatible(array $source, array $ledger): bool
    {
        $s = $source['snapshot']; $l = $ledger['snapshot'];
        return $source['eligible'] && $ledger['eligible'] && $s['third_party_id'] && $s['third_party_id'] === $l['third_party_id'] && in_array($s['source_document_id'], $l['source_document_ids'], true) && $s['currency'] === $l['currency'] && $s['direction'] === $l['direction'] && ($s['purpose'] !== 'cash' || ($s['movement_proof']['movement']['method']['collection_kind'] === 'cash' ? 'cash' : 'bank') === $l['cash_kind']);
    }

    private function payload(string $action, string $purpose, string $identity, int $version, array $input): array
    {
        $d = $input['destination_attestation'] ?? null;
        $attestation = $purpose === 'cash' && is_array($d) ? ['confirmed' => $d['confirmed'] ?? false, 'source_type' => $d['source_type'] ?? null, 'source_id' => $d['source_id'] ?? null, 'ledger_account_id' => $d['ledger_account_id'] ?? null, 'reference' => trim($d['reference'] ?? '')] : null;
        return ['action' => $action, 'purpose' => $purpose, 'source_identity' => $identity, 'source_version' => $version, 'source_hash' => $input['source_hash'], 'ledger_identity' => ($purpose === 'application' ? 'allocation:' : 'settlement:') . strtolower($input['ledger_id']), 'ledger_version' => (int) $input['ledger_version'], 'ledger_hash' => $input['ledger_hash'], 'amount' => MatchAmount::positive($input['amount']), 'link_id' => $input['link_id'] ?? null, 'reason' => trim($input['reason'] ?? ''), 'date_difference_reason' => trim($input['date_difference_reason'] ?? '') ?: null, 'destination_attestation' => $attestation];
    }

    private function balance(array $endpoint, array $state): array
    {
        $amount = $endpoint['snapshot']['amount'] ?? null;
        return ['version' => $state['version'], 'reserved' => $state['reserved'], 'head_ref' => ['version' => $state['version'], 'reserved' => $state['reserved'], 'last_id' => $state['last_id'], 'last_hash' => $state['last_hash']], 'available' => $amount !== null ? MatchAmount::bounded(D::of($amount)->minus(D::of($state['reserved']))) : null, 'reservation_policy' => 'unreleased_links_reserve_even_when_stale'];
    }

    public function view(string $kind, int $id, string $purpose, int $page = 1, bool $includeCandidates = true): array
    {
        $identity = $this->identity($kind, $id);
        if (!in_array($purpose, ['application', 'cash'], true)) { throw new ApiProblem('PAYMENT_MATCH_PURPOSE', 'Selecciona aplicación documental o movimiento físico.'); }
        return DB::readSnapshot(function () use ($kind, $id, $purpose, $page, $identity, $includeCandidates) {
            $book = app(PaymentMatchBook::class); $endpoints = app(PaymentMatchEndpoints::class); $state = $book->endpoint($purpose, 'source', $identity); $source = null; $sourceProblem = null;
            try { $source = $endpoints->source($kind, $id, $purpose); }
            catch (ApiProblem $problem) { if (!in_array($problem->status, [404, 409], true)) { throw $problem; } $sourceProblem = ['code' => $problem->errorCode, 'message' => $problem->getMessage()]; }
            $links = []; $valid = D::of(0);
            $applicationHash = $source && $purpose === 'application' ? PaymentMatchHash::applicationBasis($source['snapshot']) : null;
            foreach ($state['active'] as $link) {
                $frozenApplicationHash = $link['source_application_hash'] ?? null;
                unset($link['source_application_hash']);
                $sameSource = $source && $source['hash'] === $link['source_hash'];
                $sameApplication = !$sameSource && $applicationHash !== null && $applicationHash === $frozenApplicationHash;
                $current = null; $status = 'unverifiable'; $peerState = $book->endpoint($purpose, 'ledger', $link['ledger_identity']);
                if (!isset($peerState['active'][$link['id']])) { throw $book->invalid(); }
                try {
                    $current = $endpoints->ledger($purpose, substr($link['ledger_identity'], strpos($link['ledger_identity'], ':') + 1));
                    $status = $source && $this->compatible($source, $current) && ($sameSource || $sameApplication) && $current['hash'] === $link['ledger_hash'] ? 'valid' : 'stale';
                } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|ApiProblem $problem) {
                    if ($problem instanceof ApiProblem && $problem->errorCode === 'PAYMENT_MATCH_INTEGRITY') { throw $problem; }
                }
                if ($status === 'valid') { $valid = $valid->plus(D::of($link['amount'])); }
                $links[] = [...$link, 'status' => $status, 'source_current_hash' => $source['hash'] ?? null, 'ledger_current_hash' => $current['hash'] ?? null, 'ledger_version' => $peerState['version'], 'ledger_head_ref' => ['version' => $peerState['version'], 'reserved' => $peerState['reserved'], 'last_id' => $peerState['last_id'], 'last_hash' => $peerState['last_hash']], 'ledger_issues' => $current['issues'] ?? ['ledger_unavailable']];
                if ($status === 'valid' && $sameApplication) { $links[array_key_last($links)]['source_application_hash'] = $applicationHash; }
                if ($kind === 'sales' && $purpose === 'application' && $status === 'stale' && $source && $current) {
                    $comparison = app(PaymentApplicationReversal::class)->compare($link, $source, $current);
                    if ($comparison !== null) { $links[array_key_last($links)]['application_reversal'] = $comparison; }
                }
            }
            $candidates = []; $last = 1;
            if ($includeCandidates && $source && $source['snapshot']['source_document_id']) {
                $items = OpenItem::where('source_document_id', $source['snapshot']['source_document_id'])->select('id');
                $allocations = SettlementAllocation::whereIn('open_item_id', $items)->whereNull('reversal_entry_id')
                    ->whereIn('journal_entry_id', JournalEntry::forSabPaymentReconciliation()->select('id'))
                    ->select($purpose === 'application' ? 'id' : 'journal_entry_id');
                $query = $purpose === 'application' ? SettlementAllocation::whereIn('id', $allocations) : Settlement::whereIn('journal_entry_id', $allocations);
                $paginator = $query->orderBy('id')->paginate(20, ['id'], 'page', $page); $last = $paginator->lastPage();
                foreach ($paginator->items() as $candidate) {
                    $ledger = $endpoints->ledger($purpose, $candidate->id); $peer = $book->endpoint($purpose, 'ledger', $ledger['snapshot']['identity']);
                    $candidates[] = ['id' => $candidate->id, 'identity' => $ledger['snapshot']['identity'], 'hash' => $ledger['hash'], 'eligible' => $this->compatible($source, $ledger), 'issues' => $ledger['issues'], ...\Illuminate\Support\Arr::only($ledger['snapshot'], ['entry_reference', 'journal_entry_id', 'settlement_id', 'currency', 'direction', 'date', 'amount', 'cash_kind', 'cash_account_id', 'cash_account_code', 'cash_account_name']), ...$this->balance($ledger, $peer)];
                }
            }
            return ['company_id' => app(CompanyContext::class)->id(), 'purpose' => $purpose, 'source_identity' => $identity, 'source' => $source, 'source_problem' => $sourceProblem, ...$this->balance($source ?? [], $state), 'verified_linked' => MatchAmount::bounded($valid), 'unverified_reserved' => MatchAmount::bounded(D::of($state['reserved'])->minus($valid)), 'links' => $links, 'history' => array_reverse($state['history']), 'candidates' => $candidates, 'page' => $page, 'last_page' => $last, 'comparison_complete' => false, 'state_basis' => 'current_state_at_read; no continuous native event history is asserted'];
        });
    }

    public function decide(string $kind, int $id, string $purpose, int $version, string $action, array $input, int $user, ?string $key): array
    {
        if (DB::transactionLevel() !== 0) { throw new ApiProblem('RECONCILIATION_ROOT_TRANSACTION_REQUIRED', 'La revisión debe bloquear el libro antes de establecer su vista consistente.', 409); }
        $identity = $this->identity($kind, $id);
        if (!in_array($purpose, ['application', 'cash'], true) || !in_array($action, ['link', 'unlink'], true) || $version < 1) { throw new ApiProblem('PAYMENT_MATCH_INPUT', 'Selecciona una operación, ámbito y versión válidos.'); }
        $payload = $this->payload($action, $purpose, $identity, $version, $input);
        if (mb_strlen($payload['reason']) < 10 || mb_strlen($payload['reason']) > 2000 || mb_strlen($payload['date_difference_reason'] ?? '') > 2000) { throw new ApiProblem('PAYMENT_MATCH_REASON', 'Explica la asociación o desvinculación entre 10 y 2000 caracteres.'); }
        return DB::transaction(function () use ($kind, $id, $purpose, $identity, $version, $action, $input, $payload, $user, $key) {
            $locked = DB::table('accounting_companies')->where('organization_id', app(CompanyContext::class)->organizationId())->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            if (!$locked) { throw new ApiProblem('RECONCILIATION_BOOK_UNAVAILABLE', 'El libro no está disponible.', 404); }
            $actor = $this->actor($user);
            return app(OperationService::class)->execute($user, 'payment.match.' . $action, $key, $payload, function () use ($kind, $id, $purpose, $identity, $version, $action, $input, $payload, $user, $actor, $key, $locked) {
                $book = app(PaymentMatchBook::class); $endpoints = app(PaymentMatchEndpoints::class);
                $purchase = null;
                $released = null;
                if ($kind === 'purchases') {
                    if ($action === 'link') {
                        $parent = DB::table('purchase_payments')->where('id', $id)->value('purchase_id');
                        if (!$parent) { throw new ApiProblem('SOURCE_PAYMENT_NOT_FOUND', 'El pago ya no está disponible en SAB.', 404); }
                        $purchase = (int) $parent;
                    } else {
                        $released = PaymentMatchEvent::findOrFail($payload['link_id']);
                        $book->validateEvent($released);
                        if ($released->action !== 'link' || $released->source_identity !== $identity ||
                            !preg_match('/^purchases:([1-9][0-9]{0,9})$/D', $released->source_snapshot['document_source_id'] ?? '', $match)) {
                            throw new ApiProblem('PAYMENT_MATCH_RELEASE_CHANGED', 'La asociación no coincide con esta revisión.', 409);
                        }
                        $purchase = (int) $match[1];
                    }
                    app(PurchaseClaimMutex::class)->native([$purchase]);
                }
                $sourceState = $book->endpoint($purpose, 'source', $identity, true); $ledgerState = $book->endpoint($purpose, 'ledger', $payload['ledger_identity'], true);
                if ($sourceState['version'] !== $version || $ledgerState['version'] !== $payload['ledger_version']) { throw new ApiProblem('VERSION_CONFLICT', 'Las asociaciones cambiaron. Conserva el motivo y revisa ambas reservas.', 412); }
                if (count($sourceState['history']) >= PaymentMatchBook::MAX_EVENTS || count($ledgerState['history']) >= PaymentMatchBook::MAX_EVENTS) { throw new ApiProblem('PAYMENT_MATCH_HISTORY_LIMIT', 'Uno de los extremos conserva mil decisiones y no admite otra sin revisar su alcance.', 409); }
                if ($action === 'link') {
                    $source = $endpoints->source($kind, $id, $purpose, true, $purchase); $ledger = $endpoints->ledger($purpose, $input['ledger_id'], true);
                    app(IgtfReceiptAccounting::class)->validateMatch($kind, $id, $purpose, $ledger['snapshot']);
                    $settings = json_decode($locked->settings ?? '{}', true, 512, JSON_THROW_ON_ERROR);
                    if ((string) ($settings['source_company_id'] ?? '') !== $source['snapshot']['source_company_id'] || preg_replace('/[^A-Z0-9]/', '', strtoupper($locked->tax_id)) !== preg_replace('/[^A-Z0-9]/', '', strtoupper($source['snapshot']['source_tax_id']))) { throw new ApiProblem('SOURCE_BINDING_CHANGED', 'El vínculo de SAB cambió. Consulta de nuevo antes de asociar.', 409); }
                    if (!$this->compatible($source, $ledger) || $source['hash'] !== $payload['source_hash'] || $ledger['hash'] !== $payload['ledger_hash']) { throw new ApiProblem('PAYMENT_MATCH_BASIS_CHANGED', 'Revisa documento, tercero, dirección, moneda, vigencia y evidencia de ambos extremos.', 409, ['source_issues' => $source['issues'], 'ledger_issues' => $ledger['issues']]); }
                    if ($purpose === 'cash') {
                        $d = $payload['destination_attestation']; $movement = $source['snapshot']['movement_proof']['movement'];
                        if (!$d || $d['confirmed'] !== true || $d['source_type'] !== $movement['destination_type'] || $d['source_id'] !== $movement['destination_id'] || $d['ledger_account_id'] !== $ledger['snapshot']['cash_account_id'] || mb_strlen($d['reference']) < 10 || mb_strlen($d['reference']) > 500) { throw new ApiProblem('PAYMENT_MATCH_DESTINATION_REVIEW', 'Confirma y documenta la correspondencia entre este destino de SAB y esta cuenta contable. Coincidir en ser banco o caja no acredita el mismo destino.'); }
                    }
                    if ($source['snapshot']['date'] !== $ledger['snapshot']['date'] && mb_strlen($payload['date_difference_reason'] ?? '') < 10) { throw new ApiProblem('PAYMENT_MATCH_DATE_REASON', 'Documenta por qué difieren la fecha del pago y la fecha contable.'); }
                    $sourceAfter = D::of($sourceState['reserved'])->plus(D::of($payload['amount'])); $ledgerAfter = D::of($ledgerState['reserved'])->plus(D::of($payload['amount']));
                    if ($sourceAfter->isGreaterThan(D::of($source['snapshot']['amount'])) || $ledgerAfter->isGreaterThan(D::of($ledger['snapshot']['amount']))) { throw new ApiProblem('PAYMENT_MATCH_OVER_ALLOCATION', 'La fracción supera la capacidad disponible en el pago o en el libro. Las reservas no verificables también se conservan.', 409); }
                } else {
                    $released ??= PaymentMatchEvent::findOrFail($payload['link_id']); $book->validateEvent($released);
                    if ($released->action !== 'link' || !isset($sourceState['active'][$released->id], $ledgerState['active'][$released->id]) || $released->purpose !== $purpose || $released->source_identity !== $identity || $released->ledger_identity !== $payload['ledger_identity'] || $released->source_hash !== $payload['source_hash'] || $released->ledger_hash !== $payload['ledger_hash'] || ReconciliationHash::content($released->amount) !== ReconciliationHash::content($payload['amount']) || $released->date_difference_reason !== $payload['date_difference_reason'] || ReconciliationHash::content($released->evidence['destination_attestation']) !== ReconciliationHash::content($payload['destination_attestation'])) { throw new ApiProblem('PAYMENT_MATCH_RELEASE_CHANGED', 'La asociación ya fue desvinculada o no coincide con esta revisión.', 409); }
                    $source = ['snapshot' => $released->source_snapshot, 'hash' => $released->source_hash]; $ledger = ['snapshot' => $released->ledger_snapshot, 'hash' => $released->ledger_hash];
                    $sourceAfter = D::of($sourceState['reserved'])->minus(D::of($released->amount)); $ledgerAfter = D::of($ledgerState['reserved'])->minus(D::of($released->amount));
                }
                $now = now('America/Caracas')->toDateTimeString(); $context = app(CompanyContext::class);
                $row = new PaymentMatchEvent(['id' => (string) Str::uuid(), 'book_sequence' => (int) PaymentMatchEvent::max('book_sequence') + 1, 'purpose' => $purpose, 'action' => $action, 'source_identity' => $identity, 'ledger_identity' => $payload['ledger_identity'], 'currency' => $source['snapshot']['currency'], 'direction' => $source['snapshot']['direction'], 'source_version_before' => $version, 'source_version_after' => $version + 1, 'ledger_version_before' => $ledgerState['version'], 'ledger_version_after' => $ledgerState['version'] + 1, 'released_link_id' => $released?->id, 'source_previous_id' => $sourceState['last_id'], 'ledger_previous_id' => $ledgerState['last_id'], 'source_previous_hash' => $sourceState['last_hash'], 'ledger_previous_hash' => $ledgerState['last_hash'], 'amount' => $payload['amount'], 'source_snapshot' => $source['snapshot'], 'ledger_snapshot' => $ledger['snapshot'], 'source_hash' => $source['hash'], 'ledger_hash' => $ledger['hash'], 'reason' => $payload['reason'], 'date_difference_reason' => $payload['date_difference_reason'], 'reviewed_by' => $user, 'reviewed_by_name' => $actor->name, 'request_payload' => $payload, 'evidence' => ['operation' => ['key' => $key, 'action' => 'payment.match.' . $action, 'user_id' => $user], 'source_reserved_before' => $sourceState['reserved'], 'source_reserved_after' => MatchAmount::bounded($sourceAfter), 'ledger_reserved_before' => $ledgerState['reserved'], 'ledger_reserved_after' => MatchAmount::bounded($ledgerAfter), 'no_financial_posting' => true, 'destination_attestation' => $payload['destination_attestation'], 'destination_relation' => $purpose === 'cash' ? 'explicit_per_link_reviewer_attestation' : null, 'reservation_policy' => 'stale_links_reserve_until_explicit_release'], 'created_at' => $now, 'updated_at' => $now]);
                $row->forceFill(['organization_id' => $context->organizationId(), 'company_id' => $context->id()]);
                if (strlen(json_encode($row->getAttributes(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > 512 * 1024) { throw new ApiProblem('PAYMENT_MATCH_EVIDENCE_TOO_LARGE', 'La evidencia supera 512 KiB. No se guardó una asociación parcial.', 413); }
                $row->integrity_hash = PaymentMatchHash::digest($row->getAttributes()); $row->save();
                foreach (['source' => $sourceState, 'ledger' => $ledgerState] as $side => $state) { $head = $state['head']; $head->fill(['version' => $row->{$side . '_version_after'}, 'head_event_id' => $row->id, 'head_hash' => $row->integrity_hash, 'reserved' => $row->evidence[$side . '_reserved_after']]); $head->save(); }
                $book->endpoint($purpose, 'source', $identity); $book->endpoint($purpose, 'ledger', $payload['ledger_identity']);
                app(AuditService::class)->record($user, 'payment.match_' . $action, 'payment_match_event', $row->id, ['integrity_hash' => $row->integrity_hash, 'purpose' => $purpose, 'source_identity' => $identity, 'ledger_identity' => $payload['ledger_identity'], 'amount' => $row->amount, 'reason' => $row->reason, 'released_link_id' => $row->released_link_id, 'no_financial_posting' => true]);
                return $this->receipt($row);
            });
        }, 5);
    }

    private function receipt(PaymentMatchEvent $row): array
    {
        return ['company_id' => $row->company_id, 'event_id' => $row->id, 'integrity_hash' => $row->integrity_hash, 'operation_key' => $row->evidence['operation']['key'], 'action' => $row->action, 'purpose' => $row->purpose, 'source_identity' => $row->source_identity, 'ledger_identity' => $row->ledger_identity, 'source_version_after' => $row->source_version_after, 'ledger_version_after' => $row->ledger_version_after, 'link_id' => $row->released_link_id ?? $row->id];
    }

    public function confirmedOperationResult(OperationResult $operation): array
    {
        try {
            $row = is_string($operation->result['event_id'] ?? null) ? PaymentMatchEvent::find($operation->result['event_id']) : null;
            if (!$row || $operation->state !== 'confirmed' || $operation->action !== 'payment.match.' . $row->action || (int) $operation->user_id !== $row->reviewed_by || $operation->operation_key !== $row->evidence['operation']['key']) { throw new \RuntimeException(); }
            $book = app(PaymentMatchBook::class); $book->validateEvent($row);
            $source = $book->endpoint($row->purpose, 'source', $row->source_identity); $ledger = $book->endpoint($row->purpose, 'ledger', $row->ledger_identity);
            if (!in_array($row->id, array_column($source['history'], 'id'), true) || !in_array($row->id, array_column($ledger['history'], 'id'), true)) { throw new \RuntimeException(); }
            $input = [...$row->request_payload, 'ledger_id' => substr($row->ledger_identity, strpos($row->ledger_identity, ':') + 1)];
            $payload = $this->payload($row->action, $row->purpose, $row->source_identity, $row->source_version_before, $input);
            if (!hash_equals($operation->content_hash, hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))) || ReconciliationHash::content($payload) !== ReconciliationHash::content($operation->request_payload) || ReconciliationHash::content($this->receipt($row)) !== ReconciliationHash::content($operation->result)) { throw new \RuntimeException(); }
            return $this->receipt($row);
        } catch (\Throwable) { throw app(PaymentMatchBook::class)->invalid(); }
    }
}
