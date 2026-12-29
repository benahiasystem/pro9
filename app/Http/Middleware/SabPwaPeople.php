<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Person;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SabPwaPeople
{
    public static function handle(Request $request, array $pages, Closure $next)
    {
        $write = $request->isMethod('POST');
        $id = $write ? $request->input('id') : $request->route('person');
        if ($write) {
            abort_if($request->query->count() || $request->allFiles() || !$request->isJson(), 422);
            abort_unless($id === null || (is_int($id) && $id > 0), 422);
        } else {
            abort_unless(is_string($id) && preg_match('/^[1-9][0-9]{0,17}$/D', $id), 404);
        }

        return DB::connection('tenant')->transaction(function () use ($request, $pages, $next, $write, $id) {
            $types = [];
            foreach (['customers', 'suppliers'] as $type) {
                if (in_array('persons/'.$type, $pages, true)) {
                    $types[] = $type;
                }
            }
            abort_unless($types, 403);
            $person = null;
            if ($id !== null) {
                $query = Person::withoutEagerLoads()->whereIn('type', $types);
                if ($write) {
                    $query->lockForUpdate();
                }
                $person = $query->findOrFail($id);
                abort_if($person->type === 'customers' && $request->user()->applyCustomerFilterBySeller()
                    && (int) $person->seller_id !== $request->user()->id, 404);
            }
            if (!$write) {
                return $next($request);
            }
            $type = $request->input('type');
            abort_unless(in_array($type, $types, true) && (!$person || $person->type === $type), 403);
            $request->validate([
                'name' => 'required|string',
                'number' => 'required|string',
                'identity_document_type_id' => 'required|string',
                'addresses' => 'present|array',
                'addresses.*' => 'array',
                'addresses.*.id' => 'nullable|integer|min:1',
                'addresses.*.address' => 'nullable|string|max:255',
                'optional_email' => 'nullable|array',
                'optional_email.*.email' => 'nullable|email',
                'password' => 'prohibited',
                'fiscal_profile' => 'prohibited',
                'seller_id' => ['nullable', 'integer', Rule::exists('tenant.users', 'id')->whereIn('type', ['seller','admin'])],
            ]);
            // An employee edit must never replace a storefront login or its credentials.
            abort_if($person?->password && $request->input('email') !== $person->email, 403);
            $fields = ['id','type','identity_document_type_id','external_identity_type','number','name',
                'trade_name','internal_code','country_id','nationality_id','location_id','address','addresses',
                'email','telephone','contact','comment','website','barcode','observation','optional_email',
                'zone_id','condition','state','establishment_code','internal_id'];
            if ($request->user()->type === 'admin') {
                array_push($fields, 'seller_id','person_type_id','credit_days','has_discount','discount_type',
                    'discount_amount','is_third_party','third_party_rif','third_party_activity','is_agent_retention');
            } else {
                $seller = $person ? $person->seller_id : ($type === 'customers' ? $request->user()->id : null);
                abort_if($request->filled('seller_id') && (int) $request->input('seller_id') !== (int) $seller, 403);
                $request->merge(['seller_id' => $seller]);
                $fields[] = 'seller_id';
            }
            $request->replace($request->only($fields));
            $response = $next($request);
            // Laravel can render an exception into an HTTP response inside the pipeline.
            // Roll back both person and addresses even in that case.
            abort_if($response->isRedirection(), 403);
            if (!$response->isSuccessful()) {
                throw new HttpResponseException($response);
            }
            return $response;
        });
    }

    // Check the addresses after PersonRequest has removed empty placeholder rows.
    public static function checkAddresses(Person $person, array $addresses): void
    {
        $owned = $person->exists ? $person->addresses()->lockForUpdate()->pluck('id')->all() : [];
        $submitted = [];
        foreach ($addresses as $address) {
            if (isset($address['id'])) {
                abort_unless(in_array($address['id'], $owned, true), 422);
                $submitted[] = $address['id'];
            }
        }
        sort($owned);
        sort($submitted);
        abort_unless($owned === $submitted, 409, 'Revise las direcciones antes de guardar.');
    }
}
