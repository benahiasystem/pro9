<?php

// Modules/ClaimsBook/Http/Resources/ClaimCollection.php

namespace Modules\ClaimsBook\Http\Resources;

use Illuminate\Http\Resources\Json\ResourceCollection;

class ClaimCollection extends ResourceCollection
{
    public function toArray($request): array
    {
        $readOnly = $request->attributes->get('sabPwaReadOnlyList');
        return $this->collection->transform(function ($row) use ($readOnly) {
            $data = $row->getCollectionData();
            return $readOnly ? array_intersect_key($data, array_flip([
                'id', 'code', 'claim_type', 'claim_type_label', 'date', 'date_formatted', 'created_at',
                'status_claim_id', 'status_claim', 'is_closed', 'days_to_resolve', 'remaining_business_days',
            ])) : $data;
        })->toArray();
    }
}
