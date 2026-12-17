<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $staffTable = Schema::hasTable('personal_salud') ? 'personal_salud' : 'profesionales_salud';
        if (Schema::hasTable($staffTable) && Schema::hasColumn($staffTable, 'registro_profesional')) {
            Schema::table($staffTable, function (Blueprint $table) {
                $table->dropColumn('registro_profesional');
            });
        }
    }

    public function down(): void
    {
        $staffTable = Schema::hasTable('personal_salud') ? 'personal_salud' : 'profesionales_salud';
        if (Schema::hasTable($staffTable) && ! Schema::hasColumn($staffTable, 'registro_profesional')) {
            Schema::table($staffTable, function (Blueprint $table) {
                $table->string('registro_profesional', 50)->nullable();
            });
        }
    }
};
