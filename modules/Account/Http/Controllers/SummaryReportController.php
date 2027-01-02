<?php
// ######## INICIO TASAS OCHO DECIMALES: CONVERSIONES EXACTAS ########
// ######## FIN TASAS OCHO DECIMALES: CONVERSIONES EXACTAS ########
// ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########

namespace Modules\Account\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Company;
use App\Models\Tenant\Document;
use App\Models\Tenant\Establishment;
use App\Models\Tenant\Purchase;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Modules\Account\Exports\ReportFormatPurchaseExport;
use Modules\Account\Exports\ReportFormatSummaryReportExport;
use App\Support\Exact\Decimal;
use App\Services\ExchangeRates\ExchangeRateMath;

class SummaryReportController extends Controller
{


    public function index()
    {
        return view('account::summary_report.index');
    }

    public function records(Request $request)
    {
        $request->validate([
            'date_start' => 'required',
            'date_end' => 'required',
        ]);
        // dd($request->all());
        return $this->getRecords($request);

    }

    private function getRecords($request){
        $acceptedSeries = $this->branchSeries($request, '05');
        $voidedSeries = $this->branchSeries($request, '11');
        $accepted_documents = $this->getAcceptedDocuments($acceptedSeries);
        $voided_documents = $this->getVoidedDocuments($voidedSeries);

        $totals_accepted_documents = $this->getTotalsAcceptedDocuments($acceptedSeries);
        $totals_voided_documents = $this->getTotalsVoidedDocuments($voidedSeries);

        return [
            'accepted_documents' => $accepted_documents,
            'voided_documents' => $voided_documents,
            'totals_accepted_documents' => $totals_accepted_documents,
            'totals_voided_documents' => $totals_voided_documents,
        ];

    }


    public function download(Request $request)
    {

        $filename = 'Reporte_Resumido_Ventas_'.date('YmdHis');

        $data = [
            'records' => $this->getRecords($request)
        ];

        return (new ReportFormatSummaryReportExport())
            ->data($data)
            ->download($filename.'.xlsx');

    }


    private function getTotalsAcceptedDocuments($acceptedSeries){
        $documents = $acceptedSeries->flatMap(fn ($series) => $series->documents);
        $general_total_igv = $this->convertedDocumentTotal($documents, 'total_igv');
        $general_total_value = $this->convertedDocumentTotal($documents, 'total_value');
        $general_total = $this->convertedDocumentTotal($documents, 'total');

        return [
            'general_total_igv' => Decimal::format($general_total_igv),
            'general_total_value' => Decimal::format($general_total_value),
            'general_total' => Decimal::format($general_total),
        ];

    }

    private function getTotalsVoidedDocuments($voidedSeries){
        $documents = $voidedSeries->flatMap(fn ($series) => $series->documents);
        $general_total = $this->convertedDocumentTotal($documents, 'total');

        return [
            'general_total' => Decimal::format($general_total),
        ];

    }

    // Build each report series from its matching documents. Some valid sales no
    // longer have a corresponding master-series row, and the relationship uses
    // parent fields that are unavailable to a partial eager-load projection.
    private function branchSeries(Request $request, string $state)
    {
        if ($request->attributes->has('sabReportBranch')) {
            $branch = $request->attributes->get('sabReportBranch');
        } else {
            $branch = null;
        }
        $documents = Document::withoutEagerLoads()->where('document_type_id', '01')
            ->when($request->attributes->has('sabReportBranch'), fn ($query) => $query->where('establishment_id', $branch))
            ->whereBetween('date_of_issue', [$request->date_start, $request->date_end])
            ->where('state_type_id', $state)->orderBy('number')
            ->get(['establishment_id', 'document_type_id', 'fiscal_environment', 'series', 'number', 'state_type_id', 'total_igv', 'total_value', 'total', 'currency_type_id', 'exchange_rate_sale', 'calculation_snapshot'])
            ->groupBy(fn ($document) => $this->seriesKey($document->establishment_id, $document->document_type_id, $document->fiscal_environment, $document->series));

        $establishments = Establishment::query()->whereIn('id', $documents->flatten(1)->pluck('establishment_id')->unique())
            ->pluck('description', 'id');

        return $documents->map(function ($rows) {
            $first = $rows->first();
            $series = new \stdClass();
            $series->establishment_id = $first->establishment_id;
            $series->establishment = $first->establishment_id;
            $series->document_type_id = $first->document_type_id;
            $series->fiscal_environment = $first->fiscal_environment;
            $series->number = $first->series;
            $series->documents = $rows;
            return $series;
        })->map(function ($series) use ($establishments) {
            $series->establishment = $establishments[$series->establishment_id] ?? (string) $series->establishment_id;
            return $series;
        })->values();
    }

    private function seriesKey($establishmentId, $documentTypeId, $fiscalEnvironment, $number): string
    {
        return $establishmentId.'|'.$documentTypeId.'|'.$fiscalEnvironment.'|'.$number;
    }

    private function convertedDocumentTotal($documents, string $field)
    {
        $values = [];
        foreach ($documents as $document) {
            $amount = Decimal::readRequired($document, $field);
            if ($document->currency_type_id === 'USD') {
                $storedRate = $document->getAttributes()['exchange_rate_sale'] ?? null;
                $amount = $amount->multipliedBy(Decimal::of(ExchangeRateMath::rate($storedRate, 'exchange_rate_sale')));
            }
            if (in_array($document->currency_type_id, ['VES', 'USD'], true)) $values[] = $amount;
        }
        return Decimal::sum($values);
    }

    private function getAcceptedDocuments($acceptedSeries){
        return $acceptedSeries->map(function($series){

                        $start_number = $series->documents->min('number') ?? 0;
                        $end_number = $series->documents->max('number') ?? 0;

                        $total_igv = $this->convertedDocumentTotal($series->documents, 'total_igv');
                        $total_value = $this->convertedDocumentTotal($series->documents, 'total_value');
                        $total = $this->convertedDocumentTotal($series->documents, 'total');

                        return [
                            'document_type_description' => ($series->document_type_id == '01') ? 'FAC':'BV',
                            'establishment' => $series->establishment,
                            'fiscal_environment' => $series->fiscal_environment,
                            // 'series' => $series,
                            'series' => $series->number,
                            'start_number' => $start_number,
                            'end_number' => $end_number,
                            'total_igv' => Decimal::format($total_igv),
                            'total_value' => Decimal::format($total_value),
                            'total' => Decimal::format($total),
                        ];
                    });



    }


    private function getVoidedDocuments($voidedSeries)
    {
        return $voidedSeries->map(function($series){
                // Estas variables no se usan
                // $start_number = $series->documents->min('number') ?? 0;
                // $end_number = $series->documents->max('number') ?? 0;
                // Eliminando esta linea porque esta volviendo a llamar a la base de datos y no esta filtrando por fechas
                // $voided = (count($series->documents) > 0) ? $series->documents()->where('state_type_id', '11')->pluck('number')->toArray() : [];
                $voided = $series->documents->pluck('number')->toArray();
                $total = $this->convertedDocumentTotal($series->documents, 'total');

                return [
                    'document_type_description' => ($series->document_type_id == '01') ? 'FAC':'BV',
                    'establishment' => $series->establishment,
                    'fiscal_environment' => $series->fiscal_environment,
                    'series' => $series->number,
                    'voided' => join('; ', $voided),
                    'total' => Decimal::format($total),
                ];
            });
    }


}

// ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
