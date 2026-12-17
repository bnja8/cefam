<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

use App\Models\Usuario;
use App\Services\Inventory\InventoryTransferService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 9) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[, $runId, $workerId, $userRut, $siteId, $lotId, $sourceId, $destinationId, $quantity] = $argv;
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
            throw new RuntimeException('Concurrent inventory transfer barrier timed out.');
        }
        usleep(10000);
    } while (true);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    app(InventoryTransferService::class)->transfer([
        'lote_id' => (int) $lotId,
        'origen_id' => (int) $sourceId,
        'destino_id' => (int) $destinationId,
        'cantidad' => (float) $quantity,
        'observacion' => 'CONC-MY08-'.$runId.'-'.$workerId,
    ], $userRut);

    echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
