<?php

    namespace Modules\Suscription\Http\Requests;


    use App\Models\Tenant\Person;
    use Illuminate\Foundation\Http\FormRequest;
    use Illuminate\Validation\Rule;


    /**
     * Class PlanSuscriptionRequest
     *
     * @package Modules\Suscription\Http\Requests
     * @mixin FormRequest
     */
    class PaymentsSuscriptionRequest extends FormRequest
    {

        public function withValidator($validator)
        {
            $validator->after(function ($validator) {
                $parentId = $this->input('parent_customer_id');
                $childId = $this->input('children_customer_id');
                if (!$parentId || !$childId) {
                    return;
                }

                $parent = Person::query()->find($parentId);
                $child = Person::query()->select(['id', 'parent_id'])->find($childId);
                if (!$parent) {
                    $validator->errors()->add('parent_customer_id', 'El representante seleccionado no existe.');
                }
                if (!$child || (int) $child->parent_id !== (int) $parentId) {
                    $validator->errors()->add('children_customer_id', 'El estudiante no pertenece al representante seleccionado.');
                }

                $submittedParentId = data_get($this->input('parent_customer'), 'id');
                $submittedChildId = data_get($this->input('children_customer'), 'id');
                if ($submittedParentId && (int) $submittedParentId !== (int) $parentId) {
                    $validator->errors()->add('parent_customer', 'El representante enviado no coincide con el seleccionado.');
                }
                if ($submittedChildId && (int) $submittedChildId !== (int) $childId) {
                    $validator->errors()->add('children_customer', 'El estudiante enviado no coincide con el seleccionado.');
                }
            });
        }

        /**
         * @return bool
         */
        public function authorize()
        {
            return true;
        }

        /**
         * @return \string[][]
         */
        public function rules()
        {

            return [

                'suscription_plan_id' => [ 'required', ],
                'start_date' => [ 'required', ],
                'children_customer_id' => [ 'required', 'integer' ],
                'parent_customer_id' => [ 'required', 'integer' ],
                'parent_customer' => [ 'required', 'array' ],
                'parent_customer.id' => [ 'required', 'integer' ],
                'children_customer' => [ 'required', 'array' ],
                'children_customer.id' => [ 'required', 'integer' ],
                'section' => [ 'required', ],
                'grade' => [ 'required', ],

            ];
        }

        /**
         * @return array
         */
        public function messages()
        {
            return [
                'description.required' => 'El campo Descripción es obligatorio.',

                'suscription_plan_id.required' => 'El plan de suscripcion  es obligatorio.',
                'start_date.required' => 'La fecha de inicio es obligatoria.',
                'children_customer_id.required' => 'Se debe seleccionar un hijo',
                'parent_customer_id.required' => 'Se debe seleccionar un padre',
                'parent_customer.required' => 'El campo parent_customer es obligatorio.',
                'children_customer.required' => 'El campo children_customer es obligatorio.',
                'section.required' => 'Se requiere una sección.',
                'grade.required' => 'Se requiere un grado.',
            ];
        }
    }
