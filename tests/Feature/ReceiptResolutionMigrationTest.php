<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Services\Supplies\ReceiptResolutionWriter;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ReceiptResolutionMigrationTest extends TestCase
{
    private string $connectionName = 'receipt_resolution_migration_test';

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

        Schema::create('remesas', function (Blueprint $table): void {
            $table->bigInteger('remesa_id')->primary();
        });

        Schema::create('remesa_detalle', function (Blueprint $table): void {
            $table->bigInteger('remesa_detalle_id')->primary();
            $table->bigInteger('remesa_id');
            $table->unique(['remesa_detalle_id', 'remesa_id'], 'remesa_detail_parent_unique');
            $table->foreign('remesa_id', 'remesa_detail_shipment_fk')
                ->references('remesa_id')
                ->on('remesas');
        });

        Schema::create('resoluciones_recepcion', function (Blueprint $table): void {
            $table->bigIncrements('resolucion_recepcion_id');
            $table->bigInteger('remesa_id');
            $table->bigInteger('remesa_detalle_id');
            $table->string('decision', 32);
            $table->decimal('cantidad', 12, 2);
            $table->string('motivo', 1000);
            $table->string('usuario_rut', 12);
            $table->timestamp('fecha_hora')->useCurrent();
            $table->bigInteger('movimiento_id')->nullable();
            $table->index(['remesa_id', 'remesa_detalle_id'], 'resoluciones_recepcion_detalle_idx');
            $table->index(['remesa_detalle_id', 'remesa_id'], 'resoluciones_recepcion_detail_parent_fk');
            $table->foreign('remesa_id', 'resoluciones_recepcion_remesa_fk')
                ->references('remesa_id')
                ->on('remesas');
            $table->foreign(['remesa_detalle_id', 'remesa_id'], 'resoluciones_recepcion_detail_parent_fk')
                ->references(['remesa_detalle_id', 'remesa_id'])
                ->on('remesa_detalle');
        });
    }

    protected function tearDown(): void
    {
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_migration_preserves_resolution_history_across_up_down_and_reapplication(): void
    {
        DB::table('remesas')->insert([
            ['remesa_id' => 101],
            ['remesa_id' => 202],
        ]);
        DB::table('remesa_detalle')->insert([
            'remesa_detalle_id' => 1001,
            'remesa_id' => 101,
        ]);
        app(ReceiptResolutionWriter::class)->insertForDetail(
            DB::table('remesa_detalle')->where('remesa_detalle_id', 1001)->first(),
            [
                'decision' => 'RECHAZAR_CUARENTENA',
                'cantidad' => 1.25,
                'motivo' => 'Motivo histórico de prueba.',
                'usuario_rut' => '12345674',
                'fecha_hora' => '2026-12-16 12:34:56',
                'movimiento_id' => 9001,
            ]
        );
        $before = DB::table('resoluciones_recepcion')->first();

        $migration = require database_path('migrations/2026_12_31_000007_normalize_receipt_resolution_parent.php');
        $migration->up();

        $this->assertFalse(Schema::hasColumn('resoluciones_recepcion', 'remesa_id'));
        $this->assertFalse(Schema::hasIndex('remesa_detalle', 'remesa_detail_parent_unique'));
        $this->assertTrue($this->hasForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id'],
            'remesa_detalle',
            ['remesa_detalle_id']
        ));
        $this->assertSame(101, (int) DB::table('resoluciones_recepcion')
            ->join('remesa_detalle', 'remesa_detalle.remesa_detalle_id', '=', 'resoluciones_recepcion.remesa_detalle_id')
            ->where('resoluciones_recepcion.resolucion_recepcion_id', $before->resolucion_recepcion_id)
            ->value('remesa_detalle.remesa_id'));

        try {
            DB::table('remesa_detalle')
                ->where('remesa_detalle_id', 1001)
                ->update(['remesa_id' => 202]);
            $this->fail('A resolved detail must not be reassigned.');
        } catch (QueryException) {
            $this->assertSame(101, (int) DB::table('remesa_detalle')->where('remesa_detalle_id', 1001)->value('remesa_id'));
        }

        $migration->down();

        $this->assertTrue(Schema::hasColumn('resoluciones_recepcion', 'remesa_id'));
        $afterRollback = DB::table('resoluciones_recepcion')
            ->where('resolucion_recepcion_id', $before->resolucion_recepcion_id)
            ->first();
        foreach ([
            'resolucion_recepcion_id',
            'remesa_id',
            'remesa_detalle_id',
            'decision',
            'cantidad',
            'motivo',
            'usuario_rut',
            'fecha_hora',
            'movimiento_id',
        ] as $column) {
            $this->assertSame($before->{$column}, $afterRollback->{$column}, "Unexpected rollback change in {$column}.");
        }
        $this->assertTrue(Schema::hasIndex('remesa_detalle', 'remesa_detail_parent_unique'));
        $this->assertTrue($this->hasForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id', 'remesa_id'],
            'remesa_detalle',
            ['remesa_detalle_id', 'remesa_id']
        ));

        $migration->up();
        $this->assertFalse(Schema::hasColumn('resoluciones_recepcion', 'remesa_id'));
        $this->assertSame(1, DB::table('resoluciones_recepcion')
            ->join('remesa_detalle', 'remesa_detalle.remesa_detalle_id', '=', 'resoluciones_recepcion.remesa_detalle_id')
            ->where('remesa_detalle.remesa_id', 101)
            ->count());
    }

    private function hasForeignKey(string $table, array $columns, string $parent, array $parentColumns): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
                && ($foreignKey['foreign_table'] ?? null) === $parent
                && ($foreignKey['foreign_columns'] ?? []) === $parentColumns
        );
    }
}
