<?php

namespace Tests\Unit;

use App\Http\Controllers\Tenant\Api\V1\DirectoryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\TestCase;

/** @group postgres-integration */
final class TenantDirectoryPostgresTest extends TestCase
{
    public function test_every_projection_compiles_on_the_disposable_tenant_and_never_returns_secrets(): void
    {
        if (getenv('SAB_POSTGRES_TESTS') !== '1') {
            self::markTestSkipped('Usar el ejecutor aislado PostgreSQL.');
        }
        $fixture = new class extends FiscalEmissionSchemaTest {
            public function start(): array
            {
                parent::setUp();
                return (new \ReflectionMethod(parent::class, 'bootHkaFixture'))->invoke($this);
            }
            public function stop(): void { parent::tearDown(); }
        };
        try {
            [$db, $app, $input] = $fixture->start();
            $request = Request::create('http://test.example.test/api/v1/users');
            $request->setUserResolver(fn () => (object)['id'=>$input['user_id'], 'establishment_id'=>$input['establishment_id']]);
            $invalid = [];
            foreach (glob(base_path('database/migrations/tenant/*_create_integration_*.php')) as $file) {
                $table = preg_replace('/^.*_create_(integration_.*)_table\.php$/','$1',$file);
                if (!$db->getSchemaBuilder()->hasTable($table)) (require $file)->up();
                self::assertTrue($db->getSchemaBuilder()->hasTable($table));
            }
            $controller = new \App\Http\Controllers\Tenant\Api\V1\InquiryController();
            self::assertArrayNotHasKey('fiscal_credentials',(array)$controller->company($request)['data']);
            $fiscal = json_encode($controller->company($request),JSON_THROW_ON_ERROR);
            self::assertDoesNotMatchRegularExpression('/private_key|password|token|certificate|logo|secret|credential|customers/i',$fiscal);
            $request->setUserResolver(fn () => (object)['id'=>$input['user_id'],'establishment_id'=>null]);
            try {
                DirectoryController::source('documents',$request);
                self::fail('Faltó la verificación de sucursal.');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
                self::assertSame(403,$e->getStatusCode());
            }
            $request->setUserResolver(fn () => (object)['id'=>$input['user_id'], 'establishment_id'=>$input['establishment_id']]);
            foreach (DirectoryController::RESOURCES as $key => [$table, $fields]) {
                [$query, $columns] = DirectoryController::source($key, $request);
                self::assertSame($db, $query->getConnection(), $key);
                if ((DirectoryController::RESOURCES[$key][2] ?? null) !== 'optional') self::assertSame($table, $query->from, $key);
                self::assertSame(explode(' ', $fields), $columns);
                self::assertDoesNotMatchRegularExpression('/password|api_token|private_key|certificate|secret|pin_hash|url|filename|calculation_snapshot/', $fields);
                try {
                    $query->orderBy('id')->limit(2)->get($columns);
                } catch (\Illuminate\Database\QueryException $error) {
                    $invalid[$key] = strtok($error->getMessage(), "\n");
                }
            }
            foreach (\App\Http\Controllers\Tenant\Api\V1\CommercialController::COLUMNS as $name=>$fields) {
                try {
                    $db->table($name)->limit(1)->get(explode(' ',$fields));
                } catch (\Illuminate\Database\QueryException $error) {
                    $invalid[$name] = strtok($error->getMessage(),"\n");
                }
            }
            foreach (\App\Services\Integration\ReportSource::REPORTS as $name=>$permission) {
                $job = (object)['date_start'=>'2026-01-01','date_end'=>'2026-01-31','report'=>$name];
                $job->establishment_id = $input['establishment_id'];
                $job->user_id = $input['user_id'];
                $stream = tmpfile();
                try {
                    \App\Services\Integration\ReportSource::write($job,$stream);
                    self::assertGreaterThan(0,ftell($stream),$name);
                    rewind($stream);
                    if (str_ends_with($name,'-documents')) {
                        self::assertSame("PK\x03\x04",fread($stream,4));
                    } else {
                        self::assertNotEmpty(fgetcsv($stream,0,',','"',''));
                    }
                } catch (\Throwable $error) {
                    $invalid[$name] = strtok($error->getMessage(),"\n");
                } finally {
                    fclose($stream);
                }
            }
            self::assertSame([], $invalid);
            $ticket = (string)\Illuminate\Support\Str::uuid();
            $path = \App\Services\Integration\GenerateExport::file('empresa-uno',$ticket);
            self::assertNotSame($path,\App\Services\Integration\GenerateExport::file('empresa-dos',$ticket));
            self::assertNotContains('empresa-uno',explode('/',$path));
            $forged = false;
            try {
                \App\Services\Integration\GenerateExport::file('empresa-uno','../secrets');
            } catch (\InvalidArgumentException $e) {
                $forged = true;
            }
            self::assertTrue($forged);
            $filter = Request::create('http://example.test/api/v1/reports/documents','GET',[
                'user_id'=>1,'establishment_id'=>1,'date_start'=>'2026-01-01','date_end'=>'2026-01-31',
            ]);
            $filter->setUserResolver($request->getUserResolver());
            try {
                $controller->report($filter);
                self::fail('El reporte aceptó filtros del propietario.');
            } catch (\Illuminate\Validation\ValidationException $error) {
                self::assertArrayHasKey('fields',$error->errors());
            }
            [$users,$columns] = DirectoryController::source('users', $request);
            self::assertNotEmpty($users->get($columns));
            $request->setUserResolver(fn () => (object)['id'=>$input['user_id'], 'establishment_id'=>2147483646]);
            [$others] = DirectoryController::source('users', $request);
            self::assertFalse($others->where('id',$input['user_id'])->exists());
        } finally {
            $fixture->stop();
        }
    }
}
