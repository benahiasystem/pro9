<?php
/** Exercise SAB's actual Hyn dispatcher only for this private fake fixture. */
require dirname(__DIR__, 3) . '/vendor/autoload.php';
$app = require dirname(__DIR__, 3) . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\{Artisan, DB};
use Modules\Accounting\Domain\CompanyContext;
use Modules\Accounting\Models\{Company, ReconciliationSchedulePartition as Part};
use Modules\Accounting\Services\{ReconciliationScheduleExecutor, ReconciliationScheduleHistory};
use Modules\Accounting\Support\TenantDB;

try {
    if (!app()->environment('testing') || !config('accounting.isolated_tests') || getenv('ACCOUNTING_FIXTURE_LOCKED') !== '1') { throw new RuntimeException('Se requiere la fixture aislada y su bloqueo.'); }
    $host = Hyn\Tenancy\Models\Hostname::with('website')->where('fqdn', 'contabilidad.localhost')->firstOrFail();
    $environment = app(Hyn\Tenancy\Environment::class); $environment->hostname($host); $environment->tenant($host->website);
    $db = DB::connection('tenant');
    if ($db->getConfig('host') !== 'accounting-db' || $db->getDatabaseName() !== 'tenancy_bbc') { throw new RuntimeException('El destino no es la copia privada autorizada.'); }
    $root = dirname(__DIR__, 3) . '/.accounting-isolated'; $fixture = json_decode(file_get_contents($root . '/reconciliation-fixture.json'), true, 512, JSON_THROW_ON_ERROR);
    $book = Company::withoutGlobalScopes()->findOrFail($fixture['company_id']);
    $actor = App\Models\Tenant\User::without('establishment')->findOrFail(3);
    if (!str_starts_with($book->name, 'Conciliación ficticia ') || !str_ends_with($actor->email, '.invalid') || !$db->table('documents')->where('id', $fixture['sales']['received']['native_id'])->where('external_id', $fixture['sales']['received']['external_id'])->where('unique_filename', 'like', 'ficticio-reconciliation-%')->exists()) { throw new RuntimeException('Solo se usa el libro y el origen ficticios de esta suite.'); }
    $context = app(CompanyContext::class); $engine = app(ReconciliationScheduleExecutor::class); $mode = $argv[1] ?? 'process';
    $counts = fn() => array_map(fn($table) => DB::connection('tenant')->table($table)->where('organization_id', $book->organization_id)->where('company_id', $book->id)->count(), ['accounting_journal_entries', 'accounting_source_documents', 'accounting_source_versions']);
    $before = $counts();
    if (in_array($mode, ['accountant-only', 'restore-roles'], true)) {
        $db->table('accounting_memberships')->where('company_id', $book->id)->where('user_id', 3)->update(['roles' => json_encode($mode === 'accountant-only' ? ['accountant'] : ['admin', 'accountant']), 'version' => $db->raw('version + 1')]);
        $result = ['state' => 'roles_updated'];
    } elseif (in_array($mode, ['plan-only', 'claim-only', 'complete-claim'], true)) {
        $context->set($book);
        try {
            if ($mode === 'plan-only') { $result = ['state' => 'planned', 'days' => count($engine->plan(1))]; }
            elseif ($mode === 'claim-only') {
                $grant = TenantDB::readSnapshot(fn() => app(ReconciliationScheduleHistory::class)->head()['configuration']);
                $part = Part::where('authorization_id', $grant->id)->orderBy('id')->firstOrFail();
                $claim = $engine->claim($part->id); if (!$claim) { throw new RuntimeException('No se reservó el intervalo ficticio.'); }
                $file = $root . '/schedule-execution-claim.json'; file_put_contents($file, json_encode(['company_id' => $book->id, 'claim' => $claim], JSON_THROW_ON_ERROR)); chmod($file, 0600);
                $result = ['state' => 'claimed'];
            } else {
                $stored = json_decode(file_get_contents($root . '/schedule-execution-claim.json'), true, 512, JSON_THROW_ON_ERROR);
                if ($stored['company_id'] !== $book->id) { throw new RuntimeException('El intento es de otra fixture.'); }
                $done = $engine->execute($stored['claim']); $result = ['state' => $done['status']];
            }
        } finally { $context->clear(); }
    } elseif (in_array($mode, ['process', 'disabled', 'bad-retry', 'automatic-retry', 'manual-retry'], true)) {
        // Only this short-lived PHP process enables automatic dispatch. Do not
        // run the native global scheduler or install a host cron in this clone.
        config(['accounting.reconciliation_schedule.enabled' => $mode !== 'disabled']);
        $options = ['company=' . $book->id, 'limit=1', 'parts=1', 'automatic=' . ($mode === 'manual-retry' ? '0' : '1')];
        if (in_array($mode, ['bad-retry', 'automatic-retry', 'manual-retry'], true)) { $options[] = 'retry-failed=' . ($mode === 'bad-retry' ? 'false' : '1'); }
        $exit = Artisan::call('tenancy:run', ['run' => 'accounting:reconciliation-schedules', '--tenant' => [$host->website_id], '--option' => $options]);
        $lines = array_values(array_filter(explode("\n", trim(Artisan::output())), fn($line) => str_starts_with($line, '{')));
        $result = json_decode($lines[count($lines) - 1] ?? '', true, 512, JSON_THROW_ON_ERROR);
        // Hyn does not propagate child exit codes. Assert the actual structured
        // child outcome and persistent effects in the browser acceptance suite.
        $result['hyn_wrapper_exit'] = $exit;
    } else { throw new RuntimeException('Modo de fixture no autorizado.'); }
    if ($counts() !== $before) { throw new RuntimeException('Una captura no debe modificar comprobantes ni versiones recibidas.'); }
    try { $context->company(); throw new RuntimeException('El comando dejó un libro activo en el proceso.'); }
    catch (LogicException $expected) { /* Context deliberately cleared. */ }
    echo json_encode(['mode' => $mode, 'result' => $result, 'financial_effects_unchanged' => true], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . "\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error instanceof Illuminate\Database\QueryException ? "La copia aislada rechazó la comprobación de programación.\n" : "No se completó la comprobación aislada de programación: " . $error->getMessage() . "\n"); exit(1);
}
