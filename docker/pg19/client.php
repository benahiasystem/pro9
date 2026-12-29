<?php
// Únicamente metadatos del clúster vacío. La credencial viaja por stdin.
require '/var/www/sab/app/Database/PostgresBootstrap.php';

$pdo = new PDO('pgsql:host=postgres;port=5432;dbname=postgres;connect_timeout=3',
    'sab19_admin', trim(stream_get_contents(STDIN)), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$version = App\Database\PostgresBootstrap::assertTarget($pdo);
if (!str_starts_with($pdo->getAttribute(PDO::ATTR_CLIENT_VERSION), '19.')
    || $pdo->query('SELECT current_database()')->fetchColumn() !== 'postgres') {
    throw new RuntimeException('Cliente o base administrativa incorrectos.');
}
// Rechazar un marcador de prueba que intenta utilizar el clúster de instalación.
putenv('SAB_POSTGRES_RUN_ID=sab-pgtest-000000000000');
try {
    App\Database\PostgresBootstrap::assertTarget($pdo);
    throw new RuntimeException('Se aceptó un destino ajeno a la prueba.');
} catch (LogicException $error) {
    echo 'Marcador temporal ajeno rechazado.',PHP_EOL;
} finally {
    putenv('SAB_POSTGRES_RUN_ID');
}
$redis = fsockopen('redis', 6379, $error, $message, 2);
fwrite($redis, "AUTH ".getenv('REDIS_PASSWORD')."\r\nPING\r\n");
if (trim(fgets($redis)) !== '+OK' || trim(fgets($redis)) !== '+PONG') throw new RuntimeException('Redis incorrecto.');
$health = file_get_contents('http://centrifugo:8000/health');
if ($health === false || !str_contains($http_response_header[0], ' 200 ')) {
    throw new RuntimeException('Centrifugo no está disponible.');
}
echo 'PDO/libpq ', $pdo->getAttribute(PDO::ATTR_CLIENT_VERSION), ', PostgreSQL ', $version, ', Redis PONG', PHP_EOL;
