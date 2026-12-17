<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class OptionalContextIntegrityMigrationTest extends TestCase
{
    private string $connectionName = 'optional_context_integrity_sqlite';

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

        Schema::create('entregas', function (Blueprint $table): void {
            $table->bigIncrements('entrega_id');
            $table->bigInteger('receta_id')->nullable();
            $table->bigInteger('sede_id')->nullable();
        });
        Schema::create('sedes', function (Blueprint $table): void {
            $table->bigIncrements('sede_id');
            $table->bigInteger('region_id')->nullable();
            $table->bigInteger('ciudad_id')->nullable();
        });
        Schema::create('solicitudes_ajuste_inventario', function (Blueprint $table): void {
            $table->bigIncrements('solicitud_ajuste_id');
            $table->bigInteger('grupo_ajuste_id')->nullable();
            $table->bigInteger('sede_id')->nullable();
        });

        foreach ([
            ['carros', 'carro_id', 'nombre'],
            ['roles', 'rol_id', 'nombre'],
            ['programas_salud', 'programa_id', 'nombre'],
            ['recetas', 'receta_id', 'numero_receta'],
            ['ubicaciones', 'ubicacion_id', 'nombre'],
        ] as [$tableName, $primaryKey, $uniqueColumn]) {
            Schema::create($tableName, function (Blueprint $table) use ($primaryKey, $uniqueColumn): void {
                $table->bigIncrements($primaryKey);
                $table->bigInteger('sede_id')->nullable();
                $table->string($uniqueColumn);
            });
        }
    }

    protected function tearDown(): void
    {
        DB::purge($this->connectionName);
        DB::setDefaultConnection($this->originalConnection);
        parent::tearDown();
    }

    public function test_optional_context_checks_and_global_site_scopes_are_enforced_and_reversible(): void
    {
        DB::table('entregas')->insert(['receta_id' => null, 'sede_id' => null]);
        DB::table('sedes')->insert(['region_id' => null, 'ciudad_id' => null]);
        DB::table('solicitudes_ajuste_inventario')->insert(['grupo_ajuste_id' => null, 'sede_id' => null]);
        foreach (['roles', 'programas_salud', 'ubicaciones'] as $table) {
            DB::table($table)->insert(['sede_id' => null, 'nombre' => 'Global']);
        }

        $migration = $this->migration();
        $migration->up();

        $this->assertRejected(static fn () => DB::table('entregas')->insert([
            'receta_id' => 101,
            'sede_id' => null,
        ]));
        DB::table('entregas')->insert(['receta_id' => null, 'sede_id' => null]);
        DB::table('entregas')->insert(['receta_id' => 102, 'sede_id' => 7]);

        $this->assertRejected(static fn () => DB::table('sedes')->insert([
            'region_id' => 1,
            'ciudad_id' => null,
        ]));
        $this->assertRejected(static fn () => DB::table('sedes')->insert([
            'region_id' => null,
            'ciudad_id' => 1,
        ]));
        DB::table('sedes')->insert(['region_id' => 1, 'ciudad_id' => 2]);

        $this->assertRejected(static fn () => DB::table('solicitudes_ajuste_inventario')->insert([
            'grupo_ajuste_id' => 12,
            'sede_id' => null,
        ]));
        DB::table('solicitudes_ajuste_inventario')->insert([
            'grupo_ajuste_id' => null,
            'sede_id' => 4,
        ]);
        DB::table('solicitudes_ajuste_inventario')->insert([
            'grupo_ajuste_id' => 12,
            'sede_id' => 4,
        ]);

        foreach (['roles', 'programas_salud', 'ubicaciones'] as $table) {
            $this->assertRejected(static fn () => DB::table($table)->insert([
                'sede_id' => null,
                'nombre' => 'Global',
            ]));
            DB::table($table)->insert(['sede_id' => 10, 'nombre' => 'Local']);
            DB::table($table)->insert(['sede_id' => 11, 'nombre' => 'Local']);
        }

        $migration->down();
        $migration->up();

        foreach (['roles', 'programas_salud', 'ubicaciones'] as $table) {
            $this->assertRejected(static fn () => DB::table($table)->insert([
                'sede_id' => null,
                'nombre' => 'Global',
            ]));
        }
    }

    public function test_migration_refuses_preexisting_duplicate_global_names_before_adding_guards(): void
    {
        DB::table('roles')->insert([
            ['sede_id' => null, 'nombre' => 'Duplicado'],
            ['sede_id' => null, 'nombre' => 'Duplicado'],
        ]);

        try {
            $this->migration()->up();
            $this->fail('The migration must refuse duplicate global names before adding uniqueness guards.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('nombres repetidos', $exception->getMessage());
        }

        $guardCount = DB::table('sqlite_master')
            ->whereIn('type', ['index', 'trigger'])
            ->where('name', 'like', '%site_name_null_unique%')
            ->count();
        $this->assertSame(0, $guardCount);
    }

    public function test_carro_and_recipe_scopes_include_null_site_values_and_are_reversible(): void
    {
        $columns = ['carros' => 'nombre', 'recetas' => 'numero_receta'];
        foreach ($columns as $table => $column) {
            DB::table($table)->insert(['sede_id' => null, $column => 'Global']);
        }

        $migration = $this->remainingNullableSiteUniquenessMigration();
        $migration->up();

        foreach ($columns as $table => $column) {
            $this->assertRejected(static fn () => DB::table($table)->insert([
                'sede_id' => null,
                $column => 'Global',
            ]));

            DB::table($table)->insert(['sede_id' => 10, $column => 'Local']);
            $this->assertRejected(static fn () => DB::table($table)->insert([
                'sede_id' => 10,
                $column => 'Local',
            ]));
            DB::table($table)->insert(['sede_id' => 11, $column => 'Local']);
        }

        $migration->down();
        $migration->up();

        foreach ($columns as $table => $column) {
            $this->assertRejected(static fn () => DB::table($table)->insert([
                'sede_id' => null,
                $column => 'Global',
            ]));
        }
    }

    public function test_remaining_nullable_site_uniqueness_migration_refuses_existing_duplicates(): void
    {
        DB::table('carros')->insert([
            ['sede_id' => null, 'nombre' => 'Duplicado'],
            ['sede_id' => null, 'nombre' => 'Duplicado'],
        ]);

        try {
            $this->remainingNullableSiteUniquenessMigration()->up();
            $this->fail('The migration must refuse duplicate global values before adding indexes.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('valores repetidos', $exception->getMessage());
        }

        $indexCount = DB::table('sqlite_master')
            ->where('type', 'index')
            ->whereIn('name', ['carros_sede_name_null_unique', 'recetas_sede_number_null_unique'])
            ->count();
        $this->assertSame(0, $indexCount);
    }

    private function assertRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('The database must reject an incomplete optional context or duplicate global value.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    private function migration(): object
    {
        return require database_path('migrations/2027_01_01_000003_enforce_optional_context_integrity.php');
    }

    private function remainingNullableSiteUniquenessMigration(): object
    {
        return require database_path('migrations/2027_01_01_000004_enforce_remaining_nullable_site_uniques.php');
    }
}
