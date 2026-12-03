<?php

use App\Actions\Carts\CartPreparationAction;
use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Dispensations\DispensationStoreAction;
use App\Services\Inventory\FefoInventoryAllocator;
use App\Services\Records\RecordAccessService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 14) {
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
    $treatmentId,
    $prescriptionId,
    $prescriptionDetailId,
    $patientRut,
    $productId,
    $preparationDate,
    $period,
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
            throw new RuntimeException('Concurrent Unidosis barrier timed out.');
        }
        usleep(10000);
    } while (true);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    try {
        if ($operation === 'prepare') {
            $request = Request::create('/unidosis', 'POST', [
                'tratamiento_id' => (int) $treatmentId,
                'receta_id' => (int) $prescriptionId,
                'fecha_preparacion' => $preparationDate,
                'periodo' => $period,
                'detalles' => [[
                    'incluir' => '1',
                    'receta_detalle_id' => (int) $prescriptionDetailId,
                    'cantidad' => (float) $quantity,
                ]],
            ], [], [], ['HTTP_ACCEPT' => 'application/json']);
            $request->setLaravelSession(Session::driver());
            $request->session()->start();
            $request->setUserResolver(fn () => Auth::user());
            $app->instance('request', $request);
            $response = app(CartPreparationAction::class)->prepare(
                $request,
                app(AuditLogger::class),
                app(FefoInventoryAllocator::class),
                app(StockAlertService::class),
                app(RecordAccessService::class)
            );
            $payload = $response->getData(true);
            echo json_encode([
                'status' => 'succeeded',
                'operation' => 'prepare',
                'preparation_id' => $payload['data']['preparacion_id'],
            ], JSON_THROW_ON_ERROR);
        } elseif ($operation === 'dispense') {
            $delivery = app(DispensationStoreAction::class)->store([
                'paciente_rut' => $patientRut,
                'receta_id' => (int) $prescriptionId,
                'detalles' => [[
                    'producto_id' => (int) $productId,
                    'cantidad' => (float) $quantity,
                ]],
            ]);
            echo json_encode([
                'status' => 'succeeded',
                'operation' => 'dispense',
                'delivery_id' => $delivery['delivery_id'],
            ], JSON_THROW_ON_ERROR);
        } else {
            throw new RuntimeException('Unsupported concurrent Unidosis operation.');
        }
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
