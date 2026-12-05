<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Domain\{ApiProblem, NativeDocumentAttribution, NativeSalesChange};
use Modules\Accounting\Support\{ReconciliationHash as H, TenantDB as DB};

/** Verifies the state and application retained for an attributed invoice at a fiscal point. */
final class NativeRetentionCutState
{
    public function seal(array &$records, array $cut, string $taxId, string $from): array
    {
        DB::assertReadSnapshot();
        $subject = fn(array $row) => $row['kind'] === NativeRetentionReconciliation::KIND &&
            !empty($row['document']['retention_id']);
        $candidates = array_filter($records, $subject);
        $counts = ['verified' => 0, 'unverified' => 0];
        $boundary = $cut['boundary'];
        $through = $cut['proof']['sequence'];
        $nativeIds = array_unique(array_column(array_column($candidates, 'document'), 'retention_id'));
        $documentIds = array_unique(array_column(array_column($candidates, 'document'), 'native_id'));
        $reference = $cut['proof']['retention_voucher_observation'] ?? null;
        $canonical = NativeDocumentAttribution::canonicalTaxId($taxId);
        $day = $cut['proof']['observed_date'];
        $observed = $reference === null ? [] : app(NativeRetentionVoucherObservation::class)->selected([
            ...$boundary, 'sequence' => $through, 'stream_hash' => $cut['proof']['stream_hash'],
        ], $reference, $nativeIds, $boundary['pending'] !== 0 ? null : function (object $image) use ($from, $day, $canonical): bool {
            $dates = [$image->voucher_date ?? '', substr((string) ($image->voucher->reversed_at ?? ''), 0, 10)];
            return $canonical !== null && $canonical === NativeDocumentAttribution::canonicalTaxId($image->issuer_number ?? null) &&
                array_filter($dates, fn($date) => preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && $date >= $from && $date <= $day) !== [];
        });
        if (!$candidates && !$observed) {
            $openingHash = $cut['proof']['retention_opening_hash'] ?? null;
            if ($openingHash !== null) { app(NativeRetentionOpeningBaseline::class)->requireSelected($boundary, $openingHash, []); }
            return $counts;
        }
        $extra = array_diff_key($observed, array_fill_keys($nativeIds, true));
        if ($extra) {
            $present = DB::table('document_received_retentions')->whereIn('id', array_keys($extra))->pluck('id')->all();
            $extra = array_diff_key($extra, array_fill_keys($present, true));
        }
        $nativeIds = array_unique([...$nativeIds, ...array_keys($extra)]);
        $documentIds = array_unique([...$documentIds, ...array_map(fn($row) => $row->voucher->document_id, $extra)]);
        $openingHash = $cut['proof']['retention_opening_hash'] ?? null;
        $opening = $openingHash === null ? [] : app(NativeRetentionOpeningBaseline::class)
            ->requireSelected($boundary, $openingHash, ['documents' => $documentIds, 'document_received_retentions' => $nativeIds]);
        $owners = [];
        $documents = [];
        $ownerEvents = [];
        $deletedOwners = [];
        $vouchers = [];
        if ($boundary['pending'] === 0) {
            $documents = app(SabSourceReader::class)->attributedSalesQuery()->whereIn('id', $documentIds)
                ->pluck('external_id', 'id')->all();
            $vouchers = $this->events($boundary, 'document_received_retentions', $nativeIds);
            $ownerEvents = $this->events($boundary, 'documents', $documentIds);
            $missing = array_diff($documentIds, DB::table('documents')->whereIn('id', $documentIds)->pluck('id')->all());
            foreach ($missing as $id) {
                $events = $ownerEvents[$id] ?? [];
                $last = $events[array_key_last($events)] ?? null;
                if (($last->action ?? null) !== 'delete' || (int) $last->stream_sequence <= $through) { continue; }
                $body = json_decode($last->body, false, 512, JSON_THROW_ON_ERROR);
                $documents[$id] = $body->before->external_id ?? null;
                $deletedOwners[$id] = (int) $last->stream_sequence;
            }
            foreach ($documents as $id => $externalId) {
                $events = $ownerEvents[$id] ?? [];
                $initial = $opening['documents'][$id] ?? null;
                $generation = NativeSalesChange::generation($externalId);
                if (!$generation) {
                    unset($documents[$id]);
                    continue;
                }
                $owner = $this->chain($events, $initial, $through, function (object $image) use ($taxId, $generation): bool {
                    $projection = NativeSalesChange::forBook(null, $image, $taxId, $generation)['after'] ?? null;
                    return ($projection['state'] ?? null) === 'attributed' && $projection['document_type'] === '01';
                }, isset($deletedOwners[$id]));
                if (!$owner) {
                    if (isset($deletedOwners[$id])) { unset($documents[$id]); }
                    continue;
                }
                $owners[$id] = ['insertion' => $initial ? 0 : (int) $events[0]->stream_sequence,
                    'currency' => $owner['sealed']->currency_type_id ?? null];
            }
        }
        $historical = [];
        foreach ($extra as $id => $image) {
            $documentId = $image->voucher->document_id;
            $externalId = $documents[$documentId] ?? null;
            $generation = NativeSalesChange::generation($externalId);
            if (!$generation) { continue; }
            $record = app(NativeRetentionReconciliation::class)->removedSealedRecord($image, $generation);
            $evidence = $this->voucherAtSeal($image, $record, $through, $externalId, $taxId,
                $ownerEvents[$documentId] ?? [], $vouchers[$id] ?? [], $deletedOwners[$documentId] ?? null);
            if ($evidence !== null) {
                $historical[$record['identity']] = $evidence;
                $records[] = $record;
            }
        }
        if ($historical) {
            if (count($records) > ReconciliationDataset::MAX_RECORDS) {
                throw new ApiProblem('RETENTION_HISTORY_TOO_LARGE', 'La historia de retenciones supera el límite del corte.', 413);
            }
            usort($records, fn($left, $right) => strcmp($left['identity'], $right['identity']));
        }
        foreach ($records as &$record) {
            if (!$subject($record)) { continue; }
            $nativeId = $record['document']['retention_id'];
            $documentId = (string) ($record['document']['native_id'] ?? '');
            $observation = $historical[$record['identity']] ?? ($reference === null ? null :
                $this->voucherAtSeal($observed[$nativeId] ?? null, $record, $through,
                    $documents[$documentId] ?? null, $taxId, $ownerEvents[$documentId] ?? [], $vouchers[$nativeId] ?? [], $deletedOwners[$documentId] ?? null));
            $deleted = $observation !== null && $record['current'] === null;
            if ($deleted && !in_array('retention_source_removed_after_seal', $record['issues'], true)) {
                $record['issues'][] = 'retention_source_removed_after_seal';
            }
            $state = $this->proof($vouchers[$nativeId] ?? [], $owners[$documentId] ?? null,
                $opening['document_received_retentions'][$nativeId] ?? null, $record, $documentId, $through, $deleted);
            $record['sealed_retention_state'] = $state;
            ++$counts[$state['integrity']];
            if ($state['integrity'] === 'unverified') {
                $record['issues'][] = 'retention_sealed_state_unverified';
            } else {
                $this->addComparison($record, $state, $cut['proof']['observed_date']);
            }
            if ($reference !== null) {
                $this->addVoucherComparison($record, $observation, $cut['proof']['observed_date']);
            }
        }
        unset($record);
        return $counts;
    }

    private function voucherAtSeal(?object $observation, array $record, int $through, ?string $externalId,
        string $taxId, array $ownerEvents, array $voucherEvents, ?int $ownerDeletion = null): ?array
    {
        $generation = NativeSalesChange::generation($externalId);
        $documentId = (string) $record['document']['native_id'];
        $agent = NativeDocumentAttribution::canonicalTaxId($observation->agent_number ?? null);
        if (!$generation || !$agent || ($record['current'] !== null && empty($record['current']['voucher'])) ||
            NativeSalesChange::generation($observation->owner_generation ?? null) !== $generation ||
            NativeDocumentAttribution::canonicalTaxId($observation->issuer_number ?? null) !==
                NativeDocumentAttribution::canonicalTaxId($taxId) ||
            $agent !== NativeDocumentAttribution::canonicalTaxId($observation->customer_number ?? null) ||
            (!empty($observation->customer_id) && $observation->customer_id !== $observation->agent_id) ||
            ($observation->voucher->document_id ?? null) !== $documentId ||
            ($observation->voucher->tax_kind ?? null) !== $record['tax'] ||
            !in_array($observation->voucher_currency ?? null, ['VES', 'USD'], true)) {
            return null;
        }
        foreach ($ownerEvents as $event) {
            if ((int) $event->stream_sequence <= $through) { continue; }
            $body = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR);
            if ($event->action === 'delete' && (int) $event->stream_sequence === $ownerDeletion) { continue; }
            if ($event->action !== 'update') { return null; }
            $owners = NativeSalesChange::forBook($body->before, $body->after, $taxId, $generation);
            if (($owners['before']['state'] ?? null) !== 'attributed' || ($owners['after']['state'] ?? null) !== 'attributed' ||
                $owners['before']['document_type'] !== '01' || $owners['after']['document_type'] !== '01') {
                return null;
            }
        }
        $after = array_values(array_filter($voucherEvents, fn($event) => (int) $event->stream_sequence > $through));
        $deleted = $record['current'] === null;
        if ($ownerDeletion !== null) {
            $last = $after[array_key_last($after)] ?? null;
            if (!$deleted || ($last->action ?? null) !== 'delete' || (int) $last->stream_sequence >= $ownerDeletion) {
                return null;
            }
        }
        $continuity = $this->chain($after, $observation->voucher, $through,
            fn(object $image) => $image->document_id === $documentId && $image->tax_kind === $record['tax'], $deleted);
        if (!$continuity || ($deleted ? $continuity['latest'] !== null :
            $continuity['latest'] === null || $continuity['latest']->application_status !== $record['current']['status'] ||
            $continuity['latest']->reversed_at !== ($record['current']['reversed_at'] ?? null))) {
            return null;
        }

        $amounts = [];
        foreach (NativeSalesChange::capturedAmounts($observation->voucher, ['base', 'taxable_base', 'amount']) as $field => $value) {
            $amounts[$field] = $this->voucherAmount($value);
        }
        $percentage = NativeSalesChange::capturedAmounts($observation->voucher, ['percentage'])['percentage'];
        return ['currency' => $observation->voucher_currency, 'voucher_date' => $observation->voucher_date,
            'voucher_number' => $observation->voucher_number, 'amounts' => $amounts,
            ...($percentage['recorded'] === null ? [] : ['percentage' => $this->voucherAmount($percentage)])];
    }

    private function voucherAmount(array $value): ?array
    {
        if ($value['recorded'] === null) { return null; }
        try {
            $recorded = D::of($value['recorded']);
            $exact = D::of($value['exact'] ?? $value['recorded']);
            return !$exact->isNegative() && $recorded->isEqualTo(D::of(D::represent($exact))) ? D::fraction($exact) : null;
        } catch (\Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
            return null;
        }
    }

    private function addVoucherComparison(array &$record, ?array $source, string $day): void
    {
        if ($source === null) {
            $record['sealed_retention_voucher'] = ['status' => 'unverified'];
            $record['issues'][] = 'retention_sealed_voucher_unverified';
            return;
        }
        $dimensions = ['scope' => 'retention_sealed_vouchers', 'basis' => 'fiscal_observation_date', 'date' => $day,
            'source_kind' => $record['source_kind'], 'type' => $record['tax'], 'state' => 'observed'];
        $record['metrics'][] = [...$dimensions, 'side' => 'source', 'currency' => $source['currency'],
            'amounts' => $source['amounts']];
        $record['sealed_retention_voucher'] = ['status' => 'observed', ...$source];
        $sourceIncomplete = in_array(null, $source['amounts'], true);
        if ($sourceIncomplete) { $record['issues'][] = 'retention_sealed_voucher_unverified'; }
        if (count($record['received']) !== 1) { return; }

        $frozen = $record['received'][0]['voucher'];
        $fields = array_fill_keys(array_keys($source['amounts']), null);
        $book = ['currency' => $frozen['currency'] ?? null, 'amounts' => array_replace($fields,
            array_intersect_key($frozen['exact'], $fields))];
        $hasPercentage = array_key_exists('percentage', $source);
        if ($hasPercentage) {
            $book['percentage'] = $frozen['exact']['percentage'] ?? null;
            if ($source['percentage'] === null || $book['percentage'] === null) {
                $record['issues'][] = 'retention_sealed_voucher_percentage_unverified';
            } elseif (!D::of($source['percentage'])->isEqualTo(D::of($book['percentage']))) {
                $record['issues'][] = 'retention_sealed_voucher_percentage_differs';
            }
        }
        $record['sealed_retention_voucher']['book'] = $book;
        $record['metrics'][] = [...$dimensions, 'side' => 'accounting',
            'currency' => $book['currency'], 'amounts' => $book['amounts']];
        if (!$sourceIncomplete && in_array(null, $book['amounts'], true)) {
            $record['issues'][] = 'retention_sealed_voucher_unverified';
        }
        if ($source['currency'] !== $book['currency']) {
            $record['issues'][] = 'retention_sealed_voucher_currency_differs';
            return;
        }
        foreach ($source['amounts'] as $field => $amount) {
            if ($amount !== null && $book['amounts'][$field] !== null &&
                !D::of($amount)->isEqualTo(D::of($book['amounts'][$field]))) {
                $record['issues'][] = 'retention_sealed_voucher_amounts_differ';
                return;
            }
        }
    }

    private function events(array $boundary, string $table, array $ids): array
    {
        $events = DB::table('accounting_native_inbox')->where('epoch', $boundary['epoch'])
            ->where('resource_table', $table)->whereIn('native_id', $ids)
            ->where('stream_sequence', '<=', $boundary['sequence'])->orderBy('stream_sequence')
            ->limit(ReconciliationDataset::MAX_RECORDS + 1)->get();
        if ($events->count() > ReconciliationDataset::MAX_RECORDS) {
            throw new ApiProblem('RETENTION_HISTORY_TOO_LARGE', 'La historia de retenciones supera el límite del corte.', 413);
        }
        return $events->groupBy('native_id')->map(fn($rows) => $rows->all())->all();
    }

    private function proof(array $voucherEvents, ?array $owner, ?object $initial, array $record,
        string $documentId, int $through, bool $deleted): array
    {
        $unverified = ['integrity' => 'unverified'];
        $voucherInsertion = $initial ? 0 : (int) ($voucherEvents[0]->stream_sequence ?? -1);
        if ((!$deleted && empty($record['current']['voucher'])) || $owner === null ||
            ($initial ? $owner['insertion'] !== 0 : $owner['insertion'] >= $voucherInsertion) ||
            $voucherInsertion > $through) {
            return $unverified;
        }

        $voucherChain = $this->chain($voucherEvents, $initial, $through,
            fn(object $image) => $image->document_id === $documentId && $image->tax_kind === $record['tax'], $deleted);
        if (!$voucherChain) { return $unverified; }

        $observed = $record['current'];
        $latest = $voucherChain['latest'];
        $sealed = $voucherChain['sealed'];
        if (($deleted ? $latest !== null : $latest === null || $latest->application_status !== $observed['status'] ||
            $latest->reversed_at !== ($observed['reversed_at'] ?? null)) ||
            !in_array($sealed->application_status, ['pending_validation', 'invalid', 'applied', 'reversed'], true)) {
            return $unverified;
        }
        return ['integrity' => 'verified', 'state' => $sealed->application_status,
            'stream_sequence' => $voucherChain['sequence'], 'application' => $this->application($sealed, $owner['currency']),
            ...($voucherChain['sequence'] === 0 ? ['opening_image_hash' => H::content($initial)]
                : ['event_hash' => $voucherChain['event_hash']])];
    }

    private function application(object $image, ?string $invoiceCurrency): array
    {
        $currency = in_array($invoiceCurrency, ['VES', 'USD'], true) ? $invoiceCurrency : null;
        $result = ['currency' => $currency, 'amount' => null];
        if ($currency === null) { return $result; }
        $field = NativeSalesChange::capturedAmounts($image, ['applied_amount'])['applied_amount'];
        if ($field['recorded'] === null) { return $result; }
        try {
            $recorded = D::of($field['recorded']);
            if ($image->application_status !== 'applied') {
                // The live column is cleared at reversal. The exact snapshot
                // may still carry the earlier application and must not be reused.
                return $recorded->isZero() ? [...$result, 'amount' => D::fraction(0)] : $result;
            }
            $amount = D::of($field['exact'] ?? $field['recorded']);
            if ($amount->isPositive() && $recorded->isEqualTo(D::of(D::represent($amount)))) {
                $result['amount'] = D::fraction($amount);
            }
        } catch (\Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
            // The publication can retain the state even without a usable amount.
        }
        return $result;
    }

    private function addComparison(array &$record, array $sealed, string $day): void
    {
        $source = $sealed['application'];
        $record['metrics'][] = $this->applicationMetric($record, $day, 'source', $source);
        if ($source['amount'] === null) { $record['issues'][] = 'retention_sealed_application_unverified'; }
        if (count($record['received']) !== 1) { return; }

        $book = $record['received'][0];
        $currency = in_array($book['invoice_currency'], ['VES', 'USD'], true) ? $book['invoice_currency'] : null;
        $amount = $currency === null ? null : match ($book['state']) {
            'applied' => $book['applied_original'],
            'pending', 'reversed' => D::fraction(0),
            default => null,
        };
        $accounting = ['currency' => $currency, 'amount' => $amount];
        $record['sealed_retention_state']['application']['book_at_interval_end'] = $accounting;
        $record['metrics'][] = $this->applicationMetric($record, $day, 'accounting', $accounting);
        if ($source['amount'] !== null && $amount === null) {
            $record['issues'][] = 'retention_sealed_application_unverified';
        }
        if ($sealed['state'] !== $book['state']) { $record['issues'][] = 'retention_sealed_state_differs'; }
        if ($source['amount'] !== null && $amount !== null) {
            if ($source['currency'] !== $currency) {
                $record['issues'][] = 'retention_sealed_application_currency_differs';
            } elseif (!D::of($source['amount'])->isEqualTo(D::of($amount))) {
                $record['issues'][] = 'retention_sealed_application_differs';
            }
        }
    }

    private function applicationMetric(array $record, string $day, string $side, array $application): array
    {
        return ['scope' => 'retention_sealed_applications', 'basis' => 'fiscal_observation_date', 'date' => $day,
            'currency' => $application['currency'], 'source_kind' => $record['source_kind'], 'type' => $record['tax'],
            'state' => 'observed', 'side' => $side, 'amounts' => ['applied' => $application['amount']]];
    }

    private function chain(array $events, ?object $initial, int $through, callable $accept, bool $allowDelete = false): ?array
    {
        if ($initial === null && (($events[0]->action ?? null) !== 'insert' || (int) $events[0]->revision !== 1)) {
            return null;
        }
        if ($initial !== null && !$accept($initial)) { return null; }
        $prior = $initial;
        $cut = $initial === null ? [] : ['sealed' => $initial, 'sequence' => 0];
        foreach ($events as $index => $event) {
            $body = json_decode($event->body, false, 512, JSON_THROW_ON_ERROR);
            $after = $body->after ?? null;
            if (H::content($body->before ?? null) !== H::content($prior)) { return null; }
            if ($allowDelete && $index === array_key_last($events) && $event->action === 'delete' && $after === null &&
                (int) $event->stream_sequence > $through) {
                $prior = null;
                break;
            }
            if (!$after instanceof \stdClass || !$accept($after) ||
                ($prior !== null && $event->action !== 'update')) {
                return null;
            }
            $prior = $after;
            if ((int) $event->stream_sequence <= $through) {
                $cut = ['sealed' => $after, 'event_hash' => $event->event_hash,
                    'sequence' => (int) $event->stream_sequence];
            }
        }
        return $cut ? [...$cut, 'latest' => $prior] : null;
    }
}
