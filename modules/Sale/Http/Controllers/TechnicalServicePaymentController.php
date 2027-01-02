<?php
namespace Modules\Sale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Cash;
use App\Models\Tenant\CashDocument;
use Modules\Sale\Http\Requests\TechnicalServicePaymentRequest;
use Modules\Sale\Http\Resources\TechnicalServicePaymentCollection;
use App\Models\Tenant\PaymentMethodType;
use Modules\Sale\Models\TechnicalService;
use Modules\Finance\Traits\FinanceTrait;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use App\Services\Payments\TechnicalServiceReconciliation;
use Modules\Sale\Models\TechnicalServicePayment;

class TechnicalServicePaymentController extends Controller
{

    use FinanceTrait;

    public function records($technical_service_id)
    {
        $records = TechnicalServicePayment::where('technical_service_id', $technical_service_id)->get();

        return new TechnicalServicePaymentCollection($records);
    }

    public function tables()
    {
        return [
            'payment_method_types' => PaymentMethodType::getActiveReceiptMethods(),
            'payment_destinations' => $this->getPaymentDestinations()
        ];
    }


    public function document($technical_service_id)
    {
        // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
        return \App\Support\Exact\ReadSnapshot::run(DB::connection('tenant'), function () use ($technical_service_id) {
        $record = TechnicalService::withoutEagerLoads()->whereTypeUser()->findOrFail($technical_service_id);
        $totals = \App\Services\Payments\AppliedReceiptBalance::transport(\App\Services\Payments\AppliedReceiptBalance::values($record, true));
        $isConverted = \App\Models\Tenant\Document::withoutEagerLoads()->where('technical_service_id', $record->id)->exists()
            || \App\Models\Tenant\SaleNote::withoutEagerLoads()->where('technical_service_id', $record->id)->exists();
        return [
            'number_full' => $record->number_full,
            'is_converted' => $isConverted,
            'reconciliation' => $isConverted ? TechnicalServiceReconciliation::summary($record) : null,
            // ######## INICIO CLASIFICACION DE COBROS Y CAJA ########
            'currency_type_id' => $record->currency_type_id,
            'exchange_rate_sale' => $record->exchange_rate_sale,
            // ######## FIN CLASIFICACION DE COBROS Y CAJA ########
        ] + $totals;
        });
        // ######## FIN MONEDA DEL MEDIO DE COBRO ########
    }


    public function reconcile(Request $request, $record)
    {
        abort_unless($request->user()->isAdmin(), 403);
        $validated = $request->validate(['amount' => 'required|string']);
        TechnicalServiceReconciliation::apply((int) $record, $validated['amount'], $request->user()->id);
        return ['success' => true, 'message' => 'Recibos conciliados sin nuevos movimientos de caja.'];
    }

    public function store(TechnicalServicePaymentRequest $request)
    {
        $id = $request->input('id');

        DB::connection('tenant')->transaction(function () use ($id, $request) {

            $record = TechnicalServicePayment::query()->firstOrNew(['id' => $id]);
            // ######## INICIO MONEDA DEL MEDIO DE COBRO ########
            $input = $request->only(['technical_service_id', 'date_of_payment', 'payment_method_type_id', 'reference', 'change', 'payment']);
            $serviceId = $record->exists ? $record->technical_service_id : ($input['technical_service_id'] ?? null);
            $service = TechnicalService::withoutEagerLoads()->lockForUpdate()->findOrFail($serviceId);
            if ($record->exists && (string) ($input['technical_service_id'] ?? $service->id) !== (string) $service->id) {
                \App\Services\Payments\Classification::error('technical_service_id', 'El cobro no se puede mover a otro servicio técnico.');
            }
            if ($record->exists) \App\Services\Payments\CommercialSourceReceipt::assertUnused($record, 'technical_service');
            \App\Services\Payments\TechnicalServiceReceiptsRequired::assertNotConverted($service);
            if (!$record->exists) {
                $values = \App\Services\Payments\ReceiptAmounts::forMethod($input['payment_method_type_id'] ?? null, $service->currency_type_id, $service->exchange_rate_sale, $request->all());
                \App\Services\Payments\AppliedReceiptBalance::assertFits(\App\Services\Payments\AppliedReceiptBalance::values($service, true, true), $values);
                $record->fill(array_replace($input, $values));
                $record->calculation_snapshot = $values['calculation_snapshot'];
            } else {
                \App\Services\Payments\ExistingReceipts::assertCurrencyFields($record, $request->all());
                $record->fill($input);
            }
            // ######## FIN MONEDA DEL MEDIO DE COBRO ########
            $record->save();
            $this->createGlobalPayment($record, $request->all());
        });

        return [
            'success' => true,
            'message' => ($id)?'Pago editado con éxito':'Pago registrado con éxito'
        ];
    }


    public function destroy($id)
    {
        DB::connection('tenant')->transaction(function () use ($id) {
            $serviceId = TechnicalServicePayment::withoutEagerLoads()->findOrFail($id)->technical_service_id;
            $service = TechnicalService::withoutEagerLoads()->lockForUpdate()->findOrFail($serviceId);
            $payment = TechnicalServicePayment::withoutEagerLoads()->lockForUpdate()->findOrFail($id);
            \App\Services\Payments\CommercialSourceReceipt::assertUnused($payment, 'technical_service');
            \App\Services\Payments\TechnicalServiceReceiptsRequired::assertNotConverted($service);
            $payment->delete();
        });

        return [
            'success' => true,
            'message' => 'Pago eliminado con éxito'
        ];
    }



}
