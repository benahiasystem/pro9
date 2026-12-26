<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Cash;
use App\Services\Payments\{CashLedger, CashReconciliation};
use Illuminate\Http\Request;

trait ClosesCash
{
    private function authorizedTurn($id): Cash
    {
        $user = auth()->user();
        abort_unless($user && ($user->type === 'admin' || $user->searchLevel('cash')), 403);
        $cash = Cash::findOrFail($id);
        CashLedger::authorize($cash);
        return $cash;
    }

    public function previewClose($id)
    {
        $cash = $this->authorizedTurn($id);
        CashLedger::checkTables($cash);
        abort_unless($cash->state, 409, 'La caja ya está cerrada.');
        return response()->json([
            'cash_id' => $cash->id,
            'expected' => CashReconciliation::expected(CashLedger::report($cash)['balances_by_currency']),
        ])->header('Cache-Control', 'no-store');
    }

    public function close(Request $request, $id)
    {
        return CashLedger::close($this->authorizedTurn($id), $request->only('expected', 'counted', 'reason'));
    }
}
