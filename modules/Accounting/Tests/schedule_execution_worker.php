<?php

/** A child of the isolated PHPUnit process; never bootstrap/reset a schema. */
require dirname(__DIR__, 3) . '/vendor/autoload.php';

use Illuminate\Foundation\Application;
use Illuminate\Config\Repository;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\{DateFactory, Facades\Facade, Facades\Date};
use Modules\Accounting\Domain\{CompanyContext, ApiProblem};
use Modules\Accounting\Models\Company;
use Modules\Accounting\Services\ReconciliationService;
use Modules\Accounting\Support\TenantDB as DB;

try {
    $database = getenv('SAB_ACCOUNTING_WORKER_DATABASE');
    $run = getenv('SAB_POSTGRES_RUN_ID');
    if (getenv('SAB_POSTGRES_TESTS') !== '1' || !is_string($run)
        || !preg_match(\Tests\Support\PostgresTestEnvironment::RUN_ID_PATTERN, $run)
        || !is_string($database) || !preg_match('/^sab_fiscal_test_[a-f0-9]{12}$/D', $database)) {
        throw new RuntimeException('ISOLATED_WORKER_REQUIRED');
    }
    $inputPath = $argv[1] ?? ''; $directory = realpath(dirname($inputPath)); $tmp = realpath(sys_get_temp_dir());
    if (!$directory || !$tmp || !str_starts_with($directory, $tmp . '/accounting-schedule-worker-') || !is_file($inputPath)) { throw new RuntimeException('ISOLATED_WORKER_INPUT_REQUIRED'); }
    $input = json_decode(file_get_contents($inputPath), true, 512, JSON_THROW_ON_ERROR);
    if (!in_array($input['mode'] ?? '', ['before_capture', 'before_commit', 'after_commit'], true)) { throw new RuntimeException('ISOLATED_WORKER_MODE'); }
    date_default_timezone_set('America/Caracas'); $app = new Application(dirname(__DIR__, 3));
    $app->instance('config', new Repository(['app' => ['env' => 'testing', 'timezone' => 'America/Caracas'], 'accounting' => ['demo' => true], 'database' => ['default' => 'tenant']]));
    $app->instance('date', new DateFactory()); $events = new Dispatcher($app); $app->instance('events', $events);
    $translator = new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader(), 'es'); $app->instance('translator', $translator); $app->instance('validator', new \Illuminate\Validation\Factory($translator, $app));
    $connection = \Tests\Support\PostgresTestEnvironment::connection();
    $connection['database'] = $database;
    $manager = new Manager($app);
    $manager->addConnection($connection, 'tenant');
    $manager->getDatabaseManager()->setDefaultConnection('tenant'); $manager->setEventDispatcher($events); $manager->setAsGlobal(); $manager->bootEloquent(); $app->instance('db', $manager->getDatabaseManager());
    $app->instance(\App\Tenancy\Database\Connection::class, new class extends \App\Tenancy\Database\Connection { public function __construct() {} public function tenantName(): string { return 'tenant'; } });
    $app->singleton(CompanyContext::class, fn() => new CompanyContext()); Facade::clearResolvedInstances(); Facade::setFacadeApplication($app);
    $db = $manager->getConnection('tenant');
    \Tests\Support\PostgresTestEnvironment::assertServer($db);
    if ($db->selectOne('SELECT current_database() AS name')->name !== $database) {
        throw new RuntimeException('ISOLATED_DATABASE_REQUIRED');
    }
    $db->setTransactionManager(new \Illuminate\Database\DatabaseTransactionsManager());
    $book = Company::findOrFail($input['company_id']);
    if ($book->name !== 'Empresa A de prueba' || $book->organization_id !== $input['organization_id']) { throw new RuntimeException('ISOLATED_BOOK_REQUIRED'); }
    app(CompanyContext::class)->set($book); Date::setTestNow(\Carbon\CarbonImmutable::parse($input['now']));
    $wait = function (string $marker) use ($directory, $inputPath) {
        echo $marker, PHP_EOL; fflush(STDOUT); $until = microtime(true) + 25;
        while (!is_file($directory . '/continue')) { if (microtime(true) >= $until) { throw new RuntimeException('ISOLATED_BARRIER_TIMEOUT'); } usleep(20000); }
        $latest = json_decode(file_get_contents($inputPath), true, 512, JSON_THROW_ON_ERROR); Date::setTestNow(\Carbon\CarbonImmutable::parse($latest['now']));
    };
    if ($input['mode'] === 'before_capture') { $wait('READY_BEFORE_CAPTURE'); }
    if ($input['mode'] === 'before_commit') {
        $armed = true;
        DB::listen(function ($event) use (&$armed, $wait) { if ($armed && str_starts_with(strtolower($event->sql), 'insert into ') && str_contains($event->sql, 'accounting_reconciliation_tasks')) { $armed = false; $wait('READY_BEFORE_COMMIT'); } });
    }
    $receipt = app(ReconciliationService::class)->captureScheduled($input['claim']);
    if ($input['mode'] === 'after_commit') { $wait('READY_AFTER_COMMIT'); }
    echo json_encode(['status' => 'confirmed', 'run_id' => $receipt['run_id']]), PHP_EOL;
} catch (Throwable $error) {
    echo json_encode(['status' => 'blocked', 'code' => $error instanceof ApiProblem ? $error->errorCode : 'ISOLATED_WORKER_FAILED', 'type' => get_class($error)]), PHP_EOL;
    exit(2);
} finally { if (isset($app) && $app->bound(CompanyContext::class)) { $app->make(CompanyContext::class)->clear(); } }
