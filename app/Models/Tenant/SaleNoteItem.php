<?php

// ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########

namespace App\Models\Tenant;

use App\Models\Tenant\Catalogs\AffectationIgvType;
use App\Models\Tenant\Catalogs\PriceType;
use App\Traits\AttributePerItems;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Models\Warehouse;

class SaleNoteItem extends ModelTenant
{
    use AttributePerItems;
    // ########## INICIO CAMBIO CATÁLOGOS DE NOMBRES
    // ISC se conserva como relación histórica, pero no se precarga en tenants sin su catálogo.
    protected $with = ['affectation_igv_type', 'price_type'];
    // ######### FIN CAMBIO CATÁLOGOS DE NOMBRES
    public $timestamps = false;

    protected $fillable = [
        'sale_note_id',
        'item_id',
        'item',
        'quantity',
        'unit_value',

        'affectation_igv_type_id',
        'total_base_igv',
        'percentage_igv',
        'total_igv',

        'total_base_other_taxes',
        'percentage_other_taxes',
        'total_other_taxes',
        'total_taxes',

        'price_type_id',
        'unit_price',

        'total_value',
        'total_charge',
        'total_discount',
        'total',

        'attributes',
        'charges',
        'discounts',
        'inventory_kardex_id',
        'warehouse_id',
        'additional_information',
        'name_product_pdf',

    ];

    public function getItemAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setItemAttribute($value)
    {
        $this->attributes['item'] = (is_null($value))?null:json_encode($value);
    }

    public function getAttributesAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setAttributesAttribute($value)
    {
        $this->attributes['attributes'] = (is_null($value))?null:json_encode($value);
    }

    public function getChargesAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setChargesAttribute($value)
    {
        $this->attributes['charges'] = (is_null($value))?null:json_encode($value);
    }

    public function getDiscountsAttribute($value)
    {
        return (is_null($value))?null:(object) json_decode($value);
    }

    public function setDiscountsAttribute($value)
    {
        $this->attributes['discounts'] = (is_null($value))?null:json_encode($value);
    }

    public function affectation_igv_type()
    {
        return $this->belongsTo(AffectationIgvType::class, 'affectation_igv_type_id');
    }

    public function price_type()
    {
        return $this->belongsTo(PriceType::class, 'price_type_id');
    }

    public function sale_note()
    {
        return $this->belongsTo(SaleNote::class, 'sale_note_id');
    }

    public function relation_item()
    {
        return $this->belongsTo(Item::class, 'item_id');
    }

    /**
     * @param $query
     * @param $params
     *
     * @return Builder
     */
    public function scopeWhereDefaultDocumentType($query, $params)
    {

        // ######## INICIO CALCULOS EXACTOS SAB ########
        $db_raw = DB::raw("sale_note_items.id as id, sale_notes.series as series, sale_notes.number as number,
            sale_note_items.item as item, sale_note_items.quantity as quantity, sale_note_items.item_id as item_id,
            sale_notes.date_of_issue as date_of_issue, sale_note_items.unit_price as unit_price,
            sale_note_items.total as total, sale_note_items.calculation_snapshot as calculation_snapshot,
            sale_notes.currency_type_id as currency_type_id, sale_notes.exchange_rate_sale as exchange_rate_sale,
            '80' as document_type_id, 'sale_note' as source_type,
            sale_note_items.sale_note_id as source_id, sale_note_items.affectation_igv_type_id,
            sale_note_items.total_value, sale_note_items.total_base_igv, sale_note_items.total_igv,
            sale_note_items.total_other_taxes, sale_note_items.total_discount, sale_note_items.total_charge,
            sale_note_items.discounts, NULL as note_credit_type_id");
        // ######## FIN CALCULOS EXACTOS SAB ########

        if (isset($params['series'])) {
            $series = $params['series'] === \App\Services\Fiscal\FiscalIdentity::EMPTY_SERIES_FILTER ? '' : $params['series'];
            $query->where('sale_notes.series', $series);
        }
        if (isset($params['establishment_id'])) {
            $query->where('sale_notes.establishment_id', $params['establishment_id']);
        }
        $query->whereHas('sale_note', function ($q) use ($params) {
            $q->whereBetween('date_of_issue', [$params['date_start'], $params['date_end']])
                ->whereStateTypeAccepted()
                ->whereTypeUser();
            if (!empty($params['person_id'])) {
                $q->where('customer_id', $params['person_id']);
            }
            if (!empty($params['user_id'])) {
                $column = ($params['user_type'] ?? null) === 'CREADOR' ? 'user_id' : 'seller_id';
                $q->whereIn($column, $params['user_id']);
            }
        })
            ->where(fn ($notes) => $notes->where('sale_notes.changed', false)
                ->orWhereNotNull('sale_notes.document_id'))
            ->join('sale_notes', 'sale_note_items.sale_note_id', '=', 'sale_notes.id')
            ->select($db_raw)
            ->latest('id');

        return $query;
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * @return Item|Item[]|\Illuminate\Database\Eloquent\Collection|\Illuminate\Database\Eloquent\Model|mixed|null
     */
    public function getModelItem(){ return Item::find($this->item_id);}


    /**
     * Validar si es venta en dolares
     *
     * @return bool
     */
    public function isCurrencyTypeUsd()
    {
        return $this->sale_note->currency_type_id === 'USD';
    }

    /**
     *
     * Obtener total y realizar conversión a bolívares de acuerdo al tipo de cambio
     *
     * @return float
     */
    public function getConvertTotalToPen()
    {
        return $this->generalConvertValueToPen($this->total, $this->sale_note->exchange_rate_sale);
    }

    /**
     *
     * Obtener valor unitario y realizar conversión a bolívares de acuerdo al tipo de cambio
     *
     * @return float
     */
    public function getConvertUnitValueToPen()
    {
        return $this->generalConvertValueToPen($this->unit_value, $this->sale_note->exchange_rate_sale);
    }

    /**
     *
     * Obtener precio unitario y realizar conversión a bolívares de acuerdo al tipo de cambio
     *
     * @return float
     */
    public function getConvertUnitPriceToPen()
    {
        return $this->generalConvertValueToPen($this->unit_price, $this->sale_note->exchange_rate_sale);
    }

    /**
     *
     * Obtener total valor y realizar conversión a bolívares de acuerdo al tipo de cambio
     *
     * @return float
     */
    public function getConvertTotalValueToPen()
    {
        return $this->generalConvertValueToPen($this->total_value, $this->sale_note->exchange_rate_sale);
    }

    /**
     *
     // ########## INICIO CAMBIO IGV A IVA
     * Obtener Total IVA y realizar conversión a bolívares de acuerdo al tipo de cambio
     // ######### FIN CAMBIO IGV A IVA
     *
     * @return float
     */
    public function getConvertTotalIgvToPen()
    {
        return $this->generalConvertValueToPen($this->total_igv, $this->sale_note->exchange_rate_sale);
    }


    /**
     *
     * Filtro para no incluir relaciones en consulta
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeWhereFilterWithOutRelations($query)
    {
        return $query->withOut(['affectation_igv_type', 'price_type']);
    }


    /**
     *
     * Filtro para reporte de ventas grifo
     *
     * @param \Illuminate\Database\Eloquent\Builder $query
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public function scopeFilterSaleGarageGLL($query, $d_start, $d_end)
    {
        return $query->whereHas('relation_item', function($query){
                        return $query->where('unit_type_id' , 'GLL');
                    })
                    ->whereFilterWithOutRelations()
                    ->whereHas('sale_note', function($query) use($d_start, $d_end){
                        return $query->whereStateTypeAccepted()->filterRangeDateOfIssue($d_start, $d_end);
                    });
    }


}

// ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
