<?php

namespace Tests\Unit;

use App\Models\Tenant\{SaleNote, SaleNotePayment};
use App\Support\Exact\{Decimal as D, SaleNoteBalance, TenderAllocation};
use Illuminate\Support\Facades\{DB, Schema};
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

// ######## INICIO CALCULOS EXACTOS SAB ########
class ExactTenderConsumersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp(); DB::purge('tenant');
        config(['fiscal_emission.operation_tables'=>[]]);
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        Schema::connection('tenant')->create('sale_notes',function ($t) {
            $t->increments('id'); $t->text('total'); $t->text('total_payable'); $t->json('calculation_snapshot')->nullable();
            $t->boolean('total_canceled')->default(false); $t->timestamps();
            $t->integer('user_id')->default(1);$t->string('currency_type_id')->default('VES');$t->string('exchange_rate_sale')->default('1');
            $t->string('state_type_id')->default('01');$t->string('fiscal_environment')->default('demo');
        });
        Schema::connection('tenant')->create('sale_note_payments',function ($t) {
            $t->increments('id'); $t->integer('sale_note_id'); $t->text('payment'); $t->text('change')->nullable();
            $t->string('payment_method_type_id')->nullable(); $t->json('calculation_snapshot')->nullable();
            $t->string('currency_type_id')->nullable(); $t->text('original_amount')->nullable();
            $t->text('exchange_rate')->nullable(); $t->string('exchange_rate_source')->nullable();
            $t->date('exchange_rate_date')->nullable(); $t->json('payment_method_snapshot')->nullable();
        });
        Schema::connection('tenant')->create('payment_method_types',function ($t) {
            $t->string('id'); $t->boolean('is_active')->default(true);$t->string('description')->default('Prueba');
            $t->string('hka_code')->default('99');$t->string('collection_kind');$t->string('cash_currency_type_id')->nullable();
            $t->string('currency_type_id')->default('VES');$t->integer('bank_account_id')->nullable();
        });
        DB::connection('tenant')->table('payment_method_types')->insert([['id'=>'01','collection_kind'=>'cash','cash_currency_type_id'=>'VES'],['id'=>'10','collection_kind'=>'cash','cash_currency_type_id'=>'USD'],['id'=>'04','collection_kind'=>'account','cash_currency_type_id'=>null]]);
        DB::connection('tenant')->table('payment_method_types')->where('id','10')->update(['currency_type_id'=>'USD']);
        Schema::connection('tenant')->create('companies',function($t) {$t->increments('id');$t->string('fiscal_environment')->default('demo');$t->string('fiscal_emission_mode')->default('digital');});
        DB::connection('tenant')->table('companies')->insert(['id'=>1]);
        Schema::connection('tenant')->create('cash',function($t) {$t->increments('id');$t->integer('user_id');$t->boolean('state');});
        DB::connection('tenant')->table('cash')->insert(['id'=>1,'user_id'=>1,'state'=>true]);
        Schema::connection('tenant')->create('bank_accounts',function($t) {$t->increments('id');$t->string('description')->default('Cuenta VES');$t->string('currency_type_id')->default('VES');$t->boolean('status')->default(true);});
        DB::connection('tenant')->table('bank_accounts')->insert(['id'=>1]);
        DB::connection('tenant')->table('payment_method_types')->where('id','04')->update(['bank_account_id'=>1]);
        Schema::connection('tenant')->create('document_payments',function($t) {$t->increments('id');$t->json('payment_method_snapshot')->nullable();$t->dateTime('reversed_at')->nullable();});
        Schema::connection('tenant')->create('hotel_rent_item_payments',function($t) {$t->increments('id');$t->integer('source_sale_note_payment_id')->nullable();});
        Schema::connection('tenant')->create('users',function($t) {$t->increments('id');});
        DB::connection('tenant')->table('users')->insert(['id'=>1]);
        Schema::connection('tenant')->create('establishments',function($t) {$t->increments('id');});
        foreach (['fiscal_environments','state_types','card_brands'] as $table) Schema::connection('tenant')->create($table,function($t) {$t->string('id');});
        Schema::connection('tenant')->create('cat_currency_types',function($t) {$t->string('id');$t->boolean('active')->default(true);});
        DB::connection('tenant')->table('cat_currency_types')->insert([['id'=>'VES'],['id'=>'USD']]);
        Schema::connection('tenant')->create('sale_note_items',function($t) {$t->increments('id');$t->integer('sale_note_id');});
        foreach (['global_payments','payment_files','payment_link_payments'] as $name) Schema::connection('tenant')->create($name,function ($t) {
            $t->increments('id'); $t->string('payment_type'); $t->integer('payment_id');
            if ($t->getTable() === 'global_payments') {
                $t->string('destination_type');$t->integer('destination_id');$t->integer('user_id');$t->string('fiscal_environment');
                $t->integer('cash_session_id')->nullable();$t->json('report_context')->nullable();$t->timestamps();
            }
        });
    }

    public function test_shared_php_javascript_cases_conserve_actual_tender_and_nonnegative_payments(): void
    {
        foreach (json_decode(file_get_contents(base_path('tests/fixtures/exact_tenders.json')),true) as $case) {
            foreach ($case['rows'] as $row) {
                if (!isset($row['payment_method_type_id'], $row['collection_kind'])) continue;
                DB::connection('tenant')->table('payment_method_types')->where('id',$row['payment_method_type_id'])
                    ->update(['collection_kind'=>$row['collection_kind']]);
            }
            try { $rows = TenderAllocation::calculate($case['payable'],$case['rows']); }
            catch (ValidationException $error) { self::assertTrue($case['invalid'] ?? false,$case['name']); continue; }
            self::assertFalse($case['invalid'] ?? false,$case['name']);
            self::assertSame($case['net'],array_column($rows,'payment'),$case['name']);
            self::assertSame($case['change'],array_column($rows,'change'),$case['name']);
            foreach ($rows as $row) {
                $net = D::readRequired($row,'payment'); $change = D::readRequired($row,'change');
                self::assertFalse($net->isNegative());
                self::assertTrue($net->plus($change)->isEqualTo(D::readRequired($row,'tendered_amount')));
                self::assertTrue(D::readRequired($row,'requested_payment')->plus(D::readRequired($row,'cash_adjustment'))
                    ->isEqualTo(D::readRequired($row,'tendered_amount')));
            }
        }
    }

    public function test_controller_persists_tender_change_and_adjustment_atomically_and_uses_payable_status(): void
    {
        DB::connection('tenant')->table('sale_notes')->insert(['id'=>1,'total'=>'500.004','total_payable'=>'500',
            'calculation_snapshot'=>json_encode(D::snapshot(['total'=>'500.004','total_payable'=>'500']))]);
        $note = SaleNote::withoutEagerLoads()->findOrFail(1);
        DB::connection('tenant')->transaction(function () use ($note) {
            (new \App\Http\Controllers\Tenant\SaleNoteController())->savePayments($note,[
                ['payment'=>'400','payment_method_type_id'=>'04','payment_destination_id'=>1],['payment'=>'10','payment_method_type_id'=>'01'],
                ['payment'=>'100.004','payment_method_type_id'=>'01']]);
        });
        $values = SaleNoteBalance::values($note);
        self::assertSame('500',(string)$values['total_paid']);
        self::assertTrue($values['total_difference']->isZero());
        self::assertSame('-1/250',(string)$values['settlement_adjustment']);
        $last = SaleNotePayment::withoutEagerLoads()->orderByDesc('id')->firstOrFail();
        self::assertSame('25001/250',(string)$last->exactValue('requested_payment'));
        self::assertSame('-1/250',(string)$last->exactValue('cash_adjustment'));
        $dto = SaleNoteBalance::listing(SaleNote::query());
        self::assertSame('0',$dto['total_pending_paid_pen']);
        self::assertSame('500.004',$dto['total_pen']);
        self::assertSame('500',$dto['total_payable']);
        $last->delete();
        self::assertSame('100',(string)SaleNoteBalance::values($note)['total_difference']);
    }

    public function test_subprojection_debt_is_not_reported_as_paid_and_snapshot_is_reusable(): void
    {
        DB::connection('tenant')->table('sale_notes')->insert(['id'=>1,'total'=>'1','total_payable'=>'1']);
        DB::connection('tenant')->table('sale_note_payments')->insert(['sale_note_id'=>1,'payment'=>'1',
            'calculation_snapshot'=>json_encode(D::snapshot(['payment'=>'99999999999999/100000000000000']))]);
        $values = SaleNoteBalance::values(SaleNote::withoutEagerLoads()->findOrFail(1));
        self::assertFalse($values['total_difference']->isZero());
        $dto = SaleNoteBalance::transport($values);
        self::assertSame('0',$dto['total_difference']);
        self::assertSame('1/100000000000000',(string)D::readRequired($dto,'total_difference'));
    }

    public function test_failed_tender_does_not_insert_any_payment(): void
    {
        DB::connection('tenant')->table('sale_notes')->insert(['id'=>1,'total'=>'500','total_payable'=>'500']);
        try {
            DB::connection('tenant')->transaction(fn()=>(new \App\Http\Controllers\Tenant\SaleNoteController())->savePayments(
                SaleNote::withoutEagerLoads()->findOrFail(1),[['payment'=>'501','payment_method_type_id'=>'04','payment_destination_id'=>1]]));
            self::fail('No se puede convertir transferencia excedente en efectivo.');
        } catch (ValidationException $error) { self::assertSame(0,DB::connection('tenant')->table('sale_note_payments')->count()); }
    }

    public function test_batch_validates_methods_once_and_balance_get_does_not_write_or_use_stale_paid_flag(): void
    {
        $db=DB::connection('tenant');
        $db->table('sale_notes')->insert(['id'=>1,'total'=>'30','total_payable'=>'30']);
        $methodQueries=0;
        $db->listen(function ($query) use (&$methodQueries) { if (str_contains($query->sql,'from "payment_method_types"')) $methodQueries++; });
        (new \App\Http\Controllers\Tenant\SaleNoteController())->savePayments(SaleNote::withoutEagerLoads()->findOrFail(1),
            array_fill(0,30,['payment'=>'1','payment_method_type_id'=>'01']));
        self::assertSame(1,$methodQueries);
        $db->table('sale_notes')->where('id',1)->update(['total_canceled'=>false]);
        $this->actingAs((new \App\Models\Tenant\User())->forceFill(['id'=>1,'type'=>'seller']));
        $writes=0;
        $db->listen(function ($query) use (&$writes) { if (preg_match('/^(insert|update|delete)/i',$query->sql)) $writes++; });
        $result=(new \App\Http\Controllers\Tenant\SaleNotePaymentController())->document(1);
        self::assertTrue($result['paid']);
        self::assertSame('30',$result['total_paid']);
        self::assertSame(0,$writes);
        self::assertFalse((bool)$db->table('sale_notes')->where('id',1)->value('total_canceled'));
    }

    public function test_locked_method_batch_cannot_escape_its_callback_or_transaction(): void
    {
        $db = DB::connection('tenant');
        $scope = null;
        $db->transaction(function () use ($db, &$scope) {
            \App\Services\Payments\LockedPaymentMethods::run($db, ['01'], function ($locked) use ($db, &$scope) {
                $scope = $locked;
                self::assertSame('cash', $locked->find($db, '01')->collection_kind);
                $db->transaction(fn() => self::assertSame('cash', $locked->find($db, '01')->collection_kind));
            });
            try {
                $scope->find($db, '01');
                self::fail('El catálogo bloqueado no debe poder usarse fuera del callback.');
            } catch (\LogicException $error) {
                self::assertStringContainsString('transacción', $error->getMessage());
            }
        });
        $this->expectException(\LogicException::class);
        \App\Services\Payments\LockedPaymentMethods::run($db, ['01'], fn() => null);
    }

    public function test_failure_after_an_insert_rolls_back_and_does_not_leave_settlement_deferred(): void
    {
        $db=DB::connection('tenant');$db->table('sale_notes')->insert(['id'=>1,'total'=>'5','total_payable'=>'5']);
        $note=SaleNote::withoutEagerLoads()->findOrFail(1);
        try {
            \App\Support\Exact\Settlement::defer($note,function () use ($note) {
                $note->payments()->create(['payment'=>'1','payment_method_type_id'=>'01']);
                throw new \RuntimeException('Fixture failure');
            });
            self::fail('El lote fallido debe revertirse.');
        } catch (\RuntimeException $error) { self::assertSame('Fixture failure',$error->getMessage()); }
        self::assertSame(0,$note->payments()->count());
        (new \App\Http\Controllers\Tenant\SaleNoteController())->savePayments($note,[['payment'=>'5','payment_method_type_id'=>'01']]);
        self::assertTrue(SaleNote::withoutEagerLoads()->findOrFail($note->id)->total_canceled);
    }

    public function test_payment_request_rejects_precision_range_nonpositive_and_binary_inputs(): void
    {
        DB::connection('tenant')->table('sale_notes')->insert(['id'=>1,'total'=>'5','total_payable'=>'5']);
        $data=['sale_note_id'=>1,'date_of_payment'=>'2026-10-19','payment_method_type_id'=>'01','payment_destination_id'=>'cash','payment'=>'1.004'];
        $rules=(new \App\Http\Requests\Tenant\SaleNotePaymentRequest())->rules();
        self::assertTrue(\Illuminate\Support\Facades\Validator::make($data,$rules)->errors()->has('operation_key'));
        $data['operation_key'] = (string) \Illuminate\Support\Str::uuid();
        self::assertTrue(\Illuminate\Support\Facades\Validator::make($data,$rules)->passes());
        foreach ([0.1,true,'0','-1','0.1234567890123','1000000000000000000'] as $input) {
            $validator=\Illuminate\Support\Facades\Validator::make(array_replace($data,['payment'=>$input]),$rules);
            self::assertTrue($validator->fails());self::assertTrue($validator->errors()->has('payment'));
        }
    }
}
// ######## FIN CALCULOS EXACTOS SAB ########
