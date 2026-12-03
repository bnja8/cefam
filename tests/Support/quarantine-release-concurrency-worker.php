<?php

use App\Actions\Supplies\SupplyReceiptResolutionAction;
use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryKardexService;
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

if ($argc !== 8) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $userRut, $siteId, $shipmentPublicId, $detailId, $quantity] = $argv;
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
            throw new RuntimeException('Concurrent quarantine release barrier timed out.');
        }
        usleep(10000);
    } while (true);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    $request = Request::create('/remesas/resolucion', 'POST', [
        'decision' => 'LIBERAR_CUARENTENA',
        'cantidad' => (float) $quantity,
        'motivo' => 'CONC-QUARANTINE-'.$runId.'-'.$workerId,
    ], [], [], ['HTTP_ACCEPT' => 'application/json']);
    $request->setUserResolver(static fn () => Auth::user());
    $request->setLaravelSession($app->make('session.store'));
    $app->instance('request', $request);

    try {
        app(SupplyReceiptResolutionAction::class)->resolve(
            $request,
            $shipmentPublicId,
            (int) $detailId,
            app(AuditLogger::class),
            app(StockAlertService::class),
            app(InventoryKardexService::class)
        );
        echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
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
