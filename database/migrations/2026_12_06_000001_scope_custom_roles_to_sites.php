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
        if (! Schema::hasTable('roles') || Schema::hasColumn('roles', 'sede_id')) {
            return;
        }

        foreach (Schema::getIndexes('roles') as $index) {
            if ($index['unique'] && $index['columns'] === ['nombre']) {
                Schema::table('roles', fn (Blueprint $table) => $table->dropUnique($index['name']));
            }
        }

        Schema::table('roles', function (Blueprint $table): void {
            $table->bigInteger('sede_id')->nullable()->after('rol_id');
            $table->foreign('sede_id', 'roles_sede_fk')
                ->references('sede_id')->on('sedes')->nullOnDelete();
            $table->unique(['sede_id', 'nombre'], 'roles_sede_nombre_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles') || ! Schema::hasColumn('roles', 'sede_id')) {
            return;
        }

        Schema::table('roles', function (Blueprint $table): void {
            $table->dropForeign('roles_sede_fk');
            $table->dropUnique('roles_sede_nombre_unique');
            $table->dropColumn('sede_id');
            $table->unique('nombre', 'roles_nombre_unique');
        });
    }
};
