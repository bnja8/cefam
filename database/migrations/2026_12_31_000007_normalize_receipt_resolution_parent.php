<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const IMMUTABILITY_TRIGGER = 'remesa_detalle_guard_resolved_remesa';

    private const RESOLUTION_DETAIL_FK = 'resoluciones_recepcion_detail_fk';

    private const RESOLUTION_DETAIL_INDEX = 'resoluciones_recepcion_detail_fk_idx';

    private const OLD_DETAIL_PARENT_FK = 'resoluciones_recepcion_detail_parent_fk';

    private const OLD_DETAIL_PARENT_INDEX = 'resoluciones_recepcion_detail_parent_fk';

    private const OLD_RESOLUTION_SHIPMENT_FK = 'resoluciones_recepcion_remesa_fk';

    private const OLD_RESOLUTION_SHIPMENT_INDEX = 'resoluciones_recepcion_detalle_idx';

    private const PARENT_UNIQUE_INDEX = 'remesa_detail_parent_unique';

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertNoIncompatibleResolutionPairs();
        $this->dropImmutabilityTrigger();

        $this->ensureIndex('resoluciones_recepcion', ['remesa_detalle_id'], self::RESOLUTION_DETAIL_INDEX);
        $this->ensureForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id'],
            'remesa_detalle',
            ['remesa_detalle_id'],
            self::RESOLUTION_DETAIL_FK
        );

        $this->dropForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id', 'remesa_id'],
            self::OLD_DETAIL_PARENT_FK
        );
        $this->dropForeignKey(
            'resoluciones_recepcion',
            ['remesa_id'],
            self::OLD_RESOLUTION_SHIPMENT_FK
        );

        $this->dropIndexIfExists('resoluciones_recepcion', self::OLD_DETAIL_PARENT_INDEX);
        $this->dropIndexIfExists('resoluciones_recepcion', self::OLD_RESOLUTION_SHIPMENT_INDEX);
        $this->dropIndexIfExists('remesa_detalle', self::PARENT_UNIQUE_INDEX);

        Schema::table('resoluciones_recepcion', function (Blueprint $table): void {
            $table->dropColumn('remesa_id');
        });

        $this->ensureImmutabilityTrigger();
    }

    public function down(): void
    {
        if (! Schema::hasTable('resoluciones_recepcion')
            || ! Schema::hasTable('remesa_detalle')
            || ! Schema::hasTable('remesas')
            || ! Schema::hasColumn('resoluciones_recepcion', 'remesa_detalle_id')) {
            throw new RuntimeException('No se puede revertir la normalización: falta el esquema de recepción esperado.');
        }

        $this->dropImmutabilityTrigger();

        if (! Schema::hasColumn('resoluciones_recepcion', 'remesa_id')) {
            Schema::table('resoluciones_recepcion', function (Blueprint $table): void {
                $table->bigInteger('remesa_id')->nullable()->after('resolucion_recepcion_id');
            });
        }

        DB::table('resoluciones_recepcion')->update([
            'remesa_id' => DB::raw(
                '(SELECT remesa_id FROM remesa_detalle '
                .'WHERE remesa_detalle.remesa_detalle_id = resoluciones_recepcion.remesa_detalle_id)'
            ),
        ]);

        if (DB::table('resoluciones_recepcion')->whereNull('remesa_id')->exists()) {
            throw new RuntimeException('No se puede revertir la normalización: hay resoluciones sin remesa reconstruible desde su detalle.');
        }

        if ($this->columnIsNullable('resoluciones_recepcion', 'remesa_id')) {
            Schema::table('resoluciones_recepcion', function (Blueprint $table): void {
                $table->bigInteger('remesa_id')->nullable(false)->change();
            });
        }

        $this->ensureIndex(
            'remesa_detalle',
            ['remesa_detalle_id', 'remesa_id'],
            self::PARENT_UNIQUE_INDEX,
            true
        );
        $this->ensureIndex(
            'resoluciones_recepcion',
            ['remesa_id', 'remesa_detalle_id'],
            self::OLD_RESOLUTION_SHIPMENT_INDEX
        );
        $this->ensureIndex(
            'resoluciones_recepcion',
            ['remesa_detalle_id', 'remesa_id'],
            self::OLD_DETAIL_PARENT_INDEX
        );

        $this->ensureForeignKey(
            'resoluciones_recepcion',
            ['remesa_id'],
            'remesas',
            ['remesa_id'],
            self::OLD_RESOLUTION_SHIPMENT_FK
        );
        $this->ensureForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id', 'remesa_id'],
            'remesa_detalle',
            ['remesa_detalle_id', 'remesa_id'],
            self::OLD_DETAIL_PARENT_FK
        );

        $this->dropForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id'],
            self::RESOLUTION_DETAIL_FK
        );
        $this->dropIndexIfExists('resoluciones_recepcion', self::RESOLUTION_DETAIL_INDEX);
        $this->ensureImmutabilityTrigger();
    }

    private function assertSchemaReady(): void
    {
        foreach ([
            'resoluciones_recepcion' => [
                'resolucion_recepcion_id',
                'remesa_id',
                'remesa_detalle_id',
                'decision',
                'cantidad',
                'motivo',
                'usuario_rut',
                'fecha_hora',
                'movimiento_id',
            ],
            'remesa_detalle' => ['remesa_detalle_id', 'remesa_id'],
            'remesas' => ['remesa_id'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede normalizar la recepción: falta la tabla {$table}.");
            }

            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede normalizar la recepción: falta {$table}.{$column}.");
                }
            }
        }

        if ($this->columnIsNullable('resoluciones_recepcion', 'remesa_id')
            || $this->columnIsNullable('resoluciones_recepcion', 'remesa_detalle_id')) {
            throw new RuntimeException('No se puede normalizar la recepción: las claves de la resolución deben ser obligatorias.');
        }

        $compositeForeignKey = $this->foreignKey('resoluciones_recepcion', ['remesa_detalle_id', 'remesa_id']);
        if ($compositeForeignKey === null
            || ($compositeForeignKey['foreign_table'] ?? null) !== 'remesa_detalle'
            || ($compositeForeignKey['foreign_columns'] ?? []) !== ['remesa_detalle_id', 'remesa_id']) {
            throw new RuntimeException('No se puede normalizar la recepción: falta la FK compuesta esperada hacia remesa_detalle.');
        }

        $shipmentForeignKey = $this->foreignKey('resoluciones_recepcion', ['remesa_id']);
        if ($shipmentForeignKey === null
            || ($shipmentForeignKey['foreign_table'] ?? null) !== 'remesas'
            || ($shipmentForeignKey['foreign_columns'] ?? []) !== ['remesa_id']) {
            throw new RuntimeException('No se puede normalizar la recepción: falta la FK esperada hacia remesas.');
        }

        if (! $this->hasIndex('remesa_detalle', ['remesa_detalle_id', 'remesa_id'], true)) {
            throw new RuntimeException('No se puede normalizar la recepción: falta la clave única padre de remesa_detalle.');
        }
    }

    private function assertNoIncompatibleResolutionPairs(): void
    {
        $counts = DB::table('resoluciones_recepcion as r')
            ->leftJoin('remesa_detalle as d', 'd.remesa_detalle_id', '=', 'r.remesa_detalle_id')
            ->leftJoin('remesas as m', 'm.remesa_id', '=', 'd.remesa_id')
            ->selectRaw('
                COUNT(*) AS resoluciones,
                COUNT(CASE WHEN d.remesa_detalle_id IS NULL THEN 1 END) AS sin_detalle,
                COUNT(CASE WHEN d.remesa_detalle_id IS NOT NULL
                    AND (r.remesa_id IS NULL OR d.remesa_id IS NULL OR r.remesa_id <> d.remesa_id)
                    THEN 1 END) AS pares_incompatibles,
                COUNT(CASE WHEN d.remesa_detalle_id IS NOT NULL AND m.remesa_id IS NULL
                    THEN 1 END) AS sin_cabecera
            ')
            ->first();

        if ((int) $counts->sin_detalle > 0
            || (int) $counts->pares_incompatibles > 0
            || (int) $counts->sin_cabecera > 0) {
            throw new RuntimeException(sprintf(
                'No se puede normalizar la recepción; sin_detalle=%d, pares_incompatibles=%d, sin_cabecera=%d. No se modificaron los registros.',
                $counts->sin_detalle,
                $counts->pares_incompatibles,
                $counts->sin_cabecera
            ));
        }
    }

    private function ensureImmutabilityTrigger(): void
    {
        $existing = $this->immutabilityTriggerSql();
        if ($existing !== null) {
            if (! str_contains($existing, 'resoluciones_recepcion')
                || ! str_contains($existing, 'remesa_id')
                || ! str_contains($existing, 'remesa_detalle_id')) {
                throw new RuntimeException('Ya existe un trigger incompatible para proteger la remesa de los detalles resueltos.');
            }

            return;
        }

        if (DB::getDriverName() === 'mysql') {
            DB::unprepared(
                'CREATE TRIGGER `'.self::IMMUTABILITY_TRIGGER.'` BEFORE UPDATE ON `remesa_detalle` '
                .'FOR EACH ROW BEGIN '
                .'DECLARE resolution_id BIGINT DEFAULT NULL; '
                .'DECLARE CONTINUE HANDLER FOR NOT FOUND SET resolution_id = NULL; '
                .'IF NOT (NEW.`remesa_id` <=> OLD.`remesa_id`) THEN '
                .'SELECT `resolucion_recepcion_id` INTO resolution_id '
                .'FROM `resoluciones_recepcion` '
                .'WHERE `remesa_detalle_id` = OLD.`remesa_detalle_id` '
                .'LIMIT 1 FOR UPDATE; '
                .'IF resolution_id IS NOT NULL THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'No se puede reasignar un detalle con resoluciones registradas.\'; '
                .'END IF; END IF; END'
            );

            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            DB::unprepared(
                'CREATE TRIGGER "'.self::IMMUTABILITY_TRIGGER.'" BEFORE UPDATE OF "remesa_id" ON "remesa_detalle" '
                .'WHEN NEW."remesa_id" <> OLD."remesa_id" '
                .'AND EXISTS (SELECT 1 FROM "resoluciones_recepcion" '
                .'WHERE "remesa_detalle_id" = OLD."remesa_detalle_id") '
                .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar un detalle con resoluciones registradas.\'); END'
            );

            return;
        }

        throw new RuntimeException('La protección de reasignación solo está implementada para MySQL y SQLite.');
    }

    private function dropImmutabilityTrigger(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared('DROP TRIGGER IF EXISTS `'.self::IMMUTABILITY_TRIGGER.'`');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS "'.self::IMMUTABILITY_TRIGGER.'"');
        }
    }

    private function immutabilityTriggerSql(): ?string
    {
        if (DB::getDriverName() === 'mysql') {
            $trigger = DB::table('information_schema.TRIGGERS')
                ->where('TRIGGER_SCHEMA', DB::getDatabaseName())
                ->where('TRIGGER_NAME', self::IMMUTABILITY_TRIGGER)
                ->value('ACTION_STATEMENT');

            return is_string($trigger) ? $trigger : null;
        }

        if (DB::getDriverName() === 'sqlite') {
            $trigger = DB::table('sqlite_master')
                ->where('type', 'trigger')
                ->where('name', self::IMMUTABILITY_TRIGGER)
                ->value('sql');

            return is_string($trigger) ? $trigger : null;
        }

        return null;
    }

    private function ensureIndex(string $table, array $columns, string $name, bool $unique = false): void
    {
        if ($this->hasIndex($table, $columns, $unique)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $name, $unique): void {
            if ($unique) {
                $blueprint->unique($columns, $name);
            } else {
                $blueprint->index($columns, $name);
            }
        });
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
        string $referencedTable,
        array $referencedColumns,
        string $name
    ): void {
        $existing = $this->foreignKey($table, $columns);
        if ($existing !== null) {
            if (($existing['foreign_table'] ?? null) !== $referencedTable
                || ($existing['foreign_columns'] ?? []) !== $referencedColumns) {
                throw new RuntimeException("No se puede restaurar la FK {$name}: existe una relación incompatible.");
            }

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
            ->foreign($columns, $name)
            ->references($referencedColumns)
            ->on($referencedTable));
    }

    private function dropForeignKey(string $table, array $columns, string $name): void
    {
        $foreignKey = $this->foreignKey($table, $columns);
        if ($foreignKey === null) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($columns));

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($foreignKey['name'] ?? $name));
    }

    private function foreignKey(string $table, array $columns): ?array
    {
        return collect(Schema::getForeignKeys($table))->first(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
        );
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        if (Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
        }
    }

    private function columnIsNullable(string $table, string $column): bool
    {
        $metadata = collect(Schema::getColumns($table))->first(
            static fn (array $definition): bool => ($definition['name'] ?? null) === $column
        );

        return (bool) ($metadata['nullable'] ?? true);
    }
};
