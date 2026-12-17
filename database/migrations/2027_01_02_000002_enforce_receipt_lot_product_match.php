<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const LOT_INDEX = 'lotes_receipt_lot_product_unique';

    private const RECEIPT_FOREIGN_KEY = 'remesa_detalle_lot_product_fk';

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertReceiptPairsAreConsistent();
        $this->withLotReassignmentGuardSuspended(function (): void {
            $this->ensureProductForeignKey();
            $this->ensureLotProductUniqueIndex();
            $this->ensureReceiptLotProductForeignKey();
        });
    }

    public function down(): void
    {
        $this->withLotReassignmentGuardSuspended(function (): void {
            $foreignKey = $this->foreignKey('remesa_detalle', ['lote_id', 'producto_id']);
            if ($foreignKey !== null
                && ($foreignKey['foreign_table'] ?? null) === 'lotes'
                && ($foreignKey['foreign_columns'] ?? []) === ['lote_id', 'producto_id']) {
                Schema::table('remesa_detalle', fn (Blueprint $table) => $table
                    ->dropForeign(DB::getDriverName() === 'sqlite' ? ['lote_id', 'producto_id'] : $foreignKey['name']));
            }

            if (Schema::hasTable('lotes') && Schema::hasIndex('lotes', self::LOT_INDEX)) {
                Schema::table('lotes', fn (Blueprint $table) => $table->dropUnique(self::LOT_INDEX));
            }
        });
    }

    private function assertSchemaReady(): void
    {
        foreach ([
            'lotes' => ['lote_id', 'producto_id'],
            'remesa_detalle' => ['lote_id', 'producto_id'],
            'productos' => ['producto_id'],
        ] as $table => $columns) {
            foreach ($columns as $column) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede validar producto y lote recibidos: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertReceiptPairsAreConsistent(): void
    {
        $mismatch = DB::table('remesa_detalle as detail')
            ->leftJoin('lotes as lot', 'lot.lote_id', '=', 'detail.lote_id')
            ->whereNotNull('detail.lote_id')
            ->where(function ($query): void {
                $query->whereNull('lot.lote_id')
                    ->orWhereColumn('detail.producto_id', '<>', 'lot.producto_id');
            })
            ->exists();

        if ($mismatch) {
            throw new RuntimeException(
                'No se puede validar producto y lote recibidos: hay detalles incompatibles; conserva y revisa la evidencia antes de migrar.'
            );
        }
    }

    private function ensureProductForeignKey(): void
    {
        $existing = $this->foreignKey('remesa_detalle', ['producto_id']);
        if ($existing !== null) {
            if (($existing['foreign_table'] ?? null) !== 'productos'
                || ($existing['foreign_columns'] ?? []) !== ['producto_id']) {
                throw new RuntimeException('remesa_detalle.producto_id ya tiene una FK incompatible.');
            }

            return;
        }

        Schema::table('remesa_detalle', fn (Blueprint $table) => $table
            ->foreign('producto_id', 'remesa_detalle_producto_fk')
            ->references('producto_id')
            ->on('productos'));
    }

    private function ensureLotProductUniqueIndex(): void
    {
        $exists = collect(Schema::getIndexes('lotes'))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['lote_id', 'producto_id']
        );

        if (! $exists) {
            Schema::table('lotes', fn (Blueprint $table) => $table
                ->unique(['lote_id', 'producto_id'], self::LOT_INDEX));
        }
    }

    private function ensureReceiptLotProductForeignKey(): void
    {
        $existing = $this->foreignKey('remesa_detalle', ['lote_id', 'producto_id']);
        if ($existing !== null) {
            if (($existing['foreign_table'] ?? null) !== 'lotes'
                || ($existing['foreign_columns'] ?? []) !== ['lote_id', 'producto_id']) {
                throw new RuntimeException('remesa_detalle ya tiene una FK compuesta incompatible.');
            }

            return;
        }

        Schema::table('remesa_detalle', fn (Blueprint $table) => $table
            ->foreign(['lote_id', 'producto_id'], self::RECEIPT_FOREIGN_KEY)
            ->references(['lote_id', 'producto_id'])
            ->on('lotes'));
    }

    private function foreignKey(string $table, array $columns): ?array
    {
        return collect(Schema::getForeignKeys($table))->first(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
        );
    }

    private function withLotReassignmentGuardSuspended(callable $operation): void
    {
        if (DB::getDriverName() !== 'sqlite' || ! Schema::hasTable('lotes')) {
            $operation();

            return;
        }

        $triggers = DB::table('sqlite_master')
            ->where('type', 'trigger')
            ->where(function ($query): void {
                $query->where('tbl_name', 'remesa_detalle')
                    ->orWhere('name', 'lotes_guard_used_product_reassignment');
            })
            ->get(['name', 'sql']);
        if ($triggers->isEmpty()) {
            $operation();

            return;
        }

        foreach ($triggers as $trigger) {
            DB::unprepared('DROP TRIGGER "'.str_replace('"', '""', $trigger->name).'"');
        }

        try {
            $operation();
        } finally {
            foreach ($triggers as $trigger) {
                DB::unprepared($trigger->sql);
            }
        }
    }
};
