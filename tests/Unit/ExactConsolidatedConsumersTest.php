<?php

namespace Tests\Unit;

use App\Models\Tenant\User;
use App\Support\Exact\{Decimal, SalesConsolidated};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Report\Http\Controllers\ReportSaleConsolidatedController;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

// ######## INICIO CALCULOS EXACTOS SAB ########
class ExactConsolidatedConsumersTest extends TestCase
{
    public function test_a_date_selector_cannot_be_used_to_filter_a_projected_monetary_column(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        (new ReportSaleConsolidatedController())->detailRecords(array_replace($this->params(),['date_range_type_id'=>'total']));
    }
    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('tenant');
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>''], 'tenant.items_per_page'=>2]);
        auth()->setUser((new User())->forceFill(['id'=>1, 'type'=>'admin']));
        view()->addNamespace('report', base_path('modules/Report/Resources/views'));
        Schema::connection('tenant')->create('users', function ($table) {
            $table->increments('id');
            $table->string('name');
        });
        Schema::connection('tenant')->create('notes', function ($t) {
            $t->integer('document_id')->unique();
            $t->string('note_credit_type_id')->nullable();
        });
        foreach (['documents','sale_notes'] as $table) Schema::connection('tenant')->create($table, function ($t) {
            $t->increments('id'); $t->string('series')->default(''); $t->integer('number')->default(1);
            $t->string('document_type_id')->default('01'); $t->string('state_type_id')->default('01');
            $t->string('currency_type_id')->default('VES'); $t->text('exchange_rate_sale')->default('1.00000000');
            $t->date('date_of_issue')->default('2026-10-17'); $t->integer('establishment_id')->default(1);
            $t->json('customer')->nullable();
            $t->integer('customer_id')->default(1); $t->integer('user_id')->default(1); $t->integer('seller_id')->default(1);
            $t->boolean('changed')->default(false);
            $t->integer('document_id')->nullable();
            foreach (['total','total_value','total_igv','total_other_taxes','total_discount','total_charge','total_prepayment'] as $field) $t->text($field)->default('0');
            $t->json('discounts')->nullable(); $t->json('calculation_snapshot')->nullable();
        });
        foreach (['document_items','sale_note_items'] as $table) Schema::connection('tenant')->create($table, function ($t) use ($table) {
            $t->increments('id'); $t->integer($table === 'document_items' ? 'document_id' : 'sale_note_id');
            $t->integer('item_id'); $t->json('item'); $t->text('quantity'); $t->text('unit_price'); $t->text('total'); $t->json('calculation_snapshot')->nullable();
            $t->string('affectation_igv_type_id')->default('20');
            foreach (['total_value','total_base_igv','total_igv','total_other_taxes','total_discount','total_charge'] as $field) $t->text($field)->default('0');
            $t->json('discounts')->nullable();
        });
        Schema::connection('tenant')->create('items', function ($t) {
            $t->increments('id'); $t->string('internal_id'); $t->string('unit_type_id'); $t->integer('brand_id')->nullable(); $t->integer('category_id')->nullable();
        });
        foreach (['brands','categories'] as $table) Schema::connection('tenant')->create($table, function ($t) { $t->increments('id'); $t->string('name'); });
        DB::connection('tenant')->table('items')->insert(['id'=>1, 'internal_id'=>'A', 'unit_type_id'=>'UND']);
        DB::connection('tenant')->table('documents')->insert([['id'=>1, 'currency_type_id'=>'VES', 'exchange_rate_sale'=>'1.00000000'], ['id'=>2, 'currency_type_id'=>'USD', 'exchange_rate_sale'=>'3.00000000']]);
        DB::connection('tenant')->table('sale_notes')->insert([['id'=>1, 'changed'=>false], ['id'=>2, 'changed'=>true]]);
        $item = json_encode(['internal_id'=>'A','description'=>'=1+1','unit_type_id'=>'UND','unit_price'=>'999']);
        DB::connection('tenant')->table('document_items')->insert([
            ['id'=>1, 'document_id'=>1, 'item_id'=>1, 'item'=>$item, 'quantity'=>'1', 'unit_price'=>'500', 'total'=>'500', 'calculation_snapshot'=>null],
            ['id'=>2, 'document_id'=>1, 'item_id'=>1, 'item'=>$item, 'quantity'=>'2', 'unit_price'=>'700', 'total'=>'1400', 'calculation_snapshot'=>null],
            ['id'=>3, 'document_id'=>2, 'item_id'=>1, 'item'=>$item, 'quantity'=>'0.333333333333', 'unit_price'=>'1', 'total'=>'0.333333333333', 'calculation_snapshot'=>json_encode(Decimal::snapshot(['quantity'=>'1/3', 'total'=>'1/3']))],
        ]);
        DB::connection('tenant')->table('sale_note_items')->insert([
            ['id'=>1, 'sale_note_id'=>1, 'item_id'=>1, 'item'=>$item, 'quantity'=>'3', 'unit_price'=>'10', 'total'=>'30'],
            ['id'=>2, 'sale_note_id'=>2, 'item_id'=>1, 'item'=>$item, 'quantity'=>'1', 'unit_price'=>'999', 'total'=>'999'],
        ]);
        foreach (['document_items','sale_note_items'] as $table) foreach (DB::connection('tenant')->table($table)->get() as $row) {
            $amount = Decimal::readRequired($row, 'total');
            $values = ['total'=>$amount, 'quantity'=>Decimal::readRequired($row,'quantity'), 'total_value'=>$amount, 'total_base_igv'=>$amount];
            DB::connection('tenant')->table($table)->where('id',$row->id)->update(['total_value'=>Decimal::represent($amount),
                'total_base_igv'=>Decimal::represent($amount), 'calculation_snapshot'=>json_encode(Decimal::snapshot($values))]);
        }
        foreach (['documents'=>['1900','1/3'],'sale_notes'=>['30','999']] as $table=>$totals) foreach ($totals as $index=>$amount) {
            $values = ['total'=>Decimal::of($amount),'total_value'=>Decimal::of($amount)];
            DB::connection('tenant')->table($table)->where('id',$index+1)->update(['total'=>Decimal::represent($amount),
                'total_value'=>Decimal::represent($amount),'calculation_snapshot'=>json_encode(Decimal::snapshot($values))]);
        }
    }

    private function params(): array
    {
        return ['document_type_id'=>'[]', 'date_range_type_id'=>'date_of_issue', 'date_start'=>'2026-10-01', 'date_end'=>'2026-10-31', 'person_id'=>null];
    }

    public function test_product_and_detail_pages_share_indicators_and_show_only_relevant_fields(): void
    {
        $db = DB::connection('tenant');
        $db->table('users')->insert(['id'=>1,'name'=>'Ana']);
        $db->table('documents')->update(['customer'=>json_encode(['name'=>'Cliente A'])]);
        $db->table('sale_notes')->update(['customer'=>json_encode(['name'=>'Cliente B'])]);
        $db->table('brands')->insert(['id'=>1,'name'=>'Marca A']);
        $db->table('categories')->insert(['id'=>1,'name'=>'Categoría A']);
        $db->table('items')->update(['brand_id'=>1,'category_id'=>1]);
        $db->table('document_items')->where('id', 2)->update(['item'=>json_encode(['unit_type_id'=>'KG'])]);
        $db->table('sale_note_items')->update(['item_id'=>2]);
        $this->discountHeader();
        $controller = new ReportSaleConsolidatedController();
        $page = fn($view, $number=1, $filters=[])=>$controller->records(new Request(
            array_replace($this->params(), $filters, ['view'=>$view, 'page'=>$number])
        ))->response()->getData(true);
        $products = $page('products');
        self::assertSame(3, $products['meta']['total']);
        self::assertSame(2, $products['period']['product_count']);
        self::assertTrue($products['period']['mixed_units']);
        self::assertSame(['net_sale'=>'1930.00','iva'=>'0.00','total_sale'=>'1930.00'], $products['period']['display']);
        self::assertSame('1900.00', $products['page_total']);
        self::assertSame('Marca A', $products['data'][0]['brand']['name']);
        self::assertSame('Categoría A', $products['data'][0]['category_name']);
        self::assertArrayNotHasKey('customer_name', $products['data'][0]);
        $second = $page('products', 2);
        self::assertSame($products['period'], $second['period']);
        self::assertSame('30.00', $second['page_total']);
        self::assertSame('1.55', $second['data'][0]['display']['sales_share']);
        self::assertSame('10.00', $second['data'][0]['display']['average_price']);
        $detail = $page('detail');
        self::assertSame($products['period'], $detail['period']);
        self::assertSame('Factura', $detail['data'][0]['document_type']);
        self::assertSame('Cliente A', $detail['data'][0]['customer_name']);
        self::assertSame('Ana', $detail['data'][0]['seller_name']);
        self::assertSame('Cliente B', $page('detail', 2)['data'][1]['customer_name']);
        $empty = $page('products', 1, ['series'=>'INEXISTENTE']);
        self::assertSame([], $empty['data']);
        self::assertSame(0, $empty['period']['product_count']);
        self::assertSame('0.00', $empty['period']['display']['total_sale']);
    }

    public function test_product_totals_reach_the_dialog_as_json_and_respect_series_and_seller(): void
    {
        $db = DB::connection('tenant');
        $db->table('documents')->where('id', 1)->update(['series'=>'F1', 'seller_id'=>2]);
        $db->table('sale_notes')->update(['series'=>'NV', 'seller_id'=>2]);
        $controller = new ReportSaleConsolidatedController();
        $request = Request::create('/reports/sales-consolidated/totals-by-item', 'GET', $this->params());
        $response = \Illuminate\Routing\Router::toResponse($request, $controller->productTotals($request));
        self::assertSame('application/json', $response->headers->get('Content-Type'));
        $rows = $response->getData(true);
        self::assertCount(1, $rows);
        self::assertSame('1931.00', $rows[0]['display']['total_sale']);
        self::assertSame('0.33', $rows[0]['display']['total_usd']);
        foreach ([
            [['series'=>'F1'], '1900'],
            [['series'=>'NV'], '30'],
            [['series'=>\App\Services\Fiscal\FiscalIdentity::EMPTY_SERIES_FILTER], '1'],
            [['user_type'=>'VENDEDOR', 'user_id'=>'[2]'], '1930'],
            [['user_type'=>'CREADOR', 'user_id'=>'[2]'], '0'],
            [['document_type_id'=>'80'], '30'],
        ] as [$filters, $expected]) {
            $params = array_replace($this->params(), $filters);
            self::assertSame($expected, SalesConsolidated::summary($controller->detailRecords($params))['total_sale']);
            $groups = $controller->productTotals(new Request($params))->getData(true);
            self::assertSame($expected === '0' ? [] : [$expected.'.00'], array_column(array_column($groups, 'display'), 'total_sale'));
        }
    }

    public function test_credit_and_debit_notes_are_selectable_and_boletas_are_excluded(): void
    {
        $db = DB::connection('tenant');
        $controller = new ReportSaleConsolidatedController();
        foreach (['07'=>'-1', '08'=>'1'] as $type=>$amount) {
            $db->table('documents')->where('id', 2)->update(['document_type_id'=>$type]);
            $records = $controller->detailRecords(array_replace($this->params(), ['document_type_id'=>json_encode([$type])]));
            self::assertSame($amount, SalesConsolidated::summary($records)['total_sale']);
        }
        $db->table('documents')->where('id', 2)->update(['document_type_id'=>'03']);
        $db->table('sale_notes')->update(['state_type_id'=>'11']);
        self::assertSame('1900', SalesConsolidated::summary($controller->detailRecords($this->params()))['total_sale']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        $controller->detailRecords(array_replace($this->params(), ['document_type_id'=>'["03"]']));
    }

    public function test_converted_note_is_replaced_only_by_its_visible_invoice_and_voided_rows_are_excluded(): void
    {
        $db = DB::connection('tenant');
        $controller = new ReportSaleConsolidatedController();
        $db->table('sale_notes')->where('id', 1)->update(['document_id'=>1, 'series'=>'NV01']);
        $db->table('documents')->where('id', 1)->update(['series'=>'FF01', 'date_of_issue'=>'2026-10-18']);
        $check = function (string $total, int $count, array $filters = []) use ($controller) {
            $params = array_replace($this->params(), $filters);
            $rows = $controller->detailRecords($params);
            self::assertCount($count, $rows);
            self::assertSame($total, SalesConsolidated::summary($rows)['total_sale']);
            self::assertSame($total, SalesConsolidated::summary($controller->totalsByItem(new Request($params)))['total_sale']);
            $page = $controller->records(new Request($params))->response()->getData(true);
            self::assertSame($count, $page['meta']['total']);
        };
        foreach ([false, true] as $changed) {
            $db->table('sale_notes')->where('id', 1)->update(compact('changed'));
            $check('1901', 3);
            $check('1901', 3, ['document_type_id'=>'["01","80"]']);
            $check('30', 1, ['document_type_id'=>'["80"]']);
            $check('30', 1, ['series'=>'NV01']);
            $check('31', 2, ['date_end'=>'2026-10-17']);
        }
        foreach (['11', '09'] as $state) {
            $db->table('documents')->where('id', 1)->update(['state_type_id'=>$state]);
            $check('31', 2);
            $db->table('sale_notes')->where('id', 1)->update(['state_type_id'=>$state]);
            $check('1', 1);
            $db->table('sale_notes')->where('id', 1)->update(['state_type_id'=>'01']);
        }
    }

    public function test_only_returns_reduce_units_and_price_adjustments_keep_their_signed_amounts(): void
    {
        $db = DB::connection('tenant');
        $controller = new ReportSaleConsolidatedController();
        foreach ([
            ['07','09','0','-1900'],
            ['08',null,'0','1900'],
            ['07','07','-3','-1900'],
            ['07','01','-3','-1900'],
        ] as [$type, $reason, $quantity, $amount]) {
            $db->table('documents')->where('id', 1)->update(['document_type_id'=>$type]);
            $db->table('notes')->updateOrInsert(['document_id'=>1], ['note_credit_type_id'=>$reason]);
            $params = array_replace($this->params(), ['document_type_id'=>json_encode([$type])]);
            $page = $controller->records(new Request($params))->response()->getData(true);
            self::assertSame($quantity, $page['summary']['quantity']);
            self::assertSame($amount, $page['summary']['total_sale']);
            $group = $controller->productTotals(new Request($params))->getData(true)[0];
            self::assertSame($quantity, $group['quantity']);
            self::assertSame($amount.'.00', $group['display']['total_sale']);
            self::assertSame($quantity, SalesConsolidated::summary($controller->detailRecords($params))['quantity']);
        }
    }

    public function test_union_batches_api_groups_and_rendered_table_share_saved_values(): void
    {
        $controller = new ReportSaleConsolidatedController();
        DB::connection('tenant')->enableQueryLog();
        $records = $controller->detailRecords($this->params());
        self::assertCount(4, $records);
        $summary = SalesConsolidated::summary($records);
        self::assertSame('1931', $summary['total_sale']);
        self::assertSame('19/3', (string)Decimal::readRequired($summary, 'quantity'));
        $queries = DB::connection('tenant')->getQueryLog();
        self::assertLessThanOrEqual(11, count($queries), 'Lecturas por lote de cabeceras y partidas, sin consulta por fila.');
        $groups = $controller->totalsByItem(new Request($this->params()));
        self::assertSame($summary, SalesConsolidated::summary($groups));
        $response = $controller->records(new Request($this->params()))->response()->getData(true);
        self::assertCount(2, $response['data']);
        self::assertSame(4, $response['meta']['total']);
        self::assertArrayHasKey('summary', $response);
        $secondPage = $controller->records(new Request($this->params()+['page'=>2]))->response()->getData(true);
        self::assertCount(4, array_unique(array_column(array_merge($response['data'], $secondPage['data']), 'report_key')));
        $html = view('report::sales_consolidated.exact_table', ['records'=>\App\Support\Exact\ReportProjection::money($records, ['total_sale','total_ves','total_usd']), 'reportSummary'=>$summary, 'detail'=>true, 'excel'=>false])->render();
        self::assertStringContainsString('1.931,00', $html);
        self::assertStringContainsString('Moneda original', $html);
        self::assertStringContainsString('=1+1', $html);
    }

    public function test_xlsx_preserves_text_and_fraction_sheet_without_formulas(): void
    {
        $records = (new ReportSaleConsolidatedController())->detailRecords($this->params());
        $html = view('report::sales_consolidated.exact_table', ['records'=>$records, 'reportSummary'=>SalesConsolidated::summary($records), 'detail'=>true, 'excel'=>true])->render();
        $path = tempnam(sys_get_temp_dir(), 'exact-report-');
        try {
            file_put_contents($path, $html);
            $book = IOFactory::createReader('Html')->load($path);
            \App\Support\Exact\FractionSheet::append($book->getActiveSheet(), $records, ['quantity','total_sale','total_original']);
            self::assertSame('Fracciones exactas', $book->getSheet(1)->getTitle());
            self::assertSame('document:1', $book->getSheet(1)->getCell('A2')->getValue());
            self::assertSame('sale_note:1', $book->getSheet(1)->getCell('A11')->getValue());
            $found = false;
            foreach ($book->getActiveSheet()->getRowIterator() as $row) foreach ($row->getCellIterator() as $cell) {
                self::assertNotSame('f', $cell->getDataType());
                if ($cell->getValue() === '=1+1') { $found = true; self::assertSame('s', $cell->getDataType()); }
            }
            self::assertTrue($found);
            self::assertContains('3', $book->getSheet(1)->toArray()[9]);
        } finally { unlink($path); }
    }

    public function test_real_xlsx_writer_keeps_the_second_sheet_and_composite_identifiers(): void
    {
        $records = (new ReportSaleConsolidatedController())->detailRecords($this->params());
        $export = new class extends \Modules\Report\Exports\SaleConsolidatedExport {
            public function view(): \Illuminate\Contracts\View\View
            {
                return view('report::sales_consolidated.exact_table', ['records'=>$this->records,
                    'reportSummary'=>SalesConsolidated::summary($this->records), 'detail'=>true, 'excel'=>true]);
            }
        };
        $path = tempnam(sys_get_temp_dir(), 'sab-final-xlsx-');
        try {
            file_put_contents($path, \Maatwebsite\Excel\Facades\Excel::raw($export->records($records), \Maatwebsite\Excel\Excel::XLSX));
            $book = IOFactory::load($path);
            self::assertSame(2, $book->getSheetCount());
            self::assertSame('document:1', $book->getSheet(1)->getCell('A2')->getValue());
            self::assertContains('sale_note:1', array_column($book->getSheet(1)->toArray(), 0));
            self::assertSame('=1+1', $book->getSheet(0)->getCell('D2')->getValue());
            self::assertSame('s', $book->getSheet(0)->getCell('D2')->getDataType());
        } finally { unlink($path); }
    }

    public function test_sheet_preserves_long_identifiers_and_does_not_lose_cents_beyond_excel_precision(): void
    {
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->fromArray(['#', 'Código interno', 'Total (Bs.)'], null, 'A1');
        $sheet->setCellValueExplicit('B2', '000000000000000008', 's');
        $sheet->setCellValueExplicit('C2', '123456789012345678.91', 's');
        $sheet->setCellValueExplicit('C3', '-0.01', 's');
        $sheet->setCellValueExplicit('C4', '123456789012345678.90', 's');
        \Modules\Report\Exports\SalesReportSheet::format($sheet, 2);
        self::assertSame('000000000000000008', $sheet->getCell('B2')->getValue());
        self::assertSame('123456789012345678.91', $sheet->getCell('C2')->getValue());
        self::assertSame('n', $sheet->getCell('C3')->getDataType());
        self::assertSame('123456789012345678.90', $sheet->getCell('C4')->getValue());
    }

    public function test_full_sales_exports_keep_vendor_rif_and_original_currency_with_no_district(): void
    {
        DB::connection('tenant')->table('users')->insert(['id'=>1, 'name'=>'Vendedor de prueba']);
        $company = (new \App\Models\Tenant\Company())->forceFill(['name'=>'Empresa de prueba', 'number'=>'J000000000']);
        $establishment = (new \App\Models\Tenant\Establishment())->forceFill(['address'=>'Caracas']);
        $establishment->setRelation('department', null)->setRelation('district', null);
        $controller = new ReportSaleConsolidatedController();
        $params = $this->params() + ['user_id'=>'[1]', 'user_type'=>'VENDEDOR'];
        foreach ([''=>new \Modules\Report\Exports\SaleConsolidatedExport(),
                  '_totals'=>new \Modules\Report\Exports\SaleConsolidatedTotalExport()] as $suffix=>$export) {
            $rows = $suffix ? $controller->totalsByItem(new Request($params)) : $controller->detailRecords($params);
            $reportSummary = SalesConsolidated::summary($rows);
            $records = \App\Support\Exact\ReportProjection::money($rows, ['total_sale','total_ves','total_usd']);
            $html = view('report::sales_consolidated.report_pdf'.$suffix,
                compact('records','reportSummary','company','establishment','params'))->render();
            foreach (['Consolidado de ventas por producto','J000000000','Vendedor de prueba','1.931,00','USD 0,33'] as $label) {
                self::assertStringContainsString($label, $html);
            }
            foreach (['Marca','Venta neta sin IVA','Descuentos','IVA','Productos distintos', $suffix ? 'Participación' : 'Cliente'] as $label) {
                self::assertStringContainsString($label, $html);
            }
            self::assertStringStartsWith('%PDF-', \Barryvdh\DomPDF\Facade\Pdf::loadHTML($html)->output());
            $export->records($rows)->company($company)->establishment($establishment)->params($params);
            $path = tempnam(sys_get_temp_dir(), 'sab-consolidated-');
            try {
                file_put_contents($path, \Maatwebsite\Excel\Facades\Excel::raw($export, \Maatwebsite\Excel\Excel::XLSX));
                $book = IOFactory::load($path);
                self::assertSame('Fracciones exactas', $book->getSheet(1)->getTitle());
                $sheet = $book->getSheet(0);
                self::assertSame('B6', $sheet->getFreezePane());
                self::assertLessThan(10, $sheet->getColumnDimension('A')->getWidth());
                self::assertTrue($sheet->getStyle('A5')->getFont()->getBold());
                $total = $suffix ? 'Q7' : 'S10';
                self::assertSame('n', $sheet->getCell($total)->getDataType());
                self::assertEquals(1931, $sheet->getCell($total)->getValue());
                self::assertTrue($sheet->getStyle($total)->getFont()->getBold());
                self::assertStringContainsString('#,##0.00', $sheet->getStyle($total)->getNumberFormat()->getFormatCode());
                self::assertSame('n', $sheet->getCell($suffix ? 'Q6' : 'S6')->getDataType());
                self::assertEquals(1931, $sheet->getCell($suffix ? 'D11' : 'D14')->getValue());
                if ($suffix) {
                    self::assertEquals(1, $sheet->getCell('R6')->getValue());
                    self::assertSame('0.00%', $sheet->getStyle('R6')->getNumberFormat()->getFormatCode());
                }
                $cells = json_encode($book->getSheet(0)->toArray(null, false, false), JSON_UNESCAPED_UNICODE);
                foreach (['Venta bruta','Descuentos','Venta neta sin IVA','IVA','Marca',$suffix ? 'Precio promedio' : 'Vendedor'] as $label) {
                    self::assertStringContainsString($label, $cells);
                }
                $fields = array_column($book->getSheet(1)->toArray(), 1);
                self::assertContains('iva', $fields);
                if ($suffix) {
                    self::assertContains('average_price', $fields);
                    self::assertContains('sales_share', $fields);
                }
                foreach (['Consolidado de ventas por producto','J000000000','Vendedor de prueba','1931','USD'] as $label) {
                    self::assertStringContainsString($label, $cells);
                }
            } finally { unlink($path); }
        }
    }

    private function discountHeader(): void
    {
        $values = ['total'=>Decimal::of('1899'), 'total_value'=>Decimal::of('1899'), 'total_discount'=>Decimal::of('1')];
        DB::connection('tenant')->table('documents')->where('id',1)->update(Decimal::values($values) + [
            'discounts'=>json_encode([['discount_type_id'=>'03','amount'=>'1']]),
            'calculation_snapshot'=>json_encode(Decimal::snapshot($values))]);
    }

    public function test_legacy_header_allocation_is_read_only_and_matches_every_page_and_export(): void
    {
        $this->discountHeader();
        $before = DB::connection('tenant')->table('document_items')->get()->toJson();
        $controller = new ReportSaleConsolidatedController();
        $rows = $controller->detailRecords($this->params());
        $summary = SalesConsolidated::summary($rows);
        self::assertSame('1930', $summary['total_sale']);
        self::assertSame('1931', $summary['line_total']);
        self::assertSame('1', $summary['header_discount']);
        $pages = [];
        foreach ([1,2] as $page) $pages[] = $controller->records(new Request($this->params()+['page'=>$page]))->response()->getData(true)['summary'];
        self::assertSame('1930', (string)Decimal::sum(array_map(fn($row)=>Decimal::readRequired($row,'total_sale'),$pages)));
        self::assertSame($summary, SalesConsolidated::summary($controller->totalsByItem(new Request($this->params()))));
        self::assertSame('5/19', (string)Decimal::readRequired(iterator_to_array($rows)[0], 'header_discount'));
        self::assertSame($before, DB::connection('tenant')->table('document_items')->get()->toJson());
        $html = view('report::sales_consolidated.exact_table', ['records'=>$rows,'reportSummary'=>$summary,'detail'=>true,'excel'=>true])->render();
        self::assertStringContainsString('Composición del total documental', $html);
        self::assertStringContainsString('Descuentos de cabecera', $html);
    }

    public function test_frozen_components_are_atomic_and_read_without_reloading_all_original_lines(): void
    {
        $this->discountHeader();
        $db = DB::connection('tenant');
        $freeze = function () {
            $header = \App\Models\Tenant\Document::withoutEagerLoads()->findOrFail(1);
            $header->timestamps = false;
            $items = $header->items()->withoutEagerLoads()->get();
            \App\Support\Exact\HeaderAllocation::freeze($header, $items);
            $header->saveQuietly();
        };
        $before = $db->table('document_items')->where('id',1)->value('calculation_snapshot');
        $db->beginTransaction(); $freeze(); $db->rollBack();
        self::assertSame($before, $db->table('document_items')->where('id',1)->value('calculation_snapshot'));
        $db->transaction($freeze);
        $stored = $db->table('document_items')->where('id',1)->first();
        self::assertSame('5/19', (string)Decimal::readRequired($stored,'header_discount'));
        self::assertSame('9495/19', (string)Decimal::readRequired($stored,'report_total'));
        $db->enableQueryLog(); $db->flushQueryLog();
        $rows = (new ReportSaleConsolidatedController())->detailRecords($this->params());
        $sourceQueries = array_filter($db->getQueryLog(), fn($q)=>str_contains($q['query'],'from "document_items"') && !str_contains($q['query'],'union'));
        // Only the USD document has no allocation; the VES document uses its frozen fractions.
        self::assertCount(1,$sourceQueries);
        self::assertSame('1930', SalesConsolidated::summary($rows)['total_sale']);
        $db->disableQueryLog();
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
