<?php

namespace App\Models\Tenant;

use App\Support\Exact\Decimal;

// ######## INICIO EGRESO DE VUELTO DE NOTA DE VENTA POS ########
/** Read the cash outflow from the same immutable receipt that funds it. */
final class SaleNoteChangeDisbursement extends SaleNotePayment
{
    protected $table = 'sale_note_payments';

    public function getPaymentFileUrl() { return null; }

    public function getRowResourceCashPayment()
    {
        return array_replace(parent::getRowResourceCashPayment(), [
            'type' => 'change_disbursement',
            'type_transaction' => 'egress',
            'type_transaction_description' => 'Vuelto',
            'currency_type_id' => $this->currency_type_id,
            'payment' => $this->associated_record_payment->isVoidedOrRejected() ? '0'
                : Decimal::represent(Decimal::readRequired($this, 'received_change')),
        ]);
    }

    public function getRowIncomeSummaryPayment()
    {
        $row = parent::getRowIncomeSummaryPayment();
        $change = $this->associated_record_payment->isVoidedOrRejected() ? Decimal::of(0) : Decimal::readRequired($this, 'received_change');
        return array_replace($row, [
            'type' => 'change_disbursement',
            'currency_type_id' => $this->currency_type_id,
            'change' => 0,
            'payment' => Decimal::represent($change),
            'payment_for_calculate' => Decimal::represent(Decimal::convert($change, $this->currency_type_id, 'VES', $this->exchange_rate)->negated()),
        ]);
    }
}
// ######## FIN EGRESO DE VUELTO DE NOTA DE VENTA POS ########
