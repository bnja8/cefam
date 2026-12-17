<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ReceiptDetailLotProductIntegrityMigrationTest extends TestCase
{
    private string $connectionName = 'receipt_detail_lot_product_sqlite';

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
        DB::connection()->statement('PRAGMA foreign_keys = ON');

        Schema::create('productos', function (Blueprint $table): void {
            $table->bigIncrements('producto_id');
        });
        Schema::create('lotes', function (Blueprint $table): void {
            $table->bigIncrements('lote_id');
            $table->unsignedBigInteger('producto_id');
            $table->string('numero_lote');
            $table->unique(['producto_id', 'numero_lote']);
            $table->foreign('producto_id')->references('producto_id')->on('productos');
        });
        Schema::create('remesa_detalle', function (Blueprint $table): void {
            $table->bigIncrements('remesa_detalle_id');
            $table->unsignedBigInteger('remesa_id');
            $table->unsignedBigInteger('producto_id');
            $table->unsignedBigInteger('lote_id')->nullable();
            $table->string('incidencia_resolucion')->nullable();
            $table->foreign('producto_id')->references('producto_id')->on('productos');
            $table->foreign('lote_id')->references('lote_id')->on('lotes');
        });
        Schema::create('resoluciones_recepcion', function (Blueprint $table): void {
            $table->bigIncrements('resolucion_id');
            $table->unsignedBigInteger('remesa_detalle_id');
            $table->string('decision');
            $table->foreign('remesa_detalle_id')->references('remesa_detalle_id')->on('remesa_detalle');
        });
        DB::unprepared(
            'CREATE TRIGGER "lotes_guard_used_product_reassignment" BEFORE UPDATE OF "producto_id" ON "lotes" '
            .'WHEN NEW."producto_id" <> OLD."producto_id" '
            .'AND EXISTS (SELECT 1 FROM "remesa_detalle" WHERE "lote_id" = OLD."lote_id") '
            .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar un lote con referencias históricas.\'); END'
        );
        DB::unprepared(
            'CREATE TRIGGER "remesa_detalle_guard_resolved_remesa" BEFORE UPDATE OF "remesa_id" ON "remesa_detalle" '
            .'WHEN NEW."remesa_id" <> OLD."remesa_id" '
            .'AND EXISTS (SELECT 1 FROM "resoluciones_recepcion" '
            .'WHERE "remesa_detalle_id" = OLD."remesa_detalle_id") '
            .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar un detalle con resoluciones registradas.\'); END'
        );

        DB::table('productos')->insert([['producto_id' => 1], ['producto_id' => 2]]);
        DB::table('lotes')->insert([
            ['lote_id' => 11, 'producto_id' => 1, 'numero_lote' => 'LOT-A'],
            ['lote_id' => 12, 'producto_id' => 2, 'numero_lote' => 'LOT-B'],
        ]);
    }

    protected function tearDown(): void
    {
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_receipt_product_and_lot_are_consistent_and_migration_is_reversible(): void
    {
        $migration = $this->migration();
        $migration->up();

        $this->assertTrue($this->hasForeignKey('remesa_detalle', ['lote_id', 'producto_id'], 'lotes', ['lote_id', 'producto_id']));
        $this->assertTrue($this->hasIndex('lotes', ['lote_id', 'producto_id'], true));
        $this->assertTrue($this->hasForeignKey('remesa_detalle', ['producto_id'], 'productos', ['producto_id']));

        DB::table('remesa_detalle')->insert([
            'remesa_detalle_id' => 1,
            'remesa_id' => 7,
            'producto_id' => 1,
            'lote_id' => 11,
            'incidencia_resolucion' => 'Incidencia documental original',
        ]);
        DB::table('resoluciones_recepcion')->insert([
            'resolucion_id' => 1,
            'remesa_detalle_id' => 1,
            'decision' => 'RECHAZAR_CUARENTENA',
        ]);
        DB::table('remesa_detalle')->insert([
            'remesa_detalle_id' => 2,
            'remesa_id' => 7,
            'producto_id' => 2,
            'lote_id' => null,
        ]);

        $this->assertRejected(static fn () => DB::table('remesa_detalle')->insert([
            'remesa_detalle_id' => 3,
            'remesa_id' => 7,
            'producto_id' => 2,
            'lote_id' => 11,
        ]));
        $this->assertRejected(static fn () => DB::table('remesa_detalle')->insert([
            'remesa_detalle_id' => 4,
            'remesa_id' => 7,
            'producto_id' => 999,
            'lote_id' => null,
        ]));
        $this->assertRejected(static fn () => DB::table('remesa_detalle')
            ->where('remesa_detalle_id', 2)
            ->update(['lote_id' => 11]));
        $this->assertRejected(static fn () => DB::table('lotes')
            ->where('lote_id', 11)
            ->update(['producto_id' => 2]));
        $this->assertRejected(static fn () => DB::table('remesa_detalle')
            ->where('remesa_detalle_id', 1)
            ->update(['remesa_id' => 8]));
        $this->assertTrue(DB::table('sqlite_master')
            ->where('type', 'trigger')
            ->whereIn('name', [
                'lotes_guard_used_product_reassignment',
                'remesa_detalle_guard_resolved_remesa',
            ])
            ->count() === 2);

        $this->assertDatabaseHas('remesa_detalle', [
            'remesa_detalle_id' => 1,
            'remesa_id' => 7,
            'producto_id' => 1,
            'lote_id' => 11,
            'incidencia_resolucion' => 'Incidencia documental original',
        ]);
        $this->assertDatabaseHas('resoluciones_recepcion', [
            'resolucion_id' => 1,
            'remesa_detalle_id' => 1,
            'decision' => 'RECHAZAR_CUARENTENA',
        ]);

        $migration->down();
        $this->assertFalse($this->hasForeignKey('remesa_detalle', ['lote_id', 'producto_id'], 'lotes', ['lote_id', 'producto_id']));
        $this->assertFalse($this->hasIndex('lotes', ['lote_id', 'producto_id'], true));

        DB::table('remesa_detalle')->where('remesa_detalle_id', 2)->update(['lote_id' => 11]);
        try {
            $migration->up();
            $this->fail('La migración debe rechazar registros incompatibles sin reparar ni borrar evidencia.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('detalles incompatibles', $exception->getMessage());
        }
        $this->assertSame(11, (int) DB::table('remesa_detalle')->where('remesa_detalle_id', 2)->value('lote_id'));

        DB::table('remesa_detalle')->where('remesa_detalle_id', 2)->update(['lote_id' => null]);
        $migration->up();
        $this->assertTrue($this->hasForeignKey('remesa_detalle', ['lote_id', 'producto_id'], 'lotes', ['lote_id', 'producto_id']));
        $this->assertSame(1, DB::table('resoluciones_recepcion')->count());
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('La base de datos debe rechazar la combinación de producto y lote inválida.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_01_02_000002_enforce_receipt_lot_product_match.php');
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
