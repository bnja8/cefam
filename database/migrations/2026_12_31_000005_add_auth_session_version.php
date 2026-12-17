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
        if (! Schema::hasTable('usuarios') || Schema::hasColumn('usuarios', 'auth_session_version')) {
            return;
        }

        Schema::table('usuarios', function (Blueprint $table): void {
            $table->unsignedBigInteger('auth_session_version')->default(0);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('usuarios') || ! Schema::hasColumn('usuarios', 'auth_session_version')) {
            return;
        }

        if (DB::table('usuarios')->where('auth_session_version', '>', 0)->exists()) {
            throw new \RuntimeException(
                'No se puede retirar auth_session_version después de revocar sesiones; restaure el código compatible primero.'
            );
        }

        Schema::table('usuarios', function (Blueprint $table): void {
            $table->dropColumn('auth_session_version');
        });
    }
};
