<?php

namespace App\Http\Middleware;

use App\Models\Tenant\Catalogs;
use App\Models\Tenant\CatItemSize;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SabPwaItemCatalogs
{
    private const MODELS = [
        'colors' => Catalogs\CatColorsItem::class,
        'item-size' => CatItemSize::class,
        'item-mold-cavities' => Catalogs\CatItemMoldCavity::class,
        'item-mold-property' => Catalogs\CatItemMoldProperty::class,
        'item-package-measurements' => Catalogs\CatItemPackageMeasurement::class,
        'item-prodcut-family' => Catalogs\CatItemProductFamily::class,
        'item-status' => Catalogs\CatItemStatus::class,
        'item-units-business' => Catalogs\CatItemUnitBusiness::class,
        'item-units-per-package' => Catalogs\CatItemUnitsPerPackage::class,
    ];

    public static function handle(Request $request, array $pages, Closure $next)
    {
        $slug = $request->segment(2);
        $operation = $request->segment(3);
        $id = $request->route('id');
        abort_unless(isset(self::MODELS[$slug]) && in_array('extra_info_items/'.$slug, $pages, true)
            && in_array($operation, ['record', 'save'], true)
            && $request->route()->uri() === "extra_info_items/$slug/$operation/{id}"
            && preg_match('/^(0|[1-9][0-9]{0,17})$/D', $id), 403);

        // Legacy controllers create when the target no longer exists. Lock an edit
        // before calling them so a stale identifier cannot cause a new insertion.
        $db = DB::connection('tenant');
        return $db->transaction(function () use ($db, $request, $next, $operation, $slug, $id) {
            $model = self::MODELS[$slug];
            if ($operation === 'save') {
                abort_unless($request->isJson() && !$request->query->count() && !$request->allFiles(), 422);
                $request->validate(['param.name' => 'required|string|max:100|not_in:0']);
                abort_unless($request->input('param.id', 0) === (int) $id, 422);
                $name = ucfirst(trim($request->input('param.name')));
                $db->select('select pg_advisory_xact_lock(hashtext(?))', ['sab-pwa-extra-'.$slug]);
                abort_if($model::where('name', $name)->where('id', '<>', $id)->exists(), 422);
                $request->replace(['param' => ['name' => $name]]);
            }
            if ((int) $id) {
                $model::whereKey($id)->lockForUpdate()->firstOrFail();
            }
            return $next($request);
        });
    }
}
