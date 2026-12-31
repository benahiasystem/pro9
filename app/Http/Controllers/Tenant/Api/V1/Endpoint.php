<?php

namespace App\Http\Controllers\Tenant\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Validation\ValidationException;

abstract class Endpoint
{
    protected function input(Request $request, array $rules): array
    {
        $extra = array_diff(array_keys($request->all()), array_keys($rules));
        if ($extra) {
            throw ValidationException::withMessages(['fields' => 'Hay campos no admitidos en la operación.']);
        }
        return $request->validate($rules);
    }

    /** A cursor is scoped to the authenticated branch, actor, route and filters. */
    protected function page(Request $request, $query, array $columns, array $filters = []): array
    {
        $params = $this->input($request, $filters + [
            'limit' => 'sometimes|integer|min:1|max:100',
            'cursor' => 'sometimes|string|max:2048',
        ]);
        $limit = (int) ($params['limit'] ?? 30);
        unset($params['cursor'], $params['limit']);
        ksort($params);
        $actor = $request->user();
        $scope = hash('sha256', json_encode([
            $request->getHost(), $request->path(), $actor->id, $actor->establishment_id, $params,
        ], JSON_THROW_ON_ERROR));
        if ($request->filled('cursor')) {
            try {
                $cursor = json_decode(Crypt::decryptString($request->input('cursor')), true, 8, JSON_THROW_ON_ERROR);
            } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException $exception) {
                $cursor = null;
            }
            if (($cursor['scope'] ?? null) !== $scope || !isset($cursor['id']) || ($cursor['until'] ?? 0) <= time()) {
                throw ValidationException::withMessages(['cursor' => 'Cursor inválido o vencido.']);
            }
            $query->where('id', '>', $cursor['id']);
        }
        $rows = $query->orderBy('id')->limit($limit + 1)->get($columns);
        $more = $rows->count() > $limit;
        if ($more) {
            $rows->pop();
        }
        $next = $more ? Crypt::encryptString(json_encode([
            'id' => $rows->last()->id, 'scope' => $scope, 'until' => time() + 1800,
        ], JSON_THROW_ON_ERROR)) : null;

        return [
            'success' => true,
            'data' => $rows,
            'pagination' => ['next_cursor' => $next, 'has_more' => $more],
        ];
    }
}
