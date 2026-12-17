<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Services\Inventory\Catalog\InstitutionalCatalogPreflight;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class InstitutionalCatalogMigrationTest extends TestCase
{
    private string $connectionName = 'catalog_preflight_test';

    private const MYSQL_TABLE_PREFIX = 'cfpt_';

    private string $originalDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = config('database.default');
        $connection = config("database.connections.{$this->originalDefaultConnection}");
        if (($connection['driver'] ?? null) === 'mysql') {
            MySqlTestSafety::assertCurrentConnection($this->originalDefaultConnection);
            $connection['prefix'] = self::MYSQL_TABLE_PREFIX;
        } else {
            $connection['database'] = ':memory:';
        }
        config(["database.connections.{$this->connectionName}" => $connection]);
        config(['database.default' => $this->connectionName]);
        DB::setDefaultConnection($this->connectionName);
        DB::purge($this->connectionName);
        $this->dropFixtureTables();
        $this->createLegacySchema();
    }

    protected function tearDown(): void
    {
        $this->dropFixtureTables();
        config(['database.default' => $this->originalDefaultConnection]);
        DB::setDefaultConnection($this->originalDefaultConnection);
        DB::purge($this->connectionName);

        parent::tearDown();
    }

    public function test_preflight_finds_normalised_conflicts_before_any_schema_change(): void
    {
        $this->insertCatalogRows(true);
        $this->assertSame($this->connectionName, DB::getDefaultConnection());
        $this->assertTrue(Schema::hasTable('categorias_producto'));
        $this->assertCount(3, app(InstitutionalCatalogPreflight::class)->conflicts($this->connectionName));
        $this->assertCount(3, app(InstitutionalCatalogPreflight::class)->conflicts());

        $migration = require database_path('migrations/2026_12_21_000001_enforce_institutional_catalog_uniqueness.php');

        $migrationException = null;
        try {
            $migration->up();
        } catch (\RuntimeException $exception) {
            $migrationException = $exception;
        }
        $this->assertNotNull($migrationException, 'La migración debe rechazar los conflictos antes de modificar índices.');
        $this->assertStringContainsString('sin fusionar ni borrar referencias', $migrationException->getMessage());

        $this->assertFalse(Schema::hasIndex('categorias_producto', 'categorias_producto_nombre_global_unique'));
        $this->assertFalse(Schema::hasIndex('productos', 'productos_numero_serie_global_unique'));
        $this->assertFalse(Schema::hasIndex('productos_codigo_barra', 'productos_codigo_barra_global_unique'));
        $this->assertTrue(Schema::hasIndex('categorias_producto', 'categorias_producto_sede_nombre_unique'));
        $this->assertTrue(Schema::hasIndex('productos', 'productos_sede_numero_serie_unique'));
        $this->assertTrue(Schema::hasIndex('productos_codigo_barra', 'productos_codigo_barra_sede_codigo_barra_unique'));

        $this->assertDatabaseCount('categorias_producto', 4, $this->connectionName);
        $this->assertDatabaseCount('productos', 4, $this->connectionName);
        $this->assertDatabaseHas('lotes', ['lote_id' => 1, 'producto_id' => 1], $this->connectionName);
        $this->assertDatabaseHas('receta_detalle', ['receta_detalle_id' => 1, 'producto_id' => 1], $this->connectionName);
        $this->assertDatabaseHas('movimientos_inventario', ['movimiento_id' => 1, 'producto_id' => 1], $this->connectionName);

        $exitCode = Artisan::call('farmacia:catalogo:preflight', [
            '--database' => $this->connectionName,
        ]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('categorias_producto.nombre', $output);
        $this->assertStringContainsString('productos.numero_serie', $output);
        $this->assertStringContainsString('productos_codigo_barra.codigo_barra', $output);
    }

    public function test_migration_up_and_down_preserve_valid_legacy_data_and_nullable_identities(): void
    {
        $this->insertCatalogRows(false);
        $migration = require database_path('migrations/2026_12_21_000001_enforce_institutional_catalog_uniqueness.php');

        $migration->up();

        $this->assertTrue(
            Schema::hasIndex('categorias_producto', 'categorias_producto_nombre_global_unique'),
            json_encode(Schema::getIndexes('categorias_producto')),
        );
        $this->assertTrue(Schema::hasIndex('productos', 'productos_numero_serie_global_unique'));
        $this->assertTrue(Schema::hasIndex('productos_codigo_barra', 'productos_codigo_barra_global_unique'));
        $this->assertFalse(Schema::hasIndex('categorias_producto', 'categorias_producto_sede_nombre_unique'));
        $this->assertFalse(Schema::hasIndex('productos', 'productos_sede_numero_serie_unique'));

        $migration->down();

        $this->assertFalse(Schema::hasIndex('categorias_producto', 'categorias_producto_nombre_global_unique'));
        $this->assertFalse(Schema::hasIndex('productos', 'productos_numero_serie_global_unique'));
        $this->assertFalse(Schema::hasIndex('productos_codigo_barra', 'productos_codigo_barra_global_unique'));
        $this->assertTrue(Schema::hasIndex('categorias_producto', 'categorias_producto_sede_nombre_unique'));
        $this->assertTrue(Schema::hasIndex('productos', 'productos_sede_numero_serie_unique'));
        $this->assertTrue(Schema::hasIndex('productos_codigo_barra', 'productos_codigo_barra_sede_codigo_barra_unique'));

        $this->assertDatabaseCount('categorias_producto', 4, $this->connectionName);
        $this->assertDatabaseCount('productos', 4, $this->connectionName);
        $this->assertDatabaseHas('productos_codigo_barra', ['codigo_barra_id' => 1, 'producto_id' => 1], $this->connectionName);
        $this->assertDatabaseHas('lotes', ['lote_id' => 1, 'producto_id' => 1], $this->connectionName);
        $this->assertDatabaseHas('receta_detalle', ['receta_detalle_id' => 1, 'producto_id' => 1], $this->connectionName);
        $this->assertDatabaseHas('movimientos_inventario', ['movimiento_id' => 1, 'producto_id' => 1], $this->connectionName);
    }

    public function test_preflight_matches_mysql_collation_for_accent_equivalent_categories(): void
    {
        if (DB::connection($this->connectionName)->getDriverName() !== 'mysql') {
            $this->markTestSkipped('La equivalencia de collation se verifica únicamente en MySQL.');
        }

        $this->insertCatalogRows(false);
        $tableName = self::MYSQL_TABLE_PREFIX.'categorias_producto';
        $column = DB::connection($this->connectionName)
            ->selectOne("SHOW FULL COLUMNS FROM `{$tableName}` WHERE Field = ?", ['nombre']);
        $collation = $column->Collation ?? null;
        $this->assertIsString($collation);
        $this->assertMatchesRegularExpression('/\\A[a-zA-Z0-9_]+\\z/', $collation);

        $equivalentUnderCollation = (bool) DB::connection($this->connectionName)
            ->selectOne(
                "SELECT CONVERT(? USING utf8mb4) COLLATE {$collation} = CONVERT(? USING utf8mb4) COLLATE {$collation} AS equivalent",
                ['Cafe', 'Café']
            )->equivalent;
        DB::connection($this->connectionName)->table('categorias_producto')->insert([
            ['categoria_id' => 5, 'sede_id' => 3, 'nombre' => 'Cafe'],
            ['categoria_id' => 6, 'sede_id' => 4, 'nombre' => 'Café'],
        ]);

        $categoryConflict = collect(app(InstitutionalCatalogPreflight::class)->conflicts($this->connectionName))
            ->first(fn (array $conflict) => $conflict['table'] === 'categorias_producto');
        $this->assertSame($equivalentUnderCollation, $categoryConflict !== null);

        $migration = require database_path('migrations/2026_12_21_000001_enforce_institutional_catalog_uniqueness.php');
        if ($equivalentUnderCollation) {
            try {
                $migration->up();
                $this->fail('El preflight debe bloquear equivalencias que el índice global de MySQL rechazaría.');
            } catch (\RuntimeException) {
                $this->assertFalse(Schema::hasIndex('categorias_producto', 'categorias_producto_nombre_global_unique'));
                $this->assertTrue(Schema::hasIndex('categorias_producto', 'categorias_producto_sede_nombre_unique'));
            }

            return;
        }

        $migration->up();
        $this->assertTrue(Schema::hasIndex('categorias_producto', 'categorias_producto_nombre_global_unique'));
        $migration->down();
        $this->assertTrue(Schema::hasIndex('categorias_producto', 'categorias_producto_sede_nombre_unique'));
    }

    private function createLegacySchema(): void
    {
        $schema = Schema::connection($this->connectionName);
        $schema->create('categorias_producto', function (Blueprint $table): void {
            $table->bigIncrements('categoria_id');
            $table->unsignedBigInteger('sede_id');
            $table->string('nombre')->nullable();
            $table->unique(['sede_id', 'nombre'], 'categorias_producto_sede_nombre_unique');
        });
        $schema->create('productos', function (Blueprint $table): void {
            $table->bigIncrements('producto_id');
            $table->unsignedBigInteger('sede_id');
            $table->string('numero_serie')->nullable();
            $table->unsignedBigInteger('categoria_id');
            $table->unique(['sede_id', 'numero_serie'], 'productos_sede_numero_serie_unique');
            $table->foreign('categoria_id')->references('categoria_id')->on('categorias_producto');
        });
        $schema->create('productos_codigo_barra', function (Blueprint $table): void {
            $table->bigIncrements('codigo_barra_id');
            $table->unsignedBigInteger('sede_id');
            $table->unsignedBigInteger('producto_id');
            $table->string('codigo_barra')->nullable();
            $table->unique(['sede_id', 'codigo_barra'], 'productos_codigo_barra_sede_codigo_barra_unique');
            $table->foreign('producto_id')->references('producto_id')->on('productos');
        });
        foreach ([
            'lotes' => 'lote_id',
            'receta_detalle' => 'receta_detalle_id',
            'movimientos_inventario' => 'movimiento_id',
        ] as $tableName => $primaryKey) {
            $schema->create($tableName, function (Blueprint $table) use ($primaryKey): void {
                $table->bigIncrements($primaryKey);
                $table->unsignedBigInteger('producto_id');
                $table->foreign('producto_id')->references('producto_id')->on('productos');
            });
        }
    }

    private function dropFixtureTables(): void
    {
        $schema = Schema::connection($this->connectionName);
        foreach ([
            'lotes',
            'receta_detalle',
            'movimientos_inventario',
            'productos_codigo_barra',
            'productos',
            'categorias_producto',
        ] as $tableName) {
            $schema->dropIfExists($tableName);
        }
    }

    private function insertCatalogRows(bool $withConflicts): void
    {
        $connection = DB::connection($this->connectionName);
        $connection->table('categorias_producto')->insert([
            ['categoria_id' => 1, 'sede_id' => 1, 'nombre' => $withConflicts ? 'Farmacia' : 'Farmacia'],
            ['categoria_id' => 2, 'sede_id' => 2, 'nombre' => $withConflicts ? ' farmacia ' : 'Insumos'],
            ['categoria_id' => 3, 'sede_id' => 1, 'nombre' => null],
            ['categoria_id' => 4, 'sede_id' => 2, 'nombre' => null],
        ]);
        $connection->table('productos')->insert([
            ['producto_id' => 1, 'sede_id' => 1, 'numero_serie' => 'MED-1', 'categoria_id' => 1],
            ['producto_id' => 2, 'sede_id' => 2, 'numero_serie' => $withConflicts ? 'med-1' : 'MED-2', 'categoria_id' => 2],
            ['producto_id' => 3, 'sede_id' => 1, 'numero_serie' => null, 'categoria_id' => 3],
            ['producto_id' => 4, 'sede_id' => 2, 'numero_serie' => null, 'categoria_id' => 4],
        ]);
        $connection->table('productos_codigo_barra')->insert([
            ['codigo_barra_id' => 1, 'sede_id' => 1, 'producto_id' => 1, 'codigo_barra' => '012345'],
            ['codigo_barra_id' => 2, 'sede_id' => 2, 'producto_id' => 2, 'codigo_barra' => $withConflicts ? ' 012345 ' : '67890'],
            ['codigo_barra_id' => 3, 'sede_id' => 1, 'producto_id' => 3, 'codigo_barra' => null],
            ['codigo_barra_id' => 4, 'sede_id' => 2, 'producto_id' => 4, 'codigo_barra' => null],
        ]);
        $connection->table('lotes')->insert(['lote_id' => 1, 'producto_id' => 1]);
        $connection->table('receta_detalle')->insert(['receta_detalle_id' => 1, 'producto_id' => 1]);
        $connection->table('movimientos_inventario')->insert(['movimiento_id' => 1, 'producto_id' => 1]);
    }
}
