<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Encryption\Encrypter;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Auth\SessionGuard;
use PHPUnit\Framework\Assert;

/** Only used by the disposable BrowserFreeFormFixtureTest database and loopback server. */
final class SabModuleHttpChecks
{
    public static function seed(Connection $db): void
    {
        Assert::assertMatchesRegularExpression('/^sab_fiscal_test_[a-f0-9]{12}$/D', $db->getDatabaseName());
        Assert::assertSame('postgres', $db->getConfig('host'));
        Assert::assertSame(1, $db->table('users')->where('email', 'qa-forma-libre@example.test')->value('id'));
        Assert::assertSame(1, $db->table('quotations')->count());
        $db->unprepared(file_get_contents(__DIR__.'/../Fixtures/PostgreSQL/sab_modules.sql'));
    }

    public static function run(string $address, string $storage): void
    {
        Assert::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D', $address);
        $key = str_repeat('k', 32);
        $cookies = [];
        foreach (['web' => 1, 'ecommerce' => 2, 'seller' => 2] as $role => $user) {
            $guard = $role === 'seller' ? 'web' : $role;
            $id = bin2hex(random_bytes(20));
            file_put_contents($storage.'/framework/sessions/'.$id, serialize([
                '_token' => bin2hex(random_bytes(20)),
                'login_'.$guard.'_'.sha1(SessionGuard::class) => $user,
            ]));
            $cookies[$role] = rawurlencode((new Encrypter($key, 'AES-256-CBC'))->encrypt(
                CookieValuePrefix::create('sab_exact_http_session', $key).$id, false));
        }
        if (getenv('SAB_MODULE_BROWSER') === '1') {
            $cookies['client'] = $cookies['ecommerce'];
            $cookies['guest'] = '';
            file_put_contents($storage.'/browser-cookies.json', json_encode($cookies, JSON_THROW_ON_ERROR));
            chmod($storage.'/browser-cookies.json', 0600);
        }
        $get = static function (string $path, int $status, string $guard = 'web', ?string $target = null)
            use ($address, $cookies): string {
            $headers = ['Host: qa-forma-libre.localhost', 'Accept: text/html'];
            if (isset($cookies[$guard])) {
                $headers[] = 'Cookie: sab_exact_http_session='.$cookies[$guard];
            }
            $context = stream_context_create(['http' => ['header' => $headers, 'timeout' => 35,
                'ignore_errors' => true, 'follow_location' => 0]]);
            $body = file_get_contents('http://'.$address.$path, false, $context);
            Assert::assertStringContainsString(" $status ", $http_response_header[0] ?? '', $path);
            if ($target !== null) {
                Assert::assertContains('Location: http://qa-forma-libre.localhost'.$target, $http_response_header, $path);
            }
            return $body;
        };
        foreach (['/ecommerce/pay_cart', '/ecommerce/items', '/restaurant/cart',
            '/restaurant/item/2/mock-producto-venezuela', '/ecommerce/item/2/mock-producto-venezuela',
            '/ecommerce/thanks/11111111-1111-4111-8111-111111111111', '/search', '/buscar',
            '/full-suscription/pending-payments/order/QA0001', '/pagos/22222222-2222-4222-8222-222222222222/01/1'] as $path) {
            $get($path, 200, 'guest');
        }
        foreach (['account', 'document_list', 'order_list', 'quotation_list'] as $page) {
            $get('/ecommerce/'.$page, 302, 'guest');
            $get('/ecommerce/'.$page, 200, 'ecommerce');
        }
        $orders = json_decode($get('/ecommerce/orders', 200, 'ecommerce'), true, 512, JSON_THROW_ON_ERROR);
        Assert::assertSame(['11111111-1111-4111-8111-111111111111'], array_column($orders['data'], 'external_id'));
        $get('/restaurant/cart', 200, 'ecommerce');
        foreach (['/reports/document-hotels', '/reports/report_hotels', '/order-notes/edit/1',
            '/purchase-orders/generate/1', '/dispatches/create_new/quotation/1', '/purchases/edit/1',
            '/charge_discounts', '/charge_discounts/records/discount', '/charge_discounts/tables/charge', '/multi-users/records', '/documents/note/1'] as $path) {
            $get($path, 200);
        }
        foreach (['/qrapi/configuration' => 'qr_api_enable_ws', '/qrchat/configuration' => 'qrchat_enable',
            '/cuenta/payment_records' => 'pays', '/inventory/records?column=description' => 'data', '/bank_loan/tables' => 'establishment',
            '/charge_discounts/records/charge' => 'data', '/order-forms/records?column=id' => 'data',
            '/retentions/records?column=number&value=QA' => 'data',
            '/order-notes/records?column=id' => 'data', '/orders/records?column=id' => 'data'] as $path => $field) {
            Assert::assertArrayHasKey($field, json_decode($get($path, 200), true, 512, JSON_THROW_ON_ERROR), $path);
        }
        Assert::assertArrayHasKey('data', json_decode($get('/order-forms/records', 200), true, 512, JSON_THROW_ON_ERROR));
        Assert::assertArrayHasKey('data', json_decode($get('/retentions/records', 200), true, 512, JSON_THROW_ON_ERROR));
        $tables = json_decode($get('/mill-production/item/tables', 200), true, 512, JSON_THROW_ON_ERROR);
        Assert::assertSame([2], array_column($tables['items'], 'id'));
        Assert::assertStringContainsString('Ingresando a Mozo', $get('/mozo/directo', 200));
        $deliveryForm = $get('/order-forms/dispatch-create/1', 200);
        Assert::assertStringContainsString('MOCK-PRODUCTO', $deliveryForm);
        Assert::assertStringContainsString('"reference_order_form_id":1', $deliveryForm);
        Assert::assertStringContainsString('"total_weight":"1.000000000000"', $deliveryForm);
        Assert::assertStringContainsString('"packages_number":1', $deliveryForm);
        Assert::assertStringContainsString('http://qa-central.localhost/pago/', $get('/guest-register/pending-payment', 200));
        $get('/order-forms/dispatch-create/1', 403, 'seller');
        $get('/charge_discounts/records/discount', 403, 'seller');
        foreach (['', '/99999', '/invalid'] as $suffix) {
            $get('/order-forms/dispatch-create'.$suffix, 404);
        }
        foreach (['/cash/create' => '/cash', '/establishments/create' => '/establishments',
            '/series/create' => '/establishments', '/bank_accounts' => '/list-bank-accounts',
            '/bank_accounts/create' => '/list-bank-accounts', '/configurations/create' => '/advanced',
            '/charge_discounts/create' => '/charge_discounts', '/ecommerce/discount-coupons' => '/ecommerce/configuration#discount-coupons',
            '/template' => '/advanced'] as $legacy => $target) {
            $get($legacy, 302, 'web', $target);
            $get(explode('#', $target)[0], 200);
        }
    }
}
