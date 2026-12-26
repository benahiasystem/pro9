<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\UserRequest;
use App\Http\Resources\Tenant\UserCollection;
use App\Http\Resources\Tenant\UserResource;
use App\Models\Tenant\Catalogs\DocumentType;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Module;
use App\Services\SellerPermissions;
use App\Models\Tenant\Series;
use App\Models\Tenant\User;
use App\Models\Tenant\Configuration;
use App\Models\Tenant\Zone;
use App\Models\Tenant\Catalogs\IdentityDocumentType;
use Modules\Finance\Helpers\UploadFileHelper;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Helpers\UserControlHelper;
use Illuminate\Support\Str;
use Exception;
use Modules\Accounting\Domain\{ApiProblem, CompanyContext, Permissions};
use Modules\Accounting\Services\{MembershipService, SecurityService, TenantAccountingAccess};


class UserController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            abort_unless($request->user()?->isAdmin(), 403);
            return $next($request);
        })->except('records');
    }

    public function index()
    {
        return view('tenant.users.index');
    }

    public function record($id)
    {
        $user = User::findOrFail($id);
        $record = new UserResource($user);
        $book = app(TenantAccountingAccess::class)->managedBook(auth('web')->user());
        if (!$book) {
            return $record;
        }

        $member = DB::connection('tenant')->table('accounting_memberships')
            ->where('company_id', $book->id)->where('user_id', $user->id)->first();

        return $record->additional(['benahiacontable' => [
            'active' => (bool) ($member->active ?? false),
            'roles' => $member ? app(Permissions::class)->roles($member) : ['viewer'],
            'version' => $member->version ?? null,
        ]]);
    }

    private function prepareModules(Module $module): Module
    {
        $levels = [];
        foreach ($module->levels as $level) {
            array_push($levels, [
                'id' => "{$module->id}-{$level->id}",
                'description' => $level->description,
                'module_id' => $level->module_id,
                'value' => $level->value,
                'is_parent' => false,
            ]);
        }
        unset($module->levels);
        $module->is_parent = true;
        $module->childrens = $levels;
        return $module;
    }

    private function permissionCatalog()
    {
        /** @var User $user */
        $user = User::find(1);
        $modulesTenant = $user->getCurrentModuleByTenant()
                              ->pluck('module_id')
                              ->all();

        $levelsTenant = $user->getCurrentModuleLevelByTenant()
                             ->pluck('module_level_id')
                             ->toArray();


        return Module::with(['levels' => function ($query) use ($levelsTenant) {
            $query->whereIn('id', $levelsTenant);
        }])
                         ->orderBy('order_menu')
                         ->whereIn('id', $modulesTenant)
                         ->where('value', '!=', 'production_app')
                         ->get()
                         ->each(function ($module) {
                             return $this->prepareModules($module);
                         });
    }

    public function tables()
    {
        $modules = $this->permissionCatalog();
        $seller_defaults = SellerPermissions::defaults($modules);
        $establishments = Establishment::orderBy('description')->get();
        $documents = DocumentType::OnlyAvaibleDocuments()->get();
        $series = Series::FilterEstablishment()->FilterDocumentType()->get();
        $types = [
            ['type' => 'admin', 'description' => 'Administrador'],
            ['type' => 'seller', 'description' => 'Vendedor'],
        ];

        $configuration = Configuration::select(['permission_to_edit_cpe', 'regex_password_user'])->first();
        $config_permission_to_edit_cpe = $configuration->permission_to_edit_cpe;
        $config_regex_password_user = $configuration->regex_password_user;
        $zones = Zone::all();

        $identity_document_types = IdentityDocumentType::filterDataForPersons()->get();

        $book = app(TenantAccountingAccess::class)->managedBook(auth('web')->user());
        $benahiacontable = $book ? ['book' => $book->name, 'roles' => array_keys(Permissions::all()), 'mfa_required' => SecurityService::mfaRequired()] : null;

        return compact('modules', 'seller_defaults', 'establishments', 'types', 'documents', 'series', 'config_permission_to_edit_cpe','zones', 'identity_document_types', 'config_regex_password_user', 'benahiacontable');
    }

    public function regenerateToken(User $user)
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $user->updateToken()->push();
        return ['success' => true, 'message' => 'Token cambiado', 'api_token' => $user->api_token];
    }

    public function store(UserRequest $request)
    {
        abort_unless(auth()->user()?->isAdmin(), 403);
        $id = $request->input('id');

        if ($request->input('type') === 'seller') {
            $selection = $request->validate([
                'modules' => ['required','array','min:1'],
                'modules.*' => ['integer','distinct'],
                'levels' => ['present','array'],
                'levels.*' => ['integer','distinct'],
            ]);
            SellerPermissions::validateSelection($this->permissionCatalog(), $selection['modules'], $selection['levels']);
        }

        if ($id) {
            $response = (new UserControlHelper)->exceedLimitUsersForUpdate();
        }
        else {
            $response = (new UserControlHelper)->exceedLimitUsers();
        }

        if($response['success']) return $this->generalResponse(false, $response['message']);

        if (!$id) { //VALIDAR EMAIL DISPONIBLE
            $verify = User::where('email', $request->input('email'))->first();
            if ($verify) {
                return [
                    'success' => false,
                    'message' => 'Email no disponible. Ingrese otro Email'
                ];
            }
        }

        $book = null;
        $accounting = null;
        if ($request->has('benahiacontable')) {
            $book = app(TenantAccountingAccess::class)->managedBook(auth('web')->user());
            abort_unless($book, 403);
            $accounting = $request->validate([
                'benahiacontable' => 'required|array',
                'benahiacontable.active' => 'required|boolean',
                'benahiacontable.roles' => 'required|array|min:1|max:5',
                'benahiacontable.roles.*' => 'string|distinct|in:' . implode(',', array_keys(Permissions::all())),
                'benahiacontable.reason' => 'required|string|min:10|max:1000',
                'benahiacontable.version' => 'nullable|integer|min:1',
                ...(SecurityService::mfaRequired() ? [
                    'benahiacontable.code' => ['required', 'string', 'regex:/\A(?:[0-9]{6}|[a-fA-F0-9]{16})\z/'],
                ] : []),
            ], [
                'benahiacontable.code.regex' => 'Introduce un código de 6 dígitos del autenticador o un código de recuperación de 16 caracteres.',
            ])['benahiacontable'];
        }

        try {
            DB::connection('tenant')->transaction(function () use ($request, $id, $book, $accounting) {
                if ($book) {
                    DB::connection('tenant')->table('accounting_companies')->where('id', $book->id)->lockForUpdate()->first();
                    $actor = auth('web')->user();
                    if (SecurityService::mfaRequired()) {
                        $security = app(SecurityService::class);
                        if (!$security->enabled($actor->id)) {
                            throw new ApiProblem('MFA_ENROLLMENT_REQUIRED', 'Configura el segundo factor en Mi cuenta de BenahiaContable.', 403);
                        }
                        $rateKey = 'accounting-membership-mfa:' . app(\App\Tenancy\Environment::class)->tenant()->uuid . ':' . $actor->id;
                        $limiter = app(\Illuminate\Cache\RateLimiter::class);
                        if ($limiter->tooManyAttempts($rateKey, 5)) {
                            throw new ApiProblem('MFA_RATE_LIMIT', 'Espera un minuto antes de volver a verificar.', 429);
                        }
                        $limiter->hit($rateKey);
                        $security->verify($request, strtolower($accounting['code']));
                        $limiter->clear($rateKey);
                    }
                }

                /** @var User $user */
                $user = User::firstOrNew(['id' => $id]);
                $user->name = $request->input('name');
                $user->email = $request->input('email');
                $user->establishment_id = $request->input('establishment_id');
                $user->type = $request->input('type');

                if($request->input('restaurant_pin')){
                    $user->restaurant_pin = $request->input('restaurant_pin');
                }

                // Zona por usuario
                // $user->zone_id = $request->input('zone_id');

                if (!$id) {
                    $user->api_token = Str::random(50);
                    $user->password = bcrypt($request->input('password'));
                } elseif ($request->has('password')) {
                    if (config('tenant.password_change')) {
                        $user->password = bcrypt($request->input('password'));
                    }
                }

                $user->setDocumentId($request->input('document_id'))
                    ->setSeriesId($request->input('series_id'));
                $user->establishment_id = $request->input('establishment_id');

                $user->recreate_documents = $request->input('recreate_documents');
                $user->permission_edit_cpe = $request->input('permission_edit_cpe');
                $user->create_payment = $request->input('create_payment');
                $user->delete_payment = $request->input('delete_payment');

                $user->edit_purchase = $request->input('edit_purchase');
                $user->annular_purchase = $request->input('annular_purchase');
                $user->delete_purchase = $request->input('delete_purchase');
                $user->permission_edit_item_prices = $request->permission_edit_item_prices;
                if (auth()->user()->isAdmin() && $request->has('permission_set_temporary_sales_rate')) {
                    $user->permission_set_temporary_sales_rate = $request->boolean('permission_set_temporary_sales_rate');
                }

                if($user->isDirty('password')) $user->last_password_update = date('Y-m-d H:i:s');

                $this->setAdditionalData($user, $request);

                $user->save();

                $this->savePhoto($user, $request);
                $this->saveDefaultDocumentTypes($user, $request);

                if ($user->id != 1) {
                    $user->setModuleAndLevelModule($request->modules,$request->levels);
                }

                if ($book) {
                    app(CompanyContext::class)->run($book, fn () => app(MembershipService::class)->save(
                        $actor,
                        [...$accounting, 'user_id' => $user->id],
                        isset($accounting['version']) ? (string) $accounting['version'] : null,
                    ));
                }
            }, 3);
        } catch (ApiProblem $problem) {
            return response()->json(['code' => $problem->errorCode, 'message' => $problem->getMessage()], $problem->status);
        }

        return [
            'success' => true,
            'message' => ($id) ? 'Usuario actualizado' : 'Usuario registrado'
        ];
    }


    /**
     *
     * Asignar datos
     *
     * @param  User $user
     * @param  UserRequest $request
     * @return void
     */
    private function setAdditionalData(User &$user, $request)
    {
        $user->edit_purchase = $request->input('edit_purchase');

        $user->identity_document_type_id = $request->identity_document_type_id;
        $user->number = $request->number;
        $user->address = $request->address;
        $user->names = $request->names;
        $user->last_names = $request->last_names;
        $user->personal_email = $request->personal_email;
        $user->corporate_email = $request->corporate_email;
        $user->personal_cell_phone = $request->personal_cell_phone;
        $user->bot_enabled = (bool) $request->bot_enabled;
        $user->corporate_cell_phone = $request->corporate_cell_phone;
        $user->date_of_birth = $request->date_of_birth;
        $user->contract_date = $request->contract_date;
        $user->position = $request->position;
        $user->photo_filename = $request->photo_filename;

        $user->multiple_default_document_types = $request->multiple_default_document_types;
    }


    /**
     *
     * Guardar imágen
     *
     * @param  User $user
     * @param  UserRequest $request
     * @return void
     */
    public function savePhoto(&$user, $request)
    {
        // ########## INICIO MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
        return tenant_storage_transaction(function () use ($user, $request) {
        $temp_path = $request->photo_temp_path;

        if($temp_path)
        {
            $old_filename = $request->photo_filename;
            $user->photo_filename = UploadFileHelper:: uploadImageFromTempFile('users', $old_filename, $temp_path, $user->id, true);
            $user->save();
        }

        });
        // ######### FIN MIGRACIÓN ALMACENAMIENTO S3 CLOUD-ONPREMISE
    }


    /**
     *
     * Guardar documentos por defecto
     *
     * @param  User $user
     * @param  UserRequest $request
     * @return void
     */
    public function saveDefaultDocumentTypes(User $user, UserRequest $request)
    {
        $user->default_document_types()->delete();

        foreach ($request->default_document_types as $row)
        {
            $user->default_document_types()->create($row);
        }
    }


    public function records()
    {
        if (!auth()->user()?->isAdmin()) {
            return ['data'=>User::withoutEagerLoads()->get(['id','name'])->map->only(['id','name'])];
        }
        $records = User::all();

        return new UserCollection($records);
    }

    public function destroy($id)
    {
        $user = User::findOrFail($id);
        $user->delete();

        return [
            'success' => true,
            'message' => 'Usuario eliminado con éxito'
        ];
    }


    /**
     *
     * @param  Request $request
     * @return array
     */
    public function changeActive(Request $request)
    {
        try
        {
            $request->validate([
                'id' => 'required',
                'active' => 'required',
            ]);

            $user = User::findOrFail($request->id);
            $user->active = !$request->active;
            $active_message = null;

            if($user->active)
            {
                $response = (new UserControlHelper)->checkLimitUsers();
                if($response['success']) return $this->generalResponse(false, $response['message']);
                $active_message = 'habilitado';
                $user->name = trim(str_replace(User::TEXT_INACTIVE_USER , '' , $user->name));
            }
            else
            {
                $active_message = 'inhabilitado';
                $user->name = "{$user->name} " . User::TEXT_INACTIVE_USER;
            }

            $user->save();

            return $this->generalResponse(true, "Usuario {$active_message} con éxito.");

        }
        catch(Exception $e)
        {
            return $this->generalResponse(false, $e->getMessage());
        }
    }

    public function toggleBot(Request $request, $userId)
    {
        $request->validate(['bot_enabled' => 'required|boolean']);
        $user = User::findOrFail($userId);

        if ($user->locked) {
            return [
                'success' => false,
                'message' => 'Usuario suspendido: no se puede habilitar el bot.',
                'bot_enabled' => (bool) $user->bot_enabled,
            ];
        }
        if (empty($user->personal_cell_phone) && (bool) $request->bot_enabled) {
            return [
                'success' => false,
                'message' => 'Falta N° celular personal para habilitar el bot.',
                'bot_enabled' => (bool) $user->bot_enabled,
            ];
        }

        $user->bot_enabled = (bool) $request->bot_enabled;
        $user->save();

        return [
            'success' => true,
            'message' => $user->bot_enabled ? 'Bot habilitado para ' . $user->name : 'Bot deshabilitado para ' . $user->name,
            'bot_enabled' => (bool) $user->bot_enabled,
        ];
    }
}
