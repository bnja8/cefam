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
        if (! Schema::hasTable('consultas_medicas') || ! Schema::hasColumn('consultas_medicas', 'profesional_rut')) {
            return;
        }

        if (Schema::hasForeignKey('consultas_medicas', 'consultas_medicas_profesional_fk')) {
            Schema::table('consultas_medicas', fn (Blueprint $table) => $table->dropForeign('consultas_medicas_profesional_fk'));
        }
        Schema::table('consultas_medicas', fn (Blueprint $table) => $table
            ->string('profesional_rut', 12)->nullable()->change());
        if (! Schema::hasForeignKey('consultas_medicas', 'consultas_medicas_profesional_fk')) {
            Schema::table('consultas_medicas', fn (Blueprint $table) => $table
                ->foreign('profesional_rut', 'consultas_medicas_profesional_fk')
                ->references('rut')->on('personal_salud'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('consultas_medicas') || ! Schema::hasColumn('consultas_medicas', 'profesional_rut')) {
            return;
        }
        if (DB::table('consultas_medicas')->whereNull('profesional_rut')->exists()) {
            throw new RuntimeException('No se puede revertir la migración mientras existan consultas sin profesional médico asociado.');
        }

        if (Schema::hasForeignKey('consultas_medicas', 'consultas_medicas_profesional_fk')) {
            Schema::table('consultas_medicas', fn (Blueprint $table) => $table->dropForeign('consultas_medicas_profesional_fk'));
        }
        Schema::table('consultas_medicas', fn (Blueprint $table) => $table
            ->string('profesional_rut', 12)->change());
        if (! Schema::hasForeignKey('consultas_medicas', 'consultas_medicas_profesional_fk')) {
            Schema::table('consultas_medicas', fn (Blueprint $table) => $table
                ->foreign('profesional_rut', 'consultas_medicas_profesional_fk')
                ->references('rut')->on('personal_salud'));
        }
    }
};
