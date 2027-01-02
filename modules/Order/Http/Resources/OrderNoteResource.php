<?php

namespace Modules\Order\Http\Resources;

use Modules\Order\Models\OrderNote;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderNoteResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return array
     */
    public function toArray($request)
    {
        /** @var OrderNote $orderNote */
        $orderNote = $this->resource;
        $order_note = $orderNote->toArray();
        $user = $orderNote->user;
        $order_note['user'] = $user ? $user->only(['id', 'name', 'type']) : null;

        return [
            'id' => $orderNote->id,
            'external_id' => $orderNote->external_id,
            'identifier' => $orderNote->identifier,
            'date_of_issue' => $orderNote->date_of_issue->format('Y-m-d'),
            'order_note' => $order_note
        ];
    }
}
