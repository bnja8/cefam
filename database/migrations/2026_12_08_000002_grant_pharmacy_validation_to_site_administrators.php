<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const SITE_ADMIN_ROLE = 'admin_sede';

    private const SITE_ADMIN_ROLE_PATTERN = 'admin-sede-%';

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        $permission = PermissionCatalog::definitions()->firstWhere('slug', 'recipes.validation.manage');
        if ($permission === null) {
            return;
        }

        DB::table('permissions')->updateOrInsert(
            ['slug' => $permission['slug']],
            collect($permission)->only(['name', 'module', 'module_name', 'action', 'locked'])->all()
        );
        $permissionId = DB::table('permissions')->where('slug', $permission['slug'])->value('permission_id');
        $siteAdministratorRoleIds = DB::table('roles')
            ->where('slug', self::SITE_ADMIN_ROLE)
            ->orWhere('slug', 'like', self::SITE_ADMIN_ROLE_PATTERN)
            ->pluck('rol_id');

        // Scoped administrator roles use explicit permission pivots, so update existing sites as well as future defaults.
        foreach ($siteAdministratorRoleIds as $roleId) {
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

        $permissionId = DB::table('permissions')->where('slug', 'recipes.validation.manage')->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        $siteAdministratorRoleIds = DB::table('roles')
            ->where('slug', self::SITE_ADMIN_ROLE)
            ->orWhere('slug', 'like', self::SITE_ADMIN_ROLE_PATTERN)
            ->pluck('rol_id');
        DB::table('permission_role')
            ->whereIn('rol_id', $siteAdministratorRoleIds)
            ->where('permission_id', $permissionId)
            ->delete();
    }
};
