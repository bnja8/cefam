<?php

use App\Actions\Supplies\SupplyReceiptAction;
use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryKardexService;
use App\Services\Inventory\InventoryQuantityConverter;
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

if ($argc !== 9) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $userRut, $siteId, $requestId, $productId, $locationId, $quantity] = $argv;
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
            throw new RuntimeException('Concurrent supply receipt barrier timed out.');
        }
        usleep(10000);
    } while (true);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    $request = Request::create('/remesas/recepcion', 'POST', [
        'codigo_remesa' => 'CONC-'.$runId.'-'.$workerId,
        'origen' => 'CENABAST',
        'fecha_recepcion' => now()->subMinute()->format('Y-m-d H:i:s'),
        'solicitud_id' => (int) $requestId,
        'revision_tecnica' => [
            'producto_presentacion' => true,
            'etiqueta' => true,
            'lote_vencimiento' => true,
            'cantidad' => true,
            'integridad_envase' => true,
            'embalaje' => true,
            'documentacion' => true,
            'transporte' => true,
            'cadena_frio' => true,
        ],
        'detalles' => [[
            'producto_id' => (int) $productId,
            'ubicacion_id' => (int) $locationId,
            'numero_lote' => 'CONC-'.$runId.'-'.$workerId,
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'cantidad' => (float) $quantity,
        ]],
    ], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $request->setUserResolver(static fn () => Auth::user());
    $request->setLaravelSession($app->make('session.store'));
    $app->instance('request', $request);

    try {
        $response = app(SupplyReceiptAction::class)->receive(
            $request,
            app(AuditLogger::class),
            app(StockAlertService::class),
            app(InventoryQuantityConverter::class),
            app(InventoryKardexService::class),
            app(RecordAccessService::class)
        );
        echo json_encode([
            'status' => 'succeeded',
            'response_status' => $response->getStatusCode(),
        ], JSON_THROW_ON_ERROR);
    } catch (ValidationException $exception) {
        echo json_encode([
            'status' => 'rejected',
            'errors' => $exception->errors(),
        ], JSON_THROW_ON_ERROR);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
