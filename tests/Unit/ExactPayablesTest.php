<?php

namespace Tests\Unit;

use App\Support\Exact\{Decimal, Payables};
use App\Models\Tenant\User;
use Illuminate\Support\Facades\{DB, Schema};
use Modules\Finance\Http\Controllers\ToPayController;
use Illuminate\Http\Request;
use Tests\TestCase;

// ######## INICIO CALCULOS EXACTOS SAB ########
class ExactPayablesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); DB::purge('tenant');
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        auth()->setUser((new User())->forceFill(['id'=>1, 'type'=>'admin']));
        Schema::connection('tenant')->create('persons', function ($t) { $t->increments('id'); $t->string('name'); });
        DB::connection('tenant')->table('persons')->insert(['id'=>1, 'name'=>'Proveedor']);
        Schema::connection('tenant')->create('users',function ($t) { $t->increments('id'); $t->string('name'); });
        DB::connection('tenant')->table('users')->insert(['id'=>1,'name'=>'Operador']);
        foreach (['purchases','expenses'] as $table) Schema::connection('tenant')->create($table, function ($t) {
            $t->increments('id'); $t->integer('supplier_id')->default(1); $t->integer('user_id')->default(1); $t->integer('establishment_id')->default(1);
            $t->string('state_type_id')->default('01'); $t->string('document_type_id')->default('01'); $t->date('date_of_issue')->default('2026-10-17');
            $t->date('date_of_due')->nullable(); $t->string('series')->default('F'); $t->integer('number')->default(1);
            $t->text('total'); $t->text('total_payable')->nullable(); $t->json('calculation_snapshot')->nullable();
            $t->string('currency_type_id')->default('VES'); $t->text('exchange_rate_sale')->default('3.00000000');
        });
        foreach (['purchase_payments'=>'purchase_id', 'expense_payments'=>'expense_id'] as $table=>$foreign) Schema::connection('tenant')->create($table, function ($t) use ($foreign) {
            $t->increments('id'); $t->integer($foreign); $t->text('payment'); $t->json('calculation_snapshot')->nullable();
            $t->date('date_of_payment'); $t->dateTime('reverted_at')->nullable();
        });
    }

    public function test_non_admin_payables_and_all_export_stay_within_their_user_and_branch(): void
    {
        $db=DB::connection('tenant'); $db->table('users')->insert(['id'=>2,'name'=>'Otro']);
        $db->table('purchases')->insert([
            ['id'=>1,'total'=>'10','user_id'=>1,'establishment_id'=>1],
            ['id'=>2,'total'=>'20','user_id'=>2,'establishment_id'=>1],
            ['id'=>3,'total'=>'30','user_id'=>1,'establishment_id'=>2],
        ]);
        $db->table('expenses')->insert([
            ['id'=>1,'total'=>'40','user_id'=>1,'establishment_id'=>1],
            ['id'=>2,'total'=>'50','user_id'=>2,'establishment_id'=>1],
        ]);
        Schema::connection('tenant')->create('companies',fn($t)=>[$t->increments('id'),$t->string('name'),$t->string('number')]);
        $db->table('companies')->insert(['name'=>'Empresa','number'=>'J000000000']);
        auth()->setUser((new User())->forceFill(['id'=>1,'type'=>'seller','establishment_id'=>1]));
        $records=collect(iterator_to_array(Payables::dataset(['user'=>2,'stablishmentTopaidAll'=>true,'establishment_id'=>2])));
        self::assertEqualsCanonicalizing(['purchase:1','expense:1'],$records->pluck('report_key')->all());
        $page = Payables::page(['user'=>2,'stablishmentTopaidAll'=>true,'establishment_id'=>2], 50, 1);
        self::assertSame($records->all(), $page['records']);
        self::assertSame('50', $page['summary']['VES_balance']);
        $all=collect(iterator_to_array(Payables::dataset([],true)));
        self::assertEqualsCanonicalizing(['purchase:1','expense:1'],$all->pluck('report_key')->all());
        $view=(new \Modules\Finance\Exports\ToPayAllExport())->view();
        self::assertEqualsCanonicalizing(['purchase:1','expense:1'],collect(iterator_to_array($view->getData()['records']))->pluck('report_key')->all());
        auth()->setUser((new User())->forceFill(['id'=>1,'type'=>'client','establishment_id'=>1]));
        self::assertEqualsCanonicalizing(['purchase:1','expense:1'],collect(iterator_to_array(Payables::dataset([],true)))->pluck('report_key')->all());
    }

    public function test_non_admin_cannot_request_another_users_bank_loan(): void
    {
        $db=DB::connection('tenant');
        Schema::connection('tenant')->create('banks',fn($t)=>[$t->increments('id'),$t->string('description')]);
        Schema::connection('tenant')->create('bank_accounts',fn($t)=>[$t->increments('id'),$t->string('description')]);
        Schema::connection('tenant')->create('bank_loans',function ($t) {
            $t->increments('id');$t->integer('user_id');$t->integer('establishment_id');$t->integer('bank_id');$t->integer('bank_account_id');
            $t->string('state_type_id');$t->date('date_of_issue');$t->integer('number');$t->text('total');$t->string('currency_type_id');$t->text('exchange_rate_sale');
        });
        Schema::connection('tenant')->create('bank_loan_payments',fn($t)=>[$t->increments('id'),$t->integer('bank_loan_id'),$t->text('payment'),$t->date('date_of_payment')]);
        $db->table('banks')->insert(['id'=>1,'description'=>'Banco']); $db->table('bank_accounts')->insert(['id'=>1,'description'=>'Cuenta']);
        foreach ([[1,1,1],[2,2,1],[3,1,2]] as [$id,$owner,$branch]) $db->table('bank_loans')->insert([
            'id'=>$id,'user_id'=>$owner,'establishment_id'=>$branch,'bank_id'=>1,'bank_account_id'=>1,'state_type_id'=>'01',
            'date_of_issue'=>'2026-10-17','number'=>$id,'total'=>'10','currency_type_id'=>'VES','exchange_rate_sale'=>'1']);
        auth()->setUser((new User())->forceFill(['id'=>1,'type'=>'seller','establishment_id'=>1]));
        $page = (new ToPayController())->records(new Request(['establishment_id'=>0]));
        self::assertSame(['bank_loans:1'], array_column($page['records'], 'report_key'));
        self::assertSame('10', $page['summary']['VES_balance']);
        self::assertSame(['bank_loans:1'],collect(iterator_to_array(Payables::dataset(['withBankLoan'=>true,'user'=>2,'stablishmentTopaidAll'=>true])))->pluck('report_key')->all());
    }

    public function test_liquidated_third_has_no_fictitious_payable_balance(): void
    {
        DB::connection('tenant')->table('purchases')->insert(['id'=>1, 'total'=>'0.333333333333', 'total_payable'=>'0.33',
            'calculation_snapshot'=>json_encode(Decimal::snapshot(['total'=>'1/3', 'total_payable'=>'0.33']))]);
        DB::connection('tenant')->table('purchase_payments')->insert(['purchase_id'=>1,'payment'=>'0.33','date_of_payment'=>'2026-10-17']);
        $row = iterator_to_array(Payables::dataset([]))[0];
        self::assertSame('0', $row['total_to_pay']);
        self::assertSame('1/300', (string)Decimal::readRequired($row, 'exact_balance'));
        self::assertSame('-1/300', (string)Decimal::readRequired($row, 'settlement_adjustment'));
        self::assertSame(0, Payables::summary([$row])['count']);
        self::assertSame([], Payables::page([], 50, 1)['records']);
    }

    public function test_payment_fractions_reversals_batches_and_page_totals_are_consistent(): void
    {
        DB::connection('tenant')->table('purchases')->insert(['id'=>1, 'total'=>'1']);
        for ($id=1; $id<=3; $id++) DB::connection('tenant')->table('purchase_payments')->insert(['purchase_id'=>1,'payment'=>'0.333333333333',
            'calculation_snapshot'=>json_encode(Decimal::snapshot(['payment'=>'1/3'])), 'date_of_payment'=>'2026-10-17']);
        DB::connection('tenant')->table('purchase_payments')->insert(['purchase_id'=>1, 'payment'=>'99','date_of_payment'=>'2026-10-17','reverted_at'=>'2026-10-17 12:00:00']);
        for ($id=2; $id<=502; $id++) DB::connection('tenant')->table('purchases')->insert(['id'=>$id, 'total'=>'500']);
        DB::connection('tenant')->table('expenses')->insert(['id'=>1, 'total'=>'10', 'currency_type_id'=>'USD']);
        DB::connection('tenant')->enableQueryLog();
        $dataset = Payables::dataset([]);
        self::assertCount(503, $dataset);
        self::assertLessThanOrEqual(11, count(DB::connection('tenant')->getQueryLog()));
        $first = iterator_to_array($dataset)[0];
        self::assertSame('1', $first['total_payment']);
        self::assertSame('0', $first['total_to_pay']);
        $response = (new ToPayController())->records(new Request(['page'=>2,'per_page'=>50]));
        self::assertCount(50, $response['records']);
        self::assertSame(502, $response['meta']['total']);
        self::assertSame('250500', $response['summary']['VES_balance']);
        self::assertSame('10', $response['summary']['USD_balance']);
        self::assertSame('250530', $response['summary']['consolidated_balance_ves']);
        $expected = $dataset->filter(fn($row) => Decimal::readRequired($row, 'total_to_pay')->isPositive());
        $summary = Payables::summary($expected);
        foreach ([1, 2, 11, 12] as $number) {
            $result = Payables::page([], 50, $number);
            self::assertSame($expected->paginate(50, $number)->items(), $result['records']);
            self::assertSame($summary, $result['summary']);
            self::assertSame(502, $result['meta']['total']);
        }
        DB::connection('tenant')->table('expense_payments')->insert(['expense_id'=>1,'payment'=>'10','date_of_payment'=>'2026-10-18']);
        $updated = Payables::page([], 50, 11);
        self::assertSame(501, $updated['meta']['total']);
        self::assertSame('0', $updated['summary']['USD_balance']);
    }

    public function test_payable_catalogs_only_expose_selector_fields_and_search_beyond_first_hundred(): void
    {
        $db = DB::connection('tenant');
        Schema::connection('tenant')->create('establishments', fn($t)=>[$t->increments('id'),$t->string('description')]);
        Schema::connection('tenant')->table('persons', fn($t)=>[$t->string('type')->default('suppliers'),$t->string('number')->nullable()]);
        foreach (range(1, 110) as $id) {
            $db->table('persons')->insert(['name'=>sprintf('Proveedor %03d', $id), 'number'=>'J'.$id]);
        }
        $db->table('persons')->insert(['type'=>'customers','name'=>'Cliente','number'=>'J110']);
        $controller = new ToPayController();
        request()->merge(['remote_suppliers'=>1]);
        $catalogs = $controller->filter();
        self::assertArrayNotHasKey('suppliers', $catalogs);
        self::assertSame(0, $catalogs['establishments']->first()['id']);
        self::assertSame(['id'=>1, 'name'=>'Operador'], (array)$catalogs['users']->last());
        self::assertCount(30, $controller->suppliers(new Request()));
        foreach (['J110', 'proveedor 110'] as $search) {
            $results = $controller->suppliers(new Request(['search'=>$search]));
            self::assertSame(['Proveedor 110'], $results->pluck('name')->all());
        }
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
