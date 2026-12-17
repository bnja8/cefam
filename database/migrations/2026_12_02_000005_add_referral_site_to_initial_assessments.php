<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evaluaciones_iniciales') || Schema::hasColumn('evaluaciones_iniciales', 'sede_derivacion_id')) {
            return;
        }

        Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
            $table->bigInteger('sede_derivacion_id')->nullable()->after('derivacion_externa');
            $table->foreign('sede_derivacion_id', 'evaluaciones_sede_derivacion_fk')
                ->references('sede_id')->on('sedes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('evaluaciones_iniciales') || ! Schema::hasColumn('evaluaciones_iniciales', 'sede_derivacion_id')) {
            return;
        }

        Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
            if (Schema::hasForeignKey('evaluaciones_iniciales', 'evaluaciones_sede_derivacion_fk')) {
                $table->dropForeign('evaluaciones_sede_derivacion_fk');
            }
            $table->dropColumn('sede_derivacion_id');
        });
    }
};
