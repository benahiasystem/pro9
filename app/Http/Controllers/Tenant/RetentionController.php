<?php
// ######## INICIO MODALIDAD DE EMISIÓN FISCAL ########
namespace App\Http\Controllers\Tenant;

use App\CoreFacturalo\Helpers\Storage\StorageDocument;
use App\Http\Controllers\Controller;
use App\Http\Resources\Tenant\RetentionCollection;
use App\Http\Resources\Tenant\RetentionResource;
use App\Models\Tenant\Catalogs\Code;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Series;
use App\Services\SeriesResolver;
use App\Models\Tenant\Retention;
use App\Models\Tenant\Supplier;
use Exception;
use Illuminate\Http\Request;
use App\Models\Tenant\Catalogs\RetentionType;
use App\Models\Tenant\Person;
use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Catalogs\DocumentType;

class RetentionController extends Controller
{
    use StorageDocument;
    
    public function index()
    {
        return view('tenant.retentions.index');
    }

    public function columns()
    {
        return [
            'number' => 'Número'
        ];
    }

    public function records(Request $request)
    {
        $records = Retention::query()->latest();
        $column = $request->input('column');
        $value = $request->input('value');

        // DataTable can request the endpoint before its searchable column is
        // initialized. Only the declared number column may be used in SQL.
        if (is_string($column) && array_key_exists($column, $this->columns()) && $value !== null && $value !== '') {
            $records->whereRaw('CAST(number AS TEXT) ILIKE ?', ['%'.(string) $value.'%']);
        }

        return new RetentionCollection($records->paginate(config('tenant.items_per_page')));
    }

    public function create()
    {
        return $this->creationDisabled();
    }

    public function tables()
    {
        $establishments = Establishment::where('id', auth()->user()->establishment_id)->get();// Establishment::all();
        $retention_types = RetentionType::get();
        $suppliers = $this->table('suppliers');
        // Series filtradas por contexto (oculta dedicadas / restringe al grupo activo). Ver SeriesResolver.
        $series = app(SeriesResolver::class)->applyContext(Series::query())->get();

        return compact('establishments', 'retention_types', 'suppliers', 'series');
    }

    public function document_tables()
    {
        $retention_types = RetentionType::get();
        $currency_types = CurrencyType::whereActive()->get();
        $document_types = DocumentType::whereIn('id', ['01', '03'])->get();

        return compact('document_types', 'currency_types', 'retention_types');
    }

    public function table($table)
    {
        if ($table === 'suppliers') { 

            $suppliers = Person::whereType('suppliers')->where('identity_document_type_id', '6')->orderBy('name')->get()->transform(function($row) {
                return [
                    'id' => $row->id,
                    'description' => $row->number.' - '.$row->name,
                    'name' => $row->name,
                    'number' => $row->number,
                    'identity_document_type_id' => $row->identity_document_type_id,
                    'identity_document_type_code' => $row->identity_document_type->code
                ];
            });
            return $suppliers;
        }

        return [];
    }

    public function record($id)
    {
        $record = new RetentionResource(Retention::findOrFail($id));

        return $record;
    }
 

    public function store()
    {
        return $this->creationDisabled();
    }

    private function creationDisabled()
    {
        return response()->json([
            'success' => false,
            'code' => 'RETENTION_CREATION_DISABLED',
            'message' => 'La creación de retenciones está deshabilitada hasta definir el nuevo cálculo de ISLR.',
        ], 409);
    }
}
// ######## FIN MODALIDAD DE EMISIÓN FISCAL ########
