<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 6) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $productId, $presentationId, $factor] = $argv;
if (config('database.default') !== 'mysql') {
    throw new RuntimeException('Worker requires the isolated MySQL connection.');
}
\Tests\Support\MySqlTestSafety::assertCurrentConnection();

config(['database.connections.mysql_catalog_signal' => $connection]);
$signal = DB::connection('mysql_catalog_signal');

try {
    $signal->table('dispensation_concurrency_barrier')->insert([
        'run_id' => $runId,
        'worker_id' => $workerId,
    ]);

    $deadline = microtime(true) + 15;
    do {
        if ($signal->table('dispensation_concurrency_barrier')
            ->where('run_id', $runId)
            ->where('worker_id', 'release-update')
            ->exists()) {
            break;
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Catalog update start barrier timed out.');
        }
        usleep(10000);
    } while (true);

    DB::transaction(function () use ($productId, $presentationId, $factor): void {
        $product = DB::table('productos')
            ->where('producto_id', (int) $productId)
            ->lockForUpdate()
            ->first(['producto_id']);
        if (! $product) {
            throw new RuntimeException('Catalog update product was not found.');
        }

        $updated = DB::table('presentaciones_producto')
            ->where('presentacion_id', (int) $presentationId)
            ->where('producto_id', (int) $productId)
            ->update(['factor_conversion' => (float) $factor]);
        if ($updated !== 1) {
            throw new RuntimeException('Catalog presentation was not updated.');
        }
    });

    echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
