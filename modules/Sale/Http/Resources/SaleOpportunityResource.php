<?php

namespace Modules\Sale\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;

class SaleOpportunityResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        $sale_opportunity = $this->resource;
        if (\App\Http\Middleware\SabPwaWeb::requested($request)) {
            $sale_opportunity = $this->resource->only(['id', 'customer_id', 'total', 'currency_type_id']);
            if (\App\Http\Middleware\SabPwaQuotations::editableOpportunity($request)->whereKey($this->id)->exists()) {
                $sale_opportunity += $this->resource->only(['external_id', 'prefix', 'establishment_id',
                    'time_of_issue', 'exchange_rate_sale', 'observation', 'detail', 'total_exportation',
                    'total_free', 'total_taxed', 'total_unaffected', 'total_exonerated', 'total_igv', 'total_taxes', 'total_value']);
                $sale_opportunity['date_of_issue'] = $this->date_of_issue->format('Y-m-d');
                $sale_opportunity['files'] = [];
                $sale_opportunity['items'] = $this->items->map(function ($line) {
                    $item = $line->only(array_diff($line->getFillable(), ['sale_opportunity_id']));
                    foreach (['discounts', 'charges', 'attributes'] as $field) {
                        $item[$field] = array_values((array) $line->{$field});
                    }
                    $item['affectation_igv_type'] = ['description' => $line->affectation_igv_type?->description];
                    return $item;
                });
            }
        }

        return [
            'id' => $this->id,
            'external_id' => $this->external_id,  
            'number_full' => $this->number_full,
            'date_of_issue' => $this->date_of_issue->format('Y-m-d'), 
            'sale_opportunity' => $sale_opportunity
        ];
    }
}
