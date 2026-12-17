<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('evaluaciones_iniciales')) {
            return;
        }

        if (! Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_idx')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->index('ingreso_id', 'evaluaciones_ingreso_idx');
            });
        }
        if (Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_unique')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->dropUnique('evaluaciones_ingreso_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('evaluaciones_iniciales')) {
            return;
        }

        if (! Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_unique')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->unique('ingreso_id', 'evaluaciones_ingreso_unique');
            });
        }
        if (Schema::hasIndex('evaluaciones_iniciales', 'evaluaciones_ingreso_idx')) {
            Schema::table('evaluaciones_iniciales', function (Blueprint $table): void {
                $table->dropIndex('evaluaciones_ingreso_idx');
            });
        }
    }
};
