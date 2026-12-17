<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        $permissions = PermissionCatalog::definitions()->whereIn('slug', [
            'users.manage',
            'users.security.manage',
        ]);
        foreach ($permissions as $permission) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $permission['slug']],
                collect($permission)->only(['name', 'module', 'module_name', 'action', 'locked'])->all()
            );
        }

        $roleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        if ($roleId === null) {
            return;
        }

        foreach (['users.manage', 'users.security.manage'] as $slug) {
            $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
            if ($permissionId !== null) {
                DB::table('permission_role')->insertOrIgnore([
                    'rol_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', ['users.manage', 'users.security.manage'])
            ->pluck('permission_id');

        if ($roleId !== null) {
            DB::table('permission_role')
                ->where('rol_id', $roleId)
                ->whereIn('permission_id', $permissionIds)
                ->delete();
        }

        $securityPermissionId = DB::table('permissions')
            ->where('slug', 'users.security.manage')
            ->value('permission_id');
        if ($securityPermissionId !== null
            && ! DB::table('permission_role')->where('permission_id', $securityPermissionId)->exists()) {
            DB::table('permissions')->where('permission_id', $securityPermissionId)->delete();
        }
    }
};
