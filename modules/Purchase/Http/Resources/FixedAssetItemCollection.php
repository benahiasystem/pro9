<?php

namespace Modules\Purchase\Http\Resources;

use Illuminate\Http\Resources\Json\ResourceCollection;

class FixedAssetItemCollection extends ResourceCollection
{
    /**
     * Transform the resource collection into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return mixed
     */
    public function toArray($request)
    {
        $showPrice = $request->user()->isAdmin() || $request->user()->searchLevel('purchases_fixed_assets_purchases');

        return $this->collection->transform(function($row, $key) use ($showPrice) {
 

            return [
                'id' => $row->id,
                'unit_type_id' => $row->unit_type_id,
                'description' => $row->description,
                'name' => $row->name,
                'internal_id' => $row->internal_id,
                'currency_type_id' => $row->currency_type_id,
                'currency_type_symbol' => $row->currency_type->symbol,
                ...($showPrice ? ['purchase_unit_price' => "{$row->currency_type->symbol} {$row->purchase_unit_price}"] : []),
                'created_at' => ($row->created_at) ? $row->created_at->format('Y-m-d H:i:s') : '',
                'updated_at' => ($row->created_at) ? $row->updated_at->format('Y-m-d H:i:s') : '',
                
            ];
        });
    }
}