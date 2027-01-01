<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\JsonResponse;

final class TenantMutation
{
    private function ensure(bool $allowed, int $status, string $message = 'Acceso denegado.'): void
    {
        if (!$allowed) {
            throw new HttpResponseException(response()->json(['success'=>false,'message'=>$message], $status));
        }
    }

    private function reject(bool $condition, int $status, string $message = 'Solicitud inválida.'): void
    {
        $this->ensure(!$condition, $status, $message);
    }

    public function handle(Request $request, Closure $next)
    {
        try {
            return $this->reserve($request, $next);
        } catch (HttpResponseException $exception) {
            return $exception->getResponse();
        }
    }

    private function reserve(Request $request, Closure $next)
    {
        $this->ensure(($request->isJson() || $request->isMethod('DELETE')) && !$request->query->count(), 415);
        $this->reject(strlen($request->getContent()) > 4194304, 413);
        $uuid = $request->header('Idempotency-Key');
        validator(['key'=>$uuid], ['key'=>'required|uuid'])->validate();
        $user = $request->user();
        if ($request->isMethod('DELETE')) {
            $this->reject(strlen($request->getContent()) > 0 && $request->getContent() !== '{}', 422);
        } else {
            try {
                $body = json_decode($request->getContent(),false,128,JSON_THROW_ON_ERROR);
            } catch (\JsonException $error) {
                $this->reject(true, 422, 'Contenido JSON inválido.');
            }
            $this->ensure(is_object($body), 422);
        }
        if ($request->is('api/v1/items/*')) {
            $this->ensure((string) $request->input('id') === $request->route('id'), 422);
        }
        if ($request->is('api/v1/customers')) {
            $this->ensure($request->input('type') === 'customers' && !$request->has('id'), 422);
        }
        if ($request->is('api/v1/subscriptions/plans','api/v1/subscriptions/payments','api/v1/items')) {
            $this->reject($request->has('id'), 422, 'La creación requiere una referencia nueva.');
        }
        if ($request->is('api/v1/categories','api/v1/categories/*','api/v1/brands','api/v1/brands/*')) {
            $nameOnly = $request->isMethod('DELETE') ? [] : ['name'];
            $this->reject((bool) array_diff(array_keys($request->all()), $nameOnly), 422);
            if ($nameOnly) {
                $request->validate(['name'=>'required|string|max:255']);
                $this->ensure(trim($request->input('name')) !== '' && trim($request->input('name')) !== '0', 422);
            }
        }
        if ($request->is('api/v1/items','api/v1/items/*')) {
            $fields = 'id internal_id barcode model has_igv description sale_unit_price stock_min item_code';
            if ($request->isMethod('POST')) {
                $fields .= ' name unit_type_id currency_type_id purchase_unit_price stock category_id brand_id '.
                    'sale_affectation_igv_type_id purchase_affectation_igv_type_id has_isc apply_store';
                $request->validate([
                    'stock'=>['required',new \App\Rules\ExactDecimal('0')],
                    'purchase_unit_price'=>['required',new \App\Rules\ExactDecimal('0')],
                ]);
            }
            $this->reject((bool)array_diff(array_keys($request->all()),explode(' ',$fields)),422);
            foreach ($request->all() as $input) $this->reject(is_array($input),422);
            $request->validate([
                'stock_min'=>['required',new \App\Rules\ExactDecimal()],
                'sale_unit_price'=>['required',new \App\Rules\ExactDecimal('0',true)],
            ]);
            foreach (['sale_unit_price','purchase_unit_price','stock_min','stock'] as $field) {
                $this->reject(is_float($request->input($field)),422,'Envíe decimales como texto.');
            }
        }
        if ($request->is('api/v1/customers')) {
            $fields = 'type number name identity_document_type_id country_id department_id province_id district_id '.
                'address email telephone trade_name nationality_id external_identity_type is_third_party third_party_rif third_party_activity';
            $this->reject((bool)array_diff(array_keys($request->all()),explode(' ',$fields)),422);
            foreach ($request->all() as $input) $this->reject(is_array($input),422);
        }
        $operation = $request->method().' '.$request->path();
        if ($credential = $request->attributes->get('integration.key')) {
            $operation = $credential.' '.$operation;
        }
        $key = ['user_id'=>$user->id, 'request_id'=>strtolower($uuid)];
        $fingerprint = hash('sha256', $request->getContent());
        $db = DB::connection('tenant');
        // Keep a reservation across a lost HTTP response or a process crash after an external effect.
        $requests = $db->table('integration_requests');
        $inserted = $requests->insertOrIgnore($key + [
            'operation'=>$operation, 'fingerprint'=>$fingerprint,
            'establishment_id'=>$user->establishment_id, 'created_at'=>now(), 'updated_at'=>now(),
        ]);
        if (!$inserted) {
            $row = $requests->where($key)->first();
            $this->ensure($row && $row->operation === $operation && hash_equals($row->fingerprint, $fingerprint)
                && (string) $row->establishment_id === (string) $user->establishment_id, 409, 'La clave corresponde a otra solicitud.');
            $this->reject($row->response === null, 409, 'Resultado pendiente de conciliación.');
            return response(Crypt::decryptString($row->response), $row->status, [
                'Content-Type'=>'application/json', 'Idempotency-Replayed'=>'true',
            ]);
        }

        try {
            $response = $this->execute($request, $next, $db);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $response = response()->json(['success'=>false, 'errors'=>$exception->errors()], 422);
        }
        if ($response instanceof \Illuminate\Contracts\Support\Responsable) {
            $response = $response->toResponse($request);
        }
        if (is_array($response)) $response = response()->json($response);
        if ($response instanceof JsonResponse && $response->isSuccessful() && ($response->getData(true)['success'] ?? true) === false) {
            $response = response()->json(['success'=>false,'code'=>'REJECTED',
                'message'=>'SAB rechazó la operación. Revise el estado del recurso y sus dependencias.'],409);
        }
        if ($response instanceof JsonResponse && $response->getStatusCode() < 500) {
            $requests->where($key)->update([
                'response'=>Crypt::encryptString($response->getContent()),
                'status'=>$response->getStatusCode(), 'updated_at'=>now(),
            ]);
        }
        return $response;
    }

    private function execute(Request $request, Closure $next, $db)
    {
        if ($request->isMethod('PUT') && $request->is('api/v1/items/*')) {
            return $db->transaction(function () use ($request, $next) {
                [$items] = \App\Http\Controllers\Tenant\Api\V1\DirectoryController::source('products', $request);
                abort_unless($items->where('id', $request->route('id'))->lockForUpdate()->first(['id']), 404);
                return $next($request);
            });
        }
        if ($request->isMethod('PUT') && $request->is('api/v1/categories/*','api/v1/brands/*')) {
            return $db->transaction(function () use ($request, $next) {
                $category = $request->is('api/v1/categories/*');
                $class = $category ? \Modules\Item\Models\Category::class : \Modules\Item\Models\Brand::class;
                $row = $class::query()->lockForUpdate()->findOrFail($request->route('id'));
                $request->merge(['id'=>$row->id]);
                // The web controller resets the file when its form omits image_url.
                if ($category) $request->merge(['image_url'=>true]);
                return $next($request);
            });
        }

        return $next($request);
    }
}
