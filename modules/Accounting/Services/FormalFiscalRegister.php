<?php

namespace Modules\Accounting\Services;

use Brick\Math\{BigDecimal, RoundingMode};

/** Monthly review projection of the validated historical fiscal snapshots. */
final class FormalFiscalRegister
{
    public function months(array $rows, string $side, string $from, string $to): array
    {
        $months = [];
        foreach ($rows as $row) { $months[substr($row['fiscal_date'], 0, 7)][] = $row; }
        $result = [];
        foreach ($months as $month => $records) {
            $first = new \DateTimeImmutable($month . '-01');
            $result[] = [
                'month' => $month,
                'full_month_requested' => $from <= $first->format('Y-m-d') && $to >= $first->format('Y-m-t'),
                'rows' => $side === 'sales' ? $this->dailySales($records) : array_map($this->purchase(...), $records),
            ];
        }
        return $result;
    }

    private function dailySales(array $records): array
    {
        $dates = [];
        foreach ($records as $row) { $dates[$row['fiscal_date']][] = $row; }
        $result = [];
        foreach ($dates as $date => $rows) {
            $total = BigDecimal::zero();
            $invoices = [];
            $issues = [];
            foreach ($rows as $row) {
                $total = $total->plus($row['amounts_ves_exact']['total']);
                if ($row['issue_date'] !== $date) { $issues[] = 'issue_date_differs'; }
                if ($row['status'] === 'source_changed') { $issues[] = 'source_requires_review'; }
                if ($row['status'] === 'voided') { $issues[] = 'contains_voided_document'; }
                if ($row['kind'] === 'sale_invoice') { $invoices[] = $row['number']; }
            }
            $range = $this->range($invoices);
            if (!$range) { $issues[] = 'invoice_sequence_unverified'; }
            $result[] = ['date' => $date, 'first_invoice' => $range[0] ?? null, 'last_invoice' => $range[1] ?? null,
                'total_ves' => (string) $total->toScale(2, RoundingMode::HALF_UP),
                'record_ids' => array_column($rows, 'id'), 'issues' => array_values(array_unique($issues))];
        }
        return $result;
    }

    private function range(array $invoices): ?array
    {
        $series = [];
        foreach ($invoices as $number) {
            if (!preg_match('/^(.*?)([0-9]+)$/D', $number, $parts)) { return null; }
            $series[$parts[1]][] = [$parts[2], $number];
        }
        if (count($series) !== 1) { return null; }
        $items = array_values($series)[0];
        usort($items, fn($left, $right) => BigDecimal::of($left[0])->compareTo($right[0]));
        foreach ($items as $index => [$sequence]) {
            if ($index && !BigDecimal::of($items[$index - 1][0])->plus(1)->isEqualTo($sequence)) { return null; }
        }
        return [$items[0][1], $items[array_key_last($items)][1]];
    }

    private function purchase(array $row): array
    {
        return ['record_id' => $row['id'], 'fiscal_date' => $row['fiscal_date'], 'issue_date' => $row['issue_date'],
            'number' => $row['number'], 'kind' => $row['kind'], 'supplier' => $row['party'],
            'total_ves' => $row['amounts_ves']['total'], 'vat_supported_ves' => $row['amounts_ves']['vat'],
            'status' => $row['status']];
    }
}
