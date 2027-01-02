<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use App\Models\Tenant\Item;
use App\Models\Tenant\Series;
use App\Services\SeriesResolver;
use App\Support\Exact\Decimal;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Inventory\Http\Controllers\DevolutionController;
use Modules\Inventory\Http\Requests\DevolutionRequest;
use Modules\Inventory\Models\Inventory;
use Modules\Inventory\Models\InventoryTransfer;
use Modules\Inventory\Models\ItemWarehouse;
use Modules\Inventory\Models\Warehouse;
use Modules\Item\Models\ItemLot;
use Modules\Item\Models\ItemLotsGroup;

final class InventoryActionController extends Endpoint
{
    private const LINES = [
        'items'=>'required|array|min:1|max:100',
        'items.*'=>'required|array:item_id,quantity,serials,lots',
        'items.*.item_id'=>'required|integer|distinct|min:1',
        'items.*.quantity'=>['required','string'],
        'items.*.serials'=>'sometimes|array|max:1000',
        'items.*.serials.*'=>'integer|min:1|distinct',
        'items.*.lots'=>'sometimes|array|max:1000',
        'items.*.lots.*'=>'required|array:id,quantity',
        'items.*.lots.*.id'=>'required|integer|min:1|distinct',
        'items.*.lots.*.quantity'=>'required|string',
    ];

    public function transfer(Request $request): array
    {
        $data = $this->input($request,self::LINES + [
            'warehouse_id'=>'required|integer|min:1',
            'warehouse_destination_id'=>'required|integer|min:1|different:warehouse_id',
            'description'=>'required|string|max:255',
        ]);
        return $this->post($request, $data);
    }

    public function reverse(Request $request, int $id): array
    {
        $data = $this->input($request,['reason'=>'required|string|min:8|max:200']);
        return DB::connection('tenant')->transaction(function () use ($data,$request,$id) {
            $record = InventoryTransfer::where('establishment_id',$request->user()->establishment_id)
                ->lockForUpdate()->findOrFail($id);
            $history = DB::connection('tenant')->table('integration_transfer_reversals');
            abort_if($history->where('original_id',$id)->orWhere('compensation_id',$id)->exists(),409);
            abort_if($record->transfer_collect_id || $record->inventory_transfer_item()->whereNotNull('item_lots_group_id')->exists(),409);
            $serials = ItemLot::query()->whereIn('id',$record->inventory_transfer_item()->select('item_lot_id'))->get()->groupBy('item_id');
            $lines = $record->inventory()->lockForUpdate()->orderBy('item_id')->get();
            abort_unless($lines->count() === (int)$record->quantity && $lines->isNotEmpty(),409);
            $items = $lines->map(function ($line) use ($record,$serials) {
                abort_if((int)$line->warehouse_id !== (int)$record->warehouse_id ||
                    (int)$line->warehouse_destination_id !== (int)$record->warehouse_destination_id,409);
                return [
                    'item_id'=>$line->item_id, 'quantity'=>Decimal::represent($line->exactValue('quantity')),
                    'serials'=>$serials->get($line->item_id,collect())->pluck('id')->all(),
                ];
            })->all();
            abort_if(count(array_unique(array_column($items,'item_id'))) !== count($items),409);
            $result = $this->post($request, [
                'warehouse_id'=>$record->warehouse_destination_id,'warehouse_destination_id'=>$record->warehouse_id,
                'description'=>'Reversión '.$record->id.' - '.$data['reason'],'items'=>$items,
            ],true);
            $history->insert([
                'original_id'=>$id,'compensation_id'=>$result['data']['id'],'actor_id'=>$request->user()->id,
                'created_at'=>now(),'reason'=>$data['reason'],
            ]);
            return $result;
        });
    }

    private function post(Request $request, array $data, bool $reverse = false): array
    {
        $branch = $request->user()->establishment_id;
        return DB::connection('tenant')->transaction(function () use ($data,$branch,$request,$reverse) {
            $origin = (int)$data['warehouse_id'];
            $destination = (int)$data['warehouse_destination_id'];
            $warehouses = Warehouse::whereIn('id',[$origin,$destination])
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $home = $reverse ? $destination : $origin;
            $peer = $reverse ? $origin : $destination;
            abort_unless($warehouses->count() === 2 && (int)$warehouses[$home]->establishment_id === (int)$branch,403);
            if ((int)$warehouses[$peer]->establishment_id !== (int)$branch) {
                $scopes = $request->attributes->get('integration.scopes') ?? [];
                abort_unless(in_array('warehouse-'.$peer.':write',$scopes,true),403);
            }
            // The compensating entry uses the series of the warehouse returning the goods.
            $resolver = app(SeriesResolver::class);
            abort_if($reverse && (int)$warehouses[$origin]->establishment_id !== (int)$branch && $resolver->activeGroupId(),
                409, 'El grupo de series del equipo no corresponde a la sede que devuelve la mercancía.');
            $series = $resolver->applyContext(Series::where('establishment_id',$warehouses[$origin]->establishment_id)
                ->where('document_type_id','U4'))->firstOrFail();
            $transfer = InventoryTransfer::create([
                'description'=>$data['description'],'warehouse_id'=>$origin,'warehouse_destination_id'=>$destination,
                'quantity'=>count($data['items']), 'document_type_id'=>'U4','series'=>$series->number,'number'=>'#',
            ]);
            $lines = $this->reserve($data['items'],$origin);
            foreach ($lines as $line) {
                abort_if(!empty($line['lots']),409,'El traslado parcial entre almacenes exige trazabilidad de lotes por sede.');
                $movement = new Inventory();
                $movement->type = 2;
                $movement->description = 'Traslado';
                $movement->item_id = $line['item_id'];
                $movement->warehouse_id = $origin;
                $movement->warehouse_destination_id = $destination;
                $movement->quantity = $line['quantity'];
                $movement->inventories_transfer_id = $transfer->id;
                // The inventory observer posts both exact kardex entries in this same transaction.
                $movement->save();
                foreach ($line['serials'] as $lot) {
                    $lot->warehouse_id = $destination;
                    $lot->save();
                    $transfer->inventory_transfer_item()->create(['item_lot_id'=>$lot->id]);
                }
            }
            return ['success'=>true,'data'=>['id'=>$transfer->id,'series'=>$transfer->series,'number'=>$transfer->number]];
        });
    }

    public function devolution(DevolutionRequest $request): array
    {
        $data = $this->input($request,self::LINES + [
            'establishment_id'=>'required|integer','date_of_issue'=>'required|date_format:Y-m-d',
            'devolution_reason_id'=>'required|integer|exists:tenant.devolution_reasons,id',
            'observation'=>'required|string|max:255',
        ]);
        $branch = $request->user()->establishment_id;
        abort_if((int)$data['establishment_id'] !== (int)$branch,403);
        return DB::connection('tenant')->transaction(function () use ($data,$branch,$request) {
            $warehouses = Warehouse::where('establishment_id',$branch)->orderBy('id')->limit(2)->lockForUpdate()->get();
            abort_unless($warehouses->count() === 1,409,'La devolución requiere un almacén inequívoco.');
            $warehouse = $warehouses->first();
            $lines = $this->reserve($data['items'], $warehouse->id);
            $request->merge(['items'=>array_map(function ($line) {
                return [
                    'item_id'=>$line['item_id'],'quantity'=>$line['quantity'],
                    'item'=>$line['item']->only(['description','internal_id','unit_type_id']),
                    'lots'=>collect($line['serials'])->map(fn ($lot)=>['id'=>$lot->id,'series'=>$lot->series,'has_sale'=>true])->all(),
                    'lots_group'=>$line['lots'],
                ];
            },$lines)]);
            return app(DevolutionController::class)->store($request);
        });
    }

    private function reserve(array $items, int $warehouse): array
    {
        $lines = collect($items)->sortBy('item_id');
        $products = Item::withoutEagerLoads()->whereIsActive()->whereNotIsSet()->whereIn('id',$lines->pluck('item_id'))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        return $lines->map(function ($line) use ($products,$warehouse) {
            $item = $products->get($line['item_id']);
            abort_unless($item && $item->unit_type_id !== 'SERV',422);
            $quantity = Decimal::of(Decimal::input($line['quantity'],'quantity'));
            $balance = ItemWarehouse::withoutEagerLoads()->where('item_id',$item->id)->where('warehouse_id',$warehouse)
                ->lockForUpdate()->firstOrFail();
            abort_unless($quantity->isPositive() && $balance->exactValue('stock')->isGreaterThanOrEqualTo($quantity),409);
            $ids = $line['serials'] ?? [];
            $serials = ItemLot::where('item_id',$item->id)->where('warehouse_id',$warehouse)
                ->where('has_sale',false)->whereIn('id',$ids)->orderBy('id')->lockForUpdate()->get();
            abort_if(count($ids) !== $serials->count() || ($item->series_enabled
                ? !$quantity->isEqualTo(count($ids)) : count($ids) !== 0),422);
            $lots = [];
            $sum = Decimal::of('0');
            foreach ($line['lots'] ?? [] as $group) {
                $lot = ItemLotsGroup::where('item_id',$item->id)->lockForUpdate()->findOrFail($group['id']);
                $allocation = Decimal::of(Decimal::input($group['quantity'],'lots.quantity'));
                abort_unless($allocation->isPositive() && $lot->exactValue('quantity')->isGreaterThanOrEqualTo($allocation),409);
                $sum = $sum->plus($allocation);
                $lots[] = ['id'=>$lot->id,'compromise_quantity'=>Decimal::represent($allocation)];
            }
            abort_if($item->lots_enabled ? !$sum->isEqualTo($quantity) : count($lots) !== 0,422);
            return ['item'=>$item,'item_id'=>$item->id,'quantity'=>Decimal::represent($quantity),
                'serials'=>$serials,'lots'=>$lots];
        })->values()->all();
    }
}
