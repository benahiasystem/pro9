<?php

namespace App\Http\Controllers\Tenant;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\Tenant\Catalogs\AttributeType;
use App\Http\Resources\Tenant\TributeConceptTypeResource;
use App\Http\Resources\Tenant\TributeConceptTypeCollection;
use App\Http\Requests\Tenant\TributeConceptTypeRequest;
use App\Models\Tenant\Configuration;
use Illuminate\Support\Facades\DB;
use Exception;

class TributeConceptTypeController extends Controller
{
    public function records()
    { 
        $records = new TributeConceptTypeCollection(AttributeType::all());

        return $records;
    }

    public function record($id)
    {
        $record = new TributeConceptTypeResource(AttributeType::findOrFail($id));

        return $record;
    } 

    public function store(TributeConceptTypeRequest $request)
    {
        $id = $request->input('id');
        // The catalog has an index on the code, but no unique constraint.
        // Serialize creations per tenant and distinguish them from editing a row.
        return DB::connection('tenant')->transaction(function () use ($request, $id) {
            Configuration::query()->lockForUpdate()->firstOrFail(['id']);
            $matches = AttributeType::whereKey($id)->lockForUpdate()->get();
            if ($request->boolean('creating') && $matches->isNotEmpty()) {
                return ['success' => false, 'message' => 'Ya existe un atributo con este código.'];
            }
            if ($request->attributes->get('sabAttributeCatalog') && !$request->boolean('creating')) {
                abort_unless($matches->count() === 1 && $matches->first()->id === $id, 404);
            }
            $attribute = $matches->first() ?? new AttributeType();
            $attribute->fill($request->only(['id', 'description', 'active']));
            $attribute->save();

            return [
                'success' => true,
                'message' => $matches->isEmpty() ? 'Atributo registrado con éxito' : 'Atributo editado con éxito',
            ];
        });
    }

    public function destroy($id)
    {
        
        try {
            
            $record = AttributeType::findOrFail($id);
            if (request()->attributes->get('sabAttributeCatalog')
                && ($record->id !== $id || preg_match('/^50(?:1[0-9]|2[0-9]|3[0-6])$/D', $record->id))) {
                return ['success' => false, 'message' => 'No se puede eliminar un atributo del catálogo inicial.'];
            }
            $record->delete(); 

            return [
                'success' => true,
                'message' => 'Atributo eliminado con éxito'
            ];

        } catch (Exception $e) {

            return (\App\Database\SqlErrors::reference($e)) ? ['success' => false,'message' => 'El atributo esta siendo usado por otros registros, no puede eliminar'] : ['success' => false,'message' => 'Error inesperado, no se pudo eliminar el atributo'];

        }
    }
}
