<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 5) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $detailId, $targetShipmentId] = $argv;
if (config('database.default') !== 'mysql') {
    throw new RuntimeException('Worker requires the isolated MySQL connection.');
}
\Tests\Support\MySqlTestSafety::assertCurrentConnection();

try {
    DB::table('dispensation_concurrency_barrier')->insert([
        'run_id' => $runId,
        'worker_id' => $workerId,
    ]);

    $deadline = microtime(true) + 15;
    do {
        $ready = DB::table('dispensation_concurrency_barrier')
            ->where('run_id', $runId)
            ->count();
        if ($ready === 2) {
            break;
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Concurrent reassignment barrier timed out.');
        }
        usleep(10000);
    } while (true);

    try {
        DB::table('remesa_detalle')
            ->where('remesa_detalle_id', (int) $detailId)
            ->update(['remesa_id' => (int) $targetShipmentId]);
        echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
    } catch (QueryException $exception) {
        echo json_encode([
            'status' => 'rejected',
            'message' => $exception->getMessage(),
        ], JSON_THROW_ON_ERROR);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
