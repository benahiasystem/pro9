<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Models\System\Configuration;
use App\Models\System\PaymentOrder;
// ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########
use App\Support\Venezuela\Localization;
// ######## FIN MIGRACIÓN MONEDA VENEZUELA ########
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Modules\Payment\Traits\IzipayTrait;

class PaymentOrderPublicController extends Controller
{
    use IzipayTrait;

    public function show(string $uuid)
    {
        $order = $this->resolveOrder($uuid);

        return view('system.payment.show', [
            'order' => [
                'uuid' => $order->uuid,
                'order' => $order->order,
                'amount' => $order->amount,
                'date_of_due' => $order->date_of_due ? Carbon::parse($order->date_of_due)->isoFormat('D [de] MMMM [de] YYYY') : null,
                'description' => $order->description ?? 'Pago de servicio',
                'state' => $order->order_state ? $order->order_state->name : null,
                'state_id' => $order->order_state_id,
                'is_paid' => (int) $order->order_state_id === 2,
            ],
            'client' => [
                'name' => optional($order->client)->name,
                'number' => optional($order->client)->number,
                'email' => optional($order->client)->email,
            ],
        ]);
    }

    public function success(string $uuid)
    {
        $order = $this->resolveOrder($uuid);

        return view('system.payment.success', [
            'order_number' => $order->order,
            'amount' => $order->amount,
            'client_email' => optional($order->client)->email,
            'is_autoregistro' => $order->created_by === 'Autoregistro',
        ]);
    }

    public function enabledCheckout(string $uuid)
    {
        $this->resolveOrder($uuid);

        // ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########
        if (Localization::nationalCurrencyId() === 'VES') {
            return [
                'checkout' => null,
                'message' => 'Las pasarelas configuradas no admiten cobros en bolívares.',
            ];
        }
        // ######## FIN MIGRACIÓN MONEDA VENEZUELA ########

        $config = Configuration::select('enabled_izipay')->first();

        $checkout = null;
        if ($config && $config->enabled_izipay) {
            $checkout = 'izipay';
        }

        return [
            'checkout' => $checkout,
        ];
    }

    public function izipayRecord(string $uuid)
    {
        $this->resolveOrder($uuid);

        $config = Configuration::select('publickey_izipay')->first();

        return [
            'publickey_izipay' => $config->publickey_izipay ?? null,
        ];
    }

    public function izipayPayment(string $uuid, Request $request)
    {
        // ######## INICIO CALCULOS EXACTOS SAB ########
        \App\Support\Exact\CheckoutAvailability::assertAvailable();
        // ######## FIN CALCULOS EXACTOS SAB ########
        $order = $this->resolveOrder($uuid);
        $this->ensureNotPaid($order);

        $validated = $request->validate([
            'amount' => 'required|numeric',
            'currency' => 'required|string',
            'orderId' => 'nullable|string',
            'customer.email' => 'nullable|email',
            'customer.billingDetails.firstName' => 'nullable|string',
            'customer.billingDetails.lastName' => 'nullable|string',
            'customer.billingDetails.phoneNumber' => 'nullable',
        ]);

        // ######## INICIO MIGRACIÓN MONEDA VENEZUELA ########
        if (Localization::isNationalCurrency($validated['currency'])) {
            return [
                'success' => false,
                'formToken' => null,
                'message' => 'Izipay no está habilitado para cobros en bolívares.',
            ];
        }
        // ######## FIN MIGRACIÓN MONEDA VENEZUELA ########

        $credentials = Configuration::accessIzipay();
        $result = $this->createPayment($credentials, $validated, $error);

        return [
            'success' => $result ? true : false,
            'formToken' => $result,
            'message' => $error,
        ];
    }

    public function izipayTransaction(string $uuid, Request $request)
    {
        // ######## INICIO CALCULOS EXACTOS SAB ########
        \App\Support\Exact\CheckoutAvailability::assertAvailable();
        // ######## FIN CALCULOS EXACTOS SAB ########
        $order = $this->resolveOrder($uuid);

        $transactionUuid = $request->validate([
            'uuid' => 'required|string',
        ])['uuid'];

        $credentials = Configuration::accessIzipay();
        $result = $this->getTransaction($credentials, $transactionUuid, $error);
        $paid = isset($result['answer']['status']) && $result['answer']['status'] === 'PAID';

        if ($paid) {
            $this->markOrderAsPaid($order);
        }

        return [
            'success' => is_null($error),
            'paid' => $paid,
            'result' => $result,
            'message' => $error,
            'redirect' => $paid ? route('payment.public.success', ['uuid' => $order->uuid]) : null,
        ];
    }

    private function resolveOrder(string $uuid): PaymentOrder
    {
        return PaymentOrder::with(['client', 'order_state'])
            ->where('uuid', $uuid)
            ->firstOrFail();
    }

    private function ensureNotPaid(PaymentOrder $order): void
    {
        if ((int) $order->order_state_id === 2) {
            abort(response()->json([
                'success' => false,
                'paid' => true,
                'user_message' => 'Esta orden ya fue pagada.',
            ], 409));
        }
    }

    private function markOrderAsPaid(PaymentOrder $order): void
    {
        $order->order_state_id = 2;
        $order->date_of_payment = now();
        $order->save();
    }
}
