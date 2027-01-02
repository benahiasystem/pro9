<?php

// Included only by the disposable HTTP benchmark after both tenant databases are populated.
if (getenv('SAB_POSTGRES_TESTS') !== '1' || !isset($central, $peerHost, $member, $db)) {
    throw new RuntimeException('Se requieren dos empresas temporales.');
}

$actors = $db->table('users');
$source = (array)$actors->where('id',$input['user_id'])->first();
unset($source['id'],$source['api_token'],$source['remember_token']);
$module = $db->table('modules')->where('value','configuration')->value('id')
    ?? $db->table('modules')->insertGetId(['value'=>'configuration','description'=>'Temporal','order_menu'=>10]);
$clients = [];
$batch = curl_multi_init();
for ($index = 0; $index < 15; $index++) {
    $source['email'] = "temporal-$member-$count-$index@example.test";
    $id = $actors->insertGetId($source);
    \App\Models\Tenant\User::findOrFail($id)->modules()->attach($module);
    $key = 'sab_v1_'.bin2hex(random_bytes(32));
    $db->table('integration_keys')->insert([
        'id'=>(string)\Illuminate\Support\Str::uuid(),'user_id'=>$id,'establishment_id'=>$source['establishment_id'],
        'label'=>'Medición temporal','scopes'=>'["company:read"]','token_hash'=>hash('sha256',$key),
        'expires_at'=>now()->addMinutes(10),
    ]);
    $client = curl_init('http://'.$address.'/api/v1/company');
    curl_setopt_array($client,[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>60,
        CURLOPT_HTTPHEADER=>['Host: '.$hostname,'Accept: application/json','Authorization: Bearer '.$key],
    ]);
    $clients[] = $client;
    curl_multi_add_handle($batch,$client);
}
$barrier($count,'integration',0);
do {
    if (curl_multi_exec($batch,$running) !== CURLM_OK) throw new RuntimeException('Fallo de concurrencia HTTP.');
    if ($running && curl_multi_select($batch,1.0) < 0) usleep(1000);
} while ($running);
$times = [];
foreach ($clients as $client) {
    $response = curl_multi_getcontent($client);
    $code = curl_getinfo($client,CURLINFO_HTTP_CODE);
    if ($code !== 200 || (json_decode($response,true)['data']['name'] ?? '') !== $companyMarker) {
        throw new RuntimeException('La respuesta de empresa no coincide con su dominio. HTTP '.$code);
    }
    $times[] = curl_getinfo($client,CURLINFO_TOTAL_TIME_T) / 1000;
    curl_multi_remove_handle($batch,$client);
}
curl_multi_close($batch);
[$peerStatus] = $get('/api/v1/company',host:$peerHost);
if ($peerStatus !== 401) throw new RuntimeException('Se aceptó la credencial de la otra empresa.');
sort($times);

$stream = tmpfile();
try {
    $date = $template['date_of_issue'];
    $rows = \App\Services\Integration\ReportSource::write((object)[
        'report'=>'documents', 'date_start'=>$date,'date_end'=>$date,'establishment_id'=>$input['establishment_id'],
    ],$stream);
    rewind($stream);
    $ids = [];
    fgetcsv($stream);
    while (($row = fgetcsv($stream)) !== false) $ids[] = (int)$row[0];
    if ($rows !== $count || $ids !== range(1,$count)) throw new RuntimeException('Exportación incompleta o duplicada.');
} finally {
    fclose($stream);
}
return ['users'=>count($clients),'p95_ms'=>$times[14],'peer_status'=>$peerStatus,'exported'=>$rows,'samples_ms'=>$times];
