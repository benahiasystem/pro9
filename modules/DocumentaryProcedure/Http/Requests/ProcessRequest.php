<?php

namespace Modules\DocumentaryProcedure\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProcessRequest extends FormRequest
{
	public function authorize()
	{
		return true;
	}

	public function rules()
	{
		return [
			'name' => ['required', Rule::unique('tenant.documentary_processes', 'name')->ignore($this->route('id'))],
            'price' => 'nullable|numeric|min:0',
            'stages' => 'required|array|min:1',
            'stages.*' => ['required', 'integer', 'distinct', Rule::exists('tenant.documentary_offices', 'id')->where('active', 1)],
            // 'description' => 'max:250',
			'active'      => 'required|boolean',
		];
	}
}
