<?php
namespace Tests\Support;

use App\Models\Tenant\{Company, Person, Document, User};
use App\Services\Fiscal\{FiscalProfileService, FiscalDocumentPersistence, HkaEmission, HkaPdf, HkaIgtfNote, SpecialTaxpayerPolicy};
use App\Support\Exact\Decimal as D;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

trait SpePersistenceCases
{
    public function test_igtf_settings_and_invoice_preserve_eight_decimal_rate(): void
    {
        [$db, $app, $input] = $this->bootHkaFixture();
        \Tests\Support\FiscalTemporaryDatabases::useHistoricalSalesCurrencies($db);
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $company = Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode' => 'free_form'])->save();
        FiscalProfileService::store($company, SpeProfiles::profile());
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) {
                return validator($this->all(), $rules)->validate();
            });
        }
        $settings = new \App\Http\Controllers\Tenant\DocumentFiscalController();
        $setRate = static function (string $rate) use ($settings): array {
            return $settings->settingsStore(\Illuminate\Http\Request::create('/companies/igtf', 'POST', [
                'enabled' => true,
                'rate' => $rate,
            ]));
        };
        self::assertTrue($setRate('3.12345678')['success']);

        $input['currency_type_id'] = 'USD';
        $input['exchange_rate_sale'] = '10';
        $input['payments'] = [[
            'date_of_payment' => '2026-09-10', 'payment_method_type_id' => '10',
            'payment' => '232', 'original_amount' => '232', 'currency_type_id' => 'USD',
            'exchange_rate' => '10', 'payment_destination_id' => 'cash',
            'operation_key' => (string) Str::uuid(),
        ]];
        $document = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        $receipt = $document->payments()->whereNull('receipt_parent_id')->firstOrFail();
        self::assertSame('subject', $receipt->igtf_status);
        self::assertSame('7.25', \App\Support\Exact\Decimal::canonical($receipt->tax_amount));
        self::assertTrue(\App\Support\Exact\Decimal::of('7.2464197296')->isEqualTo(
            $receipt->exactValue('tax_exact')
        ));
        self::assertTrue($document->exactBalance()->isZero());
        self::assertSame('3.12345678', \App\Support\Exact\Decimal::canonical($settings->settings()['data']['rate']));
        $audit = $db->table('fiscal_configuration_audits')->latest('id')->first();
        $changed = json_decode($audit->changed_values, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('3.12345678', \App\Support\Exact\Decimal::canonical($changed['after']['igtf_rate']));

        $audits = $db->table('fiscal_configuration_audits')->count();
        foreach (['3.123456789', '0', '0.000000001', '100.00000001'] as $invalid) {
            try {
                $setRate($invalid);
                self::fail('La tasa inválida no debe guardarse.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('rate', $error->errors());
            }
        }
        self::assertSame($audits, $db->table('fiscal_configuration_audits')->count());
        self::assertSame('3.12345678', \App\Support\Exact\Decimal::canonical($company->fresh()->igtf_rate));
    }

    // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
    public function test_automatic_intermediation_matches_evaluation_quote_preview_and_initial_persistence(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        \Tests\Support\FiscalTemporaryDatabases::useHistoricalSalesCurrencies($db);
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form','igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $account=\App\Models\Tenant\BankAccount::create(['bank_id'=>$db->table('banks')->value('id'),
            'description'=>'Cobros USD','number'=>'AUTOMATIC-USD','currency_type_id'=>'USD','initial_balance'=>'0']);
        $db->table('payment_method_types')->where('id','13')->update(['bank_account_id'=>$account->id,'is_active'=>1]);
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        $input['currency_type_id']='USD';$input['exchange_rate_sale']='10';
        foreach (['10'=>['none','subject','6.96','cash'], '13'=>['financial_institution','not_applicable','0.00',$account->id]] as $method=>$expected) {
            [$intermediation,$status,$tax,$destination]=$expected;
            $row=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>(string)$method,'payment'=>'232',
                'currency_type_id'=>'USD','original_amount'=>'232','exchange_rate'=>'10','payment_destination_id'=>$destination,
                'operation_key'=>(string)Str::uuid()];
            $evaluation=(new \App\Http\Controllers\Tenant\FiscalProfileController())->evaluate(\Illuminate\Http\Request::create('/', 'POST',
                ['customer_id'=>$input['customer_id'],'date'=>'2026-09-10','currency_type_id'=>'USD','original_amount'=>'232','payment_method_type_id'=>(string)$method]))['data'];
            self::assertSame($intermediation,$evaluation['payment']['financial_intermediation']);
            self::assertSame($status,$evaluation['payment']['igtf_status']);self::assertFalse($evaluation['needs_intermediation']);
            $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())(\Illuminate\Http\Request::create('/', 'POST',
                ['currency_type_id'=>'USD','exchange_rate_sale'=>'10','principal_due'=>'232','payments'=>[$row]]))['data'];
            self::assertSame($tax,$quote['payments'][0]['tax_amount']);
            $preview=new Document(['currency_type_id'=>'USD','exchange_rate_sale'=>'10','total'=>'232','date_of_issue'=>'2026-09-10']);
            $preview->setRelation('payments',new \Illuminate\Database\Eloquent\Collection());
            (new \App\CoreFacturalo\Facturalo())->setPaymentsPreview($preview,[$row]);
            self::assertTrue(\App\Support\Exact\Decimal::of($tax)->isEqualTo($preview->payments->first()->tax_amount));
            $before=$db->table('global_payments')->count();
            $input['external_id']=(string)Str::uuid();$input['payments']=[$row];
            $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
            $receipt=$document->payments()->whereNull('receipt_parent_id')->firstOrFail();
            self::assertSame($intermediation,$receipt->fiscal_context['decision']['financial_intermediation']);
            self::assertSame($status,$receipt->igtf_status);self::assertTrue($document->exactBalance()->isZero());
            self::assertSame($before+1,$db->table('global_payments')->count());
            self::assertTrue(\App\Support\Exact\Decimal::of($tax)->isEqualTo($receipt->tax_amount));
            $frozen=$receipt->fiscal_context;
            $db->table('payment_method_types')->where('id',$method)->update(['is_active'=>0,'collection_kind'=>$method===10 ? 'account' : 'cash']);
            self::assertSame($receipt->id,FiscalDocumentPersistence::payment($document,$row)->id);
            $repeat=new \ReflectionMethod(\App\CoreFacturalo\Facturalo::class,'savePayments');$repeat->setAccessible(true);
            $db->transaction(fn()=>$repeat->invoke(new \App\CoreFacturalo\Facturalo(),$document,[$row]));
            self::assertSame($frozen,$receipt->fresh()->fiscal_context);self::assertSame($before+1,$db->table('global_payments')->count());
            $db->table('payment_method_types')->where('id',$method)->update(['is_active'=>1,'collection_kind'=>$method===10 ? 'cash' : 'account']);
        }
        // Generic profile/retention proposals still accept requests without a payment method.
        $general=(new \App\Http\Controllers\Tenant\FiscalProfileController())->evaluate(\Illuminate\Http\Request::create('/', 'POST',
            ['customer_id'=>$input['customer_id'],'date'=>'2026-09-10','currency_type_id'=>'VES']))['data'];
        self::assertArrayHasKey('retention',$general);
    }

    public function test_automatic_intermediation_rejects_contradictions_without_effects_and_freezes_later_retries(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();$company->forceFill(['fiscal_emission_mode'=>'free_form','igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $input['payments']=[];$input['payment_condition_id']='02';$input['exchange_rate_sale']='10';
        $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        self::assertSame(0,$document->payments()->count());self::assertSame(0,$db->table('global_payments')->count());
        $row=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','currency_type_id'=>'USD',
            'original_amount'=>'5','payment'=>'50','exchange_rate'=>'10','payment_destination_id'=>'cash','operation_key'=>(string)Str::uuid()];
        $before=[$db->table('documents')->count(),$db->table('document_payments')->count(),$db->table('global_payments')->count()];
        try {
            FiscalDocumentPersistence::payment($document,$row+['financial_intermediation'=>'financial_institution']);
            self::fail('El efectivo no admite intermediación bancaria.');
        } catch (ValidationException $error) { self::assertArrayHasKey('financial_intermediation',$error->errors()); }
        self::assertSame($before,[$db->table('documents')->count(),$db->table('document_payments')->count(),$db->table('global_payments')->count()]);
        $invalid=array_replace($input,['external_id'=>(string)Str::uuid(),'payment_condition_id'=>'01',
            'payments'=>[$row+['financial_intermediation'=>'financial_institution']]]);
        $stock=$db->table('item_warehouse')->value('stock');
        try {
            (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($invalid);
            self::fail('La factura no puede guardarse con intermediación contradictoria.');
        } catch (ValidationException $error) { self::assertArrayHasKey('financial_intermediation',$error->errors()); }
        self::assertSame($before,[$db->table('documents')->count(),$db->table('document_payments')->count(),$db->table('global_payments')->count()]);
        self::assertSame($stock,$db->table('item_warehouse')->value('stock'));
        $payment=FiscalDocumentPersistence::payment($document,$row);
        self::assertSame('none',$payment->fiscal_context['decision']['financial_intermediation']);
        self::assertSame('subject',$payment->igtf_status);self::assertEquals('0.15',$payment->tax_amount);
        $snapshot=$payment->fresh()->fiscal_context;$count=$db->table('global_payments')->count();
        $db->table('payment_method_types')->where('id','10')->update(['collection_kind'=>'account','is_active'=>0]);
        $company->forceFill(['igtf_enabled'=>false,'igtf_rate'=>4])->save();
        self::assertSame($payment->id,FiscalDocumentPersistence::payment($document,$row)->id);
        self::assertSame($snapshot,$payment->fresh()->fiscal_context);self::assertSame($count,$db->table('global_payments')->count());
        self::assertEquals('182',$document->fresh()->balance);
    }
    // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########

    public function test_web_invoice_dollar_rounding_closes_single_and_mixed_cash_with_one_real_movement_per_receipt(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form','igtf_enabled'=>true,'igtf_rate'=>'3'])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $db->table('payment_method_types')->where('id','10')->update(['iva_rate_type_id'=>'IGTF']);
        $input['currency_type_id']='VES';$input['exchange_rate_sale']='897.53830000';
        $input['items'][0]['quantity']='1';$input['items'][0]['unit_price']='5000';
        $usd=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','currency_type_id'=>'USD',
            'original_amount'=>'5.57','payment'=>'4999.29','exchange_rate'=>'897.53830000',
            'financial_intermediation'=>'none','payment_destination_id'=>'cash','igtf_status'=>'subject','quoted_tax_amount'=>'0.17'];
        $ves=array_replace($usd,['payment_method_type_id'=>'01','currency_type_id'=>'VES','original_amount'=>'1000',
            'payment'=>'1000','igtf_status'=>'not_applicable','quoted_tax_amount'=>'0.00']);
        $mixed=array_replace($usd,['original_amount'=>'4.46','payment'=>'4003.02','quoted_tax_amount'=>'0.13']);
        $stock=\App\Support\Exact\Decimal::of($db->table('item_warehouse')->where('item_id',$input['items'][0]['item_id'])->value('stock'));
        foreach ([[$usd],[$ves,$mixed],[$mixed,$ves]] as $index=>$rows) {
            $input['external_id']=(string)Str::uuid();
            $input['payments']=array_map(fn($row)=>$row+['operation_key'=>(string)Str::uuid()],$rows);
            $before=$db->table('global_payments')->count();
            $document=(new \App\CoreFacturalo\Facturalo)->forWebDocuments()->save($input)->getDocument()->fresh();
            $receipt=$document->payments->whereNull('receipt_parent_id')->firstWhere('currency_type_id','USD');
            $expected=$index===0 ? '5000' : '4003.02';
            self::assertTrue($receipt->exactValue('payment')->isEqualTo($expected));
            self::assertTrue($document->exactBalance()->isZero());
            self::assertTrue((bool)$document->total_canceled);
            self::assertSame($index===0 ? '0.711669' : '-0.000818',D::represent(D::readRequired($receipt,'payment_adjustment')));
            if ($index !== 0) {
                $cash=$document->payments->whereNull('receipt_parent_id')->firstWhere('currency_type_id','VES');
                self::assertSame('3.02',D::represent($cash->change));
                self::assertSame('996.98',\App\Services\Payments\Movement::row($cash->global_payment)['amount']);
                self::assertTrue($receipt->exactValue('tax_amount')->isEqualTo('0.13'));
                self::assertTrue($document->exactValue('total_other_taxes')->isEqualTo('120.0906'));
            }
            self::assertSame($index===0 ? '5.74' : '4.59',\App\Services\Payments\Movement::row($receipt->global_payment)['amount']);
            self::assertSame($before+count($rows),$db->table('global_payments')->count());
            self::assertSame('IGTF',$receipt->payment_method_snapshot['iva_rate_type_id']);
            self::assertTrue(\App\Support\Exact\Decimal::of($receipt->payment_method_snapshot['iva_rate_percentage'])->isEqualTo('3'));
            self::assertSame('not_requested',$document->emission->status);
            self::assertTrue(\App\Support\Exact\Decimal::of($db->table('item_warehouse')->where('item_id',$input['items'][0]['item_id'])->value('stock'))->isEqualTo($stock->minus((string)($index+1))));
            $count=$db->table('document_payments')->count();
            $savedRow=collect($input['payments'])->firstWhere('currency_type_id','USD');
            self::assertSame($receipt->id,FiscalDocumentPersistence::payment($document,$savedRow)->id);
            self::assertSame($count,$db->table('document_payments')->count());
            self::assertSame($before+count($rows),$db->table('global_payments')->count());
        }
        $before=[$db->table('documents')->count(),$db->table('document_payments')->count(),$db->table('global_payments')->count(),
            $db->table('item_warehouse')->where('item_id',$input['items'][0]['item_id'])->value('stock')];
        $input['external_id']=(string)Str::uuid();
        $partial=array_replace($usd,['original_amount'=>'5.56','payment'=>'4990.31','_settlement_payment'=>'5000','operation_key'=>(string)Str::uuid()]);
        $input['payments']=[$partial];
        try {
            (new \App\CoreFacturalo\Facturalo)->forWebDocuments()->save($input);
            self::fail('El abono insuficiente no puede cerrar una factura al contado.');
        } catch (ValidationException $exception) { self::assertArrayHasKey('payments',$exception->errors()); }
        self::assertSame($before,[$db->table('documents')->count(),$db->table('document_payments')->count(),$db->table('global_payments')->count(),
            $db->table('item_warehouse')->where('item_id',$input['items'][0]['item_id'])->value('stock')]);
        $input['external_id']=(string)Str::uuid();$input['payment_condition_id']='02';
        $input['fee']=[['date'=>'2026-11-26','currency_type_id'=>'VES','amount'=>'9.69']];
        $input['payments'][0]['operation_key']=(string)Str::uuid();
        $credit=(new \App\CoreFacturalo\Facturalo)->forWebDocuments()->save($input)->getDocument()->fresh();
        self::assertSame('9.69',\App\Support\Exact\Decimal::represent($credit->exactBalance()));
        self::assertSame('9.69',\App\Support\Exact\Decimal::represent($credit->fee->first()->exactValue('amount')));
    }

    public function test_ves_invoice_uses_bcv_rate_for_mixed_cash_and_keeps_fiscal_totals_in_ves(): void
    {
        [$db, $app, $input] = $this->bootHkaFixture();
        $db->table('companies')->update(['fiscal_emission_mode'=>'digital', 'igtf_enabled'=>false]);
        $db->table('configurations')->update(['auto_send_hka'=>true]);
        $db->table('item_warehouse')->where('item_id', $input['items'][0]['item_id'])->update(['stock'=>'12']);

        $date = $input['date_of_issue'];
        $bcvUrl = 'https://bcv.example.test/rate/';
        config(['services.bcv.token'=>str_repeat('a', 64), 'services.bcv.url'=>$bcvUrl]);
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake([$bcvUrl=>Http::response(['dolar'=>'10.12345678'])]);
        self::assertFalse($db->table('exchange_rates')->where('date', $date)->exists());

        $rates = $app->make(\App\Services\ExchangeRates\TenantExchangeRateService::class);
        $previous = \Carbon\Carbon::getTestNow();
        \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse($date.' 10:00:00', 'America/Caracas'));
        try {
            $official = $rates->exchange($date)['sale'];
            self::assertSame('10.12345678', $official);
            self::assertSame($official, $rates->exchange($date)['sale']);
            self::assertSame($official, $db->table('exchange_rates')->where('date', $date)->value('sale'));
            Http::assertSentCount(1);
        } finally {
            \Carbon\Carbon::setTestNow($previous);
        }

        Http::swap(new \Illuminate\Http\Client\Factory);
        $sent = [];
        $mode = 'normal';
        $this->fakeSpeHka($db, $app, $sent, $mode);

        $input['currency_type_id'] = 'VES';
        $input['exchange_rate_sale'] = $official;
        $input['exchange_rate_date'] = $date;
        $input['exchange_rate_source'] = 'bcv';
        $base = ['date_of_payment'=>$date, 'financial_intermediation'=>'none', 'payment_destination_id'=>'cash'];
        $ves = $base + ['payment_method_type_id'=>'01', 'currency_type_id'=>'VES', 'original_amount'=>'130.77',
            'payment'=>'130.77', 'exchange_rate'=>$official];
        $usd = $base + ['payment_method_type_id'=>'10', 'currency_type_id'=>'USD', 'original_amount'=>'10',
            'payment'=>'101.23', 'exchange_rate'=>$official, 'exchange_rate_source'=>'bcv', 'exchange_rate_date'=>$date];

        $channels = ['WEB', 'POS', 'GARAGE'];
        foreach ($channels as $channel) {
            foreach ([[$ves, $usd], [$usd, $ves]] as $payments) {
                $before = $db->table('global_payments')->count();
                $input['source_module'] = $channel;
                $input['external_id'] = (string) Str::uuid();
                $input['payments'] = array_map(fn ($row) => $row + ['operation_key'=>(string) Str::uuid()], $payments);
                $facturalo = new \App\CoreFacturalo\Facturalo();
                if ($channel === 'WEB') $facturalo->forWebDocuments();
                $invoice = $facturalo->save($input)->getDocument()->fresh();
                self::assertSame($channel, $invoice->source_module);
                self::assertSame('VES', $invoice->currency_type_id);
                self::assertSame($official, $invoice->exchange_rate_sale);
                self::assertTrue($invoice->exactValue('total')->isEqualTo('232'));
                self::assertTrue($invoice->exactBalance()->isZero());
                self::assertSame($before + 2, $db->table('global_payments')->count());

                $receipts = $invoice->payments->whereNull('receipt_parent_id')->keyBy('currency_type_id');
                self::assertCount(2, $receipts);
                self::assertTrue($receipts['VES']->exactValue('payment')->isEqualTo('130.77'));
                self::assertTrue($receipts['USD']->exactValue('payment')->isEqualTo('101.23'));
                self::assertTrue($receipts['USD']->exactValue('original_amount')->isEqualTo('10'));
                self::assertSame($official, $receipts['USD']->exchange_rate);
                self::assertSame('bcv', $receipts['USD']->exchange_rate_source);
                self::assertSame($date, $receipts['USD']->exchange_rate_date->format('Y-m-d'));

                self::assertSame('confirmed', $invoice->emission->status);
                $header = $invoice->emission->payload['documentoElectronico']['encabezado'];
                self::assertSame('VES', $header['identificacionDocumento']['moneda']);
                self::assertSame('232.00', $header['totales']['totalAPagar']);
                $forms = collect($header['totales']['formasPago'])->keyBy('moneda');
                self::assertCount(2, $forms);
                self::assertSame('130.77', $forms['VES']['monto']);
                self::assertSame('10.00', $forms['USD']['monto']);
                self::assertSame($official, $forms['USD']['tipoCambio']);
            }
        }
        self::assertCount(2 * count($channels), $sent);
    }

    public function test_web_invoice_dollar_change_preserves_net_igtf_and_one_cash_movement(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form','igtf_enabled'=>true,'igtf_rate'=>'3'])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $input['currency_type_id']='VES';$input['items'][0]['quantity']='1';
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        $usd=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','currency_type_id'=>'USD',
            'financial_intermediation'=>'none','payment_destination_id'=>'cash'];
        $ves=array_replace($usd,['payment_method_type_id'=>'01','currency_type_id'=>'VES',
            'original_amount'=>'1000','payment'=>'1000','exchange_rate'=>'897.53830000']);
        foreach ([
            ['54266.91','904.44850000','70','60','10','1.80','54266.91','0',[]],
            ['500','897.53830000','0.57','0.56','0.01','0.02','500','-2.621448',[]],
            ['5000','897.53830000','6','4.46','1.54','0.13','4000','-3.020818',[$ves]],
        ] as [$due,$rate,$gross,$net,$change,$tax,$applied,$adjustment,$otherRows]) {
            $input['exchange_rate_sale']=$rate;$input['items'][0]['unit_price']=$due;
            $row=$usd+['original_amount'=>$gross,'payment'=>$gross,'exchange_rate'=>$rate];
            $rows=array_merge($otherRows,[$row]);
            $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())(\Illuminate\Http\Request::create('/', 'POST',
                ['currency_type_id'=>'VES','exchange_rate_sale'=>$rate,'principal_due'=>$due,'payments'=>$rows]))['data'];
            $quoted=collect($quote['payments'])->firstWhere('currency_type_id','USD');
            self::assertTrue(\App\Support\Exact\Decimal::of($net)->isEqualTo($quoted['original_amount']));
            self::assertTrue(\App\Support\Exact\Decimal::of($change)->isEqualTo($quoted['change']));
            self::assertSame($tax,$quoted['tax_amount']);
            $preview=new Document(['currency_type_id'=>'VES','exchange_rate_sale'=>$rate,'total'=>$due,'date_of_issue'=>'2026-09-10']);
            $preview->setRelation('payments',new \Illuminate\Database\Eloquent\Collection());
            (new \App\CoreFacturalo\Facturalo())->setPaymentsPreview($preview,$rows);
            self::assertTrue(\App\Support\Exact\Decimal::of($net)->isEqualTo($preview->payments->firstWhere('currency_type_id','USD')->original_amount));
            $input['external_id']=(string)Str::uuid();
            $input['payments']=array_map(function($payment) use ($tax) {
                return $payment+['operation_key'=>(string)Str::uuid(),
                    'quoted_tax_amount'=>$payment['currency_type_id']==='USD' ? $tax : '0.00'];
            },$rows);
            $before=$db->table('global_payments')->count();
            $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
            $receipt=$document->payments->whereNull('receipt_parent_id')->firstWhere('currency_type_id','USD');
            self::assertTrue($receipt->exactValue('original_amount')->isEqualTo($net));
            self::assertTrue($receipt->exactValue('payment')->isEqualTo($applied));
            self::assertTrue($receipt->exactValue('tax_amount')->isEqualTo($tax));
            self::assertTrue(\App\Support\Exact\Decimal::of($receipt->change)->isEqualTo($change));
            self::assertTrue(\App\Support\Exact\Decimal::readRequired($receipt,'tendered_original_amount')->isEqualTo($gross));
            self::assertTrue(\App\Support\Exact\Decimal::readRequired($receipt,'received_change')->isEqualTo($change));
            self::assertTrue(\App\Support\Exact\Decimal::readRequired($receipt,'payment_adjustment')->isEqualTo($adjustment));
            self::assertSame($quote['total_with_tax'],\App\Support\Exact\Decimal::represent($document->exactValue('total_payable'),2,true));
            self::assertTrue($document->exactBalance()->isZero());
            $movement=\App\Services\Payments\Movement::row($receipt->global_payment);
            self::assertTrue(\App\Support\Exact\Decimal::of($quote['received_by_currency']['USD'])->isEqualTo($movement['amount']));
            self::assertTrue(\App\Support\Exact\Decimal::of($movement['principal'])->isEqualTo($net));
            self::assertTrue(\App\Support\Exact\Decimal::of($tax)->isEqualTo($movement['tax']));
            self::assertSame($before+count($rows),$db->table('global_payments')->count());
            self::assertSame('not_requested',$document->emission->status);
        }
    }

    public function test_invoice_total_tendered_includes_igtf_and_preserves_the_actual_eight_twenty_change(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        \Tests\Support\FiscalTemporaryDatabases::useHistoricalSalesCurrencies($db);
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form','igtf_enabled'=>true,'igtf_rate'=>'3'])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        foreach (['USD'=>'60','VES'=>'54266.91'] as $currency=>$due) {
            $input['currency_type_id']=$currency;$input['exchange_rate_sale']='904.44850000';
            $input['items'][0]['quantity']='1';$input['items'][0]['unit_price']=$due;
            $row=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','currency_type_id'=>'USD',
                'exchange_rate'=>'904.44850000','original_amount'=>'999','payment'=>'999','tendered_amount'=>'70',
                'payment_destination_id'=>'cash','operation_key'=>(string)Str::uuid()];
            $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())(\Illuminate\Http\Request::create('/', 'POST',
                ['currency_type_id'=>$currency,'exchange_rate_sale'=>'904.44850000','principal_due'=>$due,'payments'=>[$row]]))['data'];
            self::assertSame('8.20',$quote['payments'][0]['change']);
            self::assertSame('61.80',$quote['received_by_currency']['USD']);
            self::assertSame('70.00',$quote['tendered_by_currency']['USD']);
            $preview=new Document(['currency_type_id'=>$currency,'exchange_rate_sale'=>'904.44850000','total'=>$due,'date_of_issue'=>'2026-09-10']);
            $preview->setRelation('payments',new \Illuminate\Database\Eloquent\Collection());
            (new \App\CoreFacturalo\Facturalo())->setPaymentsPreview($preview,[$row]);
            self::assertTrue(\App\Support\Exact\Decimal::of($preview->payments->first()->change)->isEqualTo('8.20'));
            $input['external_id']=(string)Str::uuid();$input['payments']=[$row+['quoted_tax_amount'=>'1.80']];
            $before=$db->table('global_payments')->count();
            $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
            $receipt=$document->payments->whereNull('receipt_parent_id')->first();
            self::assertTrue($receipt->exactValue('original_amount')->isEqualTo('60'));
            self::assertTrue($receipt->exactValue('tax_amount')->isEqualTo('1.80'));
            self::assertTrue(\App\Support\Exact\Decimal::of($receipt->change)->isEqualTo('8.20'));
            foreach (['total_tendered'=>'70','requested_total_tendered'=>'70','tendered_original_amount'=>'68.20','received_change'=>'8.20'] as $key=>$amount) {
                self::assertTrue(\App\Support\Exact\Decimal::readRequired($receipt,$key)->isEqualTo($amount));
            }
            self::assertTrue($document->exactBalance()->isZero());
            self::assertTrue(\App\Support\Exact\Decimal::of(\App\Services\Payments\Movement::row($receipt->global_payment)['amount'])->isEqualTo('61.80'));
            self::assertSame($before+1,$db->table('global_payments')->count());
            self::assertSame($receipt->id,FiscalDocumentPersistence::payment($document,$row)->id);
            try {
                FiscalDocumentPersistence::payment($document,array_replace($row,['tendered_amount'=>'70.01']));
                self::fail('El mismo UUID no permite otro total entregado.');
            } catch (ValidationException $exception) { self::assertArrayHasKey('operation_key',$exception->errors()); }
            self::assertSame($before+1,$db->table('global_payments')->count());
        }
    }

    public function test_inclusive_forty_dollars_preserve_exact_tax_and_cash_in_a_mixed_invoice(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$D=\App\Support\Exact\Decimal::class;
        \Tests\Support\FiscalTemporaryDatabases::useHistoricalSalesCurrencies($db);
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form','igtf_enabled'=>true,'igtf_rate'=>'3'])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        $input['currency_type_id']='USD';$input['exchange_rate_sale']='904.44850000';
        $input['items'][0]['quantity']='1';$input['items'][0]['unit_price']='60';
        $usd=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','currency_type_id'=>'USD',
            'exchange_rate'=>'904.44850000','original_amount'=>'999','payment'=>'999','tendered_amount'=>'40',
            'payment_destination_id'=>'cash','quoted_tax_amount'=>'1.17'];
        $ves=array_replace($usd,['payment_method_type_id'=>'01','currency_type_id'=>'VES',
            'original_amount'=>'19147.17','payment'=>'19147.17','tendered_amount'=>'19147.17','quoted_tax_amount'=>'0.00']);
        foreach ([[$usd,$ves],[$ves,$usd]] as $rows) {
            $rows=array_map(fn($row)=>$row+['operation_key'=>(string)Str::uuid()],$rows);
            $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())(\Illuminate\Http\Request::create('/', 'POST',
                ['currency_type_id'=>'USD','exchange_rate_sale'=>'904.44850000','principal_due'=>'60','payments'=>$rows]))['data'];
            self::assertSame('40.00',$quote['received_by_currency']['USD']);
            self::assertSame('19147.17',$quote['received_by_currency']['VES']);
            self::assertSame('61.17',$quote['total_with_tax']);self::assertSame('0.00',$quote['balance']);
            $preview=new Document(['currency_type_id'=>'USD','exchange_rate_sale'=>'904.44850000','total'=>'60','date_of_issue'=>'2026-09-10']);
            $preview->setRelation('payments',new \Illuminate\Database\Eloquent\Collection());
            (new \App\CoreFacturalo\Facturalo())->setPaymentsPreview($preview,$rows);
            self::assertTrue($D::of($preview->payments->firstWhere('currency_type_id','USD')->tax_amount)->isEqualTo('1.17'));
            $input['external_id']=(string)Str::uuid();$input['payments']=$rows;
            $before=$db->table('global_payments')->count();
            $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
            $receipt=$document->payments->whereNull('receipt_parent_id')->firstWhere('currency_type_id','USD');
            self::assertTrue($receipt->exactValue('original_amount')->isEqualTo('38.83'));
            self::assertTrue($receipt->exactValue('tax_amount')->isEqualTo('1.17'));
            self::assertTrue($D::of($receipt->change)->isZero());
            self::assertTrue($D::readRequired($receipt,'total_tendered')->isEqualTo('40'));
            self::assertTrue($D::readRequired($receipt,'tax_base_exact')->isEqualTo($D::of('4000')->dividedBy('103')));
            self::assertTrue($D::readRequired($receipt,'tax_exact')->isEqualTo($D::of('120')->dividedBy('103')));
            self::assertTrue($D::readRequired($receipt,'principal_settlement_adjustment')->plus($D::readRequired($receipt,'tax_settlement_adjustment'))->isZero());
            $tax=$document->taxes()->where('document_payment_id',$receipt->id)->where('tax_kind','IGTF')->firstOrFail();
            self::assertTrue($D::readRequired($tax,'base')->isEqualTo($D::of('4000')->dividedBy('103')));
            self::assertTrue($D::readRequired($tax,'amount')->isEqualTo($D::of('120')->dividedBy('103')));
            self::assertTrue($document->exactValue('total_payable')->isEqualTo('61.17'));
            self::assertTrue($document->payments->firstWhere('receipt_parent_id',$receipt->id)->exactValue('payment')->isEqualTo('1.17'));
            self::assertTrue($document->exactBalance()->isZero());
            self::assertTrue($D::of(\App\Services\Payments\Movement::row($receipt->global_payment)['amount'])->isEqualTo('40'));
            self::assertSame($before+2,$db->table('global_payments')->count());
            self::assertSame($receipt->id,FiscalDocumentPersistence::payment($document,collect($rows)->firstWhere('currency_type_id','USD'))->id);
            self::assertSame($before+2,$db->table('global_payments')->count());
        }
    }

    public function test_invoice_settles_single_cross_currency_cash_subcent_remainder(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$sent=[];$mode='confirmed';$this->fakeSpeHka($db,$app,$sent,$mode);
        $company=Company::firstOrFail();$company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        $row=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','payment'=>'233.36',
            'currency_type_id'=>'USD','original_amount'=>'0.26','exchange_rate'=>'897.53830000',
            'financial_intermediation'=>'none','operation_key'=>(string)Str::uuid()];
        $quoteInput=['currency_type_id'=>'VES','exchange_rate_sale'=>'897.53830000','principal_due'=>'232','payments'=>[$row]];
        $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())(\Illuminate\Http\Request::create('/documents/payment-quote','POST',$quoteInput))['data'];
        self::assertSame('232.00',$quote['principal_applied']);
        self::assertSame('0.00',$quote['payments'][0]['change']);
        self::assertSame('0.01',$quote['payments'][0]['tax_amount']);
        $input['currency_type_id']='VES';$input['exchange_rate_sale']='897.53830000';
        $input['payments']=[array_replace($row,['igtf_status'=>'subject','quoted_tax_amount'=>'0.01'])];
        $document=$db->transaction(fn()=>(new \App\CoreFacturalo\Facturalo)->save($input)->getDocument())->fresh();
        $receipt=$document->payments->whereNull('receipt_parent_id')->first();
        self::assertEquals('0',$document->balance);
        self::assertEquals('232',$receipt->payment);
        self::assertEquals('0.26',$receipt->original_amount);
        self::assertEquals('0.01',$receipt->tax_amount);
        self::assertFalse(\App\Support\Exact\Decimal::readRequired($receipt,'payment_adjustment')->isZero());
        self::assertSame('0.27',\App\Services\Payments\Movement::row($receipt->global_payment)['amount']);
    }

    public function test_payment_quote_matches_persisted_invoice_and_rejects_stale_tax(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$sent=[];$mode='confirmed';$this->fakeSpeHka($db,$app,$sent,$mode);
        \Tests\Support\FiscalTemporaryDatabases::useHistoricalSalesCurrencies($db);
        $company=Company::firstOrFail();$company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        $row=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','payment'=>'250',
            'currency_type_id'=>'USD','original_amount'=>'250','exchange_rate'=>'10',
            'financial_intermediation'=>'none','operation_key'=>(string)Str::uuid()];
        $quoteInput=['currency_type_id'=>'USD','exchange_rate_sale'=>'10','principal_due'=>'232','payments'=>[$row]];
        $request=\Illuminate\Http\Request::create('/documents/payment-quote','POST',$quoteInput);
        $before=$db->table('documents')->count();
        $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())($request)['data'];
        self::assertSame($before,$db->table('documents')->count());
        self::assertSame('6.96',$quote['payments'][0]['tax_amount']);
        self::assertSame('18.00',$quote['payments'][0]['change']);
        self::assertSame('238.96',$quote['received_by_currency']['USD']);
        self::assertSame('256.96',$quote['tendered_by_currency']['USD']);
        $db->table('payment_method_types')->where('id','10')->update(['iva_rate_type_id'=>'IGTF']);
        $associated=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())($request)['data'];
        self::assertSame($quote['payments'][0]['tax_amount'],$associated['payments'][0]['tax_amount']);
        $db->table('payment_method_types')->where('id','10')->update(['iva_rate_type_id'=>null]);
        $input['currency_type_id']='USD';$input['exchange_rate_sale']='10';
        $input['payments']=[array_replace($row,['igtf_status'=>'subject','quoted_tax_amount'=>'6.95'])];
        try {
            $db->transaction(fn()=>(new \App\CoreFacturalo\Facturalo)->save($input));
            self::fail('A stale quote cannot be saved.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('quoted_tax_amount',$exception->errors());
        }
        self::assertSame($before,$db->table('documents')->count());
        $input['payments'][0]['quoted_tax_amount']=$quote['payments'][0]['tax_amount'];
        $document=$db->transaction(fn()=>(new \App\CoreFacturalo\Facturalo)->save($input)->getDocument())->fresh();
        self::assertEquals('238.96',$document->total);
        self::assertTrue(\App\Support\Exact\Decimal::of('6.96')->isEqualTo(
            \App\Support\Exact\Decimal::of($document->taxes()->where('tax_kind','IGTF')->sum('amount'))));
        self::assertEquals('0',$document->balance);
        self::assertTrue(\App\Support\Exact\Decimal::of('6.96')->isEqualTo(
            \App\Support\Exact\Decimal::of($document->payments->whereNull('receipt_parent_id')->first()->tax_amount)));
        $receipt=$document->payments->whereNull('receipt_parent_id')->first();
        self::assertEquals('18',$receipt->change);
        $movement=\App\Services\Payments\Movement::row($receipt->global_payment);
        self::assertSame('238.96',$movement['amount']);
        self::assertSame('232',$movement['principal']);
        self::assertSame('6.96',$movement['tax']);
        $header=$document->emission->payload['documentoElectronico']['encabezado'];
        self::assertSame('69.60',$header['totales']['totalIGTF']);
        self::assertSame('238.96',$header['totales']['formasPago'][0]['monto']);
    }

    public function test_later_quote_preserves_balance_and_creates_one_debit_note(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$sent=[];$mode='confirmed';$this->fakeSpeHka($db,$app,$sent,$mode);
        config(['hka_credit_invoices.demo_no_advance_verified'=>true]);
        $company=Company::firstOrFail();$company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) { return validator($this->all(), $rules)->validate(); });
        }
        $input['payments']=[];$input['payment_condition_id']='02';$input['exchange_rate_sale']='10';
        $document=$db->transaction(fn()=>(new \App\CoreFacturalo\Facturalo)->save($input)->getDocument())->fresh();
        self::assertEquals('232',$document->balance);
        $row=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','payment'=>'50',
            'currency_type_id'=>'USD','original_amount'=>'5','exchange_rate'=>'10',
            'financial_intermediation'=>'none','operation_key'=>(string)Str::uuid()];
        $request=\Illuminate\Http\Request::create('/documents/payment-quote','POST',['document_id'=>$document->id,'payments'=>[$row]]);
        $quote=(new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController())($request)['data'];
        self::assertSame('0.15',$quote['payments'][0]['tax_amount']);
        self::assertSame('5.15',$quote['received_by_currency']['USD']);
        self::assertSame('182.00',$quote['balance']);
        $payment=array_replace($row,['igtf_status'=>'subject','quoted_tax_amount'=>'0.15']);
        $company->forceFill(['igtf_rate'=>4])->save();
        try {
            FiscalDocumentPersistence::payment($document,$payment);
            self::fail('A changed rate cannot silently change the quoted tax.');
        } catch (ValidationException $exception) { self::assertArrayHasKey('quoted_tax_amount',$exception->errors()); }
        self::assertEquals('232',$document->fresh()->balance);
        $company->forceFill(['igtf_rate'=>3])->save();
        $receipt=$db->transaction(fn()=>FiscalDocumentPersistence::payment($document,$payment));
        self::assertEquals('182',$document->fresh()->balance);
        $tax=\App\Models\Tenant\DocumentTax::where('document_payment_id',$receipt->id)->firstOrFail();
        $note=Document::findOrFail($tax->document_id);
        self::assertSame('IGTF',$note->note->note_debit_type_id);
        self::assertSame('1.5',\App\Support\Exact\Decimal::represent($note->total));
        self::assertSame($receipt->id,FiscalDocumentPersistence::payment($document,$payment)->id);
        self::assertSame(1,\App\Models\Tenant\DocumentTax::where('document_payment_id',$receipt->id)->count());
    }

    public function test_later_payment_quote_rounds_the_original_invoice_balance_once(): void
    {
        [$db, , $input] = $this->bootHkaFixture();
        $db->table('companies')->update(['fiscal_emission_mode' => 'free_form']);
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $input['payment_condition_id'] = '02';
        $input['payments'] = [];
        $input['items'][0] = array_replace($input['items'][0], [
            'quantity' => '1',
            'unit_price' => '2',
            'affectation_igv_type_id' => '20',
        ]);
        $input['guarantee_fund'] = ['base' => '2', 'percentage' => '49.750000000016', 'amount' => '0.995'];
        $document = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        self::assertSame('2.00', D::represent($document->exactValue('total_payable'), 2, true));
        $original = D::of('1.00499999999968');
        self::assertTrue($original->isEqualTo($document->exactBalance(true)));
        self::assertSame('1.005', D::represent($original));

        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) {
                return validator($this->all(), $rules)->validate();
            });
        }
        $controller = new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController();
        $row = [
            'date_of_payment' => '2026-09-10', 'payment_method_type_id' => '01',
            'currency_type_id' => 'VES', 'payment' => '0.50', 'payment_destination_id' => 'cash',
            'operation_key' => (string) Str::uuid(),
        ];
        $request = \Illuminate\Http\Request::create('/documents/payment-quote', 'POST', [
            'document_id' => $document->id, 'payments' => [$row],
        ]);
        $quote = $controller($request)['data'];
        self::assertSame('1.00', $quote['principal_due']);
        self::assertSame('0.50', $quote['principal_applied']);
        self::assertSame('0.50', $quote['balance']);
        self::assertSame(0, $document->payments()->count());

        FiscalDocumentPersistence::payment($document, $row);
        $remaining = $document->fresh()->exactBalance(true);
        self::assertTrue($remaining->isEqualTo($original->minus('0.50')));
        self::assertSame($quote['balance'], D::represent($remaining, 2, true));
    }

    /** @dataProvider laterPaymentClosingCases */
    public function test_later_payment_quote_adjusts_each_closing_receipt_like_persistence(string $percentage, string $balance, array $receipts): void
    {
        [$db, , $input] = $this->bootHkaFixture();
        $db->table('companies')->update(['fiscal_emission_mode' => 'free_form', 'igtf_enabled' => false]);
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $input['payment_condition_id'] = '02';
        $input['payments'] = [];
        $input['items'][0] = array_replace($input['items'][0], [
            'quantity' => '1', 'unit_price' => '2', 'affectation_igv_type_id' => '20',
        ]);
        $input['guarantee_fund'] = ['base' => '2', 'percentage' => $percentage, 'amount' => '0.995'];
        $document = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        $original = D::of($balance);
        self::assertTrue($original->isEqualTo($document->exactBalance(true)));
        if (!\Illuminate\Http\Request::hasMacro('validate')) {
            \Illuminate\Http\Request::macro('validate', function (array $rules) {
                return validator($this->all(), $rules)->validate();
            });
        }
        $controller = new \App\Http\Controllers\Tenant\DocumentPaymentQuoteController();
        $quote = static function (array $rows) use ($controller, $document): array {
            return $controller(\Illuminate\Http\Request::create('/documents/payment-quote', 'POST', [
                'document_id' => $document->id, 'payments' => $rows,
            ]))['data'];
        };
        $base = ['date_of_payment' => '2026-09-10', 'payment_destination_id' => 'cash'];
        $rows = array_map(static fn (array $row) => $row + $base + ['operation_key' => (string) Str::uuid()], $receipts);
        $ves = ['payment_method_type_id' => '01', 'currency_type_id' => 'VES'] + $base;
        $over = array_replace($ves, ['payment' => '1.02', 'original_amount' => '1.02']);
        $afterClosure = array_replace($ves, ['payment' => '0.01', 'original_amount' => '0.01']);
        foreach ([[$over], [...$rows, $afterClosure]] as $invalid) {
            try {
                $quote($invalid);
                self::fail('La cotización debe rechazar cobros superiores al saldo remanente.');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('payment', $error->errors());
            }
        }

        $result = $quote($rows);
        self::assertSame(D::represent($original, 2, true), $result['principal_due']);
        self::assertSame($result['principal_due'], $result['principal_applied']);
        self::assertSame('0.00', $result['balance']);
        self::assertSame(0, $document->payments()->count());

        $remaining = $original;
        foreach ($rows as $index => $row) {
            $expected = $index === array_key_last($rows) ? $remaining : D::of($row['payment']);
            $saved = FiscalDocumentPersistence::payment($document, $row);
            self::assertTrue($expected->isEqualTo($saved->exactValue('payment')));
            self::assertSame(D::represent($expected), $result['payments'][$index]['payment']);
            self::assertSame($result['payments'][$index]['currency_type_id'], $saved->currency_type_id);
            self::assertSame($result['payments'][$index]['original_amount'], D::represent($saved->exactValue('original_amount'), 2, true));
            self::assertTrue($expected->minus($saved->exactValue('converted_principal'))->isEqualTo($saved->exactValue('payment_adjustment')));
            $remaining = $remaining->minus($expected);
        }
        self::assertTrue($document->fresh()->exactBalance(true)->isZero());
    }

    public static function laterPaymentClosingCases(): array
    {
        $ves = static fn (string $value) => [
            'payment_method_type_id' => '01', 'currency_type_id' => 'VES', 'payment' => $value, 'original_amount' => $value,
        ];
        $usd = [
            'payment_method_type_id' => '10', 'currency_type_id' => 'USD',
            'payment' => '0.51', 'original_amount' => '0.02', 'exchange_rate' => '25.5',
        ];
        return [
            'medio centavo por arriba' => ['49.749999999984', '1.00500000000032', [$ves('1.01')]],
            'medio centavo por debajo' => ['49.750000000016', '1.00499999999968', [$ves('1.00')]],
            'cierre en otra moneda' => ['49.749999999984', '1.00500000000032', [$ves('0.50'), $usd]],
            'cierre tras una moneda distinta' => ['49.749999999984', '1.00500000000032', [$usd, $ves('0.50')]],
        ];
    }

    public function test_spe_credit_invoice_inherits_igtf_on_the_paid_portion_of_a_sale_note(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();$company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $controller=new \App\Http\Controllers\Tenant\SaleNoteController();
        $input['exchange_rate_sale']='10';
        $saleInput=array_replace($input,['id'=>null,'series'=>'NV01','document_type_id'=>'80','prefix'=>'NV','payments'=>[]]);
        $note=\App\Models\Tenant\SaleNote::create($controller->mergeData($saleInput));
        foreach ($input['items'] as $line) $note->items()->create($line);
        $abono = new \App\Http\Requests\Tenant\SaleNotePaymentRequest();
        $abono->merge(['sale_note_id'=>$note->id,'date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10',
            'payment_destination_id'=>'cash','currency_type_id'=>'USD','original_amount'=>'5',
            'exchange_rate'=>'10','payment'=>'50','operation_key'=>(string)Str::uuid()]);
        $payments = $this->getMockBuilder(\App\Http\Controllers\Tenant\SaleNotePaymentController::class)
            ->onlyMethods(['createPdf'])->getMock();
        $missing = array_diff_key($abono->all(), ['operation_key'=>true])+['quoted_tax_amount'=>'0.15'];
        foreach ([null, 'invalid'] as $key) {
            $invalid = new \App\Http\Requests\Tenant\SaleNotePaymentRequest();
            $invalid->merge($key === null ? $missing : $missing+['operation_key'=>$key]);
            try { $payments->store($invalid); self::fail('Se aceptó un abono sin UUID válido.'); }
            catch (ValidationException $e) { self::assertArrayHasKey('operation_key', $e->errors()); }
        }
        self::assertSame(0, $note->payments()->count());
        try { $payments->store($abono); self::fail('Falta confirmar el IGTF.'); }
        catch (\Illuminate\Validation\ValidationException $e) { self::assertArrayHasKey('payments', $e->errors()); }
        self::assertSame(0, $db->table('global_payments')->count());
        $abono->merge(['quoted_tax_amount'=>'0.15']);
        self::assertTrue($payments->store($abono)['success']);
        self::assertTrue($payments->store($abono)['success']);
        $abono->merge(['operation_key'=>strtoupper($abono->operation_key)]);
        self::assertTrue($payments->store($abono)['success']);
        $abono->merge(['payment'=>'40', 'original_amount'=>'4', 'quoted_tax_amount'=>'0.12']);
        try { $payments->store($abono); self::fail('Cambió el importe de un abono ya realizado.'); }
        catch (ValidationException $e) { self::assertArrayHasKey('operation_key', $e->errors()); }
        self::assertSame(1, $note->payments()->count());
        self::assertSame(1, $db->table('global_payments')->count());
        $source=$note->payments()->firstOrFail();
        $input['sale_note_id']=$note->id;$input['payment_condition_id']='02';
        $input['fee']=[['date'=>'2026-10-10','currency_type_id'=>'VES','amount'=>'182']];
        $input['payments']=[\App\Http\Resources\Tenant\SaleNoteResource::getTransformPayments(collect([$source]))->first()];
        self::assertTrue($source->exactValue('tax_amount')->isEqualTo('0.15'));
        $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        $receipt=$document->payments()->whereNull('receipt_parent_id')->firstOrFail();
        self::assertSame('subject',$receipt->igtf_status);
        self::assertTrue($receipt->exactValue('tax_amount')->isEqualTo('0.15'));
        self::assertSame((string)$source->id,$receipt->payment_method_snapshot['receipt_origin']['id']);
        self::assertSame(1,$document->taxes()->where('tax_kind','IGTF')->count());
        self::assertSame(1,$db->table('global_payments')->count());
        self::assertEquals('182',$document->balance);
    }

    public static function zeroCentNoteCases(): array
    {
        return ['new receipt'=>[false], 'existing receipt with documentary rounding'=>[true]];
    }

    /** @dataProvider zeroCentNoteCases */
    public function test_spe_zero_cent_sale_note_does_not_create_an_igtf_application(bool $legacy): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company=Company::firstOrFail();$company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $controller=new \App\Http\Controllers\Tenant\SaleNoteController();
        $input['exchange_rate_sale']='10';
        $saleInput=array_replace($input,['id'=>null,'series'=>'NV01','document_type_id'=>'80','prefix'=>'NV','payments'=>[]]);
        $note=\App\Models\Tenant\SaleNote::create($controller->mergeData($saleInput));
        foreach ($input['items'] as $line) $note->items()->create($line);
        $abono = new \App\Http\Requests\Tenant\SaleNotePaymentRequest();
        $abono->merge(['sale_note_id'=>$note->id,'date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10',
            'payment_destination_id'=>'cash','currency_type_id'=>'USD','original_amount'=>'0.10',
            'exchange_rate'=>'10','payment'=>'1','operation_key'=>(string)Str::uuid()]);
        $payments = $this->getMockBuilder(\App\Http\Controllers\Tenant\SaleNotePaymentController::class)
            ->onlyMethods(['createPdf'])->getMock();
        $abono->merge(['quoted_tax_amount'=>'0.00']);
        self::assertTrue($payments->store($abono)['success']);
        self::assertTrue($payments->store($abono)['success']);
        self::assertSame(1, $note->payments()->count());
        self::assertSame(1, $db->table('global_payments')->count());
        $source=$note->payments()->firstOrFail();
        $input['sale_note_id']=$note->id;$input['payment_condition_id']='02';
        $input['fee']=[['date'=>'2026-10-10','currency_type_id'=>'VES','amount'=>'231']];
        $input['payments']=[\App\Http\Resources\Tenant\SaleNoteResource::getTransformPayments(collect([$source]))->first()];
        self::assertTrue($source->exactValue('tax_amount')->isZero());
        self::assertTrue($source->exactValue('document_tax')->isZero());
        if ($legacy) {
            $snapshot = $source->calculation_snapshot;
            $snapshot['values']['document_tax'] = D::fraction(D::of('0.03'));
            // Seed a pre-fix receipt in the disposable database. Posted receipts are immutable in SAB.
            $db->table('sale_note_payments')->where('id', $source->id)->update([
                'calculation_snapshot'=>json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);
            $source->refresh();
            self::assertTrue($source->exactValue('document_tax')->isEqualTo('0.03'));
        }
        self::assertTrue(\App\Services\Fiscal\SaleNoteIgtf::documentTax($note->payments()->get())->isZero());
        $before = $source->getRawOriginal();
        $document=(new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        $receipt=$document->payments()->whereNull('receipt_parent_id')->firstOrFail();
        self::assertSame('subject',$receipt->igtf_status);
        self::assertTrue($receipt->exactValue('tax_amount')->isZero());
        self::assertSame($before, $source->fresh()->getRawOriginal());
        self::assertSame(0, $document->payments()->whereNotNull('receipt_parent_id')->count());
        self::assertSame((string)$source->id,$receipt->payment_method_snapshot['receipt_origin']['id']);
        self::assertSame(0,$document->taxes()->where('tax_kind','IGTF')->count());
        self::assertSame(1,$db->table('global_payments')->count());
        self::assertEquals('231',$document->balance);
    }

    public function test_spe_mixed_cash_at_fixed_rate_keeps_recorded_receipt_and_pdf_totals(): void
    {
        $this->assertMixedReceiptAndPdf(false);
    }

    public function test_spe_mixed_cash_at_fixed_rate_with_discounts_on_two_lines(): void
    {
        $this->assertMixedReceiptAndPdf(true);
    }

    private function assertMixedReceiptAndPdf(bool $discount): void
    {
        [$db, $app, $input] = $this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $company = Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode' => 'free_form', 'igtf_enabled' => true, 'igtf_rate' => 3])->save();
        FiscalProfileService::store($company, SpeProfiles::profile());
        $input['exchange_rate_sale'] = '935.4819';
        $input['items'][0]['unit_price'] = '935.48';
        if ($discount) {
            $input['items'][0]['unit_price'] = '947.08';
            $input['items'][0]['discounts'] = [['discount_type_id' => '00', 'amount' => '10', 'is_amount' => true,
                'description' => 'Descuento de prueba', 'factor' => '0']];
        }
        $input['items'][0]['quantity'] = '1';
        $input['items'][] = $input['items'][0];
        $input['customer']['identity_document_type'] = ['description' => 'Venezolano'];
        $input['payments'] = [];
        foreach ([['01', 'VES', '935.48', '935.48', '0.00'], ['10', 'USD', '1.00', '1.03', '0.03']] as [$method, $currency, $principal, $tender, $tax]) {
            $input['payments'][] = ['date_of_payment' => '2026-09-10', 'payment_method_type_id' => $method,
                'currency_type_id' => $currency, 'exchange_rate' => '935.4819', 'original_amount' => $principal,
                'payment' => '935.48', 'tendered_amount' => $tender, 'quoted_tax_amount' => $tax,
                'payment_destination_id' => 'cash', 'operation_key' => (string) Str::uuid()];
        }
        $invoice = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        $sale = new \App\Models\Tenant\SellnowSale();
        $sale->forceFill(['document_id' => $invoice->id, 'result' => ['data' => ['id' => $invoice->id]],
            'envelope' => ['recorded_at' => '2026-09-10T12:00:00-04:00']]);
        $operation = new \App\Services\Sellnow\SaleOperations();
        $summary = $operation->view($sale)['result']['data']['receipt_summary'];
        self::assertSame('1870.96', $summary['principal_due']);
        self::assertSame('28.06', $summary['tax_in_document_currency']);
        self::assertSame('1899.02', $summary['total_with_tax']);
        self::assertSame('0.00', $summary['balance']);
        self::assertSame(['VES', 'USD'], array_column($summary['payments'], 'currency_type_id'));
        self::assertSame(['935.48', '1.03'], array_column($summary['payments'], 'tendered_amount'));
        self::assertSame(['935.48', '1.00'], array_column($summary['payments'], 'original_amount'));
        self::assertSame(['0.00', '0.03'], array_column($summary['payments'], 'tax_amount'));
        self::assertSame($summary, $operation->view($sale)['result']['data']['receipt_summary']);
        self::assertSame(2, $db->table('global_payments')->count());

        $app->instance('url', new \Illuminate\Routing\UrlGenerator($app['router']->getRoutes(), $app['request'], public_path()));
        \Illuminate\Support\Facades\Facade::clearResolvedInstance('url');
        $views = sys_get_temp_dir().'/'.$db->getDatabaseName().'/mixed-invoice-views';
        mkdir($views, 0700, true);
        config(['view.compiled' => $views, 'view.paths' => [resource_path('views')],
            'filesystems.disks.public' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
        $app->register(\Illuminate\View\ViewServiceProvider::class);
        foreach (['a4', 'ticket'] as $format) {
            $bytes = (new \App\CoreFacturalo\Facturalo())->createPdf($invoice, 'invoice', $format, 'string');
            $process = new \Symfony\Component\Process\Process(['pdftotext', '-layout', '-', '-']);
            $text = $process->setInput($bytes)->mustRun()->getOutput();
            $commercial = $discount ? ['1,894.16', '23.20'] : ['1,870.96'];
            foreach (array_merge($commercial, ['1,612.90', '258.06', '28.06', '1,899.02']) as $expected) {
                self::assertStringContainsString($expected, $text, $format);
            }
        }
    }

    public static function mixedSaleNoteTaxCases(): array
    {
        return [
            'SPE vigente al cobrar' => [true, '1.03', '0.03', '1899.02'],
            'SPE registrado después del cobro' => [false, '1.00', '0.00', '1870.96'],
        ];
    }

    /** @dataProvider mixedSaleNoteTaxCases */
    public function test_spe_mixed_sale_note_conversion_preserves_both_cash_receipts(
        bool $speAtPayment, string $usdTender, string $usdTax, string $invoiceTotal
    ): void {
        [$db, , $input] = $this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company = Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form', 'igtf_enabled'=>true, 'igtf_rate'=>3])->save();
        if ($speAtPayment) FiscalProfileService::store($company, SpeProfiles::profile());
        $input['exchange_rate_sale'] = '935.4819';
        $input['items'][0]['unit_price'] = '935.48';
        $input['total'] = '1870.96';
        $controller = new \App\Http\Controllers\Tenant\SaleNoteController();
        $note = \App\Models\Tenant\SaleNote::create($controller->mergeData(array_replace($input, [
            'id'=>null, 'series'=>'NV01', 'document_type_id'=>'80', 'prefix'=>'NV', 'payments'=>[],
        ])));
        foreach ($input['items'] as $line) $note->items()->create($line);
        $common = ['date_of_payment'=>'2026-09-10', 'payment_destination_id'=>'cash',
            'exchange_rate'=>'935.4819', 'payment'=>'935.48'];
        $controller->savePayments($note, [
            $common + ['payment_method_type_id'=>'01', 'currency_type_id'=>'VES',
                'original_amount'=>'935.48', 'tendered_amount'=>'935.48'],
            $common + ['payment_method_type_id'=>'10', 'currency_type_id'=>'USD',
                'original_amount'=>'1.00', 'tendered_amount'=>$usdTender],
        ]);
        $receipts = $note->payments()->orderBy('id')->get();
        self::assertCount(2, $receipts);
        self::assertTrue(\App\Support\Exact\SaleNoteBalance::values($note->fresh())['total_difference']->isZero());
        $cash = static fn () => $note->payments()->orderBy('id')->get()->map(static function ($receipt) {
            $movement = \App\Services\Payments\Movement::row($receipt->global_payment);
            return [$receipt->global_payment->id, $receipt->currency_type_id, $movement['amount'], $movement['tax']];
        })->all();
        $before = $cash();
        self::assertSame(['VES','935.48','0'], array_slice($before[0], 1));
        self::assertSame(['USD',D::represent(D::of($usdTender)),D::represent(D::of($usdTax))], array_slice($before[1], 1));
        if (!$speAtPayment) FiscalProfileService::store($company, SpeProfiles::profile());
        $input['sale_note_id'] = $note->id;
        $input['payments'] = \App\Http\Resources\Tenant\SaleNoteResource::getTransformPayments($receipts)->all();
        $invoice = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        self::assertTrue($invoice->exactBalance()->isZero());
        self::assertTrue($invoice->exactValue('total_payable')->isEqualTo($invoiceTotal));
        self::assertSame((int)$speAtPayment, $invoice->taxes()->where('tax_kind','IGTF')->count());
        self::assertSame(2, $invoice->payments()->whereNull('receipt_parent_id')->count());
        self::assertSame((int)$speAtPayment, $invoice->payments()->whereNotNull('receipt_parent_id')->count());
        self::assertSame($before, $cash());
        self::assertSame(2, $db->table('global_payments')->count());
    }

    public function test_spe_grouped_sale_notes_keep_the_original_cent_adjustment_before_change(): void
    {
        [$db, , $input] = $this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka'=>false]);
        $company = Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode'=>'free_form', 'igtf_enabled'=>true, 'igtf_rate'=>3])->save();
        FiscalProfileService::store($company, SpeProfiles::profile());
        $controller = new \App\Http\Controllers\Tenant\SaleNoteController();
        $input['exchange_rate_sale'] = '935.4819';
        $input['total'] = '1870.96';
        $line = $input['items'][0];
        $input['items'] = [];
        $ids = [];
        foreach (['935.47', '935.49'] as $price) {
            $item = array_replace($line, ['quantity'=>'1', 'unit_price'=>$price]);
            $input['items'][] = $item;
            $note = \App\Models\Tenant\SaleNote::create($controller->mergeData(array_replace($input, [
                'id'=>null, 'series'=>'NV01', 'external_id'=>(string)Str::uuid(), 'document_type_id'=>'80',
                'prefix'=>'NV', 'payments'=>[], 'items'=>[$item], 'total'=>$price,
            ])));
            $note->items()->create($item);
            $ids[] = $note->id;
            if ($price === '935.47') {
                $controller->savePayments($note, [[
                    'date_of_payment'=>'2026-09-10', 'payment_method_type_id'=>'10', 'payment_destination_id'=>'cash',
                    'currency_type_id'=>'USD', 'exchange_rate'=>'935.4819', 'original_amount'=>'1.00',
                    'tendered_amount'=>'1.03', 'payment'=>'935.47',
                ]]);
            }
        }
        $input['sale_notes_relateds'] = array_map(fn ($id) => ['id'=>$id], $ids);
        $input['payments'] = \App\Support\Exact\SaleNoteConversionLines::preview($ids)['payments'];
        self::assertSame('935.47', $input['payments'][0]['payment']);
        self::assertSame(1, $db->table('global_payments')->count());
        $input['payments'][] = [
            'date_of_payment'=>'2026-09-10', 'payment_method_type_id'=>'01', 'payment_destination_id'=>'cash',
            'currency_type_id'=>'VES', 'exchange_rate'=>'935.4819', 'original_amount'=>'935.49',
            'tendered_amount'=>'935.49', 'payment'=>'935.49', 'operation_key'=>(string)Str::uuid(),
        ];
        $invoice = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($input)->getDocument()->fresh();
        $payments = $invoice->payments()->whereNull('receipt_parent_id')->get()->keyBy('currency_type_id');
        self::assertTrue($payments['USD']->exactValue('payment')->isEqualTo('935.47'));
        self::assertTrue($payments['USD']->exactValue('tax_amount')->isEqualTo('0.03'));
        self::assertTrue($payments['VES']->exactValue('payment')->isEqualTo('935.49'));
        self::assertTrue($payments['VES']->exactValue('change')->isZero());
        self::assertSame('935.49', \App\Services\Payments\Movement::row($payments['VES']->global_payment)['amount']);
        self::assertTrue($invoice->exactBalance()->isZero());
        self::assertTrue($invoice->exactValue('total_payable')->isEqualTo('1899.02'));
        self::assertSame(1, $invoice->taxes()->where('tax_kind','IGTF')->count());
        self::assertSame(2, $db->table('global_payments')->count());
    }

    public function test_spe_partial_sale_note_and_new_cash_settle_cumulative_igtf(): void
    {
        [$db, $app, $input] = $this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $company = Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode' => 'free_form', 'igtf_enabled' => true, 'igtf_rate' => 3])->save();
        FiscalProfileService::store($company, SpeProfiles::profile());
        $controller = new \App\Http\Controllers\Tenant\SaleNoteController();
        $input['exchange_rate_sale'] = '935.4819';
        $input['items'][0]['unit_price'] = '935.48';
        $input['total'] = '1870.96';
        $saleInput = array_replace($input, ['id' => null, 'series' => 'NV01', 'document_type_id' => '80', 'prefix' => 'NV', 'payments' => []]);
        $note = \App\Models\Tenant\SaleNote::create($controller->mergeData($saleInput));
        foreach ($input['items'] as $line) $note->items()->create($line);
        $controller->savePayments($note, [['date_of_payment' => '2026-09-10', 'payment_method_type_id' => '10',
            'payment_destination_id' => 'cash', 'currency_type_id' => 'USD', 'original_amount' => '1', 'quoted_tax_amount'=>'0.03',
            'exchange_rate' => '935.4819', 'payment' => '935.48']]);

        $source = $note->payments()->firstOrFail();
        self::assertTrue($source->exactValue('original_amount')->isEqualTo('1'));
        self::assertTrue($source->exactValue('payment')->isEqualTo('935.48'));
        self::assertTrue($source->exactValue('tax_amount')->isEqualTo('0.03'));
        self::assertTrue(\App\Support\Exact\SaleNoteBalance::values($note->fresh())['total_difference']->isEqualTo('935.48'));
        self::assertSame(0, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());

        $input['sale_note_id'] = $note->id;
        $input['payments'] = [
            \App\Http\Resources\Tenant\SaleNoteResource::getTransformPayments(collect([$source]))->first(),
            ['operation_key' => (string) Str::uuid(), 'date_of_payment' => '2026-09-10', 'payment_method_type_id' => '10',
                'payment_destination_id' => 'cash', 'currency_type_id' => 'USD', 'exchange_rate' => '935.4819',
                'original_amount' => '1.00', 'payment' => '935.48', 'tendered_amount' => '1.03', 'quoted_tax_amount' => '0.03'],
        ];
        $save = fn (array $data) => (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($data)->getDocument()->fresh();
        self::assertSame(0, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());

        $invoice = $save($input);
        self::assertTrue($invoice->exactBalance()->isZero());
        self::assertTrue($invoice->exactValue('total_payable')->isEqualTo('1927.09'));
        self::assertSame(2, $db->table('global_payments')->count());
        self::assertSame(2, $invoice->taxes()->where('tax_kind', 'IGTF')->count());
        $applications = $invoice->payments()->whereNotNull('receipt_parent_id')->orderBy('id')->get();
        self::assertSame(['28.06', '28.07'], $applications->map(fn ($row) => D::represent($row->exactValue('payment'), 2, true))->all());
        self::assertTrue($applications->last()->exactValue('payment_adjustment')->isEqualTo('0.005543'));
        self::assertSame($source->getRawOriginal(), $source->fresh()->getRawOriginal());
    }

    public function test_spe_paid_cash_usd_sale_note_collects_at_payment_and_keeps_one_principal_movement(): void
    {
        [$db, $app, $input] = $this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $company = Company::firstOrFail();
        $company->forceFill(['igtf_enabled' => true, 'igtf_rate' => 3])->save();
        FiscalProfileService::store($company, SpeProfiles::profile());
        $controller = new \App\Http\Controllers\Tenant\SaleNoteController();
        $input['exchange_rate_sale'] = '935.4819';
        $input['items'][0]['unit_price'] = '935.48';
        $input['total'] = '1870.96';
        $saleInput = array_replace($input, ['id' => null, 'series' => 'NV01', 'document_type_id' => '80', 'prefix' => 'NV', 'payments' => []]);
        $note = \App\Models\Tenant\SaleNote::create($controller->mergeData($saleInput));
        foreach ($input['items'] as $line) $note->items()->create($line);
        $controller->savePayments($note, [['date_of_payment' => '2026-09-10', 'payment_method_type_id' => '10',
            'payment_destination_id' => 'cash', 'currency_type_id' => 'USD', 'original_amount' => '2', 'tendered_amount'=>'2.06', 'quoted_tax_amount'=>'0.06',
            'exchange_rate' => '935.4819', 'payment' => '1870.96']]);

        $source = $note->payments()->firstOrFail();
        self::assertTrue($source->exactValue('original_amount')->isEqualTo('2'));
        self::assertTrue($source->exactValue('payment')->isEqualTo('1870.96'));
        self::assertTrue($source->exactValue('tax_amount')->isEqualTo('0.06'));
        self::assertSame('2.06', \App\Services\Payments\Movement::row($source->global_payment)['amount']);
        config(['view.compiled'=>sys_get_temp_dir().'/'.$this->database.'/sale-note-igtf-views', 'view.paths'=>[base_path('resources/views')],
            'filesystems.disks.public'=>['driver'=>'local','root'=>sys_get_temp_dir()]]);
        mkdir(config('view.compiled'), 0777, true);
        $app->register(\Illuminate\View\ViewServiceProvider::class);
        foreach (['a4','a5','ticket_58','ticket_80'] as $format) {
            $html = (new \App\CoreFacturalo\Template())->pdf('default', 'sale_note', Company::active(), $note->fresh(), $format, ['is_preview'=>false]);
            $text = preg_replace('/\s+/u', ' ', strip_tags($html));
            self::assertStringContainsString('IGTF USD 0.06', $text, $format);
            self::assertStringContainsString('Recibido USD 2.06', $text, $format);
            self::assertSame(1, substr_count($text, 'TOTAL CON IGTF'), $format);
            self::assertStringContainsString('1927.09', str_replace(',', '', $text), $format);
        }
        self::assertSame('0.06', \App\Services\Payments\Movement::row($source->global_payment)['tax']);
        $this->assertPrintedSaleNoteTickets($note, [
            'Recibido USD 2.06', 'Principal USD 2.00', 'IGTF USD 0.06',
            'IGTF PERCIBIDO: Bs. 56.13', 'TOTAL CON IGTF: Bs. 1,927.09', 'SALDO: Bs. 0.00',
        ]);
        self::assertSame('2.06', $source->getRowResourceCashPayment()['payment']);
        self::assertSame('USD', $source->getRowResourceCashPayment()['currency_type_id']);
        self::assertTrue(\App\Support\Exact\SaleNoteBalance::values($note->fresh())['total_difference']->isZero());
        self::assertSame(0, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());

        $input['sale_note_id'] = $note->id;
        $input['payments'] = [\App\Http\Resources\Tenant\SaleNoteResource::getTransformPayments(collect([$source]))->first()];
        $company->forceFill(['igtf_rate'=>5])->save();
        $save = fn (array $data) => (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($data)->getDocument()->fresh();
        $invoice = $save($input);
        self::assertTrue($invoice->exactBalance()->isZero());
        self::assertSame('1927.09', \App\Support\Exact\Decimal::represent($invoice->exactValue('total_payable'), 2, true));
        self::assertSame(1, $invoice->taxes()->where('tax_kind', 'IGTF')->count());
        self::assertSame((string) $source->id, $invoice->payments->first()->payment_method_snapshot['receipt_origin']['id']);
        self::assertSame($source->getRawOriginal(), $source->fresh()->getRawOriginal());

        self::assertTrue($invoice->taxes->first()->exactValue('percentage')->isEqualTo('3'));
        self::assertTrue($invoice->payments->first()->exactValue('tax_amount')->isEqualTo('0.06'));
        self::assertSame(1, $db->table('global_payments')->count());

        try {
            $save($input);
            self::fail('No se puede facturar ni cobrar otra vez la misma nota.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('sale_notes_relateds', $exception->errors());
        }
        self::assertSame(1, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());
    }

    public function test_spe_paid_cash_usd_sale_note_legacy_requires_collection_and_keeps_one_principal_movement(): void
    {
        [$db, $app, $input] = $this->bootHkaFixture();
        $db->table('configurations')->update(['auto_send_hka' => false]);
        $company = Company::firstOrFail();
        $company->forceFill(['igtf_enabled' => true, 'igtf_rate' => 3])->save();
        FiscalProfileService::store($company, SpeProfiles::profile());
        $controller = new \App\Http\Controllers\Tenant\SaleNoteController();
        $input['exchange_rate_sale'] = '935.4819';
        $input['items'][0]['unit_price'] = '935.48';
        $input['total'] = '1870.96';
        $saleInput = array_replace($input, ['id' => null, 'series' => 'NV01', 'document_type_id' => '80', 'prefix' => 'NV', 'payments' => []]);
        $note = \App\Models\Tenant\SaleNote::create($controller->mergeData($saleInput));
        foreach ($input['items'] as $line) $note->items()->create($line);
        $controller->savePayments($note, [['date_of_payment' => '2026-09-10', 'payment_method_type_id' => '10',
            'payment_destination_id' => 'cash', 'currency_type_id' => 'USD', 'original_amount' => '2', 'quoted_tax_amount'=>'0.06',
            'exchange_rate' => '935.4819', 'payment' => '1870.96']]);

        $source = $note->payments()->firstOrFail();
        self::assertTrue($source->exactValue('original_amount')->isEqualTo('2'));
        self::assertTrue($source->exactValue('payment')->isEqualTo('1870.96'));
        // Historical payments predate the receipt-level fiscal snapshot.
        $snapshot = $source->calculation_snapshot;
        unset($snapshot['sale_note_igtf']);
        foreach (['tax_amount','tax_exact','document_tax','total_tendered'] as $key) unset($snapshot['values'][$key]);
        $db->table('sale_note_payments')->where('id', $source->id)->update(['calculation_snapshot'=>json_encode($snapshot)]);
        $source = $source->fresh();
        self::assertTrue(\App\Support\Exact\SaleNoteBalance::values($note->fresh())['total_difference']->isZero());
        self::assertSame(0, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());

        $request = new \Illuminate\Http\Request([
            'codigo_tipo_documento' => '01', 'serie_documento' => 'FF01', 'numero_documento' => '#',
            'fecha_de_emision' => '2026-09-10', 'hora_de_emision' => '12:00:00',
            'fecha_de_vencimiento' => '2026-09-10', 'codigo_condicion_de_pago' => '01',
        ]);
        $this->saleNoteIgtfQuote(fn () => (new \App\Http\Controllers\Tenant\Api\SaleNoteController())->generateCPE($request, $note->id), '0.06');
        self::assertSame(0, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());
        self::assertNull($note->fresh()->document_id);

        $input['sale_note_id'] = $note->id;
        $input['payments'] = [\App\Http\Resources\Tenant\SaleNoteResource::getTransformPayments(collect([$source]))->first()];
        $input['sale_note_igtf_confirmation'] = 'invalid-approval';
        $save = fn (array $data) => (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($data)->getDocument()->fresh();
        $input['sale_note_igtf_confirmation'] = $this->saleNoteIgtfQuote(fn () => $save($input), '0.06');
        self::assertSame(0, $db->table('documents')->count());
        self::assertSame(1, $db->table('global_payments')->count());

        $invoice = $save($input);
        self::assertTrue($invoice->exactBalance()->isZero());
        self::assertSame('1927.09', \App\Support\Exact\Decimal::represent($invoice->exactValue('total_payable'), 2, true));
        self::assertSame(1, $invoice->taxes()->where('tax_kind', 'IGTF')->count());
        self::assertSame((string) $source->id, $invoice->payments->first()->payment_method_snapshot['receipt_origin']['id']);
        self::assertSame($source->getRawOriginal(), $source->fresh()->getRawOriginal());

        $taxReceipt = $invoice->payments()->whereNull('receipt_parent_id')->where('igtf_status', 'subject')->firstOrFail();
        self::assertTrue($taxReceipt->exactValue('original_amount')->isZero());
        self::assertTrue($taxReceipt->exactValue('tax_amount')->isEqualTo('0.06'));
        self::assertTrue($taxReceipt->exactValue('payment')->isZero());
        self::assertSame('USD', $taxReceipt->global_payment->payment->currency_type_id);
        self::assertSame('0.06', \App\Services\Payments\Movement::row($taxReceipt->global_payment)['amount']);
        self::assertSame(2, $db->table('global_payments')->count());

        try {
            $save($input);
            self::fail('No se puede facturar ni cobrar otra vez la misma nota.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            self::assertArrayHasKey('sale_notes_relateds', $exception->errors());
        }
        self::assertSame(1, $db->table('documents')->count());
        self::assertSame(2, $db->table('global_payments')->count());
    }

    private function saleNoteIgtfQuote(callable $convert, string $amount): string
    {
        try {
            $convert();
            self::fail('La factura no se puede emitir hasta confirmar el cobro de IGTF.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
            $quote = $exception->getResponse()->getData(true);
            self::assertSame(409, $exception->getResponse()->getStatusCode());
            self::assertSame('SALE_NOTE_IGTF_REQUIRED', $quote['code']);
            self::assertSame($amount, $quote['collection']['amount']);
            self::assertSame('USD', $quote['collection']['currency']);
            return $quote['collection']['confirmation'];
        }
    }

    private function fakeSpeHka($db, $app, &$sent, &$mode): void
    {
        $app->make(\Illuminate\Http\Client\Factory::class)->preventStrayRequests();
        $app->make(\Illuminate\Http\Client\Factory::class)->fake(function ($request) use ($db, &$sent, &$mode) {
            self::assertSame(0, $db->transactionLevel());
            if (str_ends_with($request->url(), '/Autenticacion')) return Http::response(['token'=>'private-demo-token','expiracion'=>date('c',time()+3600)]);
            if (str_ends_with($request->url(), '/DescargaArchivo')) {
                $pdf=new \FPDF();$pdf->AddPage();$pdf->SetFont('Helvetica','',12);$pdf->Text(10,15,'Synthetic HKA PDF');
                return Http::response(['codigo'=>'200','archivo'=>base64_encode($pdf->Output('S'))]);
            }
            if (str_ends_with($request->url(), '/EstadoDocumento')) {
                $identity=$request->data();
                $stored=\App\Models\Tenant\DocumentEmission::whereRaw("REPLACE(operation_key COLLATE \"C\", '-', '') = ?",[$identity['transaccionId']])->firstOrFail();
                $identity=$stored->payload['documentoElectronico']['encabezado']['identificacionDocumento'];
                return Http::response(['codigo'=>'200','estado'=>$identity+['estadoDocumento'=>'Procesado','numeroControl'=>'00-'.str_pad((string)(10000+(int)($identity['numeroDocumento'] ?? '0')+(($identity['tipoDocumento'] ?? '01')==='03'?20000:0)),8,'0',STR_PAD_LEFT)]]);
            }
            if (str_ends_with($request->url(), '/AplicarRetencion')) return Http::response(['codigo'=>'200','infoRetencion'=>null]);
            $identity=$request['documentoElectronico']['encabezado']['identificacionDocumento'];$sent[]=$identity;
            if ($mode==='timeout') throw new \Illuminate\Http\Client\ConnectionException('private-demo-token');
            if ($mode==='rejected') return Http::response(['codigo'=>'203','validaciones'=>['1015']]);
            return Http::response(['codigo'=>'200','resultado'=>$identity+['numeroControl'=>'00-'.str_pad((string)(10000+(int)($identity['numeroDocumento'] ?? '0')+(($identity['tipoDocumento'] ?? '01')==='03'?20000:0)),8,'0',STR_PAD_LEFT), 'urlConsulta'=>'https://example.test/qa/'.$identity['transaccionId']]]);
        });
    }

    public function test_spe_buyer_and_commercial_issuer_matrix_in_common_web_pos_garage_persistence(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$sent=[];$mode='confirmed';$this->fakeSpeHka($db,$app,$sent,$mode);
        config(['hka_credit_invoices.demo_no_advance_verified'=>true]);
        $company=Company::firstOrFail();$company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        FiscalProfileService::store($company,SpeProfiles::profile());
        $profiles=[
            'natural'=>SpeProfiles::profile(['rif'=>'V-23456789-0','nature'=>'natural','iva_agent_basis'=>'none']),
            'personal_firm'=>SpeProfiles::profile(['rif'=>'V-23456789-1','nature'=>'natural','personal_firm'=>true]),
            'legal'=>SpeProfiles::profile(['rif'=>'J-23456789-2']),
        ];
        foreach(SpecialTaxpayerPolicy::PUBLIC_KINDS as $i=>$kind) $profiles[$kind]=SpeProfiles::profile(['rif'=>'G-23456789-'.($i+3),'nature'=>'public','public_kind'=>$kind,'iva_agent_basis'=>'SNAT/2013/0029']);
        $buyers=[];
        foreach($profiles as $name=>$profile){
            $person=Person::create(['type'=>'customers','identity_document_type_id'=>$profile['nature']==='natural'?'1':($profile['nature']==='public'?'G':'6'),
                'number'=>(string)(24000000+count($buyers)),'name'=>'DEMO '.$name,'country_id'=>'VE','address'=>'DEMO Caracas','email'=>'qa@example.test']);
            FiscalProfileService::store($person,$profile);$buyers[$name]=$person;
        }
        $currencies = $this->invoiceTestCurrencies();
        foreach($buyers as $name=>$buyer) foreach(['WEB','POS','GARAGE'] as $channel) foreach($currencies as $currency) foreach(['01','02'] as $condition){
            $case=array_replace($input,['source_module'=>$channel,'customer_id'=>$buyer->id,'customer'=>$buyer->toArray(),'currency_type_id'=>$currency,'exchange_rate_sale'=>'40.12345678',
                'payment_condition_id'=>$condition,'external_id'=>(string)Str::uuid(), 'payments'=>$condition==='02'?[]:[['payment'=>232,'date_of_payment'=>'2026-09-10','payment_method_type_id'=>$currency==='USD'?'10':'01','financial_intermediation'=>'none']],
                'fee'=>$condition==='02'?[['date'=>'2026-10-10','currency_type_id'=>$currency,'amount'=>232]]:[]]);
            $db->beginTransaction();$before=count($sent);$engine=new \App\CoreFacturalo\Facturalo();if($channel==='WEB')$engine->forWebDocuments();
            $doc=$engine->save($case)->getDocument()->fresh();self::assertSame($before,count($sent));$db->commit();$doc=$doc->fresh();
            self::assertSame('confirmed',$doc->emission->status,$name.' '.$channel.' '.$currency.' '.$condition);
            self::assertSame($profiles[$name]['rif'],$doc->customer->fiscal_profile->rif);
            $payload=$doc->emission->payload['documentoElectronico'];self::assertArrayNotHasKey('regimenEspTributacion',$payload['encabezado']['identificacionDocumento']);
            self::assertSame($profiles[$name]['rif'],$payload['encabezado']['comprador']['numeroIdentificacion']);
            self::assertSame($condition==='02'?'Crédito':'Contado',$payload['encabezado']['identificacionDocumento']['tipoDePago']);
            self::assertEquals($condition==='02'?232:0,$doc->balance);
            self::assertCount($condition==='02'?0:1,$doc->payments->whereNull('receipt_parent_id'));
            self::assertEquals($condition==='01'&&$currency==='USD'?6.96:0,$doc->taxes()->where('tax_kind','IGTF')->sum('amount'));
            self::assertCount($condition==='02'?1:0,$doc->fee);
        }
        self::assertCount(54 * count($currencies), $sent);
        $control=Person::findOrFail($input['customer_id']);
        foreach(['natural','personal_firm','legal'] as $nature){
            $company->number=($nature==='legal'?'J':'V').'123456789';$company->save();
            FiscalProfileService::store($company,SpeProfiles::profile(['rif'=>($nature==='legal'?'J':'V').'-12345678-9','nature'=>$nature==='legal'?'legal':'natural','personal_firm'=>$nature==='personal_firm','iva_agent_basis'=>$nature==='natural'?'none':'SNAT/2025/000054']));
            foreach(['WEB','POS','GARAGE'] as $channel)foreach($currencies as $currency)foreach(['01','02']as$condition){
                $case=array_replace($input,['source_module'=>$channel,'currency_type_id'=>$currency,'payment_condition_id'=>$condition,'external_id'=>(string)Str::uuid(),
                    'payments'=>$condition==='02'?[]:[['date_of_payment'=>'2026-09-10','payment_method_type_id'=>$currency==='USD'?'10':'01','payment'=>232,'financial_intermediation'=>'none']]]);
                $doc=(new \App\CoreFacturalo\Facturalo)->save($case)->getDocument()->fresh();self::assertSame('confirmed',$doc->emission->status);self::assertSame($nature==='legal'?'legal':'natural',$doc->issuer['fiscal_profile']['nature']);
            }
        }
        self::assertCount(72 * count($currencies), $sent);
        $before=count($sent);$db->beginTransaction();(new \App\CoreFacturalo\Facturalo)->save($case);$db->rollBack();self::assertSame($before,count($sent));
        $frozen=$doc->emission->payload;FiscalProfileService::store($company,SpeProfiles::profile(['effective_from'=>'2026-09-11','spe'=>false,'iva_agent_basis'=>'none']));
        self::assertSame($frozen,$doc->fresh()->emission->payload);self::assertTrue($doc->fresh()->issuer['fiscal_profile']['spe']);
        self::assertFalse(FiscalProfileService::at($company,'2026-09-11')['spe']);self::assertTrue(FiscalProfileService::at($company,'2026-09-10')['spe']);
        foreach(['rejected','timeout']as$failure){$mode=$failure;$doc=(new \App\CoreFacturalo\Facturalo)->save($case)->getDocument()->fresh();self::assertSame($failure==='timeout'?'uncertain':'rejected',$doc->emission->status);self::assertEquals(232,$doc->balance);}
    }

    public function test_spe_real_collection_context_retentions_notes_freeze_and_recovery(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$sent=[];$mode='confirmed';$this->fakeSpeHka($db,$app,$sent,$mode);
        $company=Company::firstOrFail();FiscalProfileService::store($company,SpeProfiles::profile());
        $buyer=Person::findOrFail($input['customer_id']);FiscalProfileService::store($buyer,SpeProfiles::profile(['rif'=>'V-12345678-9','nature'=>'natural','personal_firm'=>true]));
        $company->forceFill(['igtf_enabled'=>true,'igtf_rate'=>3])->save();
        $input['payments']=[];$input['payment_condition_id']='02';
        $doc=(new \App\CoreFacturalo\Facturalo)->save($input)->getDocument()->fresh();self::assertEquals(232,$doc->balance);
        $voucher=SpeProfiles::voucher($doc)+['tax_kind'=>'IVA','voucher_number'=>'20260900000001','voucher_date'=>'2026-09-10','agent_id'=>$buyer->id,'base'=>32,'percentage'=>75,'amount'=>24,'currency_type_id'=>'VES','exchange_rate'=>1];
        $retention=FiscalDocumentPersistence::retention($doc,$voucher);self::assertEquals(208,$doc->fresh()->balance);self::assertCount(0,$doc->payments);
        foreach(['duplicate'=>['operation_key'=>(string)Str::uuid()], 'wrong_rate'=>['voucher_number'=>'20260900000002','percentage'=>50,'amount'=>16], 'wrong_rif'=>['voucher_number'=>'20260900000003','agent_rif'=>'J-99999999-9'], 'wrong_control'=>['invoice_control'=>'00-00000001'], 'missing_support'=>['attachment'=>null], 'excess_75'=>['voucher_number'=>'20260900000004','base'=>8,'amount'=>6]]as$changes){
            try{FiscalDocumentPersistence::retention($doc,array_replace($voucher,$changes));self::fail('Invalid voucher persisted');}catch(ValidationException $e){self::assertNotEmpty($e->errors());}
        }
        $pay=['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'10','currency_type_id'=>'USD','exchange_rate'=>'10.00000001','original_amount'=>5,'financial_intermediation'=>'none','operation_key'=>(string)Str::uuid()];
        $before=count($sent);$db->beginTransaction();$payment=FiscalDocumentPersistence::payment($doc,$pay);self::assertSame($before,count($sent));$db->commit();
        $tax=\App\Models\Tenant\DocumentTax::where('document_payment_id',$payment->id)->firstOrFail();$note=Document::findOrFail($tax->document_id);
        self::assertSame('confirmed',$note->emission->status);self::assertTrue(HkaIgtfNote::applies($note));self::assertCount(0,$note->items);self::assertEquals(0,$note->total_igv);self::assertSame('1.5000000015',$note->total);self::assertEquals(158,$doc->fresh()->balance);
        // ######## INICIO CALCULOS EXACTOS SAB ########
        self::assertSame('1.5',$note->total_payable);
        self::assertTrue($note->exactBalance()->isZero());
        self::assertSame('-3/2000000000',(string)$note->payments->first()->exactValue('payment_adjustment'));
        $receiptRows=(new \App\Http\Resources\Tenant\DocumentPaymentCollection($note->payments))->toArray(\Illuminate\Http\Request::create('/'));
        self::assertSame($payment->id,$receiptRows->first()['receipt_parent_id']);
        $reportDetail=\App\CoreFacturalo\Helpers\Template\TemplateHelper::getDetailedPayment($note);
        self::assertSame('Aplicación IGTF',$reportDetail['PAGOS'][0]['kind']);
        self::assertStringContainsString('Aplicación IGTF',$reportDetail['PAGOS'][0]['display']);
        self::assertStringContainsString('Aplicado VES 1.5',$reportDetail['PAGOS'][0]['display']);
        self::assertStringNotContainsString('Recibido',$reportDetail['PAGOS'][0]['display']);
        $currentRows=(new \Modules\Report\Http\Resources\DocumentCollection(new \Illuminate\Database\Eloquent\Collection([$note->fresh()])))
            ->toArray(\Illuminate\Http\Request::create('/'));
        self::assertSame('1.50',$currentRows[0]['total']);
        self::assertSame(['n'=>'3000000003','d'=>'2000000000'],$currentRows[0]['report_total_fractions']['total']);
        $rejectedNote=clone $note; $rejectedNote->state_type_id='09';
        $rejectedRows=(new \Modules\Report\Http\Resources\DocumentCollection(new \Illuminate\Database\Eloquent\Collection([$rejectedNote])))
            ->toArray(\Illuminate\Http\Request::create('/'));
        foreach (['total','total_taxed','total_igv','total_charge'] as $field) self::assertSame('0.00',$rejectedRows[0][$field]);
        config(['view.compiled'=>sys_get_temp_dir().'/'.$this->database.'/igtf-report-views', 'view.paths'=>[base_path('resources/views')]]);
        mkdir(config('view.compiled'),0777,true);
        $app->register(\Illuminate\View\ViewServiceProvider::class);
        $app['view']->addNamespace('report',base_path('modules/Report/Resources/views'));
        $report=new \Modules\Report\Http\Controllers\ReportDocumentController();
        $filters=['period'=>'between_dates','date_start'=>'2026-01-01','date_end'=>'2027-01-01',
            'document_type_id'=>'08','seller_id'=>null,'person_id'=>null,'user_type'=>'admin'];
        $records=$report->getRecords($filters,Document::class)->where('id',$note->id)->get();
        $establishment=\App\Models\Tenant\Establishment::findOrFail($note->establishment_id);
        $categories=collect(); $categories_services=collect();
        $reportView='report::documents.report_pdf';
        $templateSource=file_get_contents(base_path('modules/Report/Resources/views/documents/report_pdf.blade.php'));
        preg_match_all('/\$columns->([a-zA-Z_]+)/',$templateSource,$matches);
        $columns=new \stdClass();
        foreach (array_unique($matches[1]) as $name) $columns->$name=(object)['title'=>$name,'visible'=>in_array($name,['payment_form','payment_method'],true)];
        $html=view($reportView,compact('records','company','establishment','filters','columns','categories','categories_services'))->render();
        self::assertStringContainsString('Aplicación IGTF',$html);
        self::assertStringContainsString('Aplicado VES 1.5',$html);
        self::assertStringNotContainsString('Recibido USD',$html);
        $pdf=new \Mpdf\Mpdf(['tempDir'=>sys_get_temp_dir(),'format'=>'A4-L']);
        $pdf->WriteHTML($html);
        $reportPdf=$pdf->Output('','S');
        self::assertStringStartsWith('%PDF-',$reportPdf);
        if ($dir=getenv('SAB_TICKET_EVIDENCE_DIR')) file_put_contents($dir.'/igtf-document-report.pdf',$reportPdf);
        foreach (['report_pdf_standard','report_pdf_simple'] as $viewName) {
            $rejectedRecords=new \Illuminate\Database\Eloquent\Collection([$rejectedNote]);
            $rejectedHtml=view('report::documents.'.$viewName,['records'=>$rejectedRecords,'company'=>$company,
                'establishment'=>$establishment,'filters'=>$filters])->render();
            $dom=new \DOMDocument(); @$dom->loadHTML('<?xml encoding="utf-8" ?>'.$rejectedHtml);
            $xpath=new \DOMXPath($dom);
            $rows=$xpath->query('//tbody/tr[td[contains(normalize-space(.), "'.$rejectedNote->series.'")]]');
            self::assertSame(1,$rows->length,$viewName);
            $cells=$xpath->query('./td',$rows->item(0));
            self::assertSame('0.00',trim($cells->item($cells->length-3)->textContent),$viewName.' base');
            self::assertSame('0.00',trim($cells->item($cells->length-2)->textContent),$viewName.' IVA');
            self::assertSame('0.00',trim($cells->item($cells->length-1)->textContent),$viewName.' total');
        }
        $changed=clone $note;$changed->total=$note->exactValue('total')->plus('0.000000000001');
        try { HkaIgtfNote::assertCollection($changed);self::fail('Una diferencia subcéntimo no acredita el impuesto original.'); }
        catch (ValidationException $error) { self::assertArrayHasKey('payment',$error->errors()); }
        // ######## FIN CALCULOS EXACTOS SAB ########
        self::assertSame('03',$note->emission->payload['documentoElectronico']['encabezado']['identificacionDocumento']['tipoDocumento']);
        self::assertSame('98',$note->emission->payload['documentoElectronico']['encabezado']['identificacionDocumento']['tipoTransaccion']);
        self::assertSame($doc->control_number,$note->note->data_affected_document->control_number);
        self::assertEquals(0,$note->payments->first()->cash_received_amount);
        self::assertStringStartsWith('%PDF-',app(HkaPdf::class)->download($note,'a4'));self::assertStringStartsWith('%PDF-',app(HkaPdf::class)->download($note,'a5'));
        $frozen=$payment->fresh()->fiscal_context;FiscalProfileService::store($company,SpeProfiles::profile(['effective_from'=>'2026-09-11','revoked_at'=>'2026-09-11']));
        self::assertSame($payment->id,FiscalDocumentPersistence::payment($doc,$pay)->id);self::assertSame($frozen,$payment->fresh()->fiscal_context);
        try{FiscalDocumentPersistence::reverse($payment,'Must require fiscal adjustment');self::fail('Confirmed note was reversed');}catch(ValidationException $e){self::assertArrayHasKey('document',$e->errors());}
        self::assertNull($payment->fresh()->reversed_at);
        $noTax=FiscalDocumentPersistence::payment($doc,array_replace($pay,['operation_key'=>(string)Str::uuid(),'date_of_payment'=>'2026-09-11','original_amount'=>1]));self::assertEquals(0,$noTax->tax_amount);
        // ######## INICIO INTERMEDIACION AUTOMATICA DEL COBRO ########
        $account=\App\Models\Tenant\BankAccount::create(['bank_id'=>$db->table('banks')->value('id'),'description'=>'USD','number'=>'SPE-BANK','currency_type_id'=>'USD','initial_balance'=>'0']);
        $db->table('payment_method_types')->where('id','13')->update(['is_active'=>1,'bank_account_id'=>$account->id]);
        $bank=FiscalDocumentPersistence::payment($doc,array_replace($pay,['operation_key'=>(string)Str::uuid(),'payment_method_type_id'=>'13','payment_destination_id'=>$account->id,'original_amount'=>1,'financial_intermediation'=>'financial_institution']));self::assertEquals(0,$bank->tax_amount);
        // ######## FIN INTERMEDIACION AUTOMATICA DEL COBRO ########
        $ves=FiscalDocumentPersistence::payment($doc,['date_of_payment'=>'2026-09-10','payment_method_type_id'=>'01','payment'=>10]);self::assertEquals(0,$ves->tax_amount);
        // ######## INICIO RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
        $beforeException=$db->table('document_payments')->count();
        try { FiscalDocumentPersistence::payment($doc,array_replace($pay,['operation_key'=>(string)Str::uuid(),'original_amount'=>1,'igtf_status'=>'exempt','exception_basis'=>'DEMO reviewed provision','exemption_reason'=>'DEMO exemption evidence']));self::fail('La excepción retirada fue aceptada.'); }
        catch (ValidationException $error) { self::assertArrayHasKey('igtf_status',$error->errors()); }
        self::assertSame($beforeException,$db->table('document_payments')->count());
        // ######## FIN RETIRADA DE EXCEPCION ADMINISTRATIVA IGTF ########
        $company->fiscal_emission_mode='free_form';$company->save();
        $modePayment=FiscalDocumentPersistence::payment($doc,array_replace($pay,['operation_key'=>(string)Str::uuid(),'original_amount'=>1]));
        $modeTax=\App\Models\Tenant\DocumentTax::where('document_payment_id',$modePayment->id)->firstOrFail();$modeNote=Document::findOrFail($modeTax->document_id);
        self::assertSame($doc->fiscal_emission_mode,$modeNote->fiscal_emission_mode);self::assertSame($doc->fiscal_environment,$modeNote->fiscal_environment);self::assertSame('not_requested',$modeNote->emission->status);
        $company->fiscal_emission_mode='digital';$company->save();HkaIgtfNote::resume($doc);self::assertSame('confirmed',$modeNote->fresh()->emission->status);
        // Defer a note while its parent lacks confirmation; later resume automatically.
        $company->fiscal_credentials=null;$company->save();$later=(new \App\CoreFacturalo\Facturalo)->save($input)->getDocument()->fresh();
        $pendingPayment=FiscalDocumentPersistence::payment($later,array_replace($pay,['operation_key'=>(string)Str::uuid()]));
        $pendingTax=\App\Models\Tenant\DocumentTax::where('document_payment_id',$pendingPayment->id)->firstOrFail();$pendingNote=Document::findOrFail($pendingTax->document_id);
        self::assertSame('not_requested',$pendingNote->emission->status);self::assertEquals(182,$later->fresh()->balance);
        $company->fiscal_credentials=json_encode(['usuario'=>'test-user','clave'=>'test-secret']);$company->save();app(HkaEmission::class)->send($later);
        self::assertSame('confirmed',$pendingNote->fresh()->emission->status);
        $snapshot=$retention->fresh()->fiscal_context;FiscalProfileService::store($buyer,SpeProfiles::profile(['rif'=>'V-12345678-9','nature'=>'natural','personal_firm'=>true,'effective_from'=>'2026-09-11','spe'=>false,'iva_agent_basis'=>'none']));self::assertSame($snapshot,$retention->fresh()->fiscal_context);
        $full=(new \App\CoreFacturalo\Facturalo)->save($input)->getDocument()->fresh();
        $v=array_replace(SpeProfiles::voucher($full)+$voucher,['voucher_number'=>'20260900000009','percentage'=>100,'amount'=>32,'fiscal_context'=>['iva_100_basis'=>'portal_100','evidence_reference'=>'DEMO reviewed portal']]);
        self::assertEquals(32,FiscalDocumentPersistence::retention($full,$v)->applied_amount);
        self::assertEquals(200,$full->fresh()->balance);
    }

    public function test_spe_profile_admin_history_and_transaction_rollback(): void
    {
        [$db,$app,$input]=$this->bootHkaFixture();$company=Company::firstOrFail();$buyer=Person::findOrFail($input['customer_id']);
        $profile=SpeProfiles::profile();$db->beginTransaction();FiscalProfileService::store($company,$profile);$db->rollBack();self::assertSame(0,$db->table('fiscal_profile_versions')->count());self::assertNull($company->fresh()->fiscal_profile);
        FiscalProfileService::store($company,$profile);self::assertSame(1,$db->table('fiscal_profile_versions')->count());
        $user=auth()->user();$user->type='seller';
        try{FiscalProfileService::store($buyer,$profile);self::fail('Non-admin modified fiscal facts');}catch(\Symfony\Component\HttpKernel\Exception\HttpException $e){self::assertSame(403,$e->getStatusCode());}
        $user->type='admin';self::assertSame(1,$db->table('fiscal_profile_versions')->count());
        try{FiscalProfileService::store($company,array_replace($profile,['commercial_activity'=>false]));self::fail('Agent-only issuer was enabled');}catch(ValidationException $e){self::assertArrayHasKey('commercial_activity',$e->errors());}
    }
}
