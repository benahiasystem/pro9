<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Brick\Math\BigDecimal;
use Modules\Accounting\Domain\ApiProblem;
use Modules\Accounting\Models\{Account, JournalEntry, SourceDocument, SourceVersion, ThirdParty};
use Modules\Accounting\Support\{NativeSourceObservation, ReconciliationHash, TenantDB as DB};
use Modules\Accounting\Domain\NativeDocumentAttribution;

final class SaleNoteAccounting
{
    public function propose(SourceDocument $note, string $date, array $accounts, int $user, array $options): JournalEntry
    {
        if (!in_array($note->status, ['received', 'changed', 'proposed'], true)) {
            throw new ApiProblem('SALE_NOTE_PROPOSAL_STATE', 'La nota no está disponible para preparar un asiento.', 409);
        }
        if ($date < $note->issue_date->format('Y-m-d')) {
            throw new ApiProblem('SALE_NOTE_DATE_BEFORE_ISSUE', 'La fecha contable no puede preceder a la emisión de la nota.');
        }
        $lines = $this->lines($note, $accounts);
        $plan = ['format' => 'accounting.sale-note-posting.v1', 'source_hash' => $note->metadata['source_hash'],
            'source_revision' => $note->source_revision, 'accounts' => $accounts, 'accounting_date' => $date];
        $entries = app(EntryService::class);
        $existing = JournalEntry::where('source_document_id', $note->id)->where('source_revision', $note->source_revision)
            ->where('effect_type', 'document')->lockForUpdate()->first();
        if ($existing && !$existing->posted_at && $existing->rule_snapshot == $plan && $this->sameLines($existing, $lines)) {
            return $existing;
        }
        if (JournalEntry::where('source_document_id', $note->id)->whereNotNull('posted_at')->exists()) {
            app(SourceIncidentService::class)->requireReplacementPermit($note);
        }

        $data = ['accounting_date' => $date, 'concept' => 'Nota de venta ' . $note->number,
            'source_document_id' => $note->id, 'source_revision' => $note->source_revision,
            'lines' => $lines, 'rule_snapshot' => $plan, 'metadata' => ['template' => 'sale_note']];
        if ($existing) {
            $reason = trim($options['reason'] ?? '');
            if (empty($options['replace_existing']) || mb_strlen($reason) < 10) {
                throw new ApiProblem('PROPOSAL_REPLACEMENT_REQUIRED', 'Confirma y documenta el reemplazo de la propuesta de la nota.', 409);
            }
            app(AuditService::class)->record($user, 'entry.proposal_regenerated', 'journal_entry', $existing->id,
                ['reason' => $reason, 'prior_entry' => $entries->resource($existing)]);
            $entry = $entries->edit($existing->id, $data, $existing->version, $user);
            $entry->rule_snapshot = $plan;
            $entry->save();
        } else {
            $entry = $entries->create($data, $user);
        }
        $note->status = 'proposed';
        $note->metadata = [...$note->metadata, 'sale_note_plan' => $plan];
        $note->version++;
        $note->save();
        app(AuditService::class)->record($user, 'document.proposed', 'source_document', $note->id,
            ['journal_entry_id' => $entry->id, 'source_revision' => $note->source_revision, 'accounts' => $accounts]);
        return $entry;
    }

    public function assertPosting(SourceDocument $note, JournalEntry $entry): void
    {
        $plan = $entry->rule_snapshot;
        if (($plan['format'] ?? null) !== 'accounting.sale-note-posting.v1'
            || ($plan['source_hash'] ?? null) !== ($note->metadata['source_hash'] ?? null)
            || ($plan['accounting_date'] ?? null) !== $entry->accounting_date->format('Y-m-d')
            || !$this->sameLines($entry, $this->lines($note, $plan['accounts'] ?? []))) {
            throw new ApiProblem('SALE_NOTE_PROPOSAL_MISMATCH', 'El asiento debe conservar la clasificación y los importes de la nota. Regenera la propuesta.', 409);
        }
    }

    public function receiptContext(string $noteId, int $paymentId, string $date): array
    {
        $note = SourceDocument::whereKey($noteId)->where('kind', 'sale_note')->lockForUpdate()->firstOrFail();
        $reader = app(SabSourceReader::class);
        $reader->assertCurrent($note);
        $link = $reader->reconciliationLink();
        $payment = DB::table('sale_note_payments')->where('id', $paymentId)
            ->where('sale_note_id', $note->metadata['source_record_id'])->lockForUpdate()->first();
        if (!$payment || $date < $payment->date_of_payment || $date > now('America/Caracas')->toDateString()) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_DATE', 'El cobro debe pertenecer a la nota y la aplicación debe fecharse desde el cobro hasta hoy.', 409);
        }
        $posting = JournalEntry::where('source_document_id', $note->id)->where('source_revision', $note->source_revision)
            ->whereNotNull('posted_at')->whereNull('reversal_of')->whereDoesntHave('reversal', fn($r) => $r->whereNotNull('posted_at'))
            ->lockForUpdate()->first();
        if (!$posting || $date < $posting->accounting_date->toDateString()) {
            throw new ApiProblem('SALE_NOTE_ADVANCE_POSTING_REQUIRED', 'La nota debe tener un asiento vigente a la fecha de la aplicación.', 409);
        }
        $this->assertPosting($note, $posting);
        $dataset = app(ReconciliationDataset::class);
        $records = $dataset->capture($payment->date_of_payment, $payment->date_of_payment, $link);
        $version = app(SourceHistoryService::class)->requireCurrent($note);
        $identity = 'sale-note:' . $payment->sale_note_id . ':' . $version->snapshot['source_generation_hash'];
        $observation = collect($records)->firstWhere('identity', $identity);
        $receipt = collect($observation['current']['receipt_links'] ?? [])->firstWhere('id', (string) $paymentId);
        return [$note, $posting, $payment, $dataset, $identity, $observation, $receipt];
    }

    public function receiptApplications(JournalEntry $posting, int $paymentId, string $date): array
    {
        $used = D::of(0);
        $usedBook = D::of(0);
        $usedOnPayment = D::of(0);
        $usedReceived = D::of(0);
        $prior = JournalEntry::whereIn('metadata->financial_effect->kind', ['sale_note_advance_application', 'sale_note_direct_receipt'])
            ->where('metadata->financial_effect->note_entry_id', $posting->id)->whereNotNull('posted_at')->with('reversal')->get();
        foreach ($prior as $applied) {
            $reversal = $applied->reversal;
            if ($applied->accounting_date->toDateString() > $date
                || ($reversal?->posted_at && $reversal->accounting_date->toDateString() > $date)) {
                throw new ApiProblem('SALE_NOTE_ADVANCE_BEFORE_ACTIVITY', 'La fecha no puede preceder a una aplicación o reverso de la misma nota.', 409);
            }
            if ($reversal?->posted_at) { continue; }
            $payload = $applied->metadata['financial_effect'];
            $used = $used->plus($payload['note_original_amount'] ?? $payload['original_amount']);
            $usedBook = $usedBook->plus($payload['note_book_amount'] ?? $payload['book_amount']);
            if ($payload['payment_id'] === (string) $paymentId) {
                $usedOnPayment = $usedOnPayment->plus($payload['note_original_amount'] ?? $payload['original_amount']);
                $usedReceived = $usedReceived->plus($payload['original_amount']);
            }
        }
        return [$used, $usedBook, $usedOnPayment, $usedReceived];
    }

    public function capturedPosting(SourceDocument $note, SourceVersion $version, JournalEntry $entry, ?JournalEntry $reversal, string $generation, string $through): ?array
    {
        $plan = $entry->rule_snapshot ?? [];
        $snapshot = $version->snapshot;
        $date = $entry->accounting_date->toDateString();
        if (($plan['format'] ?? null) !== 'accounting.sale-note-posting.v1'
            || ($plan['source_hash'] ?? null) !== $version->hash
            || ($plan['source_revision'] ?? null) !== $entry->source_revision
            || $version->revision !== $entry->source_revision
            || ($plan['accounting_date'] ?? null) !== $date
            || ($snapshot['source_generation_hash'] ?? null) !== $generation
            || ($snapshot['source_id'] ?? null) !== $note->source_id
            || !NativeSourceObservation::verified($snapshot)
            || !NativeDocumentAttribution::matched($snapshot['source_attribution'] ?? null)
            || app(SourceHistoryService::class)->integrity($version)['state'] !== 'verified') {
            return null;
        }

        $party = ThirdParty::where('tax_id', $snapshot['party']['tax_id'] ?? '')->value('id');
        if (!$party) { return null; }
        $evidence = clone $note;
        $evidence->third_party_id = $party;
        $evidence->currency = $snapshot['currency'];
        $evidence->number = $snapshot['number'];
        $evidence->metadata = ['exact' => $snapshot['exact']];
        try {
            $expected = $this->lines($evidence, $plan['accounts'] ?? [], true);
            if (!$this->sameLines($entry, $expected)
                || !$this->sameTotals($entry, $expected)) { return null; }
            if ($reversal) {
                $opposite = array_map(function (array $line) {
                    [$line['debit'], $line['credit']] = [$line['credit'], $line['debit']];
                    return $line;
                }, $expected);
                FinancialEffects::sameLines($reversal->lines()->get(), $opposite);
                if ($reversal->accounting_date->toDateString() < $date || !$this->sameTotals($reversal, $opposite)) { return null; }
            }
        } catch (\Throwable) {
            return null;
        }

        $reverseDate = $reversal?->accounting_date?->toDateString();
        $state = $date > $through ? 'after_interval' : ($reverseDate !== null && $reverseDate <= $through ? 'reversed' : 'active');
        $exact = $snapshot['exact'];
        return [
            'journal_entry_id' => $entry->id, 'reference' => $entry->reference, 'accounting_date' => $date,
            'source_revision' => $version->revision, 'source_hash' => $version->hash,
            'lines_hash' => ReconciliationHash::content($expected), 'state_at_interval_end' => $state,
            'currency' => $snapshot['currency'], 'amounts' => [
                'base' => $exact['total_value'], 'vat' => $exact['total_igv'], 'taxes' => $exact['total_taxes'], 'total' => $exact['total'],
            ],
            'book_total' => D::fraction($entry->total_debit),
            'reversal' => $reversal ? ['journal_entry_id' => $reversal->id, 'reference' => $reversal->reference, 'accounting_date' => $reverseDate] : null,
        ];
    }

    private function lines(SourceDocument $note, array $accounts, bool $historical = false): array
    {
        $exact = $note->metadata['exact'] ?? [];
        $total = D::of($exact['total'] ?? null);
        $base = D::of($exact['total_value'] ?? null);
        $vat = D::of($exact['total_igv'] ?? null);
        $taxes = D::of($exact['total_taxes'] ?? null);
        if (!$total->isPositive() || $base->isNegative() || $vat->isNegative()
            || $taxes->isLessThan($vat) || !$base->plus($taxes)->isEqualTo($total)) {
            throw new ApiProblem('SALE_NOTE_AMOUNTS_MISMATCH', 'Revisa la composición exacta del total de la nota de venta en SAB.', 409);
        }
        $rate = D::of($exact['exchange_rate_sale'] ?? null);
        if (!in_array($note->currency, ['VES', 'USD', 'EUR'], true)
            || !$rate->isPositive() || ($note->currency === 'VES' && !$rate->isEqualTo(1))) {
            throw new ApiProblem('SALE_NOTE_RATE_REQUIRED', 'La nota requiere una moneda y una tasa de origen comprobables.', 409);
        }
        if (count(array_unique($accounts)) !== count($accounts)) {
            throw new ApiProblem('SALE_NOTE_ACCOUNTS_DISTINCT', 'Selecciona cuentas distintas para cada concepto de la nota.');
        }

        $line = function (string $role, string $label, string $book, bool $debit, string $currency, string $original, string $exchangeRate) use ($accounts, $note, $historical) {
            $accountId = $accounts[$role] ?? null;
            $account = !$historical && $accountId ? Account::find($accountId) : null;
            if (!$accountId || (!$historical && (!$account || !$account->active || !$account->posting || in_array($account->auxiliary, ['receivable', 'payable', 'cash', 'bank'], true)
                || ($role === 'counterparty' && ($account->kind !== 'asset' || $account->auxiliary !== null))))) {
                throw new ApiProblem('SALE_NOTE_ACCOUNT_REQUIRED', 'Selecciona una cuenta de movimiento compatible para ' . $label . '.', 422, ['mapping' => $role]);
            }
            return ['account_id' => $accountId, 'third_party_id' => $note->third_party_id, 'description' => $label,
                'document_reference' => $note->number, 'cost_center_id' => null, 'original_currency' => $currency, 'original_amount' => $original,
                'exchange_rate' => $exchangeRate, 'debit' => $debit ? $book : '0', 'credit' => $debit ? '0' : $book];
        };
        $labels = ['counterparty' => 'Cuenta transitoria de la nota', 'base' => 'Ingreso de la nota', 'vat' => 'IVA observado',
            'other_taxes' => 'Otros tributos observados'];
        $lines = [];
        $balance = BigDecimal::zero();
        foreach (['counterparty' => $total, 'base' => $base, 'vat' => $vat, 'other_taxes' => $taxes->minus($vat)] as $role => $amount) {
            if ($amount->isZero()) { continue; }
            $debit = $role === 'counterparty';
            $book = BigDecimal::of(D::represent($amount->multipliedBy($rate), 2));
            if ($book->isZero()) {
                throw new ApiProblem('SALE_NOTE_ROUNDING_UNRESOLVED', 'Un importe no alcanza un céntimo en el libro. Revisa la clasificación.');
            }
            $lines[] = $line($role, $labels[$role], (string) $book, $debit, $note->currency,
                D::represent($amount), D::represent($rate));
            $balance = $debit ? $balance->plus($book) : $balance->minus($book);
        }
        if (!$balance->isZero()) {
            $lines[] = $line('rounding', 'Diferencia de redondeo', (string) $balance->abs(),
                $balance->isNegative(), 'VES', (string) $balance->abs(), '1');
        }
        return $lines;
    }

    private function sameTotals(JournalEntry $entry, array $lines): bool
    {
        $debit = array_reduce($lines, fn($sum, $line) => $sum->plus($line['debit']), D::of(0));
        $credit = array_reduce($lines, fn($sum, $line) => $sum->plus($line['credit']), D::of(0));
        return $debit->isEqualTo($entry->total_debit) && $credit->isEqualTo($entry->total_credit);
    }

    private function sameLines(JournalEntry $entry, array $expected): bool
    {
        $normalize = static function (array $line): array {
            foreach (['debit', 'credit', 'original_amount', 'exchange_rate'] as $field) {
                $line[$field] = D::represent($line[$field]);
            }
            return $line;
        };
        $fields = array_keys($expected[0]);
        $actual = $entry->lines()->orderBy('position')->get()->map(
            fn($line) => $normalize($line->only($fields))
        )->all();
        return ReconciliationHash::content($actual) === ReconciliationHash::content(array_map($normalize, $expected));
    }
}
