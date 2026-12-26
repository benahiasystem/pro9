<?php
namespace Tests\Unit;

use App\Services\ExchangeRates\{SalesBalance, SalesExchangeRateService};
use App\Support\Exact\Decimal;
use Illuminate\Support\Facades\{DB, Http, Schema};
use Illuminate\Validation\ValidationException;
use Carbon\Carbon;
use Tests\TestCase;

class SalesExchangeRateTest extends TestCase
{
    private SalesExchangeRateService $rates;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-24 10:00:00', 'America/Caracas'));
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>''],
            'services.bcv'=>['url'=>'http://rates.test','token'=>str_repeat('ab',32)]]);
        DB::purge('tenant');
        DB::setDefaultConnection('tenant');
        foreach (['configurations','users','documents','sale_notes','quotations'] as $table) {
            Schema::create($table, fn($t) => $t->id());
            DB::table($table)->insert(['id'=>1]);
        }
        (require database_path('migrations/tenant/2026_12_24_140000_add_sales_exchange_rates.php'))->up();
        $this->rates = app(SalesExchangeRateService::class);
        Http::swap(new \Illuminate\Http\Client\Factory());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        DB::purge('tenant');
        parent::tearDown();
    }

    public function test_dollar_euro_and_contingency_are_separate(): void
    {
        Http::fake(['*'=>Http::sequence()->push(['dolar'=>'100.12345678','euro'=>'120'])
            ->pushStatus(503)->push(['euro'=>'130'])->pushStatus(503)]);
        $day='2026-12-24';
        self::assertNull($this->rates->view()['updated_at']);
        self::assertSame('100.12345678',$this->rates->resolve($day)['rate']);
        self::assertSame('2026-12-24T10:00:00-04:00',$this->rates->view()['updated_at']);
        $this->rates->configure('bcv_eur',null,0,1);
        self::assertTrue($this->rates->resolve($day)['needs_temporary']);
        $this->rates->configure('bcv_eur','119,25',1,1,true);
        self::assertSame('temporary',$this->rates->resolve($day)['source']);
        Carbon::setTestNow(now()->addSeconds(31));
        self::assertSame('130.00000000',$this->rates->resolve($day)['rate']);
        Carbon::setTestNow(now()->addDay());
        $last=$this->rates->resolve('2026-12-25');
        self::assertTrue($last['warning']);
        self::assertSame($day,$last['date']);
        self::assertSame('bcv_eur_fallback',$last['source']);
        Http::assertSentCount(4);
    }

    public function test_preview_reads_only_the_selected_currency_without_reserving_or_changing_settings(): void
    {
        Http::fake(['*'=>Http::sequence()->push(['dolar'=>'100','euro'=>'130.12345678'])->pushStatus(503)]);
        $this->rates->configure('manual','120',0,1);
        $before=$this->rates->view();
        self::assertSame('130.12345678',$this->rates->preview('bcv_eur')['rate']);
        self::assertNull($this->rates->preview('bcv_usd')['rate']);
        self::assertSame($before,$this->rates->view());
        self::assertSame(1,DB::table('sales_exchange_rates')->count());
        self::assertSame(0,DB::table('sales_rate_claims')->count());
        self::assertNull(DB::table('configurations')->value('sales_rate_retry_at'));
    }

    public function test_one_use_claim_retains_rate_when_configuration_changes(): void
    {
        auth()->setUser((new \App\Models\Tenant\User())->forceFill(['id'=>1]));
        $this->rates->configure('manual','120',0,1);
        $rate=$this->rates->resolve('2026-12-24',1);
        $this->rates->configure('manual','130',1,1);
        $data=['date_of_issue'=>'2026-12-24','items'=>[[]],'sales_rate_claim_id'=>$rate['claim'],'exchange_rate_sale'=>'120'];
        self::assertSame($rate['claim'],$this->rates->apply($data));
        self::assertSame('120.00000000',$data['items'][0]['exchange_rate_sale']);
        self::assertSame('130.00000000',$this->rates->resolve('2026-12-24')['rate']);
        $this->expectException(ValidationException::class);
        $this->rates->apply($data);
    }

    public function test_tenant_change_does_not_expose_manual_rates_or_claims(): void
    {
        $this->rates->configure('manual','120',0,1);
        $claim=$this->rates->resolve('2026-12-24',1);
        DB::purge('tenant');
        foreach (['configurations','users','documents','sale_notes','quotations'] as $table) {
            Schema::connection('tenant')->create($table, fn($t) => $t->id());
            DB::table($table)->insert(['id'=>1]);
        }
        Schema::clearResolvedInstance('db.schema');
        (require database_path('migrations/tenant/2026_12_24_140000_add_sales_exchange_rates.php'))->up();
        self::assertSame('bcv_usd',$this->rates->view()['mode']);
        self::assertNull($this->rates->view()['rate']);
        self::assertFalse(DB::table('sales_rate_claims')->where('id',$claim['claim'])->exists());
    }

    public function test_temporary_permission_is_enforced_by_controller(): void
    {
        $request=\Illuminate\Http\Request::create('/sales-rates/temporary','POST',['value'=>'150']);
        $request->setUserResolver(fn() => (new \App\Models\Tenant\User())->forceFill([
            'id'=>2, 'type'=>'seller','permission_set_temporary_sales_rate'=>false]));
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        try {
            app(\App\Http\Controllers\Tenant\SalesExchangeRateController::class)->temporary($request);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame(403,$exception->getStatusCode());
            throw $exception;
        }
    }

    public function test_manual_change_conflict_preserves_first_value(): void
    {
        $this->rates->configure('manual','125.12345678',0,1);
        try {
            $this->rates->configure('manual','150',0,2);
            self::fail('Una versión anterior no debe sobrescribir la configuración.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            self::assertSame(409,$exception->getStatusCode());
        }
        self::assertSame('125.12345678',$this->rates->view()['rate']);
    }

    public function test_paid_share_is_not_repriced(): void
    {
        $price=['amount'=>'10','currency_type_id'=>'USD'];
        $allocation=new SalesBalance('1200','120',[['payment'=>'240','exchange_rate'=>'120'],['payment'=>'360','exchange_rate'=>'120']]);
        foreach (['130'=>'1250','110'=>'1150'] as $rate=>$total) {
            $result=$allocation->reprice($price,(string)$rate);
            self::assertTrue(Decimal::of($result['amount'])->isEqualTo($total));
            self::assertTrue(Decimal::of($result['sales_balance']['pending_usd'])->isEqualTo(5));
        }
        self::assertSame('VES',$allocation->reprice($price,'130')['currency_type_id']);
        self::assertTrue((new SalesBalance('1200','120',[['payment'=>'1200']]))->settled());
    }

    public function test_euro_reference_preserves_usd_and_historical_receipts(): void
    {
        Http::fake(['*'=>Http::response(['dolar'=>'100','euro'=>'120.12345678'])]);
        auth()->setUser((new \App\Models\Tenant\User())->forceFill(['id'=>1]));
        $this->rates->configure('bcv_eur',null,0,1);
        $rate=$this->rates->resolve('2026-12-24',1);
        $old=['source_quotation_payment_id'=>5,'exchange_rate'=>'90','original_amount'=>'2'];
        $usd=['amount'=>'10','currency_type_id'=>'USD'];
        $data=['date_of_issue'=>'2026-12-24','currency_type_id'=>'VES','items'=>[['price_input'=>$usd]],
            'sales_rate_claim_id'=>$rate['claim'],'exchange_rate_sale'=>'120.12345678',
            'payments'=>[$old,['currency_type_id'=>'USD','original_amount'=>'8']]];
        $this->rates->apply($data);
        self::assertSame($usd,$data['items'][0]['price_input']);
        self::assertSame($old,$data['payments'][0]);
        self::assertSame('8',$data['payments'][1]['original_amount']);
        self::assertSame('120.12345678',$data['payments'][1]['exchange_rate']);
        self::assertSame('bcv_eur',$data['exchange_rate_source']);
    }

    public function test_failed_reservation_checks_do_not_consume_the_valid_claim(): void
    {
        $this->rates->configure('manual','100',0,1);
        $claim=$this->rates->resolve('2026-12-24',1)['claim'];
        $valid=['date_of_issue'=>'2026-12-24','items'=>[[]],'sales_rate_claim_id'=>$claim,
            'exchange_rate_sale'=>'100','currency_type_id'=>'VES'];
        foreach ([[2,[]],[1,['date_of_issue'=>'2026-12-23']],[1,['exchange_rate_sale'=>'99']],
            [1,['payments'=>[['currency_type_id'=>'USD','exchange_rate'=>'80']]]]] as [$id,$changes]) {
            auth()->setUser((new \App\Models\Tenant\User())->forceFill(['id'=>$id]));
            $data=$changes+$valid;
            try {
                $this->rates->apply($data);
                self::fail('Se aceptó una reserva incompatible.');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('exchange_rate_sale',$e->errors());
            }
        }
        self::assertSame($claim,$this->rates->apply($valid));
    }

    public function test_invalid_manual_values_leave_configuration_and_history_intact(): void
    {
        foreach ([null,'','0','-1','12.123456789','10000000000','abc'] as $value) {
            try {
                $this->rates->configure('manual',$value,0,1);
                self::fail('Se aceptó un valor inválido.');
            } catch (ValidationException $e) {
                self::assertSame(0,$this->rates->view()['version']);
                self::assertSame('bcv_usd',$this->rates->view()['mode']);
            }
        }
        self::assertSame(0,DB::table('sales_exchange_rates')->count());
    }

    public function test_authorized_seller_can_set_only_one_temporary_rate_until_recovery(): void
    {
        Http::fake(['*'=>Http::sequence()->pushStatus(503)->push(['dolar'=>'115'])]);
        $request=\Illuminate\Http\Request::create('/sales-rates/temporary','POST',[
            'mode'=>'bcv_usd','version'=>0,'value'=>'111,25']);
        $request->setUserResolver(fn() => (new \App\Models\Tenant\User())->forceFill([
            'id'=>2,'type'=>'seller','permission_set_temporary_sales_rate'=>true]));
        $controller=app(\App\Http\Controllers\Tenant\SalesExchangeRateController::class);
        self::assertTrue($this->rates->resolve('2026-12-24')['needs_temporary']);
        self::assertSame('111.25000000',$controller->temporary($request)['rate']);
        try {
            $controller->temporary($request);
            self::fail('Se permitió reemplazar la contingencia.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            self::assertSame(409,$e->getStatusCode());
        }
        Carbon::setTestNow(now()->addSeconds(31));
        $result=$this->rates->resolve('2026-12-24');
        self::assertFalse($result['warning']);
        self::assertSame('115.00000000',$result['rate']);
        self::assertSame('bcv_usd',$result['source']);
    }

    public function test_legacy_fallback_uses_only_unmodified_dollars_and_warns(): void
    {
        Schema::create('exchange_rates', function ($t) {
            $t->date('date');
            $t->date('date_original');
            $t->decimal('sale',18,8);
            $t->decimal('sale_original',18,8);
        });
        foreach (['22'=>'110','23'=>'999','25'=>'110'] as $day=>$rate) {
            DB::table('exchange_rates')->insert(['date'=>"2026-12-$day",'date_original'=>"2026-12-$day",
                'sale_original'=>'110','sale'=>$rate]);
        }
        Http::fake(['*'=>Http::response([],503)]);
        $fallback=$this->rates->resolve('2026-12-24',1);
        self::assertSame('110.00000000',$fallback['rate']);
        self::assertSame('2026-12-22',$fallback['date']);
        self::assertSame('bcv_usd_fallback',$fallback['source']);
        self::assertTrue($fallback['warning']);
        $this->rates->configure('bcv_eur',null,0,1);
        self::assertTrue($this->rates->resolve('2026-12-24')['needs_temporary']);
    }

    public function test_original_dollars_survive_rounding_of_the_local_receipt(): void
    {
        $receipt=['currency_type_id'=>'USD','original_amount'=>'1','payment'=>'120.01','exchange_rate'=>'120.006'];
        $balance=new SalesBalance('240.012','120.006',[$receipt]);
        $result=$balance->reprice(['currency_type_id'=>'USD','amount'=>'2'],'300');
        self::assertTrue(Decimal::of($result['amount'])->isEqualTo('420.01'));
        self::assertTrue(Decimal::of($result['sales_balance']['pending_usd'])->isEqualTo('1'));
        self::assertTrue((new SalesBalance('120.006','120.006',[$receipt]))->settled());
    }
}
