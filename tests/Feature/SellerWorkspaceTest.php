<?php

namespace Tests\Feature;

use App\Models\Tenant\{User, SaleNote};
use App\Services\SellerPermissions;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Route, Schema};
use Illuminate\Validation\ValidationException;
use Modules\Dashboard\Http\Controllers\DashboardController;
use Tests\TestCase;

class SellerWorkspaceTest extends TestCase
{
    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        DB::purge('tenant');
        config(['database.connections.tenant'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'']]);
        $schema = Schema::connection('tenant');
        $db = DB::connection('tenant');
        foreach (['modules'=>'module_id','module_levels'=>'module_level_id'] as $table=>$key) {
            $schema->create($table, function (Blueprint $t) {
                $t->integer('id')->primary();
                $t->string('value');
            });
            $schema->create(substr($table,0,-1).'_user', function (Blueprint $t) use ($key) {
                $t->integer('user_id');
                $t->integer($key);
                $t->primary(['user_id',$key]);
            });
        }
        foreach ([1=>'documents',3=>'dashboard',12=>'finance',18=>'persons'] as $id=>$value) {
            $db->table('modules')->insert(compact('id','value'));
        }
        foreach ([8=>'sale_notes',15=>'pos',16=>'cash',29=>'clients'] as $id=>$value) {
            $db->table('module_levels')->insert(compact('id','value'));
        }
        $schema->create('cash', function (Blueprint $t) {
            $t->integer('user_id');
            $t->boolean('state');
        });
        $schema->create('sale_notes', function (Blueprint $t) {
            $t->integer('id');
            $t->integer('user_id');
            $t->integer('seller_id');
        });
        $this->seller = (new User())->forceFill(['id'=>2,'type'=>'seller','name'=>'Ana']);
        $this->actingAs($this->seller);
        $this->app['view']->addNamespace('dashboard', base_path('modules/Dashboard/Resources/views'));
        foreach (['cash','pos','sale_notes'] as $name) Route::get('/test/'.$name,fn()=>null)->name('tenant.'.$name.'.index');
        Route::getRoutes()->refreshNameLookups();
    }

    public function test_catalog_keeps_only_available_defaults_and_rejects_orphan_or_unknown_levels(): void
    {
        $catalog = [
            (object)['id'=>3,'value'=>'dashboard','childrens'=>[]],
            (object)['id'=>1,'value'=>'documents','childrens'=>[
                ['id'=>'1-8','value'=>'sale_notes'], ['id'=>'1-15','value'=>'pos'], ['id'=>'1-2','value'=>'other'],
            ]],
        ];
        self::assertSame([3,1,'1-8','1-15'], SellerPermissions::defaults($catalog));
        SellerPermissions::validateSelection($catalog,[1,3],['8','15']);
        foreach ([[[3],[8]], [[1],[99]], [[99],[]]] as [$modules,$levels]) {
            try {
                SellerPermissions::validateSelection($catalog,$modules,$levels);
                self::fail('Permiso ajeno al catálogo o sin módulo');
            } catch (ValidationException $error) {
                self::assertArrayHasKey('modules',$error->errors());
            }
        }
    }

    public function test_an_assigned_seller_cannot_fetch_another_creators_note_by_id(): void
    {
        DB::connection('tenant')->table('sale_notes')->insert(['id'=>9,'user_id'=>4,'seller_id'=>2]);
        $this->seller->setModuleAndLevelModule([1],[8]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        (new \App\Http\Controllers\Tenant\SaleNoteController())->record(9);
    }

    public function test_seller_actions_follow_saved_permissions_and_only_own_turn_and_notes(): void
    {
        $db = DB::connection('tenant');
        $dashboard = new DashboardController();
        $db->table('cash')->insert(['user_id'=>4,'state'=>true]);
        $db->table('sale_notes')->insert([['id'=>1,'user_id'=>2,'seller_id'=>4],['id'=>2,'user_id'=>4,'seller_id'=>2]]);
        self::assertSame([1], SaleNote::withoutEagerLoads()->whereTypeUser()->pluck('id')->all());
        $this->actingAs((new User())->forceFill(['id'=>4,'type'=>'seller']));
        self::assertSame([2], SaleNote::withoutEagerLoads()->whereTypeUser()->pluck('id')->all());
        $this->actingAs($this->seller);
        for ($i=0; $i<2; $i++) $this->seller->setModuleAndLevelModule([1,3,12,18],['8','15','16','29']);
        self::assertSame(4,$this->seller->levels()->count());
        $home = $dashboard->index();
        self::assertSame('dashboard::seller',$home->name());
        self::assertSame(['Abrir mi caja','Nueva venta','Ver mis notas'],array_column($home['actions'],'title'));
        self::assertStringContainsString('open=1',$home['actions'][1]['url']);
        $db->table('cash')->insert(['user_id'=>2,'state'=>true]);
        $home = $dashboard->index();
        self::assertSame('Ver mi caja',$home['actions'][0]['title']);
        self::assertSame(route('tenant.pos.index'),$home['actions'][1]['url']);
        $this->seller->setModuleAndLevelModule([1,3],[8]);
        self::assertSame(['Ver mis notas'],array_column($dashboard->index()['actions'],'title'));
        $this->seller->setModuleAndLevelModule([1],[8]);
        self::assertSame(route('tenant.sale_notes.index'),$dashboard->index()->getTargetUrl());
        $this->seller->setModuleAndLevelModule([3],[]);
        self::assertSame([],$dashboard->index()['actions']);
    }
}
