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
        if (Schema::hasTable('solicitudes_reposicion')
            && ! Schema::hasColumn('solicitudes_reposicion', 'origen_solicitud')) {
            Schema::table('solicitudes_reposicion', function (Blueprint $table): void {
                $table->string('origen_solicitud', 16)->default('MANUAL')->after('estado');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('solicitudes_reposicion')
            && Schema::hasColumn('solicitudes_reposicion', 'origen_solicitud')) {
            if (DB::table('solicitudes_reposicion')->where('origen_solicitud', '!=', 'MANUAL')->exists()) {
                throw new LogicException('No se puede eliminar el origen de solicitudes que ya registran una fuente no manual.');
            }

            Schema::table('solicitudes_reposicion', fn (Blueprint $table) => $table->dropColumn('origen_solicitud'));
        }
    }
};
