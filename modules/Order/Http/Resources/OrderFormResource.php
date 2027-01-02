<?php

namespace Modules\Order\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Order\Models\OrderForm;

class OrderFormResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request
     * @return array
     */
    public function toArray($request)
    {
        /** @var OrderForm $orderForm */
        $orderForm = $this->resource;
        $order_form = $orderForm->toArray();
        $user = $orderForm->user;
        $order_form['user'] = $user ? $user->only(['id', 'name', 'type']) : null;

        return [
            'id' => $orderForm->id,
            'external_id' => $orderForm->external_id,
            'number' => $orderForm->number_full,
            'date_of_issue' => $orderForm->date_of_issue->format('Y-m-d'),
            'customer_email' => $orderForm->customer->email,
            'customer_telephone' => optional($orderForm->person)->telephone,
            'order_form' => $order_form,
            'message_text' => "Su orden de pedido {$orderForm->number_full} ha sido generada correctamente, puede revisarla en el siguiente enlace: ".url('')."/order-forms/print/{$orderForm->external_id}/a4"
        ];
    }
}
