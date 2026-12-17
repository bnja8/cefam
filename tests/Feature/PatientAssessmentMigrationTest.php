<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Services\Audit\AuditLogger;
use App\Services\Alerts\StockAlertService;
use App\Services\ControlledLedger\ControlledLedgerMovementService;
use App\Services\Inventory\InventoryStockQueryService;
use App\Services\Inventory\InventoryStockDetailService;
use App\Services\Sedes\SedeContext;
use App\Models\Usuario;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class PatientAssessmentMigrationTest extends TestCase
{
    private string $originalDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = config('database.default');
        $connectionName = 'patient_assessment_migration_sqlite';
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';

        config(["database.connections.{$connectionName}" => $connection]);
        config(['database.default' => $connectionName]);
        DB::setDefaultConnection($connectionName);
        DB::purge($connectionName);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('recetas');
        Schema::dropIfExists('movimientos_inventario');
        Schema::dropIfExists('movimientos_controlados');
        Schema::dropIfExists('inventario');
        Schema::dropIfExists('lotes');
        Schema::dropIfExists('ubicaciones');
        Schema::dropIfExists('presentaciones_producto');
        Schema::dropIfExists('stock_minimos_ubicacion');
        Schema::dropIfExists('vw_stock_producto_ubicacion');
        Schema::dropIfExists('categorias_producto');
        Schema::dropIfExists('unidades_medida');
        Schema::dropIfExists('productos');
        Schema::dropIfExists('pacientes');
        Schema::dropIfExists('consultas_medicas');
        Schema::dropIfExists('ingresos_pacientes');
        Schema::dropIfExists('personal_salud');
        Schema::dropIfExists('usuarios');
        Schema::dropIfExists('sedes');
        DB::purge('patient_assessment_migration_sqlite');
        config(['database.default' => $this->originalDefaultConnection]);
        DB::setDefaultConnection($this->originalDefaultConnection);
        parent::tearDown();
    }

    public function test_assessment_migration_allows_multiple_evaluations_per_intake(): void
    {
        Schema::create('ingresos_pacientes', function (Blueprint $table): void {
            $table->bigInteger('ingreso_id')->primary();
        });
        Schema::dropIfExists('evaluaciones_iniciales');
        Schema::create('evaluaciones_iniciales', function (Blueprint $table): void {
            $table->bigInteger('evaluacion_id')->autoIncrement();
            $table->bigInteger('ingreso_id')->unique('evaluaciones_ingreso_unique');
            $table->foreign('ingreso_id', 'evaluaciones_ingreso_fk')
                ->references('ingreso_id')->on('ingresos_pacientes');
        });
        DB::table('ingresos_pacientes')->insert(['ingreso_id' => 42]);

        try {
            $migration = require database_path('migrations/2026_12_02_000008_allow_multiple_patient_assessments.php');
            $migration->up();

            $this->assertFalse(Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_unique'));
            $this->assertTrue(Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_idx'));
            DB::table('evaluaciones_iniciales')->insert([
                ['ingreso_id' => 42],
                ['ingreso_id' => 42],
            ]);

            $this->assertSame(2, DB::table('evaluaciones_iniciales')->where('ingreso_id', 42)->count());
        } finally {
            Schema::dropIfExists('evaluaciones_iniciales');
            Schema::dropIfExists('ingresos_pacientes');
        }
    }

    public function test_medical_consultation_migration_creates_episode_and_user_traceability(): void
    {
        Schema::create('sedes', function (Blueprint $table): void {
            $table->bigInteger('sede_id')->primary();
        });
        Schema::create('usuarios', function (Blueprint $table): void {
            $table->string('rut', 12)->primary();
        });
        Schema::create('personal_salud', function (Blueprint $table): void {
            $table->string('rut', 12)->primary();
        });
        Schema::create('ingresos_pacientes', function (Blueprint $table): void {
            $table->bigInteger('ingreso_id')->primary();
        });

        $migration = require database_path('migrations/2026_12_02_000009_create_medical_consultations.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumns('consultas_medicas', [
            'public_id',
            'ingreso_id',
            'sede_id',
            'profesional_rut',
            'usuario_rut',
            'anamnesis',
            'diagnostico',
            'plan',
            'resultado',
            'fecha_seguimiento',
            'finalizada_at',
        ]));
    }

    public function test_prescription_migration_adds_optional_episode_and_consultation_links(): void
    {
        Schema::create('sedes', function (Blueprint $table): void {
            $table->bigInteger('sede_id')->primary();
        });
        Schema::create('usuarios', function (Blueprint $table): void {
            $table->string('rut', 12)->primary();
        });
        Schema::create('personal_salud', function (Blueprint $table): void {
            $table->string('rut', 12)->primary();
        });
        Schema::create('ingresos_pacientes', function (Blueprint $table): void {
            $table->bigInteger('ingreso_id')->primary();
        });

        $consultations = require database_path('migrations/2026_12_02_000009_create_medical_consultations.php');
        $consultations->up();
        Schema::create('recetas', function (Blueprint $table): void {
            $table->bigIncrements('receta_id');
            $table->bigInteger('ficha_id');
            $table->string('profesional_rut', 12);
            $table->string('estado', 20)->default('VIGENTE');
        });

        $migration = require database_path('migrations/2026_12_02_000011_link_prescriptions_to_clinical_episodes.php');
        $migration->up();

        $this->assertTrue(Schema::hasColumns('recetas', ['ingreso_id', 'consulta_id']));
    }

    public function test_inventory_summary_ignores_stock_in_locations_from_another_site(): void
    {
        Schema::create('categorias_producto', function (Blueprint $table): void {
            $table->bigIncrements('categoria_id');
            $table->string('nombre');
        });
        Schema::create('unidades_medida', function (Blueprint $table): void {
            $table->bigIncrements('unidad_medida_id');
            $table->string('codigo');
            $table->string('nombre');
        });
        Schema::create('productos', function (Blueprint $table): void {
            $table->bigIncrements('producto_id');
            $table->string('public_id', 36);
            $table->bigInteger('sede_id');
            $table->string('numero_serie');
            $table->string('nombre');
            $table->string('imagen_producto')->nullable();
            $table->text('presentaciones_comerciales')->nullable();
            $table->boolean('activo');
            $table->boolean('es_controlado');
            $table->string('tipo_control_legal')->nullable();
            $table->bigInteger('categoria_id');
            $table->bigInteger('unidad_base_inventario_id');
        });
        Schema::create('presentaciones_producto', function (Blueprint $table): void {
            $table->bigIncrements('presentacion_id');
            $table->bigInteger('producto_id');
            $table->boolean('activo');
            $table->string('nombre');
            $table->decimal('factor_conversion', 12, 2);
        });
        Schema::create('lotes', function (Blueprint $table): void {
            $table->bigIncrements('lote_id');
            $table->bigInteger('producto_id');
            $table->string('numero_lote');
            $table->string('public_id', 36);
            $table->date('fecha_fabricacion')->nullable();
            $table->date('fecha_vencimiento');
            $table->dateTime('fecha_recepcion')->nullable();
            $table->string('estado');
        });
        Schema::create('ubicaciones', function (Blueprint $table): void {
            $table->bigIncrements('ubicacion_id');
            $table->string('public_id', 36);
            $table->bigInteger('sede_id');
            $table->string('nombre');
            $table->string('tipo');
        });
        Schema::create('inventario', function (Blueprint $table): void {
            $table->bigIncrements('inventario_id');
            $table->bigInteger('lote_id');
            $table->bigInteger('ubicacion_id');
            $table->decimal('cantidad', 12, 2);
        });
        Schema::create('stock_minimos_ubicacion', function (Blueprint $table): void {
            $table->bigIncrements('stock_minimo_id');
            $table->bigInteger('producto_id');
            $table->bigInteger('ubicacion_id');
            $table->decimal('stock_minimo', 12, 2)->nullable();
            $table->decimal('stock_maximo', 12, 2)->nullable();
        });
        Schema::create('vw_stock_producto_ubicacion', function (Blueprint $table): void {
            $table->bigInteger('producto_id');
            $table->bigInteger('ubicacion_id');
            $table->decimal('stock_minimo', 12, 2)->nullable();
            $table->decimal('stock_disponible', 12, 2)->nullable();
            $table->boolean('es_stock_critico')->nullable();
        });
        DB::table('categorias_producto')->insert(['categoria_id' => 1, 'nombre' => 'Medicamentos']);
        DB::table('unidades_medida')->insert(['unidad_medida_id' => 1, 'codigo' => 'COM', 'nombre' => 'Comprimido']);
        DB::table('productos')->insert([
            'producto_id' => 1,
            'public_id' => 'product-one',
            'sede_id' => 1,
            'numero_serie' => 'MED-1',
            'nombre' => 'Medicamento de prueba',
            'activo' => true,
            'es_controlado' => false,
            'categoria_id' => 1,
            'unidad_base_inventario_id' => 1,
        ]);
        DB::table('lotes')->insert([
            ['lote_id' => 1, 'producto_id' => 1, 'numero_lote' => 'LOCAL', 'public_id' => 'local-lot', 'fecha_vencimiento' => now()->addDays(30)->toDateString(), 'estado' => 'ACTIVO'],
            ['lote_id' => 2, 'producto_id' => 1, 'numero_lote' => 'OTRA-SEDE', 'public_id' => 'foreign-lot', 'fecha_vencimiento' => now()->addDays(5)->toDateString(), 'estado' => 'ACTIVO'],
        ]);
        DB::table('ubicaciones')->insert([
            ['ubicacion_id' => 1, 'public_id' => 'local-location', 'sede_id' => 1, 'nombre' => 'Vitrina local', 'tipo' => 'VITRINA'],
            ['ubicacion_id' => 2, 'public_id' => 'foreign-location', 'sede_id' => 2, 'nombre' => 'Vitrina ajena', 'tipo' => 'VITRINA'],
        ]);
        DB::table('inventario')->insert([
            ['inventario_id' => 1, 'lote_id' => 1, 'ubicacion_id' => 1, 'cantidad' => 2],
            ['inventario_id' => 2, 'lote_id' => 2, 'ubicacion_id' => 2, 'cantidad' => 7],
        ]);

        $sedeContext = Mockery::mock(SedeContext::class);
        $sedeContext->shouldReceive('currentSedeId')->andReturn(1);
        $sedeContext->shouldReceive('scope')->andReturnUsing(
            fn ($query, string $column = 'sede_id') => $query->where($column, 1)
        );
        $results = (new InventoryStockQueryService($sedeContext))->products();

        $this->assertSame('LOCAL', $results->first()->proximo_lote);
        $this->assertSame(2.0, (float) $results->first()->cantidad_total);

        $detail = new InventoryStockDetailService($sedeContext);
        $productStock = $detail->productStock(1);
        $this->assertSame(2.0, $productStock['totalQuantity']);
        $this->assertSame(1, $productStock['stockByLocation']->count());
        $this->assertSame('LOCAL', $detail->fefoLots(1)['lotes'][0]['numero_lote']);
        $this->assertSame(2.0, $detail->apiProductLots(1)['stock_fisico']);

        $options = new \App\Services\Inventory\InventoryOperationOptionsService($sedeContext);
        $this->assertCount(1, $options->transferLotsForProduct(1));
        $adjustmentLots = $options->adjustmentLotsForProduct(1)->keyBy('lote_id');
        $this->assertSame(2.0, (float) $adjustmentLots->get(1)['existencia_total']);
        $this->assertSame(0.0, (float) $adjustmentLots->get(2)['existencia_total']);
        $this->assertSame([], $adjustmentLots->get(2)['ubicaciones']);

        $reports = new \App\Services\Reports\ReportQueryService($sedeContext);
        $this->assertCount(1, $reports->inventory()->get());
        $this->assertCount(1, $reports->expiring()->get());
    }

    public function test_controlled_ledger_movement_checks_site_and_updates_inventory_atomically(): void
    {
        Schema::create('productos', function (Blueprint $table): void {
            $table->bigIncrements('producto_id');
            $table->bigInteger('sede_id');
            $table->boolean('es_controlado');
            $table->boolean('activo');
            $table->bigInteger('unidad_base_inventario_id');
        });
        Schema::create('unidades_medida', function (Blueprint $table): void {
            $table->bigIncrements('unidad_medida_id');
            $table->string('codigo');
        });
        Schema::create('lotes', function (Blueprint $table): void {
            $table->bigIncrements('lote_id');
            $table->bigInteger('producto_id');
            $table->string('numero_lote');
            $table->string('estado');
            $table->date('fecha_vencimiento');
        });
        Schema::create('ubicaciones', function (Blueprint $table): void {
            $table->bigIncrements('ubicacion_id');
            $table->bigInteger('sede_id');
            $table->string('nombre');
        });
        Schema::create('inventario', function (Blueprint $table): void {
            $table->bigIncrements('inventario_id');
            $table->bigInteger('lote_id');
            $table->bigInteger('ubicacion_id');
            $table->decimal('cantidad', 12, 2);
        });
        Schema::create('movimientos_controlados', function (Blueprint $table): void {
            $table->bigIncrements('movimiento_controlado_id');
            $table->bigInteger('sede_id');
            $table->bigInteger('lote_id');
            $table->string('tipo_movimiento');
            $table->decimal('cantidad', 12, 2);
            $table->string('usuario_responsable_rut', 12);
            $table->string('usuario_autoriza_rut', 12)->nullable();
            $table->text('firma_autorizacion')->nullable();
            $table->string('referencia_tipo')->nullable();
            $table->bigInteger('referencia_id')->nullable();
            $table->text('observacion')->nullable();
            $table->boolean('firmado');
        });
        Schema::create('movimientos_inventario', function (Blueprint $table): void {
            $table->bigIncrements('movimiento_id');
            $table->bigInteger('lote_id');
            $table->bigInteger('ubicacion_id');
            $table->string('tipo_movimiento');
            $table->bigInteger('sede_id');
            $table->decimal('cantidad', 12, 2);
            $table->decimal('cantidad_original', 12, 2);
            $table->string('unidad_ingresada');
            $table->decimal('factor_conversion', 12, 4);
            $table->decimal('cantidad_envases', 12, 2);
            $table->decimal('unidades_sueltas', 12, 2);
            $table->string('presentacion_nombre');
            $table->string('unidad_base_codigo');
            $table->string('usuario_rut', 12);
            $table->string('referencia_tipo')->nullable();
            $table->bigInteger('referencia_id')->nullable();
            $table->text('observacion')->nullable();
        });
        DB::table('productos')->insert([
            'producto_id' => 1,
            'sede_id' => 1,
            'es_controlado' => true,
            'activo' => true,
            'unidad_base_inventario_id' => 1,
        ]);
        DB::table('unidades_medida')->insert(['unidad_medida_id' => 1, 'codigo' => 'COM']);
        DB::table('lotes')->insert([
            'lote_id' => 1,
            'producto_id' => 1,
            'numero_lote' => 'CONTROL-LOT',
            'estado' => 'ACTIVO',
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
        ]);
        DB::table('ubicaciones')->insert([
            ['ubicacion_id' => 1, 'sede_id' => 1, 'nombre' => 'Bodega sede 1'],
            ['ubicacion_id' => 2, 'sede_id' => 2, 'nombre' => 'Bodega sede 2'],
        ]);
        DB::table('inventario')->insert([
            'inventario_id' => 1,
            'lote_id' => 1,
            'ubicacion_id' => 1,
            'cantidad' => 5,
        ]);

        $user = new Usuario();
        $user->setAttribute('rut', 'QF-TEST');
        $sedeContext = Mockery::mock(SedeContext::class);
        $sedeContext->shouldReceive('writeSedeId')->twice()->andReturn(1);
        $alerts = Mockery::mock(StockAlertService::class);
        $alerts->shouldReceive('check')->once()->with(1, 1);
        $alerts->shouldReceive('checkForReplenishment')->once()->with(1, 'QF-TEST', 1);
        $audit = Mockery::mock(AuditLogger::class);
        $audit->shouldReceive('record')->once();
        $service = new ControlledLedgerMovementService($audit, $alerts, $sedeContext);

        $service->store([
            'producto_id' => 1,
            'lote_id' => 1,
            'ubicacion_id' => 1,
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 2,
            'observacion' => 'Conteo firmado',
        ], $user);

        $this->assertSame(3.0, (float) DB::table('inventario')->where('ubicacion_id', 1)->value('cantidad'));
        $this->assertDatabaseHas('movimientos_controlados', [
            'sede_id' => 1,
            'tipo_movimiento' => 'SALIDA',
            'usuario_responsable_rut' => 'QF-TEST',
            'usuario_autoriza_rut' => 'QF-TEST',
            'firmado' => true,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'sede_id' => 1,
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 2,
            'usuario_rut' => 'QF-TEST',
            'referencia_tipo' => 'MOVIMIENTO_CONTROLADO',
        ]);

        try {
            $service->store([
                'producto_id' => 1,
                'lote_id' => 1,
                'ubicacion_id' => 2,
                'tipo_movimiento' => 'INGRESO',
                'cantidad' => 1,
                'observacion' => 'Intento entre sedes',
            ], $user);
            $this->fail('El libro controlado no debe mover existencias a una ubicación de otra sede.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('ubicacion_id', $exception->errors());
        }

        $this->assertSame(3.0, (float) DB::table('inventario')->where('ubicacion_id', 1)->value('cantidad'));
        $this->assertDatabaseMissing('inventario', ['ubicacion_id' => 2]);
        $this->assertSame(1, DB::table('movimientos_controlados')->count());
        $this->assertSame(1, DB::table('movimientos_inventario')->count());
    }
}
