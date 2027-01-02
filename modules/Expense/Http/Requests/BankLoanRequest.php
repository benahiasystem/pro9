<?php

namespace Modules\Expense\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Class BankLoanRequest
 *
 * @package Modules\Expense\Http\Requests
 * @mixin  FormRequest
 */
class BankLoanRequest extends FormRequest
{

    public function authorize()
    {
        return true;
    }

    public function rules()
    {

        return [
            /*
            'bank_id' => [
                'required',
            ],
            */
            'number' => [
                'required',
                'integer',
                'between:-2147483648,2147483647',
            ],
            'bank_account_id' => [
                'required',
            ],
            'date_of_issue' => [
                'required',
            ],
            'fee' => [
                'required',
                'array',
                'min:1',
            ],
            'fee.*.date' => [
                'required',
                'date',
            ],
            'fee.*.amount' => [
                'required',
                'numeric',
                'min:0',
            ],
            'fee.*.currency_type_id' => [
                'required',
                'string',
            ],
        ];
    }
}
