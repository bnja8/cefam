<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('evaluaciones_iniciales')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                if (! Schema::hasColumn('evaluaciones_iniciales', 'estado_evaluacion')) {
                    $table->string('estado_evaluacion', 20)->nullable()->after('prioridad_atencion');
                }
                if (! Schema::hasColumn('evaluaciones_iniciales', 'accion_evaluacion')) {
                    $table->string('accion_evaluacion', 20)->nullable()->after('estado_evaluacion');
                }
                if (! Schema::hasColumn('evaluaciones_iniciales', 'destino_atencion')) {
                    $table->string('destino_atencion', 24)->nullable()->after('destino');
                }
                if (! Schema::hasColumn('evaluaciones_iniciales', 'fundamento_evaluacion')) {
                    $table->text('fundamento_evaluacion')->nullable()->after('observaciones_clinicas');
                }
                if (! Schema::hasColumn('evaluaciones_iniciales', 'prioridad_anterior')) {
                    $table->string('prioridad_anterior', 24)->nullable()->after('fundamento_evaluacion');
                }
                if (! Schema::hasColumn('evaluaciones_iniciales', 'motivo_reevaluacion')) {
                    $table->text('motivo_reevaluacion')->nullable()->after('prioridad_anterior');
                }
                if (! Schema::hasColumn('evaluaciones_iniciales', 'idempotency_key')) {
                    $table->uuid('idempotency_key')->nullable()->after('motivo_reevaluacion');
                }
            });

            if (! Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_idempotency_unique')) {
                Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                    $table->unique('idempotency_key', 'evaluaciones_idempotency_unique');
                });
            }
        }

        if (Schema::hasTable('ingresos_pacientes')) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                if (! Schema::hasColumn('ingresos_pacientes', 'atencion_preferente_estado')) {
                    $table->string('atencion_preferente_estado', 20)->nullable()->after('acompanante');
                }
                if (! Schema::hasColumn('ingresos_pacientes', 'atencion_preferente_tipo')) {
                    $table->string('atencion_preferente_tipo', 80)->nullable()->after('atencion_preferente_estado');
                }
                if (! Schema::hasColumn('ingresos_pacientes', 'atencion_preferente_fundamento')) {
                    $table->text('atencion_preferente_fundamento')->nullable()->after('atencion_preferente_tipo');
                }
                if (! Schema::hasColumn('ingresos_pacientes', 'atencion_preferente_verificada_at')) {
                    $table->timestamp('atencion_preferente_verificada_at')->nullable()->after('atencion_preferente_fundamento');
                }
                if (! Schema::hasColumn('ingresos_pacientes', 'atencion_preferente_verificada_por_rut')) {
                    $table->string('atencion_preferente_verificada_por_rut', 12)->nullable()->after('atencion_preferente_verificada_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('evaluaciones_iniciales')) {
            if (Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_idempotency_unique')) {
                Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                    $table->dropUnique('evaluaciones_idempotency_unique');
                });
            }
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                foreach ([
                    'estado_evaluacion', 'accion_evaluacion', 'destino_atencion',
                    'fundamento_evaluacion', 'prioridad_anterior', 'motivo_reevaluacion',
                    'idempotency_key',
                ] as $column) {
                    if (Schema::hasColumn('evaluaciones_iniciales', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('ingresos_pacientes')) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                foreach ([
                    'atencion_preferente_estado', 'atencion_preferente_tipo',
                    'atencion_preferente_fundamento', 'atencion_preferente_verificada_at',
                    'atencion_preferente_verificada_por_rut',
                ] as $column) {
                    if (Schema::hasColumn('ingresos_pacientes', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
