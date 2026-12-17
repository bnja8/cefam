<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('roles') && ! Schema::hasColumn('roles', 'activo')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->boolean('activo')->default(true);
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'activo')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->dropColumn('activo');
            });
        }
    }
};
