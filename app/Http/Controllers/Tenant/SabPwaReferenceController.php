<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Catalogs\CurrencyType;
use App\Models\Tenant\Catalogs\UnitType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class SabPwaReferenceController
{
    public function records(Request $request, string $catalog)
    {
        $units = $catalog === 'unidades';
        $query = $units ? UnitType::whereNotIn('id', UnitType::LEGACY_UNIT_TYPES) : CurrencyType::query();
        $fields = ['id', 'description', 'symbol', 'active'];
        if ($units) {
            $fields[] = 'hka_code';
        }
        $rows = $query->orderBy('id')->get($fields)->map(static function ($record) use ($fields, $units) {
            $row = $record->only($fields);
            $row['active'] = (bool) $record->active;
            if ($units) {
                $row['reserved'] = UnitType::isReserved($record->id);
            }
            return $row;
        });
        return response()->json(['rows' => $rows, 'more' => false,
            'lifetime' => max(1, (int) config('session.lifetime')) * 60]);
    }

    public function update(Request $request, string $catalog)
    {
        $units = $catalog === 'unidades';
        $rules = ['id' => ['required', 'string', 'max:255'], 'active' => ['required', 'boolean']];
        if ($units) {
            $rules['id'][] = Rule::notIn(UnitType::LEGACY_UNIT_TYPES);
        } else {
            $rules += ['description' => 'required|string|max:255', 'symbol' => 'required|string|max:255'];
        }
        $input = $request->validate($rules);
        abort_if(array_diff_key($request->all(), $rules), 422);
        return DB::connection('tenant')->transaction(function () use ($units, $input) {
            $model = $units ? UnitType::class : CurrencyType::class;
            $record = $model::whereKey($input['id'])->lockForUpdate()->first();
            abort_unless($record && $record->id === $input['id'], 422);
            if ($units) {
                abort_if(in_array($record->id, UnitType::LEGACY_UNIT_TYPES, true), 422);
                return app(UnitTypeController::class)->active(Request::create('/', 'POST', $input));
            }
            // Currency maintenance in SAB only edits existing codes.
            unset($input['id']);
            $record->fill($input)->saveOrFail();
            return ['success' => true, 'message' => 'Moneda actualizada.'];
        });
    }
}
