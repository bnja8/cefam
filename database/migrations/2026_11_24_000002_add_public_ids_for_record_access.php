<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;

return new class extends Migration
{
    private const TABLES = [
        'pacientes' => 'rut',
        'profesionales_salud' => 'rut',
        'personal_salud' => 'rut',
        'usuarios' => 'rut',
        'roles' => 'rol_id',
        'notificaciones' => 'notificacion_id',
        'programas_salud' => 'programa_id',
        'personas_autorizadas' => 'persona_autorizada_id',
        'alertas' => 'alerta_id',
        'ubicaciones' => 'ubicacion_id',
        'categorias_producto' => 'categoria_id',
        'solicitudes_ajuste_grupos' => 'grupo_ajuste_id',
        'solicitudes_ajuste_inventario' => 'solicitud_ajuste_id',
        'fichas_pacientes' => 'ficha_id',
        'recetas' => 'receta_id',
        'entregas' => 'entrega_id',
        'entrega_detalle' => 'entrega_detalle_id',
        'remesas' => 'remesa_id',
        'solicitudes_reposicion' => 'solicitud_id',
        'preparaciones_unidosis' => 'preparacion_id',
        'ordenes_entrega' => 'orden_entrega_id',
        'productos' => 'producto_id',
        'lotes' => 'lote_id',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table => $primaryKey) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (! Schema::hasColumn($table, 'public_id')) {
                Schema::table($table, function (Blueprint $tableDefinition): void {
                    $tableDefinition->uuid('public_id')->nullable();
                });
            }

            DB::table($table)->select($primaryKey)->whereNull('public_id')->orderBy($primaryKey)
                ->chunkById(200, function ($rows) use ($table, $primaryKey): void {
                    foreach ($rows as $row) {
                        DB::table($table)
                            ->where($primaryKey, $row->{$primaryKey})
                            ->update(['public_id' => (string) Str::uuid()]);
                    }
                }, $primaryKey);

            if (! $this->uniqueIndexExists($table)) {
                try {
                    Schema::table($table, function (Blueprint $tableDefinition): void {
                        $tableDefinition->unique('public_id');
                    });
                } catch (QueryException $exception) {
                    if (! str_contains($exception->getMessage(), 'already exists')) {
                        throw $exception;
                    }
                }
            }

        }
    }

    private function uniqueIndexExists(string $table): bool
    {
        if (DB::getDriverName() === 'sqlite') {
            $indexes = DB::select('PRAGMA index_list('.$table.')');
            foreach ($indexes as $index) {
                if ((bool) ($index->unique ?? false)
                    && collect(DB::select('PRAGMA index_info('.$index->name.')'))
                        ->pluck('name')
                        ->all() === ['public_id']) {
                    return true;
                }
            }
            return false;
        }

        foreach (Schema::getIndexes($table) as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === ['public_id']) {
                return true;
            }
        }
        return false;
    }

    public function down(): void
    {
        foreach (array_keys(self::TABLES) as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'public_id')) {
                continue;
            }
            Schema::table($table, function (Blueprint $tableDefinition): void {
                $tableDefinition->dropUnique(['public_id']);
                $tableDefinition->dropColumn('public_id');
            });
        }
    }
};
