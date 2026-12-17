<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->updateOrInsert(
            ['slug' => 'patients.consultations.attend'],
            [
                'name' => 'Atender consultas médicas',
                'module' => 'patients',
                'module_name' => 'Pacientes',
                'action' => 'consultations.attend',
                'locked' => false,
            ]
        );

        $roleId = DB::table('roles')->where('nombre', 'Profesional de Salud')->value('rol_id');
        if ($roleId !== null) {
            foreach (['patients.consultations.attend', 'recipes.view', 'recipes.create'] as $slug) {
                $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
                if ($permissionId !== null) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep grants on rollback because they may have been customized after installation.
    }
};
