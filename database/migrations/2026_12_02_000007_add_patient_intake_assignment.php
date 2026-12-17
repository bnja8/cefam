<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ingresos_pacientes')) {
            return;
        }

        Schema::table('ingresos_pacientes', function (Blueprint $table): void {
            if (! Schema::hasColumn('ingresos_pacientes', 'atendido_por_rut')) {
                $table->string('atendido_por_rut', 12)->nullable()->after('registrado_por_rut');
                $table->foreign('atendido_por_rut', 'ingresos_pacientes_atendedor_fk')
                    ->references('rut')->on('usuarios')->nullOnDelete();
            }
            if (! Schema::hasColumn('ingresos_pacientes', 'inicio_atencion_en')) {
                $table->timestamp('inicio_atencion_en')->nullable()->after('fecha_hora_ingreso');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ingresos_pacientes')) {
            return;
        }

        Schema::table('ingresos_pacientes', function (Blueprint $table): void {
            if (Schema::hasForeignKey('ingresos_pacientes', 'ingresos_pacientes_atendedor_fk')) {
                $table->dropForeign('ingresos_pacientes_atendedor_fk');
            }
            foreach (['atendido_por_rut', 'inicio_atencion_en'] as $column) {
                if (Schema::hasColumn('ingresos_pacientes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
