<?php

namespace App\Support\Exact;

// ######## INICIO CALCULOS EXACTOS SAB ########
/** Actual tender and change are cents; retain the original request independently. */
final class TenderAllocation
{

    public static function calculate($payable, array $rows, ?array $cashMethods = null, ?string $documentCurrency = null): array
    {
        $cashMethods ??= \App\Services\Payments\Classification::cashIds();
        $target = Decimal::of($payable);
        if ($target->isNegative() || !$target->isEqualTo(Decimal::represent($target, 2))) {
            \App\Services\Fiscal\FiscalAmounts::error('total_payable', 'El importe liquidable debe ser no negativo y expresarse en céntimos.');
        }
        $received = $cash = $localCash = Decimal::of(0);
        foreach ($rows as $i => $row) {
            if (is_float($row['payment'] ?? null)) {
                \App\Services\Fiscal\FiscalAmounts::error('payments.'.$i.'.payment', 'Transmita el importe decimal como texto, sin convertirlo a flotante.');
            }
            $request = Decimal::of(Decimal::input($row['payment'] ?? null, 'payments.'.$i.'.payment'));
            $amount = Decimal::of(Decimal::represent($request, 2));
            if ($request->isNegative() || ($request->isPositive() && $amount->isZero())) {
                \App\Services\Fiscal\FiscalAmounts::error('payments.'.$i.'.payment', 'El cobro debe ser no negativo y liquidable en céntimos.');
            }
            $rows[$i]['requested'] = $request;
            $rows[$i]['received'] = $amount;
            $received = $received->plus($amount);
            if (in_array($row['payment_method_type_id'] ?? null, $cashMethods, true)) {
                $cash = $cash->plus($amount);
                if ($documentCurrency !== null && ($row['currency_type_id'] ?? null) === $documentCurrency) {
                    $localCash = $localCash->plus($amount);
                }
            }
        }
        $remaining = $received->minus($target);
        if ($remaining->isNegative()) $remaining = Decimal::of(0);
        if ($remaining->isGreaterThan($cash)) {
            \App\Services\Fiscal\FiscalAmounts::error('payments', 'El exceso sólo puede devolverse desde el efectivo recibido.');
        }
        // ######## INICIO VUELTO DE NOTA EN MONEDA DOCUMENTAL ########
        $useLocalCash = $documentCurrency !== null && !$localCash->isLessThan($remaining);
        foreach ($rows as $i => $row) {
            $eligible = in_array($row['payment_method_type_id'] ?? null, $cashMethods, true)
                && (!$useLocalCash || ($row['currency_type_id'] ?? null) === $documentCurrency);
            $change = $eligible
                ? ($remaining->isLessThan($row['received']) ? $remaining : $row['received']) : Decimal::of(0);
            $remaining = $remaining->minus($change);
            $net = $row['received']->minus($change);
            $snapshot = Decimal::snapshot([
                'payment'=>$net, 'change'=>$change, 'requested_payment'=>$row['requested'],
                'tendered_amount'=>$row['received'], 'cash_adjustment'=>$row['received']->minus($row['requested']),
            ], ['tendered_payment'=>Decimal::input((string)$row['requested']->toBigDecimal()), 'tender_position'=>$i]);
            unset($row['requested'], $row['received'], $row['calculation_snapshot']);
            $row['payment'] = Decimal::represent($net);
            $row['change'] = Decimal::represent($change);
            $row['calculation_snapshot'] = $snapshot;
            $rows[$i] = $row;
        }
        // ######## FIN VUELTO DE NOTA EN MONEDA DOCUMENTAL ########
        return array_values($rows);
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
