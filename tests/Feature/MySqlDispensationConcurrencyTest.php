<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Dispensations\DispensationStoreAction;
use App\Services\Inventory\InventoryAdjustmentService;
use App\Services\Inventory\InventoryReceiptService;
use App\Services\Inventory\InventoryStockQueryService;
use App\Services\Inventory\InventoryTransferService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class MySqlDispensationConcurrencyTest extends TestCase
{
    private bool $testDatabasePrepared = false;

    private string $testDatabaseName = '';

    private string $lockConnectionName = 'mysql_dispensation_lock_holder';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Esta prueba requiere MySQL.');
        }

        MySqlTestSafety::assertCurrentConnection();
        $this->testDatabaseName = 'cefam_mysql_test_'.gmdate('Ymd_His').'_'.bin2hex(random_bytes(5));
        MySqlTestSafety::createEmptyDatabase($this->testDatabaseName);
        MySqlTestSafety::useDatabase($this->testDatabaseName);
        $this->testDatabasePrepared = true;
        if (Artisan::call('migrate', ['--force' => true]) !== 0) {
            throw new \RuntimeException('No se pudieron aplicar las migraciones a la base aislada de concurrencia.');
        }
        config(['app.administrator_initial_password' => 'MySQL-concurrency-test-secret-2026']);
        $this->seed();
        $this->seed(DemoDataSeeder::class);
    }

    protected function tearDown(): void
    {
        if ($this->testDatabasePrepared) {
            if (DB::getDefaultConnection() !== 'mysql') {
                DB::setDefaultConnection('mysql');
                config(['database.default' => 'mysql']);
            }
            if (config("database.connections.{$this->lockConnectionName}") !== null) {
                if (DB::connection($this->lockConnectionName)->transactionLevel() > 0) {
                    DB::connection($this->lockConnectionName)->rollBack();
                }
                DB::purge($this->lockConnectionName);
            }
            MySqlTestSafety::useDatabase(MySqlTestSafety::rootDatabase());
        }

        parent::tearDown();
    }

    public function test_concurrent_dispensing_rolls_back_on_stock_lock_timeout_and_succeeds_after_release(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['receta_id', 'paciente_rut']);
        $this->assertNotNull($prescription);
        $productId = (int) DB::table('receta_detalle')
            ->where('receta_id', $prescription->receta_id)
            ->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'VITRINA')
            ->value('ubicacion_id');
        $inventoryId = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', $locationId)
            ->value('inventario.inventario_id');
        $this->assertNotNull($inventoryId);

        $userRut = '166666667';
        $secondUserRut = '166666668';
        $this->createOperator($userRut, $siteId);
        $this->createOperator($secondUserRut, $siteId);
        $this->actingAs(Usuario::query()->findOrFail($userRut));

        $secondaryConnection = config('database.connections.mysql');
        config(["database.connections.{$this->lockConnectionName}" => $secondaryConnection]);
        $lockHolder = DB::connection($this->lockConnectionName);
        $lockHolder->beginTransaction();
        $initialStock = (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad');
        $initialDeliveries = DB::table('entregas')->where('receta_id', $prescription->receta_id)->count();
        $lockFailure = null;

        try {
            $lockedInventory = $lockHolder->table('inventario')
                ->where('inventario_id', $inventoryId)
                ->lockForUpdate()
                ->first();
            $this->assertNotNull($lockedInventory);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

            try {
                app(DispensationStoreAction::class)->store([
                    'paciente_rut' => $prescription->paciente_rut,
                    'receta_id' => $prescription->receta_id,
                    'detalles' => [['producto_id' => $productId, 'cantidad' => 1]],
                ]);
            } catch (QueryException $exception) {
                $lockFailure = $exception;
            }

            $this->assertNotNull($lockFailure, 'La dispensación debe esperar por el bloqueo del stock.');
            $this->assertStringContainsString('Lock wait timeout exceeded', $lockFailure->getMessage());
            $this->assertSame($initialStock, (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad'));
            $this->assertSame($initialDeliveries, DB::table('entregas')->where('receta_id', $prescription->receta_id)->count());
        } finally {
            if ($lockHolder->transactionLevel() > 0) {
                $lockHolder->commit();
            }
        }

        $delivery = app(DispensationStoreAction::class)->store([
            'paciente_rut' => $prescription->paciente_rut,
            'receta_id' => $prescription->receta_id,
            'detalles' => [['producto_id' => $productId, 'cantidad' => 1]],
        ]);

        $this->assertSame($initialStock - 1, (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad'));
        $this->assertSame($initialDeliveries + 1, DB::table('entregas')->where('receta_id', $prescription->receta_id)->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'referencia_tipo' => 'ENTREGA',
            'referencia_id' => $delivery['delivery_id'],
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 1,
        ]);

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $stockBeforeRace = (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad');
        $deliveriesBeforeRace = DB::table('entregas')->where('receta_id', $prescription->receta_id)->count();
        $results = $this->runConcurrentDispensations(
            $runId,
            $userRut,
            $secondUserRut,
            (string) $prescription->paciente_rut,
            (int) $prescription->receta_id,
            $productId,
            10
        );
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $successful = collect($results)->where('status', 'succeeded')->values();
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertCount(1, $successful);
        $this->assertCount(1, $rejected);
        $this->assertStringContainsString('Sin stock FEFO suficiente', json_encode($rejected->first()['errors']));

        $successfulDeliveryId = (int) $successful->first()['delivery_id'];
        $this->assertSame($stockBeforeRace - 10, (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad'));
        $this->assertSame($deliveriesBeforeRace + 1, DB::table('entregas')->where('receta_id', $prescription->receta_id)->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'referencia_tipo' => 'ENTREGA',
            'referencia_id' => $successfulDeliveryId,
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 10,
        ]);

        $lotId = (int) DB::table('inventario')->where('inventario_id', $inventoryId)->value('lote_id');
        $adjustmentMovementId = app(InventoryAdjustmentService::class)->adjust([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_ajuste' => 'ENTRADA',
            'cantidad' => 1,
            'motivo' => 'Preparación de escenario concurrente.',
        ], $userRut);
        $this->assertDatabaseHas('movimientos_inventario', [
            'movimiento_id' => $adjustmentMovementId,
            'tipo_movimiento' => 'AJUSTE_ENTRADA',
            'cantidad' => 1,
        ]);

        $partialRunId = (string) Str::uuid();
        $stockBeforePartialRace = (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad');
        $deliveriesBeforePartialRace = DB::table('entregas')->where('receta_id', $prescription->receta_id)->count();
        $partialResults = $this->runConcurrentDispensations(
            $partialRunId,
            $userRut,
            $secondUserRut,
            (string) $prescription->paciente_rut,
            (int) $prescription->receta_id,
            $productId,
            5
        );
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $partialRunId)->count());
        $partialSuccesses = collect($partialResults)->where('status', 'succeeded')->values();
        $this->assertCount(2, $partialSuccesses);
        $this->assertSame($stockBeforePartialRace - 10, (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad'));
        $this->assertSame($deliveriesBeforePartialRace + 2, DB::table('entregas')->where('receta_id', $prescription->receta_id)->count());
        foreach ($partialSuccesses as $partialSuccess) {
            $this->assertDatabaseHas('movimientos_inventario', [
                'referencia_tipo' => 'ENTREGA',
                'referencia_id' => $partialSuccess['delivery_id'],
                'tipo_movimiento' => 'SALIDA',
                'cantidad' => 5,
            ]);
        }
        $this->assertSame(21.0, (float) DB::table('entrega_detalle')
            ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
            ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->where('entregas.receta_id', $prescription->receta_id)
            ->where('entregas.estado', 'CONFIRMADA')
            ->where('lotes.producto_id', $productId)
            ->sum('entrega_detalle.cantidad'));
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
        DB::table('dispensation_concurrency_barrier')->where('run_id', $partialRunId)->delete();
    }

    public function test_concurrent_retries_with_the_same_idempotency_key_create_only_one_delivery(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['receta_id', 'paciente_rut']);
        $this->assertNotNull($prescription);
        $productId = (int) DB::table('receta_detalle')
            ->where('receta_id', $prescription->receta_id)
            ->value('producto_id');
        $userRut = '166666669';
        $this->createOperator($userRut, $siteId);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });

        $stockBefore = (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('lotes.producto_id', $productId)
            ->where('ubicaciones.sede_id', $siteId)
            ->where('ubicaciones.tipo', 'VITRINA')
            ->sum('inventario.cantidad');
        $deliveriesBefore = DB::table('entregas')
            ->where('receta_id', $prescription->receta_id)
            ->count();
        $runId = (string) Str::uuid();
        $idempotencyKey = (string) Str::uuid();
        $results = $this->runConcurrentDispensations(
            $runId,
            $userRut,
            $userRut,
            (string) $prescription->paciente_rut,
            (int) $prescription->receta_id,
            $productId,
            1,
            $idempotencyKey
        );

        $successful = collect($results)->where('status', 'succeeded');
        $this->assertCount(2, $successful);
        $this->assertCount(1, $successful->pluck('delivery_id')->unique());
        $this->assertCount(1, $successful->where('idempotent_replay', true));
        $deliveryId = (int) $successful->first()['delivery_id'];
        $this->assertSame($stockBefore - 1, (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('lotes.producto_id', $productId)
            ->where('ubicaciones.sede_id', $siteId)
            ->where('ubicaciones.tipo', 'VITRINA')
            ->sum('inventario.cantidad'));
        $this->assertSame($deliveriesBefore + 1, DB::table('entregas')
            ->where('receta_id', $prescription->receta_id)
            ->count());
        $this->assertSame(1, DB::table('entrega_detalle')->where('entrega_id', $deliveryId)->count());
        $this->assertSame(1, DB::table('movimientos_inventario')
            ->where('referencia_tipo', 'ENTREGA')
            ->where('referencia_id', $deliveryId)
            ->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'DISPENSACION')
            ->where('entidad', 'entregas')
            ->where('registro_id', $deliveryId)
            ->count());
        $this->assertDatabaseHas('entregas', [
            'entrega_id' => $deliveryId,
            'usuario_rut' => $userRut,
            'idempotency_key' => $idempotencyKey,
        ]);
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_dispensations_cannot_overspend_a_single_patient_quota(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $sourcePrescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['paciente_rut', 'profesional_rut']);
        $this->assertNotNull($sourcePrescription);
        $patientRut = (string) $sourcePrescription->paciente_rut;
        $productId = (int) DB::table('productos')->where('numero_serie', 'DEMO-MED-001')->value('producto_id');
        $affiliation = DB::table('paciente_programa')
            ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
            ->where('paciente_programa.paciente_rut', $patientRut)
            ->where('paciente_programa.activo', true)
            ->where('programas_salud.sede_id', $siteId)
            ->where('programas_salud.activo', true)
            ->whereDate('paciente_programa.fecha_inicio', '<=', today()->toDateString())
            ->where(function ($query): void {
                $query->whereNull('paciente_programa.fecha_termino')
                    ->orWhereDate('paciente_programa.fecha_termino', '>=', today()->toDateString());
            })
            ->first(['paciente_programa.paciente_programa_id']);
        $this->assertNotNull($affiliation);
        $this->assertFalse(DB::table('cuotas_paciente')
            ->join('paciente_programa', 'paciente_programa.paciente_programa_id', '=', 'cuotas_paciente.paciente_programa_id')
            ->where('paciente_programa.paciente_rut', $patientRut)
            ->where('cuotas_paciente.producto_id', $productId)
            ->exists());
        $quotaId = DB::table('cuotas_paciente')->insertGetId([
            'paciente_programa_id' => $affiliation->paciente_programa_id,
            'producto_id' => $productId,
            'periodo_inicio' => today()->startOfMonth()->toDateString(),
            'periodo_termino' => today()->endOfMonth()->toDateString(),
            'cantidad_autorizada' => 10,
            'cantidad_utilizada' => 0,
        ]);

        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'VITRINA')
            ->value('ubicacion_id');
        $stockBefore = (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', $locationId)
            ->sum('inventario.cantidad');
        $this->assertGreaterThanOrEqual(14, $stockBefore);

        $prescriptionIds = [];
        foreach (['166667009', '166667010'] as $index => $userRut) {
            $prescriptionId = DB::table('recetas')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'paciente_rut' => $patientRut,
                'profesional_rut' => $sourcePrescription->profesional_rut,
                'numero_receta' => 'MY12-'.Str::upper(Str::random(10)),
                'fecha_emision' => today()->toDateString(),
                'fecha_vencimiento' => today()->addMonth()->toDateString(),
                'tipo_receta' => 'ESTANDAR',
                'estado' => 'VIGENTE',
                'sede_id' => $siteId,
            ]);
            DB::table('receta_detalle')->insert([
                'receta_id' => $prescriptionId,
                'producto_id' => $productId,
                'dosis' => '1 comprimido',
                'frecuencia' => 'Cada 24 horas',
                'cantidad_indicada' => 7,
            ]);
            $prescriptionIds[] = $prescriptionId;
            $this->createOperator($userRut, $siteId);
        }

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('dispensation-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', '166667009', $patientRut, (string) $prescriptionIds[0],
                (string) $productId, '7', '',
            ],
            'worker-two' => [
                $runId, 'worker-two', '166667010', $patientRut, (string) $prescriptionIds[1],
                (string) $productId, '7', '',
            ],
        ]);

        $successful = collect($results)->where('status', 'succeeded')->values();
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $successful);
        $this->assertCount(1, $rejected);
        $this->assertStringContainsString(
            'La cantidad solicitada supera la cuota disponible del paciente.',
            json_encode($rejected->first()['errors'], JSON_UNESCAPED_UNICODE)
        );
        $this->assertSame(7.0, (float) DB::table('cuotas_paciente')->where('cuota_id', $quotaId)->value('cantidad_utilizada'));
        $this->assertSame($stockBefore - 7, (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', $locationId)
            ->sum('inventario.cantidad'));
        $this->assertSame(1, DB::table('entregas')->whereIn('receta_id', $prescriptionIds)->count());
        $deliveryId = (int) $successful->first()['delivery_id'];
        $this->assertSame(7.0, (float) DB::table('entrega_detalle')
            ->where('entrega_id', $deliveryId)
            ->sum('cantidad'));
        $this->assertSame(1, DB::table('movimientos_inventario')
            ->where('referencia_tipo', 'ENTREGA')
            ->where('referencia_id', $deliveryId)
            ->where('tipo_movimiento', 'SALIDA')
            ->where('cantidad', 7)
            ->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'DISPENSACION')
            ->where('entidad', 'entregas')
            ->where('registro_id', $deliveryId)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_inventory_adjustment_rolls_back_when_failure_occurs_after_stock_update(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = '166667013';
        $this->createOperator($userRut, $siteId);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $stockBefore = (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad');
        $movementCountBefore = DB::table('movimientos_inventario')->count();
        $auditCountBefore = DB::table('auditoria')->count();
        $failureInjected = false;
        DB::listen(function (QueryExecuted $query) use (&$failureInjected): void {
            if (! $failureInjected && str_starts_with(strtolower(trim($query->sql)), 'update `inventario`')) {
                $failureInjected = true;
                throw new \RuntimeException('Forced failure after inventory update.');
            }
        });

        try {
            app(InventoryAdjustmentService::class)->adjust([
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'tipo_ajuste' => 'SALIDA',
                'cantidad' => 1,
                'motivo' => 'MY15-forced-failure-before-movement',
            ], $userRut);
            $this->fail('The forced failure must interrupt the adjustment.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Forced failure after inventory update.', $exception->getMessage());
        }

        $this->assertTrue($failureInjected);
        $this->assertSame($stockBefore, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame($movementCountBefore, DB::table('movimientos_inventario')->count());
        $this->assertSame($auditCountBefore, DB::table('auditoria')->count());

        $movementId = app(InventoryAdjustmentService::class)->adjust([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_ajuste' => 'SALIDA',
            'cantidad' => 1,
            'motivo' => 'MY15-explicit-retry-after-rollback',
        ], $userRut);

        $this->assertSame($stockBefore - 1, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame($movementCountBefore + 1, DB::table('movimientos_inventario')->count());
        $this->assertSame($auditCountBefore + 1, DB::table('auditoria')->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'movimiento_id' => $movementId,
            'tipo_movimiento' => 'AJUSTE_SALIDA',
            'cantidad' => 1,
            'observacion' => 'MY15-explicit-retry-after-rollback',
        ]);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'AJUSTE_INVENTARIO')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movementId)
            ->where('resultado', 'EXITOSO')
            ->count());
    }

    public function test_inventory_transfer_retries_a_deadlock_without_duplicate_traces(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locations = DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->whereIn('tipo', ['BODEGA', 'CARRO_PARO'])
            ->pluck('ubicacion_id', 'tipo');
        $sourceId = (int) $locations['BODEGA'];
        $destinationId = (int) $locations['CARRO_PARO'];
        $userRut = '166667014';
        $observation = 'MY17-deadlock-retry-'.Str::uuid();
        $this->createOperator($userRut, $siteId);
        $this->actingAs(Usuario::query()->findOrFail($userRut));

        $auditLogger = app(AuditLogger::class);
        $retryingAuditLogger = new class($auditLogger) extends AuditLogger
        {
            public int $recordAttempts = 0;

            public function __construct(private readonly AuditLogger $delegate) {}

            public function record(
                string $action,
                string $entity,
                ?int $recordId,
                string $result,
                array $details = [],
                ?string $actorRut = null
            ): void {
                $this->recordAttempts++;
                if ($this->recordAttempts === 1) {
                    $deadlock = new \PDOException('Deadlock found when trying to get lock', 40001);
                    throw new QueryException('mysql', 'insert into `auditoria`', [], $deadlock);
                }

                $this->delegate->record($action, $entity, $recordId, $result, $details, $actorRut);
            }
        };
        app()->instance(AuditLogger::class, $retryingAuditLogger);

        app(InventoryTransferService::class)->transfer([
            'lote_id' => $lotId,
            'origen_id' => $sourceId,
            'destino_id' => $destinationId,
            'cantidad' => 1,
            'observacion' => $observation,
        ], $userRut);

        $transfer = DB::table('traspasos_inventario')->where('observacion', $observation)->first();
        $this->assertNotNull($transfer);
        $this->assertSame(2, $retryingAuditLogger->recordAttempts);
        $this->assertSame(2, DB::table('movimientos_inventario')
            ->where('referencia_tipo', 'TRASPASO')
            ->where('referencia_id', $transfer->traspaso_id)
            ->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'TRASPASO')
            ->where('entidad', 'inventario')
            ->where('registro_id', $transfer->traspaso_id)
            ->where('resultado', 'EXITOSO')
            ->count());
        $this->assertSame(74.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceId)
            ->value('cantidad'));
        $this->assertSame(1.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $destinationId)
            ->value('cantidad'));
    }

    public function test_inventory_adjustment_retries_a_deadlock_without_duplicate_traces(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = '166667015';
        $observation = 'MY17-adjustment-deadlock-retry-'.Str::uuid();
        $this->createOperator($userRut, $siteId);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $stockBefore = (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad');
        $movementCountBefore = DB::table('movimientos_inventario')->count();

        $auditLogger = app(AuditLogger::class);
        $retryingAuditLogger = new class($auditLogger) extends AuditLogger
        {
            public int $recordAttempts = 0;

            public function __construct(private readonly AuditLogger $delegate) {}

            public function record(
                string $action,
                string $entity,
                ?int $recordId,
                string $result,
                array $details = [],
                ?string $actorRut = null
            ): void {
                $this->recordAttempts++;
                if ($this->recordAttempts === 1) {
                    $deadlock = new \PDOException('Deadlock found when trying to get lock', 40001);
                    throw new QueryException('mysql', 'insert into `auditoria`', [], $deadlock);
                }

                $this->delegate->record($action, $entity, $recordId, $result, $details, $actorRut);
            }
        };
        app()->instance(AuditLogger::class, $retryingAuditLogger);

        $movementId = app(InventoryAdjustmentService::class)->adjust([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_ajuste' => 'SALIDA',
            'cantidad' => 1,
            'motivo' => $observation,
        ], $userRut);

        $this->assertSame(2, $retryingAuditLogger->recordAttempts);
        $this->assertSame($stockBefore - 1, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame($movementCountBefore + 1, DB::table('movimientos_inventario')->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'movimiento_id' => $movementId,
            'tipo_movimiento' => 'AJUSTE_SALIDA',
            'referencia_tipo' => 'AJUSTE_MANUAL',
            'referencia_id' => null,
            'cantidad' => 1,
            'observacion' => $observation,
        ]);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'AJUSTE_INVENTARIO')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movementId)
            ->where('resultado', 'EXITOSO')
            ->count());
    }

    public function test_direct_inventory_receipt_retries_a_deadlock_without_duplicate_stock_or_traces(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = '166667016';
        $lotNumber = 'MY20-RECEIPT-'.Str::uuid();
        $documentNumber = 'MY20-DOC-'.Str::uuid();
        $this->createOperator($userRut, $siteId);
        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $movementCountBefore = DB::table('movimientos_inventario')->count();

        $auditLogger = app(AuditLogger::class);
        $retryingAuditLogger = new class($auditLogger) extends AuditLogger
        {
            public int $recordAttempts = 0;

            public function __construct(private readonly AuditLogger $delegate) {}

            public function record(
                string $action,
                string $entity,
                ?int $recordId,
                string $result,
                array $details = [],
                ?string $actorRut = null
            ): void {
                $this->recordAttempts++;
                if ($this->recordAttempts === 1) {
                    $deadlock = new \PDOException('Deadlock found when trying to get lock', 40001);
                    throw new QueryException('mysql', 'insert into `auditoria`', [], $deadlock);
                }

                $this->delegate->record($action, $entity, $recordId, $result, $details, $actorRut);
            }
        };
        app()->instance(AuditLogger::class, $retryingAuditLogger);

        app(InventoryReceiptService::class)->receive([
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
            'cantidad_rechazada' => 0,
            'numero_lote' => $lotNumber,
            'fecha_vencimiento' => today()->addYear()->toDateString(),
            'fecha_recepcion' => now()->toDateTimeString(),
            'origen' => 'MY20 deadlock retry fixture',
            'documento_recepcion' => $documentNumber,
        ], $userRut);

        $lot = DB::table('lotes')->where('numero_lote', $lotNumber)->first(['lote_id']);
        $this->assertNotNull($lot);
        $this->assertSame(2, $retryingAuditLogger->recordAttempts);
        $this->assertSame(5.0, (float) DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame($movementCountBefore + 1, DB::table('movimientos_inventario')->count());
        $movement = DB::table('movimientos_inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('tipo_movimiento', 'RECEPCION')
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame('RECEPCION', $movement->referencia_tipo);
        $this->assertNull($movement->referencia_id);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'RECEPCION')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movement->movimiento_id)
            ->where('resultado', 'EXITOSO')
            ->count());
    }

    public function test_controlled_ledger_movement_retries_a_deadlock_without_duplicate_inventory_or_traces(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $categoryId = (int) DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = (int) DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'MY21-'.Str::upper(Str::random(8)),
            'nombre' => 'Medicamento controlado sintético',
            'sede_id' => $siteId,
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'tipo_producto' => 'MEDICAMENTO',
            'tipo_control_legal' => 'OTRO',
            'activo' => true,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'MY21-LOT-'.Str::uuid(),
            'fecha_vencimiento' => today()->addYear()->toDateString(),
        ]);
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);
        $userRut = '166667017';
        $this->createOperator($userRut, $siteId);
        $user = Usuario::query()->findOrFail($userRut);
        $this->actingAs($user);
        $controlledMovementCountBefore = DB::table('movimientos_controlados')->count();
        $inventoryMovementCountBefore = DB::table('movimientos_inventario')->count();

        $auditLogger = app(AuditLogger::class);
        $retryingAuditLogger = new class($auditLogger) extends AuditLogger
        {
            public int $recordAttempts = 0;

            public function __construct(private readonly AuditLogger $delegate) {}

            public function record(
                string $action,
                string $entity,
                ?int $recordId,
                string $result,
                array $details = [],
                ?string $actorRut = null
            ): void {
                $this->recordAttempts++;
                if ($this->recordAttempts === 1) {
                    $deadlock = new \PDOException('Deadlock found when trying to get lock', 40001);
                    throw new QueryException('mysql', 'insert into `auditoria`', [], $deadlock);
                }

                $this->delegate->record($action, $entity, $recordId, $result, $details, $actorRut);
            }
        };
        app()->instance(AuditLogger::class, $retryingAuditLogger);

        $controlledMovementId = app(\App\Services\ControlledLedger\ControlledLedgerMovementService::class)->store([
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_movimiento' => 'INGRESO',
            'cantidad' => 2,
            'observacion' => 'MY21 synthetic controlled-ledger retry',
        ], $user);

        $this->assertSame(2, $retryingAuditLogger->recordAttempts);
        $this->assertSame(7.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame($controlledMovementCountBefore + 1, DB::table('movimientos_controlados')->count());
        $this->assertSame($inventoryMovementCountBefore + 1, DB::table('movimientos_inventario')->count());
        $this->assertDatabaseHas('movimientos_controlados', [
            'movimiento_controlado_id' => $controlledMovementId,
            'lote_id' => $lotId,
            'tipo_movimiento' => 'INGRESO',
            'cantidad' => 2,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'tipo_movimiento' => 'RECEPCION',
            'cantidad' => 2,
            'referencia_tipo' => 'MOVIMIENTO_CONTROLADO',
            'referencia_id' => $controlledMovementId,
        ]);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'MOVIMIENTO_CONTROLADO')
            ->where('entidad', 'movimientos_controlados')
            ->where('registro_id', $controlledMovementId)
            ->where('resultado', 'FIRMADO')
            ->count());
    }

    public function test_controlled_ledger_retries_real_mysql_lock_timeouts_and_rolls_back_before_explicit_retry(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $categoryId = (int) DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = (int) DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'MY22-'.Str::upper(Str::random(8)),
            'nombre' => 'Medicamento controlado sintético',
            'sede_id' => $siteId,
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'tipo_producto' => 'MEDICAMENTO',
            'tipo_control_legal' => 'OTRO',
            'activo' => true,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'MY22-LOT-'.Str::uuid(),
            'fecha_vencimiento' => today()->addYear()->toDateString(),
        ]);
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $inventoryId = DB::table('inventario')->insertGetId([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);
        $userRut = '166667018';
        $this->createOperator($userRut, $siteId);
        $user = Usuario::query()->findOrFail($userRut);
        $this->actingAs($user);

        config(["database.connections.{$this->lockConnectionName}" => config('database.connections.mysql')]);
        $lockHolder = DB::connection($this->lockConnectionName);
        $lockHolder->beginTransaction();
        $lockedInventory = $lockHolder->table('inventario')
            ->where('inventario_id', $inventoryId)
            ->lockForUpdate()
            ->first();
        $this->assertNotNull($lockedInventory);
        $previousLockWaitTimeout = (int) DB::scalar('SELECT @@SESSION.innodb_lock_wait_timeout');
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $lotLockAttempts = 0;
        DB::listen(function (QueryExecuted $query) use (&$lotLockAttempts): void {
            if (str_contains(strtolower($query->sql), 'from `lotes`')
                && str_contains(strtolower($query->sql), 'for update')) {
                $lotLockAttempts++;
            }
        });

        $controlledMovementCountBefore = DB::table('movimientos_controlados')->count();
        $inventoryMovementCountBefore = DB::table('movimientos_inventario')->count();
        $auditCountBefore = DB::table('auditoria')->count();
        $timeoutFailure = null;
        try {
            app(\App\Services\ControlledLedger\ControlledLedgerMovementService::class)->store([
                'producto_id' => $productId,
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'tipo_movimiento' => 'INGRESO',
                'cantidad' => 2,
                'observacion' => 'MY22 lock-timeout retry',
            ], $user);
        } catch (QueryException $exception) {
            $timeoutFailure = $exception;
        } finally {
            if ($lockHolder->transactionLevel() > 0) {
                $lockHolder->rollBack();
            }
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.$previousLockWaitTimeout);
        }

        $this->assertNotNull($timeoutFailure);
        $this->assertStringContainsString('Lock wait timeout exceeded', $timeoutFailure->getMessage());
        $this->assertSame(3, $lotLockAttempts);
        $this->assertSame(5.0, (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad'));
        $this->assertSame($controlledMovementCountBefore, DB::table('movimientos_controlados')->count());
        $this->assertSame($inventoryMovementCountBefore, DB::table('movimientos_inventario')->count());
        $this->assertSame($auditCountBefore, DB::table('auditoria')->count());

        $controlledMovementId = app(\App\Services\ControlledLedger\ControlledLedgerMovementService::class)->store([
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_movimiento' => 'INGRESO',
            'cantidad' => 2,
            'observacion' => 'MY22 explicit retry after lock release',
        ], $user);

        $this->assertSame(7.0, (float) DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad'));
        $this->assertSame($controlledMovementCountBefore + 1, DB::table('movimientos_controlados')->count());
        $this->assertSame($inventoryMovementCountBefore + 1, DB::table('movimientos_inventario')->count());
        $this->assertSame($auditCountBefore + 1, DB::table('auditoria')->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_movimiento' => 'RECEPCION',
            'cantidad' => 2,
            'referencia_tipo' => 'MOVIMIENTO_CONTROLADO',
            'referencia_id' => $controlledMovementId,
        ]);
    }

    public function test_mysql_deadlock_rolls_back_the_victim_and_allows_an_explicit_operation_retry(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locations = DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->whereIn('tipo', ['BODEGA', 'VITRINA'])
            ->pluck('ubicacion_id', 'tipo');
        $inventoryIds = DB::table('inventario')
            ->where('lote_id', $lotId)
            ->whereIn('ubicacion_id', [$locations['BODEGA'], $locations['VITRINA']])
            ->pluck('inventario_id', 'ubicacion_id');
        $this->assertCount(2, $inventoryIds);
        $stockBefore = DB::table('inventario')
            ->whereIn('inventario_id', $inventoryIds->values())
            ->pluck('cantidad', 'ubicacion_id');
        $movementCountBefore = DB::table('movimientos_inventario')->count();
        $auditCountBefore = DB::table('auditoria')->count();
        $userRut = '166667014';
        $this->createOperator($userRut, $siteId);

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('mysql-deadlock-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', (string) $inventoryIds[$locations['BODEGA']],
                (string) $inventoryIds[$locations['VITRINA']],
            ],
            'worker-two' => [
                $runId, 'worker-two', (string) $inventoryIds[$locations['VITRINA']],
                (string) $inventoryIds[$locations['BODEGA']],
            ],
        ]);
        $deadlocks = collect($results)->where('status', 'deadlocked')->values();
        $successes = collect($results)->where('status', 'succeeded')->values();
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $deadlocks);
        $this->assertSame(1213, (int) $deadlocks->first()['mysql_error']);
        $this->assertCount(1, $successes);
        $this->assertSame($movementCountBefore, DB::table('movimientos_inventario')->count());
        $this->assertSame($auditCountBefore, DB::table('auditoria')->count());
        $this->assertSame((float) $stockBefore[$locations['BODEGA']], (float) DB::table('inventario')
            ->where('inventario_id', $inventoryIds[$locations['BODEGA']])
            ->value('cantidad'));
        $this->assertSame((float) $stockBefore[$locations['VITRINA']], (float) DB::table('inventario')
            ->where('inventario_id', $inventoryIds[$locations['VITRINA']])
            ->value('cantidad'));

        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $movementId = app(InventoryAdjustmentService::class)->adjust([
            'lote_id' => $lotId,
            'ubicacion_id' => $locations['BODEGA'],
            'tipo_ajuste' => 'ENTRADA',
            'cantidad' => 1,
            'motivo' => 'MY16-explicit-retry-after-deadlock',
        ], $userRut);
        $this->assertSame((float) $stockBefore[$locations['BODEGA']] + 1, (float) DB::table('inventario')
            ->where('inventario_id', $inventoryIds[$locations['BODEGA']])
            ->value('cantidad'));
        $this->assertSame($movementCountBefore + 1, DB::table('movimientos_inventario')->count());
        $this->assertSame($auditCountBefore + 1, DB::table('auditoria')->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'movimiento_id' => $movementId,
            'tipo_movimiento' => 'AJUSTE_ENTRADA',
            'cantidad' => 1,
            'observacion' => 'MY16-explicit-retry-after-deadlock',
        ]);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'AJUSTE_INVENTARIO')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movementId)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_receipt_uses_one_presentation_snapshot_when_catalog_conversion_changes_concurrently(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'DEMO-MED-001')->value('producto_id');
        $presentationId = DB::table('presentaciones_producto')->insertGetId([
            'producto_id' => $productId,
            'nombre' => 'MY13 presentación de prueba',
            'factor_conversion' => 10,
            'activo' => true,
        ]);
        $presentation = DB::table('presentaciones_producto')
            ->where('presentacion_id', $presentationId)
            ->first(['presentacion_id', 'factor_conversion']);
        $originalFactor = (float) $presentation->factor_conversion;
        $updatedFactor = $originalFactor + 1;
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = '166667016';
        $this->createOperator($userRut, $siteId);

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        config(["database.connections.{$this->lockConnectionName}" => config('database.connections.mysql')]);
        $lockHolder = DB::connection($this->lockConnectionName);
        $lockHolder->beginTransaction();
        $lockHolder->table('productos')->where('producto_id', $productId)->lockForUpdate()->first();
        $runId = (string) Str::uuid();
        $lotNumber = 'MY13-'.Str::upper(Str::random(10));
        $packageCount = 2;
        $results = $this->runConcurrentProcesses('inventory-receipt-concurrency-worker.php', [
            'receipt-worker' => [
                $runId,
                'receipt-worker',
                $userRut,
                (string) $siteId,
                (string) $productId,
                (string) $locationId,
                (string) $presentation->presentacion_id,
                (string) $packageCount,
                $lotNumber,
                today()->addYear()->toDateString(),
            ],
        ], function () use ($lockHolder, $presentation, $updatedFactor, $runId): void {
            $deadline = microtime(true) + 10;
            do {
                if (DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count() === 1) {
                    $lockHolder->table('presentaciones_producto')
                        ->where('presentacion_id', $presentation->presentacion_id)
                        ->update(['factor_conversion' => $updatedFactor]);
                    $lockHolder->commit();

                    return;
                }
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Receipt worker did not reach the catalog-change barrier.');
                }
                usleep(10000);
            } while (true);
        });

        $this->assertSame('succeeded', $results['receipt-worker']['status']);
        $this->assertSame(1, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $lot = DB::table('lotes')->where('numero_lote', $lotNumber)->first(['lote_id']);
        $this->assertNotNull($lot);
        $expectedBaseQuantity = $packageCount * $updatedFactor;
        $inventory = DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $locationId)
            ->first(['inventario_id', 'cantidad']);
        $this->assertNotNull($inventory);
        $this->assertSame($expectedBaseQuantity, (float) $inventory->cantidad);
        $movement = DB::table('movimientos_inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('tipo_movimiento', 'RECEPCION')
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame($expectedBaseQuantity, (float) $movement->cantidad);
        $this->assertSame((float) $packageCount, (float) $movement->cantidad_original);
        $this->assertSame((float) $packageCount, (float) $movement->cantidad_envases);
        $this->assertSame($updatedFactor, (float) $movement->factor_conversion);
        $this->assertNull($movement->referencia_id);
        $this->assertSame(1, DB::table('movimientos_inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('tipo_movimiento', 'RECEPCION')
            ->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'RECEPCION')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movement->movimiento_id)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_receipt_snapshot_remains_stable_when_catalog_update_waits_for_receipt(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'DEMO-MED-001')->value('producto_id');
        $presentationId = DB::table('presentaciones_producto')->insertGetId([
            'producto_id' => $productId,
            'nombre' => 'MY13 recepción primero',
            'factor_conversion' => 10,
            'activo' => true,
        ]);
        $originalFactor = 10.0;
        $updatedFactor = 11.0;
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = '166667017';
        $this->createOperator($userRut, $siteId);

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $lotNumber = 'MY13-'.Str::upper(Str::random(10));
        $packageCount = 2;
        $catalogSignalConnection = 'mysql_catalog_update_signal';
        config(["database.connections.{$catalogSignalConnection}" => config('database.connections.mysql')]);
        $catalogSignal = DB::connection($catalogSignalConnection);
        $receiptSnapshotCaptured = false;
        $results = $this->runConcurrentProcesses('inventory-catalog-update-concurrency-worker.php', [
            'catalog-worker' => [
                $runId,
                'catalog-ready',
                (string) $productId,
                (string) $presentationId,
                (string) $updatedFactor,
            ],
        ], function () use (
            $catalogSignal,
            $presentationId,
            $runId,
            $locationId,
            $userRut,
            $productId,
            $packageCount,
            $lotNumber,
            &$receiptSnapshotCaptured
        ): void {
            $deadline = microtime(true) + 15;
            do {
                if ($catalogSignal->table('dispensation_concurrency_barrier')
                    ->where('run_id', $runId)
                    ->where('worker_id', 'catalog-ready')
                    ->exists()) {
                    break;
                }
                if (microtime(true) >= $deadline) {
                    throw new \RuntimeException('Catalog update worker did not reach its start barrier.');
                }
                usleep(10000);
            } while (true);

            DB::listen(function (QueryExecuted $query) use (
                $catalogSignal,
                $runId,
                &$receiptSnapshotCaptured
            ): void {
                if ($receiptSnapshotCaptured
                    || ! str_contains(strtolower($query->sql), 'from `presentaciones_producto`')) {
                    return;
                }

                $receiptSnapshotCaptured = true;
                $catalogSignal->table('dispensation_concurrency_barrier')->insert([
                    'run_id' => $runId,
                    'worker_id' => 'release-update',
                ]);
            });

            $this->actingAs(Usuario::query()->findOrFail($userRut));
            app(InventoryReceiptService::class)->receive([
                'producto_id' => $productId,
                'ubicacion_id' => $locationId,
                'presentacion_id' => $presentationId,
                'cantidad_envases' => $packageCount,
                'unidades_sueltas' => 0,
                'cantidad_rechazada' => 0,
                'numero_lote' => $lotNumber,
                'fecha_vencimiento' => today()->addYear()->toDateString(),
                'fecha_recepcion' => now()->toDateTimeString(),
                'origen' => 'MY13 concurrent catalog fixture',
                'documento_recepcion' => 'DOC-'.$runId,
            ], $userRut);
        });

        $this->assertSame('succeeded', $results['catalog-worker']['status']);
        $this->assertTrue($receiptSnapshotCaptured);
        $this->assertSame($updatedFactor, (float) DB::table('presentaciones_producto')
            ->where('presentacion_id', $presentationId)
            ->value('factor_conversion'));
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $lot = DB::table('lotes')->where('numero_lote', $lotNumber)->first(['lote_id']);
        $this->assertNotNull($lot);
        $inventory = DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $locationId)
            ->first(['inventario_id', 'cantidad']);
        $this->assertNotNull($inventory);
        $this->assertSame($packageCount * $originalFactor, (float) $inventory->cantidad);
        $movement = DB::table('movimientos_inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('tipo_movimiento', 'RECEPCION')
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame($packageCount * $originalFactor, (float) $movement->cantidad);
        $this->assertSame($originalFactor, (float) $movement->factor_conversion);
        $this->assertNull($movement->referencia_id);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'RECEPCION')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movement->movimiento_id)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_stale_site_context_cannot_read_or_write_another_sites_inventory(): void
    {
        $localSiteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');
        $otherSiteId = (int) DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'MY14 sede alterna',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Dirección sintética MY14',
            'activa' => true,
        ]);
        $otherLocationId = (int) DB::table('ubicaciones')->insertGetId([
            'nombre' => 'MY14 bodega alterna',
            'tipo' => 'BODEGA',
            'sede_id' => $otherSiteId,
        ]);
        $productId = (int) DB::table('productos')->where('numero_serie', 'DEMO-MED-001')->value('producto_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $otherLocationId,
            'cantidad' => 8,
        ]);
        $localStock = (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('lotes.producto_id', $productId)
            ->where('ubicaciones.sede_id', $localSiteId)
            ->sum('inventario.cantidad');
        $movementCount = DB::table('movimientos_inventario')->count();
        $auditCount = DB::table('auditoria')->count();
        $userRut = '166667018';
        $this->createOperator($userRut, $localSiteId);
        $localUser = Usuario::query()->findOrFail($userRut);
        $this->actingAs($localUser);
        session(['active_sede_id' => $otherSiteId]);

        $stockQuery = app(InventoryStockQueryService::class);
        $localProduct = $stockQuery->products('DEMO-MED-001')
            ->getCollection()
            ->firstWhere('producto_id', $productId);
        $this->assertNotNull($localProduct);
        $this->assertSame($localStock, (float) $localProduct->cantidad_total);
        $this->assertNotContains($otherLocationId, $stockQuery->locations()->pluck('ubicacion_id')->all());

        try {
            app(InventoryAdjustmentService::class)->adjust([
                'lote_id' => $lotId,
                'ubicacion_id' => $otherLocationId,
                'tipo_ajuste' => 'ENTRADA',
                'cantidad' => 1,
                'motivo' => 'MY14-rechazo-contexto-sede',
            ], $userRut);
            $this->fail('A user assigned to another site must not adjust this inventory.');
        } catch (ModelNotFoundException) {
            $this->assertSame(8.0, (float) DB::table('inventario')
                ->where('lote_id', $lotId)
                ->where('ubicacion_id', $otherLocationId)
                ->value('cantidad'));
            $this->assertSame($movementCount, DB::table('movimientos_inventario')->count());
            $this->assertSame($auditCount, DB::table('auditoria')->count());
        }

        $gerencia = Usuario::query()->findOrFail('12345674');
        $this->assertTrue($gerencia->hasPermission('inventory.view_consolidated'));
        $this->actingAs($gerencia);
        session(['auditor_site_id' => $otherSiteId]);
        $this->assertSame($otherSiteId, app(SedeContext::class)->currentSedeId($gerencia));
        $this->assertContains($otherLocationId, app(InventoryStockQueryService::class)
            ->locations()
            ->pluck('ubicacion_id')
            ->all());
    }

    public function test_concurrent_dispensing_and_adjustment_cannot_overdraw_the_same_vitrine_stock(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['receta_id', 'paciente_rut']);
        $this->assertNotNull($prescription);
        $productId = (int) DB::table('receta_detalle')
            ->where('receta_id', $prescription->receta_id)
            ->value('producto_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'VITRINA')
            ->value('ubicacion_id');
        $initialStock = (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad');
        $this->assertSame(20.0, $initialStock);

        $users = ['166667011', '166667012'];
        foreach ($users as $userRut) {
            $this->createOperator($userRut, $siteId);
        }
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('dispensation-adjustment-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $users[0], (string) $siteId, 'dispense',
                (string) $prescription->paciente_rut, (string) $prescription->receta_id,
                (string) $productId, (string) $lotId, (string) $locationId, '10',
            ],
            'worker-two' => [
                $runId, 'worker-two', $users[1], (string) $siteId, 'adjust',
                (string) $prescription->paciente_rut, (string) $prescription->receta_id,
                (string) $productId, (string) $lotId, (string) $locationId, '15',
            ],
        ]);
        $successful = collect($results)->where('status', 'succeeded')->values();
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $successful);
        $this->assertCount(1, $rejected);
        $rejectionErrors = json_encode($rejected->first()['errors'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertTrue(
            str_contains($rejectionErrors, 'Sin stock FEFO suficiente')
            || str_contains($rejectionErrors, 'no puede superar las existencias físicas'),
            'Unexpected rejection reason: '.$rejectionErrors
        );
        $operation = $successful->first()['operation'];
        $expectedStock = $initialStock - ($operation === 'dispense' ? 10 : 15);
        $this->assertSame($expectedStock, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame(0, DB::table('inventario')->where('lote_id', $lotId)->where('cantidad', '<', 0)->count());

        if ($operation === 'dispense') {
            $deliveryId = (int) $successful->first()['delivery_id'];
            $this->assertSame(1, DB::table('entregas')
                ->where('receta_id', $prescription->receta_id)
                ->count());
            $this->assertDatabaseHas('movimientos_inventario', [
                'referencia_tipo' => 'ENTREGA',
                'referencia_id' => $deliveryId,
                'tipo_movimiento' => 'SALIDA',
                'cantidad' => 10,
            ]);
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'DISPENSACION')
                ->where('entidad', 'entregas')
                ->where('registro_id', $deliveryId)
                ->where('resultado', 'EXITOSO')
                ->count());
            $this->assertSame(0, DB::table('movimientos_inventario')
                ->where('tipo_movimiento', 'AJUSTE_SALIDA')
                ->where('observacion', 'CONC-MY10-'.$runId.'-worker-two')
                ->count());
        } else {
            $movementId = (int) $successful->first()['movement_id'];
            $this->assertSame(0, DB::table('entregas')->where('receta_id', $prescription->receta_id)->count());
            $this->assertDatabaseHas('movimientos_inventario', [
                'movimiento_id' => $movementId,
                'tipo_movimiento' => 'AJUSTE_SALIDA',
                'cantidad' => 15,
            ]);
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'AJUSTE_INVENTARIO')
                ->where('entidad', 'movimientos_inventario')
                ->where('registro_id', $movementId)
                ->where('resultado', 'EXITOSO')
                ->count());
            $this->assertSame(0, DB::table('movimientos_inventario')
                ->where('referencia_tipo', 'ENTREGA')
                ->whereIn('referencia_id', DB::table('entregas')->select('entrega_id')->where('receta_id', $prescription->receta_id))
                ->count());
        }
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_receipts_cannot_exceed_an_approved_replenishment_request(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $requesterRut = '166666669';
        $approverRut = '166666670';
        $receiverRut = '166666671';
        foreach ([$requesterRut, $approverRut, $receiverRut] as $rut) {
            $this->createOperator($rut, $siteId);
        }
        $this->grantSupplyPermissions([$requesterRut, $approverRut, $receiverRut], $siteId);

        $this->actingAs(Usuario::query()->findOrFail($requesterRut))
            ->withSession(['active_sede_id' => $siteId])
            ->post(route('supplies.requests.store'), [
                'motivo' => 'Prueba concurrente de recepción aprobada.',
                'detalles' => [[
                    'producto_id' => $productId,
                    'cantidad_solicitada' => 40,
                    'ubicacion_destino_id' => $locationId,
                ]],
            ])
            ->assertRedirect(route('supplies.requests.index'));

        $request = DB::table('solicitudes_reposicion')
            ->where('usuario_rut', $requesterRut)
            ->first(['solicitud_id', 'public_id']);
        $this->assertNotNull($request);
        $this->actingAs(Usuario::query()->findOrFail($approverRut))
            ->withSession(['active_sede_id' => $siteId]);
        $resolutionUrl = app(RecordAccessService::class)->signedRoute(
            'supplies.requests.resolve',
            'reposiciones',
            $request->public_id,
            ['requestPublicId' => $request->public_id],
            request()
        );
        $this->post($resolutionUrl, ['decision' => 'AUTORIZAR'])
            ->assertRedirect(route('supplies.requests.index'));
        $this->assertDatabaseHas('solicitudes_reposicion', [
            'solicitud_id' => $request->solicitud_id,
            'estado' => 'AUTORIZADA',
        ]);

        $this->actingAs(Usuario::query()->findOrFail($receiverRut))
            ->withSession(['active_sede_id' => $siteId]);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('supply-receipt-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $receiverRut, (string) $siteId, (string) $request->solicitud_id,
                (string) $productId, (string) $locationId, '40',
            ],
            'worker-two' => [
                $runId, 'worker-two', $receiverRut, (string) $siteId, (string) $request->solicitud_id,
                (string) $productId, (string) $locationId, '40',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $successful = collect($results)->where('status', 'succeeded')->values();
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertCount(1, $successful);
        $this->assertCount(1, $rejected);
        $rejectionMessages = collect($rejected->first()['errors'])->flatten();
        $this->assertSame('La solicitud no está autorizada o ya fue atendida, rechazada o cancelada.', $rejectionMessages->first());
        $this->assertDatabaseHas('solicitudes_reposicion', [
            'solicitud_id' => $request->solicitud_id,
            'estado' => 'ATENDIDA',
        ]);
        $this->assertSame(1, DB::table('remesas')->where('solicitud_id', $request->solicitud_id)->count());
        $shipment = DB::table('remesas')->where('solicitud_id', $request->solicitud_id)->first();
        $this->assertNotNull($shipment);
        $detail = DB::table('remesa_detalle')->where('remesa_id', $shipment->remesa_id)->first();
        $this->assertNotNull($detail);
        $this->assertSame(40.0, (float) $detail->cantidad_aceptada);
        $this->assertSame(1, DB::table('lotes')->where('numero_lote', 'like', 'CONC-'.$runId.'-%')->count());
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $detail->lote_id,
            'ubicacion_id' => $locationId,
            'cantidad' => 40,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'referencia_tipo' => 'REMESA',
            'referencia_id' => $shipment->remesa_id,
            'tipo_movimiento' => 'RECEPCION',
            'cantidad' => 40,
        ]);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'RECEPCION_REMESA')
            ->where('entidad', 'remesas')
            ->where('registro_id', $shipment->remesa_id)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_automatic_replenishment_creates_only_one_open_request(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-003')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $stock = DB::table('vw_stock_producto_ubicacion')
            ->where('sede_id', $siteId)
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->first(['stock_disponible']);
        $this->assertNotNull($stock);
        DB::table('stock_minimos_ubicacion')->updateOrInsert(
            ['producto_id' => $productId, 'ubicacion_id' => $locationId],
            ['stock_minimo' => (float) $stock->stock_disponible + 1]
        );
        $stock = DB::table('vw_stock_producto_ubicacion')
            ->where('sede_id', $siteId)
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->first(['stock_disponible', 'stock_minimo']);
        $this->assertNotNull($stock);
        $this->assertTrue((float) $stock->stock_minimo > (float) $stock->stock_disponible);
        $this->assertFalse(DB::table('solicitudes_reposicion')
            ->where('sede_id', $siteId)
            ->whereIn('estado', ['SOLICITADA', 'AUTORIZADA', 'PARCIALMENTE_ATENDIDA'])
            ->join('solicitud_reposicion_detalle', 'solicitud_reposicion_detalle.solicitud_id', '=', 'solicitudes_reposicion.solicitud_id')
            ->where('solicitud_reposicion_detalle.producto_id', $productId)
            ->where(function ($query) use ($locationId): void {
                $query->whereNull('solicitud_reposicion_detalle.ubicacion_destino_id')
                    ->orWhere('solicitud_reposicion_detalle.ubicacion_destino_id', $locationId);
            })
            ->exists());

        $userRut = '166666672';
        $this->createOperator($userRut, $siteId);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $requestCountBefore = DB::table('solicitudes_reposicion')->count();
        $results = $this->runConcurrentProcesses('stock-replenishment-concurrency-worker.php', [
            'worker-one' => [$runId, 'worker-one', $userRut, (string) $siteId, (string) $productId, (string) $locationId],
            'worker-two' => [$runId, 'worker-two', $userRut, (string) $siteId, (string) $productId, (string) $locationId],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(2, collect($results)->where('status', 'succeeded'));
        $this->assertSame($requestCountBefore + 1, DB::table('solicitudes_reposicion')->count());
        $request = DB::table('solicitudes_reposicion')
            ->where('sede_id', $siteId)
            ->where('origen_solicitud', 'AUTOMATICA')
            ->where('motivo', 'Reposición sugerida automáticamente por stock mínimo.')
            ->orderByDesc('solicitud_id')
            ->first();
        $this->assertNotNull($request);
        $this->assertSame(1, DB::table('solicitud_reposicion_detalle')
            ->where('solicitud_id', $request->solicitud_id)
            ->where('producto_id', $productId)
            ->where('ubicacion_destino_id', $locationId)
            ->count());
        $this->assertSame(
            round((float) $stock->stock_minimo - (float) $stock->stock_disponible, 2),
            round((float) DB::table('solicitud_reposicion_detalle')
                ->where('solicitud_id', $request->solicitud_id)
                ->value('cantidad_solicitada'), 2)
        );
        $this->assertSame(1, DB::table('historial_solicitudes')
            ->where('tipo_solicitud', 'REPOSICION')
            ->where('solicitud_id', $request->solicitud_id)
            ->where('estado_nuevo', 'SOLICITADA')
            ->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'REPOSICION_AUTOMATICA')
            ->where('entidad', 'solicitudes_reposicion')
            ->where('registro_id', $request->solicitud_id)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_stock_alert_refresh_does_not_restore_a_stale_level_after_dispensing(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'DEMO-MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'VITRINA')
            ->value('ubicacion_id');
        $stock = DB::table('vw_stock_producto_ubicacion')
            ->where('sede_id', $siteId)
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->first(['stock_disponible']);
        $this->assertNotNull($stock);
        $this->assertGreaterThanOrEqual(2, (float) $stock->stock_disponible);
        DB::table('stock_minimos_ubicacion')->updateOrInsert(
            ['producto_id' => $productId, 'ubicacion_id' => $locationId],
            ['stock_minimo' => (float) $stock->stock_disponible + 1]
        );
        app(StockAlertService::class)->refreshConfiguredStockAlerts();

        $alert = DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->whereNull('resuelta_at')
            ->first(['alerta_id', 'nivel_actual']);
        $this->assertNotNull($alert);
        $this->assertSame((float) $stock->stock_disponible, (float) $alert->nivel_actual);

        $prescription = DB::table('recetas')
            ->where('numero_receta', 'DEMO-REC-001')
            ->first(['receta_id', 'paciente_rut']);
        $this->assertNotNull($prescription);
        $userRut = '166667008';
        $this->createOperator($userRut, $siteId);
        $this->actingAs(Usuario::query()->findOrFail($userRut));

        config(["database.connections.{$this->lockConnectionName}" => config('database.connections.mysql')]);
        $lockHolder = DB::connection($this->lockConnectionName);
        $lockHolder->beginTransaction();
        $this->assertNotNull($lockHolder->table('productos')
            ->where('producto_id', $productId)
            ->lockForUpdate()
            ->first(['producto_id']));

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $deliveryId = null;
        $results = $this->runConcurrentProcesses('stock-alert-concurrency-worker.php', [
            'worker-one' => [$runId],
        ], function () use ($runId, $lockHolder, $productId, $prescription, &$deliveryId): void {
            $deadline = microtime(true) + 15;
            $lockWaitObserved = false;
            do {
                $workerConnectionId = DB::table('dispensation_concurrency_barrier')
                    ->where('run_id', $runId)
                    ->value('worker_id');
                if ($workerConnectionId !== null) {
                    $process = DB::selectOne(
                        'SELECT INFO AS info FROM information_schema.PROCESSLIST WHERE ID = ?',
                        [(int) $workerConnectionId]
                    );
                    $query = strtolower((string) ($process->info ?? ''));
                    if (str_contains($query, 'productos') && str_contains($query, 'for update')) {
                        $lockWaitObserved = true;
                        break;
                    }
                }
                if (microtime(true) >= $deadline) {
                    break;
                }
                usleep(10000);
            } while (true);

            $this->assertTrue($lockWaitObserved, 'El recálculo debe esperar por el bloqueo del producto.');
            $defaultConnection = DB::getDefaultConnection();
            DB::setDefaultConnection($this->lockConnectionName);
            try {
                $delivery = app(DispensationStoreAction::class)->store([
                    'paciente_rut' => $prescription->paciente_rut,
                    'receta_id' => $prescription->receta_id,
                    'detalles' => [['producto_id' => $productId, 'cantidad' => 2]],
                ]);
                $deliveryId = (int) $delivery['delivery_id'];
            } finally {
                DB::setDefaultConnection($defaultConnection);
            }
            $lockHolder->commit();
        });

        $this->assertCount(1, collect($results)->where('status', 'succeeded'));
        $this->assertNotNull($deliveryId);
        $finalStock = (float) DB::table('vw_stock_producto_ubicacion')
            ->where('sede_id', $siteId)
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->value('stock_disponible');
        $this->assertSame((float) $stock->stock_disponible - 2, $finalStock);
        $this->assertDatabaseHas('movimientos_inventario', [
            'referencia_tipo' => 'ENTREGA',
            'referencia_id' => $deliveryId,
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 2,
        ]);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'DISPENSACION')
            ->where('entidad', 'entregas')
            ->where('registro_id', $deliveryId)
            ->where('resultado', 'EXITOSO')
            ->count());
        $this->assertSame($finalStock, (float) DB::table('alertas')
            ->where('alerta_id', $alert->alerta_id)
            ->value('nivel_actual'));
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_transfers_from_distinct_sources_preserve_inventory_movements_and_audit(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locations = DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->whereIn('tipo', ['BODEGA', 'VITRINA', 'CARRO_PARO'])
            ->pluck('ubicacion_id', 'tipo');
        $sourceOneId = (int) $locations['BODEGA'];
        $sourceTwoId = (int) $locations['VITRINA'];
        $destinationId = (int) $locations['CARRO_PARO'];
        $this->assertSame(75.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceOneId)
            ->value('cantidad'));
        $this->assertSame(20.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceTwoId)
            ->value('cantidad'));
        $this->assertDatabaseMissing('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $destinationId,
        ]);

        $userRut = '166666673';
        $this->createOperator($userRut, $siteId);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('inventory-transfer-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $userRut, (string) $siteId, (string) $lotId,
                (string) $sourceOneId, (string) $destinationId, '10',
            ],
            'worker-two' => [
                $runId, 'worker-two', $userRut, (string) $siteId, (string) $lotId,
                (string) $sourceTwoId, (string) $destinationId, '10',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(2, collect($results)->where('status', 'succeeded'));
        $this->assertSame(65.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceOneId)
            ->value('cantidad'));
        $this->assertSame(10.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceTwoId)
            ->value('cantidad'));
        $this->assertSame(20.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $destinationId)
            ->value('cantidad'));

        $observations = ['CONC-MY08-'.$runId.'-worker-one', 'CONC-MY08-'.$runId.'-worker-two'];
        $transfers = DB::table('traspasos_inventario')
            ->whereIn('observacion', $observations)
            ->get(['traspaso_id', 'observacion']);
        $this->assertCount(2, $transfers);
        $transferIds = $transfers->pluck('traspaso_id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertSame(2, DB::table('traspaso_detalle')
            ->whereIn('traspaso_id', $transferIds)
            ->where('lote_id', $lotId)
            ->where('cantidad', 10)
            ->count());
        foreach ($transfers as $transfer) {
            $transferId = (int) $transfer->traspaso_id;
            $outLocationId = str_ends_with($transfer->observacion, 'worker-one') ? $sourceOneId : $sourceTwoId;
            $this->assertSame(2, DB::table('movimientos_inventario')
                ->where('referencia_tipo', 'TRASPASO')
                ->where('referencia_id', $transferId)
                ->count());
            $this->assertDatabaseHas('movimientos_inventario', [
                'referencia_tipo' => 'TRASPASO',
                'referencia_id' => $transferId,
                'ubicacion_id' => $outLocationId,
                'tipo_movimiento' => 'TRASPASO_SALIDA',
                'cantidad' => 10,
            ]);
            $this->assertDatabaseHas('movimientos_inventario', [
                'referencia_tipo' => 'TRASPASO',
                'referencia_id' => $transferId,
                'ubicacion_id' => $destinationId,
                'tipo_movimiento' => 'TRASPASO_ENTRADA',
                'cantidad' => 10,
            ]);
            $this->assertDatabaseHas('historial_solicitudes', [
                'tipo_solicitud' => 'TRASPASO_INVENTARIO',
                'solicitud_id' => $transferId,
                'estado_nuevo' => 'REALIZADO',
                'usuario_rut' => $userRut,
            ]);
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'TRASPASO')
                ->where('entidad', 'inventario')
                ->where('registro_id', $transferId)
                ->where('resultado', 'EXITOSO')
                ->count());
        }
        $this->assertSame(0, DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('cantidad', '<', 0)
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_inventory_adjustments_are_serialized_with_matching_movements_and_audit(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $initialStock = (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad');
        $this->assertSame(75.0, $initialStock);

        $userRut = '166666674';
        $this->createOperator($userRut, $siteId);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('inventory-adjustment-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $userRut, (string) $siteId, (string) $lotId, (string) $locationId, '10',
            ],
            'worker-two' => [
                $runId, 'worker-two', $userRut, (string) $siteId, (string) $lotId, (string) $locationId, '10',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(2, collect($results)->where('status', 'succeeded'));
        $movementIds = collect($results)->pluck('movement_id')->map(static fn ($id): int => (int) $id)->all();
        $this->assertCount(2, array_unique($movementIds));
        $this->assertSame($initialStock + 20, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame(2, DB::table('movimientos_inventario')
            ->whereIn('movimiento_id', $movementIds)
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->where('tipo_movimiento', 'AJUSTE_ENTRADA')
            ->where('cantidad', 10)
            ->count());
        $this->assertSame(2, DB::table('auditoria')
            ->where('accion', 'AJUSTE_INVENTARIO')
            ->where('entidad', 'movimientos_inventario')
            ->whereIn('registro_id', $movementIds)
            ->where('resultado', 'EXITOSO')
            ->count());
        $this->assertSame(0, DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('cantidad', '<', 0)
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_transfer_and_exit_adjustment_cannot_overdraw_shared_inventory(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $locations = DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->whereIn('tipo', ['BODEGA', 'CARRO_PARO'])
            ->pluck('ubicacion_id', 'tipo');
        $sourceId = (int) $locations['BODEGA'];
        $destinationId = (int) $locations['CARRO_PARO'];
        $initialStock = (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceId)
            ->value('cantidad');
        $this->assertSame(75.0, $initialStock);
        $this->assertDatabaseMissing('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $destinationId,
        ]);

        $userRut = '166666675';
        $this->createOperator($userRut, $siteId);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('inventory-transfer-adjustment-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $userRut, (string) $siteId, 'transfer', (string) $lotId,
                (string) $sourceId, (string) $destinationId, '50',
            ],
            'worker-two' => [
                $runId, 'worker-two', $userRut, (string) $siteId, 'adjustment', (string) $lotId,
                (string) $sourceId, (string) $destinationId, '40',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $successful = collect($results)->where('status', 'succeeded')->values();
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertCount(1, $successful);
        $this->assertCount(1, $rejected);
        $successfulOperation = $successful->first()['operation'];
        $this->assertContains($successfulOperation, ['transfer', 'adjustment']);
        $rejectionMessages = collect($rejected->first()['errors'])->flatten();
        $this->assertTrue(
            $rejectionMessages->contains('La ubicación de origen no tiene stock suficiente.')
            || $rejectionMessages->contains('El ajuste de salida no puede superar las existencias físicas de esa ubicación.')
        );
        $successfulQuantity = $successfulOperation === 'transfer' ? 50.0 : 40.0;
        $this->assertSame($initialStock - $successfulQuantity, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $sourceId)
            ->value('cantidad'));
        $this->assertSame(
            $successfulOperation === 'transfer' ? 2 : 1,
            DB::table('movimientos_inventario')
                ->where('observacion', 'like', 'CONC-MY08-'.$runId.'-%')
                ->count()
        );
        $this->assertSame(0, DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('cantidad', '<', 0)
            ->count());

        $transferObservation = 'CONC-MY08-'.$runId.'-worker-one';
        if ($successfulOperation === 'transfer') {
            $transfer = DB::table('traspasos_inventario')->where('observacion', $transferObservation)->first();
            $this->assertNotNull($transfer);
            $this->assertDatabaseHas('inventario', [
                'lote_id' => $lotId,
                'ubicacion_id' => $destinationId,
                'cantidad' => 50,
            ]);
            $this->assertSame(2, DB::table('movimientos_inventario')
                ->where('referencia_tipo', 'TRASPASO')
                ->where('referencia_id', $transfer->traspaso_id)
                ->count());
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'TRASPASO')
                ->where('registro_id', $transfer->traspaso_id)
                ->where('resultado', 'EXITOSO')
                ->count());
            $this->assertDatabaseHas('historial_solicitudes', [
                'tipo_solicitud' => 'TRASPASO_INVENTARIO',
                'solicitud_id' => $transfer->traspaso_id,
                'estado_nuevo' => 'REALIZADO',
                'usuario_rut' => $userRut,
            ]);
        } else {
            $adjustment = $successful->first();
            $this->assertDatabaseMissing('inventario', [
                'lote_id' => $lotId,
                'ubicacion_id' => $destinationId,
            ]);
            $this->assertDatabaseHas('movimientos_inventario', [
                'movimiento_id' => $adjustment['movement_id'],
                'tipo_movimiento' => 'AJUSTE_SALIDA',
                'cantidad' => 40,
                'referencia_tipo' => 'AJUSTE_MANUAL',
                'referencia_id' => null,
            ]);
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'AJUSTE_INVENTARIO')
                ->where('entidad', 'movimientos_inventario')
                ->where('registro_id', $adjustment['movement_id'])
                ->where('resultado', 'EXITOSO')
                ->count());
        }
        $this->assertSame(
            $successfulOperation === 'transfer' ? 1 : 0,
            DB::table('traspasos_inventario')
                ->where('observacion', 'like', 'CONC-MY08-'.$runId.'-%')
                ->count()
        );
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_quarantine_releases_cannot_exceed_the_pending_quantity(): void
    {
        Storage::fake('local');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $userRut = '166666676';
        $this->createOperator($userRut, $siteId);
        $this->grantSupplyPermissions([$userRut], $siteId);
        $runId = (string) Str::uuid();
        $this->actingAs(Usuario::query()->findOrFail($userRut))
            ->withSession(['active_sede_id' => $siteId])
            ->post(route('supplies.receive'), [
                'codigo_remesa' => 'CONC-QUARANTINE-'.$runId,
                'origen' => 'Proveedor de prueba',
                'fecha_recepcion' => now()->subMinute()->format('Y-m-d H:i:s'),
                'justificacion_sin_solicitud' => 'Prueba de liberación concurrente de cuarentena.',
                'autoriza_sin_solicitud' => '1',
                'documentos' => [UploadedFile::fake()->create('respaldo.pdf', 12, 'application/pdf')],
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
                    'producto_id' => $productId,
                    'ubicacion_id' => $locationId,
                    'numero_lote' => 'CONC-QUARANTINE-LOT-'.$runId,
                    'fecha_vencimiento' => now()->addYear()->toDateString(),
                    'cantidad' => 10,
                    'cantidad_cuarentena' => 10,
                    'motivo_cuarentena' => 'Inspección concurrente.',
                ]],
            ])
            ->assertRedirect(route('supplies.index'));

        $shipment = DB::table('remesas')->where('codigo_remesa', 'CONC-QUARANTINE-'.$runId)->first();
        $this->assertNotNull($shipment);
        $detail = DB::table('remesa_detalle')->where('remesa_id', $shipment->remesa_id)->first();
        $this->assertNotNull($detail);
        $this->assertSame(10.0, (float) $detail->cantidad_cuarentena);
        $this->assertDatabaseMissing('inventario', [
            'lote_id' => $detail->lote_id,
            'ubicacion_id' => $locationId,
        ]);

        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $results = $this->runConcurrentProcesses('quarantine-release-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $userRut, (string) $siteId, $shipment->public_id,
                (string) $detail->remesa_detalle_id, '7',
            ],
            'worker-two' => [
                $runId, 'worker-two', $userRut, (string) $siteId, $shipment->public_id,
                (string) $detail->remesa_detalle_id, '7',
            ],
        ]);

        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $successful = collect($results)->where('status', 'succeeded')->values();
        $rejected = collect($results)->where('status', 'rejected')->values();
        $this->assertCount(1, $successful);
        $this->assertCount(1, $rejected);
        $this->assertSame(
            'La cantidad supera el saldo pendiente de resolución.',
            collect($rejected->first()['errors'])->flatten()->first()
        );
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $detail->lote_id,
            'ubicacion_id' => $locationId,
            'cantidad' => 7,
        ]);
        $this->assertDatabaseHas('remesa_detalle', [
            'remesa_detalle_id' => $detail->remesa_detalle_id,
            'cantidad_aceptada' => 7,
            'cantidad_rechazada' => 0,
            'cantidad_cuarentena' => 3,
        ]);
        $this->assertDatabaseHas('remesas', [
            'remesa_id' => $shipment->remesa_id,
            'estado_recepcion' => 'EN_CUARENTENA',
        ]);
        $this->assertSame(1, DB::table('resoluciones_recepcion')
            ->join('remesa_detalle', 'remesa_detalle.remesa_detalle_id', '=', 'resoluciones_recepcion.remesa_detalle_id')
            ->where('remesa_detalle.remesa_id', $shipment->remesa_id)
            ->where('resoluciones_recepcion.remesa_detalle_id', $detail->remesa_detalle_id)
            ->where('resoluciones_recepcion.decision', 'LIBERAR_CUARENTENA')
            ->where('resoluciones_recepcion.cantidad', 7)
            ->count());
        $movement = DB::table('movimientos_inventario')
            ->where('referencia_tipo', 'REMESA')
            ->where('referencia_id', $shipment->remesa_id)
            ->where('tipo_movimiento', 'RECEPCION')
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame(7.0, (float) $movement->cantidad);
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'RESOLUCION_RECEPCION')
            ->where('entidad', 'remesa_detalle')
            ->where('registro_id', $detail->remesa_detalle_id)
            ->where('resultado', 'LIBERAR_CUARENTENA')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_unidosis_preparation_retries_create_only_one_preparation(): void
    {
        $scenario = $this->createUnidosisConcurrencyScenario(['166667001', '166667002']);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $quantity = 2;
        $workers = [];
        foreach (['worker-one' => '166667001', 'worker-two' => '166667002'] as $workerId => $userRut) {
            $workers[$workerId] = [
                $runId,
                $workerId,
                $userRut,
                (string) $scenario['site_id'],
                'prepare',
                (string) $scenario['treatment_id'],
                (string) $scenario['prescription_id'],
                (string) $scenario['prescription_detail_id'],
                $scenario['patient_rut'],
                (string) $scenario['product_id'],
                today()->toDateString(),
                'Mañana',
                (string) $quantity,
            ];
        }

        $results = $this->runConcurrentProcesses('unidosis-concurrency-worker.php', $workers);
        $successes = collect($results)->where('status', 'succeeded')->values();
        $rejections = collect($results)->where('status', 'rejected')->values();
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $successes, json_encode($results));
        $this->assertCount(1, $rejections);
        $this->assertStringContainsString('Ya existe una preparación', json_encode($rejections->first()['errors'], JSON_UNESCAPED_UNICODE));

        $preparationId = (int) $successes->first()['preparation_id'];
        $this->assertSame(1, DB::table('preparaciones_unidosis')
            ->where('tratamiento_id', $scenario['treatment_id'])
            ->whereDate('fecha_preparacion', today()->toDateString())
            ->where('periodo', 'Mañana')
            ->count());
        $this->assertSame((float) $quantity, (float) DB::table('preparacion_unidosis_detalle')
            ->where('preparacion_id', $preparationId)
            ->sum('cantidad'));
        $this->assertSame(1, DB::table('rotulos_unidosis')
            ->join('preparacion_unidosis_detalle', 'preparacion_unidosis_detalle.preparacion_detalle_id', '=', 'rotulos_unidosis.preparacion_detalle_id')
            ->where('preparacion_unidosis_detalle.preparacion_id', $preparationId)
            ->count());
        $this->assertSame($scenario['cart_stock_before'] - $quantity, (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $scenario['product_id'])
            ->where('inventario.ubicacion_id', $scenario['cart_location_id'])
            ->sum('inventario.cantidad'));
        $this->assertSame((float) $quantity, (float) DB::table('movimientos_inventario')
            ->where('referencia_tipo', 'PREPARACION_UNIDOSIS')
            ->where('referencia_id', $preparationId)
            ->where('tipo_movimiento', 'SALIDA')
            ->sum('cantidad'));
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'PREPARACION_UNIDOSIS')
            ->where('entidad', 'preparaciones_unidosis')
            ->where('registro_id', $preparationId)
            ->where('resultado', 'EXITOSO')
            ->count());
        $this->assertSame(0, DB::table('entregas')->where('receta_id', $scenario['prescription_id'])->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_unidosis_preparation_and_dispensing_compete_for_the_same_prescription_balance(): void
    {
        $scenario = $this->createUnidosisConcurrencyScenario(['166667003', '166667004']);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $quantity = 15;
        $preparationDate = today()->toDateString();
        $results = $this->runConcurrentProcesses('unidosis-concurrency-worker.php', [
            'worker-one' => [
                $runId,
                'worker-one',
                '166667003',
                (string) $scenario['site_id'],
                'prepare',
                (string) $scenario['treatment_id'],
                (string) $scenario['prescription_id'],
                (string) $scenario['prescription_detail_id'],
                $scenario['patient_rut'],
                (string) $scenario['product_id'],
                $preparationDate,
                'Mañana',
                (string) $quantity,
            ],
            'worker-two' => [
                $runId,
                'worker-two',
                '166667004',
                (string) $scenario['site_id'],
                'dispense',
                (string) $scenario['treatment_id'],
                (string) $scenario['prescription_id'],
                (string) $scenario['prescription_detail_id'],
                $scenario['patient_rut'],
                (string) $scenario['product_id'],
                $preparationDate,
                'Mañana',
                (string) $quantity,
            ],
        ]);
        $successes = collect($results)->where('status', 'succeeded')->values();
        $rejections = collect($results)->where('status', 'rejected')->values();
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $successes);
        $this->assertCount(1, $rejections);
        $accountedQuantity = (float) DB::table('preparacion_unidosis_detalle')
            ->join('preparaciones_unidosis', 'preparaciones_unidosis.preparacion_id', '=', 'preparacion_unidosis_detalle.preparacion_id')
            ->where('preparaciones_unidosis.receta_id', $scenario['prescription_id'])
            ->where('preparaciones_unidosis.estado', '<>', 'ANULADA')
            ->sum('preparacion_unidosis_detalle.cantidad')
            + (float) DB::table('entrega_detalle')
                ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
                ->where('entregas.receta_id', $scenario['prescription_id'])
                ->where('entregas.estado', 'CONFIRMADA')
                ->sum('entrega_detalle.cantidad');
        $prescribedQuantity = (float) DB::table('receta_detalle')
            ->where('receta_detalle_id', $scenario['prescription_detail_id'])
            ->value('cantidad_indicada');
        $this->assertSame((float) $quantity, $accountedQuantity);
        $this->assertLessThanOrEqual($prescribedQuantity, $accountedQuantity);

        $preparations = DB::table('preparaciones_unidosis')
            ->where('receta_id', $scenario['prescription_id'])
            ->count();
        $deliveries = DB::table('entregas')->where('receta_id', $scenario['prescription_id'])->count();
        $this->assertSame(1, $preparations + $deliveries);

        if ($successes->first()['operation'] === 'prepare') {
            $preparationId = (int) $successes->first()['preparation_id'];
            $this->assertSame(1, $preparations);
            $this->assertSame(0, $deliveries);
            $this->assertSame($scenario['cart_stock_before'] - $quantity, (float) DB::table('inventario')
                ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                ->where('lotes.producto_id', $scenario['product_id'])
                ->where('inventario.ubicacion_id', $scenario['cart_location_id'])
                ->sum('inventario.cantidad'));
            $this->assertSame($scenario['vitrina_stock_before'], (float) DB::table('inventario')
                ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                ->where('lotes.producto_id', $scenario['product_id'])
                ->where('inventario.ubicacion_id', $scenario['vitrina_location_id'])
                ->sum('inventario.cantidad'));
            $this->assertSame((float) $quantity, (float) DB::table('movimientos_inventario')
                ->where('referencia_tipo', 'PREPARACION_UNIDOSIS')
                ->where('referencia_id', $preparationId)
                ->sum('cantidad'));
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'PREPARACION_UNIDOSIS')
                ->where('registro_id', $preparationId)
                ->where('resultado', 'EXITOSO')
                ->count());
        } else {
            $deliveryId = (int) $successes->first()['delivery_id'];
            $this->assertSame('dispense', $successes->first()['operation']);
            $this->assertSame(0, $preparations);
            $this->assertSame(1, $deliveries);
            $this->assertSame($scenario['cart_stock_before'], (float) DB::table('inventario')
                ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                ->where('lotes.producto_id', $scenario['product_id'])
                ->where('inventario.ubicacion_id', $scenario['cart_location_id'])
                ->sum('inventario.cantidad'));
            $this->assertSame($scenario['vitrina_stock_before'] - $quantity, (float) DB::table('inventario')
                ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                ->where('lotes.producto_id', $scenario['product_id'])
                ->where('inventario.ubicacion_id', $scenario['vitrina_location_id'])
                ->sum('inventario.cantidad'));
            $this->assertSame((float) $quantity, (float) DB::table('movimientos_inventario')
                ->where('referencia_tipo', 'ENTREGA')
                ->where('referencia_id', $deliveryId)
                ->sum('cantidad'));
            $this->assertSame(1, DB::table('auditoria')
                ->where('accion', 'DISPENSACION')
                ->where('registro_id', $deliveryId)
                ->where('resultado', 'EXITOSO')
                ->count());
        }

        $this->assertSame(1, $rejections->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_adjustment_approvals_resolve_a_request_only_once(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $requesterRut = '166667005';
        $firstApproverRut = '166667006';
        $secondApproverRut = '166667007';
        foreach ([$requesterRut, $firstApproverRut, $secondApproverRut] as $userRut) {
            $this->createOperator($userRut, $siteId);
        }
        $lot = DB::table('lotes')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->where('productos.numero_serie', 'MED-001')
            ->where('lotes.estado', 'ACTIVO')
            ->whereDate('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->orderBy('lotes.lote_id')
            ->first(['lotes.lote_id']);
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $this->assertNotNull($lot);

        $this->actingAs(Usuario::query()->findOrFail($requesterRut));
        $requestId = app(InventoryAdjustmentService::class)->requestAdjustment([
            'lote_id' => $lot->lote_id,
            'ubicacion_id' => $locationId,
            'tipo_ajuste' => 'ENTRADA',
            'cantidad' => 5,
            'motivo' => 'Competencia de aprobación para MY-07.',
        ], $requesterRut);
        $groupId = (int) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $requestId)
            ->value('grupo_ajuste_id');
        $stockBefore = (float) DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad');
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('adjustment-resolution-concurrency-worker.php', [
            'worker-one' => [$runId, 'worker-one', $firstApproverRut, (string) $siteId, (string) $requestId],
            'worker-two' => [$runId, 'worker-two', $secondApproverRut, (string) $siteId, (string) $requestId],
        ]);
        $successes = collect($results)->where('status', 'succeeded')->values();
        $rejections = collect($results)->where('status', 'rejected')->values();
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $successes, json_encode($results));
        $this->assertCount(1, $rejections);
        $this->assertStringContainsString(
            'Esta solicitud ya fue resuelta',
            json_encode($rejections->first()['errors'], JSON_UNESCAPED_UNICODE)
        );
        $this->assertSame('APROBADA', DB::table('solicitudes_ajuste_grupos')
            ->where('grupo_ajuste_id', $groupId)
            ->value('estado'));
        $this->assertSame('APROBADA', DB::table('solicitudes_ajuste_grupos')
            ->where('grupo_ajuste_id', $groupId)
            ->value('estado'));
        $this->assertSame($stockBefore + 5, (float) DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame(1, DB::table('movimientos_inventario')
            ->where('referencia_tipo', 'SOLICITUD_AJUSTE')
            ->where('referencia_id', $requestId)
            ->where('tipo_movimiento', 'AJUSTE_ENTRADA')
            ->where('cantidad', 5)
            ->count());
        $this->assertSame(1, DB::table('historial_solicitudes')
            ->where('tipo_solicitud', 'AJUSTE_INVENTARIO')
            ->where('solicitud_id', $groupId)
            ->where('estado_nuevo', 'APROBADA')
            ->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'AUTORIZACION_AJUSTE_INVENTARIO')
            ->where('entidad', 'solicitudes_ajuste_inventario')
            ->where('registro_id', $requestId)
            ->where('resultado', 'APROBADA')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    public function test_concurrent_cart_paro_withdrawals_cannot_overdraw_stock(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $userRut = '166667015';
        $this->createOperator($userRut, $siteId);
        $product = DB::table('productos')
            ->where('numero_serie', 'MED-001')
            ->where('activo', true)
            ->where('es_controlado', false)
            ->first(['producto_id']);
        $this->assertNotNull($product);
        $cartLocationId = (int) DB::table('carros')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'carros.ubicacion_id')
            ->where('carros.sede_id', $siteId)
            ->where('carros.tipo_carro', 'PARO')
            ->value('ubicaciones.ubicacion_id');
        $this->assertGreaterThan(0, $cartLocationId);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $product->producto_id,
            'numero_lote' => 'MY19-CARRO-PARO-'.Str::upper(Str::random(8)),
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $cartLocationId,
            'cantidad' => 5,
        ]);
        Schema::create('dispensation_concurrency_barrier', function (Blueprint $table): void {
            $table->string('run_id', 36);
            $table->string('worker_id', 16);
            $table->primary(['run_id', 'worker_id']);
        });
        $runId = (string) Str::uuid();
        $results = $this->runConcurrentProcesses('cart-paro-concurrency-worker.php', [
            'worker-one' => [$runId, 'worker-one', $userRut, (string) $siteId, (string) $lotId, '4'],
            'worker-two' => [$runId, 'worker-two', $userRut, (string) $siteId, (string) $lotId, '4'],
        ]);

        $successful = collect($results)->where('status', 'succeeded');
        $rejected = collect($results)->where('status', 'rejected');
        $this->assertSame(2, DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->count());
        $this->assertCount(1, $successful, json_encode($results));
        $this->assertCount(1, $rejected);
        $this->assertSame(1.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $cartLocationId)
            ->value('cantidad'));

        $movement = DB::table('movimientos_inventario')
            ->where('lote_id', $lotId)
            ->where('tipo_movimiento', 'SALIDA')
            ->first();
        $this->assertNotNull($movement);
        $this->assertSame(4.0, (float) $movement->cantidad);
        $this->assertSame('CARRO_PARO', $movement->referencia_tipo);
        $this->assertNull($movement->referencia_id);
        $this->assertSame(1, DB::table('movimientos_inventario')->where('lote_id', $lotId)->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'SALIDA_CARRO_PARO')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movement->movimiento_id)
            ->where('resultado', 'EXITOSO')
            ->count());
        DB::table('dispensation_concurrency_barrier')->where('run_id', $runId)->delete();
    }

    /**
     * @param  array<int, string>  $userRuts
     * @return array<string, int|float|string>
     */
    private function createUnidosisConcurrencyScenario(array $userRuts): array
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $patientRut = (string) DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = (int) DB::table('productos')->where('numero_serie', 'DEMO-MED-001')->value('producto_id');
        $lotId = (int) DB::table('lotes')->where('numero_lote', 'DEMO-IBU-01')->value('lote_id');
        $cart = DB::table('carros')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'carros.ubicacion_id')
            ->where('carros.sede_id', $siteId)
            ->where('carros.tipo_carro', 'UNIDOSIS')
            ->first(['ubicaciones.ubicacion_id']);
        $this->assertNotNull($cart);
        $vitrinaLocationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'VITRINA')
            ->value('ubicacion_id');
        $professionalRut = (string) DB::table('personal_salud')->value('rut');

        $treatmentId = DB::table('tratamientos')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'paciente_rut' => $patientRut,
            'descripcion' => 'Tratamiento de prueba para concurrencia Unidosis.',
            'nombre' => 'Tratamiento concurrente Unidosis',
            'tipo_tratamiento' => 'FARMACOLOGICO',
            'objetivo' => 'Prueba de saldo concurrente.',
            'fecha_inicio' => today()->toDateString(),
            'fecha_termino' => today()->addMonths(6)->toDateString(),
            'activo' => true,
            'estado' => 'ACTIVO',
            'sede_id' => $siteId,
        ]);
        $prescriptionId = DB::table('recetas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'paciente_rut' => $patientRut,
            'profesional_rut' => $professionalRut,
            'numero_receta' => 'REC-UNI-CONC-'.Str::upper(Str::random(10)),
            'fecha_emision' => today()->toDateString(),
            'fecha_vencimiento' => today()->addMonths(6)->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'estado' => 'VIGENTE',
            'tratamiento_id' => $treatmentId,
            'sede_id' => $siteId,
        ]);
        $prescriptionDetailId = DB::table('receta_detalle')->insertGetId([
            'receta_id' => $prescriptionId,
            'producto_id' => $productId,
            'dosis' => '1 comprimido',
            'frecuencia' => 'Cada 24 horas',
            'cantidad_indicada' => 21,
        ]);

        foreach ($userRuts as $userRut) {
            $this->createOperator($userRut, $siteId);
        }
        $this->actingAs(Usuario::query()->findOrFail($userRuts[0]));
        app(InventoryAdjustmentService::class)->adjust([
            'lote_id' => $lotId,
            'ubicacion_id' => (int) $cart->ubicacion_id,
            'tipo_ajuste' => 'ENTRADA',
            'cantidad' => 100,
            'motivo' => 'Escenario de prueba concurrente Unidosis.',
        ], $userRuts[0]);

        $cartStockBefore = (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', $cart->ubicacion_id)
            ->sum('inventario.cantidad');
        $vitrinaStockBefore = (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', $vitrinaLocationId)
            ->sum('inventario.cantidad');
        $this->assertGreaterThanOrEqual(15, $vitrinaStockBefore);

        return [
            'site_id' => $siteId,
            'patient_rut' => $patientRut,
            'product_id' => $productId,
            'lot_id' => $lotId,
            'treatment_id' => $treatmentId,
            'prescription_id' => $prescriptionId,
            'prescription_detail_id' => $prescriptionDetailId,
            'cart_location_id' => (int) $cart->ubicacion_id,
            'vitrina_location_id' => $vitrinaLocationId,
            'cart_stock_before' => $cartStockBefore,
            'vitrina_stock_before' => $vitrinaStockBefore,
        ];
    }

    private function createOperator(string $rut, int $siteId): void
    {
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Operador',
            'apellidoPaterno' => 'Concurrencia',
            'apellidoMaterno' => 'Prueba',
            'password_hash' => Hash::make('Concurrent-dispensation-secret-2026'),
            'activo' => true,
        ]);
    }

    private function grantSupplyPermissions(array $userRuts, int $siteId): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Prueba de recepciones concurrentes',
            'descripcion' => 'Rol temporal de pruebas de concurrencia.',
            'slug' => 'concurrent-receipt-test-'.Str::lower(Str::random(8)),
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', [
                'supplies.view',
                'supplies.request',
                'supplies.requests.resolve',
                'supplies.receive',
                'supplies.receive.unlinked',
                'supplies.quality.resolve',
            ])
            ->pluck('permission_id')
            ->map(static fn (int $permissionId): array => [
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        DB::table('permission_role')->insert($permissionIds->all());
        foreach ($userRuts as $rut) {
            DB::table('usuario_rol')->insert(['usuario_rut' => $rut, 'rol_id' => $roleId]);
        }
    }

    private function runConcurrentDispensations(
        string $runId,
        string $firstUserRut,
        string $secondUserRut,
        string $patientRut,
        int $prescriptionId,
        int $productId,
        int $quantity,
        ?string $idempotencyKey = null
    ): array {
        return $this->runConcurrentProcesses('dispensation-concurrency-worker.php', [
            'worker-one' => [
                $runId, 'worker-one', $firstUserRut, $patientRut, (string) $prescriptionId,
                (string) $productId, (string) $quantity, $idempotencyKey ?? '',
            ],
            'worker-two' => [
                $runId, 'worker-two', $secondUserRut, $patientRut, (string) $prescriptionId,
                (string) $productId, (string) $quantity, $idempotencyKey ?? '',
            ],
        ]);
    }

    private function runConcurrentProcesses(string $workerScript, array $workers, ?callable $afterStart = null): array
    {
        $connection = config('database.connections.mysql');
        $environment = getenv();
        $environment = is_array($environment) ? $environment : [];
        $environment = array_merge($environment, [
            'APP_ENV' => 'testing',
            'APP_KEY' => (string) config('app.key'),
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => (string) $connection['host'],
            'DB_PORT' => (string) $connection['port'],
            'DB_DATABASE' => (string) $connection['database'],
            'DB_USERNAME' => (string) $connection['username'],
            'DB_PASSWORD' => (string) ($connection['password'] ?? ''),
            'CACHE_STORE' => 'array',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'APP_DEBUG' => 'false',
        ]);
        $script = base_path('tests/Support/'.$workerScript);
        $children = [];
        $exitCodes = [];
        $results = [];

        try {
            foreach ($workers as $workerId => $arguments) {
                $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg($script).' '
                    .implode(' ', array_map('escapeshellarg', $arguments));
                $pipes = [];
                $environment['APP_ENV'] = 'testing';
                $environment['DB_CONNECTION'] = 'mysql';
                $environment['DB_DATABASE'] = $this->testDatabaseName;
                $environment['DB_HOST'] = '127.0.0.1';
                $environment['DB_PORT'] = '3306';
                $environment['DB_USERNAME'] = 'cefam_test';
                $environment['CEFA_MYSQL_TEST_DATABASE'] = $this->testDatabaseName;
                $environment['CEFA_MYSQL_TEST_ROOT_DATABASE'] = MySqlTestSafety::rootDatabase();
                $environment['DB_PASSWORD'] = $_ENV['DB_PASSWORD'] ?? $_SERVER['DB_PASSWORD'] ?? getenv('DB_PASSWORD');
                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path(), $environment);
                if (! is_resource($process)) {
                    throw new \RuntimeException("No se pudo iniciar el proceso {$workerId}.");
                }
                fclose($pipes[0]);
                $children[$workerId] = ['process' => $process, 'pipes' => $pipes];
            }

            if ($afterStart !== null) {
                $afterStart();
            }

            $deadline = microtime(true) + 30;
            do {
                $allFinished = true;
                foreach ($children as $workerId => $child) {
                    if (isset($exitCodes[$workerId])) {
                        continue;
                    }
                    $status = proc_get_status($child['process']);
                    if ($status['running']) {
                        $allFinished = false;
                    } else {
                        $exitCodes[$workerId] = $status['exitcode'];
                        if ($status['exitcode'] !== 0) {
                            $stderr = stream_get_contents($child['pipes'][2]);
                            throw new \RuntimeException("El proceso {$workerId} falló: {$stderr}");
                        }
                    }
                }
                if (! $allFinished && microtime(true) >= $deadline) {
                    throw new \RuntimeException('Los procesos concurrentes excedieron el tiempo límite.');
                }
                if (! $allFinished) {
                    usleep(10000);
                }
            } while (! $allFinished);

            foreach ($children as $workerId => $child) {
                $stdout = stream_get_contents($child['pipes'][1]);
                $stderr = stream_get_contents($child['pipes'][2]);
                $exitCode = proc_close($child['process']);
                $children[$workerId]['process'] = null;
                if (($exitCodes[$workerId] ?? $exitCode) !== 0) {
                    throw new \RuntimeException("El proceso {$workerId} falló: {$stderr}");
                }
                $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
                $this->assertIsArray($result);
                $results[$workerId] = $result;
            }
        } finally {
            foreach ($children as $child) {
                if (is_resource($child['process'])) {
                    $status = proc_get_status($child['process']);
                    if ($status['running']) {
                        proc_terminate($child['process']);
                    }
                    proc_close($child['process']);
                }
                foreach (array_slice($child['pipes'], 1) as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
            }
        }

        return $results;
    }
}
