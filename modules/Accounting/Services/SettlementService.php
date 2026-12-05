<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact, OpenItemNature};
use Modules\Accounting\Models\{Account, ThirdParty, OpenItem, Settlement, SettlementAllocation, JournalEntry};
use Modules\Accounting\Support\TenantDB as DB;
final class SettlementService
{
    public function prepare(array $input, int $user, ?int $version = null, ?array $igtf = null, ?array $nativeRefund = null, ?array $ordinaryChange = null): JournalEntry
    {
        return DB::transaction(function () use ($input, $user, $version, $igtf, $nativeRefund, $ordinaryChange) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $direction = $input['direction'];
            $compensation = $direction === 'compensation';
            $refund = in_array($direction, Settlement::REFUNDS, true);
            $side = match ($direction) {
                'receipt', 'refund_receivable' => 'receivable',
                'payment', 'refund_payable' => 'payable',
                'compensation' => $input['side'] ?? null,
                default => null,
            };
            $applications = $input['applications'];
            if (!in_array($side, ['receivable', 'payable'], true) ||
                $compensation && count($applications) !== 2 || $refund && count($applications) !== 1) {
                throw new ApiProblem('SETTLEMENT_APPLICATION_COUNT', 'Selecciona una deuda y un saldo del mismo auxiliar para compensar, o un saldo para devolver.');
            }
            $date = $input['accounting_date'];
            if (in_array($direction, Settlement::BALANCE_ADJUSTMENTS, true)) { $this->validateEffectiveDate($date); }
            $bankDebit = in_array($direction, ['receipt', 'refund_payable'], true);
            $cash = null;
            $party = ThirdParty::whereKey($input['third_party_id'])->where('active', true)->firstOrFail();
            $rate = FinancialEffects::rate($input['exchange_rate']);
            if ($input['currency'] === 'VES' && !BigDecimal::of($rate)->isEqualTo(1)) {
                throw new ApiProblem('VES_RATE_REQUIRED', 'Una liquidación en VES utiliza tasa uno.');
            }
            $original = $cashBook = null;
            if (!$compensation) {
                $cash = Account::findOrFail($input['cash_account_id']);
                if (!$cash->active || !$cash->posting || !in_array($cash->auxiliary, ['cash', 'bank'], true)) {
                    throw new ApiProblem('CASH_ACCOUNT_REQUIRED', 'Selecciona una cuenta activa de caja o banco.');
                }
                $original = Exact::of($input['amount'], 12);
                if (!$original->isPositive()) {
                    throw new ApiProblem('POSITIVE_SETTLEMENT_REQUIRED', 'El importe del movimiento de caja o banco debe ser positivo.');
                }
                $cashBook = Exact::convert((string) $original, $rate);
                if (!BigDecimal::of($cashBook)->isPositive()) {
                    throw new ApiProblem('SETTLEMENT_PRECISION', 'El movimiento de caja o banco debe tener un importe representable en el libro VES.');
                }
            }
            $reference = trim($input['reference']);
            $key = hash('sha256', $direction . '|' . ($cash?->id ?? $side . '|' . $party->id) . '|' . $date . '|' . mb_strtoupper($reference));
            $sourceClaim = match (true) {
                $igtf !== null => ['igtf' => $igtf],
                $nativeRefund !== null => ['native_refund' => $nativeRefund],
                $ordinaryChange !== null => ['ordinary_change' => $ordinaryChange],
                default => [],
            };
            if (($igtf && Settlement::where('ordinary_change_payment_id', $igtf['source']['payment_id'])->exists()) ||
                ($ordinaryChange && Settlement::where('igtf_parent_id', $ordinaryChange['source']['payment']['id'])->exists())) {
                throw new ApiProblem('SETTLEMENT_SOURCE_ALREADY_RESERVED', 'El cobro ya tiene una liquidación en otro flujo.', 409);
            }
            $hash = $sourceClaim ? \Modules\Accounting\Support\ReconciliationHash::content([
                'input' => array_diff_key($input, ['entry_id' => null]), ...$sourceClaim,
            ]) : hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            app(PurchaseClaimMutex::class)->items(array_column($input['applications'], 'open_item_id'));
            [$claimColumn, $claimId] = match (true) {
                $igtf !== null => ['igtf_parent_id', $igtf['source']['payment_id']],
                $nativeRefund !== null => ['native_refund_id', $nativeRefund['source']['id']],
                $ordinaryChange !== null => ['ordinary_change_payment_id', $ordinaryChange['source']['payment']['id']],
                default => ['active_key', $key],
            };
            $record = !empty($input['entry_id']) ? Settlement::where('journal_entry_id', $input['entry_id'])->lockForUpdate()->firstOrFail() :
                Settlement::where($claimColumn, $claimId)->lockForUpdate()->first();
            if ($record && ((string) $record->igtf_parent_id !== (string) ($igtf['source']['payment_id'] ?? '') ||
                (string) $record->native_refund_id !== (string) ($nativeRefund['source']['id'] ?? '') ||
                (string) $record->ordinary_change_payment_id !== (string) ($ordinaryChange['source']['payment']['id'] ?? ''))) {
                throw new ApiProblem('SETTLEMENT_SOURCE_IDENTITY', 'Regenera el comprobante desde su mismo flujo y operación de origen.', 409);
            }
            if (Settlement::where('active_key', $key)->when($record, fn($q) => $q->where('id', '!=', $record->id))->exists()) {
                throw new ApiProblem('SETTLEMENT_REFERENCE_EXISTS', 'La referencia ya pertenece a otra liquidación.', 409);
            }
            if ($record) {
                $old = JournalEntry::whereKey($record->journal_entry_id)->lockForUpdate()->firstOrFail();
                if ($record->data_hash === $hash && ($version === null || $old->posted_at)) {
                    return $old;
                }
                if ($old->posted_at) {
                    throw new ApiProblem('SETTLEMENT_ALREADY_POSTED', 'La referencia ya corresponde a una liquidación contabilizada. Prepara un reverso enlazado para corregirla.', 409, ['entry_id' => $old->id]);
                }
                if ($version === null) {
                    throw new ApiProblem('SETTLEMENT_REFERENCE_EXISTS', 'Ya existe una propuesta para esa referencia. Revisa su versión antes de reemplazarla.', 409, ['entry_id' => $old->id, 'version' => $old->version]);
                }
                app(EntryService::class)->version($old, $version);
            }
            $allocations = [];
            $total = BigDecimal::zero();
            $netDebit = BigDecimal::zero();
            $lines = [];
            $seen = [];
            usort($applications, fn($a, $b) => strcmp($a['open_item_id'], $b['open_item_id']));
            $binding = $compensation ? $this->transferBinding($applications) : null;
            $cross = $binding && $binding['received_currency'] !== $binding['document_currency'] ? $binding : null;
            foreach ($applications as $application) {
                $id = $application['open_item_id'];
                if (isset($seen[$id])) {
                    throw new ApiProblem('DUPLICATE_APPLICATION', 'No repitas la misma partida en una liquidación.');
                }
                $seen[$id] = true;
                $item = OpenItem::whereKey($id)->lockForUpdate()->firstOrFail();
                $debt = $item->nature === OpenItemNature::DEBT;
                if (!$compensation && !$refund && !$debt) {
                    throw new ApiProblem('SETTLEMENT_DEBT_REQUIRED', 'Selecciona una deuda para este cobro o pago. El saldo a favor o anticipo requiere su propia aplicación.');
                }
                $openingBalance = $item->is_opening && in_array($item->nature, [OpenItemNature::CREDIT, OpenItemNature::ADVANCE], true);
                $noteCredit = ($compensation || $nativeRefund !== null) && !$debt && !$openingBalance &&
                    app(NoteAccounting::class)->createdCredit($item);
                $commercialAdvance = $compensation && !$debt && !$openingBalance && !$noteCredit &&
                    (app(CommercialAdvanceAccounting::class)->createdAdvance($item)
                        || app(SaleNoteReceiptTransfer::class)->destination($item) !== null);
                if (($compensation || $refund) && !$debt && !$openingBalance && !$noteCredit && !$commercialAdvance ||
                    $refund && $debt || $compensation && $item->currency !== $input['currency'] &&
                    ($cross['advance_item_id'] ?? null) !== $id) {
                    throw new ApiProblem('SETTLEMENT_BALANCE_REQUIRED', 'Selecciona una deuda y un saldo de la misma moneda para compensar, o un saldo de apertura para devolver.');
                }
                if ($item->status !== 'open' || $item->side !== $side || $item->third_party_id !== $party->id) {
                    throw new ApiProblem('OPEN_ITEM_NOT_AVAILABLE', 'La partida debe estar abierta y corresponder al tercero y al tipo de liquidación.');
                }
                $this->validateItemDate($item, $date);
                $amount = Exact::of($application['original_amount'], 12);
                $remaining = Exact::of($item->remaining_original, 12);
                if (!$amount->isPositive() || $amount->isGreaterThan($remaining)) {
                    throw new ApiProblem('OVER_APPLICATION', 'El importe aplicado supera el saldo original de una partida.');
                }
                if ($refund && $item->currency === $input['currency'] && !$amount->isEqualTo($original)) {
                    throw new ApiProblem('SETTLEMENT_TOTAL_MISMATCH', 'En la misma moneda, la devolución y la aplicación deben tener el mismo importe original.');
                }
                $remainingBook = BigDecimal::of($item->remaining_book)->toScale(2, RoundingMode::UNNECESSARY);
                $full = $amount->isEqualTo($remaining);
                $book = $full ? $remainingBook :
                    $remainingBook->multipliedBy($amount)->dividedBy($remaining, 2, RoundingMode::HALF_UP);
                if (!$book->isPositive() || !$full && $book->isEqualTo($remainingBook)) {
                    throw new ApiProblem('APPLICATION_PRECISION', 'El importe no se puede aplicar con el saldo contable disponible. Ajusta el importe o liquida el saldo completo.');
                }
                $measurement = ($cross['advance_item_id'] ?? null) === $id
                    ? FinancialEffects::rate(D::represent($cross['exchange_rate']))
                    : ($item->currency === $input['currency'] ? $rate : FinancialEffects::rate($application['measurement_rate'] ?? '0'));
                if ($item->currency === 'VES' && !BigDecimal::of($measurement)->isEqualTo(1)) {
                    throw new ApiProblem('VES_RATE_REQUIRED', 'La medición de una partida VES utiliza tasa uno.');
                }
                $value = BigDecimal::of(Exact::convert((string) $amount, $measurement));
                $total = $total->plus($value);
                $difference = $value->minus($book);
                $account = Account::findOrFail($item->account_id);
                if (!$account->active || !$account->posting || $account->auxiliary !== $side) {
                    throw new ApiProblem('AUXILIARY_ACCOUNT_REQUIRED', 'Revisa la cuenta de movimiento de la partida.');
                }
                $debit = !OpenItemNature::debit($item->side, $item->nature);
                $lines[] = FinancialEffects::line($account->id, $party->id, (string) $book, $debit, 'Cancelación de la partida ' . $item->reference . ' por su valor contable.', $item->currency, (string) $amount, FinancialEffects::carryingRate((string) $book, (string) $amount, $item->currency), $item->reference);
                if ($compensation) {
                    $netDebit = $netDebit->plus($debit ? $book : $book->negated());
                } elseif (!$difference->isZero()) {
                    $lines[] = $this->exchangeLine($input, $party->id, $bankDebit ? $difference : $difference->negated(),
                        'Diferencia entre la medición de liquidación y el saldo contable de ' . $item->reference . '.');
                }
                $allocations[] = ['open_item_id' => $id, 'version' => $item->version, 'remaining_original' => $item->remaining_original, 'remaining_book' => $item->remaining_book, 'original_amount' => (string) $amount, 'book_amount' => (string) $book, 'settlement_amount' => (string) $value, 'exchange_difference' => (string) $difference, 'measurement_rate' => $measurement, 'reference' => $item->reference, 'currency' => $item->currency,
                    ...($compensation || $refund ? ['nature' => $item->nature, 'origin_entry_id' => $item->origin_entry_id, 'opening_evidence_reference' => $item->evidence_reference] : [])];
            }
            $igtfPlan = null;
            if ($compensation) {
                $this->validateCompensation($allocations, $cross, $input['currency'], $date);
                if (!$netDebit->isZero()) {
                    $lines[] = $this->exchangeLine($input, $party->id, $netDebit, 'Diferencia entre los valores contables de las partidas compensadas.');
                }
            } else {
                if ($igtf) {
                    $igtfPlan = app(IgtfReceiptAccounting::class)->completePlan($igtf, $cash, $item, BigDecimal::of($cashBook), $total, $date);
                    $lines = [...$lines, ...$igtfPlan['lines']];
                } elseif ($ordinaryChange) {
                    $change = app(NativeOrdinaryReceiptWithChange::class)->journalLines($ordinaryChange, $cash, $party->id, BigDecimal::of($cashBook), $total);
                    $lines = [...$lines, ...$change];
                } elseif ($nativeRefund) {
                    $difference = BigDecimal::of($cashBook)->minus($total);
                    if (!$difference->isZero()) {
                        $lines[] = app(ReceiptRefundAccounting::class)->roundingLine($nativeRefund, $party->id, $difference);
                    }
                } elseif (!$total->isEqualTo($cashBook)) {
                    throw new ApiProblem('SETTLEMENT_TOTAL_MISMATCH', 'La medición de las aplicaciones no coincide con el movimiento bancario. Revisa importes, tasas y las retenciones o tributos que requieran su flujo específico.');
                }
                $bankDescription = match (true) {
                    $nativeRefund !== null => 'Salida registrada en SAB por devolución del principal de un cobro.',
                    $refund => 'Movimiento por devolución de un saldo de apertura.',
                    $bankDebit => 'Ingreso bancario por cobro; no reconoce otra venta.',
                    default => 'Salida bancaria por pago; no reconoce otra compra.',
                };
                array_unshift($lines, FinancialEffects::line($cash->id, $party->id, $cashBook, $bankDebit,
                    $igtf ? 'Ingreso único por el cobro con IGTF de SAB.' : $bankDescription,
                    $input['currency'], (string) $original, $rate, $reference));
            }
            $label = match ($direction) {
                'receipt' => 'Cobro',
                'payment' => 'Pago',
                'compensation' => 'Compensación',
                'refund_receivable' => 'Devolución al cliente',
                'refund_payable' => 'Devolución del proveedor',
            };
            $effect = ['kind' => 'settlement', 'accounting_date' => $date, 'input' => $input, 'reference_hash' => $key, 'allocations' => $allocations, 'lines' => $lines, 'rate_evidence' => ['source' => $input['exchange_source'], 'date' => $input['exchange_date'], 'reference' => $input['evidence_reference'], 'reason' => $input['rate_reason']], 'tax_review_reference' => $input['tax_review_reference']];
            if ($cross) { $effect['converted_advance'] = $cross; }
            if ($nativeRefund) { $effect['native_refund'] = $nativeRefund; }
            if ($ordinaryChange) { $effect['ordinary_change'] = $ordinaryChange; }
            $data = ['accounting_date' => $date, 'concept' => $label . ' ' . $reference . ' · ' . $party->name, 'lines' => $lines, 'metadata' => ['financial_effect' => $effect]];
            if ($igtfPlan) {
                $data['metadata']['financial_effect']['igtf'] = array_diff_key($igtfPlan, ['lines' => null, 'review' => null]);
                if ($taxItem = $igtfPlan['tax_item']) {
                    $note = \Modules\Accounting\Models\SourceDocument::findOrFail($taxItem['source_document_id']);
                    $data['source_document_id'] = $note->id;
                    $data['source_revision'] = $note->source_revision;
                    $data['rule_snapshot'] = $note->metadata['validation'];
                }
            }
            if (isset($old)) {
                app(AuditService::class)->record($user, 'settlement.proposal_replaced', 'journal_entry', $old->id, ['prior_entry' => app(EntryService::class)->resource($old)]);
                $entry = app(EntryService::class)->edit($old->id, $data, $old->version, $user);
                $entry->metadata = [...$data['metadata'], 'prepared_by' => $user];
                if ($igtfPlan && isset($data['source_document_id'])) {
                    $entry->source_document_id = $data['source_document_id'];
                    $entry->source_revision = $data['source_revision'];
                    $entry->rule_snapshot = $data['rule_snapshot'];
                }
                $entry->save();
                $record->data_hash = $hash;
                $record->reference_hash = $key;
                $record->active_key = $key;
                if ($igtfPlan) { $record->igtf_derived_id = $igtfPlan['source']['derived_payment_id']; }
                $record->version++;
                $record->save();
            } else {
                $entry = app(EntryService::class)->create($data, $user);
                $record = Settlement::create(['journal_entry_id' => $entry->id, 'reference_hash' => $key, 'active_key' => $key, 'data_hash' => $hash,
                    ...($igtfPlan ? ['igtf_parent_id' => $igtfPlan['source']['payment_id'], 'igtf_derived_id' => $igtfPlan['source']['derived_payment_id']] : []),
                    ...($nativeRefund ? ['native_refund_id' => $nativeRefund['source']['id']] : []),
                    ...($ordinaryChange ? ['ordinary_change_payment_id' => $ordinaryChange['source']['payment']['id']] : [])]);
            }
            app(AuditService::class)->record($user, 'settlement.proposed', 'settlement', $record->id, ['journal_entry_id' => $entry->id, 'reference' => $reference, 'applications' => $allocations, 'bank_book_amount' => $cashBook]);
            return $entry;
        }, 5);
    }

    private function exchangeLine(array $input, string $party, BigDecimal $netDebit, string $description): array
    {
        $gain = $netDebit->isPositive();
        $id = $input[$gain ? 'gain_account_id' : 'loss_account_id'] ?? null;
        $account = $id ? Account::find($id) : null;
        if (!$account || !$account->active || !$account->posting ||
            $account->auxiliary !== ($gain ? 'exchange_gain' : 'exchange_loss')) {
            throw new ApiProblem('FX_ACCOUNT_REQUIRED', 'Selecciona la cuenta de ganancia o pérdida por diferencia de cambio que corresponda.');
        }
        return FinancialEffects::line($account->id, $party, (string) $netDebit->abs(), !$gain, $description);
    }

    private function validateEffectiveDate(string $date): void
    {
        if ($date > now('America/Caracas')->format('Y-m-d')) {
            throw new ApiProblem('FUTURE_BALANCE_ADJUSTMENT', 'La compensación, devolución o su reverso requiere una fecha contable ya transcurrida o de hoy.');
        }
    }

    public function validateItemDate(OpenItem $item, string $date): void
    {
        $originId = $item->origin_entry_id ?? $item->opening_entry_id;
        $origin = $originId ? JournalEntry::find($originId) : null;
        $originDate = $origin?->posted_at ? $origin->accounting_date->format('Y-m-d') : null;
        if (!$originId && $item->source_document_id) {
            // Some migrated debts have several plausible posted antecedents.
            // Use their latest date as a lower bound without assigning an origin.
            $originDate = JournalEntry::where('source_document_id', $item->source_document_id)
                ->whereNotNull('posted_at')->whereNull('reversal_of')->max('accounting_date');
        }
        if (!$originDate || $date < $originDate) {
            throw new ApiProblem('SETTLEMENT_BEFORE_ORIGIN', 'La liquidación requiere una partida contabilizada a esa fecha.');
        }
        $later = DB::table('accounting_settlement_allocations as applied')
            ->leftJoin('accounting_journal_entries as reversed', fn($join) => $join
                ->on('reversed.id', '=', 'applied.reversal_entry_id')
                ->on('reversed.organization_id', '=', 'applied.organization_id')
                ->on('reversed.company_id', '=', 'applied.company_id'))
            ->where('applied.organization_id', $item->organization_id)
            ->where('applied.company_id', $item->company_id)->where('applied.open_item_id', $item->id)
            ->where(fn($query) => $query->where('applied.settlement_date', '>', $date)
                ->orWhere('reversed.accounting_date', '>', $date))
            ->exists();
        if ($later) {
            throw new ApiProblem('SETTLEMENT_BEFORE_ACTIVITY', 'La fecha debe ser igual o posterior a las aplicaciones y reversos registrados en la partida.');
        }
    }

    public function validateReversalDate(JournalEntry $original, string $date): void
    {
        $effect = $original->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'settlement') { return; }
        if ($date < $original->accounting_date->format('Y-m-d')) {
            throw new ApiProblem('SETTLEMENT_REVERSAL_DATE', 'El reverso debe quedar desde la fecha contable de la liquidación original.');
        }
        if (in_array($effect['input']['direction'] ?? null, Settlement::BALANCE_ADJUSTMENTS, true)) {
            $this->validateEffectiveDate($date);
        }
        if ($source = $effect['igtf']['source'] ?? null) {
            $sourceDate = app(NativeIgtfReceipt::class)->reversalDate($source);
            if ($date < $sourceDate || $date > now('America/Caracas')->format('Y-m-d')) {
                throw new ApiProblem('IGTF_REVERSAL_DATE', 'La fecha del reverso debe quedar desde la reversión del cobro en SAB y hasta hoy.');
            }
            foreach ($effect['allocations'] as $allocation) {
                $this->validateItemDate(OpenItem::findOrFail($allocation['open_item_id']), $date);
            }
        }
        if ($source = $effect['native_refund']['source'] ?? null) {
            app(ReceiptRefundAccounting::class)->validateReversal($source, $date);
            $this->validateItemDate(OpenItem::findOrFail($effect['allocations'][0]['open_item_id']), $date);
        }
        if ($source = $effect['ordinary_change']['source'] ?? null) {
            app(NativeOrdinaryReceiptWithChange::class)->validateReversal($source, $date);
            $this->validateItemDate(OpenItem::findOrFail($effect['allocations'][0]['open_item_id']), $date);
        }
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        if ($entry->accounting_date->format('Y-m-d') !== $effect['accounting_date']) {
            throw new ApiProblem('SETTLEMENT_DATE_CHANGED', 'Cambia la fecha y sus tasas desde la propuesta de liquidación.');
        }
        $record = Settlement::where('journal_entry_id', $entry->id)->firstOrFail();
        if ($record->status !== 'draft') {
            throw new ApiProblem('SETTLEMENT_STATE', 'La liquidación ya no está pendiente de contabilizar.');
        }
        if ($record->igtf_parent_id || isset($effect['igtf'])) {
            app(IgtfReceiptAccounting::class)->validate($entry, $record, $effect);
        }
        if ($record->ordinary_change_payment_id || isset($effect['ordinary_change'])) {
            app(NativeOrdinaryReceiptWithChange::class)->validate($record, $effect);
        }
        if ($record->native_refund_id || isset($effect['native_refund'])) {
            app(ReceiptRefundAccounting::class)->validate($record, $effect);
        }
        if (in_array($effect['input']['direction'] ?? null, Settlement::BALANCE_ADJUSTMENTS, true)) {
            $this->validateEffectiveDate($effect['accounting_date']);
        }
        foreach ($effect['allocations'] as $allocation) {
            $item = OpenItem::whereKey($allocation['open_item_id'])->lockForUpdate()->firstOrFail();
            if ($item->nature !== ($allocation['nature'] ?? OpenItemNature::DEBT) || $item->status !== 'open' || $item->version !== $allocation['version'] || $item->remaining_original !== $allocation['remaining_original'] || $item->remaining_book !== $allocation['remaining_book']) {
                throw new ApiProblem('OPEN_ITEM_CHANGED', 'El saldo de una partida cambió. Regenera la propuesta y revisa su nueva aplicación.', 409, ['open_item_id' => $item->id, 'version' => $item->version]);
            }
            $this->validateItemDate($item, $effect['accounting_date']);
        }
        if (($effect['input']['direction'] ?? null) === 'compensation') {
            $binding = $this->transferBinding($effect['allocations']);
            $cross = $binding && $binding['received_currency'] !== $binding['document_currency'] ? $binding : null;
            if ($cross != ($effect['converted_advance'] ?? null)) {
                throw new ApiProblem('SALE_NOTE_ADVANCE_CONVERSION_CHANGED', 'Regenera la propuesta con el cobro vigente en SAB.', 409);
            }
            $this->validateCompensation($effect['allocations'], $cross, $effect['input']['currency'], $effect['accounting_date']);
        }
    }

    private function transferBinding(array $allocations): ?array
    {
        $items = OpenItem::whereIn('id', array_column($allocations, 'open_item_id'))->orderBy('id')->lockForUpdate()->get();
        $debt = $items->firstWhere('nature', OpenItemNature::DEBT);
        $advance = $items->firstWhere('nature', OpenItemNature::ADVANCE);
        if (!$advance) { return null; }
        $invoice = app(SaleNoteReceiptTransfer::class)->destination($advance);
        $binding = $invoice === null ? app(SaleNoteAdvanceConversion::class)->binding($advance) : null;
        $invoice ??= $binding['invoice_id'] ?? null;
        if ($invoice !== null && $debt?->source_document_id !== $invoice) {
            throw new ApiProblem('SALE_NOTE_TRANSFER_WRONG_INVOICE', 'El anticipo está vinculado a la factura de conversión.', 409);
        }
        return $binding;
    }

    private function validateCompensation(array $allocations, ?array $binding, string $currency, string $date): void
    {
        $parts = collect($allocations);
        $debt = $parts->firstWhere('nature', OpenItemNature::DEBT);
        $balance = $parts->first(fn($part) => $part['nature'] !== OpenItemNature::DEBT);
        if ($debt && $balance) {
            $document = BigDecimal::of($debt['original_amount']);
            $original = BigDecimal::of($balance['original_amount']);
            if (!$binding && $debt['currency'] === $currency && $balance['currency'] === $currency && $document->isEqualTo($original)) {
                return;
            }
            if ($binding && $currency === 'VES' && $debt['currency'] === $binding['document_currency']
                && $balance['currency'] === 'USD' && $balance['currency'] === $binding['received_currency']
                && $balance['open_item_id'] === $binding['advance_item_id']) {
                $advance = OpenItem::findOrFail($binding['advance_item_id']);
                $observed = app(SaleNoteReceiptTransfer::class)->observedCompensations(
                    $advance, $binding['invoice_id'], $date, $binding['invoice_payment_id']);
                $cumulative = D::of($original)->plus(D::of($observed['compensated_original']));
                $received = D::of($binding['received_amount']);
                $nativeDocument = D::of($binding['document_amount']);
                $target = $cumulative->isEqualTo($received) ? $nativeDocument
                    : D::of(D::represent($nativeDocument->multipliedBy($cumulative)->dividedBy($received), 2));
                $expected = $target->minus(D::of($observed['compensated']));
                if ($cumulative->isLessThanOrEqualTo($received) && $document->isEqualTo($expected)) { return; }
                throw new ApiProblem('COMPENSATION_TOTAL_MISMATCH', 'El importe en VES debe coincidir con la proporción del cobro reutilizado en SAB.', 422,
                    ['expected_ves' => D::represent($expected)]);
            }
        }
        throw new ApiProblem('COMPENSATION_TOTAL_MISMATCH', 'Aplica el mismo importe original a la deuda y al saldo a favor o anticipo.');
    }

    public function apply(JournalEntry $entry, array $effect): void
    {
        $record = Settlement::where('journal_entry_id', $entry->id)->lockForUpdate()->firstOrFail();
        foreach ($effect['allocations'] as $allocation) {
            $item = OpenItem::whereKey($allocation['open_item_id'])->lockForUpdate()->firstOrFail();
            $item->remaining_original = (string) BigDecimal::of($item->remaining_original)->minus($allocation['original_amount']);
            $item->remaining_book = (string) BigDecimal::of($item->remaining_book)->minus($allocation['book_amount']);
            $item->status = BigDecimal::of($item->remaining_original)->isZero() ? 'settled' : 'open';
            $item->version++;
            $item->save();
            SettlementAllocation::create([...array_intersect_key($allocation, array_flip(['open_item_id', 'original_amount', 'book_amount', 'settlement_amount', 'exchange_difference'])), 'journal_entry_id' => $entry->id, 'settlement_date' => $entry->accounting_date->format('Y-m-d'), 'source_key' => $record->id . '|' . $item->id]);
        }
        if ($tax = $effect['igtf']['tax_item'] ?? null) {
            app(IgtfReceiptAccounting::class)->applyTaxNote($entry, $record, $tax);
        }
        $record->status = 'posted';
        $record->version++;
        $record->save();
    }
}
