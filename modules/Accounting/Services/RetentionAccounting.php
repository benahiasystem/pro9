<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, Retention, SettlementAllocation, SourceDocument};
use Modules\Accounting\Support\TenantDB as DB;

final class RetentionAccounting
{
    private function received(SourceDocument $invoice): bool
    {
        if (!in_array($invoice->kind, ['sale_invoice', 'purchase_invoice'], true) || !$invoice->third_party_id) {
            throw new ApiProblem('RETENTION_INVOICE_REQUIRED', 'Selecciona una factura de venta o compra con su tercero identificado.');
        }
        if (!in_array($invoice->currency, ['VES', 'USD'], true)) {
            throw new ApiProblem('RETENTION_CURRENCY_UNSUPPORTED', 'El contrato de retenciones de SAB usa facturas en VES o USD.');
        }
        return $invoice->kind === 'sale_invoice';
    }

    private function reviewed(SourceDocument $invoice, array $input, bool $received): array
    {
        $native = app(NativeRetentionSource::class);
        $planned = $input['stage'] === 'planned';
        if (mb_strlen(trim($input['evidence_reference'] ?? '')) < 5 ||
            empty($input['native_id']) && mb_strlen(trim($input['authority_reference'] ?? '')) < 10) {
            throw new ApiProblem('RETENTION_EVIDENCE_REQUIRED', 'Conserva la referencia del soporte y, cuando corresponda, de la facultad tributaria.');
        }
        if (!empty($input['native_id'])) {
            if ($planned || !$received) {
                throw new ApiProblem('RETENTION_NATIVE_SCOPE', 'Selecciona este origen para un comprobante recibido vigente.');
            }
            $snapshot = $native->effective($invoice, $input['native_id']);
        } else {
            $kind = $input['kind'];
            if (!$planned && $native->matchingActive($invoice, $kind)) {
                throw new ApiProblem('RETENTION_NATIVE_VOUCHER_AVAILABLE', 'Selecciona el comprobante de SAB. Ya se conserva una retención de este impuesto en la factura.', 409);
            }
            $tax = $kind === 'IVA' ? 'IVA_RETENTION' : 'ISLR';
            $scenario = $received ? 'retention_received' : 'retention_issued';
            $config = app(TaxConfigurationService::class);
            $rule = $config->ruleFor($input['rule_id'], $tax, $input['event_date'], [
                'currency' => $input['currency'], 'scope' => $scenario,
            ]);
            if ($rule->scenario !== $scenario) {
                throw new ApiProblem('RETENTION_RULE_MISMATCH', 'Selecciona una regla aprobada para el sentido de esta retención.');
            }
            $base = Exact::of($input['base_amount'], 12);
            $percentage = Exact::of($input['rate_percent'], 12);
            $amount = Exact::of($input['amount'], 12);
            $subtrahend = Exact::of($input['subtrahend'] ?? '0', 12);
            if ($rule->rate_percent !== null && !$percentage->isEqualTo($rule->rate_percent) ||
                $subtrahend->isNegative() || $kind === 'IVA' && !$subtrahend->isZero() ||
                $kind === 'ISLR' && (empty($input['concept']) || $input['concept'] === '001')) {
                throw new ApiProblem('RETENTION_RULE_MISMATCH', 'Revisa el porcentaje aprobado, el concepto no salarial y el sustraendo del comprobante.');
            }
            $expected = D::of((string) $base)->multipliedBy((string) $percentage)->dividedBy(100)->minus((string) $subtrahend);
            if (!$expected->isPositive() || D::represent($expected, 2, true) !== D::represent((string) $amount, 2, true)) {
                throw new ApiProblem('RETENTION_AMOUNT_MISMATCH', 'El importe debe coincidir con la base, el porcentaje y el sustraendo revisados.');
            }
            $rate = FinancialEffects::rate($input['exchange_rate']);
            $applied = D::convert((string) $amount, $input['currency'], $invoice->currency, $rate);
            $snapshot = ['kind' => $kind, 'number' => trim($input['number'] ?? ''), 'event_date' => $input['event_date'],
                'currency' => $input['currency'], 'exchange_rate' => $rate, 'concept' => $input['concept'] ?? null,
                'exact' => D::snapshot(['base' => (string) $base, 'percentage' => (string) $percentage, 'amount' => (string) $amount,
                    'applied_amount' => $applied, 'subtrahend' => (string) $subtrahend])['values'],
                'rule' => $rule->toArray(), 'profile' => $config->profileAt($input['event_date'])->toArray(),
                'authority_reference' => trim($input['authority_reference'])];
        }

        if (!$planned && $snapshot['number'] === '') {
            throw new ApiProblem('RETENTION_VOUCHER_REQUIRED', 'Indica la numeración del comprobante efectivo.');
        }
        if (!$planned && !isset($snapshot['native']) && $snapshot['kind'] === 'IVA' &&
            (!preg_match('/^[0-9]{14}$/D', $snapshot['number']) ||
                substr($snapshot['number'], 0, 6) !== str_replace('-', '', substr($snapshot['event_date'], 0, 7)))) {
            throw new ApiProblem('RETENTION_VOUCHER_NUMBER', 'El comprobante de IVA requiere el año y mes de emisión seguidos de ocho dígitos.');
        }
        if ($snapshot['event_date'] < $invoice->issue_date->format('Y-m-d') || !$planned &&
            ($input['accounting_date'] < $snapshot['event_date'] || $input['accounting_date'] > now('America/Caracas')->format('Y-m-d'))) {
            throw new ApiProblem('RETENTION_DATE', 'Verifica que el comprobante y el asiento respeten las fechas de la factura, la retención y el período.');
        }
        $exact = $snapshot['exact'];
        if (!D::of($exact['base'])->isPositive() || !D::of($exact['amount'])->isPositive() ||
            !D::of($exact['percentage'])->isPositive() || D::of($exact['percentage'])->isGreaterThan(100) ||
            !D::of($exact['applied_amount'])->isPositive()) {
            throw new ApiProblem('RETENTION_AMOUNT_INVALID', 'Revisa los importes positivos y el porcentaje del comprobante.');
        }
        $this->assertBaseAllowed($invoice, $snapshot, $input['accounting_date'] ?? $snapshot['event_date']);
        return [...$snapshot, 'invoice_id' => $invoice->id, 'invoice_revision' => $invoice->source_revision,
            'invoice_currency' => $invoice->currency, 'evidence_reference' => trim($input['evidence_reference']),
            'accounting_date' => $planned ? null : $input['accounting_date']];
    }

    private function assertBaseAllowed(SourceDocument $invoice, array $snapshot, string $date): void
    {
        $basis = $snapshot['kind'] === 'IVA' ? 'vat' : 'base';
        $limit = app(NoteAccounting::class)->fiscalAmountAt($invoice, $basis, $date);
        $value = D::represent(D::convert($snapshot['exact']['base'], $snapshot['currency'], 'VES', $snapshot['exchange_rate']), 2);
        if (D::of($value)->isGreaterThan($limit)) {
            throw new ApiProblem('RETENTION_BASE_EXCEEDED', 'La base supera el importe fiscal vigente de la factura.');
        }
    }

    public function prepare(array $input, int $actor, ?int $version = null): Retention
    {
        return DB::transaction(function () use ($input, $actor, $version) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $id = $input['invoice_id'];
            $planned = $input['stage'] === 'planned';
            $ids = $planned ? [] : app(NoteAccounting::class)->itemIds($id);
            $invoice = app(PurchaseClaimMutex::class)->items($ids, [$id])->find($id);
            $received = $this->received($invoice);
            app(SabSourceReader::class)->assertCurrent($invoice);
            $snapshot = $this->reviewed($invoice, $input, $received);
            $tax = $snapshot['kind'];
            $direction = $received ? 'received' : 'issued';
            $number = mb_strtoupper(preg_replace('/\s+/u', '', $snapshot['number']));
            $key = hash('sha256', implode('|', [$id, $tax, $direction, $planned ? 'forecast' : 'voucher:' . $number]));
            $record = Retention::where('active_key', $key)->lockForUpdate()->first();
            if (!empty($input['retention_id']) && ($record?->id !== $input['retention_id'] || $version !== $record->version)) {
                throw new ApiProblem('RETENTION_IDENTITY_CHANGED', 'Conserva la identidad y revisa la versión vigente de la retención.', 409);
            }
            $entry = $record?->journal_entry_id ? JournalEntry::findOrFail($record->journal_entry_id) : null;
            if ($record && $record->snapshot == $snapshot && (!$entry || $entry->posted_at || $version === null)) {
                return $record;
            }
            if ($record && ($entry?->posted_at || $version !== $record->version ||
                mb_strlen(trim($input['reason'] ?? '')) < 10)) {
                throw new ApiProblem('RETENTION_IDENTITY_EXISTS', 'Este comprobante ya tiene un registro. Revisa su versión o conserva su reverso antes de preparar un reemplazo.', 409,
                    ['retention_id' => $record->id, 'entry_id' => $record->journal_entry_id, 'version' => $record->version]);
            }
            $forecast = !$planned ? Retention::where('source_document_id', $id)->where('kind', $tax)
                ->where('status', 'planned')->whereNotNull('snapshot')->lockForUpdate()->first() : null;
            $attributes = ['source_document_id' => $id, 'third_party_id' => $invoice->third_party_id, 'kind' => $tax,
                'direction' => $direction, 'number' => $snapshot['number'], 'event_date' => $snapshot['event_date'],
                'base_amount' => D::represent($snapshot['exact']['base'], 8), 'rate_percent' => D::represent($snapshot['exact']['percentage'], 8),
                'amount' => D::represent($snapshot['exact']['amount'], 8), 'currency' => $snapshot['currency'],
                'exchange_rate' => $snapshot['exchange_rate'], 'status' => $planned ? 'planned' : 'effective',
                'active_key' => $key, 'snapshot' => $snapshot, 'forecast_id' => $forecast?->id];
            $prior = $record ? $this->resource($record) : null;
            if ($record) {
                $record->fill([...$attributes, 'version' => $record->version + 1])->save();
            } else {
                $record = Retention::create($attributes);
            }
            if (!$planned) {
                $effect = $this->plan($invoice, $record, $ids);
                $data = ['accounting_date' => $effect['accounting_date'], 'concept' => 'Retención ' . $tax . ' · ' . $snapshot['number'],
                    'lines' => $effect['lines'], 'metadata' => ['financial_effect' => $effect]];
                if ($entry) {
                    $entries = app(EntryService::class);
                    app(AuditService::class)->record($actor, 'entry.proposal_regenerated', 'journal_entry', $entry->id,
                        ['reason' => $input['reason'], 'prior_entry' => $entries->resource($entry)]);
                    $entry = $entries->edit($entry->id, $data, $entry->version, $actor);
                    $entry->metadata = [...$data['metadata'], 'prepared_by' => $actor];
                    $entry->save();
                } else {
                    $entry = app(EntryService::class)->create($data, $actor);
                }
                $record->journal_entry_id = $entry->id;
                $record->save();
            }
            app(AuditService::class)->record($actor, $planned ? 'retention.planned' : 'retention.prepared', 'retention', $record->id,
                ['prior' => $prior, 'current' => $this->resource($record), 'reason' => $input['reason'] ?? null]);
            return $record;
        }, 5);
    }

    private function plan(SourceDocument $invoice, Retention $record, array $ids): array
    {
        $snapshot = $record->snapshot;
        $date = $snapshot['accounting_date'];
        $received = $this->received($invoice);
        $pending = BigDecimal::of(D::represent($snapshot['exact']['applied_amount']));
        $original = $pending;
        $allocated = [];
        $lines = [];
        $carrying = BigDecimal::zero();
        $items = OpenItem::whereIn('id', $ids)->orderBy('issue_date')->orderBy('id')->get();
        if (!$items->contains('source_document_id', $invoice->id)) {
            throw new ApiProblem('RETENTION_INVOICE_NOT_POSTED', 'Contabiliza la factura o identifica su partida de apertura antes de aplicar la retención.');
        }
        $side = $received ? 'receivable' : 'payable';
        foreach ($items as $item) {
            if (!$pending->isPositive() || $item->status !== 'open') { continue; }
            if ($item->side !== $side || $item->third_party_id !== $invoice->third_party_id || $item->currency !== $invoice->currency) {
                throw new ApiProblem('RETENTION_AUXILIARY_MISMATCH', 'La partida debe pertenecer al tercero, auxiliar y moneda de la factura.');
            }
            app(SettlementService::class)->validateItemDate($item, $date);
            $available = BigDecimal::of($item->remaining_original);
            $book = BigDecimal::of($item->remaining_book)->toScale(2, RoundingMode::UNNECESSARY);
            $amount = BigDecimal::min($available, $pending);
            $full = $amount->isEqualTo($available);
            $carry = $full ? $book : $book->multipliedBy($amount)->dividedBy($available, 2, RoundingMode::HALF_UP);
            if (!$carry->isPositive() || !$full && $carry->isEqualTo($book)) {
                throw new ApiProblem('RETENTION_APPLICATION_PRECISION', 'El importe parcial debe conservar un saldo contable representable.');
            }
            $pending = $pending->minus($amount);
            $carrying = $carrying->plus($carry);
            $allocated[] = ['open_item_id' => $item->id, 'version' => $item->version, 'original_amount' => (string) $amount,
                'book_amount' => (string) $carry, 'origin_entry_id' => $item->origin_entry_id, 'reference' => $item->reference];
            $lines[] = FinancialEffects::line($item->account_id, $item->third_party_id, (string) $carry, !$received,
                'Aplicación de la retención al valor contable de la factura.', $item->currency, (string) $amount,
                FinancialEffects::carryingRate((string) $carry, (string) $amount, $item->currency), $record->number);
        }
        if ($pending->isPositive() || !$allocated) {
            throw new ApiProblem('RETENTION_EXCEEDS_BALANCE', 'La retención excede el saldo disponible en la factura y sus partidas.');
        }
        $voucherBook = D::represent(D::convert($snapshot['exact']['amount'], $snapshot['currency'], 'VES', $snapshot['exchange_rate']), 2, true);
        if (!BigDecimal::of($voucherBook)->isPositive()) {
            throw new ApiProblem('RETENTION_APPLICATION_PRECISION', 'El valor de la retención debe ser representable en VES.');
        }
        $this->validateFiscalRoom($invoice, $record, $voucherBook, $date);
        $taxAuxiliary = ($record->kind === 'IVA' ? 'vat' : 'islr') . '_withheld_' . $side;
        $taxAccount = $this->account($taxAuxiliary);
        $lines[] = FinancialEffects::line($taxAccount->id, $invoice->third_party_id, $voucherBook, $received,
            $received ? 'Retención por descontar.' : 'Retención por enterar.', 'VES', null, null, $record->number);
        $fx = BigDecimal::of($voucherBook)->minus($carrying);
        if (!$fx->isZero()) {
            $gain = $received === $fx->isPositive();
            $lines[] = FinancialEffects::line($this->account($gain ? 'exchange_gain' : 'exchange_loss')->id, $invoice->third_party_id,
                (string) $fx->abs(), !$gain, 'Diferencia entre el comprobante de retención y el valor contable aplicado.');
        }
        $remainingMeasure = BigDecimal::of($voucherBook);
        foreach ($allocated as $index => &$allocation) {
            $measurement = $index === array_key_last($allocated) ? $remainingMeasure :
                BigDecimal::of($voucherBook)->multipliedBy($allocation['original_amount'])->dividedBy($original, 2, RoundingMode::HALF_UP);
            $measurement = BigDecimal::min($measurement, $remainingMeasure);
            $remainingMeasure = $remainingMeasure->minus($measurement);
            $allocation['settlement_amount'] = (string) $measurement;
            $allocation['exchange_difference'] = (string) $measurement->minus($allocation['book_amount']);
        }
        unset($allocation);
        return ['kind' => 'retention', 'retention_id' => $record->id, 'invoice_id' => $invoice->id, 'invoice_number' => $invoice->number,
            'accounting_date' => $date, 'retention_kind' => $record->kind, 'direction' => $record->direction,
            'voucher_number' => $record->number, 'currency' => $snapshot['currency'], 'amount' => D::represent($snapshot['exact']['amount']),
            'amount_ves' => $voucherBook, 'invoice_currency' => $invoice->currency,
            'evidence_reference' => $snapshot['evidence_reference'], 'item_ids' => $ids, 'allocations' => $allocated, 'lines' => $lines];
    }

    private function account(string $auxiliary): Account
    {
        return Account::where('auxiliary', $auxiliary)->where('active', true)->where('posting', true)->orderBy('code')->first()
            ?? throw new ApiProblem('RETENTION_ACCOUNT_REQUIRED', 'Configura la cuenta contable de retención o diferencia de cambio.');
    }

    private function validateFiscalRoom(SourceDocument $invoice, Retention $record, string $amount, string $date): void
    {
        $basis = $record->kind === 'IVA' ? 'vat' : 'base';
        $limit = app(NoteAccounting::class)->fiscalAmountAt($invoice, $basis, $date);
        if (Retention::where('source_document_id', $invoice->id)->where('kind', $record->kind)->whereIn('status', ['applied', 'reversed'])
            ->where(fn($query) => $query->whereIn('journal_entry_id', JournalEntry::where('accounting_date', '>', $date)->select('id'))
                ->orWhereIn('reversal_entry_id', JournalEntry::where('accounting_date', '>', $date)->select('id')))->exists()) {
            throw new ApiProblem('RETENTION_BEFORE_ACTIVITY', 'La fecha debe respetar la última retención del impuesto y sus reversos.');
        }
        $sum = BigDecimal::of($amount);
        $prev = Retention::where('source_document_id', $invoice->id)->where('kind', $record->kind)
            ->where('status', 'applied')->where('id', '!=', $record->id)->limit(501)->get();
        if ($prev->count() > 500) {
            throw new ApiProblem('RETENTION_SCOPE', 'Revisa el volumen de retenciones aplicadas a la factura antes de continuar.', 409);
        }
        foreach ($prev as $prior) {
            if (isset($record->snapshot['native']) || isset($prior->snapshot['native'])) {
                throw new ApiProblem('RETENTION_NATIVE_COLLISION', 'Concíliala con la retención de este impuesto que ya está aplicada a la factura.', 409);
            }
            $candidate = $prior->snapshot['exact']['amount'] ?? $prior->amount;
            $sum = $sum->plus(D::represent(D::convert($candidate, $prior->currency, 'VES', $prior->exchange_rate), 2));
        }
        if ($sum->isGreaterThan($limit)) {
            throw new ApiProblem('RETENTION_FISCAL_LIMIT', 'El importe acumulado supera el IVA o la base fiscal conservada de la factura.');
        }
    }

    public function checkCreditNote(SourceDocument $invoice, array $amounts, string $date): void
    {
        $records = Retention::where('source_document_id', $invoice->id)->whereNotNull('journal_entry_id')
            ->whereIn('status', ['applied', 'reversed'])
            ->whereIn('journal_entry_id', JournalEntry::where('accounting_date', '<=', $date)->whereNotNull('posted_at')->select('id'))
            ->where(fn($query) => $query->whereNull('reversal_entry_id')
                ->orWhereIn('reversal_entry_id', JournalEntry::where('accounting_date', '>', $date)->select('id')));
        foreach (['IVA' => 'vat', 'ISLR' => 'base'] as $tax => $field) {
            $rows = (clone $records)->where('kind', $tax)->limit(501)->get();
            if ($rows->isEmpty()) { continue; }
            if ($rows->count() > 500) {
                throw new ApiProblem('RETENTION_SCOPE', 'Revisa el volumen de retenciones contabilizadas de la factura.');
            }
            $limit = app(NoteAccounting::class)->fiscalAmountAt($invoice, $field, $date)->minus($amounts[$field] ?? '0');
            $total = BigDecimal::zero();
            foreach ($rows as $row) {
                $candidate = $row->snapshot['exact']['amount'] ?? $row->amount;
                $total = $total->plus(D::represent(D::convert($candidate, $row->currency, 'VES', $row->exchange_rate), 2));
            }
            if ($total->isGreaterThan($limit)) {
                throw new ApiProblem('NOTE_REQUIRES_RETENTION_ADJUSTMENT', 'Revisa y ajusta las retenciones contabilizadas antes de reducir la base de la factura.', 409);
            }
        }
    }

    public function validate(JournalEntry $entry, array $effect): void
    {
        $record = Retention::whereKey($effect['retention_id'])->lockForUpdate()->firstOrFail();
        $invoice = SourceDocument::findOrFail($effect['invoice_id']);
        $snapshot = $record->snapshot;
        if ($record->status !== 'effective' || $record->journal_entry_id !== $entry->id ||
            $entry->accounting_date->format('Y-m-d') !== $snapshot['accounting_date'] ||
            $invoice->source_revision !== $snapshot['invoice_revision']) {
            throw new ApiProblem('RETENTION_EFFECT_CHANGED', 'La factura, fecha o registro de la retención cambió. Revisa nuevamente su propuesta.', 409);
        }
        app(SabSourceReader::class)->assertCurrent($invoice);
        $this->assertBaseAllowed($invoice, $snapshot, $effect['accounting_date']);
        if (isset($snapshot['native'])) {
            $native = app(NativeRetentionSource::class)->effective($invoice, $snapshot['native']['id']);
            if (array_intersect_key($snapshot, $native) != $native) {
                throw new ApiProblem('RETENTION_NATIVE_CHANGED', 'El comprobante aplicado cambió en SAB. Revisa su identidad y su importe.', 409);
            }
        } elseif ($record->direction === 'received' && app(NativeRetentionSource::class)->matchingActive($invoice, $record->kind)) {
            throw new ApiProblem('RETENTION_NATIVE_VOUCHER_AVAILABLE', 'SAB ya conserva un comprobante de este impuesto. Revisa la conciliación antes de contabilizar.', 409);
        }
        $ids = app(NoteAccounting::class)->itemIds($invoice->id);
        if ($this->plan($invoice, $record, $ids) != $effect) {
            throw new ApiProblem('RETENTION_EFFECT_CHANGED', 'El saldo cambió. Regenera la propuesta con la versión actual antes de aprobar.', 409);
        }
    }

    public function apply(JournalEntry $entry, array $effect): void
    {
        $record = Retention::findOrFail($effect['retention_id']);
        foreach ($effect['allocations'] as $allocation) {
            $item = OpenItem::whereKey($allocation['open_item_id'])->lockForUpdate()->firstOrFail();
            $item->remaining_original = (string) BigDecimal::of($item->remaining_original)->minus($allocation['original_amount']);
            $item->remaining_book = (string) BigDecimal::of($item->remaining_book)->minus($allocation['book_amount']);
            $item->status = BigDecimal::of($item->remaining_original)->isZero() ? 'settled' : 'open';
            $item->version++;
            $item->save();
            SettlementAllocation::create([...array_intersect_key($allocation, array_flip(['open_item_id', 'original_amount', 'book_amount', 'settlement_amount', 'exchange_difference'])),
                'journal_entry_id' => $entry->id, 'settlement_date' => $effect['accounting_date'], 'source_key' => $entry->id . '|' . $item->id]);
        }
        $record->fill(['status' => 'applied', 'version' => $record->version + 1])->save();
        if ($record->forecast_id) {
            $forecast = Retention::whereKey($record->forecast_id)->lockForUpdate()->firstOrFail();
            if ($forecast->status === 'planned') {
                $forecast->fill(['status' => 'superseded', 'active_key' => null, 'version' => $forecast->version + 1])->save();
            }
        }
        app(AuditService::class)->record($entry->posted_by, 'retention.applied', 'retention', $record->id, ['entry_id' => $entry->id]);
    }

    public function validateReversal(JournalEntry $original, string $date): void
    {
        $effect = $original->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'retention') {
            if (($effect['kind'] ?? null) === 'note' && !$effect['credit']) {
                $amounts = [];
                foreach (['base', 'vat'] as $field) {
                    $amounts[$field] = Exact::convert($original->rule_snapshot['document']['original_amounts'][$field],
                        $original->rule_snapshot['rate']['value']);
                }
                $this->checkCreditNote(SourceDocument::findOrFail($effect['invoice_id']), $amounts, $date);
                return;
            }
            $invoices = ($effect['kind'] ?? null) === 'opening'
                ? OpenItem::where('origin_entry_id', $original->id)->whereNotNull('source_document_id')->distinct()->pluck('source_document_id')->all()
                : array_filter([$original->source_document_id]);
            if ($invoices && Retention::whereIn('source_document_id', $invoices)->whereIn('status', ['applied', 'reversed'])
                ->where(fn($query) => $query->whereNull('reversal_entry_id')->orWhereIn('reversal_entry_id',
                    JournalEntry::whereNotNull('posted_at')->where('accounting_date', '>', $date)->select('id')))->exists()) {
                throw new ApiProblem('INVOICE_HAS_APPLIED_RETENTIONS', 'Reversa las retenciones de la factura con una fecha igual o anterior a su reverso.', 409);
            }
            return;
        }
        $record = Retention::findOrFail($effect['retention_id']);
        $minimum = $original->accounting_date->format('Y-m-d');
        if (isset($record->snapshot['native'])) {
            $sourceDate = app(NativeRetentionSource::class)->reversalDate(SourceDocument::findOrFail($effect['invoice_id']),
                $record->snapshot['native']['id']);
            if ($sourceDate) { $minimum = max($minimum, $sourceDate); }
        }
        if ($record->status !== 'applied' || $date < $minimum || $date > now('America/Caracas')->format('Y-m-d')) {
            throw new ApiProblem('RETENTION_REVERSAL_DATE', 'El reverso requiere un comprobante aplicado y una fecha igual o posterior a su aplicación y reversión de origen.');
        }
    }

    public function reverse(JournalEntry $original, JournalEntry $reverse): void
    {
        $record = Retention::where('journal_entry_id', $original->id)->lockForUpdate()->first();
        if (!$record) { return; }
        $record->fill(['status' => 'reversed', 'reversal_entry_id' => $reverse->id, 'active_key' => null, 'version' => $record->version + 1])->save();
        $native = $record->snapshot['native']['id'] ?? null;
        if ($record->forecast_id && (!$native || app(NativeRetentionSource::class)->reversalDate(
            SourceDocument::findOrFail($record->source_document_id), $native))) {
            $forecast = Retention::whereKey($record->forecast_id)->lockForUpdate()->firstOrFail();
            $key = hash('sha256', implode('|', [$record->source_document_id, $record->kind, $record->direction, 'forecast']));
            if ($forecast->status === 'superseded' && !Retention::where('active_key', $key)->exists()) {
                $forecast->fill(['status' => 'planned', 'active_key' => $key, 'version' => $forecast->version + 1])->save();
                app(AuditService::class)->record($reverse->posted_by, 'retention.forecast_restored', 'retention', $forecast->id,
                    ['reversal_entry_id' => $reverse->id]);
            }
        }
        app(AuditService::class)->record($reverse->posted_by, 'retention.reversed', 'retention', $record->id,
            ['entry_id' => $original->id, 'reversal_entry_id' => $reverse->id]);
    }

    public function resource(Retention $record): array
    {
        $row = $record->toArray();
        unset($row['active_key']);
        if ($snapshot = $record->snapshot) {
            $row['base_amount'] = D::represent($snapshot['exact']['base']);
            $row['rate_percent'] = D::represent($snapshot['exact']['percentage']);
            $row['amount'] = D::represent($snapshot['exact']['amount']);
            $row['subtrahend'] = D::represent($snapshot['exact']['subtrahend']);
            $row['applied_original'] = D::represent($snapshot['exact']['applied_amount']);
        }
        return $row;
    }
}
