<?php

namespace App\Http\Middleware;

use App\Http\Controllers\Tenant\Api\V1\DirectoryController;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class IntegrationWrite
{
    // Public input of the versioned endpoint, before resolving SAB's FormRequest.
    public const FIELDS = [
        'establishments'=>'description country_id department_id province_id district_id address email telephone code trade_address web_address',
        'series'=>'document_type_id number contingency dedicated series_device_group_id correlative',
        'users'=>'name email password password_confirmation modules levels',
        'price-labels'=>'label is_active',
        'warehouses'=>'description',
        'bank-accounts'=>'bank_id description number currency_type_id initial_balance show_in_documents',
        'expense-types'=>'description',
        'expense-reasons'=>'description',
        'expense-method-types'=>'description',
        'income-types'=>'description',
        'income-reasons'=>'description',
        'transports'=>'plate_number model brand tuc is_default is_active',
        'drivers'=>'identity_document_type_id number name license telephone is_default is_active',
        'dispatchers'=>'identity_document_type_id number name address number_mtc is_default is_active',
        'payment-method-types'=>'description number_days is_active hka_code available_for_change collection_kind currency_type_id iva_rate_type_id bank_id bank_account_id commission_percentage minimum_commission',
    ];

    public function handle(Request $request, Closure $next)
    {
        $resource = $request->route()->getAction('resource');
        $id = $request->route('id');
        $input = $request->all();
        $delete = $request->isMethod('DELETE');
        $allowed = $delete ? [] : explode(' ', self::FIELDS[$resource]);
        if ($resource === 'users' && $request->isMethod('PUT')) {
            $allowed = ['name'];
        }
        if ($resource === 'users' && $request->isMethod('POST')) {
            $allowed = $request->route('id') === null ? $allowed : ['active'];
        }
        if ($resource === 'payment-method-types' && $request->isMethod('POST')) {
            $allowed[] = 'id';
        }
        abort_if(array_diff(array_keys($input), $allowed), 422, 'Hay campos no admitidos.');
        foreach ($input as $value) {
            abort_if(is_object($value) || (is_array($value) && $resource !== 'users'), 422);
        }
        $branch = $request->user()->establishment_id;
        if ($resource === 'bank-accounts') {
            $request->attributes->set('sabBankBranch', $branch);
        }

        return DB::connection('tenant')->transaction(function () use ($request, $next, $resource, $id, $branch, $delete) {
            if ($resource === 'series') {
                \App\Models\Tenant\Company::query()->lockForUpdate()->firstOrFail();
            }
            if ($id !== null) {
                [$query] = DirectoryController::source($resource, $request);
                $row = $query->where('id', $id)->lockForUpdate()->first();
                abort_unless($row, 404);
                if ($delete && $resource === 'price-labels') {
                    $label = \App\Models\Tenant\PriceLabel::findOrFail($row->id);
                    abort_if($label->isOriginal() || $label->is_default
                        || \App\Models\Tenant\PersonType::where('price_label_id', $row->id)->exists(), 409);
                }
                if (!$delete) {
                    $request->merge(['id'=>$row->id]);
                }
                if ($resource === 'establishments') {
                    $request->attributes->set('integration.preserve_addresses', true);
                    $request->merge(['has_igv_31556'=>$row->has_igv_31556 ? 'true' : 'false']);
                }
            }
            if ($resource === 'users') {
                $this->seller($request, $row ?? null);
            }
            if (!$delete && in_array($resource, ['series','bank-accounts','warehouses'], true)) {
                $request->merge(['establishment_id'=>$branch]);
            }
            if ($resource === 'series') {
                // Fiscal series must always acquire the company lock first.
                \App\Services\SeriesAdministration::authorize((int)$branch);
            }
            if (!$delete && $resource === 'warehouses') {
                $request->validate(['description'=>'required|string|max:255']);
            }
            if (!$delete && in_array($resource, ['expense-types','expense-reasons','expense-method-types','income-types','income-reasons'], true)) {
                $request->validate(['description'=>'required|string|max:255']);
            }

            if (!$delete && $resource === 'payment-method-types') {
                $request->validate(['id'=>'required|alpha_num:ascii|max:10']);
                if ($request->filled('bank_account_id')) {
                    [$accounts] = DirectoryController::source('bank-accounts', $request);
                    abort_unless($accounts->where('status',1)->where('id', $request->input('bank_account_id'))->exists(),422);
                }
            }
            if (!$delete && $resource === 'series') {
                $request->validate(['series_device_group_id'=>'nullable|integer|min:1']);
            }
            $response = $next($request);
            if (!$response instanceof \Symfony\Component\HttpFoundation\JsonResponse) {
                throw new \LogicException('Se esperaba una respuesta JSON de SAB.');
            }
            $result = json_decode($response->getContent(), true, 128, JSON_THROW_ON_ERROR);
            if (!$response->isSuccessful() || ($result['success'] ?? true) === false) {
                $status = $response->isClientError() ? $response->getStatusCode() : 409;
                throw new HttpResponseException(response()->json([
                    'success'=>false, 'code'=>$status === 409 ? 'RESOURCE_IN_USE' : 'INVALID_REQUEST',
                    'message'=>'SAB rechazó la operación. Compruebe los datos y las referencias.',
                    'errors'=>$result['errors'] ?? [],
                ], $status));
            }
            return $response;
        });
    }
    private function seller(Request $request, ?object $row): void
    {
        if ($row) {
            abort_if($row->type !== 'seller' || $row->id == $request->user()->id || $row->id == 1, 403);
            if ($request->isMethod('POST')) {
                $request->validate(['active'=>'required|boolean']);
                abort_if($request->boolean('active') === (bool) $row->active, 409, 'El usuario ya tiene el estado solicitado.');
                // The web action takes the previous state, and enforces plan limits.
                $request->merge(['active'=>(bool)$row->active]);
                return;
            }
            // Keep roles, fiscal permissions, POS settings and default series server-side.
            $request->validate(['name'=>'required|string|max:255']);
            abort_if(array_diff(array_keys($request->all()), ['name','id']), 422);
            return;
        }
        $request->validate([
            'password'=>['required','string','min:12','max:72','confirmed'],
            'email'=>'required|email|max:255',
            'name'=>'required|string|max:255',
            'modules'=>'required|array|min:1',
            'modules.*'=>'integer|distinct',
            'levels'=>'present|array',
            'levels.*'=>'integer|distinct',
        ]);
        $actor = $request->user();
        $modules = $actor->modules()->pluck('modules.id')->all();
        $levels = $actor->levels()->pluck('module_levels.id')->all();
        abort_if(array_diff($request->input('modules'), $modules) || array_diff($request->input('levels'), $levels), 403);
        $request->merge([
            'type'=>'seller','establishment_id'=>$actor->establishment_id,
            'default_document_types'=>[], 'multiple_default_document_types'=>false,
            'recreate_documents'=>false,'permission_edit_cpe'=>false,'create_payment'=>false,
            'delete_payment'=>false,'edit_purchase'=>false,'annular_purchase'=>false,
            'delete_purchase'=>false,'permission_edit_item_prices'=>false,
        ]);
    }
}
