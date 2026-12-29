<?php
// ########## INICIO CAMBIO POSTGRESQL 17
/** Exercise the deployable Compose and its real init script, never an existing project. */
declare(strict_types=1);
$root=dirname(__DIR__,2);
if (is_file($root.'/.env') || is_file($root.'/bootstrap/cache/config.php')) {
    throw new LogicException('El arnés PG19 requiere un worktree sin entorno ni configuración almacenada.');
}
require_once $root.'/scripts/postgresql_source_manifest.php';
$recovery=$argv===[$argv[0],'--recovery'];
if (!$recovery && count($argv)!==1) throw new InvalidArgumentException('Use --recovery para ensayar una restauración integral.');
$name='sab-infra-'.bin2hex(random_bytes(6));
$directory=dirname($root).'/.sab19-tests/'.$name;
if (is_link(dirname($directory)) || !mkdir($directory,0700,true)) throw new RuntimeException('Destino temporal ocupado o ajeno.');
$image=$name.'-php:19';
$source=postgresqlSourceManifest($root);
function prepareInfraProject(string $root,string $name,string $directory,string $image,string $database): array {
    foreach (['data','storage/framework/views','storage/framework/cache/data','storage/framework/sessions','storage/logs','storage/app','bootstrap-cache','php-build/docker','transfer'] as $path) mkdir($directory.'/'.$path,0700,true);
    chmod($directory.'/transfer',0755); // The private destination mount is read by the Artisan user.
    $buildInputs=[];
    foreach (['docker/php.Dockerfile','docker/php-entrypoint.sh'] as $file) {
        if (!copy($root.'/'.$file,$directory.'/php-build/'.$file)) throw new RuntimeException('No se pudo preparar el contexto mínimo PHP.');
        if (!chmod($directory.'/php-build/'.$file,fileperms($root.'/'.$file) & 0777)) throw new RuntimeException('No se pudieron conservar los permisos del contexto PHP.');
        $buildInputs[$file]=hash_file('sha256',$directory.'/php-build/'.$file);
    }
    $environment=['HOME'=>getenv('HOME'),'PATH'=>getenv('PATH'),'DOCKER_HOST'=>'unix:///var/run/docker.sock'];foreach (['SAB_INFRA_ADMIN_PASSWORD','DB_PASSWORD','DB_MIGRATOR_PASSWORD','DB_PROVISIONER_PASSWORD','CENTRIFUGO_API_KEY','CENTRIFUGO_TOKEN_HMAC_SECRET_KEY'] as $variable) $environment[$variable]=bin2hex(random_bytes(24));
    $environment=array_merge($environment,['DB_DATABASE'=>$database,'DB_USERNAME'=>'sab_infra_runtime','DB_MIGRATOR_USERNAME'=>'sab_infra_owner','DB_PROVISIONER_USERNAME'=>'sab_infra_provisioner']);
    $environment['SAB_INFRA_STDERR']=$directory.'/stderr.log';
    $environment['SAB_INFRA_RUN']=$name;
    $environment['SAB_INFRA_PHP_IMAGE']=$image;
    $environment['SAB_INFRA_PHP_CONTEXT']=$directory.'/php-build';
    $environment['SAB_APP_ENV_FILE']=$directory.'/app.env';
    $env=['APP_ENV'=>'testing','APP_URL'=>'http://central.recovery.example.test','APP_URL_BASE'=>'recovery.example.test','PREFIX_URL'=>'central','PREFIX_DATABASE'=>'sab_recovery','SAB_RECOVERY_PROJECT'=>$name,'APP_KEY'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=','TENANCY_KEY'=>'infrastructure-test-only','DB_CONNECTION'=>'system','DB_HOST'=>'postgres','DB_PORT'=>'5432','DB_PROVISIONER_DATABASE'=>'postgres','CACHE_DRIVER'=>'array','MAIL_MAILER'=>'array','SESSION_DRIVER'=>'array','QUEUE_CONNECTION'=>'sync'];
    foreach (['DB_DATABASE','DB_USERNAME','DB_PASSWORD','DB_MIGRATOR_USERNAME','DB_MIGRATOR_PASSWORD','DB_PROVISIONER_USERNAME','DB_PROVISIONER_PASSWORD','CENTRIFUGO_API_KEY','CENTRIFUGO_TOKEN_HMAC_SECRET_KEY'] as $variable) $env[$variable]=$environment[$variable];
    file_put_contents($directory.'/app.env',implode("\n",array_map(static fn($key,$value)=>$key.'='.$value,array_keys($env),$env))."\n");chmod($directory.'/app.env',0644); // Fictional credentials; the parent directory stays private. FPM must read this bind-mounted file.
    file_put_contents($directory.'/override.json',json_encode(['services'=>[
        'postgres'=>['command'=>['postgres','-c','sab.test_run='.$name],'mem_limit'=>'768m','cpus'=>2],
        'php'=>['image'=>$environment['SAB_INFRA_PHP_IMAGE'],'build'=>['context'=>$directory.'/php-build','dockerfile'=>'docker/php.Dockerfile'],'mem_limit'=>'1536m','cpus'=>2,'volumes'=>[
            $root.':/var/www/sab:ro',$directory.'/storage:/var/www/sab/storage',
            $directory.'/bootstrap-cache:/var/www/sab/bootstrap/cache',
            $directory.'/transfer:/sab-transfer:ro']],
        'nginx'=>['mem_limit'=>'128m','cpus'=>1],'redis'=>['mem_limit'=>'128m','cpus'=>1]],
        'networks'=>['default'=>['internal'=>true]]],JSON_UNESCAPED_SLASHES));
    $compose=['docker','--host','unix:///var/run/docker.sock','compose','-p',$name,'--env-file','/dev/null','-f',$root.'/docker-compose.pg19.infra.yml','-f',$directory.'/override.json'];
    return [$compose,$environment,$buildInputs];
}
[$compose,$environment,$buildInputs]=prepareInfraProject($root,$name,$directory,$image,'sab_infra_central');
function runInfra(array $command,array $environment): string {
    $p=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['file',$environment['SAB_INFRA_STDERR'],'a']],$pipes,null,$environment);fclose($pipes[0]);$out=stream_get_contents($pipes[1]);fclose($pipes[1]);$code=proc_close($p);
    if ($code!==0) throw new RuntimeException('Falló la verificación de infraestructura (salida '.$code.'): '.implode(' ',$command).' '.substr($out,0,1200).'. Consulte el diagnóstico privado del sondeo.');return trim($out);
}
function recoverInfra(array $source,array $sourceEnv,array $destination,array $destinationEnv,string $directory,string $sourceName,string $destinationName): array {
    $cli=static fn($project,$env,$args)=>runInfra(array_merge($project,['run','--rm','--no-deps','php','php'],$args),$env);
    $fixture='tests/Infrastructure/postgres_recovery_fixture.php';
    $probe=static fn($project,$env,$mode)=>json_decode($cli($project,$env,[$fixture,$mode]),true,512,JSON_THROW_ON_ERROR);
    $cluster=static fn($project,$env)=>runInfra(array_merge($project,['exec','-T','postgres','psql','--no-psqlrc','-U','supabase_admin','-d','postgres','-Atc',
        "SELECT system_identifier::text || ':' || current_setting('sab.test_run') FROM pg_control_system()"]),$env);
    $origination=$cluster($source,$sourceEnv);
    $recovery=$cluster($destination,$destinationEnv);
    if (strtok($origination,':')===strtok($recovery,':') || !str_ends_with($origination,':'.$sourceName)
        || !str_ends_with($recovery,':'.$destinationName)) throw new RuntimeException('Los clústeres temporales deben ser independientes.');
    $cli($source,$sourceEnv,['artisan','sab:install-postgres']);
    $cli($source,$sourceEnv,[$fixture,'seed']);
    $cli($source,$sourceEnv,['artisan','down']);
    $before=$probe($source,$sourceEnv,'tenants');
    $package=$cli($source,$sourceEnv,['artisan','bk:bd','todos','--quiesced']);
    if (!preg_match('~^/var/www/sab/storage/app/backups/zip/postgresql-[0-9-]+-[a-f0-9]+\.zip$~D',$package)) throw new RuntimeException('El comando no devolvió su respaldo integral.');
    runInfra(array_merge($source,['run','--rm','--no-deps','-v',$directory.'/transfer:/sab-export','php','sh','-c',
        'cp -- "$1" /sab-export/integral.zip && chmod 0644 /sab-export/integral.zip','sh',$package]),$sourceEnv);
    $package='/sab-transfer/integral.zip';
    $cli($destination,$destinationEnv,['artisan','down']);
    $cli($destination,$destinationEnv,['artisan','sab:restore-central',$package,'--source=sab_infra_central']);
    $central=$probe($destination,$destinationEnv,'central');
    if ($central!==array_intersect_key($before,$central)) throw new RuntimeException('Los datos centrales no coinciden con el corte.');
    foreach (array_keys($before['tenants']) as $tenant) {
        $restored=json_decode($cli($destination,$destinationEnv,['artisan','sab:restore-tenant',$tenant,$package,'--source='.$tenant,'--activate']),true,512,JSON_THROW_ON_ERROR);
        if ($restored['database']!==$tenant || !$restored['activated'] || $restored['previous_database']!==null) throw new RuntimeException('No se activó la empresa en la instalación vacía.');
    }
    $after=$probe($destination,$destinationEnv,'tenants');
    if ($after['ledger_count']!==$before['ledger_count']+4) throw new RuntimeException('Faltan las operaciones de recuperación de los tenants.');
    unset($before['ledger'],$before['ledger_count'],$after['ledger'],$after['ledger_count']);
    if ($after!==$before) throw new RuntimeException('Difieren las tablas, esquemas o archivos de la recuperación integral.');
    $cli($destination,$destinationEnv,['artisan','view:cache']);
    $cli($destination,$destinationEnv,['artisan','up']);
    runInfra(array_merge($destination,['up','-d','--no-deps','--wait','--wait-timeout','90','php','redis','centrifugo']),$destinationEnv);
    runInfra(array_merge($destination,['run','-d','--rm','--no-deps','--name',$destinationName.'-http','nginx']),$destinationEnv);
    try {
        $http=$probe($destination,$destinationEnv,'http');
    } finally {
        runInfra(['docker','rm','-f',$destinationName.'-http'],$destinationEnv);
    }
    return ['source_cluster'=>$origination,'destination_cluster'=>$recovery,'archive_sha256'=>hash_file('sha256',$directory.'/transfer/integral.zip'),
        'central_tables'=>count($central['central_data'])+1,'central_schema_sha256'=>$central['central_schema'],
        'tenant_tables'=>array_map(static fn($tenant)=>count($tenant['data']),$after['tenants']),
        'tenant_schema_sha256'=>array_column($after['tenants'],'schema'),'attachments_verified'=>count($after['tenants']),
        'shared_upload_sha256'=>$after['shared_file_sha256'],'owners_permissions_sequences'=>true,'http'=>$http];
}
$destinationName=$name.'-destination';$destinationDirectory=$directory.'/destination';$destination=null;$destinationEnv=null;
$started=false;$httpStarted=false;$imageBuilt=false;$cleanupOk=false;$code=1;
$report=['run_id'=>$name,'temporary_only'=>true];
try {
    runInfra(array_merge($compose,['config','--quiet']),$environment);$started=true;
    runInfra(array_merge($compose,['build','php']),$environment);$imageBuilt=true;
    runInfra(array_merge($compose,['up','-d','--no-deps','--wait','--wait-timeout','150','postgres']),$environment);
    $sql=static fn($query)=>runInfra(array_merge($compose,['exec','-T','postgres','psql','--no-psqlrc','-U','supabase_admin','-d','sab_infra_central','-Atc',$query]),$environment);
    $version=$sql('SELECT version()');if (!preg_match('/^PostgreSQL 19\.[0-9]+ .*on x86_64/', $version)) throw new RuntimeException('La versión o arquitectura no coincide.');
    $roles=$sql("SELECT rolname||':'||rolsuper||':'||rolcreatedb||':'||rolcreaterole FROM pg_roles WHERE rolname LIKE 'sab_infra_%' ORDER BY rolname");
    if (!str_contains($roles,'sab_infra_runtime:false:false:false') || !str_contains($roles,'sab_infra_provisioner:false:true:true')) throw new RuntimeException('Privilegios incorrectos.');
    if ($recovery) {
        [$destination,$destinationEnv]=prepareInfraProject($root,$destinationName,$destinationDirectory,$image,'sab_infra_destination');
        runInfra(array_merge($destination,['config','--quiet']),$destinationEnv);
        runInfra(array_merge($destination,['up','-d','--no-deps','--wait','--wait-timeout','150','postgres']),$destinationEnv);
        $report+=['version'=>$version,'recovery'=>recoverInfra($compose,$environment,$destination,$destinationEnv,$destinationDirectory,$name,$destinationName)];
    } else {
    $sql('CREATE TABLE persistence_probe(id integer PRIMARY KEY); INSERT INTO persistence_probe VALUES (17)');
    runInfra(array_merge($compose,['up','-d','--no-deps','--force-recreate','--wait','--wait-timeout','90','postgres']),$environment);
    if ($sql('SELECT id FROM persistence_probe')!=='17') throw new RuntimeException('No persistieron los datos.');
    $sql('DROP TABLE persistence_probe');
    foreach ([[],['--resume']] as $options) {
        runInfra(array_merge($compose,['run','--rm','--no-deps','php','php','artisan','sab:install-postgres'],$options),$environment);
        if ($sql('SELECT email FROM users')!=='admin@gmail.com' || $sql('SELECT name FROM plans')!=='Ilimitado') {
            throw new RuntimeException('Semillas incompletas o duplicadas.');
        }
    }
    runInfra(array_merge($compose,['run','--rm','--no-deps','php','php','artisan','view:cache']),$environment);
    runInfra(array_merge($compose,['up','-d','--no-deps','--wait','--wait-timeout','90','php','redis','centrifugo']),$environment);
    runInfra(array_merge($compose,['run','-d','--rm','--no-deps','--name',$name.'-http','nginx']),$environment);$httpStarted=true;
    $status=runInfra(array_merge($compose,['exec','-T','php','php','-r',
        '$url="http://'.$name.'-http/login";$context=stream_context_create(["http"=>["header"=>"Host: central.recovery.example.test\\r\\nAccept: text/html\\r\\n","ignore_errors"=>true,"timeout"=>30]]);$body=file_get_contents($url,false,$context);echo ($http_response_header[0] ?? "missing");if ($body===false || !str_contains($http_response_header[0] ?? ""," 200 ")) exit(1);']),$environment);
    if (runInfra(array_merge($compose,['exec','-T','redis','redis-cli','ping']),$environment)!=='PONG') throw new RuntimeException('Redis temporal no respondió.');
    $report=['run_id'=>$name,'version'=>$version,'roles'=>$roles,'persistence_after_recreate'=>true,'installation_and_resume'=>true,'central_migrations'=>(int)$sql('SELECT count(*) FROM migrations'),
        'view_cache'=>true,'nginx_fpm_http'=>$status,'redis'=>'PONG','centrifugo_health'=>'healthy','temporary_only'=>true];
    }
    $code=0;
} catch (Throwable $error) {
    $report['error']=$error->getMessage();fwrite(STDERR,$error->getMessage()."\n");
    $log=is_file($environment['SAB_INFRA_STDERR']) ? file_get_contents($environment['SAB_INFRA_STDERR']) : '';
    if ($destinationEnv!==null && is_file($destinationEnv['SAB_INFRA_STDERR'])) $log.="\n".file_get_contents($destinationEnv['SAB_INFRA_STDERR']);
    if ($started) {
        try {
            $log.="\n".runInfra(array_merge($compose,['logs','--no-color','postgres','php']),$environment);
            if ($destination!==null) $log.="\n".runInfra(array_merge($destination,['logs','--no-color','postgres','php']),$destinationEnv);
            if ($httpStarted) $log.="\n".runInfra(array_merge($compose,['exec','-T','php','php','-r','foreach (glob("storage/logs/*.log") as $file) echo file_get_contents($file);']),$environment);
        } catch (Throwable $diagnostic) {$log.="\nNo se pudo recopilar el diagnóstico de contenedores temporales.\n";}
    }
    $diagnostics=dirname($directory).'/diagnostics';if (!is_dir($diagnostics)) mkdir($diagnostics,0700,true);
    $private=$diagnostics.'/'.$name.'-private.log';file_put_contents($private,$log);chmod($private,0600);
    $report['private_diagnostic']=$private;fwrite(STDERR,'Diagnóstico privado: '.$private."\n");
}
finally {
    $cleanupOk=true;
    $stops=[];
    if ($httpStarted) $stops[]=['docker','rm','-f',$name.'-http'];
    if ($started) $stops[]=array_merge($compose,['down','-v','--remove-orphans','--timeout','10']);
    if ($destination!==null) {
        try {runInfra(array_merge($destination,['down','-v','--remove-orphans','--timeout','10']),$destinationEnv);}
        catch (Throwable $error) {$cleanupOk=false;fwrite(STDERR,'No se completó la parada del destino temporal: '.$error->getMessage()."\n");}
    }
    foreach ($stops as $stop) {
        try {runInfra($stop,$environment);}
        catch (Throwable $error) {$cleanupOk=false;fwrite(STDERR,'No se completó la parada temporal: '.$error->getMessage()."\n");}
    }
    // Never remove database files if a private service could still be running.
    if ($cleanupOk) {
        try {
            if ($imageBuilt) runInfra(['docker','image','rm',$environment['SAB_INFRA_PHP_IMAGE']],$environment);
            runInfra(['docker','--host','unix:///var/run/docker.sock','run','--rm','--network=none','--entrypoint','sh','-v',$directory.':/sab_test_cleanup',
                'postgres:19-bookworm@sha256:4883da92f5782327992f60b6ce96c4f20040c73bad8486cf8c40f9ed4c0b578b',
                '-c','find /sab_test_cleanup -mindepth 1 -delete'],$environment);
            if (!rmdir($directory)) throw new RuntimeException('El directorio temporal no quedó vacío.');
        } catch (Throwable $error) {$cleanupOk=false;fwrite(STDERR,'No se completó la limpieza: '.$error->getMessage()."\n");}
    }
    if (!$cleanupOk) $code=1;
}
$report['source_sha256']=$source['sha256'];
$report['source_unchanged']=$source['sha256']===postgresqlSourceManifest($root)['sha256'];
if (!$report['source_unchanged']) $code=1;
$report['build_inputs_sha256']=$buildInputs;
$report['cleanup_ok']=$cleanupOk;$report['exit_code']=$code;$report['finished_at']=date(DATE_ATOM);
$output=$root.'/informes/evidencias/postgresql_19_implementacion/resultados';if (!is_dir($output)) mkdir($output,0755,true);
file_put_contents($output.'/'.$name.'.json',json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n");
echo json_encode($report,JSON_THROW_ON_ERROR)."\n";
exit($code);
// ######### FIN CAMBIO POSTGRESQL 17
