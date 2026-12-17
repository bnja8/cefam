<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('permissions') && Schema::hasTable('permission_role')) {
            $permissionId = DB::table('permissions')
                ->where('slug', 'recipes.validation.manage')
                ->value('permission_id');
            if ($permissionId !== null) {
                DB::table('permission_role')->where('permission_id', $permissionId)->delete();
                DB::table('permissions')->where('permission_id', $permissionId)->delete();
            }
        }

        if (Schema::hasTable('recetas') && Schema::hasColumn('recetas', 'validacion_estado')) {
            // Una receta previamente observada o rechazada no debe quedar habilitada al desaparecer el flujo de revisión.
            DB::table('recetas')
                ->whereIn('validacion_estado', ['OBSERVADA', 'RECHAZADA'])
                ->where('estado', 'VIGENTE')
                ->update(['estado' => 'ANULADA']);
        }

        if (Schema::hasTable('receta_validaciones')) {
            Schema::drop('receta_validaciones');
        }

        if (Schema::hasTable('recetas')) {
            // SQLite identifica la relación por columna durante alteraciones; MySQL acepta la misma referencia.
            if (Schema::hasForeignKey('recetas', ['creado_por_rut'])) {
                Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign(['creado_por_rut']));
            }

            foreach (['validacion_estado', 'creado_por_rut'] as $column) {
                if (Schema::hasColumn('recetas', $column)) {
                    Schema::table('recetas', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }

    public function down(): void
    {
        throw new \RuntimeException('La revisión farmacéutica y su historial fueron retirados; esta migración no puede revertirse sin restaurar los datos respaldados.');
    }
};
