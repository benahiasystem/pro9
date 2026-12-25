<?php

namespace Modules\Finance\Helpers;

use App\Models\Tenant\Person;
use Illuminate\Http\Request;

final class OutstandingPartySearch
{
    public static function find(Request $request, string $type)
    {
        validator($request->all(), ['search'=>'nullable|string|max:255'])->validate();
        $search = trim((string)$request->input('search'));
        $query = Person::whereType($type)->toBase();
        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!'=>'!!', '%'=>'!%', '_'=>'!_']).'%';
            $query->where(function ($q) use ($pattern) {
                foreach (['name','number'] as $column) {
                    $predicate = $q->getConnection()->getDriverName() === 'pgsql'
                        ? \App\Database\TextSearch::predicate($column, '?')
                        : "LOWER($column) LIKE LOWER(?)";
                    $q->orWhereRaw($predicate." ESCAPE '!'", [$pattern]);
                }
            });
        }
        return $query->orderBy('name')->orderBy('id')->limit(30)->get(['id','name','number']);
    }
}
