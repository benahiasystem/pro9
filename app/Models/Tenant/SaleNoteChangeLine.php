<?php

namespace App\Models\Tenant;

use App\Support\Exact\Decimal as D;
use App\Traits\PaymentModelHelperTrait;
use Modules\Finance\Models\GlobalPayment;

/** One actual outflow. The receipt itself remains the only payment applied to the sale. */
final class SaleNoteChangeLine extends ModelTenant
{
    use PaymentModelHelperTrait;

    protected $guarded = ['id'];
    protected $casts = ['context'=>'array', 'date_of_payment'=>'date'];

    public function associated_record_payment() { return $this->belongsTo(SaleNote::class, 'sale_note_id'); }
    public function payment_method_type() { return $this->belongsTo(PaymentMethodType::class); }
    public function global_payment() { return $this->morphOne(GlobalPayment::class, 'payment'); }
    public function scopeFilterRelationsPayments($query) { return $query->with(['payment_method_type', 'associated_record_payment']); }
    public function getPaymentFileUrl() { return null; }
    public function getPaymentAttribute() { return $this->original_amount; }
    public function getCashReceivedAmountAttribute() { return $this->associated_record_payment->isVoidedOrRejected() ? '0' : $this->original_amount; }

    public function getRowResourceCashPayment(): array
    {
        $note = $this->associated_record_payment;
        return ['type'=>'change_disbursement', 'type_transaction'=>'egress', 'type_transaction_description'=>'Vuelto',
            'date_of_issue'=>$this->date_of_payment->format('Y-m-d'), 'number_full'=>$note->number_full,
            'acquirer_name'=>$note->customer->name, 'acquirer_number'=>$note->customer->number,
            'currency_type_id'=>$this->currency_type_id, 'document_type_description'=>$note->getDocumentTypeDescription(),
            'payment_method_type_id'=>$this->payment_method_type_id, 'payment'=>$this->cash_received_amount];
    }

    public function getDataCashPaymentReport(): array
    {
        return $this->getRowResourceCashPayment() + ['total'=>$this->associated_record_payment->total, 'items_description_html'=>''];
    }

    public function getRowIncomeSummaryPayment(): array
    {
        $amount = D::convert($this->cash_received_amount, $this->currency_type_id, 'VES', $this->exchange_rate);
        return $this->getRowResourceCashPayment() + ['date_time_of_issue'=>$this->date_of_payment->format('Y-m-d').' 00:00:00',
            'payment_method_type_description'=>$this->context['method']['description'], 'total'=>$this->associated_record_payment->total,
            'change'=>0, 'payment_for_calculate'=>D::represent($amount->negated())];
    }
}
