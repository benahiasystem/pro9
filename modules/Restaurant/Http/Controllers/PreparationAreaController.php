<?php

namespace Modules\Restaurant\Http\Controllers;

use App\Http\Controllers\Controller;
use Exception;
use Illuminate\Http\Request;
use Modules\Restaurant\Models\RestaurantConfiguration;
use Modules\Restaurant\Models\RestaurantPreparationArea;

class PreparationAreaController extends Controller
{
    public function index()
    {
        try {
            $preparationAreas = RestaurantPreparationArea::orderBy('name')->get();

            return response()->json([
                'success' => true,
                'data' => $preparationAreas
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    private function areaData(Request $request): array
    {
        $config = RestaurantConfiguration::firstOrFail();
        $screenOnly = $config->enabled_send_command && !$config->enabled_printsend_command
            && !$config->printer_enabled && !$config->enabled_server_print;
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'printer' => [$screenOnly ? 'nullable' : 'required', 'string', 'max:255'],
        ]);

        // La columna es NOT NULL. Una cadena vacía indica enrutamiento por pantalla.
        $data['printer'] = $data['printer'] ?? '';

        return $data;
    }

    public function store(Request $request)
    {
        $data = $this->areaData($request);

        try {
            $preparationArea = RestaurantPreparationArea::create($data);

            return response()->json([
                'success' => true,
                'message' => 'Área de preparación creada correctamente',
                'data' => $preparationArea
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function update(Request $request, $id)
    {
        $data = $this->areaData($request);

        try {
            $preparationArea = RestaurantPreparationArea::findOrFail($id);
            $preparationArea->update($data);

            return response()->json([
                'success' => true,
                'message' => 'Área de preparación actualizada correctamente',
                'data' => $preparationArea
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function destroy($id)
    {
        try {
            $preparationArea = RestaurantPreparationArea::findOrFail($id);
            $preparationArea->delete();

            return response()->json([
                'success' => true,
                'message' => 'Área de preparación eliminada correctamente'
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage()
            ], 500);
        }
    }
}
