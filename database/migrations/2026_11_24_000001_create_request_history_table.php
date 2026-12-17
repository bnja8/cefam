<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('historial_solicitudes')) {
            Schema::create('historial_solicitudes', function (Blueprint $table): void {
                $table->bigIncrements('historial_solicitud_id');
                $table->string('tipo_solicitud', 30);
                $table->unsignedBigInteger('solicitud_id');
                $table->string('estado_anterior', 30)->nullable();
                $table->string('estado_nuevo', 30);
                $table->string('usuario_rut', 12);
                $table->text('motivo')->nullable();
                $table->timestamp('fecha_hora')->useCurrent();
                $table->index(['tipo_solicitud', 'solicitud_id', 'fecha_hora'], 'historial_solicitudes_tipo_solicitud_fecha_idx');
                $table->index(['usuario_rut', 'fecha_hora'], 'historial_solicitudes_usuario_fecha_idx');
                $table->foreign('usuario_rut', 'historial_solicitudes_usuario_fk')
                    ->references('rut')->on('usuarios');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('historial_solicitudes');
    }
};
