<?php
// ######## INICIO TASAS COMERCIALES ########
namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Services\ExchangeRates\SalesExchangeRateService;
use Illuminate\Http\Request;

final class SalesExchangeRateController extends Controller
{
    public function __construct(private SalesExchangeRateService $rates) {}

    public function show(Request $request): array
    {
        abort_unless($request->user()->isAdmin() || $request->user()->searchModule('configuration'), 403);
        if ($request->has('preview')) {
            $input = $request->validate(['preview'=>'required|string|in:bcv_usd,bcv_eur']);
            return $this->rates->preview($input['preview']);
        }
        return $this->rates->view();
    }

    public function update(Request $request): array
    {
        abort_unless($request->user()->isAdmin() || $request->user()->searchModule('configuration'), 403);
        abort_if($request->user()->type === 'integrator', 403);
        return $this->save($request, false);
    }

    public function temporary(Request $request): array
    {
        abort_unless($request->user()->isAdmin() || $request->user()->permission_set_temporary_sales_rate, 403);
        return $this->save($request, true);
    }

    private function save(Request $request, bool $temporary): array
    {
        $input = $request->validate(['mode'=>'required|in:bcv_usd,bcv_eur,manual',
            'version'=>'required|integer|min:0', 'value'=>'nullable|string|max:32']);
        return $this->rates->configure($input['mode'], $input['value'] ?? null,
            $input['version'], $request->user()->id, $temporary);
    }

    public function resolve(Request $request): array
    {
        $input = $request->validate(['date'=>'required|date_format:Y-m-d','reserve'=>'sometimes|boolean']);
        $user = $request->user();
        return $this->rates->resolve($input['date'], $request->boolean('reserve') ? $user->id : null)
            + ['can_set_temporary'=>$user->isAdmin() || $user->permission_set_temporary_sales_rate];
    }
}
// ######## FIN TASAS COMERCIALES ########
