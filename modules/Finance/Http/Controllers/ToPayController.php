<?php

namespace Modules\Finance\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Modules\Finance\Models\GlobalPayment;
use App\Models\Tenant\Cash;
use App\Models\Tenant\User;
use Modules\Finance\Helpers\OutstandingPartySearch;
use App\Models\Tenant\BankAccount;
use Maatwebsite\Excel\Facades\Excel;
use App\Models\Tenant\Company;
use Modules\Finance\Traits\FinanceTrait;
use Modules\Finance\Http\Resources\GlobalPaymentCollection;
use Modules\Finance\Exports\ToPayAllExport;
use Modules\Finance\Exports\ToPayExport;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use App\Models\Tenant\Establishment;
use Carbon\Carbon;
use App\Models\Tenant\Person;
use Modules\Dashboard\Helpers\DashboardView;
use Modules\Finance\Helpers\ToPay;
// ######## INICIO CALCULOS EXACTOS SAB ########
use App\Support\Exact\{Decimal, Payables, ReportProjection};
// ######## FIN CALCULOS EXACTOS SAB ########
use Modules\Finance\Exports\ToPaymentMethodDayExport;


class ToPayController extends Controller
{

    use FinanceTrait;

    public function index(){

        return view('finance::to_pay.index');
    }


    public function suppliers(Request $request)
    {
        return OutstandingPartySearch::find($request, 'suppliers');
    }

    public function filter()
    {
        $users = User::query()->toBase()->orderBy('id')->get(['id','name']);
        if (auth()->user()->type === 'admin') $users->prepend(['id'=>0, 'name'=>'Seleccionar Todos']);
        $establishments = Establishment::filterDataForTables()->get()
            ->map(fn($row) => ['id'=>$row->id, 'name'=>$row->description])
            ->prepend(['id'=>0, 'name'=>'Todos']);
        $catalogs = compact('users', 'establishments');
        if (request()->boolean('remote_suppliers')) return $catalogs;

        // Compatibility with the local selector in older clients.
        $suppliers = Person::whereType('suppliers')->toBase()->orderBy('name')->limit(100)
            ->get(['id','name','number','identity_document_type_id'])
            ->map(fn($row) => (array)$row + ['description'=>$row->number.' - '.$row->name])
            ->prepend(['id'=>null, 'name'=>'Todos', 'description'=>'Todos', 'number'=>'', 'identity_document_type_id'=>'']);
        return $catalogs + compact('suppliers');
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function records(Request $request)
    {
        $data =$request->all();
        if($request->establishment_id === 0){
            $data['withBankLoan'] = 1;
            $data['stablishmentTopaidAll'] = 1; // Lista todos los establecimients
        }

        // ######## INICIO CALCULOS EXACTOS SAB ########
        $request->validate(['page'=>'sometimes|integer|min:1', 'per_page'=>'sometimes|integer|between:1,500']);
        return Payables::page($data, (int)$request->input('per_page', 50), (int)$request->input('page', 1));
        // ######## FIN CALCULOS EXACTOS SAB ########
    }

    /**
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function toPayAll()
    {

        return Excel::download(new ToPayAllExport, 'TCuentasPorPagar.xlsx');

    }


    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Response|\Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function toPay(Request $request) {

        $company = Company::first();
        $export = new ToPayExport();
        $records = ToPay::getToPay($request->all());
        $export ->company($company)
                ->records($records);
        return $export ->download('Reporte_Cuentas_Por_Pagar'.Carbon::now().'.xlsx');

    }


    public function reportPaymentMethodDays(Request $request)
    {
        // 'records' => (new ToPay())->getToPay($request->all())

        $all_records = (new ToPay())->getToPay($request->all());

        $records = $all_records->filter(fn($row)=>Decimal::readRequired($row, 'total_to_pay')->isPositive() && $row['type'] === 'purchase')->map(function($row){
            $row['difference_days'] = $row['date_of_due'] ? Carbon::parse($row['date_of_issue'])->diffInDays($row['date_of_due']) : null;
            return $row;
        });

        $company = Company::first();

        return (new ToPaymentMethodDayExport)
                ->company($company)
                ->records($records)
                ->download('Reporte_C_Pagar_F_Pago'.Carbon::now().'.xlsx');

    }


    public function pdf(Request $request) {

        $records = (new ToPay())->getToPay($request->all());

        $records = $records->filter(fn($row)=>Decimal::readRequired($row, 'total_to_pay')->isPositive());
        $reportSummary = \App\Support\Exact\OutstandingSummary::summarize($records);
        $records = \App\Support\Exact\OutstandingProjection::money($records);

        $company = Company::first();

        $pdf = PDF::loadView('finance::to_pay.report_pdf', compact("records", "company", "reportSummary"));

        $filename = 'Reporte_Cuentas_Por_Pagar_'.date('YmdHis');

        return $pdf->download($filename.'.pdf');

    }


}
