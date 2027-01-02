<?php
// Only loaded inside the temporary PostgreSQL benchmark. No fallback to an installed Redis.
$connections = [];
foreach (['default'=>'pilot-sessions','cache'=>'pilot-cache','jobs'=>'pilot-jobs'] as $name=>$host) {
    $connections[$name] = ['host'=>$host,'port'=>6379,'database'=>0,'timeout'=>1,'read_write_timeout'=>3];
}
$app['config']->set([
    'database.redis'=>['client'=>'predis','options'=>['prefix'=>'sab-qa:']]+$connections,
    'cache.default'=>'redis','cache.stores.redis.connection'=>'cache','cache.prefix'=>'pilot',
    'session.lifetime'=>300,'session.driver'=>'redis','session.connection'=>'default','session.isolate_hosts'=>true,
    'filesystems.disks.local.root'=>$fixture['pilot_disk'],
    'queue.default'=>'redis','queue.connections.redis.connection'=>'jobs',
    'queue.connections.redis.retry_after'=>240,'queue.connections.redis.after_commit'=>true,
    'app.debug'=>false,'mail.default'=>'array',
]);
