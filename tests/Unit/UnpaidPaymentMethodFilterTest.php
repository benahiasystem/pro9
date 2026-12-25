<?php

namespace Tests\Unit;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Finance\Http\Controllers\UnpaidController;
use Tests\TestCase;

class UnpaidPaymentMethodFilterTest extends TestCase
{
    public function test_filter_includes_custom_and_inactive_historical_methods(): void
    {
        DB::purge('tenant');
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        Schema::connection('tenant')->create('persons', function (Blueprint $table) { $table->increments('id'); $table->string('number'); $table->string('identity_document_type_id'); $table->string('type'); $table->string('name'); });
        Schema::connection('tenant')->create('establishments', function (Blueprint $table) { $table->increments('id'); $table->string('description'); });
        Schema::connection('tenant')->create('users', function (Blueprint $table) { $table->increments('id'); $table->string('name'); $table->string('type'); });
        Schema::connection('tenant')->create('web_platforms', function (Blueprint $table) { $table->increments('id'); $table->string('name'); });
        Schema::connection('tenant')->create('payment_method_types', function (Blueprint $table) {
            $table->string('id')->primary(); $table->string('description'); $table->string('collection_kind'); $table->boolean('is_active');
        });
        DB::connection('tenant')->table('payment_method_types')->insert([
            ['id'=>'09','description'=>'Reclasificado','collection_kind'=>'account','is_active'=>1],
            ['id'=>'14','description'=>'Crédito personalizado','collection_kind'=>'credit','is_active'=>1],
            ['id'=>'20','description'=>'Anterior inactivo','collection_kind'=>'unclassified','is_active'=>0],
        ]);
        $controller = new UnpaidController();
        DB::connection('tenant')->table('establishments')->insert(['description'=>'Principal']);
        $legacy = $controller->filter();
        self::assertSame('Principal', $legacy['establishments']->first()['name']);
        self::assertSame('Todos', $legacy['customers']->first()['name']);
        request()->merge(['remote_customers'=>1]);
        $result = $controller->filter();
        self::assertArrayNotHasKey('customers', $result);
        self::assertEqualsCanonicalizing(['09','14','20'], $result['payment_method_types']->pluck('id')->all());
    }

    public function test_remote_customers_are_bounded_searchable_and_exclude_suppliers(): void
    {
        DB::purge('tenant');
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        Schema::connection('tenant')->create('persons', function (Blueprint $table) {
            $table->increments('id');
            $table->string('type');
            $table->string('name');
            $table->string('number');
        });
        $db = DB::connection('tenant');
        foreach (range(1, 40) as $id) {
            $db->table('persons')->insert(['type'=>'customers', 'name'=>'Cliente '.$id, 'number'=>'V'.(1000+$id)]);
        }
        $db->table('persons')->insert(['type'=>'suppliers', 'name'=>'Cliente 40', 'number'=>'V1040']);
        $controller = new UnpaidController();
        $find = fn($search) => $controller->customers(new \Illuminate\Http\Request(['search'=>$search]));
        self::assertCount(30, $find(''));
        self::assertSame([40], $find('CLIENTE 40')->pluck('id')->all());
        self::assertSame([40], $find('1040')->pluck('id')->all());
        self::assertCount(0, $find('%'));
    }
}
