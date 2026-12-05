<?php

namespace Modules\Accounting\Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class DocumentInput
{
    public static function fromArray(array $input): array
    {
        $validated = Validator::make($input, [...self::rules(), ...self::captureChoiceRules()])->validate();
        foreach ($validated['capture_choices'] ?? [] as $choice) {
            $ids = array_map('strtolower', array_column($choice['alternatives'], 'id'));
            if (in_array(strtolower($choice['selected']['id']), $ids, true) || count(array_unique($ids)) !== count($ids)) {
                throw ValidationException::withMessages(['capture_choices' => 'Las alternativas de cada elección deben tener identidades distintas.']);
            }
        }
        return $validated;
    }

    private static function captureChoiceRules(): array
    {
        return [
            'capture_choices' => 'sometimes|array|min:1|max:100',
            'capture_choices.*' => 'required|array:selected,alternatives,reason,chosenAt',
            'capture_choices.*.selected' => 'required|array:id,revision',
            'capture_choices.*.selected.id' => 'required|uuid',
            'capture_choices.*.selected.revision' => 'required|integer|min:1|max:2147483647',
            'capture_choices.*.alternatives' => 'required|array|min:1|max:100',
            'capture_choices.*.alternatives.*' => 'required|array:id,revision',
            'capture_choices.*.alternatives.*.id' => 'required|uuid',
            'capture_choices.*.alternatives.*.revision' => 'required|integer|min:1|max:2147483647',
            'capture_choices.*.reason' => 'required|string|min:10|max:500',
            'capture_choices.*.chosenAt' => 'required|date_format:Y-m-d\TH:i:s.v\Z',
        ];
    }

    public static function rules(): array
    {
        return ['kind' => 'required|in:sale_invoice,purchase_invoice,sale_credit_note,sale_debit_note,purchase_credit_note,purchase_debit_note', 'number' => 'nullable|string|max:100', 'fiscal_control' => 'nullable|string|max:100', 'issue_date' => 'required|date_format:Y-m-d', 'fiscal_date' => 'required|date_format:Y-m-d', 'received_on' => 'nullable|date_format:Y-m-d', 'due_date' => 'nullable|date_format:Y-m-d', 'third_party_id' => 'nullable|uuid', 'related_document_id' => 'nullable|uuid', 'currency' => 'required|in:VES,USD,EUR', 'exchange_rate' => 'required|string|max:40', 'exchange_source' => 'nullable|string|max:255', 'exchange_date' => 'required|date_format:Y-m-d', 'rate_evidence_reference' => 'nullable|string|max:1000', 'rate_reason' => 'nullable|string|max:2000', 'tax_explanation' => 'nullable|string|max:2000', 'amounts' => 'required|array', 'amounts.base' => 'required|string|max:40', 'amounts.vat' => 'required|string|max:40', 'amounts.other_taxes' => 'sometimes|required|string|max:40', 'amounts.total' => 'required|string|max:40', ...self::taxFields()];
    }

    public static function taxFields(): array
    {
        return ['tax_context' => 'sometimes|array:currency,payment_currency,scope', 'tax_context.currency' => 'sometimes|in:VES,USD,EUR', 'tax_context.payment_currency' => 'sometimes|in:VES,USD,EUR', 'tax_context.scope' => 'sometimes|string|max:100', 'tax_components' => 'sometimes|array|max:25', 'tax_components.*.tax' => 'required|in:IVA,IGTF,OTHER', 'tax_components.*.rule_id' => 'nullable|uuid', 'tax_components.*.base' => 'required|string|max:40', 'tax_components.*.amount' => 'required|string|max:40', 'tax_components.*.manual_reason' => 'nullable|string|max:2000'];
    }
}
