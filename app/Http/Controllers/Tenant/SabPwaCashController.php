<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Requests\Tenant\CashRequest;
use App\Models\Tenant\Cash;
use App\Models\Tenant\User;
use App\Services\Payments\CashLedger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SabPwaCashController
{
    use ClosesCash;

    public function records(Request $request)
    {
        $input = $request->validate(['page' => 'required|integer|min:1|max:100000', 'q' => 'nullable|string|max:80']);
        $user = $request->user();
        $query = Cash::withoutEagerLoads()->with('user:id,name')->whereTypeUser();
        if ($user->type !== 'admin') {
            $query->where('user_id', $user->id);
        }
        if ($request->filled('q')) {
            $query->whereHas('user', fn ($q) => $q->where('name', 'like', '%'.addcslashes($input['q'], '\\%_').'%'));
        }
        $page = $query->orderByDesc('date_opening')->orderByDesc('time_opening')->orderByDesc('id')
            ->simplePaginate(10, ['*'], 'page', $input['page']);
        $rows = $page->getCollection()->map(static function ($cash) {
            $report = CashLedger::report($cash);
            $balances = $report['balances_by_currency'];
            return ['id' => $cash->id, 'open' => (bool) $cash->state, 'name' => $cash->user->name,
                'opened' => $cash->date_opening.' '.$cash->time_opening,
                'closed' => trim($cash->date_closed.' '.$cash->time_closed),
                'state' => $report['reconciliation']['status'],
                'ves' => $balances['VES']['final_balance'], 'usd' => $balances['USD']['final_balance']];
        });
        return response()->json([
            'rows' => $rows,
            'options' => ['canOpen' => !Cash::where('user_id', $user->id)->where('state', true)->exists()],
            'more' => $page->hasMorePages(),
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }

    public function open(Request $request)
    {
        $amount = ['required', 'string', 'regex:/^\d{1,18}(?:\.\d{1,12})?$/D'];
        $input = $request->validate([
            'opening_balances' => ['required', 'array:VES,USD'],
            'opening_balances.VES' => $amount,
            'opening_balances.USD' => $amount,
            'reference_number' => ['nullable', 'string', 'max:10'],
        ]);
        abort_if($request->query->count() || $request->allFiles() || array_diff_key($request->all(), $input), 422);
        $actor = $request->user()->id;

        return DB::connection('tenant')->transaction(function () use ($request, $actor, $input) {
            User::withoutEagerLoads()->lockForUpdate()->findOrFail($actor);
            abort_if(Cash::where('user_id', $actor)->where('state', true)->exists(), 409, 'Ya tienes una caja abierta.');
            $request->replace($input + ['beginning_balance' => $input['opening_balances']['VES'], 'user_id' => $actor]);
            return app(CashController::class)->saveTurn(app(CashRequest::class));
        });
    }
}
