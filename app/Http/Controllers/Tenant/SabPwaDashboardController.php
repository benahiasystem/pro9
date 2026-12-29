<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Middleware\SabPwaAccess;
use App\Models\Tenant\Cash;
use App\Models\Tenant\Establishment;
use App\Support\Exact\DashboardSales;
use App\Support\Exact\ReadSnapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Dashboard\Helpers\DashboardData;
use App\Support\Exact\DashboardTotals;
use App\Support\Exact\Decimal;
use Carbon\CarbonImmutable;

final class SabPwaDashboardController
{
    public function dashboard(Request $request)
    {
        $input = $request->validate([
            'from' => 'required|date_format:Y-m-d',
            'to' => 'required|date_format:Y-m-d|after_or_equal:from',
        ]);
        $branch = $request->user()->establishment_id;
        abort_unless($branch && Establishment::whereKey($branch)->exists(), 403);
        $filter = ['establishment_id' => $branch, 'date_start' => $input['from'],
            'date_end' => $input['to'], 'period' => 'between_dates'];

        return ReadSnapshot::run(DB::connection('tenant'), function () use ($filter, $branch) {
            $data = new DashboardData();
            $start = CarbonImmutable::parse($filter['date_start']);
            $end = CarbonImmutable::parse($filter['date_end']);
            $days = $start->diffInDays($end) + 1;
            $previousStart = $start->subDays($days)->toDateString();
            $previousEnd = $start->subDay()->toDateString();
            // Keep current, prior and annual sales on the same documentary policy.
            $sales = DashboardSales::range($branch, $filter['date_start'], $filter['date_end']);
            $prior = DashboardSales::range($branch, $previousStart, $previousEnd);
            $annual = DashboardSales::range($branch, $end->startOfYear()->toDateString(), $filter['date_end']);
            $purchases = DashboardTotals::range('purchase', $branch, $filter['date_start'], $filter['date_end'])['totals'];
            $priorPurchases = DashboardTotals::range('purchase', $branch, $previousStart, $previousEnd)['totals'];
            $totals = DashboardSales::numericProjection($sales);
            $methods = $data->paymentMethods($filter);
            $stock = $data->lowStock($filter);
            return $this->result([], [
                'sales' => $totals['total_exact'],
                'invoices' => $totals['documents_total_exact'],
                'notes' => $totals['sale_notes_total_exact'],
                'purchases' => $purchases['total_exact'],
                'year' => $end->year,
                'annual' => Decimal::format($annual['total'], 2, '.', ''),
                'salesChange' => $this->change($sales['total'], $prior['total']),
                'purchaseChange' => $this->change(Decimal::readRequired($purchases, 'total'), Decimal::readRequired($priorPurchases, 'total')),
                'payments' => collect($methods['labels'])->map(static fn ($label, $i) => [
                    'name' => $label, 'amount' => $methods['values_exact'][$i],
                ])->values(),
                'stockCount' => $stock['total'],
                'stock' => collect($stock['items'])->take(10)->map(static fn ($row) => [
                    'name' => $row['product'], 'stock' => $row['stock'], 'minimum' => $row['stock_min'],
                ])->values(),
            ]);
        });
    }

    public function seller(Request $request)
    {
        $user = $request->user();
        $actions = array_values(array_intersect(['caja', 'notas-venta', 'facturas', 'clientes', 'pedidos', 'cotizaciones'],
            SabPwaAccess::screens($user)));
        $open = in_array('caja', $actions, true)
            ? Cash::where('user_id', $user->id)->where('state', true)->exists() : null;
        return $this->result([], ['actions' => $actions, 'open' => $open]);
    }

    private function change($current, $previous): string
    {
        if ($previous->isZero()) {
            return $current->isPositive() ? '100.0' : '0.0';
        }
        return Decimal::format($current->minus($previous)->dividedBy($previous)->multipliedBy(100), 1, '.', '');
    }

    private function result($rows, array $options, bool $more = false)
    {
        return response()->json(compact('rows', 'options', 'more') + [
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }
}
