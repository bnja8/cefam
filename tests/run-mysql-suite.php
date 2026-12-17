<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

use App\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\MySqlTestSafety;

require dirname(__DIR__).'/vendor/autoload.php';

if (class_exists(Dotenv\Dotenv::class)) {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__), '.env.testing')->safeLoad();
}

$database = 'cefam_mysql_test_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(5));
foreach ([
    'DB_DATABASE' => $database,
    'CEFA_MYSQL_TEST_DATABASE' => $database,
    'CEFA_MYSQL_TEST_ROOT_DATABASE' => $database,
] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
}
MySqlTestSafety::assertEnvironment();
MySqlTestSafety::createEmptyDatabase($database);

$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
MySqlTestSafety::useDatabase($database);

config(['app.administrator_initial_password' => 'MySQL-suite-test-secret-2026']);
$migrationStatus = Artisan::call('migrate', ['--force' => true]);
if ($migrationStatus !== 0) {
    throw new RuntimeException('MySQL test migrations failed; PHPUnit was not started. '.Artisan::output());
}
$seedingStatus = Artisan::call('db:seed', ['--force' => true]);
if ($seedingStatus !== 0) {
    throw new RuntimeException('MySQL test seeding failed; PHPUnit was not started. '.Artisan::output());
}

$environment = getenv();
$environment['APP_ENV'] = 'testing';
$environment['DB_CONNECTION'] = 'mysql';
$environment['DB_DATABASE'] = $database;
$environment['DB_HOST'] = '127.0.0.1';
$environment['DB_PORT'] = '3306';
$environment['DB_USERNAME'] = 'cefam_test';
$environment['DB_PASSWORD'] = $_ENV['DB_PASSWORD'] ?? $_SERVER['DB_PASSWORD'] ?? getenv('DB_PASSWORD') ?: '';
$environment['CEFA_MYSQL_TEST_DATABASE'] = $database;
$environment['CEFA_MYSQL_TEST_ROOT_DATABASE'] = $database;

$command = [
    PHP_BINARY,
    dirname(__DIR__).'/vendor/bin/phpunit',
    '--configuration',
    dirname(__DIR__).'/phpunit.mysql.xml',
];
$process = proc_open($command, [STDIN, STDOUT, STDERR], $pipes, dirname(__DIR__), $environment);
if (! is_resource($process)) {
    throw new RuntimeException('Unable to start the MySQL PHPUnit suite.');
}

exit(proc_close($process));
