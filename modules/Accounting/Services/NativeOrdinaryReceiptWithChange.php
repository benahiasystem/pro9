<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, OpenItemNature};
use Modules\Accounting\Models\{Account, JournalEntry, OpenItem, Settlement};
use Modules\Accounting\Support\{NativePaymentMovement, ReconciliationHash, TenantDB as DB};

final class NativeOrdinaryReceiptWithChange
{
    public function preview(int $paymentId, bool $lock = false): array
    {
        return DB::readSnapshot(function () use ($paymentId, $lock) {
            if ($lock) { DB::table('companies')->orderBy('id')->lockForUpdate()->first(); }
            $observation = app(ReconciliationDataset::class)->paymentObservation('sales', $paymentId, $lock);
            $record = $observation['record'];
            $current = $record['current'];
            $document = $observation['document'];
            if (!$document || $document->kind !== 'sale_invoice' || !empty($current['unverifiable'])) {
                throw new ApiProblem('ORDINARY_RECEIPT_UNAVAILABLE', 'El cobro no está disponible para este libro.', 404);
            }
            if ($current['cash_basis'] !== 'net_plus_separate_change' || $current['cash_state'] !== 'active' ||
                $current['received_tax'] === null || !D::of($current['received_tax'])->isZero() ||
                $current['document_applied'] === null || !D::of($current['document_applied'])->isPositive() ||
                !D::of($current['change'])->isPositive()) {
                throw new ApiProblem('ORDINARY_RECEIPT_CHANGE_UNVERIFIED', 'El cobro ordinario y su vuelto requieren evidencia verificable en SAB.', 409);
            }
            app(SabSourceReader::class)->assertCurrent($document);
            $payment = $observation['native_payment'];
            if (DB::table('document_taxes')->where('document_payment_id', $paymentId)->where('tax_kind', 'IGTF')->exists() ||
                DB::table('document_payments')->where('receipt_parent_id', $paymentId)->exists()) {
                throw new ApiProblem('ORDINARY_RECEIPT_FISCAL_COMPONENT', 'El cobro tiene un componente fiscal que requiere su propio flujo.', 409);
            }
            $rate = FinancialEffects::rate((string) $payment->exchange_rate);
            $proof = NativePaymentMovement::inspect($observation['movements'], 'sales',
                $observation['native_method_id'], $current['received_currency'], $current['date']);
            try {
                $changes = app(NativeChangeDisbursements::class)->observe($payment, $current, $rate, $lock, forReconciliation: true);
            } catch (ApiProblem | \InvalidArgumentException | \UnexpectedValueException | \JsonException |
                \Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
                throw new ApiProblem('ORDINARY_RECEIPT_CHANGE_UNVERIFIED', 'El desglose del vuelto requiere verificación en SAB.', 409);
            }
            $source = ['payment_identity' => $record['identity'], 'source_company_id' => $observation['link']['id'],
                'document_id' => $document->id, 'document_revision' => $document->source_revision,
                'document_number' => $document->number, 'third_party_id' => $document->third_party_id, 'exchange_rate' => $rate,
                'payment' => $current, 'movement' => $proof['movement'], 'change_disbursements' => $changes];
            $settlement = Settlement::where('ordinary_change_payment_id', $paymentId)->first();
            return ['source' => $source, 'source_hash' => ReconciliationHash::content($source),
                'settlement' => $settlement?->only(['id', 'status', 'journal_entry_id'])];
        });
    }

    public function prepare(int $paymentId, array $proposal, int $actor, ?int $version = null): JournalEntry
    {
        return DB::transaction(function () use ($paymentId, $proposal, $actor, $version) {
            DB::table('accounting_companies')->where('id', app(CompanyContext::class)->id())->lockForUpdate()->first();
            $proof = $this->preview($paymentId, true);
            if (!hash_equals($proof['source_hash'], $proposal['source_hash'])) { throw $this->changed(); }
            $source = $proof['source'];
            $payment = $source['payment'];
            $date = $proposal['accounting_date'];
            $reason = trim($proposal['date_reason'] ?? '');
            $exchangeDate = $payment['exchange_date'] ?: $payment['date'];
            if ($date < $payment['date'] || $date < $exchangeDate || $date > now('America/Caracas')->toDateString() ||
                ($date !== $payment['date'] && mb_strlen($reason) < 10)) {
                throw new ApiProblem('ORDINARY_RECEIPT_ACCOUNTING_DATE', 'Revisa la fecha contable, la fecha de la tasa y el motivo de la diferencia.');
            }
            $reference = trim($proposal['destination_reference']);
            if (mb_strlen($reference) < 10) {
                throw new ApiProblem('ORDINARY_RECEIPT_DESTINATION_REVIEW', 'Conserva el soporte de los destinos de SAB y del libro.');
            }
            $items = OpenItem::where('source_document_id', $source['document_id'])->where('side', 'receivable')
                ->where('nature', OpenItemNature::DEBT)->where('status', '!=', 'reversed')->limit(2)->get();
            $item = $items->first();
            if ($items->count() !== 1 || $item->third_party_id !== $source['third_party_id'] || $item->currency !== $payment['document_currency']) {
                throw new ApiProblem('ORDINARY_RECEIPT_OPEN_ITEM', 'La factura requiere una partida de cliente identificada en el libro.', 409);
            }
            $this->assertUnreserved($source);
            $rate = $source['exchange_rate'];
            $currency = $payment['received_currency'];
            $input = ['entry_id' => $proposal['entry_id'] ?? null, 'direction' => 'receipt', 'accounting_date' => $date,
                'reference' => 'SAB-COBRO-' . $paymentId, 'third_party_id' => $source['third_party_id'],
                'cash_account_id' => $proposal['cash_account_id'], 'currency' => $currency,
                'amount' => D::represent($payment['physical_cash']), 'exchange_rate' => $currency === 'VES' ? '1' : $rate,
                'exchange_source' => $payment['exchange_source'] ?: 'Tasa conservada por SAB', 'exchange_date' => $exchangeDate,
                'evidence_reference' => $reference, 'rate_reason' => 'Tasa conservada en el cobro de SAB.',
                'tax_review_reference' => $reason ?: 'Fecha contable igual a la del cobro.',
                'gain_account_id' => $proposal['gain_account_id'] ?? null, 'loss_account_id' => $proposal['loss_account_id'] ?? null,
                'applications' => [['open_item_id' => $item->id, 'original_amount' => D::represent($payment['document_applied']),
                    'measurement_rate' => $item->currency === 'VES' ? '1' : $rate]]];
            return app(SettlementService::class)->prepare($input, $actor, $version, ordinaryChange: [
                'source' => $source, 'change_accounts' => $proposal['change_accounts'],
                'rounding_account_id' => $proposal['rounding_account_id'] ?? null,
            ]);
        }, 5);
    }

    public function journalLines(array $options, Account $cash, string $party, BigDecimal $gross, BigDecimal $applied): array
    {
        $source = $options['source'];
        $builder = app(ReceiptChangeJournalLines::class);
        $builder->assertDestination($cash, $source['movement'], 'ORDINARY_RECEIPT');
        $plan = $builder->build($source['change_disbursements'], $options['change_accounts'], $source['exchange_rate'],
            $party, $source['document_number'], 'ORDINARY_RECEIPT');
        $difference = $gross->minus($plan['book_total'])->minus($applied);
        if ($difference->isZero()) { return $plan['lines']; }
        $account = isset($options['rounding_account_id']) ? Account::find($options['rounding_account_id']) : null;
        $limit = BigDecimal::of('0.01')->multipliedBy(count($plan['lines']) + 1);
        if ($difference->abs()->isGreaterThan($limit) || !$account || !$account->active || !$account->posting || $account->auxiliary !== 'rounding') {
            throw new ApiProblem('ORDINARY_RECEIPT_CONVERSION_REVIEW', 'Revisa la conversión del cobro, sus vueltos y la aplicación.');
        }
        return [...$plan['lines'], FinancialEffects::line($account->id, $party, (string) $difference->abs(),
            $difference->isNegative(), 'Ajuste de céntimos por la conversión del cobro con vuelto.')];
    }

    public function validate(Settlement $settlement, array $effect): void
    {
        $source = $effect['ordinary_change']['source'] ?? [];
        if (!$settlement->ordinary_change_payment_id || (int) ($source['payment']['id'] ?? 0) !== (int) $settlement->ordinary_change_payment_id) {
            throw $this->changed();
        }
        $proof = $this->preview((int) $settlement->ordinary_change_payment_id, true);
        if (!hash_equals($proof['source_hash'], ReconciliationHash::content($source))) { throw $this->changed(); }
        $this->assertUnreserved($source);
    }

    public function comparePostedChange(array $record): ?array
    {
        DB::assertReadSnapshot();
        $payment = $record['current'];
        $settlement = Settlement::where('ordinary_change_payment_id', $payment['id'])
            ->whereIn('status', ['posted', 'reversed'])->first();
        $entry = $settlement ? JournalEntry::find($settlement->journal_entry_id) : null;
        $effect = $entry?->metadata['financial_effect'] ?? [];
        $plan = $effect['ordinary_change'] ?? [];
        $source = $plan['source'] ?? [];
        if (!$entry || ($effect['kind'] ?? null) !== 'settlement' ||
            $settlement->reference_hash !== ($effect['reference_hash'] ?? null) ||
            ($source['payment_identity'] ?? null) !== $record['identity'] ||
            ($source['document_id'] ?? null) !== $record['document']['source_document_id']) {
            return null;
        }
        $changes = $record['change_disbursements'];
        $originalChanges = array_map(fn(array $change) => array_diff_key($change, ['reversed_on' => true]), $changes);
        if (ReconciliationHash::content($originalChanges) !== ReconciliationHash::content($source['change_disbursements']) ||
            ($settlement->status === 'posted' && $source['payment']['hash'] !== $payment['hash']) ||
            ($settlement->status === 'reversed' && empty($changes[0]['reversed_on']))) {
            return null;
        }
        $verifier = app(ReceiptChangeJournalLines::class);
        $args = [$originalChanges, $plan['change_accounts'], $source['exchange_rate'], $source['document_number']];
        $original = $verifier->posted($entry, null, ...$args);
        $reversal = $entry->reversal()->whereNotNull('posted_at')->first();
        if (!$original || ($settlement->status === 'reversed') !== ($reversal !== null)) { return null; }
        if (!$reversal) { return ['original' => $original]; }
        $reversed = $verifier->posted($entry, $reversal, ...$args);
        return $reversed ? ['original' => $original, 'reversal' => $reversed] : null;
    }

    public function validateReversal(array $source, string $date): void
    {
        DB::table('companies')->orderBy('id')->lockForUpdate()->first();
        $original = $source['payment'];
        try {
            $observation = app(ReconciliationDataset::class)->paymentObservation('sales', (int) $original['id'], true);
            $current = $observation['record']['current'];
            $payment = $observation['native_payment'];
            $movement = NativePaymentMovement::inspect($observation['movements'], 'sales',
                $observation['native_method_id'], $original['received_currency'], $original['date']);
            $immutable = array_flip(['id', 'document_source_id', 'date', 'received_currency', 'received_principal',
                'received_tax', 'change', 'document_applied', 'exchange_rate', 'receipt_parent_id', 'receipt_origin']);
            if (!$payment->reversed_at || !empty($current['unverifiable']) ||
                $observation['link']['id'] !== $source['source_company_id'] ||
                $observation['document']?->id !== $source['document_id'] ||
                ReconciliationHash::content(array_intersect_key($current, $immutable)) !==
                    ReconciliationHash::content(array_intersect_key($original, $immutable)) ||
                $movement['state'] !== 'active' ||
                ReconciliationHash::content($movement['movement']) !== ReconciliationHash::content($source['movement'])) {
                throw $this->changed();
            }
            $changes = app(NativeChangeDisbursements::class)->observe($payment, $current, $source['exchange_rate'], true, true);
            $originalChanges = array_map(fn(array $change) => array_diff_key($change, ['reversed_on' => true]), $changes);
            if (ReconciliationHash::content($originalChanges) !== ReconciliationHash::content($source['change_disbursements'])) {
                throw $this->changed();
            }
        } catch (ApiProblem | \InvalidArgumentException | \UnexpectedValueException | \JsonException |
            \Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
            throw new ApiProblem('ORDINARY_RECEIPT_NATIVE_REVERSAL_REQUIRED', 'Comprueba en SAB el reverso del cobro y de cada vuelto asociado.', 409);
        }
        if ($date < substr($payment->reversed_at, 0, 10) || $date > now('America/Caracas')->toDateString()) {
            throw new ApiProblem('ORDINARY_RECEIPT_REVERSAL_DATE', 'Usa una fecha entre el reverso en SAB y hoy.');
        }
    }

    private function assertUnreserved(array $source): void
    {
        foreach (['cash', 'application'] as $purpose) {
            if (app(PaymentMatchBook::class)->endpoint($purpose, 'source', $source['payment_identity'])['active']) {
                throw new ApiProblem('ORDINARY_RECEIPT_ALREADY_LINKED', 'El cobro o su aplicación ya tienen un vínculo en el libro.', 409);
            }
        }
    }

    private function changed(): ApiProblem
    {
        return new ApiProblem('ORDINARY_RECEIPT_SOURCE_CHANGED', 'El cobro o su vuelto cambió en SAB. Consulta de nuevo antes de continuar.', 409);
    }
}
