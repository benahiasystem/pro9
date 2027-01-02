<?php

namespace Tests\Unit;

use Illuminate\Http\Request;
use Modules\Payment\Http\Controllers\PaymentLinkController;
use Tests\TestCase;

final class PaymentLinkPublicConfirmationAvailabilityTest extends TestCase
{
    public function test_public_visitor_cannot_authorize_a_local_payment_with_request_fields(): void
    {
        config(['venezuela.currency.id' => 'VES']);
        $request = Request::create('http://benahia.localhost/pagos/example/confirmar', 'POST', [
            'paid' => true,
            'qa_link_approval' => ['uuid' => 'example', 'expires' => time() + 180],
        ]);
        $request->setLaravelSession(app('session.store'));

        $response = (new PaymentLinkController())->publicConfirmPayment($request, 'example');

        self::assertFalse($response['success']);
        self::assertFalse($request->session()->has('qa_link_approval'));
    }

    public function test_public_confirmation_rejects_client_paid_flag_when_ves_checkout_is_unavailable(): void
    {
        config(['venezuela.currency.id' => 'VES']);

        $response = (new PaymentLinkController())->publicConfirmPayment(
            Request::create('/', 'POST', ['paid' => true]),
            'non-existent-qa-link'
        );

        self::assertFalse($response['success']);
        self::assertSame('Las pasarelas configuradas no admiten cobros en bolívares.', $response['message']);
    }
}
