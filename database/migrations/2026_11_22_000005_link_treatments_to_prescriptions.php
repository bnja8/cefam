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
        if (Schema::hasColumn('tratamientos', 'receta_id')) {
            return;
        }

        Schema::table('tratamientos', function (Blueprint $table) {
            $table->bigInteger('receta_id')->nullable()->unique('tratamientos_receta_id_unique');
            $table->foreign('receta_id', 'fk_tratamientos_receta_id')
                ->references('receta_id')
                ->on('recetas')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('tratamientos', 'receta_id')) {
            return;
        }

        Schema::table('tratamientos', function (Blueprint $table) {
            if (DB::getDriverName() === 'sqlite') {
                $table->dropForeign(['receta_id']);
            } else {
                $table->dropForeign('fk_tratamientos_receta_id');
            }
            $table->dropUnique('tratamientos_receta_id_unique');
            $table->dropColumn('receta_id');
        });
    }
};
