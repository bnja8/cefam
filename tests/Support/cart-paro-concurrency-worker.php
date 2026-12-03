<?php

use App\Actions\Carts\CartParoAction;
use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 7) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $userRut, $siteId, $lotId, $quantity] = $argv;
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
            throw new RuntimeException('Carro de Paro withdrawal barrier timed out.');
        }
        usleep(10000);
    } while (true);

    $user = Usuario::query()->findOrFail($userRut);
    if ((int) $user->sede_id !== (int) $siteId) {
        throw new RuntimeException('Worker user does not belong to the requested test site.');
    }
    Auth::login($user);

    $request = Request::create('/carts/paro/dispense', 'POST', [
        'lote_id' => (int) $lotId,
        'cantidad' => (float) $quantity,
        'observacion' => 'MY19-CARRO-PARO-'.$runId.'-'.$workerId,
    ], [], [], ['HTTP_ACCEPT' => 'application/json']);
    try {
        $response = app(CartParoAction::class)->dispenseFromParo(
            $request,
            app(AuditLogger::class),
            app(StockAlertService::class)
        );
        echo json_encode([
            'status' => 'succeeded',
            'http_status' => $response->getStatusCode(),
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
