<?php

    namespace Modules\DocumentaryProcedure\Http\Requests;

    use Illuminate\Foundation\Http\FormRequest;
    use Illuminate\Validation\Rule;

    class DocumentarySimplifyRequest extends FormRequest
    {
        public function authorize()
        {
            return true;
        }

        public function rules()
        {
            return [
                'date_register' => 'required',
                'time_register' => 'required',
                'guides' => 'required|array',
                'guides.*.id' => 'nullable|integer|min:0',
                'guides.*.user_id' => 'nullable|integer|min:1',
                'guides.*.doc_office_id' => 'nullable|integer|min:1',
                'documentary_process_id' => 'required',
                'person_id' => 'required',
                'invoice' => 'required',

            ];
        }
    }
