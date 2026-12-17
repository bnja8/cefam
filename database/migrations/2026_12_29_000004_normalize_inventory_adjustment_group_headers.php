<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SHARED_COLUMNS = [
        'estado',
        'usuario_solicita_rut',
        'solicitante_es_qf',
        'usuario_autoriza_rut',
        'motivo_resolucion',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('solicitudes_ajuste_grupos')
            || ! Schema::hasTable('solicitudes_ajuste_inventario')) {
            throw new RuntimeException('No se puede normalizar el ajuste de inventario: faltan las tablas de cabecera o detalle.');
        }

        $legacyColumns = [...self::SHARED_COLUMNS, 'fecha_solicitud', 'fecha_resolucion'];
        $existingColumns = array_filter(
            $legacyColumns,
            static fn (string $column): bool => Schema::hasColumn('solicitudes_ajuste_inventario', $column)
        );
        if ($existingColumns === []) {
            if (Schema::hasForeignKey('solicitudes_ajuste_inventario', ['grupo_ajuste_id', 'sede_id'])
                && Schema::hasIndex('solicitudes_ajuste_grupos', ['grupo_ajuste_id', 'sede_id'])) {
                return;
            }

            throw new RuntimeException('El ajuste de inventario tiene una normalización parcial; revisa su esquema antes de continuar.');
        }
        if (count($existingColumns) !== count($legacyColumns)) {
            throw new RuntimeException('El ajuste de inventario tiene una normalización parcial; revisa sus columnas antes de continuar.');
        }

        $this->assertColumnsExist();
        $this->assertHeaderDataIsConsistent();

        if (! Schema::hasIndex('solicitudes_ajuste_grupos', ['grupo_ajuste_id', 'sede_id'])) {
            Schema::table('solicitudes_ajuste_grupos', fn (Blueprint $table) => $table
                ->unique(['grupo_ajuste_id', 'sede_id'], 'adjustment_group_site_unique'));
        }

        if (! Schema::hasForeignKey('solicitudes_ajuste_inventario', ['grupo_ajuste_id', 'sede_id'])) {
            Schema::table('solicitudes_ajuste_inventario', fn (Blueprint $table) => $table
                ->foreign(['grupo_ajuste_id', 'sede_id'], 'adjustment_detail_group_site_fk')
                ->references(['grupo_ajuste_id', 'sede_id'])
                ->on('solicitudes_ajuste_grupos'));
        }

        $this->dropForeignKeysForColumns('solicitudes_ajuste_inventario', [
            'usuario_solicita_rut',
            'usuario_autoriza_rut',
        ]);

        foreach ([
            'solicitudes_ajuste_estado_fecha_idx',
            'solicitudes_ajuste_solicitante_fecha_idx',
        ] as $index) {
            if (Schema::hasIndex('solicitudes_ajuste_inventario', $index)) {
                Schema::table('solicitudes_ajuste_inventario', fn (Blueprint $table) => $table->dropIndex($index));
            }
        }

        Schema::table('solicitudes_ajuste_inventario', fn (Blueprint $table) => $table->dropColumn([
            ...self::SHARED_COLUMNS,
            'fecha_solicitud',
            'fecha_resolucion',
        ]));
    }

    public function down(): void
    {
        if (! Schema::hasTable('solicitudes_ajuste_inventario')
            || ! Schema::hasTable('solicitudes_ajuste_grupos')) {
            return;
        }

        if (Schema::hasForeignKey('solicitudes_ajuste_inventario', ['grupo_ajuste_id', 'sede_id'])) {
            Schema::table('solicitudes_ajuste_inventario', fn (Blueprint $table) => $table
                ->dropForeign(['grupo_ajuste_id', 'sede_id']));
        }
        if (Schema::hasIndex('solicitudes_ajuste_grupos', 'adjustment_group_site_unique')) {
            Schema::table('solicitudes_ajuste_grupos', fn (Blueprint $table) => $table
                ->dropUnique('adjustment_group_site_unique'));
        }

        Schema::table('solicitudes_ajuste_inventario', function (Blueprint $table): void {
            $table->string('estado', 20)->default('PENDIENTE');
            $table->string('usuario_solicita_rut', 12)->nullable();
            $table->boolean('solicitante_es_qf')->default(false);
            $table->string('usuario_autoriza_rut', 12)->nullable();
            $table->text('motivo_resolucion')->nullable();
            $table->timestamp('fecha_solicitud')->nullable();
            $table->timestamp('fecha_resolucion')->nullable();
        });

        DB::table('solicitudes_ajuste_inventario')
            ->orderBy('solicitud_ajuste_id')
            ->chunkById(250, function ($details): void {
                foreach ($details as $detail) {
                    $group = DB::table('solicitudes_ajuste_grupos')
                        ->where('grupo_ajuste_id', $detail->grupo_ajuste_id)
                        ->first([...self::SHARED_COLUMNS, 'fecha_solicitud', 'fecha_resolucion']);
                    if (! $group) {
                        throw new RuntimeException("No se puede revertir el ajuste {$detail->solicitud_ajuste_id}: falta su grupo.");
                    }

                    DB::table('solicitudes_ajuste_inventario')
                        ->where('solicitud_ajuste_id', $detail->solicitud_ajuste_id)
                        ->update((array) $group);
                }
            }, 'solicitud_ajuste_id', 'solicitud_ajuste_id');

        Schema::table('solicitudes_ajuste_inventario', function (Blueprint $table): void {
            $table->index(['estado', 'fecha_solicitud'], 'solicitudes_ajuste_estado_fecha_idx');
            $table->index(['usuario_solicita_rut', 'fecha_solicitud'], 'solicitudes_ajuste_solicitante_fecha_idx');
            $table->foreign('usuario_solicita_rut', 'solicitudes_ajuste_solicitante_fk')
                ->references('rut')->on('usuarios');
            $table->foreign('usuario_autoriza_rut', 'solicitudes_ajuste_autorizador_fk')
                ->references('rut')->on('usuarios');
        });
    }

    private function assertColumnsExist(): void
    {
        foreach ([
            'solicitudes_ajuste_grupos' => ['grupo_ajuste_id', 'sede_id', ...self::SHARED_COLUMNS],
            'solicitudes_ajuste_inventario' => ['grupo_ajuste_id', 'sede_id', ...self::SHARED_COLUMNS, 'fecha_solicitud', 'fecha_resolucion'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede normalizar el ajuste de inventario: falta la tabla {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede normalizar el ajuste de inventario: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertHeaderDataIsConsistent(): void
    {
        $query = DB::table('solicitudes_ajuste_inventario as detail')
            ->join('solicitudes_ajuste_grupos as header', 'header.grupo_ajuste_id', '=', 'detail.grupo_ajuste_id');
        $difference = DB::getDriverName() === 'sqlite'
            ? static fn (string $column): string => "detail.{$column} IS NOT header.{$column}"
            : static fn (string $column): string => "NOT (detail.{$column} <=> header.{$column})";

        $query->where(function ($conditions) use ($difference): void {
            foreach ([...self::SHARED_COLUMNS, 'sede_id'] as $column) {
                $conditions->orWhereRaw($difference($column));
            }
        });

        if ($query->exists()) {
            throw new RuntimeException(
                'No se pueden normalizar las solicitudes de ajuste: los datos de las líneas no coinciden con la cabecera del grupo.'
            );
        }
    }

    private function dropForeignKeysForColumns(string $table, array $columns): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (array_intersect($columns, $foreignKey['columns']) === []) {
                continue;
            }

            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->dropForeign($foreignKey['name'] ?? $foreignKey['columns']));
        }
    }
};
