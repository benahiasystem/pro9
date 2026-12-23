<?php

namespace App\Services\Payments;

use App\Services\Fiscal\FiscalAmounts;
use App\Support\Exact\Decimal as D;
use Brick\Math\BigRational;

// ######## INICIO MONEDA DEL MEDIO DE COBRO ########
/** Settle received cents, then allocate documentary excess only to real cash. */
final class ReceiptChange
{
    public static function apply(array $rows, $payable, string $documentCurrency, ?BigRational $commercialTotal = null): array
    {
        // This marker is produced only from the complete, server-normalized batch.
        foreach ($rows as &$row) unset($row['_settlement_payment']);
        unset($row);
        $payable = D::of($payable);
        $sum = D::sum(array_map(fn ($row) => D::readRequired($row, 'payment'), $rows));
        $cashMethods = Classification::cashIds();
        // ######## INICIO PRIORIDAD DE VUELTO EN MONEDA DOCUMENTAL ########
        $excess = $sum->minus($payable);
        $cashInDocumentCurrency = D::of(0);
        foreach ($rows as $row) {
            if (!self::recorded($row) && ($row['currency_type_id'] ?? null) === $documentCurrency
                && in_array((string) ($row['payment_method_type_id'] ?? ''), $cashMethods, true)) {
                $cashInDocumentCurrency = $cashInDocumentCurrency->plus(
                    D::min(D::readRequired($row, 'payment'), D::readRequired($row, 'original_amount'))
                );
            }
        }
        $returnInDocumentCurrency = $excess->isPositive() && $excess->isEqualTo(D::represent($excess, 2))
            && !$cashInDocumentCurrency->isLessThan($excess);
        // ######## FIN PRIORIDAD DE VUELTO EN MONEDA DOCUMENTAL ########
        // ######## INICIO CONCILIACION DEL VUELTO CON IGTF ########
        if ($returnInDocumentCurrency && $documentCurrency === 'VES' && ($commercialTotal ?? $payable)->isEqualTo($payable)) {
            $excess = self::reconcileTaxedTender($rows, $payable, $excess, $cashInDocumentCurrency);
        }
        // ######## FIN CONCILIACION DEL VUELTO CON IGTF ########
        $closingIndex = null;
        foreach ($rows as $index => $row) {
            if ($documentCurrency === 'VES' && ($row['currency_type_id'] ?? null) === 'USD'
                && !self::recorded($row) && in_array((string) ($row['payment_method_type_id'] ?? ''), $cashMethods, true)) {
                $closingIndex = $index;
            }
        }
        if ($closingIndex !== null && !$returnInDocumentCurrency) {
            $row = $rows[$closingIndex];
            $principal = D::readRequired($row, 'payment');
            $remaining = $payable->minus($sum->minus($principal));
            if ($remaining->isPositive()) {
                $receivedDue = D::of(D::represent(D::convert($remaining, $documentCurrency, 'USD', $row['exchange_rate']), 2));
                // Settle the net USD cents before deriving change. Dividing a rounded
                // VES excess back to USD can reject an otherwise exact cash change.
                $received = D::readRequired($row, 'original_amount');
                if ($receivedDue->isPositive() && !$receivedDue->isGreaterThan($received)) {
                    $change = $received->minus($receivedDue);
                    if ($change->isPositive()) {
                        $row['original_amount'] = D::represent($receivedDue, 2, true);
                        $row['change'] = D::represent($change, 2, true);
                    }
                    if ($change->isPositive() || !$principal->isEqualTo($remaining)) {
                        // All callers rebuild the net snapshot and IGTF, then apply
                        // this internal target and retain its exact rounding adjustment.
                        $row['payment'] = D::represent($remaining);
                        $row['_settlement_payment'] = D::fraction($remaining);
                    }
                    $rows[$closingIndex] = $row;
                    return TenderedReceipt::finish($rows, $cashMethods, $payable);
                }
            }
        }
        if (!$excess->isPositive()) return TenderedReceipt::finish($rows, $cashMethods, $payable);

        $remaining = $excess;
        foreach ($rows as $index => $row) {
            // A historical receipt has already settled its own cash and change.
            if (self::recorded($row)) continue;
            if (!in_array((string) ($row['payment_method_type_id'] ?? ''), $cashMethods, true) || !$remaining->isPositive()) continue;
            if ($returnInDocumentCurrency && $row['currency_type_id'] !== $documentCurrency) continue;
            $available = D::readRequired($row, 'payment');
            if ($returnInDocumentCurrency) $available = D::min($available, D::readRequired($row, 'original_amount'));
            $applied = D::min($remaining, $available);
            $change = D::convert($applied, $documentCurrency, $row['currency_type_id'], $row['exchange_rate']);
            // The final documentary balance may differ from the nearest received cent.
            // Keep the real received amount and let persistence record the difference
            // as a payment adjustment instead of inventing an unpayable cash change.
            if (count($rows) === 1 && D::of(D::represent($change, 2))->isZero()) {
                $row['_settlement_payment'] = D::fraction(D::readRequired($row, 'payment')->minus($applied));
                $rows[$index] = $row;
                $remaining = $remaining->minus($applied);
                continue;
            }
            $row['change'] = D::represent($change, 2);
            if (!D::of($row['change'])->isEqualTo($change)) FiscalAmounts::error('payments', 'El vuelto convertido requiere un importe liquidable en céntimos.');
            $net = D::readRequired($row, 'original_amount')->minus($change);
            if ($net->isNegative()) FiscalAmounts::error('payments', 'El vuelto supera el efectivo recibido.');
            $netApplied = D::readRequired($row, 'payment')->minus($applied);
            $row['original_amount'] = D::represent($net);
            $row['payment'] = D::represent($netApplied);
            $rows[$index] = $row;
            $remaining = $remaining->minus($applied);
        }
        if ($remaining->isPositive()) FiscalAmounts::error('payments', 'El exceso sólo puede devolverse desde el efectivo recibido.');
        return TenderedReceipt::finish($rows, $cashMethods, $payable);
    }

    // ######## INICIO CONCILIACION DEL VUELTO CON IGTF ########
    private static function reconcileTaxedTender(array &$rows, BigRational $payable, BigRational $excess, BigRational $cash): BigRational
    {
        $gross = $tax = $appliedTax = D::of(0);
        $taxedIndex = null;
        foreach ($rows as $index => $row) {
            if (self::recorded($row)) return $excess;
            $receivedTax = D::readRequired($row, 'tax_amount');
            $convertedTax = D::convert($receivedTax, $row['currency_type_id'], 'VES', $row['exchange_rate']);
            $tax = $tax->plus($convertedTax);
            $appliedTax = $appliedTax->plus(D::represent($convertedTax, 2));
            $gross = $gross->plus(D::readRequired($row, 'converted_principal'))->plus($convertedTax);
            if ($receivedTax->isPositive()) $taxedIndex = $index;
        }
        if ($taxedIndex === null || !$appliedTax->isEqualTo(D::represent($tax, 2))) return $excess;

        $change = D::of(D::represent($gross, 2))->minus(D::represent($payable->plus($tax), 2));
        if (!$change->isPositive() || $change->isGreaterThan($cash) || $change->isEqualTo($excess)) return $excess;

        // Reconcile the conversion on a USD receipt while keeping its actual principal and tax in USD.
        $adjusted = D::readRequired($rows[$taxedIndex], 'payment')->plus($change->minus($excess));
        if (!$adjusted->isPositive()) return $excess;
        $rows[$taxedIndex]['_settlement_payment'] = D::fraction($adjusted);
        return $change;
    }
    // ######## FIN CONCILIACION DEL VUELTO CON IGTF ########

    /** Update both representations from an internally computed exact application. */
    public static function settleClosingBalance(array $values, BigRational $balance): array
    {
        $principal = D::readRequired($values, 'payment');
        if (!$principal->isEqualTo($balance) && $principal->isEqualTo(D::represent($balance, 2))) {
            return self::withSettlement($values, $balance);
        }
        return $values;
    }

    public static function withSettlement(array $values, $applied): array
    {
        $applied = D::of($applied);
        $values['payment'] = D::represent($applied);
        $values['calculation_snapshot']['values']['payment'] = D::fraction($applied);
        $values['calculation_snapshot']['values']['payment_adjustment'] = D::fraction(
            $applied->minus(D::readRequired($values, 'converted_principal'))
        );
        return $values;
    }

    private static function recorded(array $row): bool
    {
        return !empty($row['_reused_receipt']) || !empty($row['id']) || !empty($row['receipt_parent_id'])
            || !empty($row['receipt_origin']) || !empty($row['payment_method_snapshot']['receipt_origin'])
            || !empty($row['source_sale_note_payment_id']) || !empty($row['source_quotation_payment_id'])
            || !empty($row['source_technical_service_payment_id']);
    }
}
// ######## FIN MONEDA DEL MEDIO DE COBRO ########
