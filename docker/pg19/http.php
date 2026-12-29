<?php
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1'
    || getenv('SAB_ISOLATE_HOSTS') !== 'true' || getenv('DB_DATABASE') !== 'sab19_central'
    || !preg_match('#^/(audit[a-f0-9]{24})/(new|read)$#D',$_SERVER['REQUEST_URI'],$matches)) {
    http_response_code(404);
    exit;
}
require '/var/www/sab/vendor/autoload.php';
$app = require '/var/www/sab/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::capture();
$app->instance('request',$request);
$kernel->bootstrap();
$probe = require __DIR__.'/scope.php';
$app['router']->get($request->path(),function () use ($matches,$probe) {
    return response($probe($matches[1],$matches[2]==='new',true));
})->middleware('web');
$response = $kernel->handle($request);
$response->send();
$kernel->terminate($request,$response);
