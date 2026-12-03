<?php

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

[, $runId, $workerId, $firstInventoryId, $secondInventoryId] = $argv;
$connection = config('database.connections.mysql');
if (config('database.default') !== 'mysql'
    || ($connection['database'] ?? null) !== 'cefam_testing'
    || ($connection['host'] ?? null) !== '127.0.0.1'
    || (string) ($connection['port'] ?? '') !== '3306'
    || ($connection['username'] ?? null) !== 'cefam_test') {
    fwrite(STDERR, 'Worker refused an unauthorized database target.');
    exit(2);
}

config(['database.connections.mysql_deadlock_signal' => $connection]);
$signal = DB::connection('mysql_deadlock_signal');
$transaction = DB::connection('mysql');

try {
    $transaction->beginTransaction();
    $transaction->table('inventario')
        ->where('inventario_id', (int) $firstInventoryId)
        ->lockForUpdate()
        ->first();

    $signal->table('dispensation_concurrency_barrier')->insert([
        'run_id' => $runId,
        'worker_id' => $workerId,
    ]);

    $deadline = microtime(true) + 15;
    do {
        $ready = $signal->table('dispensation_concurrency_barrier')
            ->where('run_id', $runId)
            ->count();
        if ($ready === 2) {
            break;
        }
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('Deadlock worker barrier timed out.');
        }
        usleep(10000);
    } while (true);

    $transaction->table('inventario')
        ->where('inventario_id', (int) $secondInventoryId)
        ->lockForUpdate()
        ->first();
    $transaction->commit();

    echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
} catch (QueryException $exception) {
    $mysqlError = (int) ($exception->errorInfo[1] ?? 0);
    if ($mysqlError !== 1213) {
        fwrite(STDERR, $exception->__toString());
        exit(1);
    }

    $transaction->disconnect();
    echo json_encode([
        'status' => 'deadlocked',
        'mysql_error' => $mysqlError,
    ], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    $transaction->disconnect();
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
