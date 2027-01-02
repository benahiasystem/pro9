<?php
// ########## INICIO CAMBIO POSTGRESQL 17
/** Host entrypoint: PHP needs neither PDO PostgreSQL nor access to any real .env database. */
declare(strict_types=1);
$root=dirname(__DIR__);chdir($root);
if (is_file($root.'/.env') || is_file($root.'/bootstrap/cache/config.php')) {
    throw new LogicException('El arnés PG19 requiere un worktree sin entorno ni configuración almacenada.');
}
require __DIR__.'/postgresql_source_manifest.php';
require __DIR__.'/postgresql_junit.php';
$source=postgresqlSourceManifest($root);
$arguments=array_slice($argv,1);$suite='all';$phpunit=[];$skipBuild=false;$deferPosPerformance=false;$vesInvoicesOnly=false;$vesDocumentsOnly=false;$withoutAccounting=false;
$pilot = null;
while ($arguments) {
    $argument=array_shift($arguments);
    if (preg_match('/^--pilot-seconds=([1-9][0-9]{0,3})$/D',$argument,$matches)) {
        $pilot = (int)$matches[1];
        continue;
    }
    if ($argument==='--') {$phpunit=$arguments;break;}
    if ($argument==='--without-pos-performance' || $argument==='--without-performance') {$deferPosPerformance=true;continue;}
    if ($argument==='--reuse-reference') {continue;} // Compatibility: the PostgreSQL reference is always reused.
    if ($argument==='--ves-invoices-only') {$vesInvoicesOnly=true;$deferPosPerformance=true;continue;}
    if ($argument==='--ves-documents-only') {$vesDocumentsOnly=$vesInvoicesOnly=true;continue;}
    if ($argument==='--without-accounting') {$withoutAccounting=true;continue;}
    if ($argument==='--skip-build') {$skipBuild=true;continue;}
    if (str_starts_with($argument,'--suite=')) {$suite=substr($argument,8);continue;}
    fwrite(STDERR,'Argumento no válido: '.$argument.PHP_EOL);exit(2);
}
if ($pilot !== null && ($pilot < 10 || $pilot > 3600 || $suite !== 'all' || $phpunit || $deferPosPerformance)) exit(2);
if (!in_array($suite,['install','concurrency','http','backup','performance','accounting','reference','all'],true)) exit(2);
if ($deferPosPerformance && (!in_array($suite, ['all','performance'], true) || $phpunit)) {
    fwrite(STDERR, "El aplazamiento POS se admite en la batería completa o de rendimiento.\n");
    exit(2);
}
if (($vesInvoicesOnly || $withoutAccounting) && ($suite!=='all' || $phpunit)) {
    fwrite(STDERR, "La selección fiscal se aplica al inventario de la batería completa.\n");
    exit(2);
}
$currencyPolicy=$vesInvoicesOnly
    ? json_decode(file_get_contents($root.'/tests/Infrastructure/postgresql_ves_invoice_scope.json'),true,512,JSON_THROW_ON_ERROR)
    : null;
if ($vesDocumentsOnly) {
    $additionalPolicy = json_decode(file_get_contents($root.'/tests/Infrastructure/postgresql_ves_document_scope.json'), true, 512, JSON_THROW_ON_ERROR);
    $currencyPolicy['php_excluded'] = array_unique(array_merge($currencyPolicy['php_excluded'], $additionalPolicy['php_excluded']));
}
$referenceName = 'referencia_rendimiento_postgresql.json';
if (!$phpunit && in_array($suite, ['all', 'performance'], true)) {
    $evidence = $root.'/tests/Fixtures/PostgreSQL/';
    $inputs = [$referenceName];
    if ($suite === 'all') {
        $inputs = array_merge($inputs, ['casts_exactos_efectivos.json', 'esquema.json']);
    }
    $missing = array_values(array_filter($inputs, static fn ($name) => !is_file($evidence.$name)));
    if ($missing) {
        fwrite(STDERR, 'Insumos obligatorios ausentes: '.implode(', ', $missing).PHP_EOL);
        exit(2);
    }
}
if ($suite === 'reference' && ($phpunit || $source['revision'] !== '9d7d61dea246d8bb2905c46a636cbd63c7336d8b')) {
    fwrite(STDERR, "Capture la referencia en el commit de Tenancy 2 9d7d61de.\n");
    exit(2);
}
$runId='sab-pgtest-'.bin2hex(random_bytes(6));
$cache=dirname($root).'/.sab19-tests/'.$runId;
if (is_link(dirname($cache)) || !mkdir($cache,0700,true)) throw new RuntimeException('Ruta temporal ocupada o ajena.');
foreach (['data','storage/framework/cache/data','storage/framework/views','storage/framework/sessions','storage/logs','storage/app','bootstrap-cache'] as $directory) if (!mkdir($cache.'/'.$directory,0700,true) && !is_dir($cache.'/'.$directory)) throw new RuntimeException('No se pudo preparar la ejecución temporal.');
$environment=getenv();
foreach (array_keys($environment) as $key) {
    if (preg_match('/^(?:COMPOSE_|DOCKER_|PG|DB_|REDIS_|SAB_POSTGRES_)/', $key)) {
        unset($environment[$key]);
        putenv($key);
    }
}
$environment['DOCKER_HOST']='unix:///var/run/docker.sock';$environment['SAB_POSTGRES_RUN_ID']=$runId;$environment['SAB_POSTGRES_PASSWORD']=bin2hex(random_bytes(24));
$environment['SAB_POSTGRES_INITIAL_PASSWORD']=bin2hex(random_bytes(32));
$environment['SAB_POSTGRES_DATA']=$cache.'/data';$environment['SAB_TEST_STORAGE']=$cache.'/storage';$environment['SAB_TEST_BOOTSTRAP_CACHE']=$cache.'/bootstrap-cache';
$environment['SAB_POSTGRES_AV_DEFINITIONS']=$cache.'/scanner-signatures';
if ($withoutAccounting) $environment['SAB_FISCAL_EXCLUDE_ACCOUNTING']='1';
if ($vesDocumentsOnly) $environment['SAB_TEST_DOCUMENTS_VES_ONLY']='1';
if ($vesInvoicesOnly) {
    $environment['SAB_HTTP_ACCEPTANCE_VES_ONLY']='1';
    $environment['SAB_TEST_INVOICES_VES_ONLY']='1';
}
$excludedGroups = ['browser-fixture', 'accounting-attachments'];
$compose=['docker','--host','unix:///var/run/docker.sock','compose','--env-file','/dev/null','--project-name',$runId,'--file',$root.'/docker-compose.postgresql.test.yml'];
if ($pilot !== null) {
    $suite='pilot';
    $environment['SAB_TEST_CLI_PROFILE']=':/var/www/sab/docker/benchmark';
    array_push($compose,'--file',$root.'/docker/benchmark/pilot.yml');
}
$report=$root.'/informes/evidencias/postgresql_19_implementacion/resultados';if (!is_dir($report)) mkdir($report,0755,true);
file_put_contents($report.'/'.$runId.'-fuentes.json',json_encode($source,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL);
function command(array $command,array $environment,?string $output=null): int {
    // Preserve the host's inherited environment exactly. Reconstructing it from
    // getenv() drops empty GIT_CONFIG_VALUE_n entries and makes every Git-based
    // source fingerprint fail inside this harness. Apply only this runner's
    // overrides for the duration of the child process, then restore them.
    $restore=[];
    foreach ($environment as $name=>$value) {
        $current=getenv($name);
        if ($current===$value) continue;
        $restore[$name]=$current;
        putenv($name.'='.$value);
    }
    try {
        $process=proc_open($command,[0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) throw new RuntimeException('No se pudo ejecutar el proceso de pruebas.');
        $target=$output ? fopen($output,'w') : STDOUT;
        stream_set_blocking($pipes[1],false);stream_set_blocking($pipes[2],false);
        while (!feof($pipes[1]) || !feof($pipes[2])) {
            $read=[];foreach ([1,2] as $index) if (!feof($pipes[$index])) $read[]=$pipes[$index];
            if (!$read) break;$write=$except=null;
            if (@stream_select($read,$write,$except,1)===false) {
                $message=error_get_last()['message'] ?? 'No se pudo leer la salida del proceso.';
                if (str_contains($message,'Interrupted system call')) continue;
                throw new RuntimeException($message);
            }
            foreach ($read as $stream) { $bytes=stream_get_contents($stream);if ($bytes!=='') fwrite($stream===$pipes[1] ? $target : STDERR,$bytes); }
        }
        fclose($pipes[1]);fclose($pipes[2]);if ($output) fclose($target);
        return proc_close($process);
    } finally {
        foreach ($restore as $name=>$value) {
            if ($value===false) putenv($name);
            else putenv($name.'='.$value);
        }
    }
}
$cleaned=false;$started=false;$cleanupOk=true;
$cleanup=static function () use (&$cleaned,&$started,&$cleanupOk,$compose,$environment,$cache): bool {
    if ($cleaned) return $cleanupOk;$cleaned=true;
    if ($started && command(array_merge($compose,['down','--volumes','--remove-orphans','--timeout','10']),$environment)!==0) $cleanupOk=false;
    // The database directory is owned by PostgreSQL inside the private test mount.
    if (command(['docker','run','--rm','--network=none','--entrypoint','sh','-v',$cache.':/sab_test_cleanup','postgres:19-bookworm@sha256:4883da92f5782327992f60b6ce96c4f20040c73bad8486cf8c40f9ed4c0b578b','-c','find /sab_test_cleanup -mindepth 1 -delete'],$environment)!==0) $cleanupOk=false;
    if (!@rmdir($cache)) $cleanupOk=false;return $cleanupOk;
};
register_shutdown_function($cleanup);
if (function_exists('pcntl_async_signals')) {pcntl_async_signals(true);foreach ([SIGINT,SIGTERM] as $signal) pcntl_signal($signal,static function () use ($cleanup): void {$cleanup();exit(130);});}
$serverVersion=null;$code=1;$checks=[];$failure=null;$phases=[];
try {
    if (!$skipBuild && command(array_merge($compose,['build','php']),$environment)!==0) throw new RuntimeException('Falló la construcción PHP.');
    $started=true;
    if (command(array_merge($compose,['up','--detach','--wait','--wait-timeout','180','postgres',...($pilot ? ['pilot-cache','pilot-sessions','pilot-jobs'] : [])]),$environment)!==0) {command(array_merge($compose,['logs','--tail=15','postgres']),$environment);throw new RuntimeException('PostgreSQL temporal no llegó a estar disponible.');}
    $versionFile = $cache.'/server-version';
    if (command(array_merge($compose,['exec','-T','postgres','psql','-XAtw','-U','supabase_admin','-d','postgres','-c',
        "SELECT current_setting('server_version_num') WHERE current_setting('sab.test_run') = '".$runId."'"]),$environment,$versionFile)!==0
        || !preg_match('/^19([0-9]{4})$/D', trim(file_get_contents($versionFile)), $parts)) {
        throw new RuntimeException('Servidor temporal o versión incorrectos.');
    }
    $serverVersion='19.'.(int)$parts[1];
    $runtime=array_merge($compose,['run','--rm','--no-deps','php','php','-d','memory_limit=768M']);
    $filters=['install'=>'PostgresImplementationTest|FiscalEmissionSchemaTest::test_fresh|FiscalEmissionSchemaTest::test_central','concurrency'=>'Concurrency|concurrent|parallel','http'=>'ExactHttpAcceptanceTest','backup'=>'PostgresImplementationTest|fixture_snapshot','performance'=>'PostgresPerformanceTest','accounting'=>postgresqlFunctionalFilters()['accounting']];
    $tests=['vendor/bin/phpunit','--exclude-group',implode(',', $excludedGroups),'--printer','Tests\Support\FiscalProgressPrinter'];
    $junitDirectory='/var/www/sab/informes/evidencias/postgresql_19_implementacion/resultados/';
    if ($pilot !== null) {
        $destination = $report.'/'.$runId.'-pilot.json';
        $code = command(array_merge($runtime, ['tests/Support/benchmark_postgresql_tenants.php','--pilot='.$pilot]),$environment,$destination);
        if ($code === 0) {
            $outcome = json_decode(file_get_contents($destination),true,512,JSON_THROW_ON_ERROR);
            foreach ($outcome as $member=>$trial) {
                $summary = $trial['cases'][10000]['pilot'];
                unset($summary['resources'],$summary['pg_samples'],$summary['windows'],$summary['batches']);
                echo 'Empresa '.$member.' '.json_encode($summary,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR).PHP_EOL;
            }
        }
    } elseif ($suite === 'reference') {
        $measurements = [
            'single' => ['benchmark_postgresql_http.php', 'http_documents', 'sales_report'],
            'pos' => ['benchmark_postgresql_http.php', 'pos_catalog'],
            'tenants' => ['benchmark_postgresql_tenants.php'],
        ];
        $baseline = [];
        foreach ($measurements as $label => $arguments) {
            $arguments[0] = 'tests/Support/'.$arguments[0];
            $file = $report.'/'.$runId.'-referencia-'.$label.'.json';
            echo 'Capturando PostgreSQL con Tenancy 2: '.$label.PHP_EOL;
            if (command(array_merge($runtime, $arguments), $environment, $file) !== 0) {
                throw new RuntimeException('Falló la referencia PostgreSQL: '.$label);
            }
            $baseline[$label] = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        }
        foreach ([$baseline['single'], $baseline['pos'], ...array_values($baseline['tenants'])] as $sample) {
            if (($sample['engine'] ?? null) !== 'pgsql' || array_keys($sample['cases'] ?? []) !== [1000, 10000]) {
                throw new RuntimeException('La referencia PostgreSQL está incompleta.');
            }
        }
        $baseline += ['baseline_revision'=>$source['revision'], 'source_sha256'=>$source['sha256'],
            'php_version'=>$baseline['single']['php_version'], 'temporary_only'=>true, 'cpu_limit'=>2,
            'server_memory_bytes'=>805306368, 'php_memory_bytes'=>1610612736, 'captured_at'=>date(DATE_ATOM)];
        $destination = $report.'/'.$runId.'-'.$referenceName;
        file_put_contents($destination, json_encode($baseline, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
        echo 'Referencia PostgreSQL: '.$destination.PHP_EOL;
        $code=0;
    } elseif (in_array($suite, ['all','performance'], true) && !$phpunit) {
        $discovery=$runId.'-discovery.xml';
        if (command(array_merge($runtime,['vendor/bin/phpunit','--list-tests-xml',$junitDirectory.$discovery]),$environment)!==0) {
            throw new RuntimeException('No se pudo descubrir la suite completa de PHPUnit.');
        }
        // PHPUnit's listing ignores group filters; apply exactly the original exclusions here.
        $expectedAll=postgresqlTestInventory($report.'/'.$discovery,$excludedGroups);
        $functionalExcludedGroups = [...$excludedGroups, 'postgres-performance'];
        $discoveredFunctional=postgresqlTestInventory($report.'/'.$discovery,$functionalExcludedGroups);
        $expectedFunctional=$discoveredFunctional;
        // Measure against a fresh PostgreSQL before the functional suite creates tenants.
        $deferred=[];
        if ($deferPosPerformance) {
            $policy=postgresqlDeferPosPerformance($expectedAll,$expectedFunctional);
            $expectedAll=$policy['mandatory'];
            $deferred=array_keys($policy['deferred']);
        }
        $currencyExcluded=[];
        if ($currencyPolicy) {
            $selection=postgresqlVesTestSelection($expectedFunctional,$currencyPolicy['php_excluded']);
            $expectedFunctional=$selection['included'];
            $mixedPayment='Tests\Unit\FiscalEmissionSchemaTest::test_ves_invoice_uses_bcv_rate_for_mixed_cash_and_keeps_fiscal_totals_in_ves';
            if (!isset($expectedFunctional[$mixedPayment])) throw new RuntimeException('La aceptación debe conservar la factura VES con cobro mixto a tasa BCV.');
            $currencyExcluded=$selection['excluded'];
            $expectedAll=array_diff_key($expectedAll,$currencyExcluded);
            $adapted=array_keys($currencyPolicy['php_adapted']);
            if (array_diff($adapted,array_keys($expectedFunctional))) throw new RuntimeException('Falta una prueba adaptada a facturas en VES.');
            $phases[$vesDocumentsOnly ? 'document_currency_scope' : 'invoice_currency_scope']=['currency'=>'VES','php_excluded'=>array_keys($currencyExcluded),
                'php_adapted'=>$currencyPolicy['php_adapted'],'javascript_excluded'=>$currencyPolicy['javascript_excluded'],
                'javascript_adapted'=>$currencyPolicy['javascript_adapted']];
        }
        $accountingExcluded = [];
        if ($withoutAccounting) {
            $accountingExcluded = postgresqlAccountingCases($expectedFunctional + $currencyExcluded);
            if (!$accountingExcluded) throw new RuntimeException('No se encontraron casos de Contabilidad para excluir.');
            $expectedFunctional = array_diff_key($expectedFunctional, $accountingExcluded);
            $expectedAll = array_diff_key($expectedAll, $accountingExcluded);
            $phases['accounting_scope'] = ['modules_loaded'=>true, 'php_excluded'=>array_keys($accountingExcluded)];
        }
        $functionalFilters = [];
        if ($suite === 'all') {
            $selected = [];
            foreach (postgresqlFunctionalFilters() as $label => $filter) {
                if ($withoutAccounting && $label === 'accounting') continue;
                $pattern = postgresqlExcludeCases($filter, $currencyExcluded + $accountingExcluded);
                $matches = array_filter($discoveredFunctional, static fn (string $id): bool => preg_match($pattern, $id) === 1, ARRAY_FILTER_USE_KEY);
                if (!$matches || array_intersect_key($selected, $matches)) {
                    throw new RuntimeException('La selección de PHPUnit está vacía o contiene duplicados en la fase '.$label.'.');
                }
                $selected += $matches;
                $functionalFilters[$label] = $pattern;
            }
            if (array_diff_key($expectedFunctional, $selected) || array_diff_key($selected, $expectedFunctional)) {
                throw new RuntimeException('Los filtros de PHPUnit no reproducen el inventario funcional.');
            }
        }
        $expectedPerformance=array_diff_key($expectedAll, $expectedFunctional);
        $performanceFile=$runId.'-performance.xml';
        $performanceExcludedGroups = $deferPosPerformance ? [...$excludedGroups, 'postgres-performance-pos'] : $excludedGroups;
        $performance=['vendor/bin/phpunit','--exclude-group', implode(',', $performanceExcludedGroups),
            '--printer','Tests\Support\FiscalProgressPrinter','--filter',$filters['performance'],'--log-junit',$junitDirectory.$performanceFile];
        $performanceCode=command(array_merge($runtime,$performance),$environment);
        $phases['performance']=['exit_code'=>$performanceCode,'junit'=>$performanceFile,'executed'=>true,
            'required_cases'=>array_keys($expectedPerformance),'deferred_cases'=>$deferred,
            'reference_mode'=>'postgresql_tenancy2_baseline'];
        $acceptanceReports=['performance'=>$report.'/'.$performanceFile];
        $functionalCode=0;
        if ($suite==='all') {
            $functionalReports=[];$functionalPhases=[];
            $phases['functional']=['exit_code'=>1,'junit'=>$runId.'-functional.xml','state'=>'incomplete',
                'subphases'=>[],'discovered_tests'=>count($expectedFunctional)];
            foreach ($functionalFilters as $label=>$filter) {
                $filename=$runId.'-functional-'.$label.'.xml';
                $functional=['vendor/bin/phpunit','--exclude-group',implode(',', $functionalExcludedGroups),'--printer','Tests\Support\FiscalProgressPrinter',
                    '--filter',$filter,'--log-junit',$junitDirectory.$filename];
                $phaseCode=command(array_merge($runtime,$functional),$environment);
                $functionalPhases[$label]=['exit_code'=>$phaseCode,'junit'=>$filename];
                $phases['functional']['subphases']=$functionalPhases;
                $functionalReports[$label]=$report.'/'.$filename;
                if ($phaseCode!==0) $functionalCode=1;
            }
            $functionalCounts=postgresqlMergeJunit($functionalReports,$report.'/'.$runId.'-functional.xml',$expectedFunctional);
            $phases['functional']=['exit_code'=>$functionalCode,'junit'=>$runId.'-functional.xml','state'=>'complete','subphases'=>$functionalPhases,
                'discovered_tests'=>count($expectedFunctional),'executed_tests'=>$functionalCounts['tests'],
                'inventory_sha256'=>hash('sha256',json_encode(array_keys($expectedFunctional),JSON_THROW_ON_ERROR))];
            $acceptanceReports['functional']=$report.'/'.$runId.'-functional.xml';
        }
        if ($suite==='performance') $expectedAll=$expectedPerformance;
        $counts=postgresqlMergeJunit($acceptanceReports,$report.'/'.$runId.'.xml',$expectedAll);
        $code=($performanceCode===0 && $functionalCode===0 && $counts['failures']===0 && $counts['errors']===0 && $counts['warnings']===0) ? 0 : 1;
    } else {
        if ($suite!=='all') array_push($tests,'--filter',$filters[$suite]);
        if (!$phpunit) array_push($tests,'--log-junit',$junitDirectory.$runId.'.xml');
        $code=command(array_merge($runtime,$tests,$phpunit),$environment);
    }
    if (!$phpunit && $suite !== 'reference' && !$pilot) {
        $junit=$report.'/'.$runId.'.xml';
        if (!is_file($junit)) {$code=1;fwrite(STDERR,"Falta el informe de las pruebas obligatorias.\n");}
        else {
            $xml=file_get_contents($junit);
            if (!preg_match('/<testsuite[^>]*tests="([1-9][0-9]*)"/',$xml) || preg_match('/<skipped(?:\s|\/|>)/',$xml)) {$code=1;fwrite(STDERR,"La suite está vacía o contiene pruebas omitidas.\n");}
        }
    }
    if (!$phpunit && $suite==='all') {
        $commands=['sql'=>['php','scripts/audit_postgresql.php'],'sintaxis'=>array_merge($runtime,['scripts/lint_postgresql.php']),
            'javascript'=>array_merge(['node','--test'],glob('tests/js/*.test.cjs')),
            'navegador'=>['python3','scripts/verify_storefront_bundle.py','--output',$report.'/'.$runId.'-navegador.json'],
            'dashboard-navegador'=>['python3','scripts/verify_dashboard_bundle.py','--fixture',$report.'/'.$runId.'-dashboard-fixture.json',
                '--output',$report.'/'.$runId.'-dashboard-navegador.json'],
            'facturacion-navegador'=>['python3','scripts/verify_invoice_decimal_bundle.py','--output',$report.'/'.$runId.'-facturacion-navegador.json'],
            'exactitud-facturacion-php'=>['php','scripts/audit_exact_calculations.php','--check','--scope=billing'],
            'exactitud-facturacion-javascript'=>['node','scripts/audit_exact_calculations.cjs','--check','--scope=billing'],
            'diff'=>['git','diff','--check'],'diff-index'=>['git','diff','--cached','--check']];
        if ($currencyPolicy) {
            $commands['facturacion-navegador'][]='--ves-invoices-only';
            $javascriptFiles=glob('tests/js/*.test.cjs');
            $split=$currencyPolicy['javascript_excluded'];
            if (array_diff(array_keys($split),$javascriptFiles)) throw new RuntimeException('La selección JavaScript contiene archivos sin pruebas.');
            $commands['javascript']=array_merge(['node','--test'],array_values(array_diff($javascriptFiles,array_keys($split))));
            foreach ($split as $file=>$titles) {
                $pattern='^(?:'.implode('|',array_map(static fn (string $title): string => preg_quote($title,'/'),$titles)).')$';
                $commands['javascript-'.basename($file,'.test.cjs')]=['node','--test','--test-skip-pattern='.$pattern,$file];
            }
        }
        foreach ($commands as $label=>$check) {
            $output=$report.'/'.$runId.'-'.$label.'.log';
            $checks[$label]=['exit_code'=>command($check,$environment,$output),'log'=>basename($output)];
            if ($currencyPolicy && ($label==='javascript' || str_starts_with($label,'javascript-'))) {
                $tap=file_get_contents($output);
                if (!preg_match('/^# pass [1-9][0-9]*$/m',$tap)) $checks[$label]['exit_code']=1;
                if ($label!=='javascript') {
                    foreach ($split[$check[array_key_last($check)]] as $title) {
                        if (preg_match('/^(?:not )?ok [0-9]+ - '.preg_quote($title,'/').'$/m',$tap)) {
                            $checks[$label]['exit_code']=1;
                        }
                    }
                }
            }
            if ($checks[$label]['exit_code']!==0) $code=1;
            echo $label.': '.($checks[$label]['exit_code']===0 ? 'OK' : 'ERROR').PHP_EOL;
        }
    }
    // Only diagnostics are persisted; database files and credentials stay in the private cache.
} catch (Throwable $error) {$failure=$error->getMessage();fwrite(STDERR,$failure.PHP_EOL);$code=1;}
finally {
    if (!$cleanup()) $code=1;
    try {$unchanged=hash_equals($source['sha256'],postgresqlSourceManifest($root)['sha256']);}
    catch (Throwable $error) {$unchanged=false;$failure=$error->getMessage();}
    if (!$unchanged) {$code=1;fwrite(STDERR,"Cambió el código durante las pruebas; es necesario repetirlas.\n");}
    file_put_contents($report.'/'.$runId.'.json',json_encode(['run_id'=>$runId,'suite'=>$suite,'server_version'=>$serverVersion,'platform'=>'linux/amd64',
        'exit_code'=>$code,'databases'=>'temporary only','source_sha256'=>$source['sha256'],'source_unchanged'=>$unchanged,
        'private_scanner'=>false,'excluded_groups'=>$excludedGroups,
        'cleanup_ok'=>$cleanupOk,'phases'=>$phases,'checks'=>$checks,'error'=>$failure,'finished_at'=>date(DATE_ATOM)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR).PHP_EOL);
}
exit($code);
// ######### FIN CAMBIO POSTGRESQL 17
