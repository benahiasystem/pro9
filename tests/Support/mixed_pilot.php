<?php

use App\Models\Tenant\User;
use App\Models\Tenant\Cash;
use App\Services\Payments\CashLedger;
use App\Support\Exact\Decimal;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

$seconds = (int)getenv('SAB_PILOT_SECONDS');
if (!$pilot || $seconds < 10 || $seconds > 3600 || $count !== 10000 || getenv('SAB_POSTGRES_TESTS') !== '1') {
    throw new RuntimeException('El piloto exige dos bases descartables y un plazo de 10 a 3600 segundos.');
}

$db->table('configurations')->update(['auto_send_hka'=>false,'auto_send_pdf_email'=>false]);
$item = $input['items'][0]['item_id'];
$warehouse = $input['items'][0]['warehouse_id'];
$stock = $db->table('item_warehouse')->where(['item_id'=>$item,'warehouse_id'=>$warehouse]);
$stock->update(['stock'=>'50000','calculation_snapshot'=>json_encode(Decimal::snapshot(['stock'=>'50000']),JSON_THROW_ON_ERROR)]);
$eventsBefore = $db->table('inventory_kardex')->where('item_id',$item)->count();
$before = [];
foreach (['sale_notes','cash_documents','global_payments','sale_note_payments'] as $table) {
    $before[$table] = $db->table($table)->count();
}
$users = $db->table('users');
$source = (array)$users->where('id',$input['user_id'])->first();
unset($source['id'],$source['remember_token']);
$branch = $source['establishment_id'];
$registry = $db->getDatabaseName();
$redis = new Predis\Client(['host'=>'pilot-sessions','port'=>6379]);
$clients = [];
$levels = [];
$modules = [];
foreach (['configuration'=>null,'reports'=>null,'items'=>'items','inventory'=>null,'documents'=>'list_document'] as $name=>$level) {
    $mid = $db->table('modules')->where('value',$name)->value('id')
        ?? $db->table('modules')->insertGetId(['value'=>$name,'description'=>$name,'order_menu'=>10]);
    $modules[] = $mid;
    if ($level) {
        $levels[] = $db->table('module_levels')->where('module_id',$mid)->where('value',$level)->value('id')
            ?? $db->table('module_levels')->insertGetId(['value'=>$level,'description'=>$level,'module_id'=>$mid]);
    }
}
$input['actions']=['send_email'=>false,'format_pdf'=>'ticket','auto_print'=>false];
$input['operation_type_id']='0101';
$input['date_of_due']=$input['invoice']['date_of_due'];
$input['payments'][0] += ['payment_destination_id'=>'cash','currency_type_id'=>'VES','original_amount'=>'232','exchange_rate'=>'1'];
$payload = array_replace($input,['id'=>null,'number'=>null,
    'series_id'=>$db->table('series')->where('document_type_id','80')->value('id'),
    'document_type_id'=>'80','prefix'=>'NV','force_create_if_not_exist'=>false,'type_period'=>null,
    'quantity_period'=>0,'source_module'=>'VENDEYA']);
unset($payload['external_id']);
for ($i=0;$i<15;$i++) {
    $source['email']="actor-$member-$i@example.test";
    $source['api_token']=bin2hex(random_bytes(30));
    $userId = $i===0 ? $input['user_id'] : $users->insertGetId($source);
    $user = User::findOrFail($userId);
    $user->modules()->syncWithoutDetaching($modules);
    $user->levels()->syncWithoutDetaching($levels);
    $key='sab_v1_'.bin2hex(random_bytes(32));
    $db->table('integration_keys')->insert([
        'id'=>(string)Str::uuid(),'user_id'=>$userId,'establishment_id'=>$branch,
        'label'=>'FPM temporal','scopes'=>'["company:read","items:read","inventory:read","reports:read","reports:write","download-tray:read"]',
        'token_hash'=>hash('sha256',$key),'expires_at'=>now()->addHours(5),
    ]);
    $sid = bin2hex(random_bytes(20));
    $name = $cookieName.'_site_'.$site;
    $session = serialize(['_token'=>bin2hex(random_bytes(20)),
        'login_web_'.sha1(\Illuminate\Auth\SessionGuard::class)=>$userId]);
    $redis->setex('sab-qa:pilot:tenant:'.$registry.'::'.$sid,18000,serialize($session));
    $cashId = null;
    if ($i===0) {
        $cashId = $db->table('cash')->where('user_id',$userId)->where('state',true)->value('id');
    } elseif ($i===1) {
        $register = Cash::create(['user_id'=>$userId,'state'=>true,'date_opening'=>date('Y-m-d'),'time_opening'=>'00:00:00','beginning_balance'=>'0']);
        $db->transaction(fn()=>CashLedger::open($register,[]));
        $cashId = $register->id;
    }
    $clients[] = ['cash'=>$cashId,
        'user'=>$userId,'token'=>$i ? $source['api_token'] : $token,'key'=>$key,'device'=>(string)Str::uuid(),
        'cookie'=>$name.'='.rawurlencode($encrypter->encrypt(CookieValuePrefix::create($name,str_repeat('k',32)).$sid,false)),
    ];
}
$spec = [
    'sync'=>$cohort.'/actors','progress'=>$cohort.'/status-'.$member,'clients'=>$clients,'host'=>$hostname,'peer'=>$peerHost,'company'=>$companyMarker,'customer'=>$documentMarker,
    'template'=>$payload,
    'seconds'=>$seconds,'member'=>$member,'day'=>substr($template['date_of_issue'],0,10),'item'=>$item,
];
// Queue workers can pick a job from either database. The storage namespace
// must be visible to both of them, with the tenant-specific hash kept by GenerateExport.
$disk = $cohort.'/exports';
if (!is_dir($disk) && !@mkdir($disk,0700) && !is_dir($disk)) throw new RuntimeException('Almacenamiento no disponible');
chgrp($cohort,'www-data');
chmod($cohort,0710);
chown($disk,'www-data');
$configuration += ['integration_test'=>true,'pilot'=>true,'pilot_disk'=>$disk];
file_put_contents($private,json_encode($configuration,JSON_THROW_ON_ERROR));
$spec['fixture']=$private;
$spec['router']=__DIR__.'/exact_http_router.php';
$benchmark = $temp.'/pilot.json';
file_put_contents($benchmark,json_encode($spec,JSON_THROW_ON_ERROR));
chmod($benchmark,0600);
$pool=$exportWorker=null;
try {
    if ($member==='a') {
        $config = $temp.'/pool.conf';
        file_put_contents($config, "[global]\nerror_log=/proc/self/fd/2\n[www]\nuser=www-data\ngroup=www-data\n".
            "listen=127.0.0.1:9070\nlisten.allowed_clients=127.0.0.1\nclear_env=yes\ncatch_workers_output=yes\n".
            "env[SAB_POSTGRES_TESTS]=1\nenv[APP_ENV]=testing\nphp_admin_flag[display_errors]=off\n".
            "php_admin_value[memory_limit]=384M\nrequest_terminate_timeout=180\npm=dynamic\npm.max_children=6\npm.start_servers=4\npm.min_spare_servers=2\npm.max_spare_servers=4\npm.max_requests=500\npm.status_path=/fpm-status\n");
        $pool = new Process(['php-fpm','-F','-y',$config],base_path());
        $pool->setTimeout(null)->start();
        usleep(500000);
        if (!$pool->isRunning()) throw new RuntimeException($pool->getErrorOutput());
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temp,FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST) as $node) {
        if ($node->isDir() || $node->getPathname()===$private) chown($node->getPathname(),'www-data');
    }
    chown($temp,'www-data');
    $exportWorker = new Process(['setpriv','--reuid=www-data','--regid=www-data','--clear-groups','--no-new-privs',PHP_BINARY,__DIR__.'/exact_http_router.php'],base_path(),[
        'SAB_PILOT_WORKER'=>'1','SAB_EXACT_HTTP_FIXTURE'=>$private,'APP_ENV'=>'testing',
    ]);
    $exportWorker->setTimeout(null)->start();
    $barrier($count,'pilot',0);
    $driver = new Process(['python3',__DIR__.'/mixed_pilot.py',$benchmark],base_path());
    $driver->setTimeout(null);
    $deadline=hrtime(true)+($seconds+480)*1_000_000_000;
    $connections=[];
    $driver->start();
    do {
        if (hrtime(true)>$deadline) throw new RuntimeException('El generador de carga superó el plazo monotónico.');
        if ($pool && !$pool->isRunning()) throw new RuntimeException('Interrupción de PHP-FPM.');
        if (!$exportWorker->isRunning()) throw new RuntimeException('Trabajador interrumpido. '.substr($exportWorker->getErrorOutput(),-480));
        $connections[]=(array)$db->selectOne("SELECT count(*) AS connections,
            count(*) filter (where state='active') as active,
            count(*) filter (where wait_event_type='Lock') as waiting,
            (SELECT count(*) FROM pg_locks WHERE NOT granted) as blocked
            FROM pg_stat_activity WHERE backend_type='client backend'");
        if (!$driver->isRunning()) break;
        usleep(5000000);
    } while ($driver->isRunning());
    $driver->wait();
    if ($driver->getErrorOutput()) fwrite(STDERR,$member.' '.$driver->getErrorOutput());
    if (!$driver->isSuccessful()) {
        foreach (glob($temp.'/logs/*.log') as $path) {
            $lines = file($path);
            foreach ($lines as $line) if (str_contains($line,'ERROR')) fwrite(STDERR,substr($line,0,280).PHP_EOL);
        }
        throw new RuntimeException('Falló la carga FPM de '.$member);
    }
    $stats = json_decode($driver->getOutput(),true,512,JSON_THROW_ON_ERROR);
    $stats['pg_samples'] = $connections;
    $stats['deadlocks'] = (int)$db->selectOne("select deadlocks from pg_stat_database where datname=current_database()")->deadlocks;
    $stats['active_connections_limit'] = (int)$db->selectOne('SHOW max_connections')->max_connections;
    $stats['completed_jobs']=$db->table('integration_exports')->where('status','ready')->count();
    $stats['warehouse_movements'] = $db->table('inventory_kardex')->where('item_id',$item)
        ->whereIn('inventory_kardexable_id',$db->table('sale_notes')->select('id'))
        ->where('inventory_kardexable_type',(new \App\Models\Tenant\SaleNote())->getMorphClass())->count();
    $stats['queued'] = $db->table('integration_exports')->where('status','<>','ready')->count();
    $barrier($count,'pilot',1);
    $sales = $db->table('sellnow_sales');
    $n=$sales->count();
    $diff=[];
    foreach ($before as $table=>$previous) $diff[$table]=$db->table($table)->count()-$previous;
    $paid = $db->table('sale_note_payments')->sum('payment');
    $tax = $db->table('sale_notes')->sum('total_igv');
    $stats['stock_events'] = $db->table('inventory_kardex')->where('item_id',$item)->count()-$eventsBefore;
    // Check the actual links as well as totals. Two payments on one note
    // could otherwise compensate for a missing payment on another note.
    $matched = $db->table('sellnow_sales as s')
        ->join('sale_notes as n','n.id','=','s.sale_note_id')
        ->join('sale_note_payments as p','p.sale_note_id','=','n.id')
        ->join('cash_documents as c','c.sale_note_id','=','n.id')
        ->join('sale_note_items as i','i.sale_note_id','=','n.id')
        ->whereColumn('s.cash_id','c.cash_id')->whereColumn('s.user_id','n.user_id')
        ->whereRaw("(s.result::jsonb #>> '{data,id}')::bigint = n.id")
        ->whereRaw("(s.envelope::jsonb ->> 'client_sale_id') = s.client_sale_id::text")
        ->where(['n.total'=>232,'n.total_taxed'=>200,'n.total_igv'=>32,'p.payment'=>232,
            'i.item_id'=>$item,'i.quantity'=>2,'i.total'=>232])
        ->distinct()->count('n.id');
    $stats['reconciliation']=['sales'=>$n,'matched'=>$matched,'counts'=>$diff,'collected'=>$paid,'vat'=>$tax,'stock'=>$stock->value('stock')];
    if ($stats['completed_jobs']!==$stats['exports'] || $stats['errors'] || $stats['deadlocks'] || $stats['queued'] || count($stats['users'])!==15
        || array_sum($stats['tickets'])!==$stats['operations']['sale']['requests']
        || min($stats['users'])<1 || $stats['duration_seconds']<$seconds || $n !== $stats['sales'] || $sales->where('status','confirmed')->count() !== $n
        || $matched !== $n || $db->table('sale_notes')->distinct()->count('number') !== $n
        || $stats['stock_events']!==$n || $stats['warehouse_movements']!==$n
        || $db->table('documents')->count() !== 10000
        || !Decimal::of($paid)->isEqualTo(232*$n) || !Decimal::of($tax)->isEqualTo(32*$n)
        || !Decimal::of($stock->value('stock'))->isEqualTo(50000-2*$n)
        || count(array_unique(array_values($diff))) !== 1 || reset($diff) !== $n) {
        throw new RuntimeException('Descuadre en la conciliación de '.$member.' '.json_encode($stats['reconciliation']));
    }
    return $stats;
} finally {
    if (isset($driver) && $driver->isRunning()) $driver->stop(5);
    if ($exportWorker) $exportWorker->stop(5);
    if ($pool) $pool->stop(8);
}
