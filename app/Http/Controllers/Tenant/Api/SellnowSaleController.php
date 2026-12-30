<?php

namespace App\Http\Controllers\Tenant\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Cash;
use App\Services\Sellnow\{SaleBlocked, SaleOperations};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\Access\AuthorizationException;
use App\Models\Tenant\SellnowSale;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class SellnowSaleController extends Controller
{
    private function syncInstalled(): bool
    {
        return Schema::connection('tenant')->hasTable('sellnow_devices');
    }

    public function context(Request $request)
    {
        $user = auth()->user();
        $device = $request->header('X-Benahia-Device');
        $sync = [];
        if ($device && $this->syncInstalled()) {
            validator(['device'=>$device], ['device'=>'required|uuid'])->validate();
            $db = DB::connection('tenant');
            $key = ['device_id'=>strtolower($device), 'user_id'=>$user->id];
            $db->table('sellnow_devices')->insertOrIgnore($key + [
                'establishment_id'=>$user->establishment_id, 'last_seen_at'=>now(),
            ]);
            $active = $db->table('sellnow_devices')->where($key)->whereNull('revoked_at')
                ->where('establishment_id', $user->establishment_id)->update(['last_seen_at'=>now()]);
            if (!$active) throw new AuthorizationException();
            $sync = [
                'offline_hours'=>(int) ($db->table('configurations')->value('sellnow_offline_hours') ?? 24),
                'protocol_version'=>1,
            ];
        }
        $cash = Cash::where('user_id', $user->id)->where('state', true)->first();
        $available = Cash::where('state', true)
            ->when($user->type !== 'admin', fn ($query) => $query->where('user_id', $user->id))
            ->with('user')->orderBy('id')->get()->map(fn ($row) => [
                'id'=>$row->id,'state'=>true,
                'description'=>trim(($row->reference_number ?? '').' '.(string)$row->date_opening.' ('.($row->user->name ?? '').')'),
            ])->values()->all();

        return ['success'=>true,'data'=>$sync + [
            'tenant'=>str_ends_with($request->getHost(), '.localhost') ? $request->getHttpHost() : $request->getHost(),'user_id'=>$user->id,'establishment_id'=>$user->establishment_id,
            'capabilities'=>['catalog_delta'=>(int) (bool) $sync, 'sale_batches'=>(int) (bool) $sync, 'offline_sales'=>Schema::connection('tenant')->hasTable('sellnow_sales') ? 1 : 0],
            'available_cash'=>$available,
            'permissions'=>['can_edit_prices'=>(bool)$user->permission_edit_item_prices,'user_type'=>$user->type],
            'cash'=>$cash ? ['id'=>$cash->id,'state'=>(bool)$cash->state,'description'=>$cash->reference_number,
                'date_opening'=>(string)$cash->date_opening,'time_opening'=>(string)$cash->time_opening] : null,
        ]];
    }

    public function store(Request $request, SaleOperations $operations)
    {
        $envelope = $request->validate([
            'client_sale_id'=>'required|uuid','device_id'=>'required|uuid','recorded_at'=>'required|date',
            'cash_id'=>'required|integer|min:1','kind'=>'required|in:document,sale_note','payload'=>'required|array',
        ]);
        if ($request->hasHeader('X-Benahia-Device')) {
            if (strcasecmp($request->header('X-Benahia-Device'), $envelope['device_id']) !== 0) {
                throw new AuthorizationException();
            }
        }
        if ($request->attributes->get('sellnow.check_device') ?? $this->syncInstalled()) {
            $device = DB::connection('tenant')->table('sellnow_devices')
                ->where('user_id', auth()->id())->where('device_id', strtolower($envelope['device_id']))
                ->first(['revoked_at','establishment_id']);
            if (!$device && $request->hasHeader('X-Benahia-Device')) throw new AuthorizationException();
            if ($device && ($device->revoked_at || (int) $device->establishment_id !== (int) auth()->user()->establishment_id)) throw new AuthorizationException();
        }
        $narrow = $this->ticketWidthPreference($request);
        try {
            $sale = $operations->submit($envelope, $request->header('X-Benahia-Defer-Pdf') === '1', $narrow ?? false);
        } catch (ConflictHttpException $exception) {
            return response()->json(['success'=>false,'message'=>$exception->getMessage(),'code'=>'SALE_CONFLICT'],409);
        }
        $operations->schedulePdf($sale);
        $success = $sale->status === 'confirmed';
        $response = response()->json(['success'=>$success,'data'=>$operations->view($sale, false, $narrow),
            'message'=>$success ? 'Venta sincronizada.' : $sale->error['message'],
            'code'=>$sale->error['code'] ?? null], $success ? 200 : 422);
        // Let HTTP clients finish reading even when the development server
        // keeps the socket open during application termination.
        if (!empty($sale->effects['pdf']['deferred'])) {
            $response->headers->set('Content-Length', (string) strlen($response->getContent()));
        }
        return $response;
    }

    public function batch(Request $request, SaleOperations $operations)
    {
        if (strlen($request->getContent()) > 4194304) {
            return response()->json(['success'=>false,'message'=>'El lote supera 4 MiB.'],413);
        }
        $input = $request->validate([
            'sales'=>'required|array|min:1|max:20',
            'sales.*'=>'required|array:client_sale_id,device_id,recorded_at,cash_id,kind,payload',
            'sales.*.client_sale_id'=>'required|uuid|distinct:ignore_case',
            'sales.*.device_id'=>'required|uuid',
        ]);
        if (!array_is_list($input['sales'])) throw ValidationException::withMessages(['sales'=>'Se requiere una lista de ventas.']);
        $devices = array_map('strtolower',array_column($input['sales'],'device_id'));
        if (count(array_unique($devices)) !== 1) {
            throw ValidationException::withMessages(['sales'=>'Cada lote pertenece a un solo dispositivo.']);
        }
        $results = [];
        $checkDevice = $this->syncInstalled();
        if ($checkDevice) {
            if (!$request->hasHeader('X-Benahia-Device')) throw new AuthorizationException();
        }
        foreach ($input['sales'] as $envelope) {
            // Isolate validation and preserve the individual sale's transaction and UUID.
            $single = $request->duplicate([], $envelope);
            $single->attributes->set('sellnow.check_device', $checkDevice);
            $single->setJson(new \Symfony\Component\HttpFoundation\InputBag($envelope));
            try {
                $result = $this->store($single, $operations)->getData(true);
            } catch (AuthorizationException $error) {
                $results[] = ['success'=>false, 'code'=>'DEVICE_REVOKED', 'message'=>$error->getMessage()];
                break;
            } catch (ValidationException $error) {
                $result = ['success'=>false, 'code'=>'VALIDATION', 'errors'=>$error->errors()];
            }
            $results[] = $result;
            if (empty($result['data']) || in_array($result['data']['status'], ['pending','processing'], true)) {
                break;
            }
        }
        return ['success'=>true, 'data'=>$results];
    }

    public function dashboard()
    {
        if (auth()->user()->type !== 'admin') {
            throw new AuthorizationException();
        }
        $devices = DB::connection('tenant')->table('sellnow_devices')
            ->orderByDesc('last_seen_at')->orderBy('device_id')->orderBy('user_id')->paginate(50);
        $incidents = SellnowSale::where('status', '<>', 'confirmed')
            ->orderBy('id')->paginate(50, ['client_sale_id','user_id','device_id','cash_id','status','recorded_at'], 'incidents');
        return response()->json(['success'=>true, 'data'=>[
            'devices'=>$devices, 'incidents'=>$incidents,
            'offline_hours'=>(int) DB::connection('tenant')->table('configurations')->value('sellnow_offline_hours'),
        ]],200,['Cache-Control'=>'private, no-store']);
    }

    public function policy(Request $request)
    {
        if (auth()->user()->type !== 'admin') {
            throw new AuthorizationException();
        }
        $data = $request->validate(['offline_hours'=>'required|integer|min:1|max:8760']);
        DB::connection('tenant')->table('configurations')->update(['sellnow_offline_hours'=>$data['offline_hours']]);
        return ['success'=>true,'data'=>['offline_hours'=>(int) $data['offline_hours']]];
    }

    public function revoke(string $device, int $user)
    {
        if (auth()->user()->type !== 'admin') {
            throw new AuthorizationException();
        }
        $devices = DB::connection('tenant')->table('sellnow_devices')->where(['user_id'=>$user,'device_id'=>strtolower($device)]);
        if (!$devices->exists()) {
            return response()->json(['success'=>false,'message'=>'Equipo inexistente.'],404);
        }
        $devices->whereNull('revoked_at')->update(['revoked_at'=>now(),'revoked_by'=>auth()->id()]);
        return ['success'=>true];
    }

    public function show(string $uuid, SaleOperations $operations, Request $request)
    {
        $sale = $operations->owned($uuid);
        $operations->schedulePdf($sale);
        $includeTicket = $request->isMethod('GET') && $request->header('X-Benahia-Include-Ticket') === '1';
        $narrow = $this->ticketWidthPreference($request);
        $body = ['success'=>true,'data'=>$operations->view($sale, $includeTicket, $narrow)];
        if (isset($body['data']['ticket_pdf_base64'])) {
            return response()->json($body, 200, ['Cache-Control'=>'private, no-store']);
        }
        return $body;
    }

    private function ticketWidthPreference(Request $request): ?bool
    {
        $width = $request->header('X-Benahia-Ticket-Width');
        return $width === null ? null : $width === '58';
    }

    public function cash(string $uuid, Request $request, SaleOperations $operations)
    {
        $input = $request->validate(['cash_id'=>'required|integer|min:1']);
        try {
            return ['success'=>true,'data'=>$operations->view($operations->reassign($uuid, $input['cash_id']))];
        } catch (SaleBlocked $exception) {
            return response()->json(['success'=>false,'message'=>$exception->getMessage(),'code'=>$exception->reason],422);
        } catch (ConflictHttpException $exception) {
            return response()->json(['success'=>false,'message'=>$exception->getMessage(),'code'=>'SALE_CONFLICT'],409);
        }
    }
}
