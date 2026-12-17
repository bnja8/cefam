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
        Schema::table('solicitudes_reposicion', function (Blueprint $table): void {
            foreach ([
                'unidad_solicitante' => fn () => $table->string('unidad_solicitante', 120)->nullable(),
                'prioridad' => fn () => $table->string('prioridad', 20)->nullable(),
                'motivo' => fn () => $table->text('motivo')->nullable(),
                'fecha_requerida' => fn () => $table->date('fecha_requerida')->nullable(),
                'observaciones' => fn () => $table->text('observaciones')->nullable(),
                'usuario_autoriza_rut' => fn () => $table->string('usuario_autoriza_rut', 12)->nullable(),
                'fecha_autorizacion' => fn () => $table->timestamp('fecha_autorizacion')->nullable(),
                'motivo_resolucion' => fn () => $table->text('motivo_resolucion')->nullable(),
            ] as $column => $addColumn) {
                if (! Schema::hasColumn('solicitudes_reposicion', $column)) {
                    $addColumn();
                }
            }
        });

        Schema::table('solicitud_reposicion_detalle', function (Blueprint $table): void {
            foreach ([
                'cantidad_aprobada' => fn () => $table->decimal('cantidad_aprobada', 12, 2)->nullable(),
                'stock_actual' => fn () => $table->decimal('stock_actual', 12, 2)->nullable(),
                'stock_minimo' => fn () => $table->decimal('stock_minimo', 12, 2)->nullable(),
                'cantidad_objetivo' => fn () => $table->decimal('cantidad_objetivo', 12, 2)->nullable(),
                'ubicacion_destino_id' => fn () => $table->bigInteger('ubicacion_destino_id')->nullable(),
                'vida_util_minima_dias' => fn () => $table->unsignedSmallInteger('vida_util_minima_dias')->nullable(),
            ] as $column => $addColumn) {
                if (! Schema::hasColumn('solicitud_reposicion_detalle', $column)) {
                    $addColumn();
                }
            }
        });
        DB::table('solicitud_reposicion_detalle')
            ->whereNull('cantidad_aprobada')
            ->update(['cantidad_aprobada' => DB::raw('cantidad_solicitada')]);

        $this->dropRequestStatusConstraint();
        DB::table('solicitudes_reposicion')->where('estado', 'PENDIENTE')->update(['estado' => 'SOLICITADA']);
        DB::table('solicitudes_reposicion')->where('estado', 'RECIBIDA_PARCIAL')->update(['estado' => 'PARCIALMENTE_ATENDIDA']);
        DB::table('solicitudes_reposicion')->where('estado', 'RECIBIDA')->update(['estado' => 'ATENDIDA']);
        $this->addRequestStatusConstraint();

        Schema::table('remesas', function (Blueprint $table): void {
            foreach ([
                'estado_recepcion' => fn () => $table->string('estado_recepcion', 32)->default('FINALIZADA'),
                'orden_compra' => fn () => $table->string('orden_compra', 100)->nullable(),
                'documento_factura_guia' => fn () => $table->string('documento_factura_guia', 150)->nullable(),
                'observaciones' => fn () => $table->text('observaciones')->nullable(),
                'justificacion_sin_solicitud' => fn () => $table->text('justificacion_sin_solicitud')->nullable(),
                'usuario_autoriza_sin_solicitud_rut' => fn () => $table->string('usuario_autoriza_sin_solicitud_rut', 12)->nullable(),
                'fecha_autorizacion_sin_solicitud' => fn () => $table->timestamp('fecha_autorizacion_sin_solicitud')->nullable(),
                'usuario_verifica_rut' => fn () => $table->string('usuario_verifica_rut', 12)->nullable(),
                'revision_tecnica' => fn () => $table->json('revision_tecnica')->nullable(),
            ] as $column => $addColumn) {
                if (! Schema::hasColumn('remesas', $column)) {
                    $addColumn();
                }
            }
        });

        Schema::table('remesa_detalle', function (Blueprint $table): void {
            foreach ([
                'cantidad_despachada_documento' => fn () => $table->decimal('cantidad_despachada_documento', 12, 2)->nullable(),
                'cantidad_cuarentena' => fn () => $table->decimal('cantidad_cuarentena', 12, 2)->default(0),
                'cantidad_excedente' => fn () => $table->decimal('cantidad_excedente', 12, 2)->default(0),
                'ubicacion_destino_id' => fn () => $table->bigInteger('ubicacion_destino_id')->nullable(),
                'resultado_revision' => fn () => $table->string('resultado_revision', 32)->default('ACEPTADO'),
                'motivo_cuarentena' => fn () => $table->string('motivo_cuarentena', 500)->nullable(),
                'lote_id' => fn () => $table->bigInteger('lote_id')->nullable(),
                'tipo_incidencia' => fn () => $table->string('tipo_incidencia', 40)->nullable(),
                'incidencia_resolucion' => fn () => $table->text('incidencia_resolucion')->nullable(),
            ] as $column => $addColumn) {
                if (! Schema::hasColumn('remesa_detalle', $column)) {
                    $addColumn();
                }
            }
        });

        if (! Schema::hasTable('documentos_remesa')) {
            Schema::create('documentos_remesa', function (Blueprint $table): void {
                $table->bigIncrements('documento_remesa_id');
                $table->bigInteger('remesa_id');
                $table->string('nombre_original', 255);
                $table->string('ruta', 500);
                $table->string('mime', 100);
                $table->unsignedBigInteger('bytes');
                $table->string('usuario_rut', 12);
                $table->timestamp('created_at')->useCurrent();
                $table->index('remesa_id', 'documentos_remesa_remesa_idx');
            });
        }

        if (! Schema::hasTable('resoluciones_recepcion')) {
            Schema::create('resoluciones_recepcion', function (Blueprint $table): void {
                $table->bigIncrements('resolucion_recepcion_id');
                $table->bigInteger('remesa_id');
                $table->bigInteger('remesa_detalle_id');
                $table->string('decision', 32);
                $table->decimal('cantidad', 12, 2);
                $table->string('motivo', 1000);
                $table->string('usuario_rut', 12);
                $table->timestamp('fecha_hora')->useCurrent();
                $table->bigInteger('movimiento_id')->nullable();
                $table->index(['remesa_id', 'remesa_detalle_id'], 'resoluciones_recepcion_detalle_idx');
            });
        }

    }

    public function down(): void
    {
        if (Schema::hasTable('remesa_detalle')) {
            $this->dropColumns('remesa_detalle', [
                'cantidad_despachada_documento',
                'cantidad_cuarentena',
                'cantidad_excedente',
                'ubicacion_destino_id',
                'resultado_revision',
                'motivo_cuarentena',
                'lote_id',
                'tipo_incidencia',
                'incidencia_resolucion',
            ]);
        }
        Schema::dropIfExists('resoluciones_recepcion');
        Schema::dropIfExists('documentos_remesa');
        if (Schema::hasTable('remesas')) {
            $this->dropColumns('remesas', [
                'estado_recepcion',
                'orden_compra',
                'documento_factura_guia',
                'observaciones',
                'justificacion_sin_solicitud',
                'usuario_autoriza_sin_solicitud_rut',
                'fecha_autorizacion_sin_solicitud',
                'usuario_verifica_rut',
                'revision_tecnica',
            ]);
        }
        if (Schema::hasTable('solicitud_reposicion_detalle')) {
            $this->dropColumns('solicitud_reposicion_detalle', [
                'cantidad_aprobada',
                'stock_actual',
                'stock_minimo',
                'cantidad_objetivo',
                'ubicacion_destino_id',
                'vida_util_minima_dias',
            ]);
        }
        if (Schema::hasTable('solicitudes_reposicion')) {
            $this->dropColumns('solicitudes_reposicion', [
                'unidad_solicitante',
                'prioridad',
                'motivo',
                'fecha_requerida',
                'observaciones',
                'usuario_autoriza_rut',
                'fecha_autorizacion',
                'motivo_resolucion',
            ]);
        }
    }

    private function dropColumns(string $table, array $columns): void
    {
        $existing = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));
        if ($existing !== []) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($existing));
        }
    }

    private function dropRequestStatusConstraint(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', 'solicitudes_reposicion')
            ->where('CONSTRAINT_NAME', 'solicitudes_reposicion_chk_1')
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
        if ($exists) {
            DB::statement('ALTER TABLE `solicitudes_reposicion` DROP CHECK `solicitudes_reposicion_chk_1`');
        }
    }

    private function addRequestStatusConstraint(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                "ALTER TABLE `solicitudes_reposicion` ADD CONSTRAINT `solicitudes_reposicion_chk_1` CHECK (`estado` IN ('BORRADOR','SOLICITADA','AUTORIZADA','RECHAZADA','PARCIALMENTE_ATENDIDA','ATENDIDA','CANCELADA'))"
            );
        }
    }
};
