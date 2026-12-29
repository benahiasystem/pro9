<?php

namespace Tests\Support;

use Illuminate\Database\Connection;
use PHPUnit\Framework\Assert;

/** Runs only inside BrowserFreeFormFixtureTest on its disposable PostgreSQL schema. */
final class SabPwaHttpChecks
{
    public function run(Connection $db, string $address, int $userId): void
    {
        Assert::assertMatchesRegularExpression('/^127\.0\.0\.1:[0-9]+$/D', $address);
        Assert::assertMatchesRegularExpression('/^sab_fiscal_test_[a-f0-9]{12}$/D', $db->getDatabaseName());
        foreach (['piloto', 'otra'] as $label) {
            $db->table('hostnames')->insert(['fqdn' => "$label.benahia.com", 'website_id' => 1]);
        }
        $module = $db->table('modules')->where('value', 'items')->value('id');
        $level = $db->table('module_levels')->where('module_id', $module)->where('value', 'items')->value('id');
        $assignment = ['user_id' => $userId, 'module_level_id' => $level];
        $db->table('module_user')->updateOrInsert(['user_id' => $userId, 'module_id' => $module]);
        $db->table('module_level_user')->updateOrInsert($assignment);
        $db->table('users')->where('id', $userId)->update(['active' => true]);

        $db->table('business_turns')->where('value', 'hotel')->update(['active' => true]);
        $db->table('module_user')->updateOrInsert(['user_id' => $userId,
            'module_id' => $db->table('modules')->where('value', 'configuration')->value('id')]);
        $db->table('module_user')->updateOrInsert(['user_id' => $userId,
            'module_id' => $db->table('modules')->where('value', 'full_suscription_app')->value('id')]);
        $db->table('module_user')->updateOrInsert(['user_id' => $userId,
            'module_id' => $db->table('modules')->where('value', 'dashboard')->value('id')]);
        foreach (['account_report', 'account_formats', 'account_summary', 'inventory_report_kardex', 'inventory_report', 'cash', 'pos', 'quotations', 'purchases_list', 'sale_notes', 'drivers', 'transports', 'dispatchers', 'documentary_files', 'documentary_actions', 'documentary_documents', 'documentary_offices', 'documentary_process', 'items_services', 'clients', 'purchases_suppliers', 'items_brands', 'items_categories', 'clients_types', 'hotels_reception', 'hotels_rooms', 'hotels_floors', 'hotels_rates', 'hotels_cats'] as $permission) {
            $entry = $db->table('module_levels')->where('value', $permission)->first();
            Assert::assertNotNull($entry);
            $db->table('module_user')->updateOrInsert(['user_id' => $userId, 'module_id' => $entry->module_id]);
            $db->table('module_level_user')->updateOrInsert(['user_id' => $userId, 'module_level_id' => $entry->id]);
        }
        $quote = $db->table('quotations')->first();
        $base = ['user_id' => $userId, 'establishment_id' => $quote->establishment_id,
            'fiscal_environment' => 'demo', 'state_type_id' => '05', 'date_of_issue' => $quote->date_of_issue,
            'time_of_issue' => '09:00:00', 'currency_type_id' => 'VES', 'exchange_rate_sale' => '1',
            'total' => '12.34', 'number' => 1, 'created_at' => now(), 'updated_at' => now()];
        foreach (['purchases', 'fixed_asset_purchases'] as $table) {
            $db->table($table)->insert($base + ['external_id' => (string) \Illuminate\Support\Str::uuid(),
                'group_id' => '01', 'document_type_id' => '01', 'series' => 'AF01',
                'supplier_id' => $quote->customer_id, 'supplier' => $quote->customer]);
        }
        $db->table('sale_notes')->insert($base + ['external_id' => (string) \Illuminate\Support\Str::uuid(),
            'establishment' => $quote->establishment, 'customer_id' => $quote->customer_id,
            'customer' => $quote->customer, 'prefix' => 'NV', 'document_type_id' => '80', 'series' => 'NV01']);
        $common = ['user_id' => $userId, 'establishment_id' => $quote->establishment_id,
            'establishment' => $quote->establishment, 'fiscal_environment' => 'demo',
            'date_of_issue' => $quote->date_of_issue, 'time_of_issue' => '09:00:00',
            'customer' => $quote->customer, 'customer_id' => $quote->customer_id];
        $db->table('order_notes')->insert($common + ['external_id' => (string) \Illuminate\Support\Str::uuid(),
            'prefix' => 'PED', 'state_type_id' => '05', 'currency_type_id' => 'VES',
            'exchange_rate_sale' => '1', 'total' => '12.34']);
        $db->table('dispatches')->insert($common + ['external_id' => (string) \Illuminate\Support\Str::uuid(),
            'state_type_id' => '01', 'ubl_version' => '2.1', 'document_type_id' => '09', 'series' => 'OE',
            'number' => 1, 'transport_mode_type_id' => '02', 'transfer_reason_type_id' => '04',
            'date_of_shipping' => $quote->date_of_issue, 'transshipment_indicator' => false,
            'unit_type_id' => 'KG', 'total_weight' => 1]);
        if (getenv('SAB_PWA_BROWSER') === '1') {
            $seller = (array) $db->table('users')->where('id', $userId)->first();
            unset($seller['id']);
            $seller['type'] = 'seller';
            $seller['email'] = 'qa-seller@example.test';
            $seller['api_token'] = bin2hex(random_bytes(20));
            $sellerId = $db->table('users')->insertGetId($seller);
            foreach (['finance', 'dashboard', 'documents'] as $module) {
                $db->table('module_user')->insert(['user_id' => $sellerId,
                    'module_id' => $db->table('modules')->where('value', $module)->value('id')]);
            }
            foreach (['cash', 'sale_notes'] as $level) {
                $db->table('module_level_user')->insert(['user_id' => $sellerId,
                    'module_level_id' => $db->table('module_levels')->where('value', $level)->value('id')]);
            }
            return;
        }
        $cookie = $csrf = $grant = '';
        $send = function (string $path, int $status, ?array $body = null, string $label = 'piloto', string $method = 'POST')
            use ($address, &$cookie, &$csrf, &$grant) {
            if ($path === 'productos') {
                $body ??= [];
            }
            $headers = ["Host: $label.benahia.com", 'X-Forwarded-Proto: https', 'Accept: application/json',
                'X-Requested-With: XMLHttpRequest', 'X-SAB-PWA: 1', 'Content-Type: application/json',
                "Cookie: $cookie", "X-CSRF-TOKEN: $csrf", "X-SAB-Grant: $grant"];
            $options = ['header' => $headers, 'timeout' => 25, 'ignore_errors' => true, 'follow_location' => 0];
            if ($body !== null) {
                $options['method'] = $method;
                $options['content'] = json_encode($body, JSON_THROW_ON_ERROR);
            }
            $web = str_starts_with($path, '/');
            $target = $web ? $path : '/sab-ui/'.$path;
            $view = $web && !str_starts_with($path, '/items/record/') && !str_starts_with($path, '/dashboard/') && !str_starts_with($path, '/consigneds/search_by_customer/')
                && !str_starts_with($path, '/claims/') && !str_starts_with($path, '/claimChannels/')
                && !str_starts_with($path, '/statusClaim/') && !in_array($path, ['/users/records', '/establishments/records'], true)
                && !str_starts_with($path, '/transfers/') && !str_starts_with($path, '/devolutions/search-items')
                && !str_starts_with($path, '/sale-opportunities/search/customers')
                && !str_starts_with($path, '/consigneds/addresses') && !str_starts_with($path, '/documents/search/customers')
                && !str_starts_with($path, '/pos/items') && !str_starts_with($path, '/pos/search_items_cat')
                && !str_starts_with($path, '/dispatches/record/') && !str_starts_with($path, '/documents/record/') && !str_starts_with($path, '/hotels/rooms/tables/') && !str_starts_with($path, '/account/') && !str_starts_with($path, '/pos/history-') && !str_starts_with($path, '/quotations/') && !str_starts_with($path, '/cash/') && !str_starts_with($path, '/persons/')
                && !str_starts_with($path, '/tribute_concept_types/') && !str_starts_with($path, '/bank_accounts/') && !str_starts_with($path, '/inventory/report/') && !str_starts_with($path, '/reports/') && !str_starts_with($path, '/fiscal-profiles/customer/') && $body === null && !str_contains($path, '/columns') && !in_array($path, [
                '/inventories/configuration/record', '/company_accounts/record', '/documents/create', '/documents/tables', '/configurations/getFormats', '/configurations/templates/ticket/records', '/configurations/preprinted/getFormats',
                '/offline-configurations/record', '/pos/status_configuration', '/configurations/record', '/companies/record', '/payment-configurations/record',
            ], true);
            if ($view) {
                $options['header'] = array_diff($headers, ['X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
                $options['header'][] = 'Accept: text/html';
            }
            $data = file_get_contents("http://$address$target", false, stream_context_create(['http' => $options]));
            Assert::assertStringContainsString(" $status ", $http_response_header[0], $path.(str_ends_with($path, '/rent/store') ? ' '.substr($data, 0, 240) : ''));
            Assert::assertStringContainsString('no-store', implode("\n", $http_response_header));
            foreach ($http_response_header as $header) {
                if (!str_starts_with(strtolower($header), 'set-cookie:')) {
                    continue;
                }
                Assert::assertStringNotContainsString('xsrf-token=', strtolower($header));
                Assert::assertStringNotContainsString('remember_web_', strtolower($header));
                if (preg_match('/^Set-Cookie: (__Host-sab-pwa-[^;]+)/i', $header, $match)) {
                    Assert::assertStringContainsString('secure', strtolower($header));
                    Assert::assertStringContainsString('httponly', strtolower($header));
                    Assert::assertStringContainsString('samesite=strict', strtolower($header));
                    Assert::assertStringNotContainsString('domain=', strtolower($header));
                    $cookie = $match[1];
                }
            }
            if ($status === 200 && preg_match('~^/reports/(sales|quotations|sale-notes)/(excel|pdf)\?~', $path, $report)) {
                Assert::assertStringStartsWith($report[2] === 'excel' ? 'PK' : '%PDF-', $data);
                return [];
            }
            if ($status === 200 && str_contains($path, '/download?') && str_starts_with($path, '/account/')) {
                Assert::assertStringContainsString('content-disposition: attachment', strtolower(implode(' ', $http_response_header)));
                Assert::assertStringStartsWith('PK', $data);
                return [];
            }
            if ($view && $status === 200) {
                Assert::assertStringContainsString('x-sab-view: tenant', strtolower(implode(" ", $http_response_header)));
                Assert::assertStringContainsString('tenant-app-layout', $data);
                Assert::assertStringContainsString('name="csrf-token" content="'.$csrf.'"', $data);
                return $data;
            }
            return $data === '' ? [] : json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        };
        $credentials = ['email' => 'qa-forma-libre@example.test', 'password' => 'sab-temporal-qa', 'company' => 'piloto'];
        $context = $send('contexto', 200);
        Assert::assertSame('piloto', $context['company']);
        $send('login', 419, $credentials);
        $csrf = $context['csrf'];
        $send('login', 403, ['company' => 'otra'] + $credentials);
        $send('login', 401, ['password' => 'incorrecta'] + $credentials);
        $old = $cookie;
        $login = $send('login', 200, $credentials);
        Assert::assertNotSame($old, $cookie);
        Assert::assertNotSame($csrf, $login['csrf']);
        $csrf = $login['csrf'];
        $send('productos', 401);
        Assert::assertSame(['productos', 'servicios', 'clientes', 'proveedores', 'marcas', 'categorias', 'tipos-cliente', 'hotel-pisos', 'hotel-tarifas', 'hotel-categorias', 'tramites-acciones', 'tramites-documentos', 'tramites-estados', 'tramites-requisitos', 'grados', 'secciones', 'bancos', 'plataformas', 'gastos-tipos', 'gastos-motivos', 'gastos-metodos', 'ingresos-tipos', 'ingresos-motivos', 'metodos-cobro', 'reporte-compras', 'reporte-activos', 'reporte-cotizaciones', 'reporte-notas', 'conductores', 'vehiculos', 'transportistas', 'unidades', 'monedas', 'entregas', 'pedidos', 'cotizaciones', 'notas-venta', 'facturas', 'compras', 'panel', 'caja'], $login['screens']);
        $send('clientes', 401, []);
        $send('/items', 401);
        $send('/login', 403);
        $grant = $login['grant'];
        Assert::assertStringContainsString('<tenant-items-index', $send('/items', 200));
        Assert::assertStringContainsString('<tenant-items-index', $send('/services', 200));
        Assert::assertNotEmpty($send('/items/columns', 200));
        Assert::assertSame('/dashboard', $login['start']);
        $dashboard = $send('/dashboard', 200);
        Assert::assertNotEmpty($dashboard);
        Assert::assertStringNotContainsString('<tenant-multi-users-change-client', $dashboard);
        $send('/multi-users/records', 403);
        $send('/sale-notes/columns2', 200);
        $send('/certificates-qztray/digital', 403);
        Assert::assertDoesNotMatchRegularExpression("/openBenahiaPosApp\\('[^']+'\\)/", $dashboard);
        $config = $send('/configurations/record', 200)['data'];
        Assert::assertArrayHasKey('company', $config);
        foreach (['smtp_password', 'qrchat_auth_key', 'qrchat_app_key', 'api_service_token'] as $field) {
            Assert::assertArrayNotHasKey($field, $config);
        }
        foreach (['ws_api_token', 'integrated_query_client_secret', 'fiscal_credentials'] as $field) {
            Assert::assertArrayNotHasKey($field, $config['company']);
        }
        $offline = $db->table('offline_configurations')->first();
        Assert::assertNotNull($offline);
        $mode = ['id' => $offline->id, 'is_client' => true];
        $db->table('offline_configurations')->where('id', $offline->id)->update([
            'url_server' => 'https://example.invalid/sab', 'token_server' => 'QA-OFFLINE', 'is_client' => false,
        ]);
        $send('/offline-configurations', 403, ['id' => 999999] + $mode);
        $send('/offline-configurations', 422, $mode + ['token_server' => 'QA-OTRO']);
        $send('/offline-configurations', 422, $mode + ['url_server' => 'https://example.invalid/otro']);
        foreach ([true, false] as $client) {
            $mode['is_client'] = $client;
            $send('/offline-configurations', 200, $mode);
            Assert::assertSame($mode, $send('/offline-configurations/record', 200)['data']);
            Assert::assertSame('QA-OFFLINE', $db->table('offline_configurations')->where('id', $offline->id)->value('token_server'));
        }
        $db->table('offline_configurations')->where('id', $offline->id)->update((array) $offline);
        $send('/companies/record', 403);
        $send('/companies', 403, []);
        $companyLevel = $db->table('module_levels')->where('value', 'configuration_company')->value('id');
        Assert::assertNotNull($companyLevel);
        $db->table('module_level_user')->updateOrInsert(['user_id' => $userId, 'module_level_id' => $companyLevel]);
        $companyForm = $send('/companies/record', 200)['data'];
        Assert::assertArrayNotHasKey('smtp_password', $companyForm);
        Assert::assertArrayNotHasKey('integrated_query_client_secret', $companyForm);
        $send('/companies', 403, array_replace($companyForm, ['id' => 999999]));
        $send('/companies', 403, array_replace($companyForm, ['number' => 'QA-INVALIDO']));
        $send('/companies', 422, array_replace($companyForm, ['trade_name' => '<b>QA</b>']));
        $send('/payment-configurations/access-token-mp', 403);
        foreach (['customers', 'suppliers'] as $kind) {
            $form = ['type' => $kind, 'identity_document_type_id' => '1', 'name' => 'QA4 '.$kind,
                'number' => '76453211', 'addresses' => [], 'country_id' => 'VE', 'seller_id' => $userId];
            $send('/persons', 422, $form + ['password' => 'prohibited']);
            $send('/persons', 422, array_replace($form, ['addresses' => [['id' => 999999, 'address' => 'QA']]]));
            $id = $send('/persons', 200, $form)['id'];
            $form['id'] = $id;
            $record = $send("/persons/record/$id", 200)['data'];
            Assert::assertSame($kind, $record['type']);
            Assert::assertSame(['id','name'], array_keys($record['seller']));
            $list = $send("/persons/$kind/records?column=name&value=QA4", 200)['data'];
            Assert::assertSame(['id','name'], array_keys($list[0]['seller']));
            $send("/persons/$kind/records?column=password", 422);
            $send('/persons', 403, array_replace($form, ['type' => $kind === 'customers' ? 'suppliers' : 'customers']));
            $send('/persons', 422, array_replace($form, ['id' => [$id]]));
            $form['name'] .= ' editado';
            Assert::assertTrue($send('/persons', 200, $form)['success']);
            Assert::assertSame($form['name'], $db->table('persons')->where('id', $id)->value('name'));
        }
        $send('/brands', 403, ['name' => 'Sin adaptador']);
        $send('/brands/1', 403, [], 'piloto', 'DELETE');
        $send('/ecommerce/item-sets', 403);
        $send('/ecommerce/campaigns/records', 403);
        Assert::assertArrayHasKey('banks', $send('payment-method-types/tables', 200));
        Assert::assertArrayHasKey('data', $send('payment-method-types/records', 200));
        $send('payment-method-types', 422, []);
        $date = $db->table('quotations')->value('date_of_issue');
        $period = ['from' => $date, 'to' => $date, 'page' => 1];
        $dashboardFilter = ['period' => 'between_dates', 'date_start' => $date, 'date_end' => $date];
        $dashboardQuery = http_build_query($dashboardFilter);
        foreach (['global-data', 'cash-flow', 'sales-week', 'payment-methods', 'debtors'] as $widget) {
            $payload = $send("/dashboard/$widget?$dashboardQuery", 200);
            Assert::assertIsArray($payload);
            if ($widget === 'global-data') {
                Assert::assertArrayHasKey('monthly_sales', $payload);
                Assert::assertArrayNotHasKey('document_total_global', $payload);
                Assert::assertArrayNotHasKey('sale_note_total_global', $payload);
            }
            $send("/dashboard/$widget?$dashboardQuery&establishment_id=999999", 403);
        }
        Assert::assertArrayHasKey('balance', $send('/dashboard/data', 200, $dashboardFilter)['data']);
        $send('/dashboard/data', 403, $dashboardFilter + ['establishment_id' => 999999]);
        $send('/dashboard/data', 422, ['period' => 'between_dates']);
        $orders = '/reports/order-notes-consolidated';
        $orderQuery = "seller_id=$userId&date_start=$date&date_end=$date";
        $send("$orders/records?$orderQuery&order_state_type_id=unknown", 422);
        $send("$orders/totals-by-item?$orderQuery&order_state_type_id=pending", 200);
        $send("$orders/pdf?$orderQuery&session_user_id=2", 403);
        $send("$orders/excel-totals?$orderQuery&establishment_id=999999", 403);
        $query = "period=date&date_start=$date";
        foreach (['sales', 'purchases', 'fixed-asset-purchases', 'quotations', 'sale-notes'] as $report) {
            $prefix = "/reports/$report";
            $filters = $send("$prefix/filter", 200);
            Assert::assertSame([$quote->establishment_id], array_column($filters['establishments'], 'id'));
            Assert::assertNotEmpty($send("$prefix/records?$query", 200)['data']);
            $send("$prefix/records?$query&session_user_id=2", 403);
            $send("$prefix/excel?$query&establishment_id=999999", 403);
            $send("$prefix/pdf?$query&session_user_id=2", 403);
            $send("$prefix/records?period=month&month_start=not-a-month", 422);
        }
        foreach (['sales', 'quotations', 'sale-notes'] as $report) {
            $send("/reports/$report/excel?$query", 200);
            $send("/reports/$report/pdf?$query", 200);
        }
        $send("/reports/sales/pdf-simple?$query&session_user_id=2", 403);
        foreach (['customers', 'suppliers'] as $type) {
            Assert::assertNotEmpty($send("/reports/data-table/persons/$type?input=QA4", 200)['persons']);
        }
        $send('/reports/data-table/persons/unknown?input=QA4', 403);
        $warehouseIds = $db->table('warehouses')->where('establishment_id', $quote->establishment_id)->pluck('id')->all();
        Assert::assertNotEmpty($warehouseIds);
        Assert::assertEqualsCanonicalizing($warehouseIds, array_column($send('/inventory/report/tables', 200)['warehouses'], 'id'));
        $inventory = '/inventory/report/records?warehouse_id=';
        Assert::assertArrayHasKey('data', $send($inventory.'all&filter=01', 200));
        $send($inventory.'999999&filter=01', 403);
        $send($inventory.'all&filter=99', 422);
        $movement = $db->table('inventory_kardex')->whereIn('warehouse_id', $warehouseIds)->orderBy('id')->first();
        Assert::assertNotNull($movement);
        $sentinel = $db->table('temporary_kardex_records')->insertGetId(['item_name' => 'QA compartida']);
        $kardex = '/reports/kardex/records?warehouse_id=all&item_id='.$movement->item_id;
        $rows = $send($kardex, 200)['data'];
        Assert::assertSame($movement->id, $rows[0]['id']);
        Assert::assertIsString($rows[0]['balance']);
        Assert::assertSame([], $send($kardex.'&page=10000', 200)['data']);
        $send('/reports/kardex/records?warehouse_id=all', 422);
        $send('/reports/kardex/records?warehouse_id=999999&item_id='.$movement->item_id, 403);
        $send('/reports/kardex/filter_by_warehouse/999999', 403);
        Assert::assertSame('QA compartida', $db->table('temporary_kardex_records')->where('id', $sentinel)->value('item_name'));
        foreach (['account_formats' => '/account/download?type=concar', 'account_report' => '/account/format/download?type=sale&add_state_type=false'] as $permission => $endpoint) {
            $download = $endpoint.'&month='.substr($date, 0, 7);
            $send($download, 200);
            $send($endpoint.'&month=2026-13', 422);
            $send($download.'&establishment_id=999999', 403);
            $send($download.'&session_user_id=1', 403);
            $access = ['user_id' => $userId, 'module_level_id' => $db->table('module_levels')->where('value', $permission)->value('id')];
            $db->table('module_level_user')->where($access)->delete();
            $send($download, 403);
            $db->table('module_level_user')->insert($access);
        }
        $send('/account/format/download?type=concar&month=2026-01', 422);
        $send('/account/download?type=sale&month=2026-01', 422);
        $summary = "/account/summary-report/records?date_start=$date&date_end=$date";
        Assert::assertSame(['accepted_documents', 'voided_documents', 'totals_accepted_documents', 'totals_voided_documents'],
            array_keys($send($summary, 200)));
        $invoice = $db->table('documents')->where('document_type_id', '01')->first();
        Assert::assertNotNull($invoice);
        try {
            foreach (['05' => 'accepted_documents', '11' => 'voided_documents'] as $state => $key) {
                $db->table('documents')->where('id', $invoice->id)->update(['state_type_id' => (string) $state]);
                $result = $send($summary, 200);
                Assert::assertSame($invoice->series, $result[$key][0]['series']);
                Assert::assertSame('232.00', $result[$key][0]['total']);
                Assert::assertEquals(232, $result['totals_'.$key]['general_total']);
            }
        } finally {
            $db->table('documents')->where('id', $invoice->id)->update(['state_type_id' => $invoice->state_type_id]);
        }
        $send($summary.'&establishment_id=999999', 403);
        $send('/account/summary-report/records?date_start=2026-01-02&date_end=2026-01-01', 422);
        $send('/account/summary-report/format/download?session_user_id=1', 403);
        $summaryAccess = ['user_id' => $userId, 'module_level_id' => $db->table('module_levels')->where('value', 'account_summary')->value('id')];
        $db->table('module_level_user')->where($summaryAccess)->delete();
        $send($summary, 403);
        $db->table('module_level_user')->insert($summaryAccess);
        $files = '/documentary-procedure/file/reload';
        $stats = '/documentary-procedure/stadistic';
        $day = ['date_start' => $date, 'date_end' => null];
        $rows = $send($files, 200, $day + ['invoice' => 'EXP-QA'])['data'];
        Assert::assertSame(['EXP-QA-LOCAL'], array_column($rows, 'invoice'));
        Assert::assertSame([], $send($files, 200, $day + ['invoice' => 'OTRA'])['data']);
        $send($files, 403, ['establishment_id' => 999999]);
        $send($files, 422, ['date_start' => 'invalid']);
        $statsQuery = ['period' => 'month', 'month_start' => substr($date, 0, 7)];
        $totals = $send($stats, 200, $statsQuery);
        Assert::assertSame(1, $totals['total']);
        Assert::assertSame([], $totals['items']);
        $send($stats, 403, $statsQuery + ['session_user_id' => 1]);
        $send($stats, 422, ['period' => 'month']);
        $createFile = '/documentary-procedure/files_simplify/store';
        $step = ['guide' => 'GUIA-QA', 'doc_office_id' => $db->table('documentary_offices')->min('id'),
            'user_id' => $userId, 'documentary_guides_number_status_id' => 1, 'total_day' => 1,
            'date_take' => $date.' 09:00:00', 'by_day' => true];
        $newFile = ['invoice' => 'EXP-NUEVO', 'person_id' => $quote->customer_id, 'date_register' => $date,
            'time_register' => '09:00:00', 'documentary_process_id' => $db->table('documentary_processes')->value('id'),
            'guides' => [$step]];
        $send($createFile, 403, ['establishment_id' => 999999] + $newFile);
        $send($createFile, 422, ['guides' => [['id' => 1] + $step]] + $newFile);
        $send($createFile, 403, ['guides' => [$step, ['guide' => 'OTRA', 'user_id' => 999999] + $step]] + $newFile);
        Assert::assertFalse($db->table('documentary_files')->where('invoice', 'EXP-NUEVO')->exists());
        Assert::assertFalse($db->table('documentary_guides_number')->where('guide', 'GUIA-QA')->exists());
        $savedFile = $send($createFile, 200, $newFile)['data']['id'];
        Assert::assertSame($quote->establishment_id, $db->table('documentary_files')->where('id', $savedFile)->value('establishment_id'));
        Assert::assertSame($savedFile, $db->table('documentary_guides_number')->where('guide', 'GUIA-QA')->value('doc_file_id'));
        Assert::assertSame(['EXP-NUEVO'], array_column($send($files, 200, $day + ['guide' => 'GUIA-QA'])['data'], 'invoice'));
        $filesLevel = ['module_level_id' => $db->table('module_levels')->where('value', 'documentary_files')->value('id'), 'user_id' => $userId];
        $db->table('module_level_user')->where($filesLevel)->delete();
        $send($files, 403, $day);
        $send($createFile, 403, $newFile);
        $db->table('module_level_user')->insert($filesLevel);
        $purchaseItems = "/reports/general-items/records?$query&type=purchase";
        Assert::assertArrayHasKey('data', $send($purchaseItems, 200));
        $send($purchaseItems.'&session_user_id=1', 403);
        $send($purchaseItems.'&establishment_id=999999', 403);
        $send('/reports/general-items/records?type=purchase', 422);
        $send('/reports/purchases/general_items/records', 403);
        $extraPath = '/reports/extra-general-items/items/records';
        $extraQuery = ['period' => 'date', 'date_start' => $date, 'item_id' => 1];
        Assert::assertArrayHasKey('data', $send("/reports/guides/records?$query", 200));
        Assert::assertArrayHasKey('data', $send($extraPath, 200, $extraQuery));
        $send("/reports/guides/records?$query&establishment_id=999999", 403);
        $send("/reports/guides/records?$query&session_user_id=1", 403);
        $send($extraPath, 403, $extraQuery + ['establishment_id' => 999999]);
        $send($extraPath, 403, $extraQuery + ['session_user_id' => 1]);
        $send($extraPath, 422, ['item_id' => []] + $extraQuery);
        $reportsAccess = ['module_id' => $db->table('modules')->where('value', 'reports')->value('id'), 'user_id' => $userId];
        $db->table('module_user')->where($reportsAccess)->delete();
        $send($purchaseItems, 403);
        $send('/reports/download-tray/records', 403);
        $send("/reports/guides/records?$query", 403);
        $send($extraPath, 403, $extraQuery);
        $send("/reports/quotations/excel?$query", 403);
        $send("/reports/purchases/records?$query", 403);
        $db->table('module_user')->insert($reportsAccess);

        foreach (['reporte-compras', 'reporte-activos', 'reporte-notas', 'reporte-cotizaciones'] as $report) {
            $send($report, 422, ['page' => -1]);
            $result = $send($report, 200, $period);
            Assert::assertNotEmpty($result['rows'], $report);
            if ($report !== 'reporte-cotizaciones') {
                Assert::assertSame('12.34', $result['rows'][0]['total'], $report);
            }
        }
        Assert::assertNotEmpty($result['rows']);
        Assert::assertIsString($result['rows'][0]['total']);
        Assert::assertSame($result, $send('reporte-cotizaciones', 200,
            $period + ['session_user_id' => -1, 'establishment_id' => -1]));
        $cash = ['id' => 'Ñ+', 'description' => 'QA Efectivo', 'collection_kind' => 'cash',
            'currency_type_id' => 'VES', 'hka_code' => '99', 'number_days' => 0];
        Assert::assertTrue($send('payment-method-types', 200, $cash)['success']);
        $send('payment-method-types', 422, $cash);
        $cash['description'] = 'QA cambio';
        Assert::assertTrue($send('payment-method-types/c3912b', 200, $cash, 'piloto', 'PUT')['success']);
        Assert::assertSame('QA cambio', $send('payment-method-types/record/c3912b', 200)['description']);
        $send('payment-method-types/active', 200, ['id' => 'Ñ+', 'is_active' => false]);
        Assert::assertFalse((bool) $send('payment-method-types/record/c3912b', 200)['is_active']);
        Assert::assertTrue($send('payment-method-types/c3912b', 200, [], 'piloto', 'DELETE')['success']);
        $send('payment-method-types/record/c3912b', 404);
        foreach (['clientes' => 'customers', 'proveedores' => 'suppliers'] as $path => $type) {
            $people = $send($path, 200, [])['rows'];
            foreach ($people as $person) {
                Assert::assertSame(['id', 'name', 'number', 'enabled'], array_keys($person));
                Assert::assertSame($type, $db->table('persons')->where('id', $person['id'])->value('type'));
            }
            Assert::assertSame([], $send($path, 200, ['q' => 'NO-SUCH-PERSON-123'])['rows']);
        }
        $documents = ['entregas' => 'dispatches', 'pedidos' => 'order_notes', 'cotizaciones' => 'quotations', 'notas-venta' => 'sale_notes'];
        foreach ($documents as $path => $table) {
            $records = $send($path, 200, $period)['rows'];
            Assert::assertCount(1, $records, $path);
            Assert::assertMatchesRegularExpression('/-\d{8}$/', $records[0]['number']);
            Assert::assertArrayNotHasKey('customer', $records[0]);
            $lines = $send($path, 200, $period + ['detail' => $records[0]['id']])['rows'];
            if ($path === 'cotizaciones') Assert::assertSame('0.333333333333', $lines[0]['quantity']);
            $send($path, 404, $period + ['detail' => 9999999]);
            Assert::assertSame([], $send($path, 200, $period + ['number' => '99999999'])['rows']);
        }
        $panel = $send('panel', 200, $period)['options'];
        Assert::assertSame('12.34', $panel['notes']);
        Assert::assertSame('244.34', $panel['sales']);
        Assert::assertSame('12.34', $panel['purchases']);
        Assert::assertSame('244.34', $panel['annual']);
        Assert::assertSame($panel, $send('panel', 200, $period + ['establishment_id' => -1])['options']);
        $send('mi-inicio', 403, []);
        $cashRows = $send('caja', 200, ['page' => 1])['rows'];
        Assert::assertNotEmpty($cashRows);
        Assert::assertIsString($cashRows[0]['ves']);
        Assert::assertIsString($cashRows[0]['usd']);
        $invoices = $send('facturas', 200, $period)['rows'];
        Assert::assertNotEmpty($invoices);
        foreach ($invoices as $invoice) {
            $detail = $send('/documents/record/'.$invoice['id'], 200);
            Assert::assertSame((string) $invoice['id'], (string) ($detail['data'] ?? $detail)['id']);
            $send('/documents/record/999999', 403);
            Assert::assertSame('Factura', $invoice['type']);
            Assert::assertSame('232.00', $invoice['total']);
            Assert::assertNotEmpty($send('facturas', 200, $period + ['detail' => $invoice['id']])['rows']);
        }
        $purchase = $send('compras', 200, $period)['rows'][0];
        Assert::assertSame('12.34', $purchase['total']);
        Assert::assertNotEmpty($purchase['name']);
        $units = collect($send('unidades', 200, [])['rows'])->keyBy('id');
        foreach (['UND', 'SERV'] as $id) {
            Assert::assertTrue($units[$id]['reserved']);
            Assert::assertFalse($send('unidades/guardar', 200, ['id' => $id, 'active' => false])['success']);
            Assert::assertTrue((bool) $db->table('cat_unit_types')->where('id', $id)->value('active'));
        }
        $send('unidades/guardar', 422, ['id' => 'KG', 'active' => false, 'description' => 'Cambio']);
        $send('unidades/guardar', 422, ['id' => 'NIU', 'active' => true]);
        foreach ([false, true] as $active) {
            Assert::assertTrue($send('unidades/guardar', 200, ['id' => 'KG', 'active' => $active])['success']);
            Assert::assertSame($active, (bool) $db->table('cat_unit_types')->where('id', 'KG')->value('active'));
        }
        $attributes = '/tribute_concept_types';
        $attribute = ['id' => 'QA76', 'description' => 'Prueba de atributo', 'active' => true];
        $send($attributes, 404, $attribute);
        Assert::assertTrue($send($attributes, 200, $attribute + ['creating' => true])['success']);
        Assert::assertFalse($send($attributes, 200, ['description' => 'Duplicado', 'creating' => true] + $attribute)['success']);
        Assert::assertSame('Prueba de atributo', $send($attributes.'/record/QA76', 200)['data']['description']);
        Assert::assertTrue($send($attributes, 200, ['active' => false] + $attribute)['success']);
        Assert::assertFalse($send($attributes.'/record/QA76', 200)['data']['active']);
        Assert::assertFalse($send($attributes.'/5010', 200, [], 'piloto', 'DELETE')['success']);
        Assert::assertTrue($send($attributes.'/QA76', 200, [], 'piloto', 'DELETE')['success']);
        $ivaPath = '/item-affectations-igv/active/10/0';
        $send($ivaPath, 403);
        Assert::assertFalse($send($ivaPath, 200, [])['success']);
        Assert::assertTrue((bool) $db->table('cat_affectation_igv_types')->where('id', '10')->value('active'));
        $operation = '/operation-types/active/0101/';
        $reason = '/transfer-reason-types';
        $stock = (bool) $db->table('cat_transfer_reason_types')->where('id', '21')->value('discount_stock');
        $send($operation.'0', 403);
        $send('/operation-types/active/0200/1', 403, []);
        $send('/operation-types/active/0201/0', 403, []);
        $send($reason, 422, ['id' => '21', 'discount_stock' => true, 'description' => 'Cambio']);
        $send($reason, 409, ['id' => '99', 'discount_stock' => true]);
        foreach ([false, true] as $enabled) {
            Assert::assertTrue($send($operation.(int) $enabled, 200, [])['success']);
            Assert::assertSame($enabled, (bool) $db->table('cat_operation_types')->where('id', '0101')->value('active'));
            $discount = $enabled ? $stock : !$stock;
            Assert::assertTrue($send($reason, 200, ['id' => '21', 'discount_stock' => $discount])['success']);
            Assert::assertSame($discount, (bool) $db->table('cat_transfer_reason_types')->where('id', '21')->value('discount_stock'));
        }
        $currency = collect($send('monedas', 200, [])['rows'])->firstWhere('id', 'VES');
        $send('monedas/guardar', 422, ['id' => 'INVALID'] + $currency);
        $send('monedas/guardar', 200, ['description' => 'QA moneda'] + $currency);
        Assert::assertSame('QA moneda', $db->table('cat_currency_types')->where('id', 'VES')->value('description'));
        $send('monedas/guardar', 200, $currency);
        $bankPath = '/bank_accounts';
        $bankTables = $send($bankPath.'/tables', 200);
        Assert::assertSame([$quote->establishment_id], array_column($bankTables['establishments'], 'id'));
        $bankForm = ['bank_id' => $bankTables['banks'][0]['id'], 'number' => '00000000000000000001',
            'description' => 'Ensayo banco', 'currency_type_id' => 'VES', 'initial_balance' => '0',
            'show_in_documents' => false, 'select_establishment_bank_account' => false];
        $branchFlag = $db->table('configurations')->value('select_establishment_bank_account');
        $db->table('configurations')->update(['select_establishment_bank_account' => true]);
        $send($bankPath, 422, $bankForm);
        $send($bankPath, 403, $bankForm + ['establishment_id' => 999999]);
        $bankForm['establishment_id'] = $quote->establishment_id;
        $send($bankPath, 422, $bankForm + ['status' => 0]);
        $send($bankPath, 422, ['initial_balance' => '0.0000000000001'] + $bankForm);
        Assert::assertTrue($send($bankPath, 200, $bankForm)['success']);
        $bankForm['id'] = $db->table('bank_accounts')->where('description', 'Ensayo banco')->value('id');
        $bankId = $bankForm['id'];
        Assert::assertNotNull($bankId);
        $bankRecord = $bankPath.'/record/'.$bankId;
        Assert::assertSame($bankForm['number'], $send($bankRecord, 200)['data']['number']);
        $send($bankPath, 422, ['initial_balance' => '0.01'] + $bankForm);
        $send($bankPath, 422, ['currency_type_id' => 'USD'] + $bankForm);
        $bankForm['description'] = 'Ensayo editado';
        Assert::assertTrue($send($bankPath, 200, $bankForm)['success']);
        Assert::assertSame('Ensayo editado', $send($bankRecord, 200)['data']['description']);
        $account = $db->table('bank_accounts')->where('id', $bankId);
        $account->update(['establishment_id' => null]);
        $send($bankRecord, 404);
        $send($bankPath, 404, $bankForm);
        $send($bankPath.'/'.$bankId, 404, [], 'piloto', 'DELETE');
        Assert::assertNotContains($bankId, array_column($send($bankPath.'/records', 200)['data'], 'id'));
        $account->update(['establishment_id' => $quote->establishment_id, 'initial_balance' => '0.000000000001']);
        Assert::assertFalse($send($bankPath.'/'.$bankId, 200, [], 'piloto', 'DELETE')['success']);
        $account->update(['calculation_snapshot' => null]);
        Assert::assertFalse($send($bankPath.'/'.$bankId, 200, [], 'piloto', 'DELETE')['success']);
        $account->update(['initial_balance' => '0']);
        Assert::assertTrue($send($bankPath.'/'.$bankId, 200, [], 'piloto', 'DELETE')['success']);
        $db->table('configurations')->update(['select_establishment_bank_account' => $branchFlag]);
        $delivery = [
            'transportistas' => ['name' => 'QA carga', 'number' => 'J-000000009', 'address' => 'Laboratorio'],
            'conductores' => ['name' => 'QA conductor', 'number' => '9001002', 'license' => 'QA', 'telephone' => '000',
                'identity_document_type_id' => $db->table('cat_identity_document_types')->where('active', true)->value('id')],
            'vehiculos' => ['plate_number' => 'QA-car', 'brand' => 'QA', 'model' => 'LAB'],
        ];
        foreach ($delivery as $path => $fields) {
            $fields += ['is_active' => true, 'is_default' => false];
            $send($path.'/guardar', 422, []);
            $send($path.'/guardar', 200, $fields);
            $send($path.'/guardar', 422, $fields);
            $list = $send($path, 200, ['q' => 'QA']);
            Assert::assertArrayNotHasKey('api_service_token', $list['options']);
            if ($path === 'vehiculos') {
                Assert::assertSame('QACAR', $send($path, 200, ['q' => 'qa-car'])['rows'][0]['plate_number']);
                $send($path.'/guardar', 422, ['plate_number' => '---'] + $fields);
            }
            $send($path.'/'.$list['rows'][0]['id'], 200, [], 'piloto', 'DELETE');
        }
        $brand = ['name' => 'QA Marca temporal'];
        $send('marcas/guardar', 422, ['name' => '']);
        $send('marcas/guardar', 404, $brand + ['id' => 99999999]);
        Assert::assertTrue($send('marcas/guardar', 200, $brand)['success']);
        Assert::assertFalse($send('marcas/guardar', 200, $brand)['success']);
        $matches = $send('marcas', 200, ['q' => $brand['name']])['rows'];
        Assert::assertCount(1, $matches);
        $id = $matches[0]['id'];
        Assert::assertTrue($send('marcas/guardar', 200, ['id' => $id, 'name' => 'QA Editada'])['success']);
        Assert::assertSame('QA Editada', $db->table('brands')->where('id', $id)->value('name'));
        Assert::assertTrue($send('marcas/'.$id, 200, [], 'piloto', 'DELETE')['success']);
        Assert::assertFalse($db->table('brands')->where('id', $id)->exists());
        $branch = $db->table('users')->where('id', $userId)->value('establishment_id');
        $stockRow = $db->table('item_warehouse')->whereIn('warehouse_id', $warehouseIds)->first();
        Assert::assertNotNull($stockRow);
        $warehouse = $stockRow->warehouse_id;
        $transferParams = ['params' => ['warehouse_id' => $warehouse, 'search_by_barcode' => 0, 'input' => 'MOCK']];
        $searchPaths = [
            'inventory_transfers' => '/transfers/items/'.$warehouse,
            'inventory_devolutions' => '/devolutions/search-items?input=MOCK',
            'sale-opportunity' => '/sale-opportunities/search/customers?input=MOCK-CLIENTE',
        ];
        foreach ($searchPaths as $permission => $searchPath) {
            $send($searchPath, 403);
            $levelId = $db->table('module_levels')->where('value', $permission)->value('id');
            Assert::assertNotNull($levelId);
            $searchGrant = ['user_id' => $userId, 'module_level_id' => $levelId];
            $db->table('module_level_user')->insert($searchGrant);
            Assert::assertNotEmpty($send($searchPath, 200)[$permission === 'sale-opportunity' ? 'customers' : 'items']);
            if ($permission === 'inventory_transfers') {
                Assert::assertNotEmpty($send('/transfers/search-items', 200, $transferParams)['items']);
                $stockValue = $send('/transfers/stock/'.$stockRow->item_id.'/'.$warehouse, 200)['stock'];
                Assert::assertTrue(\Brick\Math\BigDecimal::of($stockRow->stock)->isEqualTo((string) $stockValue));
                $send('/transfers/items/999999', 403);
                $send('/transfers/stock/999999/'.$warehouse, 403);
                $transferParams['params']['warehouse_id'] = 999999;
                $send('/transfers/search-items', 403, $transferParams);
                $send('/transfers/search-items', 422, ['params' => []]);
            }
            $db->table('module_level_user')->where($searchGrant)->delete();
            $send($searchPath, 403);
        }
        // An operator with only contingency access needs read-only catalogs, never invoice issuance.
        $contingency = $db->table('module_levels')->where('value', 'document_contingengy')->first();
        Assert::assertNotNull($contingency);
        $priorLevels = $db->table('module_level_user')->where('user_id', $userId)->get()->map(fn ($row) => (array) $row)->all();
        $priorModules = $db->table('module_user')->where('user_id', $userId)->get()->map(fn ($row) => (array) $row)->all();
        $db->table('module_level_user')->where('user_id', $userId)->delete();
        $db->table('module_user')->where('user_id', $userId)->delete();
        $db->table('module_user')->insert(['user_id' => $userId, 'module_id' => $contingency->module_id]);
        $db->table('module_level_user')->insert(['user_id' => $userId, 'module_level_id' => $contingency->id]);
        $send('/contingencies/create', 200);
        $send('/documents/create', 403);
        $send('/documents', 403, []);
        $send('/documents/tables', 200);
        $send('/persons/tables', 200);
        Assert::assertNotEmpty($send('/documents/search/customers?input=MOCK-CLIENTE&document_type_id=01', 200)['customers']);
        $send('/consigneds/search_by_customer/'.$db->table('documents')->value('customer_id'), 200);
        $db->table('module_level_user')->where('user_id', $userId)->delete();
        $db->table('module_user')->where('user_id', $userId)->delete();
        $db->table('module_user')->insert($priorModules);
        $db->table('module_level_user')->insert($priorLevels);
        $advanceLevel = $db->table('module_levels')->where('value', 'configuration_advance')->value('id');
        Assert::assertNotNull($advanceLevel);
        $advanceGrant = ['user_id' => $userId, 'module_level_id' => $advanceLevel];
        $hadAdvance = $db->table('module_level_user')->where($advanceGrant)->exists();
        $db->table('module_level_user')->where($advanceGrant)->delete();
        $send('/configurations/webhooks/records', 403, []);
        $send('/company_accounts/record', 403);
        $send('/company_accounts', 403, []);
        $send('/inventories/configuration', 403, []);
        $db->table('module_level_user')->insert($advanceGrant);
        $send('/configurations/webhooks/records', 200, []);
        $send('/configurations/webhooks/store', 403, []);
        $send('/configurations/webhooks/destroy/1', 403, [], 'piloto', 'DELETE');
        $codes = $send('/company_accounts/record', 200)['data'];
        $changedCodes = array_replace($codes, ['total_pen' => '008765', 'unaffected' => 123]);
        $send('/company_accounts', 403, ['id' => 999999] + $codes);
        $send('/company_accounts', 403, ['tenant_id' => 1] + $codes);
        $send('/company_accounts', 422, ['exonerated' => 2147483648] + $codes);
        $send('/company_accounts', 422, ['total_pen' => []] + $codes);
        Assert::assertSame($codes, $send('/company_accounts/record', 200)['data']);
        foreach ([$changedCodes, $codes] as $accountCodes) {
            Assert::assertTrue($send('/company_accounts', 200, $accountCodes)['success']);
            Assert::assertSame($accountCodes, $send('/company_accounts/record', 200)['data']);
        }
        $inventorySettings = '/inventories/configuration';
        $originalSettings = $send($inventorySettings.'/record', 200)['data'];
        $send($inventorySettings, 403, ['id' => 999999] + $originalSettings);
        $send($inventorySettings, 403, ['user_id' => $userId] + $originalSettings);
        $send($inventorySettings, 422, ['stock_control' => false, 'validate_stock_add_item' => true] + $originalSettings);
        $send($inventorySettings, 422, ['inventory_review' => 'yes'] + $originalSettings);
        Assert::assertSame($originalSettings, $send($inventorySettings.'/record', 200)['data']);
        $editedSettings = array_replace($originalSettings, ['inventory_review' => !$originalSettings['inventory_review']]);
        foreach ([$editedSettings, $originalSettings] as $settings) {
            Assert::assertTrue($send($inventorySettings, 200, $settings)['success']);
            Assert::assertSame($settings, $send($inventorySettings.'/record', 200)['data']);
        }
        if (!$hadAdvance) {
            $db->table('module_level_user')->where($advanceGrant)->delete();
        }
        $claimsModule = $db->table('modules')->where('value', 'claims_book')->value('id');
        Assert::assertNotNull($claimsModule);
        $claimsGrant = ['module_id' => $claimsModule, 'user_id' => $userId];
        $send('/claimChannels/records', 403);
        $send('/statusClaim/store', 403, ['description' => 'QA']);
        $db->table('module_user')->insert($claimsGrant);
        $people = $send('/users/records', 200)['data'];
        Assert::assertNotEmpty($people);
        Assert::assertEqualsCanonicalizing(['id', 'name', 'active'], array_keys(reset($people)));
        $offices = $send('/establishments/records', 200)['data'];
        Assert::assertNotEmpty($offices);
        Assert::assertEmpty(array_diff(array_keys(reset($offices)), ['id', 'code', 'description', 'address', 'telephone', 'email']));
        $channel = $send('/claimChannels/store', 200, ['name' => 'Canal QA'])['data'];
        $channelId = $channel['id'];
        Assert::assertTrue($send('/claimChannels/update/'.$channelId, 200, ['name' => 'Canal local'], 'piloto', 'PUT')['success']);
        Assert::assertContains('Canal local', array_column($send('/claimChannels/records', 200), 'name'));
        Assert::assertTrue($send('/claimChannels/destroy/'.$channelId, 200, [], 'piloto', 'DELETE')['success']);
        $initialStates = $send('/statusClaim/records', 200);
        $send('/statusClaim/store', 422, ['description' => 'Inválido', 'is_initial' => true, 'is_final' => true]);
        Assert::assertSame($initialStates, $send('/statusClaim/records', 200));
        $newState = $send('/statusClaim/store', 200, ['description' => 'En revisión QA', 'action_send_email' => false])['data'];
        $stateId = $newState['id'];
        $send('/statusClaim/update/'.$stateId, 403, ['description' => 'QA', 'assigned_user_id' => 999999], 'piloto', 'PUT');
        $send('/statusClaim/reorder', 422, ['order' => [['id' => $stateId, 'sort_order' => 0], ['id' => $stateId, 'sort_order' => 1]]]);
        $claimId = $db->table('claims')->insertGetId(['code' => 'QA-001', 'public_code' => 'QA001',
            'identity_document_type' => '1', 'identity_document_number' => '12345678', 'name' => 'Cliente QA',
            'email' => 'qa@example.test', 'asset_type' => 'producto', 'asset_description' => 'Producto QA',
            'asset_date' => now()->toDateString(), 'claim_type' => 'reclamo', 'detail' => 'Prueba local',
            'channel' => $db->table('establishments')->where('id', $branch)->value('description'),
            'expected_result' => 'Verificar', 'status_claim_id' => $stateId, 'created_at' => now()]);
        $claimPath = '/claims/'.$claimId;
        $detail = $send($claimPath, 200);
        Assert::assertSame('QA-001', $detail['code']);
        Assert::assertArrayNotHasKey('id', $detail['channel_establishment']);
        $send($claimPath.'/assign', 403, ['assigned_user_id' => 999999], 'piloto', 'PUT');
        $send($claimPath.'/assign', 200, ['assigned_user_id' => $userId], 'piloto', 'PUT');
        Assert::assertSame($userId, $send($claimPath, 200)['assigned_user_id']);
        Assert::assertTrue($send($claimPath.'/update', 200, ['resolution' => 'Atención local', 'status_claim_id' => $stateId])['success']);
        Assert::assertSame('Atención local', $send($claimPath, 200)['resolution']);
        Assert::assertFalse($send('/statusClaim/destroy/'.$stateId, 200, [], 'piloto', 'DELETE')['success']);
        $db->table('claims')->where('id', $claimId)->delete();
        Assert::assertTrue($send('/statusClaim/destroy/'.$stateId, 200, [], 'piloto', 'DELETE')['success']);
        $widget = '/claims/widget-settings';
        $priorWidget = $send($widget, 200);
        $send($widget, 422, ['widget_custom_url' => 'javascript:void(0)'], 'piloto', 'PUT');
        $send($widget, 200, ['show_company' => !$priorWidget['show_company']], 'piloto', 'PUT');
        Assert::assertSame(!$priorWidget['show_company'], $send($widget, 200)['show_company']);
        $send($widget, 200, ['show_company' => $priorWidget['show_company']], 'piloto', 'PUT');
        $db->table('module_user')->where($claimsGrant)->delete();
        $send($widget, 403);
        $reminderLevel = $db->table('module_levels')->where('value', 'suscription_app_payment_reminders')->first();
        Assert::assertNotNull($reminderLevel);
        $reminderModule = ['user_id' => $userId, 'module_id' => $reminderLevel->module_id];
        $reminderPermission = ['user_id' => $userId, 'module_level_id' => $reminderLevel->id];
        $hadModule = $db->table('module_user')->where($reminderModule)->exists();
        $hadLevel = $db->table('module_level_user')->where($reminderPermission)->exists();
        $db->table('module_user')->updateOrInsert($reminderModule);
        $db->table('module_level_user')->updateOrInsert($reminderPermission);
        $reminderPath = '/full-suscription/payment-reminders/save-configuration';
        $daysKey = 'before_day_creation_suscription_order';
        $daysBefore = $db->table('configurations')->value($daysKey);
        Assert::assertTrue($send($reminderPath, 200, [$daysKey => 3])['success']);
        $send($reminderPath, 422, [$daysKey => -1]);
        $send($reminderPath, 422, [$daysKey => 2147483648]);
        $send($reminderPath, 403, [$daysKey => 7, 'id' => 1]);
        Assert::assertSame(3, (int) $db->table('configurations')->value($daysKey));
        $send($reminderPath, 200, [$daysKey => $daysBefore]);
        $db->table('module_level_user')->where($reminderPermission)->delete();
        $send($reminderPath, 403, [$daysKey => 7]);
        Assert::assertSame($daysBefore, $db->table('configurations')->value($daysKey));
        if ($hadLevel) $db->table('module_level_user')->insert($reminderPermission);
        if (!$hadModule) $db->table('module_user')->where($reminderModule)->delete();
        $production = ['user_id' => $userId, 'module_id' =>
            $db->table('modules')->where('value', 'production_app')->value('id')];
        Assert::assertNotNull($production['module_id']);
        $assignedProduction = $db->table('module_user')->where($production)->exists();
        $db->table('module_user')->updateOrInsert($production);
        $typeForm = ['name' => 'Tipo QA', 'description' => 'Ensayo', 'active' => true];
        $typeId = $send('/machine-type-production/create', 200, $typeForm)['data']['id'];
        $send('/machine-type-production/create', 422, ['id' => $typeId] + $typeForm);
        $machine = ['machine_type_id' => $typeId, 'name' => 'Equipo QA', 'brand' => 'QA',
            'model' => '100', 'closing_force' => '100'];
        $machineId = $send('/machine-production', 200, $machine)['data']['id'];
        $send('/machine-production', 422, ['id' => $machineId] + $machine);
        $send('/machine-production', 422, ['machine_type_id' => 999999] + $machine);
        $send('/machine-production', 403, ['user_id' => 999999] + $machine);
        $send('/production/search_items', 422, ['search' => ['MOCK']]);
        $send('/packaging/search_items', 403, ['input' => 'MOCK', 'warehouse_id' => 999999]);
        $db->table('module_user')->where($production)->delete();
        $send('/machine-production', 403, $machine);
        $send('/production/search_items', 403, ['search' => 'MOCK']);
        if ($assignedProduction) {
            $db->table('module_user')->insert($production);
        }
        $visualUrl = '/configurations/visual_settings';
        $visualAssignment = ['user_id' => $userId, 'module_level_id' =>
            $db->table('module_levels')->where('value', 'configuration_visual')->value('id')];
        Assert::assertNotNull($visualAssignment['module_level_id']);
        $db->table('module_level_user')->updateOrInsert($visualAssignment);
        $loginSettings = '/login-page/update';
        $originalLogin = $db->table('configurations')->value('login');
        $loginOptions = ['position_form' => 'left', 'position_logo' => 'top-right', 'facebook' => 'https://example.test/qa'];
        $send($loginSettings, 403, ['image' => 'other'] + $loginOptions);
        $send($loginSettings, 422, ['facebook' => 'javascript:void(0)'] + $loginOptions);
        $send($loginSettings, 422, ['position_form' => 'other'] + $loginOptions);
        $send('/login-page/upload-bg-image', 422, ['image' => 'text']);
        Assert::assertSame($originalLogin, $db->table('configurations')->value('login'));
        Assert::assertTrue($send($loginSettings, 200, $loginOptions)['success']);
        $updatedLogin = json_decode($db->table('configurations')->value('login'), true, 512, JSON_THROW_ON_ERROR);
        Assert::assertEquals(array_replace(json_decode($originalLogin, true), $loginOptions), $updatedLogin);
        $db->table('configurations')->update(['login' => $originalLogin]);
        $beforeFormats = $db->table('format_templates')->orderBy('id')->get()->toJson();
        foreach (['/configurations/getFormats', '/configurations/templates/ticket/records'] as $endpoint) {
            $formats = $send($endpoint, 200)['formats'];
            Assert::assertContains('default', array_column($formats, 'name'));
            foreach ($formats as $format) {
                Assert::assertMatchesRegularExpression('~^templates/pdf/[a-zA-Z0-9_-]+/image[.]png~', $format['urls']['invoice']);
            }
        }
        $printable = array_column($send('/configurations/preprinted/getFormats', 200), 'formats');
        Assert::assertContains('static', $printable);
        Assert::assertNotContains('custom', $printable);
        Assert::assertSame($beforeFormats, $db->table('format_templates')->orderBy('id')->get()->toJson());
        $send('/configurations/custom-fields/store', 403, ['id' => 1, 'name' => 'QA', 'type' => 'text']);
        $send('/product-variables', 403, ['id' => 1]);
        $send('/product-variables', 422, ['values' => [['id' => 1, 'value' => 'QA']]]);
        $settings = $db->table('configurations')->where('id', 1);
        $initialCompact = (bool) $settings->value('compact_sidebar');
        foreach ([!$initialCompact, $initialCompact] as $compact) {
            Assert::assertTrue($send($visualUrl, 200, ['preference' => ['compact_sidebar' => $compact]])['success']);
            Assert::assertSame($compact, (bool) $settings->value('compact_sidebar'));
        }
        $send($visualUrl, 422, ['preference' => ['id' => 1]]);
        $send($visualUrl, 422, ['preference' => ['colums_grid_item' => 6]]);
        $send($visualUrl, 422, ['preference' => ['skin_id' => 999999]]);
        $send($visualUrl, 422, ['bg' => 'dark', 'sidebar_theme' => '<bad>']);
        $send('/configurations', 403, ['compact_sidebar' => true]);
        $catalog = $send('/pos/items?group_variations=1&page=1', 200)['data'];
        Assert::assertContains('MOCK-ITEM-VES-001', array_column($catalog, 'internal_id'));
        Assert::assertSame([], $send('/pos/search_items_cat?input_item=QA-inexistente', 200)['data']);
        Assert::assertEqualsCanonicalizing(['printer_name_documents', 'show_convert_cpe_pos'],
            array_keys($send('/pos/status_configuration', 200)));
        $send('/documents', 403, ['document_type_id' => '01', 'establishment_id' => 999999, 'number' => '#']);
        $send('/cash/cash_document', 403, ['document_id' => 1, 'require_existing_cash_link' => false]);
        $send('/pos/items?establishment_id=999999', 403);
        $send('/pos/search_items_cat?input_item[]=QA', 422);
        $customer = $db->table('documents')->value('customer_id');
        Assert::assertTrue($send('/consigneds/search_by_customer/'.$customer, 200)['success']);
        $send('/consigneds/search_by_customer/999999', 403);
        $recipient = $db->table('consigneds')->insertGetId(['name' => 'Consignado de ensayo', 'number' => '76543210',
            'identity_document_type_id' => $db->table('persons')->where('id', $customer)->value('identity_document_type_id')]);
        $link = $db->table('person_addresses')->insertGetId(['person_id' => $customer, 'country_id' => 'VE',
            'address' => 'Dirección de ensayo', 'has_consigned' => true, 'consigned_id' => $recipient]);
        $address = "/consigneds/addresses?person_id=$customer&consigned_id=$recipient";
        Assert::assertSame(['Dirección de ensayo'], array_column($send($address, 200)['consigned_addresses'], 'address'));
        $send("/consigneds/addresses?person_id=999999&consigned_id=$recipient", 403);
        $send("/consigneds/addresses?person_id=$customer&consigned_id[]=1", 403);
        $db->table('person_addresses')->where('id', $link)->delete();
        $send($address, 403);
        $db->table('consigneds')->where('id', $recipient)->delete();
        Assert::assertNotEmpty($send('/documents/search/customers?input=MOCK-CLIENTE&document_type_id=01', 200)['customers']);
        $send('/documents/search/customers?input[]=QA&document_type_id=01', 422);
        $history = '?form='.rawurlencode(json_encode(['item_id' => 1, 'all_user' => true]));
        foreach (['sales', 'purchases'] as $kind) {
            Assert::assertIsArray($send('/pos/history-'.$kind.'/records'.$history, 200)['data']);
            $send('/pos/history-'.$kind.'/records?form=null', 422);
        }
        $send('/pos/history-sales/records'.$history.'&establishment_id=99', 422);
        $record = $send('/quotations/record/'.$quote->id, 200)['data']['quotation'];
        Assert::assertSame($quote->id, $record['id']);
        Assert::assertSame([], array_intersect(['user', 'person', 'seller'], array_keys($record)));
        $send('/quotations/record/99999999', 404);
        $send('/quotations', 403, ['establishment_id' => $branch + 1]);
        $send('/quotations', 422, ['establishment_id' => $branch, 'items' => []]);
        foreach (['categorias', 'tipos-cliente', 'hotel-pisos', 'hotel-tarifas', 'hotel-categorias', 'tramites-acciones', 'tramites-documentos', 'tramites-estados', 'tramites-requisitos', 'grados', 'secciones', 'bancos', 'plataformas', 'gastos-tipos', 'gastos-motivos', 'gastos-metodos', 'ingresos-tipos', 'ingresos-motivos'] as $catalog) {
            $key = in_array($catalog, ['categorias', 'plataformas', 'tramites-acciones', 'tramites-documentos', 'tramites-estados', 'tramites-requisitos', 'grados', 'secciones'], true) ? 'name' : 'description';
            $payload = [$key => 'Prueba catalogo', 'active' => true, 'establishment_id' => $branch,
                'enabled_description_person_type' => false, 'price_label_id' => null, 'file' => true, 'color' => '#2487ab'];
            Assert::assertTrue($send($catalog.'/guardar', 200, $payload)['success']);
            $records = $send($catalog, 200, ['q' => 'Prueba catalogo'])['rows'];
            Assert::assertCount(1, $records);
            $payload['id'] = $records[0]['id'];
            $payload[$key] = 'Editada QA';
            Assert::assertTrue($send($catalog.'/guardar', 200, $payload)['success']);
            Assert::assertSame('Editada QA', $send($catalog, 200, ['q' => 'Editada QA'])['rows'][0][$key]);
            Assert::assertTrue($send($catalog.'/'.$payload['id'], 200, [], 'piloto', 'DELETE')['success']);
            Assert::assertSame([], $send($catalog, 200, ['q' => 'Editada QA'])['rows']);
        }
        $extra = '/extra_info_items/colors';
        $payload = ['param' => ['name' => 'Color QA']];
        $extraLevel = $db->table('module_levels')->where('value', 'inventory_item_extra_data')->first();
        $access = ['user_id' => $userId, 'module_level_id' => $extraLevel->id];
        $db->table('module_level_user')->where($access)->delete();
        $send($extra.'/save/0', 403, $payload);
        $db->table('module_user')->updateOrInsert(['user_id' => $userId, 'module_id' => $extraLevel->module_id]);
        $db->table('module_level_user')->insert($access);
        $send($extra.'/save/0', 422, ['param' => ['name' => ' ']]);
        $created = $send($extra.'/save/0', 201, $payload);
        Assert::assertSame('Color QA', $created['name']);
        $send($extra.'/save/0', 422, $payload);
        $id = $created['id'];
        $send($extra.'/save/'.$id, 422, ['param' => ['id' => $id+1, 'name' => 'Inválido']]);
        $send($extra.'/save/99999999', 404, ['param' => ['id' => 99999999, 'name' => 'Inexistente']]);
        $saved = $send($extra.'/save/'.$id, 200, ['param' => ['id' => $id, 'name' => 'Color editado QA']]);
        Assert::assertSame($id, $saved['id']);
        Assert::assertSame('Color editado QA', $send($extra.'/record/'.$id, 200, [])['name']);
        $db->table('module_level_user')->where($access)->delete();
        $send($extra.'/record/'.$id, 403, []);
        $send('categorias/guardar', 422, ['name' => 'QA imagen', 'temp_path' => 'invalid']);
        foreach (['tramites-acciones' => 'documentary_actions', 'tramites-documentos' => 'documentary_documents'] as $slug => $levelName) {
            $payload = ['name' => 'Trámite QA', 'description' => 'Descripción QA', 'active' => true];
            $created = $send($slug.'/crear', 200, $payload)['data'];
            Assert::assertSame($payload['description'], $created['description']);
            $send($slug.'/crear', 422, $payload);
            $send($slug.'/crear', 422, ['name' => str_repeat('a',51)] + $payload);
            $send($slug.'/'.($created['id']+1), 422, $created, 'piloto', 'PUT');
            $documentaryGrant = ['module_level_id' => $db->table('module_levels')->where('value', $levelName)->value('id'), 'user_id' => $userId];
            $db->table('module_level_user')->where($documentaryGrant)->delete();
            $send($slug.'/crear', 403, $payload);
            $send($slug.'/'.$created['id'], 403, [], 'piloto', 'DELETE');
            $db->table('module_level_user')->insert($documentaryGrant);
            $send($slug.'/'.$created['id'], 200, [], 'piloto', 'DELETE');
        }
        $requirement = $send('tramites-requisitos/crear', 200, ['name' => 'Requisito QA'])['data'];
        Assert::assertFalse($requirement['file']);
        $send('tramites-requisitos/crear', 422, $requirement);
        $requirement['name'] = 'Requisito actualizado QA';
        $requirement['file'] = true;
        Assert::assertSame($requirement, $send('tramites-requisitos/editar', 200, $requirement, 'piloto', 'PUT')['data']);
        $filtered = $send('tramites-requisitos/filtrar', 200, ['params' => ['name' => $requirement['name']]])['data'];
        Assert::assertSame([$requirement], $filtered);
        $send('tramites-requisitos/'.$requirement['id'], 200, [], 'piloto', 'DELETE');
        $state = $send('tramites-estados/crear', 200, ['name'=>'Estado QA', 'color'=>'#123456'])['data'];
        $send('tramites-estados/crear', 422, ['name'=>'Estado QA', 'color'=>'#ffffff']);
        $send('tramites-estados/'.($state['id']+1), 422, $state, 'piloto', 'PUT');
        $state['name'] = 'Estado actualizado QA';
        Assert::assertSame($state['name'], $send('tramites-estados/'.$state['id'], 200, $state, 'piloto', 'PUT')['data']['name']);
        $send('tramites-estados/'.$state['id'], 200, [], 'piloto', 'DELETE');
        foreach (['hotel-pisos', 'hotel-tarifas', 'hotel-categorias'] as $catalog) {
            $form = ['description' => 'Hotel QA4', 'active' => true, 'establishment_id' => $branch];
            $record = $send($catalog.'/crear', 200, $form)['data'];
            $id = $record['id'];
            $send($catalog.'/crear', 422, $record);
            $send($catalog.'/'.($id + 1), 422, $record, 'piloto', 'PUT');
            $record['description'] = 'Actualizada QA4';
            Assert::assertSame('Actualizada QA4', $send("$catalog/$id", 200, $record, 'piloto', 'PUT')['data']['description']);
            Assert::assertTrue($send("$catalog/$id", 200, [], 'piloto', 'DELETE')['success']);
        }
        $floor = $db->table('hotel_floors')->insertGetId(['description' => 'Piso usado', 'establishment_id' => $branch]);
        $category = $db->table('hotel_categories')->insertGetId(['description' => 'Categoría usada', 'establishment_id' => $branch]);
        $room = $db->table('hotel_rooms')->insertGetId(['hotel_category_id' => $category, 'hotel_floor_id' => $floor,
            'name' => 'QA 101', 'establishment_id' => $branch, 'active' => false]);
        $search = '/hotels/reception/search';
        $result = $send($search, 200, ['hotel_name_room' => 'QA 101']);
        Assert::assertSame(['QA 101'], array_column($result['rooms'], 'name'));
        Assert::assertSame([], $send($search, 200, ['hotel_name_room' => 'Desconocida'])['rooms']);
        $send($search, 403, ['establishment_id' => 999999]);
        $send($search, 422, ['hotel_name_room' => ['QA']]);
        $send('/hotels/rooms/tables/999999', 403, null, 'piloto');
        $receptionGrant = ['module_level_id' => $db->table('module_levels')->where('value', 'hotels_reception')->value('id'), 'user_id' => $userId];
        $db->table('module_level_user')->where($receptionGrant)->delete();
        $send($search, 403, ['hotel_name_room' => 'QA']);
        $db->table('module_level_user')->insert($receptionGrant);
        $service = $db->table('items')->where('internal_id', 'MOCK-SERV-VES-001')->value('id');
        $vacant = $db->table('hotel_rooms')->insertGetId(['hotel_category_id' => $category, 'hotel_floor_id' => $floor,
            'name' => 'QA 102', 'establishment_id' => $branch, 'active' => true, 'item_id' => $service, 'status' => 'DISPONIBLE']);
        $rate = $db->table('hotel_rates')->insertGetId(['description' => 'Tarifa QA', 'establishment_id' => $branch]);
        $db->table('hotel_room_rates')->insert(['hotel_room_id' => $vacant, 'hotel_rate_id' => $rate, 'price' => '116']);
        $store = "/hotels/reception/$vacant/rent/store";
        $rent = ['operation_key' => (string) \Illuminate\Support\Str::uuid(), 'customer_id' => $db->table('documents')->value('customer_id'),
            'customer' => ['name' => 'Ensayo'], 'towels' => 1, 'duration' => 1, 'quantity_persons' => 1,
            'input_time' => '12:00', 'output_date' => now('America/Caracas')->addDay()->toDateString(), 'output_time' => '12:00',
            'payment_status' => 'DEBT', 'hotel_rate_id' => $rate, 'rate_price' => '116', 'total_to_pay' => '116.00',
            'data_persons' => [['number' => 'V12345678', 'name' => 'Ensayo']], 'affectation_igv_type_id' => '10',
            'product' => ['item_id' => $service, 'total' => '116', 'price_input' => ['amount' => '116']]];
        $db->table('module_level_user')->where($receptionGrant)->delete();
        $send($store, 403, $rent);
        $db->table('module_level_user')->insert($receptionGrant);
        $send($store, 422, ['rate_price' => '1'] + $rent);
        $send($store, 422, ['product' => ['item_id' => 999999]] + $rent);
        $send($store, 422, ['sale_note_id' => 1] + $rent);
        Assert::assertTrue($send($store, 200, $rent)['success']);
        Assert::assertTrue($send($store, 200, $rent)['success']);
        $send($store, 422, ['operation_key' => (string) \Illuminate\Support\Str::uuid()] + $rent);
        $stays = $db->table('hotel_rents')->where('hotel_room_id', $vacant);
        Assert::assertSame(1, $stays->count());
        Assert::assertSame('OCUPADO', $db->table('hotel_rooms')->where('id', $vacant)->value('status'));
        $line = $db->table('hotel_rent_items')->where('hotel_rent_id', $stays->value('id'))->sole();
        Assert::assertSame('DEBT', $line->payment_status);
        $snapshot = json_decode($line->item, true, 512, JSON_THROW_ON_ERROR);
        Assert::assertSame('VES', $snapshot['price_input']['currency_type_id']);
        Assert::assertEquals(116, $snapshot['total']);
        Assert::assertNull($db->table('hotel_rent_orders')->where('id', $line->hotel_rent_order_id)->value('sale_note_id'));
        Assert::assertFalse($send('hotel-pisos/'.$floor, 409, [], 'piloto', 'DELETE')['success']);
        Assert::assertFalse($send('hotel-categorias/'.$category, 409, [], 'piloto', 'DELETE')['success']);
        Assert::assertTrue($db->table('hotel_rooms')->where('id', $room)->exists());
        $send('hotel-pisos/guardar', 422, ['description' => str_repeat('A', 26), 'active' => true, 'establishment_id' => $branch]);
        $actor = $db->table('users')->where('id', $userId);
        $originalType = $actor->value('type');
        $actor->update(['type' => 'seller']);
        $send('/configurations/webhooks', 403);
        $send('/claims', 403);
        $send($loginSettings, 403, $loginOptions);
        $send('/login-page/upload-bg-image', 403, []);
        $send('/companies', 403, $companyForm);
        $send('/fixed-asset/items', 403, []);
        $send('/fixed-asset/items/record/1', 403);
        $send('/fixed-asset/items/1', 403, [], 'piloto', 'DELETE');
        $send('/configurations/preprinted/generateDispatch', 403, ['base_pdf_template' => 'static']);
        $send('/configurations/price-display-decimals', 403, ['price_display_decimals' => 3]);
        $send('/whatsapp-bot/commands', 403, []);
        $ownDispatch = $db->table('dispatches')->where('user_id', $userId)->where('establishment_id', $branch)->value('id');
        Assert::assertNotNull($ownDispatch);
        Assert::assertSame($ownDispatch, $send('/dispatches/record/'.$ownDispatch, 200)['data']['id']);
        $send('/dispatches/record/999999999', 404);
        $deliveryAccess = ['user_id' => $userId,
            'module_level_id' => $db->table('module_levels')->where('value', 'dispatches')->value('id')];
        Assert::assertSame(1, $db->table('module_level_user')->where($deliveryAccess)->delete());
        $send('/dispatches', 403, []);
        $send('/dispatches/record/'.$ownDispatch, 403);
        $db->table('module_level_user')->insert($deliveryAccess);
        $send('/hotels/reception/999999/rent/products/store', 403, ['establishment_id' => 999999]);
        $send('/hotels/reception/999999/rent/products/store', 422, ['establishment_id' => $branch]);
        $send('/hotels/reception/999999/rent/products/store', 404, [
            'establishment_id' => $branch, 'operation_key' => (string) \Illuminate\Support\Str::uuid(), 'date_of_issue' => date('Y-m-d'),
            'total' => '100', 'products' => [['item_id' => 2, 'item' => ['id' => 2], 'payment_status' => 'DEBT',
                'quantity' => 1, 'total' => '100', 'price_input' => ['amount' => '100'], 'affectation_igv_type_id' => '10']],
        ]);
        $send('/hotels/reception/999999/rent/checkout/operation', 403, ['establishment_id' => 999999]);
        $send('/mi_tienda_pe/save', 403, []);
        $send('/series-configurations', 403, []);
        $send('/series-configurations/1', 403, [], 'piloto', 'DELETE');
        $send('/bussiness_turns', 403, ['id' => 1]);
        $send('/configurations/templates/ticket/update', 403, []);
        $send('/configurations/changeFormat', 403, []);
        $send('/mill-production', 403, []);
        $send('/tasks', 403, []);
        $send('/tasks/1', 403, [], 'piloto', 'DELETE');
        $send('/offline-configurations', 403, $mode);
        $send('/configurations/webhooks/store', 403, []);
        $send('/configurations/webhooks/records', 403, []);
        $send('/configurations/webhooks/destroy/1', 403, [], 'piloto', 'DELETE');
        $send('/fixed-asset/purchases', 403, []);
        $send('/fixed-asset/purchases/record/1', 403);
        $send('/app/configurations', 403, ['theme_color' => 'dark', 'primary_color' => '#334455']);
        $db->table('module_level_user')->where($visualAssignment)->delete();
        $send('/configurations/custom-fields/store', 403, ['name' => 'QA', 'type' => 'text']);
        $send('/product-variables', 403, ['name' => 'QA', 'values' => [['value' => 'QA']]]);
        $send('/configurations/getFormats', 403);
        $send($visualUrl, 403, ['preference' => ['compact_sidebar' => true]]);
        $send('/pos/history-purchases/records'.$history, 403);
        $send('/quotations/update', 403, ['id' => $quote->id]);
        $send('/quotations/record/'.$quote->id, 403);
        $send('panel', 403, $period);
        $send('/dashboard/data', 403, $dashboardFilter);
        $send("/dashboard/global-data?$dashboardQuery", 403);
        $send("/reports/sale-notes/records?$query&seller_id=999999", 403);
        $send("/reports/quotations/pdf?$query&user_type=CREADOR&user_id=999999", 403);
        $home = $send('mi-inicio', 200, [])['options'];
        Assert::assertSame(['actions', 'open'], array_keys($home));
        Assert::assertContains('caja', $home['actions']);
        $other = (array) $db->table('users')->where('id', $userId)->first();
        unset($other['id']);
        $other['email'] = 'other-seller@example.test';
        $other['api_token'] = bin2hex(random_bytes(20));
        $otherId = $db->table('users')->insertGetId($other);
        $tray = $db->table('download_tray');
        foreach ([$userId, $otherId] as $owner) {
            $tray->insert(['user_id' => $owner, 'module' => 'QA bandeja', 'format' => 'PDF', 'created_at' => now()]);
        }
        $trayRows = $send('/reports/download-tray/records?user_id='.$otherId, 200)['data'];
        Assert::assertSame([$userId], array_values(array_unique(array_column($trayRows, 'user_id'))));
        $send('/reports/download-tray/records?page=-1', 422);
        $filter = $db->table('configurations')->value('customer_filter_by_seller');
        $db->table('configurations')->update(['customer_filter_by_seller' => true]);
        $customer = $db->table('persons')->where('name', 'QA4 customers editado')->value('id');
        Assert::assertFalse($send("/fiscal-profiles/customer/$customer", 200)['can_edit']);
        $db->table('persons')->where('id', $customer)->update(['seller_id' => $otherId]);
        $send("/fiscal-profiles/customer/$customer", 403);
        Assert::assertSame([], $send('/reports/data-table/persons/customers?input=QA4', 200)['persons']);
        $send("/persons/record/$customer", 404);
        $send('/persons', 404, ['id' => $customer, 'type' => 'customers']);
        $send('/persons', 403, ['type' => 'customers', 'name' => 'QA4 otro', 'identity_document_type_id' => '1',
            'number' => '76211234', 'seller_id' => $otherId, 'addresses' => []]);
        $db->table('configurations')->update(['customer_filter_by_seller' => $filter]);
        $foreignTurn = $db->table('cash')->insertGetId(['user_id' => $otherId, 'date_opening' => $date, 'time_opening' => '11:00:00']);
        Assert::assertSame($cashRows, $send('caja', 200, ['page' => 1, 'user_id' => $otherId])['rows']);
        foreach (['pedidos', 'cotizaciones', 'notas-venta'] as $path) {
            $table = $db->table($documents[$path]);
            $id = $table->value('id');
            $table->where('id', $id)->update(['user_id' => $otherId]);
            Assert::assertSame([], $send($path, 200, $period + ['user_id' => $otherId])['rows']);
            $send($path, 404, $period + ['detail' => $id]);
            $table->update(['user_id' => $userId]);
        }
        $send("/cash/opening_cash_check/$otherId", 403);
        $send("/cash/close/$foreignTurn/preview", 403);
        $send("/cash/close/$foreignTurn", 403, []);
        $send("caja/close/$foreignTurn/preview", 403);
        $send("caja/close/$foreignTurn", 403, []);
        $turn = $cashRows[0]['id'];
        $path = "caja/close/$turn";
        $expected = $send($path.'/preview', 200)['expected'];
        $send($path, 422, ['expected' => $expected, 'counted' => ['VES' => '0']]);
        $send($path, 409, ['expected' => ['VES' => '999999999', 'USD' => '0'], 'counted' => $expected]);
        $close = ['expected' => $expected, 'counted' => $expected];
        Assert::assertTrue($send($path, 200, $close)['success']);
        Assert::assertTrue($send($path, 200, $close)['already_closed']);
        $open = ['opening_balances' => ['VES' => '0', 'USD' => '0']];
        $send('caja/abrir', 422, $open + ['user_id' => $otherId]);
        $newTurn = $send('caja/abrir', 200, $open)['data']['cash_id'];
        $send('caja/abrir', 409, $open);
        $path = "caja/close/$newTurn";
        $preview = $send($path.'/preview', 200);
        $difference = ['expected' => $preview['expected'], 'counted' => ['VES' => '0.01', 'USD' => '0']];
        $send($path, 422, $difference);
        $closed = $send($path, 200, $difference + ['reason' => 'Sobrante de ensayo']);
        Assert::assertSame('Con diferencias', $closed['reconciliation']['status']);
        Assert::assertSame('0.01', $closed['reconciliation']['amounts']['VES']['difference']);
        $form = $open + ['id' => null, 'beginning_balance' => '0', 'reference_number' => 'QA4'];
        $send('/cash', 403, $form + ['user_id' => $otherId]);
        $form['user_id'] = $userId;
        Assert::assertNull($send("/cash/opening_cash_check/$userId", 200)['cash']);
        $own = $send('/cash', 200, $form)['data']['cash_id'];
        $send('/cash', 409, $form);
        Assert::assertSame('QA4', $db->table('cash')->where('id', $own)->value('reference_number'));
        $balances = $send("/cash/close/$own/preview", 200)['expected'];
        Assert::assertTrue($send("/cash/close/$own", 200, ['expected' => $balances, 'counted' => $balances])['success']);
        $send('transportistas/1', 403, [], 'piloto', 'DELETE');
        $send($attributes, 403, $attribute + ['creating' => true]);
        $send($ivaPath, 403, []);
        $send($operation.'0', 403, []);
        $send($reason, 403, ['id' => '21', 'discount_stock' => true]);
        $send($bankPath, 403, $bankForm);
        $send($bankRecord, 403);
        $send($bankPath.'/'.$bankId, 403, [], 'piloto', 'DELETE');
        $send('conductores/1', 403, [], 'piloto', 'DELETE');
        $send('vehiculos/1', 403, [], 'piloto', 'DELETE');
        $send('payment-method-types/tables', 403);
        $send('payment-method-types', 403, $cash);
        $send('hotel-pisos/guardar', 403, ['description' => 'Otra sede', 'active' => true, 'establishment_id' => $branch + 1]);
        $send('bancos/99999999', 403, [], 'piloto', 'DELETE');
        Assert::assertFalse($send('bancos', 200, [])['options']['canDelete']);
        Assert::assertSame([], $send('hotel-pisos', 200, ['branch' => $branch + 1])['rows']);
        $actor->update(['type' => $originalType]);
        $db->table('business_turns')->where('value', 'hotel')->update(['active' => false]);
        $send('hotel-pisos', 403, []);
        $db->table('business_turns')->where('value', 'hotel')->update(['active' => true]);
        $db->table('module_user')->where('user_id', $userId)
            ->where('module_id', $db->table('modules')->where('value', 'configuration')->value('id'))->delete();
        $send('bancos/guardar', 403, ['description' => 'No autorizado']);
        $send($attributes, 403, $attribute + ['creating' => true]);
        $send($ivaPath, 403, []);
        $send($operation.'0', 403, []);
        $send($reason, 403, ['id' => '21', 'discount_stock' => true]);
        $send($bankPath, 403, $bankForm);
        $send($bankPath.'/records', 403);
        $send('ingresos-tipos', 403, []);
        $send('monedas/guardar', 403, $currency);
        $send('unidades/guardar', 403, ['id' => 'KG', 'active' => false]);
        $send('payment-method-types/tables', 403);
        $db->table('module_user')->insert(['user_id' => $userId,
            'module_id' => $db->table('modules')->where('value', 'configuration')->value('id')]);
        $firstCookie = $cookie;
        $send('productos', 419, null, 'otra');
        $cookie = $firstCookie;
        $rows = $send('productos', 200, ['q' => 'MOCK-ITEM-VES-001'])['rows'];
        Assert::assertCount(1, $rows);
        Assert::assertSame(['id','code','description','unit','currency','price'], array_keys($rows[0]));
        Assert::assertIsString($rows[0]['price']);
        Assert::assertSame([], $send('productos', 200, ['q' => 'MOCK-SERV-VES-001'])['rows']);
        Assert::assertSame([], $send('servicios', 200, ['q' => 'MOCK-ITEM-VES-001'])['rows']);
        $services = $send('servicios', 200, ['q' => 'MOCK-SERV-VES-001'])['rows'];
        Assert::assertCount(1, $services);
        Assert::assertSame('MOCK-SERV-VES-001', $services[0]['code']);
        foreach ([$services[0]['id'], $rows[0]['id']] as $itemId) {
            Assert::assertSame($itemId, $send("/items/record/$itemId", 200)['data']['id']);
        }
        $send('productos', 422, ['page' => 0]);
        $item = $db->table('items')->where('id', $rows[0]['id']);
        foreach (['active' => false, 'hidden_search' => true, 'is_set' => true] as $field => $value) {
            $item->update([$field => $value]);
            Assert::assertSame([], $send('productos', 200, ['q' => 'MOCK-ITEM-VES-001'])['rows']);
            $item->update([$field => !$value]);
        }
        $db->table('item_warehouse')->where('item_id', $rows[0]['id'])->delete();
        Assert::assertSame([], $send('productos', 200, ['q' => 'MOCK-ITEM-VES-001'])['rows']);
        $db->table('module_level_user')->where($assignment)->delete();
        $send('productos', 403);
        $send('/items', 403);
        $send('/items/records?type=PRODUCTS', 403);
        $send('/items/record/'.$rows[0]['id'], 403);
        $send('/items/show-item-detail/'.$rows[0]['id'], 403);
        $send('/items/record/'.$services[0]['id'], 200);
        $send('/users', 403);
        $send('logout', 204, []);
        $csrf = $send('contexto', 200)['csrf'];
        $login = $send('login', 200, $credentials);
        Assert::assertSame(['servicios', 'clientes', 'proveedores', 'marcas', 'categorias', 'tipos-cliente', 'hotel-pisos', 'hotel-tarifas', 'hotel-categorias', 'tramites-acciones', 'tramites-documentos', 'tramites-estados', 'tramites-requisitos', 'grados', 'secciones', 'bancos', 'plataformas', 'gastos-tipos', 'gastos-motivos', 'gastos-metodos', 'ingresos-tipos', 'ingresos-motivos', 'metodos-cobro', 'reporte-compras', 'reporte-activos', 'reporte-cotizaciones', 'reporte-notas', 'conductores', 'vehiculos', 'transportistas', 'unidades', 'monedas', 'entregas', 'pedidos', 'cotizaciones', 'notas-venta', 'facturas', 'compras', 'panel', 'caja'], $login['screens']);
        $csrf = $login['csrf'];
        $grant = $login['grant'];
        $send('productos', 403);
        $send('clientes', 200, []);
        $db->table('module_level_user')->insert($assignment);
        $db->table('users')->where('id', $userId)->update(['active' => false]);
        $send('productos', 401);
        $db->table('users')->where('id', $userId)->update(['active' => true]);
        $db->table('configurations')->update(['locked_tenant' => true]);
        $send('productos', 401);
        $send('/items', 401);
        $send('/items/records?type=PRODUCTS', 401);
        $send('/users', 401);
        $send('logout', 204, []);
        $cookie = $firstCookie;
        $send('productos', 419);
    }
}
