<?php

namespace Modules\Accounting\Services;

use Illuminate\Support\Str;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, NativeDocumentAttribution as Attribution, NativeSalesChange};
use Modules\Accounting\Support\{NativeChangeContract, NativeSalesBaselineStorage as Storage, NativeSourceObservation, ReconciliationHash as H, TenantDB as DB};

/** Holds only the authorized sales evidence that is sealed with a reconciliation cut. */
final class NativeSalesReplayEvidence
{
    private const FORMAT = 'accounting.native-sales-replay-cut.v1';
    public const DIFFERENCE = 'native_sales_replay_header_differs';
    public const AMBIGUOUS = 'native_sales_identity_ambiguous';
    private const STATES = ['aligned', 'awaiting_publication', 'baseline_revision_unpublished', 'divergent', 'historical_only', 'identity_ambiguous'];

    public function __construct(
        private NativeChangeStream $stream,
        private NativeSalesReplay $replay,
        private NativeChangeContract $contract,
        private NativeSalesPaymentEvidence $paymentEvidence,
    ) {
    }

    public function seal(array &$records, array $filters, string $bookTaxId): ?array
    {
        DB::assertReadSnapshot();
        $epoch = $this->stream->enabledEpoch();
        if ($epoch === null) { return null; }
        $taxId = Attribution::canonicalTaxId($bookTaxId);
        if ($taxId === null) { return ['format' => self::FORMAT, 'status' => 'issuer_unverified']; }
        if (!DB::getSchemaBuilder()->hasTable(Storage::MANIFESTS) || !DB::table(Storage::MANIFESTS)->where('epoch', $epoch)->exists()) {
            $summary = ['format' => self::FORMAT, 'status' => 'awaiting_baseline'];
            if ($this->stream->hasPublishedSalesPaymentCascades($epoch) || $this->stream->hasPublishedSalesPaymentChanges($epoch)) {
                $through = $this->stream->verifiedSnapshot($epoch)['sequence'];
                return $this->withPaymentEvidence($records, $summary, $epoch, $through, $filters, $taxId, $this->stream->ambiguousSaleGenerations($epoch));
            }
            return $summary;
        }

        $candidates = $live = [];
        foreach ($records as $offset => $record) {
            if ($record['kind'] !== 'document' || $record['source_kind'] !== 'sales') { continue; }
            $id = (int) $record['document']['native_id'];
            if ($id < 1 || $record['identity'] !== 'documents:' . $id) { continue; }
            $current = $this->generation($record['current'], $taxId);
            $received = $this->generation($record['received'], $taxId);
            // A received version and the native row currently reusing its ID
            // can belong to different sales. Keep the receipt's generation.
            $generation = $received ?? $current;
            if ($generation === null) { continue; }
            $key = $id . ':' . $generation;
            $candidates[$key] = $offset;
            if ($generation === $current && $this->inRange($record['current']['issue_date'] ?? null, $filters)) {
                $live[$id] = $generation;
            }
        }

        $ambiguous = $this->stream->ambiguousSaleGenerations($epoch);
        $histories = [];
        $additional = 0;
        $maximum = ReconciliationDataset::MAX_RECORDS - count($records);
        $replay = $this->replay->replaySnapshot($epoch, null, function ($event, $body, $effect) use ($taxId, $filters, $candidates, $ambiguous, $maximum, &$histories, &$additional) {
            $generations = [];
            foreach ([$body->before, $body->after] as $image) {
                if (Attribution::canonicalTaxId($image->issuer_number ?? null) === $taxId &&
                    $this->inRange($image->date_of_issue ?? null, $filters) && ($generation = NativeSalesChange::generation($image->external_id ?? null))) {
                    $generations[$generation] = true;
                }
            }
            foreach (array_keys($generations) as $generation) {
                $key = $event->native_id . ':' . $generation;
                if (isset($ambiguous[$key])) { continue; }
                if (!isset($histories[$key]) && !isset($candidates[$key]) && ++$additional > $maximum) {
                    throw new ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE', 'Las cabeceras históricas superan el límite del corte. Selecciona un intervalo menor.', 413);
                }
                $images = NativeSalesChange::forBook($body->before, $body->after, $taxId, $generation);
                foreach ($images as &$image) {
                    if ($image['state'] === 'attributed' && !$this->inRange($image['issue_date'], $filters)) { $image = ['state' => 'outside_interval']; }
                }
                unset($image);
                $prior = $histories[$key] ?? ['events' => 0, 'included_in_baseline' => 0, 'event_digest' => null];
                $histories[$key] = [
                    'events' => $prior['events'] + 1,
                    'included_in_baseline' => $prior['included_in_baseline'] + (int) ($effect === 'included_in_baseline'),
                    'event_digest' => H::content(['previous' => $prior['event_digest'], 'event_hash' => $event->event_hash, 'effect' => $effect]),
                    'latest' => ['id' => $event->event_uuid, 'action' => $event->action, 'effect' => $effect,
                        'recorded_at_utc' => str_replace(' ', 'T', $event->recorded_at) . 'Z', 'event_hash' => $event->event_hash, ...$images],
                ];
            }
        });
        $current = $this->compareLive($epoch, $taxId, $live, $replay['rows']);
        foreach ($candidates as $key => $offset) {
            [$id, $generation] = explode(':', $key, 2);
            $status = isset($ambiguous[$key]) ? 'identity_ambiguous'
                : (($live[$id] ?? null) === $generation ? $current[$id] : 'historical_only');
            if ($status === 'historical_only' && !isset($histories[$key])) { continue; }
            $records[$offset]['native_sales_replay'] = ['state' => $status, 'generation' => $generation, ...($histories[$key] ?? $this->emptyHistory())];
            if ($status === 'divergent') { $records[$offset]['issues'][] = self::DIFFERENCE; }
            if ($status === 'identity_ambiguous') { $records[$offset]['issues'][] = self::AMBIGUOUS; }
            unset($histories[$key]);
        }
        foreach ($histories as $key => $history) {
            [$id, $generation] = explode(':', $key, 2);
            $after = $history['latest']['after'];
            $image = $after['state'] === 'attributed' ? $after : $history['latest']['before'];
            $identity = 'native_sales_history:' . $key;
            $records[] = ['identity' => $identity, 'kind' => 'native_sales_history', 'source_kind' => 'sales',
                'document' => ['native_id' => (int) $id, 'source_id' => 'documents:' . $id, 'source_document_id' => null,
                    'number' => trim(($image['series'] ?? '') . '-' . ($image['number'] ?? ''), '-'), 'applied_revision' => null, 'source_version_id' => null, 'status' => null],
                'current' => null, 'received' => null, 'issues' => [], 'metrics' => [],
                'native_sales_replay' => ['state' => 'historical_only', 'generation' => $generation, ...$history]];
        }
        $summary = ['format' => self::FORMAT, 'status' => 'verified', 'basis' => NativeSalesReplay::BASIS,
            'baseline_reference' => H::content(['book' => app(CompanyContext::class)->id(), 'manifest_hash' => $replay['proof']['baseline_manifest_hash']]),
            'transactional_source_boundary' => false, ...$this->counts($records)];
        return $this->withPaymentEvidence($records, $summary, $epoch, $replay['proof']['published_through'], $filters, $taxId, $ambiguous);
    }

    private function withPaymentEvidence(array &$records, array $summary, string $epoch, int $through, array $filters, string $taxId, array $ambiguous): array
    {
        $payments = $this->paymentEvidence->seal($records, $epoch, $through, $filters, $taxId, $ambiguous);
        usort($records, fn($a, $b) => strcmp($a['identity'], $b['identity']));
        return [...$summary, ...$payments];
    }

    private function compareLive(string $epoch, string $taxId, array $live, array $replayed): array
    {
        $compared = [];
        if (!$live) { return $compared; }
        $projection = $this->contract->salesBaselineProjection();
        foreach (array_chunk(array_keys($live), 200) as $ids) {
            $rows = DB::table('documents as d')->leftJoin('accounting_native_capture_heads as h', fn($join) => $join
                ->on('h.native_id', '=', 'd.id')->where('h.resource_table', 'documents')->where('h.epoch', $epoch))
                ->whereIn('d.id', $ids)->selectRaw('d.id, COALESCE(h.revision, 0) AS revision, ' . $projection . ' AS body')->get()->keyBy('id');
            foreach ($ids as $id) {
                $row = $rows->get($id);
                $image = $row ? json_decode($row->body, false, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING) : null;
                if (Attribution::canonicalTaxId($image->issuer_number ?? null) !== $taxId ||
                    NativeSalesChange::generation($image->external_id ?? null) !== $live[$id]) {
                    throw new ApiProblem('NATIVE_SALES_REPLAY_SCOPE_CHANGED', 'La cabecera observada no coincide con el emisor y la identidad del corte.', 409);
                }
                $state = $replayed[$id] ?? ['revision' => 0, 'image_hash' => null, 'published' => true];
                $compared[$id] = match (true) {
                    (int) $row->revision > $state['revision'] => 'awaiting_publication',
                    (int) $row->revision !== $state['revision'] || H::content($image) !== $state['image_hash'] => 'divergent',
                    !$state['published'] => 'baseline_revision_unpublished',
                    default => 'aligned',
                };
            }
        }
        return $compared;
    }

    private function generation(mixed $snapshot, string $taxId): ?string
    {
        $hash = $snapshot['source_generation_hash'] ?? null;
        return is_array($snapshot) && ($snapshot['source_attribution']['assessment']['book_tax_id'] ?? null) === $taxId &&
            $this->hash($hash) && NativeSourceObservation::verified($snapshot) && Attribution::matched($snapshot['source_attribution']) ? $hash : null;
    }

    private function inRange(mixed $date, array $filters): bool
    {
        return is_string($date) && $date >= $filters['from'] && $date <= $filters['to'];
    }

    private function emptyHistory(): array
    {
        return ['events' => 0, 'included_in_baseline' => 0, 'event_digest' => null, 'latest' => null];
    }

    private function counts(array $records): array
    {
        $counts = array_fill_keys(self::STATES, 0);
        foreach ($records as $record) {
            $state = $record['native_sales_replay']['state'] ?? null;
            if ($state !== null) { ++$counts[$state]; }
        }
        return ['record_count' => array_sum($counts), 'states' => $counts];
    }

    private function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{64}$/D', $value) === 1;
    }

    public function verifySealed(array $manifest, array $records): void
    {
        $this->paymentEvidence->verifySealed($manifest, $records);
        $evidence = $manifest['native_sales_replay'] ?? null;
        foreach ($records as $record) {
            $item = $record['native_sales_replay'] ?? null;
            if ($item === null && ($record['kind'] ?? null) !== 'native_sales_history') { continue; }
            if (($evidence['status'] ?? null) !== 'verified' || !is_array($item) ||
                ($record['source_kind'] ?? null) !== 'sales' || !in_array($record['kind'], ['document', 'native_sales_history'], true) ||
                !in_array($item['state'] ?? null, self::STATES, true) || !$this->hash($item['generation'] ?? null) ||
                !is_int($item['events'] ?? null) || !is_int($item['included_in_baseline'] ?? null) ||
                $item['included_in_baseline'] < 0 || $item['included_in_baseline'] > $item['events'] ||
                ($item['state'] === 'divergent') !== in_array(self::DIFFERENCE, $record['issues'], true) ||
                ($item['state'] === 'identity_ambiguous') !== in_array(self::AMBIGUOUS, $record['issues'], true) ||
                ($item['state'] === 'identity_ambiguous' && $item['events'] !== 0) ||
                ($record['kind'] === 'native_sales_history' && ($item['state'] !== 'historical_only' || !$item['events'] || $record['metrics'] || $record['issues']))) {
                throw new \RuntimeException('La evidencia de ventas del corte no tiene el alcance esperado.');
            }
            $latest = $item['latest'] ?? null;
            if ($item['events'] === 0) {
                if ($latest !== null || ($item['event_digest'] ?? null) !== null) { throw new \RuntimeException(); }
            } elseif (!is_array($latest) || !Str::isUuid($latest['id'] ?? '') || !$this->hash($latest['event_hash'] ?? null) ||
                !$this->hash($item['event_digest'] ?? null) || !in_array($latest['action'] ?? null, ['insert', 'update', 'delete'], true) ||
                !in_array($latest['effect'] ?? null, ['included_in_baseline', 'applied_after_baseline'], true) ||
                !in_array('attributed', [$latest['before']['state'] ?? null, $latest['after']['state'] ?? null], true)) {
                throw new \RuntimeException();
            }
        }
        if ($evidence === null) { return; }
        if (($evidence['format'] ?? null) !== self::FORMAT ||
            !in_array($evidence['status'] ?? null, ['verified', 'awaiting_baseline', 'issuer_unverified'], true)) { throw new \RuntimeException(); }
        if ($evidence['status'] === 'verified' && (($evidence['basis'] ?? null) !== NativeSalesReplay::BASIS ||
            !$this->hash($evidence['baseline_reference'] ?? null) || ($evidence['transactional_source_boundary'] ?? null) !== false ||
            H::content($this->counts($records)) !== H::content(['record_count' => $evidence['record_count'] ?? null, 'states' => $evidence['states'] ?? null]))) {
            throw new \RuntimeException();
        }
    }
}
