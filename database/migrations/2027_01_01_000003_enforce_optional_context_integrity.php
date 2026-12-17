<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SITE_SCOPED_UNIQUES = [
        ['roles', 'rol_id', 'nombre', 'roles_sede_name_null_unique'],
        ['programas_salud', 'programa_id', 'nombre', 'programas_sede_name_null_unique'],
        ['ubicaciones', 'ubicacion_id', 'nombre', 'ubicaciones_sede_name_null_unique'],
    ];

    private const CHECKS = [
        ['entregas', 'entregas_recipe_requires_site_check'],
        ['sedes', 'sedes_city_region_pair_check'],
        ['solicitudes_ajuste_inventario', 'adjustment_group_requires_site_check'],
    ];

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertOptionalContextsAreConsistent();
        $this->assertSiteScopedNamesAreUnique();

        if (DB::getDriverName() === 'mysql') {
            $this->ensureMysqlChecks();
            $this->ensureMysqlSiteScopedUniqueIndexes();

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->ensureSqliteGuards();
            $this->ensureSqliteSiteScopedUniqueIndexes();

            return;
        }

        throw new RuntimeException('La integridad de contextos opcionales solo está implementada para MySQL y SQLite.');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (self::CHECKS as [$table, $name]) {
                if ($this->mysqlCheckExists($table, $name)) {
                    DB::statement('ALTER TABLE `'.$table.'` DROP CHECK `'.$name.'`');
                }
            }

            foreach (self::SITE_SCOPED_UNIQUES as [$table, , , $name]) {
                if ($this->mysqlIndexExists($table, $name)) {
                    DB::statement('DROP INDEX `'.$name.'` ON `'.$table.'`');
                }
            }

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach ($this->sqliteTriggerNames() as $name) {
                DB::unprepared('DROP TRIGGER IF EXISTS "'.$name.'"');
            }

            foreach (self::SITE_SCOPED_UNIQUES as [, , , $name]) {
                DB::statement('DROP INDEX IF EXISTS "'.$name.'"');
            }
        }
    }

    private function assertSchemaReady(): void
    {
        $requiredColumns = [
            'entregas' => ['entrega_id', 'receta_id', 'sede_id'],
            'sedes' => ['sede_id', 'region_id', 'ciudad_id'],
            'solicitudes_ajuste_inventario' => ['solicitud_ajuste_id', 'grupo_ajuste_id', 'sede_id'],
        ];
        foreach (self::SITE_SCOPED_UNIQUES as [$table, $primaryKey, $name]) {
            $requiredColumns[$table] = [$primaryKey, 'sede_id', $name];
        }

        foreach ($requiredColumns as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se pueden reforzar contextos opcionales: falta la tabla {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se pueden reforzar contextos opcionales: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertOptionalContextsAreConsistent(): void
    {
        $invalidDelivery = DB::table('entregas')
            ->whereNotNull('receta_id')
            ->whereNull('sede_id')
            ->exists();
        $invalidSite = DB::table('sedes')
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNull('ciudad_id')->whereNotNull('region_id');
                })->orWhere(function ($query): void {
                    $query->whereNotNull('ciudad_id')->whereNull('region_id');
                });
            })
            ->exists();
        $invalidAdjustment = DB::table('solicitudes_ajuste_inventario')
            ->whereNotNull('grupo_ajuste_id')
            ->whereNull('sede_id')
            ->exists();

        if ($invalidDelivery || $invalidSite || $invalidAdjustment) {
            throw new RuntimeException(
                'No se pueden reforzar contextos opcionales: hay entregas con receta sin sede, sedes con región/ciudad parcial o ajustes agrupados sin sede.'
            );
        }
    }

    private function assertSiteScopedNamesAreUnique(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, , $name]) {
            $duplicates = DB::table($table)
                ->selectRaw('COALESCE(`sede_id`, 0) AS sede_scope, `'.$name.'`, COUNT(*) AS duplicate_count')
                ->groupByRaw('COALESCE(`sede_id`, 0), `'.$name.'`')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicates) {
                throw new RuntimeException(
                    "No se puede reforzar la unicidad de {$table}: hay nombres repetidos dentro de la misma sede o del ámbito global."
                );
            }
        }
    }

    private function ensureMysqlChecks(): void
    {
        $checks = [
            ['entregas', 'entregas_recipe_requires_site_check', '`receta_id` IS NULL OR `sede_id` IS NOT NULL'],
            ['sedes', 'sedes_city_region_pair_check', '(`ciudad_id` IS NULL AND `region_id` IS NULL) OR (`ciudad_id` IS NOT NULL AND `region_id` IS NOT NULL)'],
            ['solicitudes_ajuste_inventario', 'adjustment_group_requires_site_check', '`grupo_ajuste_id` IS NULL OR `sede_id` IS NOT NULL'],
        ];

        foreach ($checks as [$table, $name, $expression]) {
            if (! $this->mysqlCheckExists($table, $name)) {
                DB::statement('ALTER TABLE `'.$table.'` ADD CONSTRAINT `'.$name.'` CHECK ('.$expression.')');
            }
        }
    }

    private function ensureMysqlSiteScopedUniqueIndexes(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, , $name, $indexName]) {
            if (! $this->mysqlIndexExists($table, $indexName)) {
                DB::statement(
                    'CREATE UNIQUE INDEX `'.$indexName.'` ON `'.$table.'` '
                    .'((COALESCE(`sede_id`, 0)), `'.$name.'`)'
                );
            }
        }
    }

    private function ensureSqliteGuards(): void
    {
        $this->createSqliteGuard(
            'entregas_recipe_requires_site_insert',
            'entregas',
            'BEFORE INSERT',
            'NEW."receta_id" IS NOT NULL AND NEW."sede_id" IS NULL',
            'Una entrega con receta requiere sede.'
        );
        $this->createSqliteGuard(
            'entregas_recipe_requires_site_update',
            'entregas',
            'BEFORE UPDATE OF "receta_id", "sede_id"',
            'NEW."receta_id" IS NOT NULL AND NEW."sede_id" IS NULL',
            'Una entrega con receta requiere sede.'
        );
        $this->createSqliteGuard(
            'sedes_city_region_pair_insert',
            'sedes',
            'BEFORE INSERT',
            '(NEW."ciudad_id" IS NULL) <> (NEW."region_id" IS NULL)',
            'La región y la ciudad deben informarse juntas.'
        );
        $this->createSqliteGuard(
            'sedes_city_region_pair_update',
            'sedes',
            'BEFORE UPDATE OF "ciudad_id", "region_id"',
            '(NEW."ciudad_id" IS NULL) <> (NEW."region_id" IS NULL)',
            'La región y la ciudad deben informarse juntas.'
        );
        $this->createSqliteGuard(
            'adjustment_group_requires_site_insert',
            'solicitudes_ajuste_inventario',
            'BEFORE INSERT',
            'NEW."grupo_ajuste_id" IS NOT NULL AND NEW."sede_id" IS NULL',
            'Un ajuste agrupado requiere sede.'
        );
        $this->createSqliteGuard(
            'adjustment_group_requires_site_update',
            'solicitudes_ajuste_inventario',
            'BEFORE UPDATE OF "grupo_ajuste_id", "sede_id"',
            'NEW."grupo_ajuste_id" IS NOT NULL AND NEW."sede_id" IS NULL',
            'Un ajuste agrupado requiere sede.'
        );

    }

    private function ensureSqliteSiteScopedUniqueIndexes(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, , $name, $indexName]) {
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS "'.$indexName.'" ON "'.$table.'" '
                .'(COALESCE("sede_id", 0), "'.$name.'")'
            );
        }
    }

    private function createSqliteGuard(
        string $name,
        string $table,
        string $timing,
        string $condition,
        string $message
    ): void {
        DB::unprepared(
            'CREATE TRIGGER IF NOT EXISTS "'.$name.'" '.$timing.' ON "'.$table.'" '
            .'WHEN '.$condition.' BEGIN SELECT RAISE(ABORT, \''.$message.'\'); END'
        );
    }

    private function sqliteTriggerNames(): array
    {
        $names = [
            'entregas_recipe_requires_site_insert',
            'entregas_recipe_requires_site_update',
            'sedes_city_region_pair_insert',
            'sedes_city_region_pair_update',
            'adjustment_group_requires_site_insert',
            'adjustment_group_requires_site_update',
        ];

        return $names;
    }

    private function mysqlCheckExists(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }

    private function mysqlIndexExists(string $table, string $name): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('INDEX_NAME', $name)
            ->exists();
    }
};
