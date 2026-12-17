<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('consultas_medicas')) {
            return;
        }

        Schema::create('consultas_medicas', function (Blueprint $table): void {
            $table->engine = 'InnoDB';
            $table->bigIncrements('consulta_id');
            $table->char('public_id', 36)->unique('consultas_medicas_public_id_unique');
            $table->bigInteger('ingreso_id');
            $table->bigInteger('sede_id');
            $table->string('profesional_rut', 12)->nullable();
            $table->string('usuario_rut', 12);
            $table->string('estado', 16)->default('BORRADOR');
            $table->text('anamnesis')->nullable();
            $table->text('examen_fisico')->nullable();
            $table->text('diagnostico')->nullable();
            $table->text('plan')->nullable();
            $table->string('resultado', 20)->nullable();
            $table->date('fecha_seguimiento')->nullable();
            $table->bigInteger('sede_derivacion_id')->nullable();
            $table->string('establecimiento_derivacion', 160)->nullable();
            $table->timestamp('fecha_hora_inicio')->useCurrent();
            $table->timestamp('finalizada_at')->nullable();
            $table->timestamps();
            $table->index(['ingreso_id', 'consulta_id'], 'consultas_medicas_ingreso_idx');
            $table->index(['sede_id', 'estado', 'fecha_hora_inicio'], 'consultas_medicas_sede_state_idx');
            $table->foreign('ingreso_id', 'consultas_medicas_ingreso_fk')
                ->references('ingreso_id')->on('ingresos_pacientes');
            $table->foreign('sede_id', 'consultas_medicas_sede_fk')
                ->references('sede_id')->on('sedes');
            $table->foreign('profesional_rut', 'consultas_medicas_profesional_fk')
                ->references('rut')->on('personal_salud');
            $table->foreign('usuario_rut', 'consultas_medicas_usuario_fk')
                ->references('rut')->on('usuarios');
            $table->foreign('sede_derivacion_id', 'consultas_medicas_derivacion_fk')
                ->references('sede_id')->on('sedes');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consultas_medicas');
    }
};
