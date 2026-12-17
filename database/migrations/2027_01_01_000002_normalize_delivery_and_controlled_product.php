<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RELATIONS = [
        ['entrega_detalle', 'entrega_detalle_id', 'delivery_detail_lot_product_fk'],
        ['movimientos_controlados', 'movimiento_controlado_id', 'controlled_movement_lot_product_fk'],
    ];

    private const LOT_REFERENCE_TABLES = [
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
    ];

    private const PRODUCT_IMMUTABILITY_TRIGGER = 'lotes_guard_used_product_reassignment';

    public function up(): void
    {
        $this->assertSchemaReady(true);
        $this->assertNoMismatchedProducts();
        $this->ensureLotIndexes();
        if (DB::getDriverName() === 'mysql') {
            $this->ensureProductImmutabilityTrigger();
        }

        foreach (self::RELATIONS as [$table]) {
            $this->dropForeignKey($table, ['lote_id', 'producto_id']);
            $this->dropForeignKey($table, ['producto_id']);
            $this->dropProductIndexes($table);
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('producto_id'));
        }

        if (Schema::hasIndex('lotes', 'lotes_id_producto_unique')) {
            Schema::table('lotes', fn (Blueprint $blueprint) => $blueprint->dropUnique('lotes_id_producto_unique'));
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->ensureProductImmutabilityTrigger();
        }
    }

    public function down(): void
    {
        $this->assertSchemaReady(false);
        $this->assertReferencedLotsExist();
        $this->ensureUniqueLotProductIndex();
        if (DB::getDriverName() === 'sqlite') {
            $this->dropProductImmutabilityTrigger();
        }

        foreach (self::RELATIONS as [$table]) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->bigInteger('producto_id')->nullable());
            DB::table($table)->update([
                'producto_id' => DB::raw(
                    '(SELECT producto_id FROM lotes WHERE lotes.lote_id = '.$table.'.lote_id)'
                ),
            ]);

            if (DB::table($table)->whereNull('producto_id')->exists()) {
                throw new RuntimeException("No se puede restaurar {$table}.producto_id desde el lote asociado.");
            }

            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->bigInteger('producto_id')->nullable(false)->change());
            $this->ensureIndex($table, ['producto_id'], $table.'_producto_id_idx');
            $this->ensureForeignKey($table, ['producto_id'], 'productos', ['producto_id'], $table.'_producto_id_fk');
            $this->ensureForeignKey(
                $table,
                ['lote_id', 'producto_id'],
                'lotes',
                ['lote_id', 'producto_id'],
                self::RELATIONS[array_search($table, array_column(self::RELATIONS, 0), true)][2]
            );
        }

        if (DB::getDriverName() === 'mysql') {
            $this->dropProductImmutabilityTrigger();
        }
    }

    private function assertSchemaReady(bool $expectProductCopies): void
    {
        foreach (['lotes' => ['lote_id', 'producto_id', 'numero_lote']] as $table => $columns) {
            $this->assertColumnsExist($table, $columns);
        }

        if (! $this->hasIndex('lotes', ['producto_id', 'numero_lote'], true)) {
            throw new RuntimeException('No se puede normalizar el producto de los lotes: falta UNIQUE (producto_id, numero_lote).');
        }

        foreach (self::RELATIONS as [$table]) {
            $columns = ['lote_id'];
            if ($expectProductCopies) {
                $columns[] = 'producto_id';
            }
            $this->assertColumnsExist($table, $columns);

            $lotForeignKey = $this->foreignKey($table, ['lote_id']);
            if ($lotForeignKey === null
                || ($lotForeignKey['foreign_table'] ?? null) !== 'lotes'
                || ($lotForeignKey['foreign_columns'] ?? []) !== ['lote_id']) {
                throw new RuntimeException("No se puede normalizar {$table}: falta su FK simple hacia lotes.");
            }
        }
    }

    private function assertColumnsExist(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            throw new RuntimeException("No se puede normalizar producto desde lotes: falta la tabla {$table}.");
        }

        foreach ($columns as $column) {
            if (! Schema::hasColumn($table, $column)) {
                throw new RuntimeException("No se puede normalizar producto desde lotes: falta {$table}.{$column}.");
            }
        }
    }

    private function assertNoMismatchedProducts(): void
    {
        foreach (self::RELATIONS as [$table]) {
            $mismatches = DB::table($table.' as source')
                ->leftJoin('lotes as lot', 'lot.lote_id', '=', 'source.lote_id')
                ->where(function ($query): void {
                    $query->whereNull('lot.lote_id')
                        ->orWhereNull('source.producto_id')
                        ->orWhereColumn('source.producto_id', '<>', 'lot.producto_id');
                })
                ->exists();

            if ($mismatches) {
                throw new RuntimeException(
                    "No se puede normalizar producto desde lotes: hay copias incompatibles en {$table}; se conservaron los datos."
                );
            }
        }
    }

    private function assertReferencedLotsExist(): void
    {
        foreach (self::RELATIONS as [$table]) {
            if (DB::table($table.' as source')
                ->leftJoin('lotes as lot', 'lot.lote_id', '=', 'source.lote_id')
                ->whereNull('lot.lote_id')
                ->exists()) {
                throw new RuntimeException("No se puede restaurar {$table}.producto_id: hay referencias a lotes inexistentes.");
            }
        }
    }

    private function ensureLotIndexes(): void
    {
        foreach (self::RELATIONS as [$table]) {
            $this->ensureIndex($table, ['lote_id'], $table.'_lote_id_idx');
        }
    }

    private function ensureUniqueLotProductIndex(): void
    {
        if (! $this->hasIndex('lotes', ['lote_id', 'producto_id'], true)) {
            Schema::table('lotes', fn (Blueprint $blueprint) => $blueprint
                ->unique(['lote_id', 'producto_id'], 'lotes_id_producto_unique'));
        }
    }

    private function dropProductIndexes(string $table): void
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (in_array('producto_id', $index['columns'] ?? [], true)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index['name']));
            }
        }
    }

    private function ensureIndex(string $table, array $columns, string $name): void
    {
        if (! $this->hasIndex($table, $columns)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
        }
    }

    private function hasIndex(string $table, array $columns, bool $unique = false): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['columns'] ?? []) === $columns
                && (bool) ($index['unique'] ?? false) === $unique
        );
    }

    private function ensureForeignKey(
        string $table,
        array $columns,
        string $parentTable,
        array $parentColumns,
        string $name
    ): void {
        $existing = $this->foreignKey($table, $columns);
        if ($existing !== null) {
            if (($existing['foreign_table'] ?? null) !== $parentTable
                || ($existing['foreign_columns'] ?? []) !== $parentColumns) {
                throw new RuntimeException("No se puede restaurar {$name}: existe una FK incompatible.");
            }

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
            ->foreign($columns, $name)
            ->references($parentColumns)
            ->on($parentTable));
    }

    private function dropForeignKey(string $table, array $columns): void
    {
        $foreignKey = $this->foreignKey($table, $columns);
        if ($foreignKey === null) {
            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
            ->dropForeign(DB::getDriverName() === 'sqlite' ? $columns : $foreignKey['name']));
    }

    private function foreignKey(string $table, array $columns): ?array
    {
        return collect(Schema::getForeignKeys($table))->first(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
        );
    }

    private function ensureProductImmutabilityTrigger(): void
    {
        $referenceTables = array_values(array_filter(
            self::LOT_REFERENCE_TABLES,
            static fn (string $table): bool => Schema::hasTable($table)
        ));
        $existing = $this->productImmutabilityTriggerSql();
        if ($existing !== null) {
            if (! str_contains($existing, 'producto_id')
                || collect($referenceTables)->contains(
                    static fn (string $table): bool => ! str_contains($existing, $table)
                )) {
                throw new RuntimeException('Ya existe un trigger incompatible para proteger producto_id de lotes usados.');
            }

            return;
        }

        $lotReferences = collect($referenceTables)
            ->map(static fn (string $table): string => 'EXISTS (SELECT 1 FROM `'.$table.'` WHERE `lote_id` = OLD.`lote_id`)')
            ->implode(' OR ');

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared(
                'CREATE TRIGGER `'.self::PRODUCT_IMMUTABILITY_TRIGGER.'` BEFORE UPDATE ON `lotes` '
                .'FOR EACH ROW BEGIN '
                .'IF NOT (NEW.`producto_id` <=> OLD.`producto_id`) THEN '
                .'IF '.$lotReferences.' THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'No se puede reasignar un lote con referencias históricas.\'; '
                .'END IF; END IF; END'
            );

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $sqliteLotReferences = collect($referenceTables)
                ->map(static fn (string $table): string => 'EXISTS (SELECT 1 FROM "'.$table.'" WHERE "lote_id" = OLD."lote_id")')
                ->implode(' OR ');
            DB::unprepared(
                'CREATE TRIGGER "'.self::PRODUCT_IMMUTABILITY_TRIGGER.'" BEFORE UPDATE OF "producto_id" ON "lotes" '
                .'WHEN NEW."producto_id" <> OLD."producto_id" AND ('.$sqliteLotReferences.') '
                .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar un lote con referencias históricas.\'); END'
            );

            return;
        }

        throw new RuntimeException('La protección de reasignación de producto solo está implementada para MySQL y SQLite.');
    }

    private function dropProductImmutabilityTrigger(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS `'.self::PRODUCT_IMMUTABILITY_TRIGGER.'`');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS "'.self::PRODUCT_IMMUTABILITY_TRIGGER.'"');
        }
    }

    private function productImmutabilityTriggerSql(): ?string
    {
        if (DB::getDriverName() === 'mysql') {
            $trigger = DB::table('information_schema.TRIGGERS')
                ->where('TRIGGER_SCHEMA', DB::getDatabaseName())
                ->where('TRIGGER_NAME', self::PRODUCT_IMMUTABILITY_TRIGGER)
                ->value('ACTION_STATEMENT');

            return is_string($trigger) ? $trigger : null;
        }

        if (DB::getDriverName() === 'sqlite') {
            $trigger = DB::table('sqlite_master')
                ->where('type', 'trigger')
                ->where('name', self::PRODUCT_IMMUTABILITY_TRIGGER)
                ->value('sql');

            return is_string($trigger) ? $trigger : null;
        }

        return null;
    }
};
