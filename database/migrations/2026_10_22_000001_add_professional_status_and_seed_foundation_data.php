<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.
// Actualiza el esquema de datos: 2026 10 22 000001 add professional status and seed foundation data.


use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Aplica esta migración al esquema de la base de datos.
    public function up(): void
    {
        $staffTable = Schema::hasTable('personal_salud') ? 'personal_salud' : 'profesionales_salud';
        if (Schema::hasTable($staffTable) && ! Schema::hasColumn($staffTable, 'activo')) {
            Schema::table($staffTable, /* Actualiza la estructura de la tabla profesionales_salud. */ function (Blueprint $table) {
                $table->boolean('activo')->default(true);
            });
        }
    }

    // Revierte los cambios de esta migración.
    public function down(): void
    {
        $staffTable = Schema::hasTable('personal_salud') ? 'personal_salud' : 'profesionales_salud';
        if (Schema::hasTable($staffTable) && Schema::hasColumn($staffTable, 'activo')) {
            Schema::table($staffTable, /* Actualiza la estructura de la tabla profesionales_salud. */ function (Blueprint $table) {
                $table->dropColumn('activo');
            });
        }
    }
};
