<?php

use App\Models\Usuario;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\InventoryTransferService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 10) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $userRut, $siteId, $operation, $lotId, $sourceId, $destinationId, $quantity] = $argv;
$connection = config('database.connections.mysql');
if (config('database.default') !== 'mysql'
    || ($connection['database'] ?? null) !== 'cefam_testing'
    || ($connection['host'] ?? null) !== '127.0.0.1'
    || (string) ($connection['port'] ?? '') !== '3306'
    || ($connection['username'] ?? null) !== 'cefam_test') {
    fwrite(STDERR, 'Worker refused an unauthorized database target.');
    exit(2);
}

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
            throw new RuntimeException('Concurrent transfer/adjustment barrier timed out.');
        }
        usleep(10000);
    } while (true);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    try {
        if ($operation === 'transfer') {
            app(InventoryTransferService::class)->transfer([
                'lote_id' => (int) $lotId,
                'origen_id' => (int) $sourceId,
                'destino_id' => (int) $destinationId,
                'cantidad' => (float) $quantity,
                'observacion' => 'CONC-MY08-'.$runId.'-'.$workerId,
            ], $userRut);
            $result = ['status' => 'succeeded', 'operation' => 'transfer'];
        } elseif ($operation === 'adjustment') {
            $movementId = app(InventoryAdjustmentService::class)->adjust([
                'lote_id' => (int) $lotId,
                'ubicacion_id' => (int) $sourceId,
                'tipo_ajuste' => 'SALIDA',
                'cantidad' => (float) $quantity,
                'motivo' => 'CONC-MY08-'.$runId.'-'.$workerId,
            ], $userRut);
            $result = [
                'status' => 'succeeded',
                'operation' => 'adjustment',
                'movement_id' => $movementId,
            ];
        } else {
            throw new RuntimeException('Unsupported concurrent inventory operation.');
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (ValidationException $exception) {
        echo json_encode([
            'status' => 'rejected',
            'operation' => $operation,
            'errors' => $exception->errors(),
        ], JSON_THROW_ON_ERROR);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
