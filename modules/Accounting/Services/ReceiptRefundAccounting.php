<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, OpenItemNature};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, Settlement};
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};

final class ReceiptRefundAccounting
{
    public function preview(int $id): array
    {
        return DB::readSnapshot(function () use ($id) {
            $source = app(NativeReceiptRefund::class)->observe($id, allowReversed: true);
            $record = Settlement::where('native_refund_id', $id)->first();
            $item = $this->item($source);
            return ['source' => $source, 'source_hash' => ReconciliationHash::content($source),
                'open_item' => $item?->only(['id', 'status', 'remaining_original', 'remaining_book']),
                'settlement' => $record?->only(['id', 'status', 'journal_entry_id'])];
        });
    }

    public function prepare(int $id, array $proposal, int $actor, ?int $version): JournalEntry
    {
        return DB::transaction(function () use ($id, $proposal, $actor, $version) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $source = app(NativeReceiptRefund::class)->observe($id, true);
            if (!hash_equals(ReconciliationHash::content($source), $proposal['source_hash'])) {
                throw new ApiProblem('RECEIPT_REFUND_CHANGED', 'La evidencia de la devolución cambió en SAB. Consulta de nuevo antes de preparar.', 409);
            }
            $date = $proposal['accounting_date'];
            if ($date < $source['date'] || $date > now('America/Caracas')->format('Y-m-d') ||
                $date !== $source['date'] && mb_strlen(trim($proposal['date_reason'] ?? '')) < 10) {
                throw new ApiProblem('RECEIPT_REFUND_DATE', 'Usa una fecha contable desde la devolución y documenta cualquier diferencia.');
            }
            if (mb_strlen(trim($proposal['destination_reference'] ?? '')) < 10) {
                throw new ApiProblem('RECEIPT_REFUND_DESTINATION_REVIEW', 'Documenta la correspondencia entre el destino de SAB y la cuenta contable.');
            }
            $item = $this->item($source);
            if (!$item) {
                throw new ApiProblem('RECEIPT_REFUND_CREDIT_REQUIRED', 'Contabiliza primero la nota de crédito y verifica el saldo a favor de este cliente.', 409);
            }
            app(PurchaseClaimMutex::class)->items([$item->id], [$source['note_id'], $source['invoice_id']]);
            $this->assertItem($item->fresh(), $source);
            $this->assertCashAccount(Account::findOrFail($proposal['cash_account_id']), $source);
            $rate = $source['exchange_rate'];
            $input = [
                'entry_id' => $proposal['entry_id'] ?? null, 'direction' => 'refund_receivable',
                'accounting_date' => $date, 'reference' => 'SAB-DEV-' . $source['id'],
                'third_party_id' => $source['third_party_id'], 'cash_account_id' => $proposal['cash_account_id'],
                'currency' => $source['cash_currency'], 'amount' => D::represent($source['cash_amount']),
                'exchange_rate' => $source['cash_currency'] === 'VES' ? '1' : $rate,
                'exchange_date' => $source['date'], 'exchange_source' => $source['exchange_source'],
                'rate_reason' => 'Medición de la salida según la tasa registrada en SAB.',
                'evidence_reference' => trim($proposal['destination_reference']),
                'tax_review_reference' => trim($proposal['date_reason'] ?? '') ?: 'Fecha contable igual a la de la devolución de principal en SAB.',
                'gain_account_id' => $proposal['gain_account_id'] ?? null, 'loss_account_id' => $proposal['loss_account_id'] ?? null,
                'applications' => [['open_item_id' => $item->id, 'original_amount' => D::represent($source['document_amount']),
                    'measurement_rate' => $source['document_currency'] === 'VES' ? '1' : $rate]],
            ];
            return app(SettlementService::class)->prepare($input, $actor, $version, nativeRefund: [
                'source' => $source, 'rounding_account_id' => $proposal['rounding_account_id'] ?? null,
            ]);
        }, 5);
    }

    public function assertCashAccount(Account $account, array $source): void
    {
        $expected = $source['movement']['method']['collection_kind'] === 'cash' ? 'cash' : 'bank';
        if (!$account->active || !$account->posting || $account->auxiliary !== $expected) {
            throw new ApiProblem('RECEIPT_REFUND_DESTINATION_ACCOUNT', 'La cuenta de salida debe corresponder al destino verificado de SAB.');
        }
    }

    private function item(array $source): ?OpenItem
    {
        $items = OpenItem::where('source_document_id', $source['note_id'])->where('side', 'receivable')
            ->where('nature', OpenItemNature::CREDIT)->where('status', '!=', 'reversed')->limit(2)->get();
        return $items->count() === 1 ? $items->first() : null;
    }

    public function assertItem(OpenItem $item, array $source): void
    {
        $entry = $item->origin_entry_id ? JournalEntry::find($item->origin_entry_id) : null;
        $effect = $entry?->metadata['financial_effect'] ?? [];
        if (!app(NoteAccounting::class)->createdCredit($item) || $item->is_opening || $item->side !== 'receivable' ||
            $item->source_document_id !== $source['note_id'] || $item->third_party_id !== $source['third_party_id'] ||
            $item->currency !== $source['document_currency'] || !($effect['credit'] ?? false) ||
            ($effect['invoice_id'] ?? null) !== $source['invoice_id'] || $entry->source_revision !== $source['note_revision'] ||
            $entry->reversal()->whereNotNull('posted_at')->exists()) {
            throw new ApiProblem('RECEIPT_REFUND_CREDIT_REQUIRED', 'La devolución requiere el saldo a favor acreditado por esta nota y factura.', 409);
        }
    }

    public function roundingLine(array $options, string $party, BigDecimal $difference): array
    {
        $account = isset($options['rounding_account_id']) ? Account::find($options['rounding_account_id']) : null;
        if (!$account || !$account->active || !$account->posting || $account->auxiliary !== 'rounding') {
            throw new ApiProblem('RECEIPT_REFUND_ROUNDING_ACCOUNT', 'Selecciona la cuenta que registra el redondeo de la conversión de SAB.');
        }
        // The native snapshot verifies the original conversion and its adjustment.
        // Recognize this cent reconciliation separately from carrying-value FX.
        return FinancialEffects::line($account->id, $party, (string) $difference->abs(), $difference->isPositive(),
            'Diferencia de redondeo entre la salida y la aplicación registrada en SAB.');
    }

    public function validate(Settlement $record, array $effect): void
    {
        $frozen = $effect['native_refund']['source'] ?? null;
        if (!$frozen || (string) $record->native_refund_id !== $frozen['id']) {
            throw new ApiProblem('RECEIPT_REFUND_CHANGED', 'Falta la evidencia de origen de esta devolución.', 409);
        }
        $current = app(NativeReceiptRefund::class)->observe((int) $frozen['id'], true);
        if (!hash_equals(ReconciliationHash::content($frozen), ReconciliationHash::content($current))) {
            throw new ApiProblem('RECEIPT_REFUND_CHANGED', 'La evidencia de SAB cambió. Regenera la propuesta y vuelve a aprobar.', 409);
        }
        $this->assertItem(OpenItem::findOrFail($effect['allocations'][0]['open_item_id']), $current);
        $this->assertCashAccount(Account::findOrFail($effect['input']['cash_account_id']), $current);
    }

    public function validateReversal(array $frozen, string $date): void
    {
        $current = app(NativeReceiptRefund::class)->observe((int) $frozen['id'], true, true);
        if (!$current['reversal']) {
            throw new ApiProblem('RECEIPT_REFUND_NATIVE_REVERSAL_REQUIRED', 'Verifica el reverso de esta devolución en SAB antes de reversar su asiento.', 409);
        }
        if ($date < $current['reversal']['date']) {
            throw new ApiProblem('RECEIPT_REFUND_REVERSAL_DATE', 'El reverso contable requiere una fecha igual o posterior al reverso en SAB.');
        }
        if ($this->evidenceHash($frozen) !== $this->evidenceHash($current)) {
            throw new ApiProblem('RECEIPT_REFUND_CHANGED', 'La devolución reversada en SAB difiere de la evidencia del asiento. Revisa su identidad e importes.', 409);
        }
    }

    public function evidenceHash(array $source): string
    {
        return ReconciliationHash::content(array_diff_key($source, array_flip(['note_revision', 'invoice_revision', 'reversal'])));
    }

    public function comparison(array $source, string $to): array
    {
        $settlement = Settlement::where('native_refund_id', $source['id'])->first();
        $entry = $settlement ? JournalEntry::find($settlement->journal_entry_id) : null;
        $effect = $entry?->metadata['financial_effect'] ?? [];
        $evidence = $effect['native_refund']['source'] ?? null;
        if (!$entry?->posted_at || $entry->accounting_date->format('Y-m-d') > $to) {
            return ['status' => 'pending', 'entry_id' => $entry?->id];
        }
        $bookReversal = $entry->reversal()->whereDate('accounting_date', '<=', $to)->whereNotNull('posted_at')->first();
        $sourceReversed = !empty($source['reversal']) && $source['reversal']['date'] <= $to;
        $bookReversalDate = $bookReversal?->accounting_date->toDateString();
        $matched = $evidence && is_array($effect['lines'] ?? null) &&
            $this->evidenceHash($evidence) === $this->evidenceHash($source) &&
            $sourceReversed === ($bookReversal !== null) &&
            ($bookReversalDate === null || $bookReversalDate >= $source['reversal']['date']);
        if ($matched) {
            try {
                $lines = $entry->lines()->get();
                FinancialEffects::sameLines($lines, $effect['lines']);
                if ($bookReversal) {
                    $inverted = $lines->map(fn($line) => [...$line->toArray(),
                        'debit' => $line->credit, 'credit' => $line->debit])->all();
                    FinancialEffects::sameLines($bookReversal->lines()->get(), $inverted);
                }
            } catch (ApiProblem) {
                $matched = false;
            }
        }
        return ['status' => $matched ? 'matched' : 'review_required', 'entry_id' => $entry->id, 'entry_reference' => $entry->reference,
            'accounting_date' => $entry->accounting_date->format('Y-m-d'), 'reversal_id' => $bookReversal?->id,
            'reversal_accounting_date' => $bookReversalDate];
    }
}
