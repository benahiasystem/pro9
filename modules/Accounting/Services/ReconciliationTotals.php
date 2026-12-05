<?php

namespace Modules\Accounting\Services;

use App\Support\Exact\Decimal as D;
use Modules\Accounting\Support\ReconciliationHash;

/** Counts are integers; money is a fraction or explicitly unknown, never float. */
final class ReconciliationTotals
{
    public function summarize(array $records): array
    {
        $groups = [];
        foreach ($records as $record) {
            foreach ($record['metrics'] as $metric) {
                $dimensions = array_intersect_key($metric, array_flip(['scope', 'basis', 'date', 'currency', 'source_kind', 'type', 'state', 'profile']));
                $id = ReconciliationHash::content($dimensions); $side = $metric['side'];
                $groups[$id] ??= ['id' => $id, ...$dimensions, 'sides' => []];
                $groups[$id]['sides'][$side] ??= ['count' => 0, 'amounts' => []];
                $group = &$groups[$id]['sides'][$side]; $group['count']++;
                foreach ($metric['amounts'] as $field => $fraction) {
                    $group['amounts'][$field] ??= ['fraction' => D::fraction(0), 'known_count' => 0, 'unknown_count' => 0];
                    $amount = &$group['amounts'][$field];
                    if ($fraction === null) { $amount['unknown_count']++; }
                    else { $amount['fraction'] = D::fraction(D::of($amount['fraction'])->plus(D::of($fraction))); $amount['known_count']++; }
                    unset($amount);
                }
                unset($group);
            }
        }
        ksort($groups, SORT_STRING);
        foreach ($groups as &$group) {
            foreach ($group['sides'] as &$side) {
                foreach ($side['amounts'] as &$amount) {
                    $amount['known_sum'] = D::represent($amount['fraction'], 12, true);
                    $amount['complete'] = $amount['unknown_count'] === 0;
                    // The sum of known operands is not a complete total when
                    // some rows cannot be measured in this currency.
                    $amount['total'] = $amount['complete'] ? $amount['fraction'] : null;
                }
                unset($amount);
            }
            unset($side);
        }
        unset($group);
        return array_values($groups);
    }
}
