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
        if (! Schema::hasTable('receta_validaciones') || DB::getDriverName() !== 'mysql') {
            return;
        }

        // Older MySQL databases created this table as MyISAM, which silently ignores the foreign keys in its original migration.
        if ($this->hasOrphanedRows()) {
            throw new \RuntimeException('No se pueden proteger las validaciones: hay registros que apuntan a recetas o usuarios inexistentes.');
        }

        DB::statement('ALTER TABLE `receta_validaciones` ENGINE=InnoDB');

        if (! Schema::hasForeignKey('receta_validaciones', 'receta_validaciones_receta_fk')) {
            Schema::table('receta_validaciones', fn (Blueprint $table) => $table
                ->foreign('receta_id', 'receta_validaciones_receta_fk')
                ->references('receta_id')->on('recetas'));
        }

        if (! Schema::hasForeignKey('receta_validaciones', 'receta_validaciones_usuario_fk')) {
            Schema::table('receta_validaciones', fn (Blueprint $table) => $table
                ->foreign('usuario_rut', 'receta_validaciones_usuario_fk')
                ->references('rut')->on('usuarios'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('receta_validaciones') || DB::getDriverName() !== 'mysql') {
            return;
        }

        foreach ([
            'receta_validaciones_receta_fk',
            'receta_validaciones_usuario_fk',
        ] as $foreignKey) {
            if (Schema::hasForeignKey('receta_validaciones', $foreignKey)) {
                Schema::table('receta_validaciones', fn (Blueprint $table) => $table->dropForeign($foreignKey));
            }
        }
    }

    private function hasOrphanedRows(): bool
    {
        $missingRecipe = DB::table('receta_validaciones as validaciones')
            ->leftJoin('recetas', 'recetas.receta_id', '=', 'validaciones.receta_id')
            ->whereNull('recetas.receta_id')
            ->exists();
        $missingUser = DB::table('receta_validaciones as validaciones')
            ->leftJoin('usuarios', 'usuarios.rut', '=', 'validaciones.usuario_rut')
            ->whereNull('usuarios.rut')
            ->exists();

        return $missingRecipe || $missingUser;
    }
};
