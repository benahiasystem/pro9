<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact, NativeDocumentAttribution, OpenItemNature};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, ThirdParty};

use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash, TenantDB as DB};

/** Builds the balanced effect from an independently verified SAB cash movement. */
final class CommercialAdvanceAccounting
{
    public function preview(string $identity): array
    {
        return DB::readSnapshot(function () use ($identity) {
            $receipt = app(ReconciliationDataset::class)->commercialAdvanceReceipt($identity);
            $number = DB::table('persons')->where('id', $receipt['current']['attribution']['customer_id'])->value('number');
            return [...$receipt, 'source_hash' => ReconciliationHash::content($receipt), 'customer_number' => $number];
        });
    }

    public function prepare(string $identity, string $cash, string $auxiliary, string $party, int $user, ?string $sourceHash = null): JournalEntry
    {
        return DB::transaction(function () use ($identity, $cash, $auxiliary, $party, $user, $sourceHash) {
            $book = app(CompanyContext::class);
            DB::table('accounting_companies')->where('id', $book->id())->lockForUpdate()->first();
            $effect = $this->verifiedPlan($identity, $cash, $auxiliary, $party, $sourceHash);
            // The current native payment row is locked before consulting the
            // reservation, even when two books have the same SAB binding.
            $reserved = DB::table('accounting_journal_entries')
                ->where('metadata->financial_effect->kind', 'commercial_advance')
                ->where('metadata->financial_effect->source_identity', $identity)
                ->lockForUpdate()->first(['id', 'company_id', 'organization_id']);
            if ($reserved) {
                if ($reserved->company_id === $book->id() && $reserved->organization_id === $book->organizationId()) {
                    $entry = JournalEntry::findOrFail($reserved->id);
                    if ($this->matches($entry->metadata['financial_effect'], $effect)) { return $entry; }
                }
                throw new ApiProblem('COMMERCIAL_ADVANCE_ALREADY_RESERVED', 'Este movimiento ya tiene una propuesta de anticipo.', 409);
            }
            return app(EntryService::class)->create([
                'accounting_date' => $effect['accounting_date'], 'concept' => 'Anticipo de cliente · ' . $identity,
                'lines' => $effect['lines'], 'metadata' => ['financial_effect' => $effect],
            ], $user);
        }, 5);
    }

    private function verifiedPlan(string $identity, string $cash, string $auxiliary, string $party, ?string $sourceHash = null): array
    {
        $receipt = app(ReconciliationDataset::class)->commercialAdvanceReceipt($identity, lock: true);
        if ($sourceHash !== null && !hash_equals(ReconciliationHash::content($receipt), $sourceHash)) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_SOURCE_CHANGED', 'El cobro cambió desde la consulta. Revisa el movimiento vigente en SAB.', 409);
        }
        $authority = $receipt['current']['attribution'];
        $customer = DB::table('persons')->where('id', $authority['customer_id'])->lockForUpdate()->first(['number']);
        $thirdParty = ThirdParty::whereKey($party)->lockForUpdate()->firstOrFail();
        if (!$customer || !is_string($customer->number) || trim($customer->number) === '' ||
            strtoupper(trim($customer->number)) !== strtoupper(trim((string) $thirdParty->tax_id))) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_CUSTOMER_MISMATCH', 'El tercero debe corresponder al cliente del cobro registrado en SAB.', 409);
        }
        return [...$this->plan($receipt, Account::findOrFail($cash), Account::findOrFail($auxiliary), $thirdParty),
            'source_attribution' => $authority, 'customer_number' => $customer->number];
    }

    private function matches(array $left, array $right): bool
    {
        return hash_equals(ReconciliationHash::content($left), ReconciliationHash::content($right));
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        $plan = $this->verifiedPlan($effect['source_identity'], $effect['lines'][0]['account_id'],
            $effect['new_item']['account_id'], $effect['new_item']['third_party_id']);
        if ($entry->accounting_date->toDateString() !== $plan['accounting_date'] || !$this->matches($effect, $plan)) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_SOURCE_CHANGED', 'La fecha o la evidencia del cobro cambió. Revisa el anticipo.', 409);
        }
    }

    public function validateReversal(JournalEntry $entry, string $date): void
    {
        $effect = $entry->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'commercial_advance') { return; }
        $reversedOn = $this->nativeReversalDate($effect, lock: true);
        if ($reversedOn === null) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_REVERSAL_UNVERIFIED', 'SAB debe conservar un reverso verificable del mismo cobro comercial.', 409);
        }
        if ($date < $reversedOn || $date < $entry->accounting_date->toDateString() ||
            $date > now('America/Caracas')->toDateString()) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_REVERSAL_DATE', 'Fecha el reverso desde el registro de reversión en SAB y hasta hoy.');
        }
        $item = OpenItem::where('origin_entry_id', $entry->id)->lockForUpdate()->sole();
        app(SettlementService::class)->validateItemDate($item, $date);
        if (!Exact::of($item->remaining_original, 12)->isEqualTo($item->original_amount) ||
            !Exact::of($item->remaining_book)->isEqualTo($item->book_amount)) {
            throw new ApiProblem('SETTLED_SOURCE', 'Revierte primero la aplicación del anticipo.');
        }
    }

    public function nativeReversalDate(array $effect, bool $lock = false): ?string
    {
        [$table, $paymentId] = explode(':', $effect['source_identity'], 2);
        $type = match ($table) {
            'quotation_payments' => \Modules\Sale\Models\QuotationPayment::class,
            'technical_service_payments' => \Modules\Sale\Models\TechnicalServicePayment::class,
        };
        $frozen = $effect['source_movement'];
        $authority = $effect['source_attribution'];
        if ($lock) { DB::table($table)->where('id', $paymentId)->lockForUpdate()->first(['id']); }
        $rows = DB::table('global_payments')->where('payment_type', $type)->where('payment_id', $paymentId)
            ->when($lock, fn($query) => $query->lockForUpdate())->limit(2)->get();
        $context = json_decode($rows->first()?->report_context ?? '', true);
        $origin = $context['commercial_origin'] ?? [];
        $proof = NativePaymentMovement::inspect($rows->all(), 'sales', $context['method']['id'] ?? null,
            $frozen['currency'], $frozen['date']);
        $movement = $proof['movement'];
        if ($proof['state'] !== 'reversed' || ($origin['version'] ?? null) !== 1 ||
            ($origin['payment_id'] ?? null) !== $paymentId ||
            ($origin['company_id'] ?? null) !== $authority['company_id'] ||
            ($origin['customer_id'] ?? null) !== $authority['customer_id'] ||
            NativeDocumentAttribution::canonicalTaxId($origin['issuer_rif'] ?? null) !== $authority['issuer_rif'] ||
            $movement['id'] !== $frozen['id'] || $movement['destination_id'] !== $frozen['destination_id'] ||
            $movement['destination_type'] !== $frozen['destination_type'] ||
            !NativePaymentMovement::reversalMatches($movement, $frozen['amount'], D::fraction(0))) {
            return null;
        }
        return substr($movement['reversal']['date'], 0, 10);
    }

    public function apply(JournalEntry $entry, array $effect): void
    {
        $item = $effect['new_item'];
        OpenItem::create([...$item, 'origin_entry_id' => $entry->id, 'remaining_original' => $item['original_amount'],
            'remaining_book' => $item['book_amount'], 'evidence_reference' => $effect['source_identity']]);
    }

    public function createdAdvance(OpenItem $item): bool
    {
        if ($item->nature !== OpenItemNature::ADVANCE || !$item->origin_entry_id) { return false; }
        $entry = JournalEntry::find($item->origin_entry_id);
        $effect = $entry?->metadata['financial_effect'] ?? [];
        return $entry?->posted_at && ($effect['kind'] ?? null) === 'commercial_advance' &&
            $item->reference === ($effect['source_identity'] ?? null) &&
            $item->third_party_id === ($effect['new_item']['third_party_id'] ?? null) &&
            $item->account_id === ($effect['new_item']['account_id'] ?? null);
    }

    public function plan(array $receipt, Account $cash, Account $auxiliary, ThirdParty $party): array
    {
        $movement = $receipt['current']['movement'] ?? null;
        $identity = $receipt['identity'] ?? '';
        if (($receipt['kind'] ?? null) !== 'source_commercial_receipt' ||
            !preg_match('/^(quotation_payments|technical_service_payments):[1-9][0-9]*$/D', $identity) ||
            ($receipt['current']['state'] ?? null) !== 'active' || ($movement['direction'] ?? null) !== 'income' ||
            !empty($movement['reversed_on'])) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_SOURCE_UNVERIFIED', 'El cobro comercial requiere un movimiento vigente y verificado de SAB.', 409);
        }
        $cashKind = match ($movement['kind'] ?? null) {
            'cash' => 'cash',
            'account' => 'bank',
            default => null,
        };
        if (!$cashKind || !$cash->active || !$cash->posting || $cash->auxiliary !== $cashKind ||
            !$auxiliary->active || !$auxiliary->posting || $auxiliary->auxiliary !== 'receivable' ||
            !$party->active || !in_array($party->kind, ['customer', 'both'], true)) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_ACCOUNTS', 'Selecciona el cliente y las cuentas activas que correspondan al destino y al auxiliar.');
        }
        $currency = $movement['currency'];
        if (!in_array($currency, ['VES', 'USD'], true)) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_CURRENCY', 'El movimiento debe conservar una moneda admitida.');
        }
        $original = (string) D::of($movement['amount'])->toScale(12);
        $observedRate = $receipt['current']['exchange_rate'] ?? null;
        if ($currency === 'USD' && $observedRate === null) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_RATE_REQUIRED', 'El cobro en USD debe conservar la tasa registrada en SAB.');
        }
        $rate = FinancialEffects::rate($currency === 'VES' ? '1' : (string) D::of($observedRate)->toScale(12));
        $book = Exact::convert($original, $rate);
        if (!Exact::of($original, 12)->isPositive() || !Exact::of($book)->isPositive()) {
            throw new ApiProblem('COMMERCIAL_ADVANCE_AMOUNT', 'El movimiento debe tener un importe positivo representable en VES.');
        }
        return [
            'kind' => 'commercial_advance',
            'source_identity' => $identity,
            'source_movement' => $movement,
            'accounting_date' => $movement['date'],
            'lines' => [
                FinancialEffects::line($cash->id, $party->id, $book, true, 'Ingreso de caja o banco por anticipo de cliente.', $currency, $original, $rate, $identity),
                FinancialEffects::line($auxiliary->id, $party->id, $book, false, 'Anticipo recibido pendiente de aplicar.', $currency, $original, $rate, $identity),
            ],
            'new_item' => [
                'third_party_id' => $party->id, 'account_id' => $auxiliary->id, 'side' => 'receivable',
                'nature' => OpenItemNature::ADVANCE, 'is_opening' => false, 'reference' => $identity,
                'issue_date' => $movement['date'], 'currency' => $currency, 'original_amount' => $original, 'book_amount' => $book,
            ],
        ];
    }
}
