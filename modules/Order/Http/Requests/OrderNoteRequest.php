<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Class OrderNoteRequest
 *
 * @package Modules\Order\Http\Requests
 * @mixin FormRequest
 */
class OrderNoteRequest extends FormRequest
{

    public function authorize()
    {
        return true;
    }

    public function rules()
    {

        return [
            'customer_id' => [
                'required',
            ],
            'exchange_rate_sale' => [
                'required',
                'numeric',
                'min:0.01'
            ],
            'currency_type_id' => [
                'required',
            ],
            'date_of_issue' => [
                'required',
            ],

            // ######## INICIO VALIDACION DE ANTICIPOS NUEVOS ########
            'previous_prepayment_count' => 'required_with:additional_prepayments|integer|min:0',
            'additional_prepayments' => 'sometimes|array',
            'additional_prepayments.*' => 'array',
            'additional_prepayments.*.payment_method_type_id' => 'required|string',
            'additional_prepayments.*.date_of_payment' => 'required|date_format:Y-m-d',
            'additional_prepayments.*.reference' => 'nullable|string',
            // ######## FIN VALIDACION DE ANTICIPOS NUEVOS ########
            'additional_data' => 'nullable|array',
            'additional_data.*.title' => 'required',
            'additional_data.*.description' => 'required',
        ];
    }
}
