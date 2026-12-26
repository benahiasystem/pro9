<?php

namespace Modules\Report\Http\Controllers;

use App\Models\Tenant\Catalogs\DocumentType;
use App\Http\Controllers\Controller;
use Modules\Report\Services\SalesConsolidatedTicket;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use Illuminate\Http\Request;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Company;
use App\Models\Tenant\Item;
use Carbon\Carbon;
use Modules\Report\Http\Resources\SaleConsolidatedCollection;
use Modules\Report\Traits\ReportTrait;
use App\Models\Tenant\SaleNoteItem;
use App\Models\Tenant\DocumentItem;
use Illuminate\Support\Facades\DB;
use Modules\Report\Exports\SaleConsolidatedExport;
use Modules\Report\Exports\SaleConsolidatedTotalExport;
use Modules\Report\Traits\ConsolidatedReportTrayTrait;
// ######## INICIO CALCULOS EXACTOS SAB ########
use App\Support\Exact\Decimal;
use App\Support\Exact\SalesConsolidated;
use App\Support\Exact\SalesReportProjection;
use App\Support\Exact\ReportDataset;
// ######## FIN CALCULOS EXACTOS SAB ########


class ReportSaleConsolidatedController extends Controller
{
    use ReportTrait;
    use ConsolidatedReportTrayTrait;

    private const TYPES = ['01', '07', '08', '80'];

    public function filter()
    {


        $persons = $this->getPersons('customers');
        $date_range_types = $this->getDateRangeTypes(true);
        $order_state_types = [];
        $sellers = $this->getSellers();
        $document_types = DocumentType::whereIn('id', self::TYPES)->get(['id', 'description']);
        $establishment_id = $this->getEstablishment();
        $series = $this->getSeries($document_types);
        $users = $this->getUsers();

        return compact(
             'users',
             'persons',
             'date_range_types',
             'order_state_types',
             'sellers',
             'document_types',
             'series',
             'establishment_id'
        );
    }


    public function index() {

        return view('report::sales_consolidated.index');
    }

    // ######## INICIO CALCULOS EXACTOS SAB ########
    public function records(Request $request)
    {
        $request->validate(['page'=>'sometimes|integer|min:1', 'view'=>'sometimes|in:products,detail']);
        if ($request->has('view')) {
            $products = $request->input('view') === 'products';
            $dataset = $products ? $this->totalsByItem($request)->sortBy('item_id') : $this->detailRecords($request->all());
            [$projected, $period] = SalesReportProjection::prepare($dataset);
            unset($period['display'], $period['rounding']);
            $page = $projected
                ->paginate(max(1, min(500, (int)config('tenant.items_per_page', 50))), (int)$request->input('page', 1));
            $page->setCollection($page->getCollection()->map(function ($row) {
                foreach (['average_price', 'sales_share'] as $field) {
                    if (isset($row[$field])) {
                        $row['display'][$field] = Decimal::represent(Decimal::readRequired($row, $field), 2, true);
                    }
                }
                unset($row['_report_position']);
                return $row;
            }));
            foreach (['net_sale', 'iva', 'total_sale'] as $field) {
                $period['display'][$field] = Decimal::represent(Decimal::readRequired($period, $field), 2, true);
            }
            return (new SaleConsolidatedCollection($page))->additional([
                'period'=>$period, 'summary'=>SalesConsolidated::summary($page->items()),
                'page_total'=>Decimal::represent(Decimal::sum(array_column(array_column($page->items(), 'display'), 'total_sale')), 2, true),
            ]);
        }
        // Mantener la consulta de detalle paginada para consumidores anteriores.
        $query = $this->getRecordsSalesConsolidated($request->all());
        return \App\Support\Exact\ReadSnapshot::run($query->getModel()->getConnection(), function () use ($query, $request) {
            $perPage = max(1, min(500, (int)config('tenant.items_per_page', 50)));
            $page = $query->reorder()->orderByDesc('id')->orderBy('source_type')->withoutEagerLoads()
                ->with(['relation_item'=>fn($q)=>$q->withoutEagerLoads()->select(['id','internal_id','unit_type_id','brand_id','category_id'])->with(['brand:id,name','category:id,name'])])
                ->paginate($perPage, ['*'], 'page', (int)$request->input('page', 1));
            $rows = collect(iterator_to_array((new \App\Support\Exact\ConsolidatedLines($query->getModel()->getConnection()))->rows($page->getCollection()), false));
            $page->setCollection($rows);
            return (new SaleConsolidatedCollection($page))->additional(['summary'=>SalesConsolidated::summary($rows)]);
        });
    }

    private function sourceLines($query): \Generator
    {
        $source = (clone $query)->withoutEagerLoads()->with(['relation_item'=>fn($q)=>$q->withoutEagerLoads()->select(['id','internal_id','unit_type_id','brand_id','category_id'])->with(['brand:id,name','category:id,name'])])->reorder()
            ->orderBy('source_type')->orderBy('id');
        $reader = new \App\Support\Exact\ConsolidatedLines($source->getModel()->getConnection());
        $batch = [];
        foreach ($source->lazy(500) as $record) {
            $batch[] = $record;
            if (count($batch) === 500) { yield from $reader->rows($batch); $batch = []; }
        }
        if ($batch) yield from $reader->rows($batch);
    }

    public function detailRecords(array $params)
    {
        $query = $this->getRecordsSalesConsolidated($params);
        return \App\Support\Exact\ReadSnapshot::run($query->getModel()->getConnection(), fn()=>new ReportDataset($this->sourceLines($query)));
    }

    public function totalsByItem(Request $request)
    {
        $query = $this->getRecordsSalesConsolidated($request->all());
        return \App\Support\Exact\ReadSnapshot::run($query->getModel()->getConnection(), fn()=>SalesConsolidated::groupedDataset($this->sourceLines($query)));
    }
    // ######## FIN CALCULOS EXACTOS SAB ########


    public function productTotals(Request $request)
    {
        $groups = $this->totalsByItem($request)->sortBy('item_id');
        $rows = \App\Support\Exact\ReportProjection::money($groups, ['total_sale', 'total_ves', 'total_usd']);
        $products = [];
        foreach ($rows as $row) {
            $products[] = array_intersect_key($row, array_flip([
                'item_id', 'item_internal_id', 'item_description', 'item_unit_type_id',
                'quantity', 'currency_totals', 'display',
            ]));
        }
        return response()->json($products);
    }

    private function filterList($value): array
    {
        if ($value === null || $value === '') return [];
        if (is_string($value) && str_starts_with(trim($value), '[')) {
            $value = json_decode($value, true);
            if (!is_array($value)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['filters'=>'Lista de filtros inválida.']);
            }
        }
        return is_array($value) ? $value : [$value];
    }

    public function getRecordsSalesConsolidated(array $params)
    {
        $params['date_range_type_id'] ??= 'date_of_issue';
        $params['person_id'] ??= null;
        $params['document_type_id'] = $this->filterList($params['document_type_id'] ?? null);
        $params['user_id'] = $this->filterList($params['user_id'] ?? null);
        if (!$params['user_id'] && !empty($params['sellers'])) {
            $params['user_id'] = $this->filterList($params['sellers']);
            $params['user_type'] = 'VENDEDOR';
        }
        validator($params, [
            'date_range_type_id'=>'required|in:date_of_issue',
            'date_start'=>'required|date_format:Y-m-d',
            'date_end'=>'required|date_format:Y-m-d|after_or_equal:date_start',
            'document_type_id.*'=>'required|string|in:'.implode(',', self::TYPES),
            'user_type'=>'nullable|in:CREADOR,VENDEDOR',
            'user_id.*'=>'required|integer|min:1',
            'person_id'=>'nullable|integer|min:1',
            'establishment_id'=>'nullable|integer|min:1',
            'series'=>'nullable|string',
        ])->validate();

        $types = $params['document_type_id'] ?: self::TYPES;
        $documents = DocumentItem::whereDefaultDocumentType($params)
            ->leftJoin('users as assigned_seller', 'assigned_seller.id', '=', 'documents.seller_id')
            ->addSelect(['documents.customer as report_customer', 'assigned_seller.name as report_seller'])
            ->whereIn('documents.document_type_id', array_diff($types, ['80']));
        if (!in_array('80', $types, true)) return $documents;

        $notes = SaleNoteItem::whereDefaultDocumentType($params)
            ->leftJoin('users as assigned_seller', 'assigned_seller.id', '=', 'sale_notes.seller_id')
            ->addSelect(['sale_notes.customer as report_customer', 'assigned_seller.name as report_seller']);
        if (in_array('01', $types, true)) {
            // La conversión guarda document_id aun cuando la interfaz no haya marcado changed.
            // Sólo sustituir la nota si la factura vigente aparece en esta misma consulta.
            $invoices = (clone $documents)->reorder()->select('documents.id')
                ->where('documents.document_type_id', '01');
            $notes->where(fn ($query) => $query->whereNull('sale_notes.document_id')
                ->orWhereNotIn('sale_notes.document_id', $invoices));
        }
        return $documents->unionAll($notes);
    }

    private function consolidatedDetailCount(Request $request): int
    {
        return $this->getRecordsSalesConsolidated($request->all())->count();
    }

    private function consolidatedTotalsCount(Request $request): int
    {
        return $this->totalsByItem($request)->count();
    }

    private function consolidatedCompanyAndEstablishment(Request $request): array
    {
        $company = Company::first();
        $establishment = ($request->establishment_id)
            ? Establishment::findOrFail($request->establishment_id)
            : auth()->user()->establishment;

        return [$company, $establishment];
    }


    public function pdf(Request $request)
    {
        if ($trayResponse = $this->dispatchConsolidatedReportToTray(
            $request,
            'pdf',
            'detail',
            'sales',
            'Consolidado de ventas por producto',
            $this->consolidatedDetailCount($request)
        )) {
            return $trayResponse;
        }

        [$company, $establishment] = $this->consolidatedCompanyAndEstablishment($request);
        $records = $this->detailRecords($request->all());
        $params = $request->all();
        [$records, $reportSummary] = SalesReportProjection::prepare($records);

        $pdf = PDF::loadView('report::sales_consolidated.report_pdf', compact('records', 'company', 'establishment', 'params', 'reportSummary'));
        $filename = 'Consolidado_de_ventas_por_producto_'.date('YmdHis');

        return $pdf->stream($filename.'.pdf');
    }


    public function excel(Request $request) {
        if ($trayResponse = $this->dispatchConsolidatedReportToTray(
            $request,
            'xlsx',
            'detail',
            'sales',
            'Consolidado de ventas por producto',
            $this->consolidatedDetailCount($request)
        )) {
            return $trayResponse;
        }

        [$company, $establishment] = $this->consolidatedCompanyAndEstablishment($request);
        $records = $this->detailRecords($request->all());
        $params = $request->all();
        $filename = 'Consolidado_de_ventas_por_producto_'.date('YmdHis');

        $saleConsolidatedExport = new SaleConsolidatedExport();
        $saleConsolidatedExport
            ->records($records)
            ->company($company)
            ->establishment($establishment)
            ->params($params);

        return $saleConsolidatedExport->download($filename.'.xlsx');
    }


    public function pdfTotals(Request $request) {
        if ($trayResponse = $this->dispatchConsolidatedReportToTray(
            $request,
            'pdf',
            'totals',
            'sales',
            'Consolidado de ventas por producto - totales',
            $this->consolidatedTotalsCount($request)
        )) {
            return $trayResponse;
        }

        [$company, $establishment] = $this->consolidatedCompanyAndEstablishment($request);
        $records = $this->totalsByItem($request)->sortBy('item_id');
        $params = $request->all();
        [$records, $reportSummary] = SalesReportProjection::prepare($records);

        $pdf = PDF::loadView('report::sales_consolidated.report_pdf_totals', compact("records", "company", "establishment", "params", "reportSummary"));
        $filename = 'Consolidado_de_ventas_por_producto_Totales_'.date('YmdHis');

        return $pdf->stream($filename.'.pdf');
    }


    public function pdfTicketsTotal(Request $request) {
        if ($trayResponse = $this->dispatchConsolidatedReportToTray(
            $request,
            'pdf',
            'ticket',
            'sales',
            'Consolidado de ventas por producto - totales ticket',
            $this->consolidatedTotalsCount($request)
        )) {
            return $trayResponse;
        }

        return $this->salesTicket($request, false);
    }

    public function pdfTicketsTotal80(Request $request) {
        if ($trayResponse = $this->dispatchConsolidatedReportToTray(
            $request,
            'pdf',
            'ticket80',
            'sales',
            'Consolidado de ventas por producto - totales ticket 80',
            $this->consolidatedTotalsCount($request)
        )) {
            return $trayResponse;
        }

        return $this->salesTicket($request, true);
    }

    private function salesTicket(Request $request, bool $wide)
    {
        [$company, $establishment] = $this->consolidatedCompanyAndEstablishment($request);
        $records = $this->totalsByItem($request)->sortBy('item_id');
        $params = $request->all();
        [$records, $reportSummary] = SalesReportProjection::prepare($records);
        $ticket = new SalesConsolidatedTicket($wide, compact('records', 'company', 'establishment', 'params', 'reportSummary'));
        $filename = 'Consolidado_de_ventas_por_producto_'.($wide ? '80' : '58').'mm_'.date('YmdHis').'.pdf';

        return response($ticket->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    public function excelTotals(Request $request) {
        if ($trayResponse = $this->dispatchConsolidatedReportToTray(
            $request,
            'xlsx',
            'totals',
            'sales',
            'Consolidado de ventas por producto - totales',
            $this->consolidatedTotalsCount($request)
        )) {
            return $trayResponse;
        }

        [$company, $establishment] = $this->consolidatedCompanyAndEstablishment($request);
        $records = $this->totalsByItem($request)->sortBy('item_id');
        $params = $request->all();
        $filename = 'Consolidado_de_ventas_por_producto_Totales_'.date('YmdHis');

        return (new SaleConsolidatedTotalExport)
                ->records($records)
                ->company($company)
                ->establishment($establishment)
                ->params($params)
                ->download($filename.'.xlsx');
    }

}
