<?php

namespace Tests\Unit;

use App\Models\Tenant\{Cash, Document, SaleNote, User};
use App\Services\Payments\CashLedger;
use App\Services\Sellnow\{SaleEffects, SaleOperations};
use Illuminate\Http\{JsonResponse, Request};
use Illuminate\Support\Str;
use PHPUnit\Framework\TestCase;

class SellnowSalePersistenceTest extends TestCase
{
    private $fixture;
    private $db;
    private $app;
    private $input;

    protected function setUp(): void
    {
        if (getenv('SAB_POSTGRES_TESTS') !== '1') $this->markTestSkipped('Requiere PostgreSQL temporal descartable.');
        $this->fixture = new class extends FiscalEmissionSchemaTest {
            public bool $ready = false;
            public function start(): array { parent::setUp(); $this->ready=true; return (new \ReflectionMethod(parent::class,'bootHkaFixture'))->invoke($this); }
            public function stop(): void { parent::tearDown(); }
        };
        [$this->db,$this->app,$this->input] = $this->fixture->start();
        $migration = require base_path('database/migrations/tenant/2026_08_17_000346_create_sellnow_sales_table.php');
        $migration->up();
        $this->db->table('configurations')->update(['auto_send_hka'=>false,'auto_send_pdf_email'=>false]);
        \Carbon\Carbon::setTestNow('2026-09-10 12:00:00');
        Request::macro('validate', function ($rules) { return validator($this->all(), $rules)->validate(); });
        $factory=$this->createMock(\Illuminate\Contracts\Routing\ResponseFactory::class);
        $factory->method('json')->willReturnCallback(fn($data,$status=200)=>new JsonResponse($data,$status));
        $this->app->instance(\Illuminate\Contracts\Routing\ResponseFactory::class,$factory);
        $this->app->register(\Illuminate\Routing\RoutingServiceProvider::class);
        $this->app['router']->get('downloads/{model}/{type}/{external_id}/{format?}',fn()=>null)->name('tenant.download.external_id');
        $this->app['router']->getRoutes()->refreshNameLookups();
        // Rendering and actual delivery have their own tests. The business path,
        // fiscal normalization, numbering, payments, stock and ledger are real.
        $this->app->instance(SaleEffects::class, new class extends SaleEffects {
            protected function execute($sale, string $effect) { return null; }
        });
    }

    protected function tearDown(): void
    {
        \Carbon\Carbon::setTestNow();
        if ($this->fixture && $this->fixture->ready) $this->fixture->stop();
        parent::tearDown();
    }

    private function envelope(string $kind = 'document', ?int $cashId = null): array
    {
        $input = $this->input;
        $input['actions']=['send_email'=>false,'format_pdf'=>'ticket','auto_print'=>false];
        $input['operation_type_id']='0101';
        $input['date_of_due']=$input['invoice']['date_of_due'];
        $input['payments'][0] += ['payment_destination_id'=>'cash','currency_type_id'=>'VES','original_amount'=>'232','exchange_rate'=>'1',
            'operation_key'=>(string)Str::uuid()];
        if ($kind === 'document') {
            $payload=\App\CoreFacturalo\Requests\Inputs\Transform\DocumentWebTransform::transform($input);
            $payload['datos_del_cliente_o_receptor']['codigo_pais']='VE';
            $payload['datos_del_cliente_o_receptor']['ubigeo']='000619';
        } else {
            $payload=array_replace($input,['id'=>null,'number'=>null,
                'series_id'=>$this->db->table('series')->where('document_type_id','80')->value('id'),
                'document_type_id'=>'80','prefix'=>'NV','force_create_if_not_exist'=>false,'type_period'=>null,'quantity_period'=>0]);
        }
        $payload['source_module']='VENDEYA';
        return ['client_sale_id'=>(string)Str::uuid(),'device_id'=>(string)Str::uuid(),'recorded_at'=>'2026-09-10T12:00:00-04:00',
            'cash_id'=>$cashId ?? Cash::where('user_id',auth()->id())->where('state',true)->value('id'),
            'kind'=>$kind,'payload'=>$payload];
    }

    private function configureBlankSeries(string $type, int $establishmentId, int $start): int
    {
        $id = $this->db->table('series')->insertGetId([
            'establishment_id' => $establishmentId, 'document_type_id' => $type, 'number' => '',
        ]);
        $this->db->table('series_configurations')->insert([
            'series_id' => $id, 'document_type_id' => $type, 'series' => '', 'number' => $start,
        ]);
        return $id;
    }

    public function test_benahiapos_sale_note_igtf_is_confirmed_once_and_rejects_a_stale_quote(): void
    {
        $company = \App\Models\Tenant\Company::firstOrFail();
        $company->forceFill(['igtf_enabled'=>true, 'igtf_rate'=>3])->save();
        \App\Services\Fiscal\FiscalProfileService::store($company, \Tests\Support\SpeProfiles::profile());
        $operations = new SaleOperations();
        $envelope = $this->envelope('sale_note');
        $payload = json_decode(file_get_contents(base_path('tests/fixtures/benahiapos-sale-note-igtf.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach (['series_id','establishment_id','customer_id'] as $key) $payload[$key] = $envelope['payload'][$key];
        $payload['seller_id'] = auth()->id();
        $item = $this->input['items'][0];
        $payload['items'][0]['item_id'] = $item['item_id'];
        $payload['items'][0]['item'] = $item['item'];
        $payload['expected_calculation']['items'][0]['item_id'] = (string)$item['item_id'];
        $payload['payments'][0]['payment_method_type_id'] = '10';
        $payload['expected_calculation']['payments'][0]['payment_method_type_id'] = '10';
        $payload['expected_calculation']['payments'][0]['cash_id'] = (string)$envelope['cash_id'];
        $envelope['payload'] = $payload;
        $before = $this->db->table('global_payments')->count();
        $stale = $envelope;
        $stale['client_sale_id'] = (string)Str::uuid();
        $stale['payload']['expected_calculation']['payments'][0]['tax_amount'] = '0.00';
        self::assertSame('needs_attention', $operations->submit($stale)->status);
        self::assertSame($before, $this->db->table('global_payments')->count());
        $sale = $operations->submit($envelope);
        self::assertSame('confirmed', $sale->status, json_encode($sale->error));
        $summary = $operations->view($sale)['result']['data']['receipt_summary'];
        self::assertSame('0.00', $summary['balance']);
        self::assertSame('1927.09', $summary['total_with_tax']);
        self::assertSame('56.13', $summary['tax_in_document_currency']);
        self::assertSame('2.06', $summary['payments'][0]['tendered_amount']);
        self::assertSame('0.06', $summary['payments'][0]['tax_amount']);
        self::assertSame('2.00', $summary['payments'][0]['original_amount']);
        self::assertSame($sale->sale_note_id, $operations->submit($envelope)->sale_note_id);
        self::assertSame($before + 1, $this->db->table('global_payments')->count());
    }

    public function test_benahiapos_exact_igtf_and_cash_survive_sync_and_retry(): void
    {
        $company = \App\Models\Tenant\Company::firstOrFail();
        $company->forceFill(['fiscal_emission_mode' => 'free_form', 'igtf_enabled' => true, 'igtf_rate' => 3])->save();
        \App\Services\Fiscal\FiscalProfileService::store($company, \Tests\Support\SpeProfiles::profile());
        $operations = new SaleOperations();
        // Requests captured from BenahiaPOS. Only tenant identifiers are mapped to the fixture.
        $fixture = json_decode(file_get_contents(base_path('tests/fixtures/benahiapos-igtf.json')), true, 512, JSON_THROW_ON_ERROR);
        foreach ($fixture['cases'] as $case => $data) {
            $envelope = $this->envelope();
            $payload = $fixture['invoice'] + $data;
            $payload['serie_documento'] = $envelope['payload']['serie_documento'];
            $payload['datos_del_cliente_o_receptor'] = $envelope['payload']['datos_del_cliente_o_receptor'];
            $payload['codigo_vendedor'] = auth()->id();
            $item = $this->input['items'][0];
            $payload['items'][0]['codigo_interno'] = $item['item']['internal_id'];
            $payload['items'][0]['unidad_de_medida'] = $item['item']['unit_type_id'];
            $payload['expected_calculation']['items'][0]['item_id'] = (string) $item['item_id'];
            foreach ($payload['pagos'] as $i => $payment) {
                $method = $payment['currency_type_id'] === 'USD' ? '10' : '01';
                $payload['pagos'][$i]['codigo_metodo_pago'] = $method;
                $payload['expected_calculation']['payments'][$i]['payment_method_type_id'] = $method;
                $payload['expected_calculation']['payments'][$i]['cash_id'] = (string) $envelope['cash_id'];
            }
            $envelope['payload'] = $payload;
            $before = $this->db->table('global_payments')->count();
            $sale = $operations->submit($envelope);
            self::assertSame('confirmed', $sale->status, $case.' '.json_encode($sale->error));
            $summary = $operations->view($sale)['result']['data']['receipt_summary'];
            self::assertSame('0.00', $summary['balance']);
            self::assertSame($payload['expected_calculation']['total_with_tax'], $summary['total_with_tax']);
            foreach (['currency_type_id', 'tendered_amount'] as $field) {
                self::assertSame(array_column($payload['pagos'], $field), array_column($summary['payments'], $field));
            }
            $saved = $this->snapshot();
            self::assertSame($sale->document_id, $operations->submit($envelope)->document_id);
            self::assertSame($saved, $this->snapshot());
            self::assertSame($before + count($payload['pagos']), $this->db->table('global_payments')->count());
        }
    }

    public function test_native_invoice_and_note_replays_do_not_duplicate_document_payments_stock_or_cash(): void
    {
        $operations = new SaleOperations();
        foreach (['document','sale_note'] as $kind) {
            $envelope=$this->envelope($kind);
            $before=$this->snapshot();
            $sale=$operations->submit($envelope);
            self::assertSame('confirmed',$sale->status,json_encode($sale->error));
            self::assertSame('not_requested',$sale->result['print']['reason']);
            $after=$this->snapshot();
            self::assertSame($before['documents']+($kind === 'document' ? 1 : 0),$after['documents']);
            self::assertSame($before['notes']+($kind === 'sale_note' ? 1 : 0),$after['notes']);
            self::assertSame($before['payments']+1,$after['payments']);
            self::assertSame($before['links']+1,$after['links']);
            self::assertSame($before['stock']-2,$after['stock']);
            $replay=$operations->submit($envelope);
            self::assertSame($sale->result['data']['id'],$replay->result['data']['id']);
            self::assertSame($after,$this->snapshot());
            if ($kind === 'document') {
                $summary = $operations->view($replay)['result']['data']['receipt_summary'];
                self::assertSame('232.00', $summary['principal_due']);
                self::assertSame('232.00', $summary['total_with_tax']);
                self::assertSame('0.00', $summary['balance']);
                self::assertSame('232.00', $summary['payments'][0]['tendered_amount']);
                self::assertSame('VES', $summary['payments'][0]['currency_type_id']);
                self::assertSame($after, $this->snapshot());
            }
            $envelope['payload']['additional_information']='Contenido distinto';
            try { $operations->submit($envelope); self::fail('La clave con otro contenido debe rechazarse.'); }
            catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $error) { self::assertSame(409,$error->getStatusCode()); }
            self::assertSame($after,$this->snapshot());
        }
        self::assertSame('464',CashLedger::report(Cash::findOrFail($sale->cash_id))['balances_by_currency']['VES']['final_balance']);
        self::assertNull(\App\Services\Sellnow\CashContext::current());
    }

    public function test_blank_note_ids_and_pdf_keys_are_scoped_to_the_branch(): void
    {
        $firstBranch = $this->input['establishment_id'];
        $details = (array) $this->db->table('establishments')->find($firstBranch);
        unset($details['id']);
        $secondBranch = $this->db->table('establishments')->insertGetId(array_replace($details, [
            'code' => '0001', 'description' => 'Second branch',
        ]));
        $warehouse = $this->db->table('warehouses')->insertGetId([
            'establishment_id' => $secondBranch, 'description' => 'Second warehouse',
        ]);
        $this->db->table('item_warehouse')->insert([
            'item_id' => $this->input['items'][0]['item_id'], 'warehouse_id' => $warehouse, 'stock' => 10,
        ]);
        $firstSeries = $this->configureBlankSeries('80', $firstBranch, 100);
        $secondSeries = $this->configureBlankSeries('80', $secondBranch, 100);
        $first = $this->envelope('sale_note');
        $first['payload']['series_id'] = $firstSeries;
        $operations = new SaleOperations();
        $firstSale = $operations->submit($first);
        self::assertSame('confirmed', $firstSale->status, json_encode($firstSale->error));

        $wrongBranch = $this->envelope('sale_note');
        $wrongBranch['payload']['series_id'] = $secondSeries;
        $before = $this->snapshot();
        $rejected = $operations->submit($wrongBranch);
        self::assertSame('VALIDATION_FAILED', $rejected->error['code']);
        self::assertSame($before, $this->snapshot());

        $user = User::create([
            'name' => 'Second seller', 'email' => 'second-branch@example.test', 'type' => 'seller',
            'password' => 'not-a-login-hash', 'establishment_id' => $secondBranch,
        ]);
        auth()->setUser($user);
        $cash = Cash::create(['user_id' => $user->id, 'state' => true, 'date_opening' => '2026-09-10',
            'time_opening' => '12:00:00', 'beginning_balance' => '0']);
        $this->db->transaction(fn () => CashLedger::open($cash, []));
        $second = $this->envelope('sale_note', $cash->id);
        $second['payload']['series_id'] = $secondSeries;
        $second['payload']['establishment_id'] = $secondBranch;
        $second['payload']['items'][0]['warehouse_id'] = $warehouse;
        $secondSale = $operations->submit($second);
        self::assertSame('confirmed', $secondSale->status, json_encode($secondSale->error));
        foreach ([$firstBranch => $firstSale, $secondBranch => $secondSale] as $branch => $sale) {
            $note = SaleNote::findOrFail($sale->sale_note_id);
            self::assertEquals($branch, $note->establishment_id);
            self::assertSame('', $note->series);
            self::assertSame('00000100', $sale->result['data']['number']);
            self::assertStringStartsWith('SIN_SERIE_S'.$branch.'-', $note->filename);
            self::assertStringStartsWith('00000100-', $sale->result['data_ws']['full_filename']);
        }
    }

    public function test_rejected_payload_rolls_back_all_business_writes_and_keeps_the_intent(): void
    {
        $envelope=$this->envelope();
        $envelope['payload']['codigo_tipo_moneda']='PEN';
        $before=$this->snapshot();
        $sale=(new SaleOperations())->submit($envelope);
        self::assertSame('needs_attention',$sale->status);
        self::assertSame('VALIDATION_FAILED',$sale->error['code']);
        self::assertSame($before,$this->snapshot());
        self::assertSame(1,$this->db->table('sellnow_sales')->count());
        $mismatch=$this->envelope();
        $mismatch['payload']['totales']['total_venta']='233';
        $rejected=(new SaleOperations())->submit($mismatch);
        self::assertSame('needs_attention',$rejected->status);
        self::assertArrayHasKey('total',$rejected->error['fields']);
        self::assertSame($before,$this->snapshot());
        self::assertSame(2,$this->db->table('sellnow_sales')->count());
        self::assertNull(\App\Services\Sellnow\CashContext::current());
    }

    public function test_approved_calculation_mismatch_rolls_back_sale_and_preserves_intent(): void
    {
        $envelope = $this->envelope();
        $envelope['payload']['pagos'][0]['tendered_amount'] = '232.00';
        $envelope['payload']['expected_calculation'] = [
            'version' => 1, 'revision' => 'stale-approval',
            'totals' => ['total' => '233'], 'items' => [$envelope['payload']['items'][0]],
            'payments' => [], 'fee' => [],
        ];

        $before = $this->snapshot();
        $operations = new SaleOperations();
        $sale = $operations->submit($envelope);

        self::assertSame('needs_attention', $sale->status);
        self::assertSame('CALCULATION_CHANGED', $sale->error['code'], json_encode($sale->error));
        self::assertNotEmpty($sale->error['fields']);
        self::assertSame($before, $this->snapshot());
        self::assertSame($envelope['client_sale_id'], $sale->client_sale_id);
        self::assertSame('needs_attention', $operations->submit($envelope)->status);
        self::assertSame($before, $this->snapshot());
    }

    public function test_closed_cash_requires_an_explicit_authorized_override_and_retains_original_hash(): void
    {
        $operations=new SaleOperations();
        $envelope=$this->envelope();
        $this->db->table('cash')->where('id',$envelope['cash_id'])->update(['state'=>false]);
        $sale=$operations->submit($envelope);
        self::assertSame('needs_attention',$sale->status);
        self::assertSame('CASH_CLOSED',$sale->error['code']);
        $hash=$sale->payload_hash;
        $cash=Cash::create(['user_id'=>auth()->id(),'state'=>true,'date_opening'=>'2026-09-11','time_opening'=>'12:00:00','beginning_balance'=>'0']);
        $this->db->transaction(fn()=>CashLedger::open($cash,[]));
        $operations->reassign($sale->client_sale_id,$cash->id);
        $confirmed=$operations->submit($envelope);
        self::assertSame('confirmed',$confirmed->status,json_encode($confirmed->error));
        self::assertEquals($envelope['cash_id'],$confirmed->original_cash_id);
        self::assertEquals($cash->id,$confirmed->cash_id);
        self::assertSame($hash,$confirmed->payload_hash);
        self::assertCount(1,$confirmed->cash_history);
        self::assertEquals($cash->id,$this->db->table('global_payments')->value('cash_session_id'));
        self::assertSame(0,$this->db->table('cash_documents')->where('cash_id',$envelope['cash_id'])->count());
        try { $operations->reassign($sale->client_sale_id,$envelope['cash_id']); self::fail('No cambiar caja de una venta confirmada.'); }
        catch (\Symfony\Component\HttpKernel\Exception\ConflictHttpException $error) { self::assertSame(409,$error->getStatusCode()); }
    }

    public function test_admin_selected_cash_is_used_for_cash_and_bank_receipts_without_actor_cash_leaks(): void
    {
        $userId=$this->db->table('users')->insertGetId(['name'=>'Other cashier','email'=>'cashier@example.test','password'=>'not-a-login-hash','type'=>'seller','establishment_id'=>$this->input['establishment_id']]);
        $cash=Cash::create(['user_id'=>$userId,'state'=>true,'date_opening'=>'2026-09-10','time_opening'=>'12:00:00','beginning_balance'=>'0']);
        $this->db->transaction(fn()=>CashLedger::open($cash,[]));
        $operations=new SaleOperations();
        $envelope=$this->envelope('sale_note',$cash->id);
        $sale=$operations->submit($envelope);
        self::assertSame('confirmed',$sale->status,json_encode($sale->error));
        self::assertEquals($cash->id,$this->db->table('global_payments')->value('cash_session_id'));
        self::assertEquals($cash->id,$this->db->table('global_payments')->value('destination_id'));
        self::assertEquals($cash->id,$this->db->table('cash_documents')->value('cash_id'));
        $bankId=$this->db->table('bank_accounts')->insertGetId(['bank_id'=>$this->db->table('banks')->value('id'),'description'=>'Offline bank','number'=>'TEST-OFFLINE-VES','currency_type_id'=>'VES','status'=>1]);
        $this->db->table('payment_method_types')->where('id','04')->update(['collection_kind'=>'account','currency_type_id'=>'VES','cash_currency_type_id'=>null,'is_cash'=>0,'is_active'=>1,'bank_account_id'=>$bankId]);
        $bank=$this->envelope('document',$cash->id);
        $bank['payload']['pagos'][0]['codigo_metodo_pago']='04';
        $bank['payload']['pagos'][0]['codigo_destino_pago']=$bankId;
        $bankSale=$operations->submit($bank);
        self::assertSame('confirmed',$bankSale->status,json_encode($bankSale->error));
        self::assertSame(2,$this->db->table('global_payments')->where('cash_session_id',$cash->id)->count());
        self::assertSame(2,$this->db->table('cash_documents')->where('cash_id',$cash->id)->count());
        $owner=auth()->user();
        auth()->setUser(User::findOrFail($userId));
        try { $operations->owned($sale->client_sale_id); self::fail('Otra identidad no debe leer una venta.'); }
        catch (\Symfony\Component\HttpKernel\Exception\NotFoundHttpException $error) { self::assertSame(404,$error->getStatusCode()); }
        finally { auth()->setUser($owner); }
        self::assertNull(\App\Services\Sellnow\CashContext::current());
    }

    public function test_two_processes_and_a_crash_after_commit_reuse_the_same_business_sale(): void
    {
        $envelope=$this->envelope();
        $start=function ($body,bool $crash=false) {
            $process=new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/Support/sellnow_concurrency_worker.php']);
            $process->setInput(json_encode(['connection'=>$this->db->getConfig(),'user_id'=>auth()->id(),'envelope'=>$body,'exit_after_commit'=>$crash],JSON_THROW_ON_ERROR));
            $process->setTimeout(40); $process->start();
            return $process;
        };
        $before=$this->snapshot();
        $processes=[];
        $this->db->beginTransaction();
        try {
            $this->db->table('cash')->where('id',$envelope['cash_id'])->lockForUpdate()->first();
            $processes=[$start($envelope),$start($envelope)];
            $deadline=microtime(true)+15;
            foreach ($processes as $process) {
                while (!str_contains($process->getOutput(),"READY\n")) {
                    if (!$process->isRunning() || microtime(true)>$deadline) self::fail($process->getErrorOutput());
                    usleep(10000);
                }
                self::assertTrue($process->isRunning());
            }
            $this->db->commit();
            $results=[];
            foreach ($processes as $process) {
                self::assertSame(0,$process->wait(),$process->getErrorOutput());
                $result=json_decode(substr($process->getOutput(),6),true,512,JSON_THROW_ON_ERROR);
                self::assertSame('confirmed',$result['status'],json_encode($result));
                $results[]=$result['result']['data']['id'];
            }
            self::assertSame($results[0],$results[1]);
            self::assertSame($before['documents']+1,$this->snapshot()['documents']);
            self::assertSame($before['payments']+1,$this->snapshot()['payments']);
            self::assertSame($before['stock']-2,$this->snapshot()['stock']);
        } finally {
            if ($this->db->transactionLevel()) $this->db->rollBack();
            foreach ($processes as $process) if ($process->isRunning()) $process->stop();
        }
        $crashBody=$this->envelope();
        $crash=$start($crashBody,true);
        self::assertSame(77,$crash->wait(),$crash->getErrorOutput());
        $saved=(new SaleOperations())->owned($crashBody['client_sale_id']);
        self::assertSame('confirmed',$saved->status);
        $snapshot=$this->snapshot();
        $recovery=$start($crashBody);
        self::assertSame(0,$recovery->wait(),$recovery->getErrorOutput());
        $result=json_decode(substr($recovery->getOutput(),6),true,512,JSON_THROW_ON_ERROR);
        self::assertSame($saved->result['data']['id'],$result['result']['data']['id']);
        self::assertSame($snapshot,$this->snapshot());
    }

    public function test_fractional_price_quantity_totals_keep_the_twelve_decimal_transfer_boundary(): void
    {
        $price='1.123456789012';$quantity='1.123456789012';
        $exact=\App\Support\Exact\Decimal::of($price)->multipliedBy($quantity);
        $total=\App\Support\Exact\Decimal::represent($exact);
        $received=\App\Support\Exact\Decimal::represent($exact,2);
        foreach (['document','sale_note'] as $kind) {
            $body=$this->envelope($kind);
            if ($kind === 'document') {
                $body['payload']['items'][0]['cantidad']=$quantity;
                $body['payload']['items'][0]['precio_unitario']=$price;
                $body['payload']['items'][0]['price_input']=['amount'=>$price,'currency_type_id'=>'VES','includes_iva'=>true];
                $body['payload']['totales']['total_venta']=$total;
                $body['payload']['pagos'][0]['monto']=$received;
                $body['payload']['pagos'][0]['original_amount']=$received;
            } else {
                $body['payload']['items'][0]['quantity']=$quantity;
                $body['payload']['items'][0]['unit_price']=$price;
                $body['payload']['items'][0]['price_input']=['amount'=>$price,'currency_type_id'=>'VES','includes_iva'=>true];
                $body['payload']['total']=$total;
                $body['payload']['payments'][0]['payment']=$received;
                $body['payload']['payments'][0]['original_amount']=$received;
            }
            $sale=(new SaleOperations())->submit($body);
            self::assertSame('confirmed',$sale->status,json_encode($sale->error));
            $model=$kind === 'document' ? Document::class : SaleNote::class;
            $document=$model::findOrFail($sale->result['data']['id']);
            self::assertSame($total,\App\Support\Exact\Decimal::represent($document->exactValue('total')));
            self::assertSame($body['payload'],$sale->envelope['payload']);
        }
    }

    public function test_vendeya_invoice_preserves_declared_decimals_in_the_stored_payload(): void
    {
        $total = '9007199.254740993001';
        $body = $this->envelope();
        $body['payload']['items'][0] = array_replace($body['payload']['items'][0], [
            'cantidad'=>'1', 'precio_unitario'=>$total, 'total_item'=>$total, 'codigo_tipo_afectacion_igv'=>'20',
        ]);
        $body['payload']['totales']['total_venta'] = $total;
        $body['payload']['pagos'][0]['monto'] = '9007199.25';
        $body['payload']['pagos'][0]['original_amount'] = '9007199.25';

        $operations = new SaleOperations();
        $sale = $operations->submit($body);
        self::assertSame('confirmed', $sale->status, json_encode($sale->error));
        $document = Document::findOrFail($sale->result['data']['id']);
        self::assertTrue($document->exactValue('total')->isEqualTo($total));
        self::assertSame($total, (string) $document->data_json->items[0]->total_item);
        self::assertSame($total, (string) $document->data_json->totales->total_venta);
        self::assertSame($body['payload'], $sale->envelope['payload']);

        $snapshot = $this->snapshot();
        self::assertSame($sale->result['data']['id'], $operations->submit($body)->result['data']['id']);
        self::assertSame($snapshot, $this->snapshot());
    }

    public function test_recovery_limit_does_not_starve_newer_work_behind_a_permanent_failure(): void
    {
        $this->app->instance(SaleEffects::class,new class extends SaleEffects { public function run($sale): void {} });
        $old=(new SaleOperations())->submit($this->envelope('sale_note'));
        $journal=$old->effects;$journal['pdf']=['status'=>'failed'];$old->update(['effects'=>$journal]);
        \Carbon\Carbon::setTestNow('2026-09-10 12:01:00');
        $new=(new SaleOperations())->submit($this->envelope('sale_note'));
        $effects=new class($old->id) extends SaleEffects {
            public array $seen=[];
            public function __construct(private int $failedId) {}
            protected function execute($sale,string $effect)
            {
                $this->seen[]=$sale->id;
                if ($sale->id === $this->failedId) throw new \RuntimeException('Permanent test renderer failure');
                return null;
            }
        };
        $command=new \App\Console\Commands\SellnowRecoverCommand();
        $command->setInput(new \Symfony\Component\Console\Input\ArrayInput(['--limit'=>1],$command->getDefinition()));
        \Carbon\Carbon::setTestNow('2026-09-10 12:02:00');
        self::assertSame(0,$command->handle($effects));
        self::assertSame([$old->id],$effects->seen);
        \Carbon\Carbon::setTestNow('2026-09-10 12:03:00');
        self::assertSame(0,$command->handle($effects));
        self::assertSame([$old->id,$new->id],$effects->seen);
        self::assertSame('confirmed',$new->fresh()->effects['pdf']['status']);
        self::assertSame('failed',$old->fresh()->effects['pdf']['status']);
    }

    public function test_expired_print_claim_resuming_after_a_second_worker_cannot_duplicate_the_queue(): void
    {
        $this->app->instance(SaleEffects::class,new class extends SaleEffects { public function run($sale): void {} });
        $body=$this->envelope('sale_note');
        $body['payload']['acciones']=['formato_pdf'=>'ticket','auto_print'=>true,'name_printer'=>'LEASE TEST ONLY'];
        $sale=(new SaleOperations())->submit($body);
        self::assertSame('confirmed',$sale->status);
        $journal=$sale->effects;$journal['pdf']=['status'=>'confirmed'];$sale->update(['effects'=>$journal]);
        $gate=sys_get_temp_dir().'/sab-sellnow-print-'.bin2hex(random_bytes(10));
        $start=function (?string $gate=null) use ($body) {
            $process=new \Symfony\Component\Process\Process([PHP_BINARY,dirname(__DIR__).'/Support/sellnow_concurrency_worker.php']);
            $process->setInput(json_encode(['connection'=>$this->db->getConfig(),'user_id'=>auth()->id(),'envelope'=>$body,
                'print_effect'=>true,'print_gate'=>$gate],JSON_THROW_ON_ERROR));
            $process->setTimeout(35);$process->start();return $process;
        };
        $old=$start($gate);$recovery=null;
        try {
            $deadline=microtime(true)+15;
            while (!str_contains($old->getOutput(),"PRINT_CLAIMED\n")) {
                if (!$old->isRunning() || microtime(true)>$deadline) self::fail($old->getErrorOutput());
                usleep(10000);
            }
            $journal=$sale->fresh()->effects;
            self::assertSame('processing',$journal['print']['status']);
            $journal['print']['started_at']=time()-500;$sale->update(['effects'=>$journal]);
            $recovery=$start();
            self::assertSame(0,$recovery->wait(),$recovery->getErrorOutput());
            self::assertSame(1,$this->db->table('print_orders')->count());
            self::assertSame('confirmed',$sale->fresh()->effects['print']['status']);
            touch($gate);
            self::assertSame(0,$old->wait(),$old->getErrorOutput());
            self::assertSame(1,$this->db->table('print_orders')->count());
            self::assertSame(1,$this->db->table('sale_notes')->count());
            self::assertSame(1,$this->db->table('sale_note_payments')->count());
        } finally {
            touch($gate);
            foreach ([$old,$recovery] as $process) if ($process && $process->isRunning()) $process->stop();
            if (is_file($gate)) unlink($gate);
        }
    }

    public function test_effect_journal_recovers_pdf_without_repeating_sales_or_uncertain_deliveries(): void
    {
        $publisher=new class extends \Modules\Restaurant\Services\PrintPublisherService {
            public array $published=[];
            public function publish(\Modules\Restaurant\Models\PrintOrder $order): void { $this->published[]=$order->id; }
        };
        $this->app->instance(\Modules\Restaurant\Services\PrintPublisherService::class,$publisher);
        \Modules\Restaurant\Models\PrintOrder::observe(\Modules\Restaurant\Observers\PrintOrderObserver::class);
        $this->db->beginTransaction();
        \Modules\Restaurant\Models\PrintOrder::create(['name_printer'=>'ROLLED BACK','status'=>0,'pdf_b64'=>'']);
        self::assertCount(0,$publisher->published);
        $this->db->rollBack();
        self::assertCount(0,$publisher->published);
        self::assertSame(0,$this->db->table('print_orders')->count());
        $effects=new class extends SaleEffects {
            public array $calls=[];
            public bool $failPdf=true;
            protected function execute($sale,string $effect)
            {
                $this->calls[$effect]=($this->calls[$effect] ?? 0)+1;
                if ($effect === 'pdf' && $this->failPdf) { $this->failPdf=false;throw new \RuntimeException('Controlled renderer outage'); }
                if ($effect === 'print') {
                    $order=\Modules\Restaurant\Models\PrintOrder::create(['name_printer'=>'TEST ONLY','status'=>0,'pdf_b64'=>base64_encode('%PDF-Test fixture')]);
                    return ['auto_printed'=>true,'print_order_id'=>$order->id,'reason'=>null];
                }
                return null;
            }
        };
        $this->app->instance(SaleEffects::class,$effects);
        $operations=new SaleOperations();
        $body=$this->envelope('sale_note');
        $body['payload']['acciones']=['formato_pdf'=>'ticket','auto_print'=>true,'name_printer'=>'TEST ONLY'];
        $sale=$operations->submit($body);
        self::assertSame('confirmed',$sale->status);
        self::assertSame('failed',$sale->effects['pdf']['status']);
        $business=$this->snapshot();
        $replay=$operations->submit($body);
        self::assertSame('confirmed',$replay->effects['pdf']['status']);
        self::assertSame('confirmed',$replay->effects['print']['status']);
        self::assertTrue($replay->result['print']['auto_printed']);
        self::assertSame(1,$this->db->table('print_orders')->count());
        $operations->submit($body);
        self::assertSame(1,$this->db->table('print_orders')->count());
        self::assertSame(1,$effects->calls['print']);
        self::assertCount(1,$publisher->published);
        self::assertSame($business,$this->snapshot());
        $journal=$replay->effects;
        $journal['email']=['status'=>'processing','started_at'=>time()-500];
        $replay->update(['effects'=>$journal]);
        $effects->run($replay->fresh());
        self::assertSame('uncertain',$replay->fresh()->effects['email']['status']);
        self::assertArrayNotHasKey('email',$effects->calls);
        $effects->run($replay->fresh());
        self::assertArrayNotHasKey('email',$effects->calls);
        self::assertSame($business,$this->snapshot());
    }

    public function test_pos_pdf_opt_in_excludes_digital_email_and_print_and_recovers_interrupted_notes(): void
    {
        $operations = new SaleOperations();
        $effects = new class extends SaleEffects {
            public array $calls = [];
            protected function execute($sale, string $effect)
            {
                $this->calls[] = $effect;
                return $effect === 'print' ? ['auto_printed'=>false,'print_order_id'=>null,'reason'=>'no_printer'] : null;
            }
        };
        $this->app->instance(SaleEffects::class, $effects);
        $digital = $operations->submit($this->envelope(), true);
        self::assertSame('digital', Document::findOrFail($digital->document_id)->fiscal_emission_mode);
        self::assertSame('confirmed', $digital->effects['pdf']['status']);
        $this->db->table('companies')->update(['fiscal_emission_mode'=>'free_form']);
        $paper = $this->envelope();
        $paper['payload']['acciones']['formato_pdf'] = 'a4';
        self::assertSame('confirmed', $operations->submit($paper, true)->effects['pdf']['status']);
        foreach (['auto_print','enviar_email','auto_send_pdf_email'] as $option) {
            $body = $this->envelope();
            if ($option === 'auto_send_pdf_email') $this->db->table('configurations')->update([$option=>true]);
            else $body['payload']['acciones'][$option] = true;
            $sale = $operations->submit($body, true);
            self::assertSame('confirmed', $sale->effects['pdf']['status'], $option);
        }
        self::assertSame(['pdf','pdf','pdf','print','pdf','email','pdf'], $effects->calls);
        $this->db->table('configurations')->update(['auto_send_pdf_email'=>false]);
        $body = $this->envelope('sale_note');
        $effects->calls = [];
        $pending = $operations->submit($body, true);
        self::assertSame('pending', $pending->effects['pdf']['status']);
        $snapshot = $this->snapshot();
        self::assertSame($pending->id, $operations->submit($body,true)->id);
        self::assertSame([], $effects->calls);
        $journal = $pending->effects;
        $journal['pdf'] = ['status'=>'processing','deferred'=>true,'started_at'=>time()-121];
        $pending->update(['effects'=>$journal]);
        $controller = new \App\Http\Controllers\Tenant\Api\SellnowSaleController();
        foreach ([1,2] as $poll) {
            $view = $controller->show($pending->client_sale_id, $operations, Request::create('/', 'GET', [], [], [], [
                'HTTP_X_BENAHIA_INCLUDE_TICKET'=>'1',
            ]));
            self::assertArrayNotHasKey('ticket_pdf_base64', $view['data']);
            self::assertArrayNotHasKey('print_ticket', $view['data']['result']['data']);
        }
        $this->app->terminate();
        self::assertSame(['pdf'], $effects->calls);
        $ready = $operations->submit($body);
        self::assertSame('confirmed', $ready->effects['pdf']['status']);
        self::assertNotEmpty($operations->view($ready)['result']['data']['print_ticket']);
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame(['pdf'], $effects->calls);
    }

    public function test_pos_item_batch_is_scoped_and_preserves_repeated_lines(): void
    {
        $input = $this->input;
        $input['items'] = array_fill(0, 3, $input['items'][0]);
        $read = function () use ($input) {
            $this->db->flushQueryLog();
            $this->db->enableQueryLog();
            $lines = \App\CoreFacturalo\Requests\Inputs\DocumentInput::items($input);
            $this->db->disableQueryLog();
            self::assertCount(3,$lines);
            return count(array_filter($this->db->getQueryLog(),fn ($row) => str_contains($row['query'],'from "items"')));
        };
        $cash = Cash::where('user_id',auth()->id())->firstOrFail();
        self::assertSame(1, \App\Services\Sellnow\CashContext::run($cash,$read,true));
        self::assertSame(3, $read());
    }

    public function test_digital_invoice_and_automatic_email_stay_synchronous_with_opt_in(): void
    {
        $operations = new SaleOperations();
        $sale = $operations->submit($this->envelope(), true);
        self::assertSame('digital', Document::findOrFail($sale->document_id)->fiscal_emission_mode);
        self::assertSame('confirmed', $sale->effects['pdf']['status']);
        $a4 = $this->envelope('sale_note');
        $a4['payload']['acciones']['formato_pdf'] = 'a4';
        self::assertSame('confirmed', $operations->submit($a4, true)->effects['pdf']['status']);
        $this->db->table('configurations')->update(['auto_send_pdf_email'=>true]);
        $note = $operations->submit($this->envelope('sale_note'), true);
        self::assertSame('confirmed', $note->effects['pdf']['status']);
    }

    /** 30 distinct actors and credentials issued only inside the disposable HTTP fixture. */
    private function exerciseConcurrentReaders(string $address, $actor, int $module): void
    {
        $batch = curl_multi_init();
        $requests = $credentials = $users = [];
        $accounts = $this->db->table('users');
        $actorRow = (array)$accounts->where('id',$actor->id)->first();
        unset($actorRow['id'],$actorRow['api_token'],$actorRow['remember_token']);
        $prefix = bin2hex(random_bytes(6));
        try {
            for ($i = 0; $i < 30; $i++) {
                $actorRow['email'] = $prefix.'-'.$i.'@example.test';
                $id = $this->db->table('users')->insertGetId($actorRow);
                $users[] = $id;
                \App\Models\Tenant\User::findOrFail($id)->modules()->attach($module);
                $bearer = 'sab_v1_'.bin2hex(random_bytes(32));
                $credentials[] = [
                    'id'=>(string)\Illuminate\Support\Str::uuid(),'user_id'=>$id,'establishment_id'=>$actor->establishment_id,
                    'label'=>'HTTP QA','scopes'=>'["catalogs:read"]','token_hash'=>hash('sha256',$bearer),
                    'expires_at'=>new \DateTimeImmutable('+10 minutes'),
                ];
                $client = curl_init('http://'.$address.'/api/v1/catalogs/unit-types?limit=5');
                curl_setopt_array($client, [
                    CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>90,
                    CURLOPT_HTTPHEADER=>['Host: exact-http.example.test','Authorization: Bearer '.$bearer,'Accept: application/json'],
                ]);
                $requests[] = $client;
                curl_multi_add_handle($batch,$client);
            }
            $this->db->table('integration_keys')->insert($credentials);
            do {
                $code = curl_multi_exec($batch,$running);
                self::assertSame(CURLM_OK,$code);
                if ($running && curl_multi_select($batch,1.0) < 0) usleep(1000);
            } while ($running);
            $times = $hashes = [];
            foreach ($requests as $client) {
                $content = curl_multi_getcontent($client);
                self::assertSame(200,curl_getinfo($client,CURLINFO_HTTP_CODE),substr((string)$content,0,160));
                $rows = json_decode($content,true,512,JSON_THROW_ON_ERROR)['data'];
                self::assertCount(5,$rows);
                $hashes[] = hash('sha256',json_encode($rows,JSON_THROW_ON_ERROR));
                $times[] = curl_getinfo($client,CURLINFO_TOTAL_TIME_T)/1000;
            }
            self::assertCount(1,array_unique($hashes));
            self::assertFalse($this->db->table('integration_requests')->whereIn('user_id',$users)->exists());
            sort($times);
            fwrite(STDERR,sprintf("Integración 30 actores concurrentes, lecturas HTTP p95 %.2f ms, %d respuestas idénticas\n",$times[28],count($times)));
        } finally {
            foreach ($requests as $client) curl_multi_remove_handle($batch,$client);
            curl_multi_close($batch);
            $this->db->table('integration_keys')->whereIn('user_id',$users)->delete();
            foreach ($users as $id) \App\Models\Tenant\User::findOrFail($id)->modules()->detach();
            $this->db->table('users')->whereIn('id',$users)->delete();
        }
    }

    public function test_production_http_routes_authentication_replay_reassignment_and_pdf(): void
    {
        $schema=$this->db->getSchemaBuilder();
        if (!$schema->hasTable('jobs')) {
            require_once base_path('database/migrations/2022_02_23_001946_create_jobs_table.php');
            (new \CreateJobsTable())->up();
        }
        $schema->create('websites',function ($t) { $t->bigIncrements('id');$t->string('uuid');$t->timestamps();$t->softDeletes(); });
        $schema->create('hostnames',function ($t) { $t->bigIncrements('id');$t->string('fqdn');$t->string('redirect_to')->nullable();$t->boolean('force_https')->default(false);$t->timestamp('under_maintenance_since')->nullable();$t->unsignedBigInteger('website_id');$t->timestamps();$t->softDeletes(); });
        $this->db->table('websites')->insert(['id'=>1,'uuid'=>$this->db->getDatabaseName()]);
        $hostname=$this->db->table('hostnames')->insertGetId(['fqdn'=>'exact-http.example.test','website_id'=>1]);
        $schema->create('plans',function ($t) { $t->increments('id');$t->string('name');$t->integer('limit_documents');$t->boolean('include_sale_notes_limit_documents')->default(false); });
        $schema->create('clients',function ($t) { $t->increments('id');$t->unsignedBigInteger('hostname_id');$t->string('name');$t->unsignedInteger('plan_id');$t->integer('whatsapp_messages_limit_override')->nullable(); });
        $this->db->table('plans')->insert(['id'=>1,'name'=>'VendeYa HTTP temporary','limit_documents'=>0]);
        $this->db->table('clients')->insert(['hostname_id'=>$hostname,'name'=>'VendeYa HTTP temporary','plan_id'=>1]);
        $token=bin2hex(random_bytes(30));
        $this->db->table('users')->where('id',$this->input['user_id'])->update(['api_token'=>$token,'email_verified_at'=>date('Y-m-d H:i:s')]);
        $this->db->table('companies')->update(['fiscal_emission_mode'=>'free_form']);
        $temp=sys_get_temp_dir().'/sab-sellnow-http-'.bin2hex(random_bytes(6));
        mkdir($temp,0700);
        foreach (['framework/views','framework/cache','framework/sessions','logs','tenant'] as $directory) mkdir($temp.'/'.$directory,0700,true);
        $private=$temp.'/fixture.json';
        file_put_contents($private,json_encode(['connection'=>$this->db->getConfig(),'storage'=>$temp,'integration_test'=>true],JSON_THROW_ON_ERROR));chmod($private,0600);
        $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
        if (!$socket) throw new \RuntimeException($error);
        $address=stream_socket_get_name($socket,false);fclose($socket);
        $environment=getenv();$environment['SAB_EXACT_HTTP_FIXTURE']=$private;$environment['APP_ENV']='testing';
        $server=proc_open([PHP_BINARY,'-S',$address,dirname(__DIR__).'/Support/exact_http_router.php'],
            [0=>['pipe','r'],1=>['file',$temp.'/server.log','a'],2=>['file',$temp.'/server.log','a']],$pipes,dirname(__DIR__,2),$environment);
        if (!is_resource($server)) throw new \RuntimeException('No se pudo iniciar HTTP temporal.');
        fclose($pipes[0]);
        try {
            for ($attempt=0;$attempt<100;$attempt++) {
                $probe=@stream_socket_client('tcp://'.$address,$errno,$error,0.1);
                if ($probe) { fclose($probe);break; } usleep(50000);
            }
            $call=static function (string $method,string $path,?array $payload=null,?string $authToken=null, bool $defer=false, bool $include=false, ?int $width=null, ?string $key=null) use ($address,$token,$temp): array {
                $curl=curl_init('http://'.$address.$path);
                curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>60,CURLOPT_CUSTOMREQUEST=>$method,
                    CURLOPT_HTTPHEADER=>array_filter(['Host: exact-http.example.test','Accept: application/json','Content-Type: application/json',
                        $path === '/api/sellnow/sync/batch' && !empty($payload['sales'][0]['device_id']) ? 'X-Benahia-Device: '.$payload['sales'][0]['device_id'] : null,
                        $path === '/api/sellnow/offline-context' ? 'X-Benahia-Device: 60a78a9e-a7c3-4a3c-b71c-111111111111' : null,
                        $defer ? 'X-Benahia-Defer-Pdf: 1' : null,
                        $include ? 'X-Benahia-Include-Ticket: 1' : null,
                        $width !== null ? 'X-Benahia-Ticket-Width: '.$width : null,
                        $key ? 'Idempotency-Key: '.$key : null,
                        $authToken === '' ? null : 'Authorization: Bearer '.($authToken ?? $token)])]);
                if ($payload !== null) curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode((object)$payload,JSON_THROW_ON_ERROR));
                $handler = $cacheControl = null;
                curl_setopt($curl, CURLOPT_HEADERFUNCTION, static function ($curl, $line) use (&$handler, &$cacheControl) {
                    if (stripos($line,'Cache-Control:') === 0) $cacheControl = trim(explode(':',$line,2)[1]);
                    if (stripos($line,'X-Sab-Test-Handler-Ms:') === 0) $handler = (float)explode(':',$line,2)[1];
                    return strlen($line);
                });
                $body=curl_exec($curl);$status=curl_getinfo($curl,CURLINFO_HTTP_CODE);$error=curl_error($curl);curl_close($curl);
                if ($body === false) throw new \RuntimeException($error);
                if ($status >= 500) {
                    $report=base_path('informes/evidencias/postgresql_19_implementacion/resultados/'.getenv('SAB_POSTGRES_RUN_ID').'-sellnow-http-500');
                    $details=json_decode($body,true);
                    file_put_contents($report.'.json',json_encode(['status'=>$status,'message'=>$details['message'] ?? null,'exception'=>$details['exception'] ?? null],JSON_THROW_ON_ERROR));
                    foreach (['server.log','logs/laravel.log'] as $log) if (is_file($temp.'/'.$log)) copy($temp.'/'.$log,$report.'-'.basename($log));
                }
                return [$status,json_decode($body,true),$body,$handler,$cacheControl];
            };
            [$status]=$call('GET','/api/sellnow/offline-context',null,'');self::assertSame(401,$status);
            [$status,$context,$raw]=$call('GET','/api/sellnow/offline-context');
            self::assertSame(200,$status,substr($raw,0,1500));
            self::assertEquals($this->input['user_id'],$context['data']['user_id']);
            self::assertSame(1,$context['data']['capabilities']['offline_sales']);
            self::assertSame('exact-http.example.test',$context['data']['tenant']);
            self::assertCount(1,$context['data']['available_cash']);
            $actor = \App\Models\Tenant\User::findOrFail($this->input['user_id']);
            $documentsModule = $this->db->table('modules')->where('value','documents')->value('id')
                ?? $this->db->table('modules')->insertGetId(['value'=>'documents','description'=>'Documentos','order_menu'=>1]);
            $actor->modules()->syncWithoutDetaching([$documentsModule]);
            foreach (['integration_keys', 'integration_requests'] as $table) {
                if (!$schema->hasTable($table)) (require glob(base_path('database/migrations/tenant/*_create_'.$table.'_table.php'))[0])->up();
            }
            $items = $this->db->table('modules')->where('value','items')->value('id')
                ?? $this->db->table('modules')->insertGetId(['value'=>'items','description'=>'Productos','order_menu'=>2]);
            $level = $this->db->table('module_levels')->where('module_id',$items)->where('value','items_categories')->value('id')
                ?? $this->db->table('module_levels')->insertGetId([
                    'module_id'=>$items,'value'=>'items_categories','description'=>'Categorías',
                ]);
            $actor->modules()->syncWithoutDetaching([$items]);
            $actor->levels()->syncWithoutDetaching([$level]);
            $integrationToken = 'sab_v1_'.bin2hex(random_bytes(32));
            $this->db->table('integration_keys')->insert([
                'id'=>(string)\Illuminate\Support\Str::uuid(),'user_id'=>$actor->id,'establishment_id'=>$actor->establishment_id,
                'label'=>'Temporary HTTP test','scopes'=>'["catalogs:read","categories:read","categories:write"]','token_hash'=>hash('sha256',$integrationToken),
                'expires_at'=>new \DateTimeImmutable('+1 hour'),
            ]);
            [$status,$result,$raw]=$call('GET','/api/v1/catalogs/unit-types?limit=2',null,$integrationToken);
            self::assertSame(200,$status,substr($raw,0,300));
            self::assertCount(2,$result['data']);
            self::assertTrue($result['pagination']['has_more']);
            [$status,$second]=$call('GET','/api/v1/catalogs/unit-types?limit=2&cursor='.rawurlencode($result['pagination']['next_cursor']),null,$integrationToken);
            self::assertSame(200,$status);
            self::assertEmpty(array_intersect(array_column($result['data'],'id'),array_column($second['data'],'id')));
            [$status]=$call('GET','/api/v1/catalogs/currency-types?cursor='.rawurlencode($result['pagination']['next_cursor']),null,$integrationToken);
            self::assertSame(422,$status);
            [$status]=$call('GET','/api/v1/documents',null,$integrationToken);
            self::assertSame(403,$status);
            $uuid = fn ()=>(string)\Illuminate\Support\Str::uuid();
            $category = 'SAB '.$uuid();
            $key = $uuid();
            $write = fn ($verb,$path,$data,$key)=>$call($verb,'/api/v1/categories'.$path,$data,$integrationToken,false,false,null,$key);
            [$status, $created, $raw] = $write('POST','',['name'=>$category],$key);
            self::assertSame(200,$status,substr($raw,0,400));
            self::assertTrue($created['success']);
            $id = $this->db->table('categories')->where('name',$category)->value('id');
            self::assertNotNull($id);
            [$status,$replay] = $write('POST','',['name'=>$category],$key);
            self::assertSame($created,$replay);
            [$status] = $write('POST','',['name'=>$category.'X'],$key);
            self::assertSame(409,$status);
            [$status,$updated,$raw] = $write('PUT','/'.$id,['name'=>$category.'A'],$uuid());
            self::assertSame(200,$status,substr($raw,0,400));
            self::assertSame($category.'A',$this->db->table('categories')->where('id',$id)->value('name'));
            [$status] = $call('GET','/api/v1/categories/'.$id,null,$integrationToken);
            self::assertSame(200,$status);
            [$status] = $write('DELETE','/'.$id,null,$uuid());
            self::assertSame(200,$status);
            self::assertFalse($this->db->table('categories')->where('id',$id)->exists());
            $this->exerciseBranchAndExports($actor, $items, $integrationToken, $call);
            $this->exerciseConcurrentReaders($address,$actor,$documentsModule);
            $this->db->table('integration_keys')->where('user_id',$actor->id)->update([
                'scopes'=>json_encode(['catalogs:read','company:read','documents:write','documents:read','users:read'],JSON_THROW_ON_ERROR),
            ]);
            $userArea = $this->db->table('modules')->where('value','establishments')->value('id')
                ?? $this->db->table('modules')->insertGetId(['value'=>'establishments','description'=>'Establecimientos','order_menu'=>3]);
            $actor->modules()->syncWithoutDetaching([$userArea]);
            $userLevel = $this->db->table('module_levels')->where('module_id',$userArea)->where('value','users')->value('id')
                ?? $this->db->table('module_levels')->insertGetId(['module_id'=>$userArea,'value'=>'users','description'=>'Usuarios']);
            $actor->levels()->syncWithoutDetaching([$userLevel]);
            [$status,$users,$raw]=$call('GET','/api/v1/users?limit=100',null,$integrationToken);
            self::assertSame(200,$status,substr($raw,0,250));
            foreach ($users['data'] as $view) {
                self::assertSame((int)$actor->establishment_id,(int)$view['establishment_id']);
                self::assertEmpty(array_intersect(['password','email','api_token','pin','token'],array_keys($view)));
            }
            [$status,$company,$body]=$call('GET','/api/v1/company',null,$integrationToken);
            self::assertSame(403,$status);
            $actor->levels()->detach($userLevel);
            [$status]=$call('GET','/api/v1/users',null,$integrationToken);
            self::assertSame(403,$status);
            $actor->levels()->syncWithoutDetaching([$userLevel]);
            $docLevel = $this->db->table('module_levels')->where('module_id',$documentsModule)->where('value','list_document')->value('id')
                ?? $this->db->table('module_levels')->insertGetId(['module_id'=>$documentsModule,'value'=>'list_document','description'=>'Facturas']);
            $actor->levels()->syncWithoutDetaching([$docLevel]);
            [$status]=$call('POST','/api/v1/documents',['document_type_id'=>'01'],$integrationToken,false,false,null,$uuid());
            self::assertSame(403,$status);
            [$status]=$call('GET','/api/v1/documents/1000000000/payments',null,$integrationToken);
            self::assertSame(404,$status);
            [$status]=$call('GET','/api/v1/users?sort=users.password',null,$integrationToken);
            self::assertSame(422,$status);
            [$status]=$call('POST','/api/v1/categories',['name'=>$category],$integrationToken,false,false,null,$uuid());
            self::assertSame(403,$status);
            $this->db->table('integration_keys')->where('user_id',$actor->id)->update(['revoked_at'=>now()]);
            [$status]=$call('GET','/api/v1/catalogs/unit-types',null,$integrationToken);
            self::assertSame(401,$status);
            [$status]=$call('GET','/api/v1/items',null,'');
            self::assertSame(401,$status);
            [$status]=$call('GET','/api/sellnow/sync/dashboard',null,'');
            self::assertSame(401,$status);
            [$status]=$call('POST','/api/sellnow/sync/catalog',['versions'=>[]], '');
            self::assertSame(401,$status);
            [$status,$catalog,$raw]=$call('POST','/api/sellnow/sync/catalog',['versions'=>[]]);
            self::assertSame(200,$status,substr($raw,0,1200));
            self::assertSame(count($catalog['order']),count($catalog['changes']));
            $versions=[];
            foreach ($catalog['changes'] as $change) $versions[$change['item']['id']]=$change['version'];
            $versions[2147483647]=str_repeat('a',64);
            [$status,$delta,$raw]=$call('POST','/api/sellnow/sync/catalog',['versions'=>$versions]);
            self::assertSame(200,$status,substr($raw,0,1200));
            self::assertSame([],$delta['changes']);
            self::assertSame([2147483647],$delta['removed']);
            self::assertSame(24,$context['data']['offline_hours']);
            self::assertSame(1,$context['data']['capabilities']['sale_batches']);
            $this->db->table('configurations')->update(['sellnow_offline_hours'=>2]);
            [$status,$updated]=$call('GET','/api/sellnow/offline-context');
            self::assertSame(200,$status);
            self::assertSame(2,$updated['data']['offline_hours']);
            self::assertSame(1,$this->db->table('sellnow_devices')->count());
            [$status,$dashboard,$raw]=$call('GET','/api/sellnow/sync/dashboard');
            self::assertSame(200,$status,substr($raw,0,1200));
            self::assertSame(2,$dashboard['data']['offline_hours']);
            self::assertSame(1,$dashboard['data']['devices']['total']);
            [$status,$rawPolicy]=$call('PATCH','/api/sellnow/sync/policy',['offline_hours'=>0]);
            self::assertSame(422,$status);
            [$status,$updated]=$call('PATCH','/api/sellnow/sync/policy',['offline_hours'=>24]);
            self::assertSame(200,$status);
            self::assertSame(24,$updated['data']['offline_hours']);
            $envelope=$this->envelope();
            $today=date('Y-m-d');
            $envelope['recorded_at']=date('c');
            $envelope['payload']['fecha_de_emision']=$today;
            $envelope['payload']['fecha_de_vencimiento']=$today;
            foreach ($envelope['payload']['pagos'] as &$payment) $payment['fecha_de_emision']=$today;
            unset($payment);
            $before = $this->snapshot();
            $missing = $envelope;
            $missing['client_sale_id'] = (string) Str::uuid();
            $missing['payload']['serie_documento'] = '';
            [$status, $rejected] = $call('POST', '/api/sellnow/sales', $missing);
            self::assertSame(422, $status);
            self::assertSame('VALIDATION_FAILED', $rejected['code']);
            self::assertSame($before, $this->snapshot());

            $this->configureBlankSeries('01', $this->input['establishment_id'], 100);
            $envelope['payload']['serie_documento'] = '';
            [$status,$body,$raw]=$call('POST','/api/sellnow/sales',$envelope);
            self::assertSame(200,$status,substr($raw,0,2500));
            self::assertSame('confirmed',$body['data']['status']);
            self::assertSame('not_requested',$body['data']['result']['print']['reason']);
            self::assertSame(0,$this->db->table('print_orders')->count());
            self::assertSame('confirmed',$body['data']['effects']['pdf']['status'],json_encode($body['data']['effects']));
            $id=$body['data']['result']['data']['id'];
            self::assertSame('', Document::findOrFail($id)->series);
            self::assertSame('00000100', $body['data']['result']['data']['number']);
            $snapshot=$this->snapshot();
            [$status,$again,$raw]=$call('POST','/api/sellnow/sales',$envelope);
            self::assertSame(200,$status,substr($raw,0,1500));
            self::assertSame($id,$again['data']['result']['data']['id']);
            self::assertSame($snapshot,$this->snapshot());
            $this->db->table('sellnow_devices')->insert([
                'device_id'=>$envelope['device_id'],'user_id'=>$this->input['user_id'],
                'establishment_id'=>$this->input['establishment_id'],'last_seen_at'=>now(),
            ]);
            [$status,$batch,$raw]=$call('POST','/api/sellnow/sync/batch',['sales'=>[$envelope]]);
            self::assertSame(200,$status,substr($raw,0,900));
            self::assertSame('confirmed',$batch['data'][0]['data']['status']);
            self::assertSame($snapshot,$this->snapshot());
            [$status]=$call('POST','/api/sellnow/sync/batch',['sales'=>[$envelope,$envelope]]);
            self::assertSame(422,$status);
            [$status,$read]=$call('GET','/api/sellnow/sales/'.$envelope['client_sale_id']);
            self::assertSame(200,$status);self::assertSame('confirmed',$read['data']['status']);
            $changed=$envelope;$changed['payload']['informacion_adicional']='Changed';
            [$status]=$call('POST','/api/sellnow/sales',$changed);self::assertSame(409,$status);
            [$pdfStatus,,$pdfBody]=$call('GET','/api/documents/'.Document::findOrFail($id)->external_id.'/download-pdf/ticket');
            self::assertSame(200,$pdfStatus,substr($pdfBody,0,1500));
            self::assertStringStartsWith('%PDF-',$pdfBody);
            $note=$this->envelope('sale_note');
            $note['payload']['series_id'] = $this->configureBlankSeries('80', $this->input['establishment_id'], 200);
            $note['payload']['date_of_issue']=$today;
            foreach ($note['payload']['payments'] as &$payment) $payment['date_of_payment']=$today;
            unset($payment);
            $this->db->table('cash')->where('id',$note['cash_id'])->update(['state'=>false]);
            [$status,$blocked,$raw]=$call('POST','/api/sellnow/sales',$note);
            self::assertSame(422,$status,substr($raw,0,1500));self::assertSame('CASH_CLOSED',$blocked['code']);
            $cash=Cash::create(['user_id'=>auth()->id(),'state'=>true,'date_opening'=>$today,'time_opening'=>'12:00:00','beginning_balance'=>'0']);
            $this->db->transaction(fn()=>CashLedger::open($cash,[]));
            [$status,$ready,$raw]=$call('PATCH','/api/sellnow/sales/'.$note['client_sale_id'].'/cash',['cash_id'=>$cash->id]);
            self::assertSame(200,$status,substr($raw,0,1500));self::assertSame('pending',$ready['data']['status']);
            [$status,$confirmed,$raw]=$call('POST','/api/sellnow/sales',$note);
            self::assertSame(200,$status,substr($raw,0,2500));self::assertSame('confirmed',$confirmed['data']['status']);
            self::assertSame('00000200', $confirmed['data']['result']['data']['number']);
            self::assertSame('', SaleNote::findOrFail($confirmed['data']['result']['data']['id'])->series);
            self::assertEquals($cash->id,$confirmed['data']['cash_id']);
            self::assertEquals($note['cash_id'],$confirmed['data']['original_cash_id']);
            self::assertSame('confirmed',$confirmed['data']['effects']['pdf']['status'],json_encode($confirmed['data']['effects']));
            $noteId = $confirmed['data']['result']['data']['id'];
            $receipts = $this->db->table('sale_note_payments')->where('sale_note_id',$noteId);
            $receipt = (array)$receipts->first();
            self::assertNotEmpty($receipt);
            $postings = $this->db->table('global_payments')->count();
            $this->db->table('integration_keys')->where('token_hash',hash('sha256',$integrationToken))
                ->update(['revoked_at'=>null,'scopes'=>'["sale-notes:write"]']);
            foreach ([[], [$receipt]] as $payments) {
                $key = $uuid();
                $body = array_replace($note['payload'], ['payments'=>$payments]);
                foreach (range(1,2) as $attempt) {
                    [$status,,$raw] = $call('PUT','/api/v1/sale-notes/'.$noteId,$body,$integrationToken,false,false,null,$key);
                    self::assertSame(409,$status,substr($raw,0,250));
                }
            }
            self::assertSame($receipt,(array)$receipts->first());
            self::assertSame($postings,$this->db->table('global_payments')->count());
            $otherToken=bin2hex(random_bytes(30));
            $otherId=$this->db->table('users')->insertGetId(['name'=>'Other HTTP seller','email'=>'other-http@example.test','password'=>'not-a-login-hash','type'=>'seller','establishment_id'=>$this->input['establishment_id'],'api_token'=>$otherToken,'email_verified_at'=>date('Y-m-d H:i:s')]);
            $otherCash=Cash::create(['user_id'=>$otherId,'state'=>true,'date_opening'=>$today,'time_opening'=>'12:00:00','beginning_balance'=>'0']);
            $this->db->transaction(fn()=>CashLedger::open($otherCash,[]));
            [$status,$otherContext,$raw]=$call('GET','/api/sellnow/offline-context',null,$otherToken);
            self::assertSame(200,$status,substr($raw,0,1500));
            self::assertSame([$otherCash->id],array_column($otherContext['data']['available_cash'],'id'));
            [$status]=$call('GET','/api/v1/items',null,$otherToken);
            self::assertSame(403,$status);
            [$status]=$call('GET','/api/sellnow/sync/dashboard',null,$otherToken);
            self::assertSame(403,$status);
            [$status]=$call('PATCH','/api/sellnow/sync/policy',['offline_hours'=>3],$otherToken);
            self::assertSame(403,$status);
            [$status,$adminContext]=$call('GET','/api/sellnow/offline-context');
            self::assertSame(200,$status);self::assertCount(2,$adminContext['data']['available_cash']);
            [$status]=$call('GET','/api/sellnow/sales/'.$envelope['client_sale_id'],null,$otherToken);self::assertSame(404,$status);
            [$status]=$call('POST','/api/sellnow/sales',$envelope,$otherToken);self::assertSame(404,$status);
            self::assertSame(1,$this->db->table('documents')->count());
            self::assertSame(1,$this->db->table('sale_notes')->count());

            // Same local invoice, with and without the Benahia POS opt-in.
            foreach ([[$envelope,false,false],[$envelope,true,false],[$note,true,false],
                      [$envelope,true,true],[$note,true,true]] as [$next,$defer,$narrow]) {
                $next['cash_id'] = $cash->id;
                $next['client_sale_id'] = (string) Str::uuid();
                $next['payload'][$next['kind'] === 'document' ? 'pagos' : 'payments'][0]['operation_key'] = (string) Str::uuid();
                $start = hrtime(true);
                $requestedWidth = $narrow ? 58 : null;
                [$status,$posted,$raw,$handler] = $call('POST','/api/sellnow/sales',$next,null,$defer,width:$requestedWidth);
                $postMs = (hrtime(true)-$start)/1e6;
                self::assertSame(200,$status,substr($raw,0,1500));
                self::assertSame('confirmed',$posted['data']['status']);
                self::assertSame($defer ? 'pending' : 'confirmed',$posted['data']['effects']['pdf']['status']);
                self::assertSame(!$defer,isset($posted['data']['result']['data']['print_ticket']));
                self::assertArrayNotHasKey('ticket_pdf_base64',$posted['data']);
                $path = '/api/sellnow/sales/'.$next['client_sale_id'];
                [$status,$legacy] = $call('GET',$path);
                self::assertSame(200,$status);
                self::assertArrayNotHasKey('ticket_pdf_base64',$legacy['data']);
                $url = $legacy['data']['result']['data']['print_ticket'];
                self::assertStringEndsWith($narrow ? '/ticket_58' : '/ticket', $url);
                [$status,$ready,,,$cacheControl] = $call('GET',$path,include:true,width:$requestedWidth);
                $readyMs = (hrtime(true)-$start)/1e6;
                fprintf(STDERR,"POS deferred=%d handler=%.1fms POST=%.1fms POST+2GET=%.1fms\n",$defer,$handler,$postMs,$readyMs);
                self::assertSame(200,$status);
                self::assertSame('confirmed',$ready['data']['effects']['pdf']['status'],json_encode($ready));
                self::assertSame($url, $ready['data']['result']['data']['print_ticket']);
                self::assertSame('not_requested',$ready['data']['result']['print']['reason']);
                self::assertArrayNotHasKey('ticket_hash',$ready['data']['effects']['pdf']);
                if (!$defer) {
                    self::assertArrayNotHasKey('ticket_pdf_base64',$ready['data']);
                    continue;
                }
                self::assertArrayHasKey('ticket_pdf_base64',$ready['data'],$next['kind']);
                self::assertStringContainsString('no-store',$cacheControl);
                self::assertStringContainsString('private',$cacheControl);
                $bytes = base64_decode($ready['data']['ticket_pdf_base64'], true);
                self::assertStringStartsWith('%PDF-', $bytes);
                if ($narrow) {
                    [, $recovered] = $call('GET',$path,include:true);
                    self::assertSame($ready,$recovered);
                    [, $retry] = $call('POST','/api/sellnow/sales',$next);
                    self::assertSame($url,$retry['data']['result']['data']['print_ticket']);
                }
                [, $otherWidth] = $call('GET',$path,include:true,width:$narrow ? 80 : 58);
                self::assertArrayNotHasKey('ticket_pdf_base64',$otherWidth['data']);
                self::assertStringEndsWith($narrow ? '/ticket' : '/ticket_58', $otherWidth['data']['result']['data']['print_ticket']);
                $snapshot = $this->snapshot();
                [, $replay] = $call('POST','/api/sellnow/sales',$next,defer:true,width:$narrow ? 80 : 58);
                self::assertSame($otherWidth['data']['result']['data']['print_ticket'],$replay['data']['result']['data']['print_ticket']);
                self::assertSame($snapshot,$this->snapshot());
                $isInvoice = $next['kind'] === 'document';
                $model = $isInvoice ? Document::class : SaleNote::class;
                $record = $model::findOrFail($ready['data']['result']['data']['id']);
                $file = $temp.'/tenant/'.$this->db->getDatabaseName().($isInvoice ? '/pdf/' : '/sale_note/').$record->filename.'.pdf';
                self::assertSame(hash_file('sha256',$file),hash('sha256',$bytes));
                $stored = $this->db->table('sellnow_sales')->where('client_sale_id',$next['client_sale_id'])->first();
                self::assertStringNotContainsString('ticket_pdf_base64',json_encode($stored));
                self::assertStringNotContainsString(substr(base64_encode($bytes),0,80),json_encode($stored,JSON_UNESCAPED_SLASHES));
                $start = hrtime(true);
                [, $plain] = $call('GET',$path,width:$requestedWidth);
                $plainMs = (hrtime(true)-$start)/1e6;
                self::assertArrayNotHasKey('ticket_pdf_base64',$plain['data']);
                $start = hrtime(true);
                [, $repeat] = $call('GET',$path,include:true,width:$requestedWidth);
                $inlineMs = (hrtime(true)-$start)/1e6;
                self::assertSame(hash('sha256',json_encode($ready)),hash('sha256',json_encode($repeat)));
                self::assertSame(404,$call('GET',$path,null,$otherToken,include:true)[0]);
                $start = hrtime(true);
                [$status,,$printed] = $call('GET',parse_url($url,PHP_URL_PATH));
                $printMs = (hrtime(true)-$start)/1e6;
                self::assertSame(200,$status,substr($printed,0,300));
                self::assertStringStartsWith('%PDF-',$printed);
                foreach (['inline'=>$bytes, 'download'=>$printed] as $source=>$pdf) {
                    self::assertSame(1, preg_match('~/MediaBox\s*\[\s*0(?:\.0+)?\s+0(?:\.0+)?\s+([0-9.]+)~', $pdf, $box));
                    $width = (float) $box[1] * 25.4 / 72;
                    fprintf(STDERR,"POS %s %s %s %.3f mm %s\n",$next['kind'],$path,$source,$width,$url);
                    if ($narrow) self::assertEqualsWithDelta(56, $width, 0.1);
                    else self::assertGreaterThan(60, $width);
                }
                file_put_contents($file, "%PDF-other-format");
                [, $fallback] = $call('GET',$path,include:true,width:$requestedWidth);
                self::assertSame($plain,$fallback);
                unlink($file);
                [, $missing] = $call('GET',$path,include:true,width:$requestedWidth);
                self::assertSame($plain,$missing);
                file_put_contents($file,$bytes);
                $this->db->table($record->getTable())->where('id',$record->id)->update(['state_type_id'=>'11']);
                [, $voided] = $call('GET',$path,include:true,width:$requestedWidth);
                self::assertArrayNotHasKey('ticket_pdf_base64',$voided['data']);
                fprintf(STDERR,"POS %s GET=%.1fms render=%.1fms inline=%.1fms bytes=%d\n",$next['kind'],$plainMs,$printMs,$inlineMs,strlen($bytes));
            }
            self::assertSame(0,$this->db->table('print_orders')->count());
            // Synthetic PostgreSQL only. Lose the first acknowledgement of each batch and resend it.
            $this->exerciseBatchReplay($call,$note,$cash->id);
            $revoke='/api/sellnow/sync/devices/60a78a9e-a7c3-4a3c-b71c-111111111111/'.$this->input['user_id'].'/revoke';
            [$status]=$call('POST',$revoke,[]);
            self::assertSame(200,$status);
            [$status]=$call('GET','/api/sellnow/offline-context');
            self::assertSame(403,$status);
            $scenario = json_decode(file_get_contents($private),true,512,JSON_THROW_ON_ERROR);
            $scenario['invoice_test'] = true;
            file_put_contents($private,json_encode($scenario, JSON_THROW_ON_ERROR));
            $this->db->table('integration_keys')->where('token_hash',hash('sha256',$integrationToken))
                ->update(['revoked_at'=>null,'scopes'=>'["documents:write"]']);
            $invoice = $envelope['payload'];
            $invoice['serie_documento'] = '';
            unset($invoice['source_module']);
            foreach ($invoice['pagos'] as &$row) $row['operation_key'] = (string)Str::uuid();
            unset($row);
            $invoice['fecha_de_emision'] = $invoice['fecha_de_vencimiento'] = date('Y-m-d');
            $catalogEdit = $invoice;
            $catalogEdit['items'][0]['actualizar_descripcion'] = true;
            [$status] = $call('POST','/api/v1/documents',$catalogEdit,$integrationToken,false,false,null,$uuid());
            self::assertSame(403,$status);
            $invalid = $invoice;
            unset($invalid['items'][0]['descripcion']);
            [$status,$validation] = $call('POST','/api/v1/documents',$invalid,$integrationToken,false,false,null,$uuid());
            self::assertSame(422,$status);
            self::assertArrayHasKey('items.0.descripcion',$validation['errors']);
            $stockBefore = $this->snapshot();
            $headersKey = $uuid();
            [$status,,$raw] = $call('POST','/api/v1/documents',array_replace($invoice,['serie_documento'=>'OTRA']),$integrationToken,false,false,null,$uuid());
            self::assertSame(422,$status,substr($raw,0,300));
            [$status,$data,$raw] = $call('POST','/api/v1/documents',$invoice,$integrationToken,false,false,null,$headersKey);
            self::assertSame(200,$status,substr($raw,0,420));
            [$status,$replay] = $call('POST','/api/v1/documents',$invoice,$integrationToken,false,false,null,$headersKey);
            self::assertSame(200,$status);
            self::assertSame($data,$replay);
            self::assertSame($stockBefore['documents']+1,$this->snapshot()['documents']);
            self::assertSame($stockBefore['payments']+1,$this->snapshot()['payments']);
        } finally {
            proc_terminate($server);proc_close($server);
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($temp);
        }
    }

    private function grantIntegrationAccess($actor, string $area, array $permissions): void
    {
        $module = $this->db->table('modules')->where('value',$area)->value('id')
            ?? $this->db->table('modules')->insertGetId(['value'=>$area,'description'=>$area,'order_menu'=>8]);
        $actor->modules()->syncWithoutDetaching([$module]);
        foreach ($permissions as $permission) {
            $level = $this->db->table('module_levels')->where('module_id',$module)->where('value',$permission)->value('id')
                ?? $this->db->table('module_levels')->insertGetId(['module_id'=>$module,'value'=>$permission,'description'=>$permission]);
            $actor->levels()->syncWithoutDetaching([$level]);
        }
    }

    private function exerciseExpenseApi(callable $send): void
    {
        $supplier = $this->db->table('persons')->insertGetId([
            'type'=>'suppliers','identity_document_type_id'=>'6','number'=>'J000000001',
            'name'=>'Proveedor de prueba','country_id'=>'VE',
        ]);
        $entry = [
            'expense_type_id'=>$this->db->table('expense_types')->value('id')
                ?? $this->db->table('expense_types')->insertGetId(['description'=>'Temporal']),
            'expense_reason_id'=>$this->db->table('expense_reasons')->value('id')
                ?? $this->db->table('expense_reasons')->insertGetId(['description'=>'Temporal']),
            'supplier_id'=>$supplier,'date_of_issue'=>date('Y-m-d'),'time_of_issue'=>'12:00:00',
            'currency_type_id'=>'VES','exchange_rate_sale'=>'1','number'=>'QA-1',
            'items'=>[['description'=>'Papelería','total'=>'1.01'],['description'=>'Cintas','total'=>'2.02']],
            'total'=>'3.03','payments'=>[],
        ];
        [$status] = $send('POST','expenses',array_replace($entry,['total'=>'3.04']));
        self::assertSame(422,$status);
        [$status,$result,$raw] = $send('POST','expenses',$entry);
        self::assertSame(200,$status,substr($raw,0,300));
        $id = $result['data']['id'];
        [$status,$result] = $send('GET','expenses/'.$id);
        self::assertSame(200,$status);
        self::assertSame('3.030000000000',$result['data']['total']);
        $entry['number'] = 'QA-2';
        [$status,,$raw] = $send('PUT','expenses/'.$id,$entry);
        self::assertSame(200,$status,substr($raw,0,300));
        self::assertSame('QA-2',$this->db->table('expenses')->where('id',$id)->value('number'));
        [$status,,$raw] = $send('POST','expenses/'.$id.'/void',[]);
        self::assertSame(200,$status,substr($raw,0,300));
        self::assertSame('11',$this->db->table('expenses')->where('id',$id)->value('state_type_id'));
        [$status] = $send('PUT','expenses/'.$id,$entry);
        self::assertSame(409,$status);
    }

    private function exerciseOrderAndPurchase($keys, callable $send): void
    {
        $draft = array_intersect_key($this->input,array_flip([
            'customer_id','currency_type_id','exchange_rate_sale','items','total_taxed','total_igv',
            'total_taxes','total_value','total','time_of_issue','date_of_issue',
        ]));
        $draft['date_of_issue'] = date('Y-m-d');
        $draft['items'][0]['item'] = (array)$draft['items'][0]['item'];
        $keys->update(['scopes'=>'["order-notes:write","purchases:write"]']);
        $advance = ['payment_method_type_id'=>'01','date_of_payment'=>date('Y-m-d'),
            'payment'=>'1','original_amount'=>'1','currency_type_id'=>'VES','payment_destination_id'=>'cash'];
        $order = $draft + ['prefix'=>'PED','prepayments'=>[$advance]];
        $before = $this->db->table('order_notes')->count();
        $excess = $order;
        $excess['prepayments'][0]['payment'] = $excess['prepayments'][0]['original_amount'] = '233';
        [$status,,$raw] = $send('POST','order-notes',$excess);
        self::assertSame(422,$status,substr($raw,0,400));
        self::assertSame($before,$this->db->table('order_notes')->count());
        [$status,$saved,$raw] = $send('POST','order-notes',$order);
        self::assertSame(200,$status,substr($raw,0,400));
        $id = $saved['data']['id'];
        $orders = $this->db->table('order_notes')->where('id',$id);
        $paid = $orders->value('prepayments');
        self::assertCount(1,json_decode($paid,true,512,JSON_THROW_ON_ERROR));
        [$status] = $send('PUT','order-notes/'.$id,array_replace($order,['prepayments'=>[]]));
        self::assertSame(422,$status);
        [$status] = $send('PUT','order-notes/'.$id,$draft+['previous_prepayment_count'=>0,'additional_prepayments'=>[$advance]]);
        self::assertSame(409,$status);
        self::assertSame($paid,$orders->value('prepayments'));

        unset($draft['customer_id'], $draft['items'][0]['item']['item_warehouse_prices']);
        $purchase = $draft + ['supplier_id'=>$this->db->table('persons')->where('type','suppliers')->value('id'),
            'series'=>'CP01','number'=>901,'document_type_id'=>'01','payment_condition_id'=>'02'];
        [$status,$saved,$raw] = $send('POST','purchases',$purchase);
        self::assertSame(200,$status,substr($raw,0,400));
        self::assertTrue($this->db->table('purchases')->where(['id'=>$saved['data']['id'],'number'=>901])->exists());
    }

    private function exerciseSubscriptionApi($actor, callable $send): void
    {
        $this->grantIntegrationAccess($actor,'full_suscription_app',[]);
        $this->grantIntegrationAccess($actor,'suscription_app',[
            'suscription_app_plans','suscription_app_payments','suscription_app_pending_payments',
        ]);
        $period = $this->db->table('cat_periods')->where('active',1)->value('period');
        if (!$period) {
            $period = 'Y';
            $this->db->table('cat_periods')->insert(['period'=>$period,'name'=>'Anual','active'=>1]);
        }
        $line = array_intersect_key($this->input['items'][0],array_flip([
            'item_id','warehouse_id','quantity','unit_price','unit_value','price_type_id','affectation_igv_type_id',
            'total_base_igv','percentage_igv','total_igv','total_taxes','total_value','total',
        ]));
        $plan = ['name'=>'Temporal','description'=>'Suscripción de prueba','quantity_period'=>1,'periods'=>$period,
            'payment_method_type_id'=>'01','currency_type_id'=>'VES','total'=>'232','items'=>[array_map('strval',$line)]];
        $incomplete = $plan;
        unset($incomplete['items'][0]['unit_value']);
        [$status,,$raw] = $send('POST','subscriptions/plans',$incomplete);
        self::assertSame(422,$status,substr($raw,0,350));
        [$status,$data,$raw] = $send('POST','subscriptions/plans',$plan);
        self::assertSame(200,$status,substr($raw,0,350));
        $id = $data['data']['id'];
        self::assertNotEmpty($id);
        [$status,,$raw] = $send('PUT','subscriptions/plans/'.$id,array_replace($plan,['name'=>'Actualizado']));
        self::assertSame(200,$status,substr($raw,0,350));
        self::assertSame('Actualizado',$this->db->table('suscription_plans')->where('id',$id)->value('name'));
        [$status,$result,$raw] = $send('POST','subscriptions/subscribers',[
            'suscription_plan_id'=>$id,'parent_customer_id'=>$this->input['customer_id'],'start_date'=>date('Y-m-d'),
        ]);
        self::assertSame(200,$status,substr($raw,0,350));
        $subscriber = $result['data']['id'];
        self::assertNotEmpty($subscriber);
        $orders = $this->db->table('suscription_orders')->where('suscription_id',$subscriber);
        self::assertSame(1,$orders->count());
        $order = $orders->value('id');
        self::assertSame('232.000000000000',$orders->value('amount'));
        [$status] = $send('POST',"subscriptions/orders/$order/pay",['amount'=>'232']);
        self::assertSame(403,$status);
        self::assertSame(\Modules\FullSuscription\Models\Tenant\SuscriptionOrder::STATUS_PENDING,$orders->value('status'));
        [$status] = $send('POST',"subscriptions/orders/$order/notify",['medium'=>'email']);
        self::assertSame(403,$status);
        [$status,,$raw] = $send('POST',"subscriptions/orders/$order/reject",[]);
        self::assertSame(200,$status,substr($raw,0,350));
        self::assertSame(\Modules\FullSuscription\Models\Tenant\SuscriptionOrder::STATUS_REJECTED,$orders->value('status'));
        [$status] = $send('POST',"subscriptions/orders/$order/reject",[]);
        self::assertSame(409,$status);
        [$status] = $send('DELETE','subscriptions/plans/'.$id);
        self::assertSame(409,$status);
        self::assertNull($orders->value('documentable_id'));

        $subscriptions = $this->db->table('user_rel_suscription_plans');
        $enrollment = $subscriptions->insertGetId([
            'user_id'=>$actor->id,'items'=>'[]','customer'=>'{}','parent_customer'=>'{}','subscription_status'=>null,
        ]);
        foreach (['subscriptions','subscriptions/subscribers','subscriptions/payments'] as $resource) {
            [$status,$page,$raw] = $send('GET',$resource);
            self::assertSame(200,$status,substr($raw,0,250));
            $ids = array_column($page['data'],'id');
            self::assertContains($subscriber,$ids);
            self::assertNotContains($enrollment,$ids);
        }
        [$status] = $send('DELETE',"subscriptions/$enrollment");
        self::assertSame(404,$status);
        foreach (['PATCH','DELETE','DELETE'] as $method) {
            $suffix = $method === 'PATCH' ? '/status' : '';
            $body = $method === 'PATCH' ? ['status'=>'canceled'] : null;
            [$status,$response,$raw] = $send($method,"subscriptions/$subscriber".$suffix,$body);
            self::assertSame(200,$status,substr($raw,0,250));
            self::assertSame('canceled',$response['data']['status']);
        }
        self::assertSame('cancelled',$subscriptions->where('id',$subscriber)->value('subscription_status'));
        self::assertNull($subscriptions->where('id',$enrollment)->value('subscription_status'));
    }

    private function exerciseBranchAndExports($actor, int $items, string $token, callable $call): void
    {
        $this->grantIntegrationAccess($actor,'items',['items']);
        foreach (['purchases'=>['purchases_expenses','expenses'], 'finance'=>['finances_incomes','incomes']] as $area=>[$permission,$path]) {
            $this->grantIntegrationAccess($actor,$area,[$permission]);
            $this->db->table('integration_keys')->where('token_hash',hash('sha256',$token))->update(['scopes'=>json_encode([$path.':write'])]);
            [$status,$result,$raw] = $call('POST','/api/v1/'.$path,['payments'=>[],'items'=>[['description'=>'Detalle']]],
                $token,false,false,null,(string)\Illuminate\Support\Str::uuid());
            self::assertSame(422,$status,substr($raw,0,250));
            self::assertArrayHasKey('items.0.total',$result['errors']);
        }
        $this->grantIntegrationAccess($actor,'reports',[]);
        $keys = $this->db->table('integration_keys')->where('token_hash',hash('sha256',$token));
        $send = fn ($method,$uri,$body=null) => $call($method,'/api/v1/'.$uri,$body,$token,false,false,null,
            $method === 'GET' ? null : (string)\Illuminate\Support\Str::uuid());
        $keys->update(['scopes'=>'["expenses:write","expenses:read"]']);
        $this->exerciseExpenseApi($send);
        $keys->update(['scopes'=>json_encode(['subscriptions:write','subscriptions:read'])]);
        $this->exerciseSubscriptionApi($actor,$send);
        $keys->update(['scopes'=>json_encode(['items:read','items:write','price-labels:write','reports:write','download-tray:read','payment-methods:read'])]);
        $item = $this->input['items'][0]['item_id'];
        [$status,$response,$raw] = $send('GET','items');
        self::assertSame(200,$status,substr($raw,0,300));
        self::assertContains($item,array_column($response['data'],'id'));
        $locations = $this->db->table('item_warehouse')->where('item_id',$item);
        $original = $locations->value('warehouse_id');
        $branch = (array)$this->db->table('establishments')->find($actor->establishment_id);
        unset($branch['id']);
        $branch['code'] = '0009';
        $other = $this->db->table('establishments')->insertGetId($branch);
        $foreign = $this->db->table('warehouses')->insertGetId(['establishment_id'=>$other,'description'=>'Otra sede']);
        $this->grantIntegrationAccess($actor,'finance',['cash']);
        $accounts = $this->db->table('bank_accounts');
        $bank = ['bank_id'=>$this->db->table('banks')->value('id'),'description'=>'Cuenta temporal','currency_type_id'=>'VES','status'=>1];
        $own = $accounts->insertGetId($bank+['number'=>'LOCAL','establishment_id'=>$actor->establishment_id]);
        $private = $accounts->insertGetId($bank+['number'=>'OTRA','establishment_id'=>$other]);
        $shared = $accounts->insertGetId($bank+['number'=>'COMPARTIDA']);
        $methodsTable = $this->db->table('payment_method_types');
        $methodsTable->insert(['id'=>'Z9','description'=>'Otra sede','bank_account_id'=>$private,'is_active'=>true]);
        $methodsTable->insert(['id'=>'Z8','description'=>'Sede actual','bank_account_id'=>$own,'is_active'=>true]);
        $this->db->table('configurations')->update(['select_establishment_bank_account'=>true]);
        [$status,$methods,$raw] = $send('GET','payment-methods');
        self::assertSame(200,$status,substr($raw,0,320));
        $targets = array_column($methods['payment_destinations'],'id');
        self::assertContains($own,$targets);
        self::assertNotContains($private,$targets);
        self::assertNotContains($shared,$targets);
        self::assertArrayNotHasKey('bank_account_id',$methods['payment_method_type'][0]);
        self::assertNotContains('Z9',array_column($methods['payment_method_type'],'id'));
        self::assertContains('Z8',array_column($methods['payment_method_type'],'id'));
        $this->grantIntegrationAccess($actor,'preventa',['order-note']);
        $keys->update(['scopes'=>'["order-notes:write"]']);
        $advance = ['date_of_payment'=>date('Y-m-d'),'payment_method_type_id'=>'Z9','payment'=>'1','original_amount'=>'1'];
        $order = ['date_of_issue'=>date('Y-m-d'),'currency_type_id'=>'VES','items'=>[['item_id'=>$item]]];
        [$status,,$raw] = $send('POST','order-notes',$order+['prepayments'=>[$advance]]);
        self::assertSame(422,$status,substr($raw,0,250));
        [$status] = $send('POST','order-notes',$order+['additional_prepayments'=>[]]);
        self::assertSame(422,$status);
        $this->grantIntegrationAccess($actor,'purchases',['purchases_list']);
        $this->exerciseOrderAndPurchase($keys,$send);
        $this->grantIntegrationAccess($actor,'documents',['sale_notes']);
        $keys->update(['scopes'=>json_encode(['purchases:write','sale-notes:write','inventory:write','reports:write'])]);
        $draft = ['currency_type_id'=>'VES','date_of_issue'=>date('Y-m-d'),'items'=>[['item_id'=>$item]]];
        $before = $this->snapshot();
        foreach (['purchases','sale-notes'] as $target) {
            [$status,,$raw] = $send('POST',$target,$draft+['payments'=>[['payment_method_type_id'=>'Z9']]]);
            self::assertSame(422,$status,substr($raw,0,280));
        }
        foreach (['','135'] as $price) {
            $purchase = $draft;
            $purchase['items'][0] += ['update_purchase_price'=>true,
                'item'=>['item_warehouse_prices'=>[['id'=>1,'warehouse_id'=>$foreign,'price'=>$price]]]];
            [$status,,$raw] = $send('POST','purchases',$purchase);
            self::assertSame(422,$status,substr($raw,0,300));
        }
        self::assertSame($before,$this->snapshot());
        $keys->update(['scopes'=>json_encode(['items:read','items:write','price-labels:write','reports:write','download-tray:read'])]);
        $methodsTable->whereIn('id',['Z8','Z9'])->delete();
        $product = $this->db->table('items')->where('id',$item);
        $before = (array)$product->first();
        $edit = ['id'=>$item,'internal_id'=>$before['internal_id'] ?: 'TEMP-HTTP','description'=>$before['description'],
            'sale_unit_price'=>'1234.123456789123','stock_min'=>'0.000000000001'];
        $locations->update(['warehouse_id'=>$foreign]);
        [$status,$response] = $send('GET','items');
        self::assertSame(200,$status);
        self::assertNotContains($item,array_column($response['data'],'id'));
        [$status,,$raw] = $send('PUT','items/'.$item,array_replace($edit,['description'=>'Otra sede']));
        self::assertSame(404,$status,substr($raw,0,300));
        $locations->update(['warehouse_id'=>$original]);
        $this->grantIntegrationAccess($actor,'inventory',['inventory_transfers']);
        $movement = ['warehouse_id'=>$original,'warehouse_destination_id'=>$foreign,'description'=>'Validación de traslado',
            'items'=>[['item_id'=>$item,'quantity'=>'0.000000000001']]];
        $keys->update(['scopes'=>'["inventory:write"]']);
        [$status,,$raw] = $send('POST','inventory/transfers',$movement);
        self::assertSame(403,$status,substr($raw,0,320));
        $keys->update(['scopes'=>json_encode(['inventory:write','warehouse-'.$foreign.':write'])]);
        $this->db->table('item_warehouse')->insert(['item_id'=>$item,'warehouse_id'=>$foreign,'stock'=>'0']);
        $this->db->table('series')->insert(['establishment_id'=>$other,'document_type_id'=>'U4','number'=>'TU01']);
        $stock = $this->db->table('item_warehouse')->where('item_id',$item);
        $previousStock = $stock->where('warehouse_id',$original)->value('stock');
        [$status,$transfer,$raw] = $send('POST','inventory/transfers',$movement);
        self::assertSame(200,$status,substr($raw,0,350));
        $destinationStock = $this->db->table('item_warehouse')->where(['item_id'=>$item,'warehouse_id'=>$foreign]);
        self::assertSame('0.000000000001',$destinationStock->value('stock'));
        $reverse = 'inventory/transfers/'.$transfer['data']['id'].'/reverse';
        [$status,,$raw] = $send('POST',$reverse,['reason'=>'Conciliación de las dos sedes']);
        self::assertSame(200,$status,substr($raw,0,350));
        self::assertSame($previousStock,$stock->value('stock'));
        self::assertSame('0.000000000000',$destinationStock->value('stock'));
        [$status] = $send('POST',$reverse,['reason'=>'Segunda compensación indebida']);
        self::assertSame(409,$status);
        $keys->update(['scopes'=>json_encode(['items:read','items:write','price-labels:write','reports:write','download-tray:read'])]);
        [$status] = $send('PUT','items/'.$item,array_replace($edit,['stock_min'=>'incorrecto']));
        self::assertSame(422,$status);
        [$status,$record,$raw] = $send('PUT','items/'.$item,$edit);
        self::assertSame(200,$status,substr($raw,0,300));
        self::assertSame($edit['sale_unit_price'],$record['data']['sale_unit_price']);
        self::assertSame($edit['sale_unit_price'],$product->value('sale_unit_price'));
        self::assertSame($edit['stock_min'],$product->value('stock_min'));
        $product->update(array_intersect_key($before,array_flip(['internal_id','sale_unit_price','stock_min','calculation_snapshot','updated_at'])));
        $labels = $this->db->table('price_labels');
        if (!$labels->where('id',1)->exists()) {
            $labels->insert(['id'=>1,'position'=>1,'label'=>'Original']);
        }
        [$status,,$raw] = $send('DELETE','price-labels/1');
        self::assertSame(409,$status,substr($raw,0,300));
        self::assertTrue($labels->where('id',1)->exists());

        [$status] = $send('POST','reports/general-items/export',['date_start'=>date('Y-m-d'),'date_end'=>date('Y-m-d')]);
        self::assertSame(403,$status);
        $this->grantIntegrationAccess($actor,'documents',['list_document']);
        [$status,,$raw] = $send('POST','reports/general-items/export',['date_start'=>'2026-01-01','date_end'=>'2026-02-15']);
        self::assertSame(422,$status,substr($raw,0,300));
        $dates = ['date_start'=>date('Y-m-d'),'date_end'=>date('Y-m-d')];
        [$status,$response,$raw] = $send('POST','reports/general-items/export',$dates);
        self::assertSame(202,$status,substr($raw,0,350));
        self::assertSame('queued',$response['data']['status']);
        $ticket = $response['data']['public_id'];
        $path = 'download-tray/'.$ticket;
        [$status,$record,$raw] = $send('GET',$path);
        self::assertSame(200,$status,substr($raw,0,350));
        self::assertSame('ready',$record['data']['status']);
        [$status,,$file] = $send('GET',$path.'/download');
        self::assertSame(200,$status);
        self::assertSame($record['data']['checksum'],hash('sha256',$file));
        $second = 'sab_v1_'.bin2hex(random_bytes(32));
        $copy = (array)$keys->first();
        $copy['id'] = (string)\Illuminate\Support\Str::uuid();
        $copy['token_hash'] = hash('sha256',$second);
        $this->db->table('integration_keys')->insert($copy);
        [$status] = $call('GET','/api/v1/'.$path.'/download',null,$second);
        self::assertSame(404,$status);
        $keys->update(['scopes'=>'["download-tray:read"]']);
        [$status] = $send('POST','reports/general-items/export',$dates);
        self::assertSame(403,$status);
        $this->db->table('integration_exports')->where('public_id',$ticket)->update(['expires_at'=>now()->subMinute()]);
        [$status] = $send('GET',$path.'/download');
        self::assertSame(410,$status);
    }

    private function exerciseBatchReplay(callable $call, array $note, int $cash): void
    {
        $origin = $this->db->table('warehouses')->where('establishment_id',$this->input['establishment_id'])->value('id');
        $locations = $this->db->table('item_warehouse')->where('item_id',$this->input['items'][0]['item_id']);
        $stock = (clone $locations)->where('warehouse_id',$origin);
        // The snapshot is authoritative in SAB. Keep its exact fraction and the SQL projection aligned.
        $stock->update([
            'stock'=>'300',
            'calculation_snapshot'=>json_encode(\App\Support\Exact\Decimal::snapshot(['stock'=>'300']),JSON_THROW_ON_ERROR),
        ]);
        $initial = $this->snapshot();
        $amount = $this->db->table('sale_note_payments')->sum('payment');
        $keys = $numbers = $receipts = [];
        $start = hrtime(true);
        for ($batch=1; $batch<=5; $batch++) {
            $sales = [];
            for ($line=0; $line<20; $line++) {
                $entry = $note;
                $entry['client_sale_id'] = (string)Str::uuid();
                $entry['device_id'] = '60a78a9e-a7c3-4a3c-b71c-111111111111';
                $entry['cash_id'] = $cash;
                $entry['payload']['payments'][0]['operation_key'] = (string)Str::uuid();
                $keys[] = $entry['client_sale_id'];
                $sales[] = $entry;
            }
            [$status,$first,$raw]=$call('POST','/api/sellnow/sync/batch',['sales'=>$sales]);
            self::assertSame(200,$status,substr($raw,0,300));
            self::assertCount(20,$first['data'],substr($raw,-600));
            $committed = $this->snapshot();
            [$status,$again,$raw]=$call('POST','/api/sellnow/sync/batch',['sales'=>$sales]);
            self::assertSame(200,$status,substr($raw,0,300));
            self::assertCount(20,$again['data'],substr($raw,-600));
            foreach ($first['data'] as $index=>$row) {
                self::assertSame('confirmed',$row['data']['status'] ?? null,json_encode($row));
                $receipt = $row['data']['result']['data'];
                self::assertSame($receipt['id'],$again['data'][$index]['data']['result']['data']['id']);
                $receipts[] = $receipt['id'];
                $numbers[] = $receipt['number'];
            }
            self::assertSame($committed,$this->snapshot());
        }
        self::assertCount(100,array_unique($receipts));
        self::assertCount(100,array_unique($numbers));
        $salesTable = $this->db->table('sellnow_sales')->whereIn('client_sale_id',$keys);
        self::assertSame(100,$salesTable->where('status','confirmed')->where('cash_id',$cash)->count());
        self::assertSame($initial['notes']+100,$committed['notes']);
        self::assertSame($initial['documents'],$committed['documents']);
        self::assertSame($initial['payments']+100,$committed['payments']);
        self::assertSame($initial['links']+100,$committed['links']);
        self::assertSame($initial['stock']-200,$committed['stock']);
        self::assertSame('0.000000000000',$locations->where('warehouse_id','<>',$origin)->value('stock'));
        $collected = $this->db->table('sale_note_payments')->sum('payment');
        self::assertTrue(\App\Support\Exact\Decimal::of($collected)->minus($amount)->isEqualTo('23200'));
        fwrite(STDERR,sprintf("Sync 100 ventas, cinco lotes dobles y conciliación en %.1f s\n",(hrtime(true)-$start)/1e9));
    }

    private function snapshot(): array
    {
        return ['documents'=>$this->db->table('documents')->count(),'notes'=>$this->db->table('sale_notes')->count(),
            'payments'=>$this->db->table('document_payments')->count()+$this->db->table('sale_note_payments')->count(),
            'links'=>$this->db->table('cash_documents')->count(),
            'stock'=>(float)$this->db->table('item_warehouse')->where('item_id',$this->input['items'][0]['item_id'])->sum('stock')];
    }
}
