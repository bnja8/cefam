<?php

use App\Models\Usuario;
use App\Services\Dispensations\DispensationStoreAction;
use App\Services\Inventory\InventoryAdjustmentService;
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

if ($argc !== 12) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[
    ,
    $runId,
    $workerId,
    $userRut,
    $siteId,
    $operation,
    $patientRut,
    $prescriptionId,
    $productId,
    $lotId,
    $locationId,
    $quantity,
] = $argv;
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
            throw new RuntimeException('Dispensation and adjustment barrier timed out.');
        }
        usleep(10000);
    } while (true);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    try {
        if ($operation === 'dispense') {
            $delivery = app(DispensationStoreAction::class)->store([
                'paciente_rut' => $patientRut,
                'receta_id' => (int) $prescriptionId,
                'detalles' => [[
                    'producto_id' => (int) $productId,
                    'cantidad' => (float) $quantity,
                ]],
            ]);
            $result = [
                'status' => 'succeeded',
                'operation' => 'dispense',
                'delivery_id' => $delivery['delivery_id'],
            ];
        } elseif ($operation === 'adjust') {
            $movementId = app(InventoryAdjustmentService::class)->adjust([
                'lote_id' => (int) $lotId,
                'ubicacion_id' => (int) $locationId,
                'tipo_ajuste' => 'SALIDA',
                'cantidad' => (float) $quantity,
                'motivo' => 'CONC-MY10-'.$runId.'-'.$workerId,
            ], $userRut);
            $result = [
                'status' => 'succeeded',
                'operation' => 'adjust',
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
