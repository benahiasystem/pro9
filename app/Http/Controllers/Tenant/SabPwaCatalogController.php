<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Middleware\SabPwaAccess;
use App\Http\Requests\Tenant\BankRequest;
use App\Http\Requests\Tenant\PersonTypeRequest;
use App\Models\Tenant\Bank;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\PersonType;
use App\Models\Tenant\PriceLabel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\DocumentaryProcedure\Http\Controllers\DocumentaryActionController;
use Modules\DocumentaryProcedure\Http\Controllers\DocumentaryDocumentController;
use Modules\DocumentaryProcedure\Models\DocumentaryAction;
use Modules\DocumentaryProcedure\Models\DocumentaryDocument;
use Modules\DocumentaryProcedure\Http\Controllers\DocumentaryRequirementsController;
use Modules\DocumentaryProcedure\Http\Controllers\DocumentaryStatusController;
use Modules\DocumentaryProcedure\Models\DocumentaryFilesRequirement;
use Modules\DocumentaryProcedure\Models\DocumentaryGuidesNumberStatus;
use Modules\Expense\Http\Controllers\ExpenseMethodTypeController;
use Modules\Expense\Http\Controllers\ExpenseReasonController;
use Modules\Expense\Http\Controllers\ExpenseTypeController;
use Modules\Expense\Models\ExpenseMethodType;
use Modules\Expense\Models\ExpenseReason;
use Modules\Expense\Models\ExpenseType;
use Modules\Finance\Http\Controllers\IncomeReasonController;
use Modules\Finance\Http\Controllers\IncomeTypeController;
use Modules\Finance\Models\IncomeReason;
use Modules\Finance\Models\IncomeType;
use Modules\Hotel\Http\Controllers\HotelCategoryController;
use Modules\Hotel\Http\Controllers\HotelFloorController;
use Modules\Hotel\Http\Controllers\HotelRateController;
use Modules\Hotel\Http\Requests\HotelCategoryRequest;
use Modules\Hotel\Http\Requests\HotelFloorRequest;
use Modules\Hotel\Http\Requests\HotelRateRequest;
use Modules\Hotel\Models\HotelCategory;
use Modules\Hotel\Models\HotelFloor;
use Modules\Hotel\Models\HotelRate;
use Modules\Item\Http\Controllers\BrandController;
use Modules\Item\Http\Controllers\CategoryController;
use Modules\Item\Http\Controllers\WebPlatformController;
use Modules\Item\Http\Requests\BrandRequest;
use Modules\Item\Http\Requests\CategoryRequest;
use Modules\Item\Http\Requests\WebPlatformRequest;
use Modules\Item\Models\Brand;
use Modules\Item\Models\Category;
use Modules\Item\Models\WebPlatform;

use Modules\Suscription\Http\Controllers\GradeController;
use Modules\Suscription\Http\Controllers\SectionController;
use Modules\Suscription\Http\Requests\GradeRequest;
use Modules\Suscription\Http\Requests\SectionRequest;
use Modules\Suscription\Models\Tenant\SuscriptionGrade;
use Modules\Suscription\Models\Tenant\SuscriptionSection;

final class SabPwaCatalogController extends Controller
{
    // Bound by the route, never resolved from user-provided class names or columns.
    private const DELIVERY = ['conductores', 'vehiculos', 'transportistas'];

    public const CATALOGS = [
        'transportistas' => [\Modules\Dispatch\Models\Dispatcher::class, \Modules\Dispatch\Http\Controllers\DispatcherController::class,
            \Modules\Dispatch\Http\Requests\DispatcherRequest::class, 'name'],
        'conductores' => [\Modules\Dispatch\Models\Driver::class, \Modules\Dispatch\Http\Controllers\DriverController::class,
            \Modules\Dispatch\Http\Requests\DriverRequest::class, 'name'],
        'vehiculos' => [\Modules\Dispatch\Models\Transport::class, \Modules\Dispatch\Http\Controllers\TransportController::class,
            \Modules\Dispatch\Http\Requests\TransportRequest::class, 'plate_number'],
        'marcas' => [Brand::class, BrandController::class, BrandRequest::class, 'name'],
        'categorias' => [Category::class, CategoryController::class, CategoryRequest::class, 'name'],
        'tipos-cliente' => [PersonType::class, PersonTypeController::class, PersonTypeRequest::class, 'description'],
        'hotel-pisos' => [HotelFloor::class, HotelFloorController::class, HotelFloorRequest::class, 'description'],
        'hotel-tarifas' => [HotelRate::class, HotelRateController::class, HotelRateRequest::class, 'description'],
        'hotel-categorias' => [HotelCategory::class, HotelCategoryController::class, HotelCategoryRequest::class, 'description'],
        'tramites-acciones' => [DocumentaryAction::class, DocumentaryActionController::class, Request::class, 'name'],
        'tramites-documentos' => [DocumentaryDocument::class, DocumentaryDocumentController::class, Request::class, 'name'],
        'tramites-estados' => [DocumentaryGuidesNumberStatus::class, DocumentaryStatusController::class, Request::class, 'name'],
        'tramites-requisitos' => [DocumentaryFilesRequirement::class, DocumentaryRequirementsController::class, Request::class, 'name'],
        'grados' => [SuscriptionGrade::class, GradeController::class, GradeRequest::class, 'name'],
        'secciones' => [SuscriptionSection::class, SectionController::class, SectionRequest::class, 'name'],
        'bancos' => [Bank::class, BankController::class, BankRequest::class, 'description'],
        'plataformas' => [WebPlatform::class, WebPlatformController::class, WebPlatformRequest::class, 'name'],
        'gastos-tipos' => [ExpenseType::class, ExpenseTypeController::class, Request::class, 'description'],
        'gastos-motivos' => [ExpenseReason::class, ExpenseReasonController::class, Request::class, 'description'],
        'gastos-metodos' => [ExpenseMethodType::class, ExpenseMethodTypeController::class, Request::class, 'description'],
        'ingresos-tipos' => [IncomeType::class, IncomeTypeController::class, Request::class, 'description'],
        'ingresos-motivos' => [IncomeReason::class, IncomeReasonController::class, Request::class, 'description'],
    ];

    private function canDelete(Request $request, string $catalog): bool
    {
        return $request->user()->isAdmin()
            || (!in_array($catalog, ['tipos-cliente', ...self::DELIVERY], true) && SabPwaAccess::PERMISSIONS[$catalog] !== 'configuration');
    }

    private function query(Request $request, string $catalog)
    {
        $query = self::CATALOGS[$catalog][0]::query()->withoutEagerLoads();
        if (str_starts_with($catalog, 'hotel-') && $request->user()->type !== 'admin') {
            abort_unless($request->user()->establishment_id, 403);
            $query->where('establishment_id', $request->user()->establishment_id);
        }
        return $query;
    }

    public function records(Request $request, string $catalog)
    {
        $input = $request->validate(['q' => ['nullable', 'string', 'max:80'], 'page' => ['integer', 'min:1', 'max:10000']]);
        $field = self::CATALOGS[$catalog][3];
        $query = $this->query($request, $catalog);
        $columns = ['id', $field];
        if ($catalog === 'tramites-estados') {
            $columns[] = 'color';
        } elseif (in_array($catalog, ['tramites-acciones', 'tramites-documentos'], true)) {
            array_push($columns, 'description', 'active');
        } elseif ($catalog === 'tramites-requisitos') {
            $columns[] = 'file';
        }
        $options = ['canDelete' => $this->canDelete($request, $catalog)];
        if (str_starts_with($catalog, 'hotel-')) {
            $columns = array_merge($columns, ['active', 'establishment_id']);
            $branches = Establishment::withoutEagerLoads()->orderBy('description');
            if ($request->user()->type !== 'admin') {
                $branches->whereKey($request->user()->establishment_id);
            }
            $options['branches'] = $branches->get(['id', 'description']);
            $options['branch'] = $request->user()->establishment_id;
            if ($request->filled('branch')) {
                $query->where('establishment_id', $request->validate(['branch' => 'integer'])['branch']);
            }
        } elseif ($catalog === 'tipos-cliente') {
            $columns = array_merge($columns, ['price_label_id', 'enabled_description_person_type', 'description_person_type']);
            $options['prices'] = PriceLabel::active()->ordered()->get(['id', 'label']);
        }
        if ($catalog === 'conductores') {
            $columns = array_merge($columns, ['number', 'license', 'telephone', 'identity_document_type_id', 'is_active', 'is_default']);
            $options['documents'] = \App\Models\Tenant\Catalogs\IdentityDocumentType::whereActive()->get(['id', 'description']);
        } elseif ($catalog === 'transportistas') {
            $columns = array_merge($columns, ['number', 'address', 'number_mtc', 'is_active', 'is_default']);
        } elseif ($catalog === 'vehiculos') {
            $columns = array_merge($columns, ['brand', 'model', 'tuc', 'is_active', 'is_default']);
        }
        if (($input['q'] ?? '') !== '') {
            if ($catalog === 'vehiculos') {
                $input['q'] = func_str_to_upper_utf8(str_replace('-', '', $input['q']));
            }
            $query->where($field, 'like', '%'.addcslashes($input['q'], '\\%_').'%');
        }
        $page = $query->orderBy($field)->orderBy('id')->simplePaginate(20, $columns, 'page', $input['page'] ?? 1);

        return response()->json([
            'rows' => $page->getCollection()->map(fn ($record) => $record->only($columns)),
            'options' => $options, 'more' => $page->hasMorePages(),
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }

    public function filterRequirements(Request $request)
    {
        $request->validate(['params.name' => 'nullable|string|max:100']);
        $query = $this->query($request, 'tramites-requisitos');
        if ($request->filled('params.name')) {
            $query->where('name', 'like', '%'.$request->input('params.name').'%');
        }
        return response()->json(['data' => $query->orderBy('id')->get(['id', 'name', 'file'])]);
    }

    public function editRequirement(Request $request)
    {
        $request->validate(['id' => 'required|integer|min:1']);
        return $this->save($request, 'tramites-requisitos');
    }

    public function createCatalogRecord(Request $request, string $catalog)
    {
        abort_if($request->input('id') !== null, 422);
        if ($catalog === 'tramites-requisitos') {
            $request->mergeIfMissing(['file' => false]);
        }
        return $this->save($request, $catalog);
    }

    public function updateCatalogRecord(Request $request, string $id, string $catalog)
    {
        abort_unless($request->input('id') === (int) $id && (int) $id > 0, 422);
        $response = $this->save($request, $catalog);
        // The web form appends response.data.data after any successful HTTP response.
        abort_unless($response->getData(true)['success'] ?? false, 409, 'El registro está en uso.');
        return $response;
    }

    public function save(Request $request, string $catalog)
    {
        return DB::connection('tenant')->transaction(fn () => $this->persist($request, $catalog));
    }

    private function persist(Request $request, string $catalog)
    {
        [, $controller, $form, $field] = self::CATALOGS[$catalog];
        $hotel = str_starts_with($catalog, 'hotel-');
        $rules = ['id' => 'nullable|integer|min:1', $field => $hotel ? 'required|string|max:50' : 'required|string|max:100'];
        if ($catalog === 'hotel-pisos') {
            $rules['description'] = 'required|string|max:25';
        }
        if ($hotel) {
            $rules += ['active' => 'required|boolean', 'establishment_id' => 'required|integer|min:1'];
        } elseif ($catalog === 'tipos-cliente') {
            if (!$request->filled('id')) {
                // The original dialog omits the switch until the first change.
                $request->mergeIfMissing(['enabled_description_person_type' => false]);
            }
            $rules += ['price_label_id' => 'nullable|integer|min:1', 'enabled_description_person_type' => 'required|boolean',
                'description_person_type' => 'nullable|string|max:255'];
        }
        if ($catalog === 'tramites-estados') {
            $rules['name'] = 'required|string|max:50';
            $rules['color'] = ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'];
        } elseif ($catalog === 'tramites-requisitos') {
            $rules['file'] = 'required|boolean';
        } elseif (in_array($catalog, ['tramites-acciones', 'tramites-documentos'], true)) {
            $rules['name'] = 'required|string|max:50';
            $rules += ['active' => 'required|boolean', 'description' => 'nullable|string|max:250'];
        }
        if (in_array($catalog, self::DELIVERY, true)) {
            $rules += ['is_active' => 'required|boolean', 'is_default' => 'required|boolean'];
            if ($catalog === 'conductores') {
                $rules += ['number' => 'required|string|max:255', 'license' => 'required|string|max:255',
                    'telephone' => 'required|string|max:255', 'identity_document_type_id' => ['required', 'string',
                        Rule::exists('tenant.cat_identity_document_types', 'id')->where('active', true)]];
            } elseif ($catalog === 'transportistas') {
                $rules += ['number' => 'required|string|max:20', 'address' => 'required|string|max:255',
                    'number_mtc' => 'nullable|string|max:12'];
            } else {
                $rules['plate_number'] = 'required|string|max:50';
                $rules += ['brand' => 'required|string|max:255', 'model' => 'required|string|max:255', 'tuc' => 'nullable|string|max:255'];
            }
        }
        $input = $request->validate($rules);
        if ($catalog === 'vehiculos') {
            // Match TransportObserver before running the uniqueness check.
            $input['plate_number'] = func_str_to_upper_utf8(str_replace('-', '', $input['plate_number']));
            abort_if(trim($input['plate_number']) === '', 422);
        }
        if ($catalog === 'transportistas') {
            $input['identity_document_type_id'] = '6';
            $input['number'] = \App\Support\Venezuela\IdentityDocument::normalizeNumber('6', $input['number']);
        }
        $id = $input['id'] ?? null;
        if (in_array($catalog, self::DELIVERY, true)) {
            // These tables have no unique constraint. Serialize changes to the
            // default record and business key for this tenant's PWA requests.
            $connection = DB::connection('tenant');
            $connection->select('select pg_advisory_xact_lock(hashtext(?))', ['sab-pwa-'.$catalog]);
            $key = $catalog === 'vehiculos' ? 'plate_number' : 'number';
            $conflict = $this->query($request, $catalog)->whereRaw("upper($key) = upper(?)", [$input[$key]]);
            if ($id) $conflict->where('id', '<>', $id);
            abort_if($conflict->exists(), 422);
        }
        $existing = $id ? $this->query($request, $catalog)->lockForUpdate()->find($id) : null;
        abort_if($id && !$existing, 404);
        if ($hotel && $request->user()->type !== 'admin') {
            abort_unless((int) $input['establishment_id'] === (int) $request->user()->establishment_id, 403);
        }
        if ($hotel && $existing && (int) $existing->establishment_id !== (int) $input['establishment_id']
            && $this->referenced($catalog, $id)) {
            return $this->inUse();
        }
        if ($catalog === 'tipos-cliente' && isset($input['price_label_id'])) {
            abort_unless(PriceLabel::active()->whereKey($input['price_label_id'])->exists(), 422);
        }
        if (str_starts_with($catalog, 'tramites-')) {
            $model = self::CATALOGS[$catalog][0];
            $record = $existing ?? new $model();
            if ($catalog === 'tramites-estados') {
                // The legacy StatusRequest checks office names, not status names.
                $request->validate(['name' => [Rule::unique('tenant.documentary_guides_number_status', 'name')->ignore($record->getKey())]]);
            }
            if (in_array($catalog, ['tramites-acciones', 'tramites-documentos'], true)) {
                DB::connection('tenant')->select('select pg_advisory_xact_lock(hashtext(?))', ['sab-pwa-'.$catalog]);
                $request->validate(['name' => [Rule::unique('tenant.'.$record->getTable(), 'name')->ignore($record->getKey())]]);
            }
            unset($input['id']);
            $record->fill($input)->saveOrFail();
            return response()->json(['success' => true, 'message' => 'Registro guardado.',
                'data' => $record->getCollectionData()]);
        }
        // Preserve existing artwork. Never accept a client-provided filesystem path.
        if ($catalog === 'categorias') {
            abort_if($request->filled('temp_path'), 422);
        }
        if ($catalog === 'categorias' && $existing?->image) {
            $input['image'] = $existing->image;
        }
        abort_if($request->query->count() || $request->allFiles(), 422);
        $request->replace($input);
        $validated = app($form);
        $handler = app($controller);
        $result = $hotel && $id ? $handler->update($validated, $id) : $handler->store($validated);
        if ($hotel) {
            $data = $result->getData(true);
            abort_unless(($data['success'] ?? false) && isset($data['data']['id']), 422);
            return response()->json(['success' => true, 'data' => array_intersect_key($data['data'],
                array_flip(['id', 'description', 'active', 'establishment_id', 'establishment_name']))]);
        }
        return $this->result($result, 'Registro guardado.');
    }

    public function destroy(Request $request, string $id, string $catalog)
    {
        abort_unless($this->canDelete($request, $catalog), 403);
        return DB::connection('tenant')->transaction(function () use ($request, $id, $catalog) {
            abort_unless($this->query($request, $catalog)->lockForUpdate()->find($id), 404);
            if ($this->referenced($catalog, $id)) {
                $response = $this->inUse();
            } else {
                $handler = app(self::CATALOGS[$catalog][1]);
                $response = $this->result($handler->destroy($id), 'Registro eliminado.');
            }
            // The original hotel lists remove the row on every 2xx response.
            if ((str_starts_with($catalog, 'hotel-') || str_starts_with($catalog, 'tramites-')) && !$response->getData(true)['success']) {
                $response->setStatusCode(409);
            }
            return $response;
        });
    }

    // Some legacy FK definitions cascade from a catalog into business records.
    private function referenced(string $catalog, int $id): bool
    {
        $links = match ($catalog) {
            'transportistas' => ['dispatches' => 'dispatcher_id', 'order_forms' => 'dispatcher_id'],
            'vehiculos' => ['dispatches' => 'transport_id'],
            'conductores' => ['dispatches' => 'driver_id', 'order_forms' => 'driver_id'],
            'tramites-acciones' => ['documentary_file_offices' => 'documentary_action_id'],
            'tramites-documentos' => ['documentary_files' => 'documentary_document_id'],
            'tramites-estados' => ['documentary_guides_number' => 'documentary_guides_number_status_id',
                'documentary_files' => 'documentary_guides_number_status_id'],
            'tramites-requisitos' => ['documentary_processes_rel_req' => 'doc_files_requirements_id'],
            'hotel-pisos' => ['hotel_rooms' => 'hotel_floor_id'],
            'hotel-categorias' => ['hotel_rooms' => 'hotel_category_id'],
            'hotel-tarifas' => ['hotel_room_rates' => 'hotel_rate_id', 'hotel_rents' => 'hotel_rate_id'],
            'categorias' => ['campaign_category' => 'category_id', 'items' => 'category_id', 'promotions' => 'category_id'],
            'marcas' => ['items' => 'brand_id'],
            'plataformas' => ['items' => 'web_platform_id'],
            'bancos' => ['bank_accounts' => 'bank_id'],
            'tipos-cliente' => ['persons' => 'person_type_id'],
            default => [],
        };
        foreach ($links as $table => $field) {
            if (DB::connection('tenant')->table($table)->where($field, $id)->exists()) {
                return true;
            }
        }
        return false;
    }

    private function inUse()
    {
        return response()->json(['success' => false, 'message' => 'El registro está en uso. No se modificó.']);
    }

    private function result($result, string $message)
    {
        $data = is_array($result) ? $result : $result->getData(true);
        $ok = ($data['success'] ?? $data['succes'] ?? false) === true;
        $record = $ok && isset($data['id']) && is_numeric($data['id']) ? ['id' => (int) $data['id']] : [];
        return response()->json($record + ['success' => $ok, 'message' => $ok ? $message :
            (is_array($result) ? $data['message'] : 'No se pudo modificar el registro. Comprueba sus dependencias.')]);
    }
}
