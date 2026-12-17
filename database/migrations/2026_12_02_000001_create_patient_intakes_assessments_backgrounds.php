<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pacientes', function (Blueprint $table): void {
            foreach ([
                'direccion' => 180,
                'comuna' => 100,
                'sexo_registral' => 30,
                'prevision' => 40,
                'contacto_emergencia_nombre' => 120,
                'contacto_emergencia_telefono' => 30,
            ] as $column => $length) {
                if (! Schema::hasColumn('pacientes', $column)) {
                    $table->string($column, $length)->nullable();
                }
            }
        });

        if (! Schema::hasTable('ingresos_pacientes')) {
            Schema::create('ingresos_pacientes', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('ingreso_id')->autoIncrement();
                $table->char('public_id', 36)->unique('ingresos_pacientes_public_id_unique');
                $table->string('numero_ingreso', 32)->nullable()->unique('ingresos_pacientes_numero_unique');
                $table->bigInteger('sede_id');
                $table->string('paciente_rut', 12);
                $table->string('tipo_atencion', 40);
                $table->text('motivo_consulta');
                $table->text('sintomas_principales')->nullable();
                $table->string('inicio_sintomas', 120)->nullable();
                $table->boolean('acompanante')->default(false);
                $table->string('responsable_nombre', 120)->nullable();
                $table->string('responsable_parentesco', 80)->nullable();
                $table->string('estado', 24)->default('REGISTRADO');
                $table->string('registrado_por_rut', 12);
                $table->timestamp('fecha_hora_ingreso')->useCurrent();
                $table->timestamps();
                $table->index(['paciente_rut', 'fecha_hora_ingreso'], 'ingresos_paciente_fecha_idx');
                $table->foreign('sede_id', 'ingresos_pacientes_sede_fk')->references('sede_id')->on('sedes');
                $table->foreign('paciente_rut', 'ingresos_pacientes_paciente_fk')->references('rut')->on('pacientes');
                $table->foreign('registrado_por_rut', 'ingresos_pacientes_usuario_fk')->references('rut')->on('usuarios');
            });
        }

        if (! Schema::hasTable('evaluaciones_iniciales')) {
            Schema::create('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('evaluacion_id')->autoIncrement();
                $table->bigInteger('ingreso_id')->unique('evaluaciones_ingreso_unique');
                $table->string('estado_conciencia', 30)->nullable();
                $table->string('estado_movilidad', 40)->nullable();
                $table->string('estado_respiratorio', 50)->nullable();
                $table->string('estado_general', 50)->nullable();
                $table->boolean('dolor')->nullable();
                $table->unsignedTinyInteger('intensidad_dolor')->nullable();
                $table->boolean('sangrado')->nullable();
                $table->text('observaciones')->nullable();
                $table->unsignedSmallInteger('presion_sistolica')->nullable();
                $table->unsignedSmallInteger('presion_diastolica')->nullable();
                $table->unsignedSmallInteger('frecuencia_cardiaca')->nullable();
                $table->unsignedSmallInteger('frecuencia_respiratoria')->nullable();
                $table->decimal('temperatura_celsius', 4, 1)->nullable();
                $table->decimal('saturacion_oxigeno', 4, 1)->nullable();
                $table->decimal('glicemia_capilar', 6, 1)->nullable();
                $table->text('resultado_evaluacion')->nullable();
                $table->string('prioridad_atencion', 24)->nullable();
                $table->string('destino', 120)->nullable();
                $table->text('observaciones_clinicas')->nullable();
                $table->boolean('derivacion_externa')->default(false);
                $table->string('establecimiento_derivacion', 160)->nullable();
                $table->string('profesional_evaluador_rut', 12)->nullable();
                $table->string('registrado_por_rut', 12);
                $table->timestamp('fecha_hora_evaluacion')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->foreign('ingreso_id', 'evaluaciones_ingreso_fk')->references('ingreso_id')->on('ingresos_pacientes');
                $table->foreign('profesional_evaluador_rut', 'evaluaciones_profesional_fk')->references('rut')->on('personal_salud');
                $table->foreign('registrado_por_rut', 'evaluaciones_usuario_fk')->references('rut')->on('usuarios');
            });
        }

        if (! Schema::hasTable('antecedentes_pacientes')) {
            Schema::create('antecedentes_pacientes', function (Blueprint $table): void {
                $table->engine = 'InnoDB';
                $table->bigInteger('antecedente_id')->autoIncrement();
                $table->string('paciente_rut', 12);
                $table->bigInteger('ingreso_id');
                $table->bigInteger('sede_id');
                $table->text('enfermedades_cronicas')->nullable();
                $table->text('alergias')->nullable();
                $table->text('medicamentos_habituales')->nullable();
                $table->text('antecedentes_quirurgicos')->nullable();
                $table->text('discapacidad_dependencia')->nullable();
                $table->text('medicamentos_ges')->nullable();
                $table->json('programas_salud_snapshot')->nullable();
                $table->string('registrado_por_rut', 12);
                $table->timestamp('created_at')->useCurrent();
                $table->index(['paciente_rut', 'antecedente_id'], 'antecedentes_paciente_version_idx');
                $table->foreign('paciente_rut', 'antecedentes_pacientes_paciente_fk')->references('rut')->on('pacientes');
                $table->foreign('ingreso_id', 'antecedentes_pacientes_ingreso_fk')->references('ingreso_id')->on('ingresos_pacientes');
                $table->foreign('sede_id', 'antecedentes_pacientes_sede_fk')->references('sede_id')->on('sedes');
                $table->foreign('registrado_por_rut', 'antecedentes_pacientes_usuario_fk')->references('rut')->on('usuarios');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('antecedentes_pacientes');
        Schema::dropIfExists('evaluaciones_iniciales');
        Schema::dropIfExists('ingresos_pacientes');

        $patientColumns = [
            'direccion', 'comuna', 'sexo_registral', 'prevision',
            'contacto_emergencia_nombre', 'contacto_emergencia_telefono',
        ];
        foreach ($patientColumns as $column) {
            if (Schema::hasColumn('pacientes', $column)) {
                Schema::table('pacientes', fn (Blueprint $table) => $table->dropColumn($column));
            }
        }
    }
};
