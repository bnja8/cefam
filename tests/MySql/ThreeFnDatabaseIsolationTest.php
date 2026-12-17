<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\MySql;

use Illuminate\Support\Facades\DB;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\MySqlTestSafety;
use Tests\TestCase;

class ThreeFnDatabaseIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        MySqlTestSafety::assertCurrentConnection();
    }

    public function test_laravel_mysql_connection_targets_only_the_isolated_test_database(): void
    {
        $connection = config('database.connections.'.DB::getDefaultConnection());

        $this->assertSame('mysql', $connection['driver']);
        $this->assertSame(MySqlTestSafety::expectedDatabase(), $connection['database']);
        $this->assertSame('127.0.0.1', $connection['host']);
        $this->assertSame('cefam_test', $connection['username']);
        $this->assertSame(
            MySqlTestSafety::expectedDatabase(),
            DB::selectOne('SELECT DATABASE() AS database_name')->database_name
        );
    }

    public function test_normalized_schema_uses_canonical_profile_episode_and_lot_relationships(): void
    {
        foreach ([
            'pacientes' => ['nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono'],
            'personal_salud' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
            'usuarios' => ['nombre', 'apellidoPaterno', 'apellidoMaterno', 'telefono'],
            'personas_autorizadas' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
            'antecedentes_pacientes' => ['paciente_rut', 'sede_id'],
            'consultas_medicas' => ['sede_id'],
            'entrega_detalle' => ['producto_id'],
            'movimientos_controlados' => ['producto_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn($table, $column), "{$table}.{$column} should be derived from its canonical parent.");
            }
        }

        $this->assertTrue(Schema::hasColumn('consultas_medicas', 'sede_derivacion_id'));
        $this->assertTrue($this->hasForeignKey(
            'antecedentes_pacientes',
            ['ingreso_id'],
            'ingresos_pacientes',
            ['ingreso_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'recetas',
            ['ingreso_id', 'consulta_id'],
            'consultas_medicas',
            ['ingreso_id', 'consulta_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'recetas',
            ['ingreso_id', 'paciente_rut', 'sede_id'],
            'ingresos_pacientes',
            ['ingreso_id', 'paciente_rut', 'sede_id']
        ));
        $this->assertTrue(collect(Schema::getIndexes('lotes'))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['producto_id', 'numero_lote']
        ));
    }

    public function test_mysql_prevents_reassigning_a_lot_referenced_by_inventory(): void
    {
        $trigger = DB::selectOne(
            'SELECT ACTION_STATEMENT FROM information_schema.TRIGGERS '
            .'WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = ?',
            ['lotes_guard_used_product_reassignment']
        );
        $this->assertNotNull($trigger);
        foreach ([
            'alertas',
            'entrega_detalle',
            'inventario',
            'kardex_inventario',
            'movimientos_controlados',
            'movimientos_inventario',
            'preparacion_unidosis_detalle',
            'remesa_detalle',
            'solicitudes_ajuste_inventario',
            'traspaso_detalle',
        ] as $table) {
            $this->assertStringContainsString($table, $trigger->ACTION_STATEMENT);
        }

        $lot = DB::table('inventario as inventory')
            ->join('lotes as lot', 'lot.lote_id', '=', 'inventory.lote_id')
            ->where('inventory.cantidad', '>', 0)
            ->first(['lot.lote_id', 'lot.producto_id', 'lot.numero_lote']);
        $this->assertNotNull($lot, 'The isolated database must contain a synthetic stocked lot.');

        $replacementProductId = DB::table('productos')
            ->where('producto_id', '<>', $lot->producto_id)
            ->whereNotExists(function ($query) use ($lot): void {
                $query->selectRaw('1')
                    ->from('lotes')
                    ->whereColumn('lotes.producto_id', 'productos.producto_id')
                    ->where('lotes.numero_lote', $lot->numero_lote);
            })
            ->value('producto_id');
        $this->assertNotNull($replacementProductId, 'A different synthetic product must be available.');

        try {
            DB::table('lotes')->where('lote_id', $lot->lote_id)->update([
                'producto_id' => $replacementProductId,
            ]);
            $this->fail('A lot referenced by inventory must retain its product.');
        } catch (QueryException) {
            $this->assertSame(
                (int) $lot->producto_id,
                (int) DB::table('lotes')->where('lote_id', $lot->lote_id)->value('producto_id')
            );
        }
    }

    public function test_mysql_receipt_trigger_protects_referenced_lot_but_does_not_validate_product_pair_on_insert(): void
    {
        $productIds = DB::table('productos')->orderBy('producto_id')->limit(2)->pluck('producto_id');
        $userRut = DB::table('usuarios')->orderBy('rut')->value('rut');
        $siteId = DB::table('sedes')->orderBy('sede_id')->value('sede_id');
        $this->assertCount(2, $productIds);
        $this->assertNotNull($userRut);
        $this->assertNotNull($siteId);

        $lotProductId = (int) $productIds[0];
        $detailProductId = (int) $productIds[1];
        $lotNumber = 'RECEIPT-'.Str::uuid();
        $this->assertFalse(collect(Schema::getForeignKeys('remesa_detalle'))->contains(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === ['producto_id', 'lote_id']
                && ($foreignKey['foreign_table'] ?? null) === 'lotes'
        ));

        DB::beginTransaction();
        try {
            $lotId = DB::table('lotes')->insertGetId([
                'producto_id' => $lotProductId,
                'numero_lote' => $lotNumber,
                'fecha_vencimiento' => now()->addYear()->toDateString(),
            ]);
            $shipmentId = DB::table('remesas')->insertGetId([
                'codigo_remesa' => 'TEST-'.Str::uuid(),
                'origen' => 'Prueba sintética',
                'fecha_recepcion' => now(),
                'usuario_rut' => $userRut,
                'sede_id' => $siteId,
            ]);
            DB::table('remesa_detalle')->insert([
                'remesa_id' => $shipmentId,
                'producto_id' => $detailProductId,
                'lote_id' => $lotId,
                'numero_lote' => $lotNumber,
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 1,
            ]);

            $this->assertSame($detailProductId, (int) DB::table('remesa_detalle')
                ->where('remesa_id', $shipmentId)
                ->value('producto_id'));

            try {
                DB::table('lotes')->where('lote_id', $lotId)->update(['producto_id' => $detailProductId]);
                $this->fail('A lot referenced by a receipt detail must retain its product.');
            } catch (QueryException) {
                $this->assertSame(
                    $lotProductId,
                    (int) DB::table('lotes')->where('lote_id', $lotId)->value('producto_id')
                );
            }
        } finally {
            DB::rollBack();
        }
    }

    public function test_mysql_installs_optional_context_checks_and_global_site_scope_uniqueness(): void
    {
        foreach ([
            'entregas_recipe_requires_site_check',
            'sedes_city_region_pair_check',
            'adjustment_group_requires_site_check',
        ] as $constraint) {
            $this->assertTrue(DB::table('information_schema.TABLE_CONSTRAINTS')
                ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
                ->where('CONSTRAINT_NAME', $constraint)
                ->where('CONSTRAINT_TYPE', 'CHECK')
                ->exists(), "Missing check constraint {$constraint}.");
        }

        foreach ([
            'roles' => 'roles_sede_name_null_unique',
            'programas_salud' => 'programas_sede_name_null_unique',
            'ubicaciones' => 'ubicaciones_sede_name_null_unique',
        ] as $table => $index) {
            $functionalIndex = DB::selectOne(
                'SELECT NON_UNIQUE, EXPRESSION FROM information_schema.STATISTICS '
                .'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? '
                .'AND EXPRESSION IS NOT NULL LIMIT 1',
                [$table, $index]
            );
            $this->assertNotNull($functionalIndex, "Missing functional unique index {$index}.");
            $this->assertSame(0, (int) $functionalIndex->NON_UNIQUE);
            $this->assertStringContainsString('coalesce', strtolower($functionalIndex->EXPRESSION));
        }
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
