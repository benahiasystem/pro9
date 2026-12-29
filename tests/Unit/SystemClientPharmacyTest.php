<?php

namespace Tests\Unit;

use App\Http\Controllers\System\ClientController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SystemClientPharmacyTest extends TestCase
{
    public function test_pharmacy_requires_a_tenant_module_assigned_to_the_edited_user(): void
    {
        $original = config('database.connections.tenant');
        config(['database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:']]);
        DB::purge('tenant');

        try {
            $tenant = DB::connection('tenant');
            $schema = $tenant->getSchemaBuilder();
            $schema->create('modules', static function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->string('value');
            });
            $schema->create('module_user', static function (Blueprint $table) {
                $table->integer('user_id');
                $table->integer('module_id');
            });

            $tenant->table('modules')->insert(['id' => 1, 'value' => 'dashboard']);
            $tenant->table('module_user')->insert(['user_id' => 1, 'module_id' => 1]);
            self::assertFalse(ClientController::EnablePharmacy(1));

            $tenant->table('modules')->insert(['id' => 8, 'value' => 'digemid']);
            $tenant->table('module_user')->insert(['user_id' => 2, 'module_id' => 8]);
            self::assertFalse(ClientController::EnablePharmacy(1));
            self::assertTrue(ClientController::EnablePharmacy(2));
        } finally {
            DB::purge('tenant');
            config(['database.connections.tenant' => $original]);
        }
    }
}
