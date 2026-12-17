<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('receta_validaciones')) {
            return;
        }

        Schema::create('receta_validaciones', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->bigIncrements('validacion_id');
            $table->bigInteger('receta_id');
            $table->string('usuario_rut', 12);
            $table->string('estado', 16);
            $table->text('observacion')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['receta_id', 'validacion_id'], 'receta_validaciones_receta_idx');
            $table->foreign('receta_id', 'receta_validaciones_receta_fk')
                ->references('receta_id')->on('recetas');
            $table->foreign('usuario_rut', 'receta_validaciones_usuario_fk')
                ->references('rut')->on('usuarios');
        });
    }

    public function down(): void
    {
    }
};
