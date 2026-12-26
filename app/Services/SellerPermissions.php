<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

final class SellerPermissions
{
    /** Tree keys use the parent ID and the composite module-level key. */
    public static function defaults(iterable $modules): array
    {
        $keys = [];
        foreach ($modules as $module) {
            $children = [];
            foreach ($module->childrens as $level) {
                if (in_array($level['value'], ['pos', 'cash', 'clients', 'sale_notes'], true)) {
                    $children[] = $level['id'];
                }
            }
            if ($module->value === 'dashboard' || $children) {
                $keys[] = $module->id;
                array_push($keys, ...$children);
            }
        }
        return $keys;
    }

    public static function validateSelection(iterable $catalog, array $modules, array $levels): void
    {
        $allowedModules = $allowedLevels = [];
        foreach ($catalog as $module) {
            $allowedModules[] = $module->id;
            if (!in_array($module->id, $modules)) continue;
            foreach ($module->childrens as $level) {
                $allowedLevels[] = explode('-', $level['id'])[1];
            }
        }
        if (!$modules || array_diff($modules, $allowedModules) || array_diff($levels, $allowedLevels)) {
            throw ValidationException::withMessages(['modules' => 'Revise los permisos y módulos disponibles para esta empresa.']);
        }
    }
}
