<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $permission = PermissionCatalog::definitions()->firstWhere('slug', 'sites.audit.enter');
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

        $gerenciaRoleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        if ($gerenciaRoleId !== null) {
            $scopePermissionId = DB::table('permissions')->where('slug', 'sites.scope_change')->value('permission_id');
            if ($scopePermissionId !== null) {
                DB::table('permission_role')
                    ->where('rol_id', $gerenciaRoleId)
                    ->where('permission_id', $scopePermissionId)
                    ->delete();
            }

            foreach (['sites.manage', 'sites.audit.enter'] as $slug) {
                $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
                if ($permissionId !== null) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $gerenciaRoleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('roles')) {
            return;
        }

        $permissionId = DB::table('permissions')->where('slug', 'sites.audit.enter')->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        if (DB::getSchemaBuilder()->hasTable('permission_role')) {
            $gerenciaRoleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
            $siteManagementPermissionId = DB::table('permissions')->where('slug', 'sites.manage')->value('permission_id');
            $permissionIds = array_filter([$permissionId, $siteManagementPermissionId]);
            DB::table('permission_role')
                ->where('rol_id', $gerenciaRoleId)
                ->whereIn('permission_id', $permissionIds)
                ->delete();
            $scopePermissionId = DB::table('permissions')->where('slug', 'sites.scope_change')->value('permission_id');
            if ($gerenciaRoleId !== null && $scopePermissionId !== null) {
                DB::table('permission_role')->insertOrIgnore([
                    'rol_id' => $gerenciaRoleId,
                    'permission_id' => $scopePermissionId,
                ]);
            }
        }

        if (! DB::getSchemaBuilder()->hasTable('permission_role')
            || ! DB::table('permission_role')->where('permission_id', $permissionId)->exists()) {
            DB::table('permissions')->where('permission_id', $permissionId)->delete();
        }
    }
};
