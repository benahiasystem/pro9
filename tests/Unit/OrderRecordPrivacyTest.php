<?php

namespace Tests\Unit;

use App\Models\Tenant\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Modules\Order\Http\Resources\OrderFormResource;
use Modules\Order\Http\Resources\OrderNoteResource;
use Modules\Order\Models\OrderForm;
use Modules\Order\Models\OrderNote;
use Tests\TestCase;

class OrderRecordPrivacyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.tenant' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
    }

    public function test_order_note_record_only_serializes_public_user_fields(): void
    {
        $user = new User();
        $user->forceFill([
            'id' => 41,
            'name' => 'Vendedor QA',
            'type' => 'seller',
            'email' => 'private@example.test',
            'password' => 'sensitive-password-hash',
            'api_token' => 'sensitive-api-token',
        ]);

        $orderNote = new OrderNote();
        $orderNote->forceFill([
            'id' => 73,
            'user_id' => 41,
            'external_id' => 'qa-order-note-record',
            'prefix' => 'PD',
            'date_of_issue' => Carbon::parse('2026-12-30'),
            'total' => '10.00',
        ]);
        $orderNote->setRelation('user', $user);

        $payload = (new OrderNoteResource($orderNote))->resolve(Request::create('/order-notes/record/73'));
        $serializedUser = $payload['order_note']['user'];

        self::assertSame(['id', 'name', 'type'], array_keys($serializedUser));
        self::assertSame(41, $serializedUser['id']);
        self::assertSame('Vendedor QA', $serializedUser['name']);
        self::assertArrayNotHasKey('password', $payload['order_note']['user']);
        self::assertArrayNotHasKey('api_token', $payload['order_note']['user']);
        self::assertArrayNotHasKey('email', $payload['order_note']['user']);
    }

    public function test_order_form_record_only_serializes_public_user_fields(): void
    {
        $user = new User();
        $user->forceFill([
            'id' => 42,
            'name' => 'Despachador QA',
            'type' => 'seller',
            'email' => 'private@example.test',
            'password' => 'sensitive-password-hash',
            'api_token' => 'sensitive-api-token',
        ]);

        $orderForm = new OrderForm();
        $orderForm->forceFill([
            'id' => 74,
            'user_id' => 42,
            'external_id' => 'qa-order-form-record',
            'prefix' => 'OP',
            'date_of_issue' => Carbon::parse('2026-12-30'),
            'customer' => ['email' => 'customer@example.test'],
        ]);
        $orderForm->setRelation('user', $user);
        $orderForm->setRelation('person', null);

        $payload = (new OrderFormResource($orderForm))->resolve(Request::create('/order-forms/record/74'));
        $serializedUser = $payload['order_form']['user'];

        self::assertSame(['id', 'name', 'type'], array_keys($serializedUser));
        self::assertSame(42, $serializedUser['id']);
        self::assertArrayNotHasKey('password', $payload['order_form']['user']);
        self::assertArrayNotHasKey('api_token', $payload['order_form']['user']);
        self::assertArrayNotHasKey('email', $payload['order_form']['user']);
    }

    public function test_user_model_hides_authentication_secrets_from_array_serialization(): void
    {
        $user = new User();
        $user->forceFill([
            'name' => 'Vendedor QA',
            'password' => 'sensitive-password-hash',
            'api_token' => 'sensitive-api-token',
        ]);

        $serializedUser = $user->toArray();

        self::assertArrayNotHasKey('password', $serializedUser);
        self::assertArrayNotHasKey('api_token', $serializedUser);
    }
}
