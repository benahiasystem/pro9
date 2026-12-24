<?php

namespace App\Support\Exact;

/** Reconcile the visible cents only. The original fractions are never overwritten. */
final class SalesReportProjection
{
    public static function prepare(ReportDataset $records): array
    {
        $summary = SalesConsolidated::summary($records);
        $rows = ReportProjection::money($records, SalesConsolidated::MONEY);
        // Resolve the documentary total first, then use the resulting net as the second target.
        foreach ([
            'total_sale'=>['net_sale'=>1, 'iva'=>1, 'other_adjustments'=>1],
            'net_sale'=>['gross_sale'=>1, 'discount'=>-1, 'charge'=>1],
        ] as $target=>$parts) {
            $key = 'rounding_'.$target;
            $rows = $rows->map(static function ($row) use ($target, $parts, $key) {
                $difference = Decimal::of($row['display'][$target]);
                foreach ($parts as $field=>$sign) {
                    $difference = $difference->minus(Decimal::of($row['display'][$field])->multipliedBy($sign));
                }
                $row[$key] = $difference->multipliedBy(100)->toBigInteger()->toInt();
                return $row;
            });
            foreach ($parts as $field=>$sign) {
                $counts = [-1=>0, 1=>0];
                foreach ($rows as $row) {
                    $direction = self::eligible($row, $key, $field, $sign);
                    if ($direction) ++$counts[$direction];
                }
                $pairs = min($counts);
                if (!$pairs) continue;
                // Equal numbers of increases and decreases preserve each column's exact rounded sum.
                $remaining = [-1=>$pairs, 1=>$pairs];
                $rows = $rows->map(static function ($row) use ($field, $sign, $key, &$remaining) {
                    $direction = self::eligible($row, $key, $field, $sign);
                    if ($direction && $remaining[$direction]) {
                        --$remaining[$direction];
                        $row[$key] -= $direction;
                        $row['display'][$field] = Decimal::represent(Decimal::of($row['display'][$field])
                            ->plus(Decimal::of($direction * $sign)->dividedBy(100)), 2, true);
                    }
                    return $row;
                });
            }
            // Independently rounded totals can be incompatible (e.g. 0.004 + 0.004 = 0.008).
            // Disclose any residual instead of creating fictitious taxes or discounts.
            $sum = 0;
            $rows = $rows->map(static function ($row) use ($key, &$sum, &$summary) {
                if ($row[$key]) $summary['rounding'][$key] = true;
                $sum += $row[$key];
                $row['display'][$key] = Decimal::represent(Decimal::of($row[$key])->dividedBy(100), 2, true);
                unset($row[$key]);
                return $row;
            });
            $summary['display'][$key] = Decimal::represent(Decimal::of($sum)->dividedBy(100), 2, true);
        }
        return [$rows, $summary];
    }

    private static function eligible(array $row, string $key, string $field, int $sign): int
    {
        $direction = $row[$key] <=> 0;
        if (!$direction) return 0;
        $residue = Decimal::readRequired($row, $field)->minus($row['display'][$field]);
        return $residue->multipliedBy($direction * $sign)->isPositive() ? $direction : 0;
    }
}
