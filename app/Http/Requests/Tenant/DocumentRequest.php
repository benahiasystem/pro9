<?php

namespace App\Http\Requests\Tenant;

use App\Database\IntegerTransport;
use App\Models\Tenant\Item;
use App\Models\Tenant\Series;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Illuminate\Validation\Rule;
// ######## INICIO CALCULOS EXACTOS SAB ########
use App\Support\Exact\Decimal;
// ######## FIN CALCULOS EXACTOS SAB ########

/**
 * Class DocumentRequest
 *
 * @package App\Http\Requests\Tenant
 * @mixin FormRequest
 */
class DocumentRequest extends FormRequest
{
    protected function prepareForValidation()
    {
        $value = $this->input('series');
        if ($value === null || is_string($value)) {
            $this->merge(['series' => \App\Services\SeriesNumbering::normalizeCode($value)]);
        }
    }

    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        $id = $this->input('id');
        return [
            'note_creation_key' => 'required_if:document_type_id,07,08|nullable|uuid',
            'control_number' => 'prohibited',
            'issuer' => 'prohibited',
            'third_party_id' => 'nullable|integer|min:1',
            'third_party' => 'prohibited',
            'fiscal_data' => 'nullable|array',
            'fiscal_data.special_tax_regime_id' => 'nullable|integer|between:1,7',
            'fiscal_data.catalog_snapshot' => 'prohibited',
            'fiscal_data.special_tax_regime_description' => 'prohibited',
            'fiscal_data.regimenEspTributacion' => 'prohibited',
            'fiscal_data.third_party' => 'prohibited',
            'fiscal_data.third_party_person_id' => 'prohibited',
            // ########## INICIO CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
            'document_type_id' => [
                'required',
                'not_in:03',
            ],
            // ######### FIN CAMBIO SOLO FACTURAS Y NOTAS DE VENTA
            'customer_id' => [
                'required',
            ],
            'establishment_id' => [
                'required',
            ],
            'series' => [
                'nullable', 'string', 'max:20', 'regex:/\A[A-Za-z0-9-]*\z/',
            ],
            'is_contingency' => ['sometimes', 'boolean'],
            'date_of_issue' => [
                'required',
            ],
            'note.note_credit_type_id' => [
                'required_if:document_type_id, "07"',
            ],
            'note.note_debit_type_id' => [
                'required_if:document_type_id, "08"',
            ],
            'note.note_description' => [
                'required_if:document_type_id,"07", "08"',
            ],
            'exchange_rate_sale' => [
                'required',
                'numeric',
                'min:0.01'
            ],
            // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
            'payments.*.payment_method_type_id' => [
                // Reused receipts retain the original method even if it was
                // deactivated. New receipts are checked by MethodCurrency.
                'required', Rule::exists('tenant.payment_method_types', 'id'),
            ],
            'payments.*.quoted_tax_amount' => ['sometimes', 'numeric', 'min:0'],
            // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
        ];
    }

    /**
     * Validación de lotes: productos con lots_enabled deben traer IdLoteSelected
     * con cantidades que sumen exactamente la cantidad del ítem.
     */
    public function withValidator(Validator $validator)
    {
        $validator->after(function (Validator $validator) {
            if (!$this->exists('is_contingency')) {
                return;
            }

            $seriesMatchesMode = Series::query()
                ->where('establishment_id', (int) $this->input('establishment_id'))
                ->where('document_type_id', (string) $this->input('document_type_id'))
                ->where('number', \App\Services\SeriesNumbering::normalizeCode($this->input('series')))
                ->where('contingency', $this->boolean('is_contingency'))
                ->exists();

            if (!$seriesMatchesMode) {
                $validator->errors()->add(
                    'series',
                    $this->boolean('is_contingency')
                        ? 'Configure una serie de contingencia para esta sucursal y tipo de comprobante.'
                        : 'La serie seleccionada no corresponde a una emisión ordinaria.'
                );
            }
        });

        $validator->after(function (Validator $validator) {
            $this->validatePenaltyDebitNote($validator);
        });

        $validator->after(function (Validator $validator) {
            if (in_array($this->input('document_type_id'),['07','08'],true) && $this->filled('note_creation_key')) return; // Original lots are resolved under locks by FiscalNote.
            $items = $this->input('items', []);

            if (!is_array($items) || empty($items)) {
                return;
            }

            foreach ($items as $index => $row) {
                if (!is_array($row)) {
                    continue;
                }

                $itemId = $row['item_id'] ?? data_get($row, 'item.id');
                $itemKey = IntegerTransport::positiveKey($itemId);
                if ($itemId !== null && $itemKey === null) {
                    $validator->errors()->add("items.{$index}.item_id", 'Seleccione un producto válido.');
                    continue;
                }

                if (!$this->itemRequiresLotSelection($row, $itemKey)) {
                    continue;
                }

                $description = $this->resolveItemDescription($row, $index);
                // ######## INICIO CALCULOS EXACTOS SAB ########
                $quantity = Decimal::of(Decimal::input($row['quantity'] ?? '0', "items.{$index}.quantity"));
                $idLoteSelected = $row['IdLoteSelected']
                    ?? data_get($row, 'item.IdLoteSelected')
                    ?? null;

                if ($this->isEmptyLotSelection($idLoteSelected)) {
                    $validator->errors()->add(
                        "items.{$index}.IdLoteSelected",
                        "Debe seleccionar lote para el producto \"{$description}\"."
                    );
                    continue;
                }

                // Formato legacy: un solo id de lote cubre toda la cantidad del ítem
                if (!is_array($idLoteSelected)) {
                    continue;
                }

                $sumCompromise = Decimal::of(0);
                foreach ($idLoteSelected as $lotRow) {
                    $lotId = $this->lotField($lotRow, 'id');
                    $compromise = Decimal::of(Decimal::input($this->lotField($lotRow, 'compromise_quantity', '0'), "items.{$index}.IdLoteSelected"));

                    if ($lotId === null || $lotId === '') {
                        $validator->errors()->add(
                            "items.{$index}.IdLoteSelected",
                            "Lote inválido o sin identificador para el producto \"{$description}\"."
                        );
                        continue 2;
                    }

                    if (!$compromise->isPositive()) {
                        $validator->errors()->add(
                            "items.{$index}.IdLoteSelected",
                            "El lote #{$lotId} del producto \"{$description}\" debe tener cantidad comprometida mayor a 0."
                        );
                        continue 2;
                    }

                    $sumCompromise = $sumCompromise->plus($compromise)->simplified();
                }

                // ######## FIN CALCULOS EXACTOS SAB ########

                if (!$sumCompromise->isEqualTo($quantity)) {
                    $validator->errors()->add(
                        "items.{$index}.IdLoteSelected",
                        "Las cantidades de lote del producto \"{$description}\" ({$sumCompromise}) deben coincidir con la cantidad vendida ({$quantity})."
                    );
                }
            }
        });
    }

    /**
     * Las notas de débito por penalidad (motivo 13) son operaciones inafectas
     * al IGV, por lo que se rechazan si llegan con IGV.
     */
    private function validatePenaltyDebitNote(Validator $validator): void
    {
        if ($this->input('document_type_id') !== '08') {
            return;
        }

        // el formulario envía note_credit_or_debit_type_id, otros orígenes envían el nodo note
        $noteDebitTypeId = $this->input('note.note_debit_type_id')
            ?? $this->input('note_credit_or_debit_type_id');

        if ((string) $noteDebitTypeId !== '13') {
            return;
        }

        $hasIgv = Decimal::of(Decimal::input($this->input('total_igv') ?? 0, 'total_igv'))->isGreaterThan(0);

        if (!$hasIgv) {
            foreach ($this->input('items', []) as $row) {
                if (is_array($row) && Decimal::of(Decimal::input($row['total_igv'] ?? 0, 'items.total_igv'))->isGreaterThan(0)) {
                    $hasIgv = true;
                    break;
                }
            }
        }

        if ($hasIgv) {
            $validator->errors()->add(
                'note.note_debit_type_id',
                // ########## INICIO CAMBIO IGV A IVA
                'Las penalidades son operaciones inafectas del IVA'
                // ######### FIN CAMBIO IGV A IVA
            );
        }
    }

    /**
     * Determina si el ítem exige selección de lote (payload o modelo Item).
     */
    private function itemRequiresLotSelection(array $row, ?int $itemId): bool
    {
        $fromPayload = filter_var(
            data_get($row, 'item.lots_enabled', data_get($row, 'lots_enabled', false)),
            FILTER_VALIDATE_BOOLEAN
        );

        if ($fromPayload) {
            return true;
        }

        if ($itemId === null) {
            return false;
        }

        return (bool) Item::query()->where('id', $itemId)->value('lots_enabled');
    }

    private function resolveItemDescription(array $row, $index): string
    {
        $description = data_get($row, 'item.description')
            ?? data_get($row, 'description')
            ?? null;

        if ($description) {
            return (string) $description;
        }

        return 'ítem #' . ((int) $index + 1);
    }

    /**
     * @param mixed $idLoteSelected
     */
    private function isEmptyLotSelection($idLoteSelected): bool
    {
        if ($idLoteSelected === null || $idLoteSelected === '' || $idLoteSelected === false) {
            return true;
        }

        if (is_array($idLoteSelected) && count($idLoteSelected) === 0) {
            return true;
        }

        return false;
    }

    /**
     * Lee un campo de lote ya sea array asociativo o objeto.
     *
     * @param mixed $lotRow
     * @param mixed $default
     * @return mixed
     */
    private function lotField($lotRow, string $key, $default = null)
    {
        if (is_array($lotRow)) {
            return $lotRow[$key] ?? $default;
        }

        if (is_object($lotRow)) {
            return $lotRow->{$key} ?? $default;
        }

        return $default;
    }
}
