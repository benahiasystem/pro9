<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Illuminate\Support\Collection;
use Brick\Math\BigRational;
use Modules\Accounting\Models\PurchaseClaimCase;
use Modules\Accounting\Support\{ReconciliationHash, TenantDB as DB};

final class NativeVatComparison
{
    public function observeSales(array $ids, int $limit): array
    {
        $schema = DB::getSchemaBuilder();
        if (!$ids || !$schema->hasColumns('document_taxes', ['id', 'document_id', 'document_payment_id',
            'tax_kind', 'code', 'percentage', 'base', 'amount', 'calculation_snapshot'])) {
            return [];
        }
        $rows = DB::table('document_taxes')->whereIn('document_id', $ids)
            ->where('tax_kind', 'IVA')->whereNull('document_payment_id')
            ->orderBy('id')->limit($limit + 1)->get([
                'id', 'document_id', 'code', 'percentage', 'base', 'amount', 'calculation_snapshot',
            ]);
        if ($rows->count() > $limit) {
            throw new \Modules\Accounting\Domain\ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE',
                'El detalle de IVA supera el límite del corte. Selecciona un intervalo menor.', 413);
        }
        $special = collect();
        if ($schema->hasColumns('document_items', ['document_id', 'affectation_igv_type_id'])) {
            $specialRows = DB::table('document_items')->whereIn('document_id', $rows->where('code', 'E')->pluck('document_id')->unique())
                ->where('affectation_igv_type_id', '<>', '10')->distinct()
                ->limit($limit + 1)->get(['document_id', 'affectation_igv_type_id']);
            if ($specialRows->count() > $limit) {
                throw new \Modules\Accounting\Domain\ApiProblem('RECONCILIATION_SCOPE_TOO_LARGE',
                    'El detalle de partidas no gravadas supera el límite del corte.', 413);
            }
            $special = $specialRows->groupBy('document_id');
        }

        return $rows->groupBy('document_id')->map(fn($taxes, $id) => [
            'taxes' => $taxes,
            'non_taxed_codes' => $special->get($id, collect())->pluck('affectation_igv_type_id')->all(),
        ])->all();
    }

    private function component(string $bucket, mixed $base, mixed $vat): array
    {
        $base = D::of($base);
        $vat = D::of($vat);
        if ($base->isNegative() || $vat->isNegative()) { throw new \UnexpectedValueException(); }
        return ['bucket' => $bucket, 'base' => D::fraction($base), 'vat' => D::fraction($vat)];
    }

    public function compareSale(array $observed, array $validation, array $header): array
    {
        return $this->compare('native_document_tax_rows_and_frozen_validation', $validation, $header, function () use ($observed) {
            $native = [];
            foreach ($observed['taxes'] as $row) {
                $rate = D::readRequired($row, 'percentage');
                $base = D::readRequired($row, 'base');
                $vat = D::readRequired($row, 'amount');
                if ($rate->isPositive() && in_array($row->code, ['G', 'R', 'A'], true)) {
                    $bucket = 'rate:' . D::represent($rate);
                } elseif ($rate->isZero() && $vat->isZero() && $row->code === 'E') {
                    $bucket = match ($observed['non_taxed_codes']) {
                        ['20'] => 'treatment:exempt',
                        ['EXP'] => 'treatment:export',
                        default => throw new \UnexpectedValueException(),
                    };
                } else { throw new \UnexpectedValueException(); }
                $native[] = [...$this->component($bucket, $base, $vat), 'id' => (string) $row->id, 'code' => $row->code];
            }
            return [$native, null];
        });
    }

    public function comparePurchase(array $native, array $validation, array $header): array
    {
        $basis = 'accredited_purchase_items_and_frozen_validation';
        $observationHash = $native['purchase_review']['observation_hash'] ?? null;
        if (!is_string($observationHash)) { return ['status' => 'unverified', 'basis' => $basis]; }
        $case = PurchaseClaimCase::where('source_identity', $native['source_id'])
            ->where('observation_hash', $observationHash)->first(['observation']);
        if (!is_array($case?->observation) || !hash_equals($observationHash, ReconciliationHash::content($case->observation))) {
            return ['status' => 'unverified', 'basis' => $basis];
        }
        $observation = $case->observation;
        $comparison = $this->compare($basis, $validation, $header, function () use ($observation, $header) {
            $nativeLines = [];
            $lineValue = D::of(0);
            $lineAdjustments = ['total_discount' => D::of(0), 'total_charge' => D::of(0)];
            foreach ($observation['lines'] as $line) {
                if ($line['table'] !== 'purchase_items') { throw new \UnexpectedValueException(); }
                $fields = $line['fields'];
                $rate = D::of($fields['percentage_igv']['value'] ?? null);
                $vat = D::of($fields['total_igv']['value'] ?? null);
                $base = D::of($fields['total_base_igv']['value'] ?? null);
                $bucket = match (true) {
                    ($fields['affectation_igv_type_id']['value'] ?? null) === '10' && $rate->isPositive() => 'rate:' . D::represent($rate),
                    ($fields['affectation_igv_type_id']['value'] ?? null) === '20' && $rate->isZero() && $vat->isZero() => 'treatment:exempt',
                    default => throw new \UnexpectedValueException(),
                };
                $lineValue = $lineValue->plus(D::of($fields['total_value']['value'] ?? null));
                foreach ($lineAdjustments as $field => $amount) {
                    $lineAdjustments[$field] = $amount->plus(D::of($fields[$field]['value'] ?? null));
                }
                $nativeLines[] = [...$this->component($bucket, $base, $vat), 'id' => $fields['id']['value']];
            }
            $discount = D::of($observation['header_fields']['total_discount']['value'] ?? null)->minus($lineAdjustments['total_discount']);
            $charge = D::of($observation['header_fields']['total_charge']['value'] ?? null)->minus($lineAdjustments['total_charge']);
            if ($discount->isNegative() || $charge->isNegative()) { throw new \UnexpectedValueException(); }
            if (!$charge->isZero() && !$lineValue->minus($discount)->plus($charge)->isEqualTo(D::of($header['base'] ?? null))) {
                throw new \UnexpectedValueException();
            }
            $adjustment = $discount->isZero() && $charge->isZero() ? null
                : $this->purchaseHeaderAdjustment($observation, $nativeLines, $header, $discount, $charge);
            return [$nativeLines, $adjustment];
        });
        return [...$comparison, 'purchase_observation_sha256' => $observationHash];
    }

    private function purchaseHeaderAdjustment(array $observation, array $lines, array $header, BigRational $discount,
        BigRational $charge): array
    {
        $buckets = $this->summarize($lines);
        $taxed = array_filter($buckets, fn($key) => str_starts_with($key, 'rate:'), ARRAY_FILTER_USE_KEY);
        $oldBase = D::sum(array_column($taxed, 'base'));
        $oldVat = D::sum(array_column($taxed, 'vat'));
        $oldExempt = D::of($buckets['treatment:exempt']['base'] ?? 0);
        $base = D::of($observation['header_fields']['total_taxed']['value'] ?? null);
        $exempt = D::of($observation['header_fields']['total_exonerated']['value'] ?? null);
        $vat = D::of($header['vat'] ?? null);
        $factor = $oldBase->isZero() ? D::of(1) : $base->dividedBy($oldBase);
        if ($base->isNegative() || $base->isGreaterThan($oldBase)
            || $exempt->isNegative() || $exempt->isGreaterThan($oldExempt)
            || !$oldBase->minus($base)->plus($oldExempt->minus($exempt))->isEqualTo($discount)
            || !$base->plus($exempt)->plus($charge)->isEqualTo(D::of($header['base'] ?? null))
            || !$oldVat->multipliedBy($factor)->isEqualTo($vat)) {
            throw new \UnexpectedValueException();
        }
        // SAB applies the same reduction factor to the taxable pool and its VAT.
        foreach ($taxed as $key => $amounts) {
            $buckets[$key] = [
                'base' => D::fraction(D::of($amounts['base'])->multipliedBy($factor)),
                'vat' => D::fraction(D::of($amounts['vat'])->multipliedBy($factor)),
            ];
        }
        if (isset($buckets['treatment:exempt'])) {
            $buckets['treatment:exempt']['base'] = D::fraction($exempt);
        }
        return ['buckets' => $buckets,
            ...(!$discount->isZero() ? ['header_discount' => [
                'basis' => 'accredited_header_totals_and_proportional_taxable_reduction',
                'amount' => D::fraction($discount), 'taxable_factor' => D::fraction($factor), 'buckets' => $buckets,
            ]] : []),
            ...(!$charge->isZero() ? ['header_charge' => [
                'basis' => 'accredited_commercial_charge_outside_vat_buckets', 'amount' => D::fraction($charge),
            ]] : []),
        ];
    }

    private function compare(string $basis, array $validation, array $header, callable $nativeRows): array
    {
        try {
            [$native, $adjustment] = $nativeRows();
            $reviewed = [];
            foreach ($validation['rules'] ?? [] as $entry) {
                $component = $entry['component'] ?? [];
                if (($component['tax'] ?? null) !== 'IVA') { continue; }
                $rule = $entry['rule'] ?? [];
                if (!isset($rule['id']) || ($component['rule_id'] ?? null) !== $rule['id'] ||
                    ($rule['tax'] ?? null) !== 'IVA') { throw new \UnexpectedValueException(); }
                $reviewed[] = $this->component('rate:' . D::represent($rule['rate_percent'] ?? null), $component['base'] ?? null, $component['amount'] ?? null);
            }
            foreach ($validation['non_taxed_vat'] ?? [] as $component) {
                $treatment = $component['treatment'] ?? null;
                if (!in_array($treatment, OrdinaryFiscalRegister::NON_TAXED_TREATMENTS, true)) { throw new \UnexpectedValueException(); }
                $reviewed[] = $this->component('treatment:' . $treatment, $component['base'] ?? null, '0');
            }
            if (!$native || !$reviewed || !isset($header['base'], $header['vat'])) { throw new \UnexpectedValueException(); }
            $nativeBuckets = $adjustment['buckets'] ?? $this->summarize($native);
            $reviewedBuckets = $this->summarize($reviewed);
            $keys = array_unique([...array_keys($nativeBuckets), ...array_keys($reviewedBuckets)]);
            sort($keys, SORT_STRING);
            $buckets = [];
            foreach ($keys as $bucket) {
                $source = $nativeBuckets[$bucket] ?? null;
                $book = $reviewedBuckets[$bucket] ?? null;
                $buckets[] = ['bucket' => $bucket, 'native' => $source, 'validated' => $book,
                    'matches' => $source !== null && $book !== null
                        && D::represent($source['base'], 12) === D::represent($book['base'], 12)
                        && D::represent($source['vat'], 12) === D::represent($book['vat'], 12)];
            }
            $headerChecks = [];
            foreach (['base', 'vat'] as $field) {
                $headerChecks[$field] = D::represent(D::sum(array_column($nativeBuckets, $field)), 12) === D::represent($header[$field], 12);
            }
            $status = in_array(false, $headerChecks, true) ? 'incomplete_header_coverage'
                : (in_array(false, array_column($buckets, 'matches'), true) ? 'different' : 'matched');
            return ['status' => $status, 'basis' => $basis, 'native_rows_sha256' => ReconciliationHash::content($native),
                'native_rows' => $native, 'header_matches' => $headerChecks, 'buckets' => $buckets,
                ...array_diff_key($adjustment ?? [], ['buckets' => true])];
        } catch (\UnexpectedValueException | \JsonException | \Illuminate\Validation\ValidationException | \Brick\Math\Exception\MathException) {
            return ['status' => 'unverified', 'basis' => $basis];
        }
    }

    private function summarize(array $rows): array
    {
        return collect($rows)->groupBy('bucket')->map(fn(Collection $group) => [
            'base' => D::fraction(D::sum($group->pluck('base'))),
            'vat' => D::fraction(D::sum($group->pluck('vat'))),
        ])->all();
    }
}
