<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SITE_SCOPED_UNIQUES = [
        ['carros', 'carro_id', 'nombre', 'carros_sede_name_null_unique'],
        ['recetas', 'receta_id', 'numero_receta', 'recetas_sede_number_null_unique'],
    ];

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertNoDuplicateScopes();

        if (DB::getDriverName() === 'mysql') {
            $this->assertMysqlVersionSupportsFunctionalIndexes();
            $this->ensureMysqlIndexes();

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->ensureSqliteIndexes();

            return;
        }

        throw new RuntimeException('La unicidad de ámbitos opcionales solo está implementada para MySQL y SQLite.');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            foreach (self::SITE_SCOPED_UNIQUES as [$table, , , $name]) {
                if ($this->mysqlIndexExists($table, $name)) {
                    DB::statement('DROP INDEX `'.$name.'` ON `'.$table.'`');
                }
            }

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach (self::SITE_SCOPED_UNIQUES as [, , , $name]) {
                DB::statement('DROP INDEX IF EXISTS "'.$name.'"');
            }
        }
    }

    private function assertSchemaReady(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, $primaryKey, $valueColumn]) {
            foreach ([$primaryKey, 'sede_id', $valueColumn] as $column) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede reforzar la unicidad opcional: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertNoDuplicateScopes(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, , $valueColumn]) {
            $duplicates = DB::table($table)
                ->selectRaw('COALESCE(`sede_id`, 0) AS sede_scope, `'.$valueColumn.'`, COUNT(*) AS duplicate_count')
                ->groupByRaw('COALESCE(`sede_id`, 0), `'.$valueColumn.'`')
                ->havingRaw('COUNT(*) > 1')
                ->exists();

            if ($duplicates) {
                throw new RuntimeException(
                    "No se puede reforzar la unicidad de {$table}: hay valores repetidos dentro de la misma sede o del ámbito global."
                );
            }
        }
    }

    private function assertMysqlVersionSupportsFunctionalIndexes(): void
    {
        $version = DB::selectOne('SELECT VERSION() AS version')?->version;
        if (! is_string($version) || str_contains(strtolower($version), 'mariadb') || version_compare($version, '8.0.13', '<')) {
            throw new RuntimeException('La unicidad opcional requiere MySQL 8.0.13 o superior; MariaDB no está validado.');
        }
    }

    private function ensureMysqlIndexes(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, , $valueColumn, $name]) {
            if (! $this->mysqlIndexExists($table, $name)) {
                DB::statement(
                    'CREATE UNIQUE INDEX `'.$name.'` ON `'.$table.'` '
                    .'((COALESCE(`sede_id`, 0)), `'.$valueColumn.'`)'
                );
            }
        }
    }

    private function ensureSqliteIndexes(): void
    {
        foreach (self::SITE_SCOPED_UNIQUES as [$table, , $valueColumn, $name]) {
            DB::statement(
                'CREATE UNIQUE INDEX IF NOT EXISTS "'.$name.'" ON "'.$table.'" '
                .'(COALESCE("sede_id", 0), "'.$valueColumn.'")'
            );
        }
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
