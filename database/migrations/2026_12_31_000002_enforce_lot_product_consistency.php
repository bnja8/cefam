<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PRODUCT_LOT_RELATIONS = [
        ['entrega_detalle', 'delivery_detail_lot_product_fk'],
        ['movimientos_controlados', 'controlled_movement_lot_product_fk'],
    ];

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertNoMismatchedProducts();

        if (! $this->hasUniqueIndex('lotes', ['lote_id', 'producto_id'])) {
            Schema::table('lotes', fn (Blueprint $table) => $table
                ->unique(['lote_id', 'producto_id'], 'lotes_id_producto_unique'));
        }

        foreach (self::PRODUCT_LOT_RELATIONS as [$table, $name]) {
            $existingForeignKey = collect(Schema::getForeignKeys($table))->first(
                static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === ['lote_id', 'producto_id']
            );
            if ($existingForeignKey !== null
                && (($existingForeignKey['foreign_table'] ?? null) !== 'lotes'
                    || ($existingForeignKey['foreign_columns'] ?? []) !== ['lote_id', 'producto_id'])) {
                throw new RuntimeException(
                    "No se puede reforzar la coherencia lote-producto: {$table} ya tiene una FK incompatible."
                );
            }

            if ($existingForeignKey === null) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->foreign(['lote_id', 'producto_id'], $name)
                    ->references(['lote_id', 'producto_id'])
                    ->on('lotes'));
            }
        }
    }

    public function down(): void
    {
        foreach (array_reverse(self::PRODUCT_LOT_RELATIONS) as [$table]) {
            if (Schema::hasTable($table) && Schema::hasForeignKey($table, ['lote_id', 'producto_id'])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->dropForeign(['lote_id', 'producto_id']));
            }
        }

        if (Schema::hasTable('lotes') && Schema::hasIndex('lotes', 'lotes_id_producto_unique')) {
            Schema::table('lotes', fn (Blueprint $blueprint) => $blueprint
                ->dropUnique('lotes_id_producto_unique'));
        }
    }

    private function assertSchemaReady(): void
    {
        foreach (['lotes' => ['lote_id', 'producto_id']] as $table => $columns) {
            $this->assertColumnsExist($table, $columns);
        }

        foreach (self::PRODUCT_LOT_RELATIONS as [$table]) {
            $this->assertColumnsExist($table, ['lote_id', 'producto_id']);
        }
    }

    private function assertColumnsExist(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            throw new RuntimeException("No se puede reforzar la coherencia lote-producto: falta la tabla {$table}.");
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                throw new RuntimeException("No se puede reforzar la coherencia lote-producto: falta {$table}.{$column}.");
            }
        }
    }

    private function hasUniqueIndex(string $table, array $columns): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === $columns
        );
    }

    private function assertNoMismatchedProducts(): void
    {
        foreach (self::PRODUCT_LOT_RELATIONS as [$table]) {
            $mismatch = DB::table($table.' as source')
                ->leftJoin('lotes as target', 'target.lote_id', '=', 'source.lote_id')
                ->whereNotNull('source.lote_id')
                ->whereNotNull('source.producto_id')
                ->where(function ($query): void {
                    $query->whereNull('target.lote_id')
                        ->orWhereColumn('source.producto_id', '<>', 'target.producto_id');
                })
                ->exists();

            if ($mismatch) {
                throw new RuntimeException(
                    "No se puede reforzar la coherencia lote-producto: hay registros incompatibles en {$table}; revísalos sin fusionar ni borrar datos."
                );
            }
        }
    }
};
