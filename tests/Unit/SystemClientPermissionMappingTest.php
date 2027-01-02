<?php

namespace Tests\Unit;

use App\Http\Controllers\System\ClientController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ReflectionMethod;
use Tests\TestCase;

class SystemClientPermissionMappingTest extends TestCase
{
    public function test_missing_tenant_permission_levels_do_not_block_available_module_access(): void
    {
        $originalSystem = config('database.connections.system');
        $originalTenant = config('database.connections.tenant');
        config([
            'database.connections.system' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        DB::purge('system');
        DB::purge('tenant');

        try {
            foreach (['system', 'tenant'] as $connection) {
                DB::connection($connection)->getSchemaBuilder()->create('modules', static function (Blueprint $table) {
                    $table->integer('id')->primary();
                    $table->string('value');
                });
                DB::connection($connection)->getSchemaBuilder()->create('module_levels', static function (Blueprint $table) {
                    $table->integer('id')->primary();
                    $table->string('value');
                });
            }
            DB::connection('tenant')->getSchemaBuilder()->create('module_level_user', static function (Blueprint $table) {
                $table->integer('user_id');
                $table->integer('module_level_id');
            });

            DB::connection('system')->table('modules')->insert([
                ['id' => 1, 'value' => 'dashboard'],
                ['id' => 2, 'value' => 'retentions'],
            ]);
            DB::connection('tenant')->table('modules')->insert([
                ['id' => 10, 'value' => 'dashboard'],
                ['id' => 20, 'value' => 'retentions'],
            ]);
            DB::connection('system')->table('module_levels')->insert([
                ['id' => 1, 'value' => 'retention_list'],
                ['id' => 2, 'value' => 'advanced_perceptions'],
            ]);
            DB::connection('tenant')->table('module_levels')->insert([
                ['id' => 10, 'value' => 'retention_list'],
            ]);
            DB::connection('tenant')->table('module_level_user')->insert([
                ['user_id' => 7, 'module_level_id' => 10],
            ]);

            $levels = $this->mapPermissions('module_levels', [1, 2], 'module_level_id', 7);
            self::assertSame([['module_level_id' => 10, 'user_id' => 7]], $levels);
            self::assertSame([['module_level_id' => 10, 'user_id' => 7]], $this->mapPermissions('module_levels', [], 'module_level_id', 7));

            $modules = $this->mapPermissions('modules', [1, 2], 'module_id', 7);
            self::assertSame([
                ['module_id' => 10, 'user_id' => 7],
                ['module_id' => 20, 'user_id' => 7],
            ], $modules);

            $this->assertPermissionRejected(fn () => $this->mapPermissions('module_levels', [2], 'module_level_id', 7));

            DB::connection('system')->table('module_levels')->insert(['id' => 3, 'value' => 'missing_live_permission']);
            $this->assertPermissionRejected(fn () => $this->mapPermissions('module_levels', [1, 3], 'module_level_id', 7));

            DB::connection('tenant')->table('module_levels')->insert(['id' => 11, 'value' => 'retention_list']);
            $this->assertPermissionRejected(fn () => $this->mapPermissions('module_levels', [1, 2], 'module_level_id', 7));
            $this->assertPermissionRejected(fn () => $this->mapPermissions('module_levels', [999], 'module_level_id', 7));
        } finally {
            DB::purge('system');
            DB::purge('tenant');
            config([
                'database.connections.system' => $originalSystem,
                'database.connections.tenant' => $originalTenant,
            ]);
        }
    }

    public function test_a_missing_tenant_module_is_still_rejected(): void
    {
        $originalSystem = config('database.connections.system');
        $originalTenant = config('database.connections.tenant');
        config([
            'database.connections.system' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'database.connections.tenant' => ['driver' => 'sqlite', 'database' => ':memory:'],
        ]);
        DB::purge('system');
        DB::purge('tenant');

        try {
            foreach (['system', 'tenant'] as $connection) {
                DB::connection($connection)->getSchemaBuilder()->create('modules', static function (Blueprint $table) {
                    $table->integer('id')->primary();
                    $table->string('value');
                });
            }
            DB::connection('system')->table('modules')->insert([
                ['id' => 1, 'value' => 'dashboard'],
                ['id' => 2, 'value' => 'hotels'],
            ]);
            DB::connection('tenant')->table('modules')->insert(['id' => 10, 'value' => 'dashboard']);

            $this->expectException(ValidationException::class);
            $this->mapPermissions('modules', [1, 2], 'module_id', 7);
        } finally {
            DB::purge('system');
            DB::purge('tenant');
            config([
                'database.connections.system' => $originalSystem,
                'database.connections.tenant' => $originalTenant,
            ]);
        }
    }

    private function mapPermissions(string $table, array $selected, string $key, int $userId): array
    {
        $method = new ReflectionMethod(ClientController::class, 'tenantPermissions');
        $method->setAccessible(true);

        return $method->invoke(new ClientController(), $table, $selected, $key, $userId);
    }

    private function assertPermissionRejected(callable $operation): void
    {
        try {
            $operation();
            self::fail('The permission selection should have been rejected.');
        } catch (ValidationException) {
            self::assertTrue(true);
        }
    }
}
