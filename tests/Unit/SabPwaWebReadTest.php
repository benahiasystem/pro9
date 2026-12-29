<?php

namespace Tests\Unit;

use App\Http\Middleware\SabPwaPages;
use App\Models\Tenant\User;
use Illuminate\Http\Request;
use Mockery;
use PHPUnit\Framework\TestCase;

final class SabPwaWebReadTest extends TestCase
{
    use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;

    private const GRANTS = ['purchases', 'finance', 'finance.cash', 'documents', 'items.items',
        'establishments.users', 'configuration.configuration_advance', 'guia.dispatches'];

    private function actor(bool $admin, array $levels = []): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('isAdmin')->andReturn($admin);
        $user->shouldReceive('getAttribute')->with('establishment_id')->andReturn(4);
        $user->shouldReceive('searchLevel')->andReturnUsing(fn ($level) => in_array($level, $levels, true));
        return $user;
    }

    public function test_web_navigation_keeps_exact_paths_methods_and_current_levels(): void
    {
        $admin = $this->actor(true, ['summary_voided', 'document_contingengy']);
        $seller = $this->actor(false, ['summary_voided', 'document_contingengy']);
        foreach (['bank_loan', 'bank_loan/create', 'claims', 'configurations/webhooks', 'contingencies',
            'contingencies/create', 'digemid', 'item-production', 'lista', 'live-app', 'order-forms/create',
            'restaurant/cash/pos', 'voided'] as $path) {
            $get = Request::create('/'.$path);
            self::assertTrue(SabPwaPages::webRead($get, $admin, self::GRANTS), $path);
            self::assertFalse(SabPwaPages::webRead($get, $seller, self::GRANTS), $path);
            self::assertFalse(SabPwaPages::webRead(Request::create('/'.$path, 'POST'), $admin, self::GRANTS), $path);
        }
        $revoked = $this->actor(true);
        foreach (['voided', 'contingencies', 'contingencies/create', 'voided/records'] as $path) {
            self::assertFalse(SabPwaPages::webRead(Request::create('/'.$path), $revoked, self::GRANTS));
        }
    }

    public function test_list_access_never_grants_a_document_or_a_write(): void
    {
        $admin = $this->actor(true);
        foreach (['configurations/webhooks/records', 'order-forms/tables'] as $path) {
            self::assertTrue(SabPwaPages::webRead(Request::create('/'.$path, 'POST'), $admin, self::GRANTS));
        }
        foreach (['GET bank_loan/create/1', 'GET bank_loan/record/1', 'GET order-forms', 'GET order-forms/create/1',
            'GET restaurant/cash', 'GET claims/1', 'POST claims/1/update', 'GET configurations/webhooks/record/1',
            'POST configurations/webhooks/store', 'DELETE configurations/webhooks/destroy/1', 'POST order-forms',
            'GET voided/1/voided', 'GET restaurant/cash/records/1'] as $action) {
            [$method, $path] = explode(' ', $action);
            self::assertFalse(SabPwaPages::webRead(Request::create('/'.$path, $method), $admin, self::GRANTS), $action);
        }
        self::assertFalse(SabPwaPages::webRead(Request::create('/bank_loan'), $admin, ['finance']));
        self::assertFalse(SabPwaPages::webRead(Request::create('/configurations/webhooks/records', 'POST'), $admin, ['dashboard']));
        self::assertFalse(SabPwaPages::webRead(Request::create('/claims/records'), $admin, ['establishments.users']));
        self::assertFalse(SabPwaPages::webRead(Request::create('/live-app'), $admin, []));
    }
}
