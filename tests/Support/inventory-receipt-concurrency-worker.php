<?php

use App\Models\Usuario;
use App\Services\Inventory\InventoryReceiptService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;

$root = dirname(__DIR__, 2);
require $root.'/tests/mysql-safety-bootstrap.php';
require $root.'/vendor/autoload.php';

$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if ($argc !== 11) {
    fwrite(STDERR, 'Invalid worker arguments.');
    exit(2);
}

[
    ,
    $runId,
    $workerId,
    $userRut,
    $siteId,
    $productId,
    $locationId,
    $presentationId,
    $packageCount,
    $lotNumber,
    $expiryDate,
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

config(['database.connections.mysql_receipt_signal' => $connection]);
$signal = DB::connection('mysql_receipt_signal');

try {
    $signal->table('dispensation_concurrency_barrier')->insert([
        'run_id' => $runId,
        'worker_id' => $workerId,
    ]);

    Session::put('active_sede_id', (int) $siteId);
    Auth::login(Usuario::query()->findOrFail($userRut));
    app(InventoryReceiptService::class)->receive([
        'producto_id' => (int) $productId,
        'ubicacion_id' => (int) $locationId,
        'presentacion_id' => (int) $presentationId,
        'cantidad_envases' => (float) $packageCount,
        'unidades_sueltas' => 0,
        'cantidad_rechazada' => 0,
        'numero_lote' => $lotNumber,
        'fecha_vencimiento' => $expiryDate,
        'fecha_recepcion' => now()->toDateTimeString(),
        'origen' => 'MY13 concurrent catalog fixture',
        'documento_recepcion' => 'DOC-'.$runId,
    ], $userRut);

    echo json_encode(['status' => 'succeeded'], JSON_THROW_ON_ERROR);
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->__toString());
    exit(1);
}
