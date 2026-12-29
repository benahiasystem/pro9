<?php

namespace App\Http\Controllers\Tenant;

use Illuminate\Http\Request;
use Modules\Report\Http\Controllers\ReportFixedAssetPurchaseController;
use Modules\Report\Http\Controllers\ReportPurchaseController;
use Modules\Report\Http\Controllers\ReportQuotationController;
use Modules\Report\Http\Controllers\ReportSaleNoteController;

final class SabPwaReportController
{
    public const REPORTS = [
        'reporte-compras' => ReportPurchaseController::class,
        'reporte-activos' => ReportFixedAssetPurchaseController::class,
        'reporte-cotizaciones' => ReportQuotationController::class,
        'reporte-notas' => ReportSaleNoteController::class,
    ];

    public function records(Request $request)
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'page' => ['required', 'integer', 'min:1', 'max:100000'],
        ]);
        abort_unless($request->user()->establishment_id, 403);
        // ReportTrait also supports queued jobs with a supplied user ID. Only pass
        // dates, the authenticated branch and the page through this adapter.
        $report = Request::create('/', 'GET', [
            'period' => 'between_dates',
            'date_start' => $filters['from'],
            'date_end' => $filters['to'],
            'establishment_id' => $request->user()->establishment_id,
            'page' => (int) $filters['page'],
        ]);
        $report->setUserResolver($request->getUserResolver());
        $controller = self::REPORTS[$request->route('report')];
        $data = app($controller)->records($report)->getData(true);
        return response()->json([
            'rows' => array_map(static fn ($row) => [
                'id' => $row['id'],
                'date' => $row['date_of_issue'],
                'number' => $row['number_full'] ?? $row['number'] ?? $row['identifier'] ?? null,
                'name' => $row['supplier_name'] ?? $row['customer_name'] ?? null,
                'state' => $row['state_type_description'] ?? null,
                'currency' => $row['currency_type_id'],
                'total' => $row['total'],
            ], $data['data']),
            'more' => $data['meta']['current_page'] < $data['meta']['last_page'],
            'lifetime' => max(1, (int) config('session.lifetime')) * 60,
        ]);
    }
}
