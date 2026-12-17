<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\ControlledLedger\ControlledLedgerMovementService;
use App\Services\Sedes\SedeContext;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DeliveryProductNormalizationMigrationTest extends TestCase
{
    private string $connectionName = 'delivery_product_normalization_sqlite';

    private string $originalConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalConnection = config('database.default');
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config(["database.connections.{$this->connectionName}" => $connection]);
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->connectionName);

        Schema::create('productos', function (Blueprint $table): void {
            $table->bigIncrements('producto_id');
        });
        Schema::create('lotes', function (Blueprint $table): void {
            $table->bigIncrements('lote_id');
            $table->bigInteger('producto_id');
            $table->string('numero_lote');
            $table->unique(['producto_id', 'numero_lote'], 'lotes_producto_numero_unique');
            $table->unique(['lote_id', 'producto_id'], 'lotes_id_producto_unique');
            $table->foreign('producto_id', 'lotes_producto_fk')->references('producto_id')->on('productos');
        });

        $this->createHistoryTable('entrega_detalle', 'entrega_detalle_id', 'delivery_detail_lot_product_fk');
        $this->createHistoryTable('movimientos_controlados', 'movimiento_controlado_id', 'controlled_movement_lot_product_fk');
        Schema::create('remesa_detalle', function (Blueprint $table): void {
            $table->bigIncrements('remesa_detalle_id');
            $table->bigInteger('producto_id');
            $table->bigInteger('lote_id')->nullable();
            $table->foreign('producto_id')->references('producto_id')->on('productos');
            $table->foreign('lote_id')->references('lote_id')->on('lotes');
        });
    }

    protected function tearDown(): void
    {
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_normalization_preserves_history_rolls_back_reapplies_and_guards_used_lots(): void
    {
        $this->createInventoryTable();
        $this->seedProductsAndHistory();
        $migration = $this->migration();

        $migration->up();

        foreach (['entrega_detalle', 'movimientos_controlados'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'producto_id'));
            $this->assertTrue($this->hasForeignKey($table, ['lote_id'], 'lotes', ['lote_id']));
            $this->assertTrue($this->hasIndex($table, ['lote_id']));
            $this->assertFalse($this->hasForeignKey($table, ['lote_id', 'producto_id'], 'lotes', ['lote_id', 'producto_id']));
            $this->assertFalse($this->hasForeignKey($table, ['producto_id'], 'productos', ['producto_id']));
        }
        $this->assertTrue($this->hasIndex('lotes', ['producto_id', 'numero_lote'], true));
        try {
            DB::table('entrega_detalle')->insert(['lote_id' => 999]);
            $this->fail('A delivery history row must reference an existing lot.');
        } catch (QueryException) {
            $this->assertSame(1, DB::table('entrega_detalle')->count());
        }

        $deliveryHistory = DB::table('entrega_detalle')->where('entrega_detalle_id', 1)->first();
        $controlledHistory = DB::table('movimientos_controlados')->where('movimiento_controlado_id', 1)->first();
        $this->assertSame('Medicamento en la fecha de entrega', $deliveryHistory->producto_nombre_snapshot);
        $this->assertSame('LOTE-DELIVERY-SNAPSHOT', $deliveryHistory->numero_lote_snapshot);
        $this->assertSame('Firma registrada', $controlledHistory->firma_autorizacion);
        $this->assertSame('LIBRO_DIGITAL', $controlledHistory->referencia_tipo);

        foreach ([1, 2, 4] as $usedLotId) {
            try {
                DB::table('lotes')->where('lote_id', $usedLotId)->update(['producto_id' => 2]);
                $this->fail("Used lot {$usedLotId} must not change its product.");
            } catch (QueryException) {
                $this->assertSame(1, (int) DB::table('lotes')->where('lote_id', $usedLotId)->value('producto_id'));
            }
        }

        DB::table('lotes')->where('lote_id', 3)->update(['producto_id' => 2]);
        $this->assertSame(2, (int) DB::table('lotes')->where('lote_id', 3)->value('producto_id'));

        $migration->down();

        $this->assertSame(1, (int) DB::table('entrega_detalle')->where('entrega_detalle_id', 1)->value('producto_id'));
        $this->assertSame(1, (int) DB::table('movimientos_controlados')->where('movimiento_controlado_id', 1)->value('producto_id'));
        $this->assertSame('Medicamento en la fecha de entrega', DB::table('entrega_detalle')
            ->where('entrega_detalle_id', 1)->value('producto_nombre_snapshot'));
        $this->assertTrue($this->hasForeignKey('entrega_detalle', ['lote_id', 'producto_id'], 'lotes', ['lote_id', 'producto_id']));
        $this->assertTrue($this->hasForeignKey('movimientos_controlados', ['lote_id', 'producto_id'], 'lotes', ['lote_id', 'producto_id']));

        $migration->up();
        $this->assertFalse(Schema::hasColumn('entrega_detalle', 'producto_id'));
        $this->assertFalse(Schema::hasColumn('movimientos_controlados', 'producto_id'));
        $this->assertSame(1, DB::table('entrega_detalle')->where('entrega_detalle_id', 1)->count());
        $this->assertSame(1, DB::table('movimientos_controlados')->where('movimiento_controlado_id', 1)->count());
    }

    public function test_migration_refuses_inconsistent_copies_before_removing_anything(): void
    {
        DB::table('productos')->insert([['producto_id' => 1], ['producto_id' => 2]]);
        DB::table('lotes')->insert([
            'lote_id' => 1,
            'producto_id' => 1,
            'numero_lote' => 'LOTE-A',
        ]);
        Schema::table('entrega_detalle', fn (Blueprint $table) => $table->dropForeign(['lote_id', 'producto_id']));
        DB::table('entrega_detalle')->insert([
            'entrega_detalle_id' => 1,
            'lote_id' => 1,
            'producto_id' => 2,
            'producto_nombre_snapshot' => 'No tocar',
        ]);

        try {
            $this->migration()->up();
            $this->fail('The migration must reject a copied product that disagrees with its lot.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('copias incompatibles', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('entrega_detalle', 'producto_id'));
        $this->assertSame(2, (int) DB::table('entrega_detalle')->where('entrega_detalle_id', 1)->value('producto_id'));
        $this->assertSame('No tocar', DB::table('entrega_detalle')->where('entrega_detalle_id', 1)->value('producto_nombre_snapshot'));
    }

    public function test_receipt_details_keep_independent_product_and_lot_links_and_protect_used_lot_identity(): void
    {
        $this->createInventoryTable();
        $this->seedProductsAndHistory();
        $this->migration()->up();

        $this->assertFalse($this->hasForeignKey(
            'remesa_detalle',
            ['producto_id', 'lote_id'],
            'lotes',
            ['producto_id', 'lote_id']
        ));

        DB::table('remesa_detalle')->insert([
            'remesa_detalle_id' => 1,
            'producto_id' => 2,
            'lote_id' => 3,
        ]);
        $this->assertSame(
            ['producto_id' => 2, 'lote_id' => 3],
            (array) DB::table('remesa_detalle')->first(['producto_id', 'lote_id'])
        );

        try {
            DB::table('lotes')->where('lote_id', 3)->update(['producto_id' => 2]);
            $this->fail('A lot referenced by a receipt detail must retain its product.');
        } catch (QueryException) {
            $this->assertSame(1, (int) DB::table('lotes')->where('lote_id', 3)->value('producto_id'));
        }
    }

    public function test_controlled_movement_rejects_an_incompatible_product_before_changing_inventory(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->boolean('es_controlado')->default(true);
            $table->boolean('activo')->default(true);
        });
        Schema::table('lotes', function (Blueprint $table): void {
            $table->string('estado')->default('ACTIVO');
            $table->date('fecha_vencimiento')->nullable();
        });
        Schema::create('inventario', function (Blueprint $table): void {
            $table->bigIncrements('inventario_id');
            $table->bigInteger('lote_id');
            $table->bigInteger('ubicacion_id');
            $table->decimal('cantidad', 12, 2);
        });

        DB::table('productos')->insert([['producto_id' => 1], ['producto_id' => 2]]);
        DB::table('lotes')->insert([
            'lote_id' => 1,
            'producto_id' => 2,
            'numero_lote' => 'LOTE-B',
            'estado' => 'ACTIVO',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => 1,
            'ubicacion_id' => 1,
            'cantidad' => 8,
        ]);

        $sedeContext = Mockery::mock(SedeContext::class);
        $sedeContext->shouldReceive('writeSedeId')->once()->andReturn(1);
        $service = new ControlledLedgerMovementService(
            Mockery::mock(AuditLogger::class),
            Mockery::mock(StockAlertService::class),
            $sedeContext
        );
        $user = new Usuario;
        $user->setAttribute('rut', '123456785');

        try {
            $service->store([
                'producto_id' => 1,
                'lote_id' => 1,
                'ubicacion_id' => 1,
                'tipo_movimiento' => 'SALIDA',
                'cantidad' => 2,
                'observacion' => 'Prueba de incompatibilidad',
            ], $user);
            $this->fail('A product that does not own the lot must be rejected.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('lote_id', $exception->errors());
        }

        $this->assertSame(8.0, (float) DB::table('inventario')->where('lote_id', 1)->value('cantidad'));
        $this->assertSame(0, DB::table('movimientos_controlados')->count());
    }

    private function createHistoryTable(string $tableName, string $primaryKey, string $compositeForeignKey): void
    {
        Schema::create($tableName, function (Blueprint $table) use ($tableName, $primaryKey, $compositeForeignKey): void {
            $table->bigIncrements($primaryKey);
            $table->bigInteger('lote_id');
            $table->bigInteger('producto_id');
            if ($tableName === 'entrega_detalle') {
                $table->string('producto_nombre_snapshot')->nullable();
                $table->string('numero_lote_snapshot')->nullable();
            } else {
                $table->string('firma_autorizacion')->nullable();
                $table->string('referencia_tipo')->nullable();
            }
            $table->index('lote_id', $tableName.'_lote_fk_idx');
            $table->index('producto_id', $tableName.'_producto_idx');
            $table->foreign('lote_id', $tableName.'_lote_fk')->references('lote_id')->on('lotes');
            $table->foreign('producto_id', $tableName.'_producto_fk')->references('producto_id')->on('productos');
            $table->foreign(['lote_id', 'producto_id'], $compositeForeignKey)
                ->references(['lote_id', 'producto_id'])
                ->on('lotes');
        });
    }

    private function seedProductsAndHistory(): void
    {
        DB::table('productos')->insert([['producto_id' => 1], ['producto_id' => 2]]);
        DB::table('lotes')->insert([
            ['lote_id' => 1, 'producto_id' => 1, 'numero_lote' => 'LOTE-DELIVERY'],
            ['lote_id' => 2, 'producto_id' => 1, 'numero_lote' => 'LOTE-CONTROLLED'],
            ['lote_id' => 3, 'producto_id' => 1, 'numero_lote' => 'LOTE-UNUSED'],
            ['lote_id' => 4, 'producto_id' => 1, 'numero_lote' => 'LOTE-INVENTORY'],
        ]);
        DB::table('inventario')->insert([
            'lote_id' => 4,
            'ubicacion_id' => 1,
            'cantidad' => 8,
        ]);
        DB::table('entrega_detalle')->insert([
            'entrega_detalle_id' => 1,
            'lote_id' => 1,
            'producto_id' => 1,
            'producto_nombre_snapshot' => 'Medicamento en la fecha de entrega',
            'numero_lote_snapshot' => 'LOTE-DELIVERY-SNAPSHOT',
        ]);
        DB::table('movimientos_controlados')->insert([
            'movimiento_controlado_id' => 1,
            'lote_id' => 2,
            'producto_id' => 1,
            'firma_autorizacion' => 'Firma registrada',
            'referencia_tipo' => 'LIBRO_DIGITAL',
        ]);
    }

    private function createInventoryTable(): void
    {
        Schema::create('inventario', function (Blueprint $table): void {
            $table->bigIncrements('inventario_id');
            $table->bigInteger('lote_id');
            $table->bigInteger('ubicacion_id');
            $table->decimal('cantidad', 12, 2);
            $table->foreign('lote_id')->references('lote_id')->on('lotes');
        });
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_01_01_000002_normalize_delivery_and_controlled_product.php');
    }

    private function hasForeignKey(string $table, array $columns, string $parent, array $parentColumns): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
                && ($foreignKey['foreign_table'] ?? null) === $parent
                && ($foreignKey['foreign_columns'] ?? []) === $parentColumns
        );
    }

    private function hasIndex(string $table, array $columns, bool $unique = false): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['columns'] ?? []) === $columns
                && (bool) ($index['unique'] ?? false) === $unique
        );
    }
}
