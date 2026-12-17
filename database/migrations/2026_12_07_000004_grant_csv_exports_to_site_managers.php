<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $permission = PermissionCatalog::definitions()->firstWhere('slug', 'reports.export');
        if ($permission === null
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        DB::table('permissions')->updateOrInsert(
            ['slug' => $permission['slug']],
            collect($permission)->only(['name', 'module', 'module_name', 'action', 'locked'])->all()
        );
        $permissionId = DB::table('permissions')->where('slug', 'reports.export')->value('permission_id');
        $roleIds = DB::table('roles')
            ->where('slug', 'gerencia')
            ->orWhere('slug', 'admin_sede')
            ->orWhere('slug', 'like', 'admin-sede-%')
            ->pluck('rol_id');

        foreach ($roleIds as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('slug', 'reports.export')->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        $roleIds = DB::table('roles')
            ->where('slug', 'gerencia')
            ->orWhere('slug', 'admin_sede')
            ->orWhere('slug', 'like', 'admin-sede-%')
            ->pluck('rol_id');
        DB::table('permission_role')->whereIn('rol_id', $roleIds)
            ->where('permission_id', $permissionId)->delete();
    }
};
