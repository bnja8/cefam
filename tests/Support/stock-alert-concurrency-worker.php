<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

use App\Services\Alerts\StockAlertService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 2) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId] = $argv;
if (config('database.default') !== 'mysql') {
    throw new RuntimeException('Worker requires the isolated MySQL connection.');
}
\Tests\Support\MySqlTestSafety::assertCurrentConnection();

try {
    $connectionId = DB::selectOne('SELECT CONNECTION_ID() AS connection_id')->connection_id;
    DB::table('dispensation_concurrency_barrier')->insert([
        'run_id' => $runId,
        'worker_id' => (string) $connectionId,
    ]);

    app(StockAlertService::class)->refreshConfiguredStockAlerts();
    echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
