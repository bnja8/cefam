<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('tratamientos', 'tratamiento_origen_id')) {
            return;
        }

        Schema::table('tratamientos', function (Blueprint $table): void {
            $table->bigInteger('tratamiento_origen_id')->nullable()->after('ingreso_id');
            $table->index('tratamiento_origen_id', 'tratamientos_origen_idx');
            $table->foreign('tratamiento_origen_id', 'tratamientos_origen_fk')
                ->references('tratamiento_id')
                ->on('tratamientos')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('tratamientos', 'tratamiento_origen_id')) {
            return;
        }

        Schema::table('tratamientos', function (Blueprint $table): void {
            $table->dropForeign('tratamientos_origen_fk');
            $table->dropIndex('tratamientos_origen_idx');
            $table->dropColumn('tratamiento_origen_id');
        });
    }
};
