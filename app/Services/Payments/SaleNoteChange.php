<?php

namespace App\Services\Payments;

use App\Models\Tenant\{PaymentMethodType, SaleNotePayment};
use App\Support\Exact\Decimal as D;

final class SaleNoteChange
{
    /** The target comes from the server's net receipt, in the currency actually tendered. */
    public static function plan($note, array $payment, array $lines): array
    {
        if (!array_is_list($lines) || ($payment['payment_method_snapshot']['collection_kind'] ?? null) !== 'cash') {
            Classification::error('change_disbursements', 'El vuelto requiere un cobro nuevo en efectivo.');
        }
        if (!$note->getConnection()->getSchemaBuilder()->hasTable('sale_note_change_lines')) {
            Classification::error('change_disbursements', 'Actualice el registro de vueltos de notas de venta.');
        }
        $change = D::readRequired($payment, 'received_change');
        return ChangeDisbursementPlan::forMethods(D::represent($change, 2, true), $payment['currency_type_id'],
            $payment['exchange_rate'], $lines, (int)$note->establishment_id, true);
    }

    public static function register(SaleNotePayment $receipt, array $plan): void
    {
        $cash = $receipt->global_payment->destination;
        if (!$cash instanceof \App\Models\Tenant\Cash || !$cash->state
            || (int)$cash->user?->establishment_id !== (int)$receipt->associated_record_payment->establishment_id) {
            Classification::error('change_disbursements', 'Abra una caja de la sucursal de la nota para entregar el vuelto.');
        }
        foreach ($plan['lines'] as $index => $line) {
            $method = PaymentMethodType::query()->lockForUpdate()->findOrFail($line['payment_method_type_id']);
            $outflow = $receipt->change_disbursements()->create([
                'sale_note_id'=>$receipt->sale_note_id, 'position'=>$index,
                'payment_method_type_id'=>$method->id, 'currency_type_id'=>$line['currency_type_id'],
                'original_amount'=>$line['amount'], 'exchange_rate'=>$plan['exchange_rate'],
                'date_of_payment'=>$receipt->date_of_payment->format('Y-m-d'), 'reference'=>$line['reference'],
                'calculation_snapshot'=>D::snapshot(['original_amount'=>D::of($line['amount']),
                    'source_equivalent'=>D::readRequired($line, 'source_equivalent')]),
                'context'=>['method'=>Classification::snapshot($method), 'source_currency'=>$receipt->currency_type_id],
            ]);
            ReceiptDestination::attach($outflow, ['payment_destination_id'=>$line['payment_destination_id']]);
            if ($outflow->global_payment->cash_session_id !== $receipt->global_payment->cash_session_id) {
                Classification::error('change_disbursements', 'El turno cambió durante el registro del vuelto.');
            }
        }
    }
}
