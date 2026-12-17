<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ingresos_pacientes')
            && ! Schema::hasIndex('ingresos_pacientes', 'ingresos_sede_estado_atendedor_fecha_idx')) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                $table->index(
                    ['sede_id', 'estado', 'atendido_por_rut', 'fecha_hora_ingreso'],
                    'ingresos_sede_estado_atendedor_fecha_idx'
                );
            });
        }

        if (Schema::hasTable('evaluaciones_iniciales')
            && ! Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_evaluacion_idx')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->index(['ingreso_id', 'evaluacion_id'], 'evaluaciones_ingreso_evaluacion_idx');
            });
        }

        if (Schema::hasTable('evaluaciones_iniciales')
            && Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_idx')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->dropIndex('evaluaciones_ingreso_idx');
            });
        }

        if (Schema::hasTable('consultas_medicas')
            && ! Schema::hasIndex('consultas_medicas', 'consultas_seguimiento_estado_fecha_idx')) {
            Schema::table('consultas_medicas', function (Blueprint $table): void {
                $table->index(
                    ['estado', 'resultado', 'fecha_seguimiento', 'ingreso_id'],
                    'consultas_seguimiento_estado_fecha_idx'
                );
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('consultas_medicas')
            && Schema::hasIndex('consultas_medicas', 'consultas_seguimiento_estado_fecha_idx')) {
            Schema::table('consultas_medicas', function (Blueprint $table): void {
                $table->dropIndex('consultas_seguimiento_estado_fecha_idx');
            });
        }

        if (Schema::hasTable('evaluaciones_iniciales')
            && Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_evaluacion_idx')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->dropIndex('evaluaciones_ingreso_evaluacion_idx');
            });
        }

        if (Schema::hasTable('evaluaciones_iniciales')
            && ! Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_idx')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->index('ingreso_id', 'evaluaciones_ingreso_idx');
            });
        }

        if (Schema::hasTable('ingresos_pacientes')
            && Schema::hasIndex('ingresos_pacientes', 'ingresos_sede_estado_atendedor_fecha_idx')) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                $table->dropIndex('ingresos_sede_estado_atendedor_fecha_idx');
            });
        }
    }
};
