<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Exact, OpenItemNature};
use Modules\Accounting\Models\{Account, FiscalRecord, JournalEntry, OpenItem, Settlement, SourceDocument};
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};

final class IgtfReceiptAccounting
{
    public function postedChange(array $source, string $entryId, ?JournalEntry $reversal = null): ?array
    {
        DB::assertReadSnapshot();
        $entry = JournalEntry::find($entryId);
        if (!$entry || !$entry->posted_at || ($reversal && (!$reversal->posted_at || $reversal->reversal_of !== $entry->id))) {
            return null;
        }
        $accounts = $entry->metadata['financial_effect']['igtf']['accounts']['change_accounts'] ?? [];
        return app(ReceiptChangeJournalLines::class)->posted($entry, $reversal, $source['change'], $accounts,
            $source['exchange_rate'], $source['principal_number']);
    }

    /** Historical journal evidence remains owned by this book when SAB cannot be observed. */
    public function receiptBookHistory(int $paymentId): ?array
    {
        DB::assertReadSnapshot();
        $settlement = Settlement::where('igtf_parent_id', $paymentId)->first();
        if (!$settlement) { return null; }

        $entry = JournalEntry::find($settlement->journal_entry_id);
        $effect = $entry?->metadata['financial_effect'] ?? [];
        $source = $effect['igtf']['source'] ?? [];
        if (!$entry?->posted_at) { return null; }
        if (($effect['kind'] ?? null) !== 'settlement' ||
            $entry->accounting_date->toDateString() !== ($effect['accounting_date'] ?? null) ||
            $settlement->reference_hash !== ($effect['reference_hash'] ?? null) ||
            (string) ($source['payment_id'] ?? '') !== (string) $paymentId ||
            (string) ($source['derived_payment_id'] ?? '') !== (string) $settlement->igtf_derived_id ||
            !in_array($source['received_currency'] ?? null, ['USD', 'VES'], true) ||
            !is_array($effect['lines'] ?? null) || !is_array($effect['input'] ?? null) ||
            !is_array($effect['igtf']['accounts'] ?? null) ||
            !hash_equals((string) $settlement->data_hash, ReconciliationHash::content([
                'input' => array_diff_key($effect['input'], ['entry_id' => null]),
                'igtf' => ['source' => $source, ...$effect['igtf']['accounts']],
            ]))) {
            return [];
        }

        $reversal = $entry->reversal()->whereNotNull('posted_at')->first();
        if ($settlement->status !== ($reversal ? 'reversed' : 'posted')) { return []; }
        try {
            $lines = $entry->lines()->get();
            FinancialEffects::sameLines($lines, $effect['lines']);
            if ($reversal) {
                if ($reversal->accounting_date->lt($entry->accounting_date)) { return []; }
                $inverted = $lines->map(fn($line) => [...$line->toArray(),
                    'debit' => $line->credit, 'credit' => $line->debit])->all();
                FinancialEffects::sameLines($reversal->lines()->get(), $inverted);
            }
            $amount = D::of($source['received_tax'] ?? null);
            if (!$amount->isPositive()) { return []; }
        } catch (ApiProblem | \Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
            return [];
        }

        $postings = ['original' => $entry];
        if ($reversal) { $postings['reversal'] = $reversal; }
        $history = ['currency' => $source['received_currency'], 'received_tax' => D::fraction($amount),
            'postings' => [], 'change' => [], 'native_reversal' => null, 'source' => $source];
        try {
            $native = app(NativeIgtfReceipt::class)->historicalTaxReversal($source);
            if (!$reversal || $native['date'] <= $reversal->accounting_date->toDateString()) {
                $history['native_reversal'] = $native;
            }
        } catch (ApiProblem) {
            // Journal evidence is independent of a verifiable native reversal.
        }
        foreach ($postings as $kind => $posting) {
            $history['postings'][$kind] = ['entry_id' => $posting->id, 'reference' => $posting->reference,
                'accounting_date' => $posting->accounting_date->toDateString()];
            if (!empty($source['change'])) {
                $history['change'][$kind] = $this->postedChange($source, $entry->id, $kind === 'reversal' ? $posting : null);
            }
        }
        return $history;
    }

    public function preview(int $paymentId, ?string $through = null): array
    {
        return DB::readSnapshot(function () use ($paymentId, $through) {
            $source = app(NativeIgtfReceipt::class)->observe($paymentId);
            $record = Settlement::where('igtf_parent_id', $paymentId)->first();
            return ['source' => $source, 'source_hash' => ReconciliationHash::content($source),
                'settlement' => $record?->only(['id', 'status', 'journal_entry_id']),
                'comparison' => $this->comparison($source, $record, $through)];
        });
    }

    /** Find the posted original receipt for this exact tax. The refund has its own effect. */
    public function refundOriginalReceipt(array $refund, string $to): array
    {
        DB::assertReadSnapshot();
        $paymentId = (int) $refund['receipt']['id'];
        if (!Settlement::where('igtf_parent_id', $paymentId)->exists()) { return ['status' => 'missing']; }

        try {
            $preview = $this->preview($paymentId);
        } catch (ApiProblem) {
            return ['status' => 'requires_review'];
        }
        $source = $preview['source'];
        $comparison = $preview['comparison'];
        if ($comparison['status'] !== 'matched' || $source['tax_id'] !== $refund['igtf']['tax_id'] ||
            $source['native_invoice_id'] !== $refund['native_invoice_id'] ||
            $source['source_company_id'] !== $refund['source_company_id']) {
            return ['status' => 'requires_review'];
        }
        $entry = JournalEntry::find($comparison['entry_id']);
        if (!$entry || $entry->accounting_date->toDateString() > min($refund['date'], $to)) {
            return ['status' => 'requires_review'];
        }
        $recognition = $this->refundTaxRecognition($source, $entry);
        return ['status' => 'matched', 'entry_id' => $entry->id, 'entry_reference' => $entry->reference,
            'accounting_date' => $entry->accounting_date->toDateString(),
            'tax_document_id' => $source['tax_document_id'], 'mode' => $source['mode'],
            'recognition' => $recognition,
            'refund_measurement' => $this->refundMeasurement($refund, $source, $recognition)];
    }

    public function refundEntryPlan(int $id, array $input, bool $lock = false): array
    {
        return DB::readSnapshot(function () use ($id, $input, $lock) {
            $source = app(NativeReceiptRefund::class)->observeIgtf($id, $lock);
            $original = $this->refundOriginalReceipt($source, now('America/Caracas')->toDateString());
            $cash = Account::findOrFail($input['cash_account_id']);
            $difference = isset($input['difference_account_id']) ? Account::findOrFail($input['difference_account_id']) : null;
            $lines = $this->refundDraftLines($source, $original, $cash, $difference);
            $references = array_intersect_key($input, ['unremitted_evidence' => true, 'destination_reference' => true]);
            return ['source_refund_id' => (string) $id, 'source_hash' => ReconciliationHash::content([$source, $original, $lines, $references]),
                'original_receipt' => $original, 'lines' => $lines, 'review_references' => $references];
        });
    }

    public function prepareRefundEntry(int $id, array $input, int $actor): JournalEntry
    {
        return DB::transaction(function () use ($id, $input, $actor) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            if ($existing = JournalEntry::where('metadata->financial_effect->kind', 'igtf_refund')
                ->where('metadata->financial_effect->refund_id', (string) $id)->lockForUpdate()->first()) {
                throw new ApiProblem('IGTF_REFUND_ENTRY_EXISTS', 'Ya existe un asiento asociado a esta devolución.', 409, ['entry_id' => $existing->id]);
            }
            $plan = $this->refundEntryPlan($id, $input, true);
            if (!hash_equals($plan['source_hash'], $input['source_hash'])) {
                throw new ApiProblem('IGTF_REFUND_EVIDENCE_CHANGED', 'Consulta nuevamente la propuesta y revisa sus cuentas y evidencias.', 409);
            }
            $source = app(NativeReceiptRefund::class)->observeIgtf($id, true);
            $date = $input['accounting_date'];
            if ($date !== $source['date'] || $date > now('America/Caracas')->toDateString()) {
                throw new ApiProblem('IGTF_REFUND_DATE', 'Usa la fecha del desembolso para preparar este asiento.');
            }
            return app(EntryService::class)->create(['accounting_date' => $date,
                'concept' => 'Devolución de IGTF de SAB · ' . $source['note_number'], 'lines' => $plan['lines'],
                'metadata' => ['financial_effect' => ['kind' => 'igtf_refund', 'refund_id' => (string) $id, 'input' => $input,
                    'source' => $source, 'lines' => $plan['lines'], 'accounting_date' => $date,
                    'original_receipt' => $plan['original_receipt']]]], $actor);
        }, 5);
    }

    public function validateRefundEntry(JournalEntry $entry, array $effect, iterable $lines): void
    {
        $plan = $this->refundEntryPlan((int) $effect['refund_id'], $effect['input'], true);
        if ($entry->accounting_date->toDateString() !== $effect['accounting_date'] ||
            !hash_equals($plan['source_hash'], $effect['input']['source_hash']) ||
            (isset($effect['original_receipt']) && !hash_equals(
                ReconciliationHash::content($plan['original_receipt']), ReconciliationHash::content($effect['original_receipt'])
            ))) {
            throw new ApiProblem('IGTF_REFUND_EVIDENCE_CHANGED', 'Revisa la fecha y la evidencia antes de contabilizar la devolución.', 409);
        }
        FinancialEffects::sameLines($lines, $plan['lines']);
    }

    public function refundEntryComparison(array $source, string $to): array
    {
        DB::assertReadSnapshot();
        $entries = JournalEntry::where('metadata->financial_effect->kind', 'igtf_refund')
            ->where('metadata->financial_effect->refund_id', $source['id'])->limit(2)->get();
        if ($entries->count() > 1) { return ['status' => 'requires_review']; }
        $entry = $entries->first();
        if (!$entry) { return ['status' => 'missing']; }
        $link = ['entry_id' => $entry->id, 'entry_reference' => $entry->reference,
            'accounting_date' => $entry->accounting_date->toDateString()];
        if (!$entry->posted_at || $link['accounting_date'] > $to) {
            return ['status' => 'pending', ...$link];
        }
        $effect = $entry->metadata['financial_effect'];
        $original = [...$source, 'reversal' => null];
        $nativeReversed = isset($source['reversal']['date']) && $source['reversal']['date'] <= $to;
        $bookReversal = $entry->reversal()->whereNotNull('posted_at')->where('accounting_date', '<=', $to)->first();
        $matched = hash_equals(ReconciliationHash::content($effect['source']), ReconciliationHash::content($original)) &&
            $nativeReversed === ($bookReversal !== null) &&
            (!$bookReversal || $bookReversal->accounting_date->toDateString() >= $source['reversal']['date']);
        if (!$matched) { return ['status' => 'requires_review', ...$link]; }

        try {
            $lines = $entry->lines()->get();
            FinancialEffects::sameLines($lines, $effect['lines']);
            if ($bookReversal) {
                $inverted = $lines->map(fn($line) => [...$line->toArray(), 'debit' => $line->credit, 'credit' => $line->debit])->all();
                FinancialEffects::sameLines($bookReversal->lines()->get(), $inverted);
            }
        } catch (ApiProblem) {
            return ['status' => 'requires_review', ...$link];
        }
        $tax = ['status' => 'evidence_unavailable'];
        if (isset($effect['original_receipt'])) {
            $input = $effect['input'];
            $references = array_intersect_key($input, ['unremitted_evidence' => true, 'destination_reference' => true]);
            $digest = ReconciliationHash::content([$effect['source'], $effect['original_receipt'], $effect['lines'], $references]);
            if (hash_equals($digest, $input['source_hash'])) {
                $tax = ['status' => 'matched', 'proof_sha256' => $digest,
                    'original_receipt' => $effect['original_receipt']];
            } else {
                $tax = ['status' => 'requires_review'];
            }
        }
        return ['status' => $bookReversal ? 'reversed' : 'matched', ...$link, 'tax_carrying_comparison' => $tax,
            'reversal_id' => $bookReversal?->id, 'reversal_reference' => $bookReversal?->reference,
            'reversal_accounting_date' => $bookReversal?->accounting_date->toDateString()];
    }

    public function validateRefundReversal(JournalEntry $entry, string $date): void
    {
        $effect = $entry->metadata['financial_effect'] ?? [];
        if (($effect['kind'] ?? null) !== 'igtf_refund') { return; }
        $current = app(NativeReceiptRefund::class)->observeIgtf((int) $effect['refund_id'], true);
        $reversal = $current['reversal'] ?? null;
        $current['reversal'] = null;
        if (!$reversal || $reversal['date'] > $date || $entry->accounting_date->toDateString() > $date ||
            !hash_equals(ReconciliationHash::content($effect['source']), ReconciliationHash::content($current))) {
            throw new ApiProblem('IGTF_REFUND_NATIVE_REVERSAL_REQUIRED', 'Verifica primero el reverso de esta devolución en SAB.', 409);
        }
    }

    public function refundDraftLines(array $refund, array $original, Account $cash, ?Account $difference): array
    {
        $measurement = $original['refund_measurement'] ?? [];
        $recognition = $original['recognition'] ?? [];
        if ($refund['reversal'] || ($measurement['status'] ?? null) !== 'measured' ||
            !($liability = Account::find($recognition['account_id'])) || !$liability->active || !$liability->posting ||
            $liability->auxiliary !== 'igtf_payable') {
            throw new ApiProblem('IGTF_REFUND_RECOGNITION_REQUIRED', 'Verifica el reconocimiento original del IGTF y la vigencia del desembolso.');
        }
        app(ReceiptRefundAccounting::class)->assertCashAccount($cash, $refund);
        $carry = D::of(D::represent($measurement['carrying_amount_ves'], 8));
        $out = D::of(D::represent($measurement['cash_amount_ves'], 8));
        if (!$carry->isPositive() || !$out->isPositive()) {
            throw new ApiProblem('IGTF_REFUND_AMOUNT_REQUIRED', 'Los importes de la devolución deben ser positivos en el libro.');
        }
        $ref = 'SAB-DEV-IGTF-' . $refund['id'];
        $party = $refund['third_party_id'];
        $lines = [
            FinancialEffects::line($liability->id, $party, D::represent($carry, 8), true,
                'Disminución revisada del IGTF por enterar.', reference: $ref),
            FinancialEffects::line($cash->id, $party, D::represent($out, 8), false,
                'Desembolso de la devolución de IGTF en SAB.', $refund['cash_currency'], D::represent($refund['cash_amount']),
                $refund['cash_currency'] === 'VES' ? '1' : $refund['exchange_rate'], $ref),
        ];
        $delta = $out->minus($carry);
        if (!$delta->isZero()) {
            if (!$difference || !$difference->active || !$difference->posting ||
                !in_array($difference->auxiliary, ['rounding', $delta->isPositive() ? 'exchange_loss' : 'exchange_gain'], true)) {
                throw new ApiProblem('IGTF_REFUND_DIFFERENCE_ACCOUNT', 'Selecciona la cuenta revisada para registrar la diferencia de la devolución.');
            }
            if ($difference->auxiliary === 'rounding' && $delta->abs()->isGreaterThan('0.01')) {
                throw new ApiProblem('IGTF_REFUND_DIFFERENCE_ACCOUNT', 'El importe supera la diferencia admitida para redondeo.');
            }
            $lines[] = FinancialEffects::line($difference->id, $party, D::represent($delta->abs(), 8),
                $delta->isPositive(), 'Diferencia revisada de la devolución de IGTF.', reference: $ref);
        }
        return $lines;
    }

    private function refundMeasurement(array $refund, array $source, array $recognition): array
    {
        if ($recognition['status'] !== 'matched' || $refund['document_currency'] !== $source['document_currency']) {
            return ['status' => 'requires_review'];
        }
        $recorded = D::of($source['document_igtf_total']);
        $amount = D::of($refund['document_amount']);
        if (!$recorded->isPositive() || !$amount->isPositive() || $amount->isGreaterThan($recorded)) {
            return ['status' => 'requires_review'];
        }
        $carrying = D::of($recognition['tax_credit_ves'])->multipliedBy($amount)->dividedBy($recorded);
        $cash = D::convert($refund['cash_amount'], $refund['cash_currency'], 'VES', $refund['exchange_rate']);
        return ['status' => 'measured', 'carrying_amount_ves' => D::fraction($carrying),
            'cash_amount_ves' => D::fraction($cash), 'difference_ves' => D::fraction($cash->minus($carrying))];
    }

    private function refundTaxRecognition(array $source, JournalEntry $receipt): array
    {
        $effect = $receipt->metadata['financial_effect'];
        $initial = $source['mode'] === 'initial';
        $entry = $receipt;
        if ($initial) {
            $item = OpenItem::find($effect['allocations'][0]['open_item_id'] ?? '');
            $entry = $item ? JournalEntry::find($item->origin_entry_id) : null;
        }
        if (!$entry?->posted_at || $entry->source_document_id !== $source['tax_document_id'] ||
            $entry->accounting_date->gt($receipt->accounting_date) ||
            $entry->reversal()->whereNotNull('posted_at')->exists()) {
            return ['status' => 'requires_review'];
        }
        $components = array_column($entry->rule_snapshot['rules'] ?? [], 'component');
        $taxKinds = array_values(array_unique(array_column($components, 'tax')));
        if (!in_array('IGTF', $taxKinds, true) || array_diff($taxKinds, ['IVA', 'IGTF'])) {
            return ['status' => 'requires_review'];
        }
        $records = FiscalRecord::where('source_document_id', $source['tax_document_id'])
            ->where('status', 'validated')->limit(2)->get();
        $record = $records->count() === 1 ? $records->first() : null;
        if (!$record) { return ['status' => 'requires_review']; }
        $row = ['id' => $record->id, 'document_id' => $record->source_document_id, 'kind' => $record->kind,
            'status' => $record->status, 'number' => $record->rule_snapshot['document']['number'] ?? null,
            'rule_snapshot' => $record->rule_snapshot, ...$record->projectedAmounts()];
        $evidence = app(FiscalRegisterLedger::class)->evidence([$row])[$record->id];
        $comparison = collect($evidence['entries'])->firstWhere('entry_id', $entry->id)['amount_comparison'] ?? null;
        if ($evidence['status'] !== 'snapshot_linked' || ($comparison['status'] ?? null) !== 'matched') {
            return ['status' => 'requires_review'];
        }
        $description = $initial ? FiscalDocumentLines::OTHER : FiscalDocumentLines::IGTF_PAYABLE;
        $lines = $entry->lines()->where('description', $description)->limit(2)->get();
        $line = $lines->count() === 1 ? $lines->first() : null;
        $account = $line ? Account::find($line->account_id) : null;
        if (!$account || $account->kind !== 'liability' || $account->auxiliary !== 'igtf_payable') {
            return ['status' => 'requires_review'];
        }
        return ['status' => 'matched', 'entry_id' => $entry->id, 'entry_reference' => $entry->reference,
            'line_id' => $line->id, 'account_id' => $account->id, 'tax_credit_ves' => $line->credit];
    }

    /** Compare a verified source observation with the effect preserved in the book. */
    private function comparison(array $source, ?Settlement $settlement, ?string $through = null): array
    {
        DB::assertReadSnapshot();
        if (!$settlement) { return ['status' => 'missing']; }

        $entry = JournalEntry::find($settlement->journal_entry_id);
        $accountingDate = $entry?->accounting_date->toDateString();
        $effect = $entry?->metadata['financial_effect'] ?? [];
        $frozen = $effect['igtf']['source'] ?? null;
        $status = 'review_required';
        $current = $source;
        // Posting the IGTF note increments its local version. The separate
        // evidence hash still binds the source revision and payment operands.
        if (is_array($frozen) && isset($frozen['derived_application_evidence_hash'])) {
            unset($current['derived_application_hash'], $frozen['derived_application_hash']);
        } else {
            unset($current['derived_application_evidence_hash']);
        }
        if ($entry && ($effect['kind'] ?? null) === 'settlement' && $settlement->reference_hash === ($effect['reference_hash'] ?? null) &&
            (string) $settlement->igtf_derived_id === $source['derived_payment_id'] &&
            is_array($frozen) && hash_equals(ReconciliationHash::content($frozen), ReconciliationHash::content($current))) {
            if ($settlement->status === 'posted' && $entry->posted_at &&
                !JournalEntry::where('reversal_of', $entry->id)->whereNotNull('posted_at')->exists()) {
                $status = $through !== null && $accountingDate > $through ? 'pending' : 'matched';
                if ($status === 'matched' && $through !== null) {
                    try {
                        FinancialEffects::sameLines($entry->lines()->get(), $effect['lines'] ?? []);
                    } catch (ApiProblem) {
                        $status = 'review_required';
                    }
                }
            } elseif (!$entry->posted_at && $settlement->status === 'draft') {
                $status = 'pending';
            }
        }
        return ['status' => $status, 'settlement_id' => $settlement->id,
            'entry_id' => $entry?->id, 'entry_reference' => $entry?->reference,
            ...($through !== null ? ['accounting_date' => $accountingDate] : []),
            ...($through !== null && $status === 'matched' && $accountingDate !== $source['date']
                ? ['date_reason' => $effect['input']['tax_review_reference'] ?? null] : [])];
    }

    public function prepare(int $paymentId, array $proposal, int $actor, ?int $version): JournalEntry
    {
        return DB::transaction(function () use ($paymentId, $proposal, $actor, $version) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $source = app(NativeIgtfReceipt::class)->observe($paymentId, true);
            if (!hash_equals(ReconciliationHash::content($source), $proposal['source_hash']) &&
                !hash_equals(ReconciliationHash::content(array_diff_key($source, ['derived_application_evidence_hash' => true])), $proposal['source_hash'])) {
                throw new ApiProblem('IGTF_SOURCE_CHANGED', 'El cobro o su documento cambió. Consulta de nuevo antes de preparar.', 409);
            }
            $date = $proposal['accounting_date'];
            if ($date < $source['date'] || $date > now('America/Caracas')->format('Y-m-d') ||
                $date !== $source['date'] && mb_strlen(trim($proposal['date_reason'] ?? '')) < 10) {
                throw new ApiProblem('IGTF_ACCOUNTING_DATE', 'Usa una fecha desde el cobro y documenta la diferencia si se contabiliza otro día.');
            }
            if (mb_strlen(trim($proposal['destination_reference'])) < 10) {
                throw new ApiProblem('IGTF_DESTINATION_REVIEW', 'Conserva el soporte que vincula el destino de SAB y la cuenta del libro.');
            }
            $items = OpenItem::where('source_document_id', $source['principal_document_id'])->where('side', 'receivable')
                ->where('nature', OpenItemNature::DEBT)->where('status', '!=', 'reversed')->limit(2)->get();
            if ($items->count() !== 1) {
                throw new ApiProblem('IGTF_PRINCIPAL_REQUIRED', 'El documento cobrado requiere una partida de cliente identificada en el libro.', 409);
            }
            $item = $items->first();
            $taxId = $source['tax_document_id'];
            $documents = app(PurchaseClaimMutex::class)->items([$item->id], [$taxId]);
            $target = $documents->find($taxId);
            $this->assertFiscalBasis($source, $target, $item);
            $this->assertUnreserved($source);

            $physical = D::represent($source['physical_cash']);
            $rate = $source['exchange_rate'];
            $receiptCurrency = $source['received_currency'];
            $measurement = $source['document_currency'] === 'VES' ? '1' : $rate;
            $applied = D::of($source['principal_application']);
            if ($source['mode'] === 'initial') { $applied = $applied->plus(D::of($source['tax_application'])); }
            $input = [
                'entry_id' => $proposal['entry_id'] ?? null, 'direction' => 'receipt',
                'accounting_date' => $date, 'reference' => 'SAB-IGTF-' . $source['payment_id'],
                'third_party_id' => $source['third_party_id'], 'cash_account_id' => $proposal['cash_account_id'],
                'currency' => $receiptCurrency, 'amount' => $physical, 'exchange_rate' => $receiptCurrency === 'VES' ? '1' : $rate,
                'exchange_source' => $source['exchange_source'] ?: 'Tasa conservada en el cobro de SAB',
                'exchange_date' => $source['exchange_date'] ?: $source['date'],
                'evidence_reference' => trim($proposal['destination_reference']),
                'rate_reason' => 'Tasa VES por USD conservada en la observación del cobro de SAB.',
                'tax_review_reference' => trim($proposal['date_reason'] ?? '') ?: 'Fecha contable igual a la fecha del cobro de SAB.',
                'gain_account_id' => $proposal['gain_account_id'] ?? null, 'loss_account_id' => $proposal['loss_account_id'] ?? null,
                'applications' => [['open_item_id' => $item->id, 'original_amount' => D::represent($applied),
                    'measurement_rate' => $measurement]],
            ];
            if ($input['exchange_date'] > $date) {
                throw new ApiProblem('IGTF_EXCHANGE_DATE', 'La tasa conservada por SAB es posterior al asiento.');
            }
            $options = ['source' => $source, 'tax_account_id' => $proposal['tax_account_id'] ?? null,
                'rounding_account_id' => $proposal['rounding_account_id'] ?? null,
                'change_accounts' => $proposal['change_accounts'] ?? []];
            return app(SettlementService::class)->prepare($input, $actor, $version, $options);
        }, 5);
    }

    private function assertFiscalBasis(array $source, SourceDocument $target, OpenItem $item): void
    {
        $initial = $source['mode'] === 'initial';
        $origin = $item->origin_entry_id ? JournalEntry::find($item->origin_entry_id) : null;
        if (!$origin?->posted_at || $item->third_party_id !== $source['third_party_id'] ||
            $item->currency !== $source['document_currency'] ||
            $target->fiscal_date->format('Y-m-d') > $source['date']) {
            throw new ApiProblem('IGTF_FISCAL_BASIS', 'Revisa la partida, tercero, moneda y fecha fiscal del documento de SAB.', 409);
        }
        $review = $initial ? $origin->rule_snapshot : ($target->metadata['validation'] ?? null);
        $components = array_column($review['rules'] ?? [], 'component');
        $declared = D::sum(array_map(fn($component) => $component['amount'],
            array_filter($components, fn($component) => ($component['tax'] ?? null) === 'IGTF')));
        if ($target->currency !== $source['document_currency'] ||
            ($review['source_revision'] ?? null) !== $target->source_revision ||
            !$declared->isPositive() || D::represent($declared) !== D::represent($source['document_igtf_total'])) {
            throw new ApiProblem('IGTF_FISCAL_BASIS', 'La revisión fiscal debe identificar el mismo IGTF que conserva SAB para ese documento.', 409);
        }
        if ($initial) {
            if ($origin->source_document_id !== $target->id || $origin->source_revision !== $target->source_revision ||
                $origin->reversal()->whereNotNull('posted_at')->exists()) {
                throw new ApiProblem('IGTF_INITIAL_INVOICE_REQUIRED', 'El IGTF inicial requiere la factura contabilizada con el impuesto reconocido.', 409);
            }
            return;
        }
        $relation = $review['note_relation'] ?? [];
        if (!in_array($target->status, ['validated', 'proposed'], true) ||
            ($relation['native_purpose'] ?? null) !== 'igtf' ||
            ($relation['native_note_id'] ?? null) !== $source['tax_note']['id'] ||
            (string) ($relation['native_invoice_id'] ?? '') !== $source['native_invoice_id'] ||
            !D::of($target->amounts['base'])->isZero() || !D::of($target->amounts['vat'])->isZero() ||
            D::represent($target->amounts['total'], 2) !== D::represent($source['tax_application'], 2) ||
            D::represent($target->amounts['total'], 2) !== D::represent($declared, 2)) {
            throw new ApiProblem('IGTF_TAX_NOTE_REQUIRED', 'Valida la nota de débito de IGTF y su factura de referencia antes de aplicar el cobro.', 409);
        }
    }

    public function assertUnreserved(array $source): void
    {
        $book = app(PaymentMatchBook::class);
        foreach (['cash' => [$source['payment_id']], 'application' => [$source['payment_id'], $source['derived_payment_id']]] as $purpose => $ids) {
            foreach ($ids as $id) {
                $state = $book->endpoint($purpose, 'source', 'document_payments:' . $id);
                if ($state['active']) {
                    throw new ApiProblem('IGTF_RECEIPT_ALREADY_LINKED', 'El cobro o su aplicación ya tienen un vínculo. Revisa su contabilización antes de preparar otro efecto.', 409);
                }
            }
        }
    }

    public function completePlan(array $options, Account $cash, OpenItem $item, BigDecimal $gross, BigDecimal $applied, string $date): array
    {
        $source = $options['source'];
        $party = $item->third_party_id;
        $changeLines = app(ReceiptChangeJournalLines::class);
        $changeLines->assertDestination($cash, $source['movement'], 'IGTF');
        $plan = $changeLines->build($source['change'], $options['change_accounts'] ?? [], $source['exchange_rate'],
            $party, $source['principal_number'], 'IGTF');
        $lines = $plan['lines'];
        $net = $gross->minus($plan['book_total']);
        $taxItem = null;
        if ($source['mode'] === 'subsequent') {
            $note = SourceDocument::findOrFail($source['tax_document_id']);
            $tax = isset($options['tax_account_id']) ? Account::find($options['tax_account_id']) : null;
            if (!$tax || !$tax->active || !$tax->posting || $tax->kind !== 'liability' ||
                $tax->auxiliary !== 'igtf_payable') {
                throw new ApiProblem('IGTF_TAX_ACCOUNT_REQUIRED', 'Selecciona una cuenta activa de IGTF por enterar para la nota de débito.');
            }
            $reference = $note->number;
            $original = D::represent($source['tax_application']);
            $book = $note->fiscal_amounts['total'];
            $rate = $note->exchange_rate;
            $lines[] = FinancialEffects::line($item->account_id, $party, $book, true, FiscalDocumentLines::IGTF_RECEIVABLE,
                $note->currency, $original, $rate, $reference);
            $lines[] = FinancialEffects::line($tax->id, $party, $book, false, FiscalDocumentLines::IGTF_PAYABLE,
                $note->currency, $original, $rate, $reference);
            $lines[] = FinancialEffects::line($item->account_id, $party, $book, false, FiscalDocumentLines::IGTF_APPLICATION,
                $note->currency, $original, $rate, $reference);
            $applied = $applied->plus($book);
            $taxItem = ['source_document_id' => $note->id, 'third_party_id' => $party, 'account_id' => $item->account_id,
                'currency' => $note->currency, 'reference' => $reference, 'issue_date' => $note->issue_date->format('Y-m-d'),
                'original_amount' => $original, 'book_amount' => $book, 'settlement_date' => $date];
        }
        $difference = $net->minus($applied);
        if (!$difference->isZero()) {
            $limit = BigDecimal::of('0.01')->multipliedBy(count($source['change']) + 1);
            $account = isset($options['rounding_account_id']) ? Account::find($options['rounding_account_id']) : null;
            if ($difference->abs()->isGreaterThan($limit) || !$account || !$account->active || !$account->posting ||
                $account->auxiliary !== 'rounding') {
                throw new ApiProblem('IGTF_CASH_CONVERSION_REVIEW', 'Revisa las conversiones con el cobro bruto, el vuelto y las aplicaciones. Selecciona una cuenta de redondeo si corresponde.');
            }
            $lines[] = FinancialEffects::line($account->id, $party, (string) $difference->abs(), $difference->isNegative(),
                'Diferencia de céntimos por la conversión del cobro y sus aplicaciones.');
        }
        return ['lines' => $lines, 'tax_item' => $taxItem, 'source' => $source,
            'accounts' => array_diff_key($options, ['source' => null])];
    }

    public function validate(JournalEntry $entry, Settlement $record, array $effect): void
    {
        $frozen = $effect['igtf']['source'] ?? [];
        if (!$frozen) {
            throw new ApiProblem('IGTF_SOURCE_CHANGED', 'Falta la evidencia de origen del cobro con IGTF.', 409);
        }
        $current = app(NativeIgtfReceipt::class)->observe((int) $frozen['payment_id'], true);
        if (!isset($frozen['derived_application_evidence_hash'])) {
            unset($current['derived_application_evidence_hash']);
        }
        if ((int) $record->igtf_parent_id !== (int) $frozen['payment_id'] ||
            (int) $record->igtf_derived_id !== (int) $frozen['derived_payment_id'] ||
            ReconciliationHash::content($current) !== ReconciliationHash::content($frozen)) {
            throw new ApiProblem('IGTF_SOURCE_CHANGED', 'La evidencia del cobro cambió. Regenera la propuesta y vuelve a aprobar.', 409);
        }
        $this->assertUnreserved($current);
        $target = SourceDocument::findOrFail($current['tax_document_id']);
        $item = OpenItem::findOrFail($effect['allocations'][0]['open_item_id']);
        $this->assertFiscalBasis($current, $target, $item);
        if ($current['mode'] === 'subsequent' &&
            ($entry->source_document_id !== $target->id || $entry->rule_snapshot != $target->metadata['validation'])) {
            throw new ApiProblem('IGTF_TAX_NOTE_REQUIRED', 'La propuesta debe conservar la versión fiscal aprobada de la nota de IGTF.', 409);
        }
    }

    public function applyTaxNote(JournalEntry $entry, Settlement $settlement, array $tax): void
    {
        $item = OpenItem::create([...array_intersect_key($tax, array_flip(['source_document_id', 'third_party_id', 'account_id',
            'currency', 'reference', 'issue_date', 'original_amount', 'book_amount'])),
            'origin_entry_id' => $entry->id, 'side' => 'receivable', 'remaining_original' => '0', 'remaining_book' => '0',
            'status' => 'settled']);
        \Modules\Accounting\Models\SettlementAllocation::create(['open_item_id' => $item->id,
            'journal_entry_id' => $entry->id, 'settlement_date' => $tax['settlement_date'],
            'original_amount' => $tax['original_amount'], 'book_amount' => $tax['book_amount'],
            'settlement_amount' => $tax['book_amount'], 'exchange_difference' => '0',
            'source_key' => $settlement->id . '|' . $item->id]);
    }

    public function validateMatch(string $kind, int $origin, string $purpose, array $ledger): void
    {
        $settlement = Settlement::findOrFail($ledger['settlement_id']);
        $claim = $kind === 'sales' ? Settlement::where(fn($query) => $query->where('igtf_parent_id', $origin)
            ->orWhere('igtf_derived_id', $origin))->first() : null;
        if (!$claim && !$settlement->igtf_parent_id) { return; }
        if (!$claim || $claim->id !== $settlement->id || $claim->status !== 'posted' ||
            $purpose === 'cash' && (int) $claim->igtf_parent_id !== $origin) {
            throw new ApiProblem('IGTF_MATCH_RESERVED', 'Este cobro o aplicación pertenece al comprobante de IGTF identificado. Revisa ese vínculo.', 409);
        }
    }

    public function reverse(JournalEntry $original, JournalEntry $reversal): void
    {
        $source = $original->metadata['financial_effect']['igtf']['source'];
        if ($source['mode'] === 'subsequent') {
            $document = SourceDocument::whereKey($source['tax_document_id'])->lockForUpdate()->firstOrFail();
            $document->status = 'voided';
            $document->version++;
            $document->save();
            FiscalRecord::where('source_document_id', $document->id)->whereIn('status', ['validated', 'source_changed'])
                ->update(['status' => 'voided']);
        }
        app(AuditService::class)->record($reversal->posted_by, 'igtf.receipt_reversed', 'journal_entry', $original->id,
            ['reversal_entry_id' => $reversal->id, 'sab_payment_id' => $source['payment_id'],
                'sab_tax_application_id' => $source['derived_payment_id'], 'tax_document_id' => $source['tax_document_id']]);
    }
}
