<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Opt-in, temporary browser environment.
 * @group browser-fixture
 */
final class BrowserFreeFormFixtureTest extends TestCase
{
    public function test_serve_temporary_free_form_tenant_until_released(): void
    {
        if (getenv('SAB_BROWSER_FIXTURE') !== '1' || getenv('SAB_POSTGRES_TESTS') !== '1') {
            self::markTestSkipped('La sesión de navegador temporal se inicia sólo explícitamente.');
        }
        $fixture=new class extends FiscalEmissionSchemaTest {
            public function start(): array { parent::setUp(); return (new \ReflectionMethod(parent::class,'bootHkaFixture'))->invoke($this); }
            public function stop(): void { parent::tearDown(); }
        };
        $server=null; $temp=null;
        try {
            [$db,$app,$input]=$fixture->start();
            $modules = getenv('SAB_MODULE_HTTP_CHECKS') === '1';
            $schema=$db->getSchemaBuilder();
            // This fixture shares the tenant and system connection; add only the
            // central configuration fields read by the authenticated layout.
            $schema->table('configurations',function ($t) {
                $t->boolean('use_login_global')->default(false);
                $t->boolean('tenant_show_ads')->default(false);
                $t->text('tenant_image_ads')->nullable();
            });
            $schema->create('websites',function ($t) { $t->bigIncrements('id');$t->string('uuid');$t->timestamps();$t->softDeletes(); });
            $schema->create('hostnames',function ($t) { $t->bigIncrements('id');$t->string('fqdn');$t->string('redirect_to')->nullable();$t->boolean('force_https')->default(false);$t->timestamp('under_maintenance_since')->nullable();$t->unsignedBigInteger('website_id');$t->timestamps();$t->softDeletes(); });
            $schema->create('plans',function ($t) { $t->increments('id');$t->string('name');$t->integer('limit_documents');$t->boolean('include_sale_notes_limit_documents')->default(false); });
            $schema->create('clients',function ($t) { $t->increments('id');$t->unsignedBigInteger('hostname_id');$t->string('name');$t->unsignedInteger('plan_id');$t->integer('whatsapp_messages_limit_override')->nullable(); });
            if ($modules || getenv('SAB_BROWSER_STOREFRONT_PRICES') === '1') {
                $schema->table('clients',function ($t) { $t->string('number')->nullable(); });
                $schema->create('column_visibility_configs',function ($t) { $t->bigIncrements('id');$t->string('module')->unique();$t->json('columns');$t->timestamps(); });
            }
            $db->table('websites')->insert(['id'=>1,'uuid'=>$db->getDatabaseName()]);
            $hostname=$db->table('hostnames')->insertGetId(['fqdn'=>'qa-forma-libre.localhost','website_id'=>1]);
            $db->table('plans')->insert(['id'=>1,'name'=>'Plan temporal','limit_documents'=>0]);
            $db->table('clients')->insert(['hostname_id'=>$hostname,'name'=>'Empresa de pruebas','plan_id'=>1]);
            $db->table('companies')->update(['fiscal_emission_mode'=>'free_form','fiscal_environment'=>'demo']);
            // A continuous-unit item is available to the Garage/POS workflows.
            if ($modules && getenv('SAB_MACHINE_TEST') === '1') {
                $db->table('items')->where('internal_id', 'MOCK-ITEM-VES-001')->update(['is_for_production' => true]);
            }
            $db->table('items')->where('internal_id','MOCK-ITEM-VES-001')->update(['calculate_quantity'=>true,'unit_type_id'=>'LT']);
            $db->table('configurations')->update(['auto_send_hka'=>false,
                'login'=>json_encode(['type'=>'image','image'=>'/images/login-v2.svg','position_form'=>'right','show_logo_in_form'=>false,
                    'position_logo'=>'top-left','show_socials'=>false],JSON_THROW_ON_ERROR)]);
            if ($modules || getenv('SAB_BROWSER_LIST_TOTALS') === '1') {
                $db->table('configurations')->update(['show_totals_on_cpe_list'=>true]);
            }
            $today=(new \DateTimeImmutable('now',new \DateTimeZone('America/Caracas')))->format('Y-m-d');
            $db->table('exchange_rates')->updateOrInsert(['date'=>$today],['date_original'=>$today,
                'sale_original'=>'40','purchase_original'=>'40','sale'=>'40','purchase'=>'40']);
            if ($modules || getenv('SAB_BROWSER_LIST_TOTALS') === '1') {
                $pendingCommissions=getenv('SAB_BROWSER_PENDING_COMMISSIONS') === '1';
                $yesterday=(new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
                if ($pendingCommissions) {
                    $db->table('configurations')->update(['finances'=>json_encode(['restriction_expired_debt'=>true,'max_expired_days'=>3])]);
                    $db->table('payment_method_types')->where('id','10')->update(['collection_kind'=>'cash','currency_type_id'=>'USD',
                        'cash_currency_type_id'=>'USD','is_cash'=>1,'is_active'=>1]);
                    \Modules\Sale\Models\PendingAccountCommission::create(['seller_id'=>$input['user_id'],'commission_type'=>'porcentaje','amount'=>'10']);
                }
                if (getenv('SAB_BROWSER_COMMISSIONS') === '1') {
                    $db->table('items')->where('id',$input['items'][0]['item_id'])->update(['commission_type'=>'percentage','commission_amount'=>'10']);
                }
                foreach ($modules || \App\Services\SalesDocumentCurrency::usesBolivars() ? ['VES'] : ['VES', 'USD'] as $currency) {
                    $case = array_replace($input, [
                        'external_id'=>(string) \Illuminate\Support\Str::uuid(),
                        'date_of_issue'=>$today, 'currency_type_id'=>$currency,
                        'exchange_rate_sale'=>'40', 'payments'=>[], 'payment_condition_id'=>'02',
                    ]);
                    if (getenv('SAB_BROWSER_COMMISSIONS') === '1' || $pendingCommissions) $case['seller_id']=$input['user_id'];
                    if ($pendingCommissions) {
                        $case['date_of_issue']=$yesterday;
                        $case['invoice']['date_of_due']=$yesterday;
                    }
                    $document = (new \App\CoreFacturalo\Facturalo())->forWebDocuments()->save($case)->getDocument()->fresh();
                    self::assertSame($currency, $document->currency_type_id);
                    if (getenv("SAB_BROWSER_SUMMARY") === "1") {
                        $db->table("documents")->where("id", $document->id)->update(["state_type_id" => "05"]);
                    }
                    self::assertSame('232', \App\Support\Exact\Decimal::represent($document->exactValue('total')));
                    if (getenv('SAB_BROWSER_CASH_REPORT') === '1') {
                        $cashId=$db->table('cash')->where('user_id',$input['user_id'])->where('state',true)->value('id');
                        self::assertNotNull($cashId);
                        $db->table('cash_documents')->updateOrInsert(['cash_id'=>$cashId,'document_id'=>$document->id]);
                    }
                    if ($pendingCommissions) {
                        \App\Services\Fiscal\FiscalDocumentPersistence::payment($document,[
                            'date_of_payment'=>$today,'payment_method_type_id'=>$currency === 'USD' ? '10' : '01',
                            'payment_destination_id'=>'cash','currency_type_id'=>$currency,
                            'original_amount'=>$currency === 'USD' ? '5' : '10','exchange_rate'=>'40',
                            'igtf_status'=>'not_applicable','operation_key'=>(string) \Illuminate\Support\Str::uuid(),
                        ]);
                    }
                }
            }
            $db->table('users')->where('id',$input['user_id'])->update([
                'email'=>'qa-forma-libre@example.test','password'=>password_hash('sab-temporal-qa',PASSWORD_BCRYPT),
                'email_verified_at'=>'2026-10-19 12:00:00',
            ]);
            // Expose commercial workflows to this synthetic tenant only.
            foreach (['order-note','quotations','dispatches','technical-service','list_document','new_document'] as $value) {
                $level=$db->table('module_levels')->where('value',$value)->first();
                self::assertNotNull($level, "El catálogo temporal debe incluir $value.");
                $db->table('module_user')->updateOrInsert(['user_id'=>$input['user_id'],'module_id'=>$level->module_id]);
                $db->table('module_level_user')->updateOrInsert(['user_id'=>$input['user_id'],'module_level_id'=>$level->id]);
            }
            if ($modules || getenv('SAB_BROWSER_STOREFRONT_PRICES') === '1') {
                $quotationId=$db->table('quotations')->insertGetId([
                    'user_id'=>$input['user_id'],'external_id'=>(string)\Illuminate\Support\Str::uuid(),
                    'establishment_id'=>$input['establishment_id'],'establishment'=>json_encode(\App\CoreFacturalo\Requests\Inputs\Common\EstablishmentInput::set($input['establishment_id'])),
                    'source'=>'ecommerce','fiscal_environment'=>'demo','state_type_id'=>'05','prefix'=>'COT','series'=>'COT1','number'=>1,
                    'date_of_issue'=>$today,'time_of_issue'=>'09:00:00','customer_id'=>$input['customer_id'],
                    'customer'=>json_encode(\App\CoreFacturalo\Requests\Inputs\Common\PersonInput::set($input['customer_id'])),
                    'currency_type_id'=>'VES','exchange_rate_sale'=>'40','total'=>'0','created_at'=>now(),'updated_at'=>now(),
                ]);
                \App\Models\Tenant\QuotationItem::create(array_replace($input['items'][0],[
                    'quotation_id'=>$quotationId,'quantity'=>'0.333333333333','unit_price'=>'3','affectation_igv_type_id'=>'20']));
            }
            if (getenv('SAB_BROWSER_REPORTS') === '1') {
                $module=$db->table('modules')->where('value','reports')->first();
                self::assertNotNull($module);
                $db->table('module_user')->updateOrInsert(['user_id'=>$input['user_id'],'module_id'=>$module->id]);
            }
            if ($modules || getenv('SAB_BROWSER_HOTEL') === '1') {
                $level=$db->table('module_levels')->where('value','hotels_reception')->first();
                self::assertNotNull($level);
                $db->table('module_user')->updateOrInsert(['user_id'=>$input['user_id'],'module_id'=>$level->module_id]);
                $db->table('module_level_user')->updateOrInsert(['user_id'=>$input['user_id'],'module_level_id'=>$level->id]);
                $category=$db->table('hotel_categories')->insertGetId(['description'=>'Categoría temporal','establishment_id'=>$input['establishment_id']]);
                $floor=$db->table('hotel_floors')->insertGetId(['description'=>'Piso temporal','establishment_id'=>$input['establishment_id']]);
                $paidRoom=getenv('SAB_BROWSER_HOTEL_PAID') === '1';
                $roomProduct=$paidRoom ? \App\Models\Tenant\Item::where('internal_id','MOCK-SERV-VES-001')->firstOrFail() : null;
                $roomItemId=$paidRoom ? $roomProduct->id : $input['items'][0]['item_id'];
                $room=$db->table('hotel_rooms')->insertGetId(['name'=>'Prueba 101','hotel_category_id'=>$category,'hotel_floor_id'=>$floor,
                    'item_id'=>$roomItemId,'status'=>'OCUPADO','establishment_id'=>$input['establishment_id']]);
                if (getenv('SAB_PWA_BROWSER') === '1') {
                    $vacant = $db->table('hotel_rooms')->insertGetId(['name' => 'Prueba 102', 'hotel_category_id' => $category,
                        'hotel_floor_id' => $floor, 'item_id' => $roomItemId, 'status' => 'DISPONIBLE', 'establishment_id' => $input['establishment_id']]);
                    $rate = $db->table('hotel_rates')->insertGetId(['description' => 'Tarifa QA', 'establishment_id' => $input['establishment_id']]);
                    $db->table('hotel_room_rates')->insert(['hotel_room_id' => $vacant, 'hotel_rate_id' => $rate, 'price' => '116']);
                }
                $rentId = $db->table('hotel_rents')->insertGetId(['customer_id'=>$input['customer_id'],'customer'=>json_encode($input['customer']),
                    'hotel_room_id'=>$room,'payment_status'=>$paidRoom ? 'PAID' : 'DEBT','output_date'=>$today,'output_time'=>'12:00','establishment_id'=>$input['establishment_id']]);
                $roomItem=$input['items'][0];
                if ($paidRoom) { $roomItem['item_id']=$roomItemId; $roomItem['item']=$roomProduct->toArray(); }
                $roomItem['price_input']=['amount'=>'116','currency_type_id'=>'VES','includes_iva'=>true];
                $db->table('hotel_rent_items')->insert(['type'=>'HAB','hotel_rent_id'=>$rentId,'item_id'=>$roomItem['item_id'],
                    'item'=>json_encode($roomItem,JSON_THROW_ON_ERROR),'payment_status'=>$paidRoom ? 'PAID' : 'DEBT']);
            }
            if (getenv('SAB_PWA_BROWSER') === '1' || getenv('SAB_PWA_HTTP_CHECKS') === '1') {
                $process = $db->table('documentary_processes')->insertGetId(['name' => 'Proceso QA', 'description' => 'Ensayo',
                    'documentary_offices' => '[]', 'documentary_offices_order' => '[]']);
                $office = $db->table('documentary_offices')->orderBy('id')->value('id');
                foreach (['EXP-QA-LOCAL' => $input['establishment_id'], 'EXP-QA-OTRA' => 999999] as $invoice => $branch) {
                    $db->table('documentary_files')->insert([
                        'establishment_id' => $branch, 'user_id' => $input['user_id'], 'invoice' => $invoice,
                        'documentary_process_id' => $process, 'documentary_office_id' => $office,
                        'year' => substr($today, 0, 4), 'date_register' => $today, 'time_register' => '10:00:00',
                        'person_id' => $db->table('quotations')->value('customer_id'), 'sender' => '{"name":"Ensayo"}',
                        'requirements' => '[]', 'created_at' => $today.' 10:00:00', 'updated_at' => $today.' 10:00:00',
                    ]);
                }
            }
            if ($modules) {
                \Tests\Support\SabModuleHttpChecks::seed($db);
                if (getenv('SAB_PWA_BROWSER') === '1') {
                    if (getenv('SAB_BROWSER_CONSIGNED') === '1') {
                        $customer = $db->table('persons')->where('name', 'MOCK-CLIENTE-VENEZUELA')->sole();
                        $consigned = $db->table('consigneds')->insertGetId(['name' => 'Consignado QA',
                            'number' => '76543210', 'identity_document_type_id' => $customer->identity_document_type_id]);
                        $db->table('person_addresses')->insert(['person_id' => $customer->id, 'country_id' => 'VE',
                            'address' => 'Dirección QA 27', 'has_consigned' => true, 'consigned_id' => $consigned]);
                        $db->table('configurations')->update(['enable_consigned' => true]);
                    }
                    // The original report controls appear only when the month contains records.
                    $quote = $db->table('quotations')->first();
                    $reportBase = ['user_id' => $quote->user_id, 'establishment_id' => $quote->establishment_id,
                        'fiscal_environment' => 'demo', 'state_type_id' => '05', 'date_of_issue' => $quote->date_of_issue,
                        'time_of_issue' => '09:00:00', 'currency_type_id' => 'VES', 'exchange_rate_sale' => '1',
                        'total' => '12.34', 'number' => 1, 'created_at' => now(), 'updated_at' => now()];
                    $db->table('fixed_asset_items')->insert([
                        'name' => 'ACTIVO QA ORIGINAL', 'description' => 'Activo para el formulario de compras',
                        'item_type_id' => '01', 'internal_id' => 'QA-AF-001',
                        'unit_type_id' => $db->table('items')->where('internal_id', 'MOCK-ITEM-VES-001')->value('unit_type_id'),
                        'currency_type_id' => 'VES', 'purchase_unit_price' => '50.00',
                        'purchase_affectation_igv_type_id' => '20', 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $db->table('fixed_asset_purchases')->insert($reportBase + [
                        'external_id' => (string) \Illuminate\Support\Str::uuid(), 'group_id' => '01', 'document_type_id' => '01',
                        'series' => 'AF01', 'supplier_id' => 3, 'supplier' => $quote->customer]);
                    $db->table('sale_notes')->insert($reportBase + ['external_id' => (string) \Illuminate\Support\Str::uuid(),
                        'establishment' => $quote->establishment, 'customer_id' => $quote->customer_id,
                        'customer' => $quote->customer, 'prefix' => 'NV', 'document_type_id' => '80', 'series' => 'NV01']);
                    $pilot = $db->table('hostnames')->insertGetId(['fqdn' => 'piloto.benahia.com', 'website_id' => 1]);
                    $pilotClient = $db->table('clients')->insertGetId(['hostname_id' => $pilot, 'name' => 'Piloto QA', 'plan_id' => 1,
                        'number' => $db->table('companies')->value('number')]);
                    $db->table('payment_orders')->insert([
                        'client_id' => $pilotClient, 'created_by' => 'Autoregistro', 'order_state_id' => 1,
                        'uuid' => (string) \Illuminate\Support\Str::uuid(),
                    ]);
                    $db->table('users')->whereIn('id', [1, 2])->update(['active' => true]);
                    foreach ([1, 2] as $owner) {
                        $db->table('download_tray')->insert(['user_id' => $owner, 'module' => 'Bandeja QA '.($owner === 1 ? 'propia' : 'ajena'),
                            'format' => 'PDF', 'created_at' => now()]);
                    }
                    $db->table('module_user')->updateOrInsert([
                        'user_id' => 2, 'module_id' => $db->table('modules')->where('value', 'dashboard')->value('id'),
                    ]);
                    foreach (['drivers', 'dispatchers'] as $catalog) {
                        $db->table($catalog)->whereNull('created_at')->update(['created_at' => now(), 'updated_at' => now()]);
                    }
                    if (getenv('SAB_BROWSER_LOAN') === '1') {
                        $bank = $db->table('banks')->where('active', true)->orderBy('id')->value('id');
                        $db->table('bank_accounts')->insert([
                            'bank_id' => $bank, 'description' => 'Cuenta de ensayo PWA', 'number' => '00000000000000000123',
                            'currency_type_id' => 'VES', 'status' => 1, 'establishment_id' => 1,
                        ]);
                    }
                    // Existing menu option absent from the base seed. Only the lab admin receives it.
                    if (!$db->table('module_levels')->where('value', 'bank_loan')->exists()) {
                        $level = $db->table('module_levels')->insertGetId([
                            'id' => $db->table('module_levels')->max('id') + 1,
                            'module_id' => $db->table('modules')->where('value', 'finance')->value('id'),
                            'value' => 'bank_loan', 'description' => 'Crédito bancario QA',
                        ]);
                        $db->table('module_level_user')->insert(['user_id' => 1, 'module_level_id' => $level]);
                    }
                }
            }
            $temp=sys_get_temp_dir().'/sab-browser-'.bin2hex(random_bytes(6));
            mkdir($temp,0700);
            foreach (['framework/views','framework/cache','framework/sessions','logs','tenant'] as $directory) mkdir($temp.'/'.$directory,0700,true);
            $private=$temp.'/fixture.json';
            file_put_contents($private,json_encode(['connection'=>$db->getConfig(),'storage'=>$temp, 'public_search_enabled'=>$modules],JSON_THROW_ON_ERROR));
            chmod($private,0600);
            file_put_contents($temp.'/alive','1');
            $socket=stream_socket_server('tcp://127.0.0.1:0',$errno,$error);
            if (!$socket) throw new \RuntimeException($error);
            $address=stream_socket_get_name($socket,false); fclose($socket);
            $env=getenv(); $env['SAB_EXACT_HTTP_FIXTURE']=$private; $env['APP_ENV']='testing';
            if ($modules) {
                $env['APP_URL_BASE'] = 'localhost';
                $env['PREFIX_URL'] = 'qa-central';
            }
            $server=proc_open([PHP_BINARY,'-d','opcache.enable_cli=1','-S',$address,'-t',base_path('public'),dirname(__DIR__).'/Support/exact_http_router.php'],
                [0=>['pipe','r'],1=>['file',$temp.'/server.log','a'],2=>['file',$temp.'/server.log','a']],$pipes,base_path(),$env);
            if (!is_resource($server)) throw new \RuntimeException('No se pudo iniciar el servidor temporal.');
            fclose($pipes[0]);
            for ($attempt=0;$attempt<100;$attempt++) {
                $probe=@stream_socket_client('tcp://'.$address,$errno,$error,0.1);
                if ($probe) { fclose($probe); break; }
                usleep(50000);
            }
            if (!$probe) throw new \RuntimeException('El servidor temporal no respondió.');
            if ($modules) {
                \Tests\Support\SabModuleHttpChecks::run($address, $temp);
                if (getenv('SAB_MODULE_BROWSER') !== '1') return;
            }
            if (getenv('SAB_PWA_HTTP_CHECKS') === '1') {
                (new \Tests\Support\SabPwaHttpChecks())->run($db, $address, $input['user_id']);
                if (getenv('SAB_PWA_BROWSER') !== '1') return;
            }
            if (getenv('SAB_PWA_BROWSER') === '1') {
                // El laboratorio aislado comparte una base desechable para el esquema central y el tenant.
                if (!$db->getSchemaBuilder()->hasTable('tenant_tasks')) {
                    $migration = glob(database_path('migrations/*create_tenant_tasks_table.php'));
                    self::assertCount(1, $migration);
                    (require $migration[0])->up();
                }
                $db->table('persons')->where('id', 2)->update([
                    'department_id' => '14', 'province_id' => '0229', 'district_id' => '000619',
                ]);
                $db->table('dispatchers')->where('id', 1)->update([
                    'identity_document_type_id' => '6', 'number' => 'J123456789', 'name' => 'Transporte QA',
                ]);
                $db->table('series')->insert([
                    'establishment_id' => $db->table('users')->where('id', $input['user_id'])->value('establishment_id'),
                    'document_type_id' => '01', 'number' => 'FQ71',
                ]);
                $db->table('series')->insert([
                    'establishment_id' => $db->table('users')->where('id', $input['user_id'])->value('establishment_id'),
                    'document_type_id' => '01', 'number' => '0071', 'contingency' => true,
                ]);
                $db->table('offline_configurations')->update([
                    'is_client' => false, 'token_server' => 'QA-OFFLINE', 'url_server' => 'https://example.invalid/sab',
                ]);
            }
            $context=stream_context_create(['http'=>['header'=>"Host: qa-forma-libre.localhost\r\n",'timeout'=>20,'ignore_errors'=>true]]);
            $login=file_get_contents('http://'.$address.'/login',false,$context);
            self::assertStringContainsString('Bienvenido',$login,'No se pudo cargar el acceso temporal.');
            self::assertStringContainsString('200', $http_response_header[0] ?? '');
            self::assertNotEmpty(array_filter($http_response_header,fn ($header)=>str_starts_with($header,'Content-Security-Policy:')));
            $manifest=json_decode(file_get_contents(base_path('public/build/manifest.json')),true,512,JSON_THROW_ON_ERROR);
            $asset=$manifest['resources/js/app.js']['file'] ?? null;
            if (!$asset) throw new \RuntimeException('No se encontró el asset compilado de la aplicación.');
            $stream=fopen('http://'.$address.'/build/'.$asset,'rb',false,$context);
            self::assertNotFalse($stream,'No se pudo cargar el asset compilado.');
            self::assertNotSame('',fread($stream,128)); fclose($stream);
            $themes=json_decode(file_get_contents('http://'.$address.'/json/themes/themes.json',false,$context),true,512,JSON_THROW_ON_ERROR);
            self::assertNotEmpty($themes,'No se pudo cargar el catálogo de temas.');
            $sessionId=bin2hex(random_bytes(20));
            file_put_contents($temp.'/framework/sessions/'.$sessionId,serialize([
                '_token'=>bin2hex(random_bytes(20)),
                'login_web_'.sha1(\Illuminate\Auth\SessionGuard::class)=>$input['user_id'],
            ]));
            $key=str_repeat('k',32);
            $cookie=(new \Illuminate\Encryption\Encrypter($key,'AES-256-CBC'))->encrypt(
                \Illuminate\Cookie\CookieValuePrefix::create('sab_exact_http_session',$key).$sessionId,false);
            $authenticated=stream_context_create(['http'=>['header'=>"Host: qa-forma-libre.localhost\r\nCookie: sab_exact_http_session=".rawurlencode($cookie)."\r\n",'timeout'=>20,'ignore_errors'=>true]]);
            $documents=file_get_contents('http://'.$address.'/documents',false,$authenticated);
            self::assertStringContainsString('200', $http_response_header[0] ?? '');
            self::assertStringContainsString('Forma libre',$documents,'El listado autenticado debe cargar en Forma libre.');
            self::assertStringContainsString('Facturas y notas',$documents,'El menú debe identificar los comprobantes vigentes.');
            self::assertStringNotContainsString('Boleta/factura',$documents,'El menú no debe ofrecer tipos retirados.');
            fwrite(STDOUT,"\nBROWSER_FIXTURE http://qa-forma-libre.localhost:".substr(strrchr($address,':'),1)." $temp\n");
            $deadline=time()+1800;
            do {
                clearstatcache(true,$temp.'/alive');
                if (!is_file($temp.'/alive') || !proc_get_status($server)['running'] || time()>=$deadline) break;
                sleep(1);
            } while (true);
            self::assertTrue(true);
        } finally {
            if (is_resource($server)) { proc_terminate($server); proc_close($server); }
            if ($temp && is_dir($temp)) (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($temp);
            $fixture->stop();
        }
    }
}
