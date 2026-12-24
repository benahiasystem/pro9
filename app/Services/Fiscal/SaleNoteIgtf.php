<?php

namespace App\Services\Fiscal;

use App\Models\Tenant\{Company, SaleNote};
use App\Services\Payments\{Classification, MethodCurrency, ReceiptChange, TenderedReceipt};
use App\Support\Exact\Decimal as D;

/** The note settles commercial principal. Its receipt owns both the cash and the tax. */
final class SaleNoteIgtf
{
    public static function prepare(SaleNote $note, array $rows, $methods, $due, bool $splitChange, bool $later = false): array
    {
        $company = Company::query()->lockForUpdate()->firstOrFail();
        $enabled = (bool) $company->igtf_enabled;
        $rate = $company->igtf_rate;
        $currency = $note->currency_type_id;
        $contexts = [];
        foreach ($rows as $i => $row) {
            $method = $methods->get($row['payment_method_type_id']);
            MethodCurrency::resolve($method->currency_type_id, $currency, $row, true);
            validator($row, ['date_of_payment'=>'required|date_format:Y-m-d', 'exchange_rate_source'=>'nullable|string|max:255',
                'exchange_rate_date'=>'nullable|date'])->validate();
            if (PaymentQuote::reused($row)) FiscalAmounts::error('payments', 'El cobro debe ser nuevo.');
            $date = $row['date_of_payment'];
            $issuer = FiscalProfileService::at($company, $date);
            $row = Classification::withFinancialIntermediation($row, $method);
            $decision = SpecialTaxpayerPolicy::payment($issuer, $row, $method->currency_type_id, $date);
            $contexts[$i] = ['date'=>$date, 'decision'=>$decision, 'rate'=>$rate, 'issuer'=>$issuer];
            $row['igtf_status'] = $decision['igtf_status'];
            unset($row['change'], $row['_settlement_payment'], $row['calculation_snapshot']);
            $row = TenderedReceipt::prepare($row, $enabled, $rate);
            $values = FiscalAmounts::payment($row, $currency, $note->exchange_rate_sale, $enabled, $rate);
            $rows[$i] = array_replace($row, TenderedReceipt::withAllocation($values, $row['_tendered_input'] ?? null));
        }
        $rows = ReceiptChange::apply($rows, $due, $currency);
        foreach ($rows as $i => $row) {
            $change = D::of($row['change'] ?? 0);
            if ($later && $change->isPositive()) FiscalAmounts::error('payment', 'El abono supera el saldo disponible.');
            $values = FiscalAmounts::payment($row, $currency, $note->exchange_rate_sale, $enabled, $rate, $change->isPositive());
            $values = TenderedReceipt::withAllocation($values, $row['_tendered_input'] ?? null);
            if (isset($row['_settlement_payment'])) $values = ReceiptChange::withSettlement($values, $row['_settlement_payment']);
            $principal = D::readRequired($values, 'original_amount');
            $tax = D::readRequired($values, 'tax_amount');
            $gross = $principal->plus($change);
            if ($tax->isPositive() && !isset($row['_tendered_input']) && !isset($row['quoted_tax_amount'])) {
                FiscalAmounts::error('payments', 'Confirme el importe recibido con IGTF antes de registrar el pago.');
            }
            if (isset($row['quoted_tax_amount']) && !$tax->isEqualTo(D::input($row['quoted_tax_amount'], 'quoted_tax_amount'))) {
                FiscalAmounts::error('payments', 'El IGTF cambió. Revise el cobro de la nota de venta.');
            }
            $snapshot = $values['calculation_snapshot'];
            $snapshot['sale_note_igtf'] = $contexts[$i];
            $snapshot['values'] += D::snapshot([
                'document_tax'=>$tax->isPositive() ? FiscalAmounts::invoiceIgtf($values, $rate, $currency) : D::of(0),
                'tendered_original_amount'=>$gross, 'received_change'=>$change, 'total_tendered'=>$gross->plus($tax),
            ])['values'];
            if ($splitChange && $change->isPositive()) $snapshot['cash_change_disbursement'] = true;
            $values['change'] = D::represent(D::convert($change, $values['currency_type_id'], $currency, $values['exchange_rate']), 2);
            $values['payment_method_snapshot'] = Classification::snapshot($methods->get($row['payment_method_type_id']));
            $values['calculation_snapshot'] = $snapshot;
            $rows[$i] = array_replace(array_intersect_key($row, array_flip(['reference','payment_method_type_id','date_of_payment',
                'payment_destination_id','payment_filename','payment_file','payment_file_temp'])), $values);
        }
        return $rows;
    }

    public static function tax($payment)
    {
        return isset($payment->calculation_snapshot['sale_note_igtf']) ? D::readRequired($payment, 'tax_amount') : D::of(0);
    }

    public static function documentTax($payments)
    {
        return D::sum($payments->filter(fn ($p) => self::tax($p)->isPositive())
            ->map(fn ($p) => D::readRequired($p, 'document_tax')));
    }
}
