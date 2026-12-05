<?php

namespace Modules\Accounting\Services;

use Brick\Math\{BigDecimal, RoundingMode};

/** Summarizes IVA evidenced by the rules frozen at document validation. */
final class OrdinaryFiscalRegister
{
    public const NON_TAXED_TREATMENTS = ['exempt', 'exonerated', 'out_of_scope', 'export'];

    public function months(array $rows, string $from, string $to): array
    {
        $groups = [];
        foreach ($rows as $row) { $groups[substr($row['fiscal_date'], 0, 7)][] = $row; }
        $months = [];
        foreach ($groups as $month => $records) {
            $rates = $issues = $treatments = [];
            $unclassifiedBase = $unclassifiedVat = BigDecimal::zero();
            $bookBase = $bookVat = BigDecimal::zero();
            foreach ($records as $row) {
                $bookBase = $bookBase->plus($row['amounts_ves_exact']['base']);
                $bookVat = $bookVat->plus($row['amounts_ves_exact']['vat']);
                $balance = $this->breakdown($row);
                $unclassifiedBase = $unclassifiedBase->plus($balance['base']);
                $unclassifiedVat = $unclassifiedVat->plus($balance['vat']);
                if ($balance['issues']) { $issues[] = ['record_id' => $row['id'], 'issues' => $balance['issues']]; }
                foreach ($balance['rates'] as $rate => $amounts) {
                    $rates[$rate] ??= ['base' => BigDecimal::zero(), 'vat' => BigDecimal::zero()];
                    foreach ($amounts as $key => $amount) { $rates[$rate][$key] = $rates[$rate][$key]->plus($amount); }
                }
                foreach ($balance['treatments'] as $treatment => $amount) {
                    $treatments[$treatment] = ($treatments[$treatment] ?? BigDecimal::zero())->plus($amount);
                }
            }
            uksort($rates, fn($left, $right) => BigDecimal::of($left)->compareTo($right));
            $byRate = [];
            $presentedBase = BigDecimal::of($this->money($unclassifiedBase));
            $presentedVat = BigDecimal::of($this->money($unclassifiedVat));
            foreach ($rates as $rate => $amounts) {
                $byRate[] = ['rate_percent' => (string) $rate, 'base_ves' => $this->money($amounts['base']),
                    'vat_ves' => $this->money($amounts['vat'])];
                $presentedBase = $presentedBase->plus($this->money($amounts['base']));
                $presentedVat = $presentedVat->plus($this->money($amounts['vat']));
            }
            $byTreatment = [];
            foreach (self::NON_TAXED_TREATMENTS as $treatment) {
                if (!isset($treatments[$treatment])) { continue; }
                $base = $this->money($treatments[$treatment]);
                $byTreatment[] = ['treatment' => $treatment, 'base_ves' => $base];
                $presentedBase = $presentedBase->plus($base);
            }
            $first = new \DateTimeImmutable($month . '-01');
            $months[] = ['month' => $month, 'full_month_requested' => $from <= $first->format('Y-m-d') && $to >= $first->format('Y-m-t'),
                'rates' => $byRate, 'non_taxed_treatments' => $byTreatment, 'unclassified_base_ves' => $this->money($unclassifiedBase),
                'unclassified_vat_ves' => $this->money($unclassifiedVat), 'records_requiring_review' => $issues,
                'rounding_base_ves' => $this->money($bookBase->minus($presentedBase)),
                'rounding_vat_ves' => $this->money($bookVat->minus($presentedVat))];
        }
        return $months;
    }

    private function breakdown(array $row): array
    {
        $snapshot = $row['rule_snapshot'];
        $base = BigDecimal::of($row['amounts_ves_exact']['base']);
        $vat = BigDecimal::of($row['amounts_ves_exact']['vat']);
        $rates = $treatments = [];
        $issues = [];
        if ($row['status'] === 'voided') { return compact('base', 'vat', 'rates', 'treatments', 'issues'); }
        if ($row['status'] !== 'validated') {
            return compact('base', 'vat', 'rates', 'treatments') + ['issues' => ['source_requires_review']];
        }
        $sign = str_contains($row['kind'], '_credit_note') ? -1 : 1;
        try {
            $conversion = BigDecimal::of($snapshot['rate']['value'] ?? '0');
            foreach ($snapshot['rules'] ?? [] as $evidence) {
                $component = $evidence['component'] ?? [];
                if (($component['tax'] ?? null) !== 'IVA') { continue; }
                $rule = $evidence['rule'] ?? [];
                $rate = BigDecimal::of($rule['rate_percent'] ?? '-1');
                if (!$conversion->isPositive() || $rate->isNegative() || ($rule['tax'] ?? null) !== 'IVA' ||
                    empty($rule['id']) || ($component['rule_id'] ?? null) !== $rule['id']) {
                    throw new \UnexpectedValueException();
                }
                $key = (string) $rate->stripTrailingZeros();
                $rates[$key] ??= ['base' => BigDecimal::zero(), 'vat' => BigDecimal::zero()];
                foreach (['base' => 'base', 'vat' => 'amount'] as $field => $operand) {
                    $value = BigDecimal::of($component[$operand]);
                    if ($value->isNegative()) { throw new \UnexpectedValueException(); }
                    $rates[$key][$field] = $rates[$key][$field]->plus($value->multipliedBy($conversion)->multipliedBy($sign));
                }
            }
            $classified = ['base' => BigDecimal::zero(), 'vat' => BigDecimal::zero()];
            foreach ($rates as $amounts) {
                foreach ($amounts as $key => $amount) { $classified[$key] = $classified[$key]->plus($amount); }
            }
            foreach ($snapshot['non_taxed_vat'] ?? [] as $component) {
                $treatment = $component['treatment'] ?? '';
                $amount = BigDecimal::of($component['base'] ?? '0');
                if (!in_array($treatment, self::NON_TAXED_TREATMENTS, true) || isset($treatments[$treatment]) ||
                    !is_string($component['source_reference'] ?? null) || mb_strlen(trim($component['source_reference'])) < 5 ||
                    !$conversion->isPositive() || !$amount->isPositive() ||
                    ($treatment === 'export' && !str_starts_with($row['kind'], 'sale_'))) {
                    throw new \UnexpectedValueException();
                }
                $treatments[$treatment] = $amount->multipliedBy($conversion)->multipliedBy($sign);
                $classified['base'] = $classified['base']->plus($treatments[$treatment]);
            }
            if ($classified['base']->abs()->toScale(2, RoundingMode::HALF_UP)->isGreaterThan($base->abs()) ||
                $classified['vat']->abs()->toScale(2, RoundingMode::HALF_UP)->isGreaterThan($vat->abs())) {
                throw new \UnexpectedValueException();
            }
        } catch (\Brick\Math\Exception\MathException | \UnexpectedValueException | \TypeError) {
            return compact('base', 'vat') + ['rates' => [], 'treatments' => [], 'issues' => ['vat_breakdown_unverified']];
        }
        $base = $base->minus($classified['base'])->toScale(2, RoundingMode::HALF_UP);
        $vat = $vat->minus($classified['vat'])->toScale(2, RoundingMode::HALF_UP);
        if (!$base->isZero() || !$vat->isZero()) { $issues[] = 'vat_treatment_unclassified'; }
        return compact('base', 'vat', 'rates', 'treatments', 'issues');
    }

    private function money(BigDecimal $value): string
    {
        return (string) $value->toScale(2, RoundingMode::HALF_UP);
    }
}
