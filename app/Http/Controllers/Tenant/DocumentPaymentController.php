<?php

namespace App\Http\Controllers\Tenant;

use App\Database\IntegerTransport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\DocumentPaymentRequest;
use App\Http\Requests\Tenant\DocumentRequest;
use App\Http\Resources\Tenant\DocumentPaymentCollection;
use App\Models\Tenant\Document;
use App\Models\Tenant\DocumentPayment;
use App\Models\Tenant\PaymentMethodType;
use App\Exports\DocumentPaymentExport;
use App\Services\Fiscal\FiscalAmounts;
use Exception, Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf as PDF;
use Modules\Finance\Traits\FinanceTrait;
use Modules\Finance\Traits\FilePaymentTrait;
use Carbon\Carbon;
use App\Models\Tenant\CashDocumentCredit;
use App\Models\Tenant\Cash;

class DocumentPaymentController extends Controller
{
    use FinanceTrait, FilePaymentTrait;

    private function routeKey($value): int
    {
        $key = IntegerTransport::positiveKey($value);
        abort_if($key === null, 404);
        return $key;
    }

    public function records($document_id)
    {
        $document = Document::findOrFail($this->routeKey($document_id));
        DocumentFiscalController::authorizeDocument($document);
        $records = DocumentPayment::where('document_id', $document->id)->get();
        return new DocumentPaymentCollection($records->whereNull('receipt_parent_id')->values(), $records);
    }

    public function tables()
    {
        return [
            'payment_method_types' => PaymentMethodType::getActiveReceiptMethods(),
            'payment_destinations' => $this->getPaymentDestinations(),
            'permissions' => auth()->user()->getPermissionsPayment()
        ];
    }

    public function document($document_id)
    {
        $document = Document::findOrFail($this->routeKey($document_id));

        DocumentFiscalController::authorizeDocument($document);
        $paidExact = \App\Support\Exact\Decimal::sum($document->payments()->whereNull('reversed_at')->get()->map(fn($r)=>$r->exactValue('payment')));
        $signed = $document->exactBalance();
        $settlement = \App\Services\Fiscal\NoteRefund::invoiceSummary($document, $signed);
        $balance = $settlement ? \App\Support\Exact\Decimal::of($settlement['receivable']) : $signed;
        $total = \App\Support\Exact\Decimal::represent($signed->plus($paidExact));
        $total_paid = \App\Support\Exact\Decimal::represent($paidExact);
        $total_difference = \App\Support\Exact\Decimal::represent($balance);

        return [
            'number_full' => $document->number_full,
            'document_type_id' => $document->document_type_id,
            'iva_retention' => \App\Services\Fiscal\IvaRetentionService::view($document),
            'islr_retention' => \App\Services\Fiscal\IslrRetentionService::view($document),
            'credit_settlement' => $settlement,
            'signed_balance' => \App\Support\Exact\Decimal::represent($signed),
            'total_paid' => $total_paid,
            'total' => $total,
            'total_difference' => $total_difference,
            'amount_payable' => \App\Support\Exact\Decimal::represent($balance,2,true),
            'calculation_snapshot' => \App\Support\Exact\Decimal::snapshot(['signed_balance'=>$signed,'total'=>$signed->plus($paidExact),'total_paid'=>$paidExact,'total_difference'=>$balance]),
            'currency_type_id' => $document->currency_type_id,
            'exchange_rate_sale' => \App\Services\ExchangeRates\ExchangeRateMath::optionalRate($document->exchange_rate_sale),
            // 'credit_notes_total' => $credit_notes_total,
            'external_id' => $document->external_id,
        ];

    }

    public function store(DocumentPaymentRequest $request)
    {
        // dd($request->all());

        abort_unless(auth()->user()->type==='admin' || auth()->user()->create_payment,403);
        $id = $request->input('id');
        $documentId = IntegerTransport::positiveKey($request->input('document_id'));
        if ($documentId === null) FiscalAmounts::error('document_id', 'Seleccione un comprobante válido.');

        $data = DB::connection('tenant')->transaction(function () use ($documentId, $request) {

            $document = Document::findOrFail($documentId);
            DocumentFiscalController::authorizeDocument($document);
            $record = \App\Services\Fiscal\FiscalDocumentPersistence::payment($document, $request->all());
            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            if (($record->global_payment?->report_context['version'] ?? null) === 2) {
                if ($record->wasRecentlyCreated) $this->saveFiles($record,$request,'documents');
                $this->createCashDocumentPayment($record,true);
            } elseif (!$record->global_payment && $request->filled('payment_destination_id')) {
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
                $this->createGlobalPayment($record, $request->all());
                $this->saveFiles($record, $request, 'documents');
                $this->createCashDocumentPayment($record,true);
            }
            return $record;
        });

        $adjustment = \App\Models\Tenant\DocumentTax::where('document_payment_id',$data->id)->where('document_id','!=',$data->document_id)->first();
        $adjustmentDocument = $adjustment ? Document::findOrFail($adjustment->document_id) : null;
        if ($adjustmentDocument && !\App\Services\Fiscal\HkaIgtfNote::applies($adjustmentDocument) && !$adjustmentDocument->isVoidedOrRejected()) (new \App\CoreFacturalo\Facturalo())->createPdf($adjustmentDocument,'debit','a4');
        $document_balance = (object)$this->document($documentId);

        if (\App\Models\Tenant\Document::findOrFail($documentId)->exactBalance()->isLessThanOrEqualTo(0)) {

            $credit = CashDocumentCredit::where([
                ['status', 'PENDING'],
                ['document_id', $documentId]
            ])->first();

            if ($credit) {

                $cash = Cash::where([
                    ['user_id', auth()->user()->id],
                    ['state', true],
                ])->first();

                $credit->status = 'PROCESSED';
                $credit->cash_id_processed = optional($cash)->id;
                $credit->save();

                // $req = [
                //     'document_id' => $request->document_id,
                //     'sale_note_id' => null
                // ];

                // $cash->cash_documents()->updateOrCreate($req);

            }

        }

        return [
            'success' => true,
            'message' => ($id) ? 'Pago editado con éxito' : 'Pago registrado con éxito',
            'id' => $data->id,
            'igtf_adjustment' => $adjustmentDocument ? ['id'=>$adjustmentDocument->id,'number'=>$adjustmentDocument->number_full,'external_id'=>$adjustmentDocument->external_id,'fiscal_emission'=>\App\Services\Fiscal\DocumentEmissionView::forDocument($adjustmentDocument)] : null,
        ];
    }


    public function destroy($id, \Illuminate\Http\Request $request)
    {
        abort_unless(auth()->user()->type==='admin' || auth()->user()->delete_payment,403);
        $item = DocumentPayment::findOrFail($this->routeKey($id));
        DocumentFiscalController::authorizeDocument($item->document);
        \App\Services\Fiscal\FiscalDocumentPersistence::reverse($item, $request->input('reason', 'Reversión solicitada por el operador'));

        return [
            'success' => true,
            'message' => 'Pago revertido con éxito'
        ];
    }

    public function initialize_balance()
    {

        DB::connection('tenant')->transaction(function () {

            $documents = Document::get();

            foreach ($documents as $document) {

                if ($document->exactBalance()->isLessThanOrEqualTo(0)) {

                    $document->total_canceled = true;
                    $document->update();

                } else {

                    $document->total_canceled = false;
                    $document->update();
                }

            }

        });

        return [
            'success' => true,
            'message' => 'Acción realizada con éxito'
        ];
    }

    public function report($start, $end, $type = 'pdf')
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        $documents = DocumentPayment::with(['document','global_payment'])->whereBetween('date_of_payment', [$start, $end])->get();
        $records = $documents->map(fn($row)=>\App\Services\Payments\DocumentPaymentReport::row($row));
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########

        if ($type == 'pdf') {
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            $pdf = PDF::loadView('tenant.document_payments.report', compact("records"))->setPaper('a4', 'landscape');
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########

            $filename = "Reporte_Pagos";

            return $pdf->stream($filename . '.pdf');
        } elseif ($type == 'excel') {
            $filename = "Reporte_Pagos";

            // $pdf = PDF::loadView('tenant.document_payments.report', compact("records"))->download($filename.'.xlsx');

            // return $pdf->stream($filename.'.xlsx');

            return (new DocumentPaymentExport)
                ->records($records)
                ->download($filename . Carbon::now() . '.xlsx');
        }

    }

}
