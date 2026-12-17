<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FOREIGN_KEYS = [
        ['forma_farmaceutica_id', 'formas_farmaceuticas', 'forma_farmaceutica_id', 'productos_forma_farmaceutica_fk'],
        ['contenido_envase_unidad_id', 'unidades_medida', 'unidad_medida_id', 'productos_contenido_unidad_fk'],
    ];

    private ?string $stockViewSql = null;

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertNoOrphans();
        if (DB::getDriverName() !== 'sqlite') {
            $this->assertExistingForeignKeys();

            return;
        }

        $this->suspendStockViewForSqlite();

        try {
            foreach (self::FOREIGN_KEYS as [$column, $referencedTable, $referencedColumn, $name]) {
                if (! Schema::hasIndex('productos', [$column])) {
                    Schema::table('productos', fn (Blueprint $blueprint) => $blueprint
                        ->index($column, $name.'_idx'));
                }

                $existing = collect(Schema::getForeignKeys('productos'))->first(
                    static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === [$column]
                );
                if ($existing !== null) {
                    if (($existing['foreign_table'] ?? null) !== $referencedTable
                        || ($existing['foreign_columns'] ?? []) !== [$referencedColumn]) {
                        throw new RuntimeException("La FK productos.{$column} ya apunta a una tabla incompatible.");
                    }

                    continue;
                }

                Schema::table('productos', fn (Blueprint $blueprint) => $blueprint
                    ->foreign($column, $name)
                    ->references($referencedColumn)
                    ->on($referencedTable));
            }
        } finally {
            $this->restoreStockViewForSqlite();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            return;
        }

        $this->suspendStockViewForSqlite();

        try {
            foreach (array_reverse(self::FOREIGN_KEYS) as [$column, $_table, $_referencedColumn, $name]) {
                if (Schema::hasForeignKey('productos', [$column])) {
                    Schema::table('productos', fn (Blueprint $blueprint) => $blueprint->dropForeign([$column]));
                }
                if (Schema::hasIndex('productos', $name.'_idx')) {
                    Schema::table('productos', fn (Blueprint $blueprint) => $blueprint->dropIndex($name.'_idx'));
                }
            }
        } finally {
            $this->restoreStockViewForSqlite();
        }
    }

    private function assertSchemaReady(): void
    {
        foreach ([
            'productos' => array_column(self::FOREIGN_KEYS, 0),
            'formas_farmaceuticas' => ['forma_farmaceutica_id'],
            'unidades_medida' => ['unidad_medida_id'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se pueden agregar FK farmacéuticas: falta {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se pueden agregar FK farmacéuticas: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertNoOrphans(): void
    {
        foreach (self::FOREIGN_KEYS as [$column, $referencedTable, $referencedColumn]) {
            $orphan = DB::table('productos as source')
                ->leftJoin($referencedTable.' as target', 'target.'.$referencedColumn, '=', 'source.'.$column)
                ->whereNotNull('source.'.$column)
                ->whereNull('target.'.$referencedColumn)
                ->exists();
            if ($orphan) {
                throw new RuntimeException(
                    "No se puede agregar la FK productos.{$column}: hay referencias a {$referencedTable} que deben revisarse."
                );
            }
        }
    }

    private function assertExistingForeignKeys(): void
    {
        foreach (self::FOREIGN_KEYS as [$column, $referencedTable, $referencedColumn]) {
            $foreignKey = collect(Schema::getForeignKeys('productos'))->first(
                static fn (array $candidate): bool => ($candidate['columns'] ?? []) === [$column]
            );
            if ($foreignKey === null
                || ($foreignKey['foreign_table'] ?? null) !== $referencedTable
                || ($foreignKey['foreign_columns'] ?? []) !== [$referencedColumn]) {
                throw new RuntimeException(
                    "La migración histórica de catálogo no dejó la FK esperada para productos.{$column}; se detiene sin modificar MySQL."
                );
            }
        }
    }

    private function suspendStockViewForSqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite' || ! Schema::hasView('vw_stock_producto_ubicacion')) {
            return;
        }

        $this->stockViewSql = DB::table('sqlite_master')
            ->where('type', 'view')
            ->where('name', 'vw_stock_producto_ubicacion')
            ->value('sql');
        DB::statement('DROP VIEW `vw_stock_producto_ubicacion`');
    }

    private function restoreStockViewForSqlite(): void
    {
        if (DB::getDriverName() !== 'sqlite' || $this->stockViewSql === null) {
            return;
        }

        DB::unprepared($this->stockViewSql);
        $this->stockViewSql = null;
    }
};
