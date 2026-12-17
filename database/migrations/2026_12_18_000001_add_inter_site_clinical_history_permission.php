<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSION = 'patients.clinical.inter_site.view';

    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        DB::table('permissions')->updateOrInsert(
            ['slug' => self::PERMISSION],
            [
                'name' => 'Consultar historial clínico institucional entre sedes',
                'module' => 'patients',
                'module_name' => 'Pacientes',
                'action' => 'clinical.inter_site.view',
                'locked' => false,
            ]
        );
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('slug', self::PERMISSION)->value('permission_id');
        if ($permissionId !== null) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
            DB::table('permissions')->where('permission_id', $permissionId)->delete();
        }
    }
};
