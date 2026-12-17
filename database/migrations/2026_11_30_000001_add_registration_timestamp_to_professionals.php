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
        if (! Schema::hasTable('personal_salud')) {
            return;
        }

        if (! Schema::hasColumn('personal_salud', 'creado_at')) {
            Schema::table('personal_salud', function (Blueprint $table): void {
                $table->timestamp('creado_at')->nullable();
            });
        }

        DB::table('personal_salud')->whereNull('creado_at')->update(['creado_at' => now()]);

        if (! Schema::hasIndex('personal_salud', 'personal_salud_creado_at_idx')) {
            Schema::table('personal_salud', function (Blueprint $table): void {
                $table->index('creado_at', 'personal_salud_creado_at_idx');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('personal_salud')) {
            return;
        }

        if (Schema::hasIndex('personal_salud', 'personal_salud_creado_at_idx')) {
            Schema::table('personal_salud', function (Blueprint $table): void {
                $table->dropIndex('personal_salud_creado_at_idx');
            });
        }

        if (Schema::hasColumn('personal_salud', 'creado_at')) {
            Schema::table('personal_salud', function (Blueprint $table): void {
                $table->dropColumn('creado_at');
            });
        }
    }
};
