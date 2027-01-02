<?php

namespace Modules\Ecommerce\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Establishment;
use Illuminate\Http\Request;
use Modules\Ecommerce\Models\Tenant\PickupBranch;

/**
 * Controller para gestión de sucursales de recojo en tienda (Ecommerce).
 * Permite crear, listar, eliminar y sincronizar sucursales desde los establecimientos del sistema.
 */
class PickupBranchController extends Controller
{
    /**
     * Retorna todas las sucursales (para el panel de administración).
     */
    public function records()
    {
        $branches = PickupBranch::with('establishment')->orderBy('name')->get();
        $establishments = Establishment::query()->orderBy('description')->get(['id', 'description']);

        return response()->json([
            'data' => $branches->map(fn($b) => $b->getCollectionData()),
            'establishments' => $establishments,
        ]);
    }

    /**
     * Retorna solo las sucursales activas (para el checkout público).
     */
    public function publicRecords()
    {
        $branches = PickupBranch::active()->whereNotNull('establishment_id')->orderBy('name')->get();

        return response()->json([
            'data' => $branches->map(fn($b) => [
                'id'      => $b->id,
                'name'    => $b->name,
                'address' => $b->address,
                'establishment_id' => $b->establishment_id,
            ]),
        ]);
    }

    /**
     * Crea una nueva sucursal de recojo.
     */
    public function store(Request $request)
    {
        $request->validate([
            'name'    => 'required|string|max:255',
            'address' => 'nullable|string|max:500',
            'establishment_id' => 'required|integer|exists:tenant.establishments,id',
        ]);

        $branch = PickupBranch::create([
            'name'    => $request->name,
            'address' => $request->address,
            'active'  => true,
            'establishment_id' => (int) $request->establishment_id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Sucursal creada correctamente.',
            'data'    => $branch->getCollectionData(),
        ]);
    }

    public function update(int $id, Request $request)
    {
        $request->validate([
            'establishment_id' => 'required|integer|exists:tenant.establishments,id',
        ]);

        $branch = PickupBranch::findOrFail($id);
        $branch->establishment_id = (int) $request->establishment_id;
        $branch->save();

        return response()->json([
            'success' => true,
            'message' => 'Establecimiento actualizado.',
            'data' => $branch->fresh('establishment')->getCollectionData(),
        ]);
    }

    /**
     * Actualiza el estado activo/inactivo de una sucursal.
     */
    public function updateStatus(int $id, Request $request)
    {
        $branch = PickupBranch::findOrFail($id);
        $branch->active = (bool) $request->input('active', true);
        $branch->save();

        return response()->json([
            'success' => true,
            'message' => 'Estado actualizado.',
            'data'    => $branch->getCollectionData(),
        ]);
    }

    /**
     * Elimina una sucursal de recojo.
     */
    public function destroy(int $id)
    {
        $branch = PickupBranch::findOrFail($id);
        $branch->delete();

        return response()->json([
            'success' => true,
            'message' => 'Sucursal eliminada correctamente.',
        ]);
    }

    /**
     * Sincroniza los establecimientos del sistema como sucursales de recojo.
     * Solo crea sucursales nuevas; no sobrescribe las existentes.
     */
    public function sync()
    {
        $establishments = Establishment::all(['id', 'description', 'trade_address']);

        $created = 0;
        foreach ($establishments as $establishment) {
            $name = trim($establishment->description ?? '');
            if (!$name) {
                continue;
            }

            $branch = PickupBranch::where('establishment_id', $establishment->id)->first();
            if (!$branch) {
                $legacyMatches = PickupBranch::whereNull('establishment_id')
                    ->where('name', $name)
                    ->where(function ($query) use ($establishment) {
                        $address = trim((string) ($establishment->trade_address ?? ''));
                        if ($address === '') {
                            $query->whereNull('address')->orWhere('address', '');
                        } else {
                            $query->where('address', $address);
                        }
                    })->limit(2)->get();
                if ($legacyMatches->count() === 1) {
                    $branch = $legacyMatches->first();
                    $branch->establishment_id = $establishment->id;
                    $branch->save();
                }
            }
            if (!$branch) {
                PickupBranch::create([
                    'name'    => $name,
                    'address' => $establishment->trade_address ?? null,
                    'active'  => true,
                    'establishment_id' => $establishment->id,
                ]);
                $created++;
            }
        }

        return response()->json([
            'success' => true,
            'message' => "Sincronización completada. {$created} sucursal(es) añadida(s).",
        ]);
    }
}
