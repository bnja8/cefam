<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use App\Support\Authorization\PermissionCatalog;

return new class extends Migration
{
    private const GERENCIA_PERMISSIONS = [
        'dashboard.view',
        'sites.view',
        'sites.scope_change',
        'facilities.view',
        'users.view',
        'personal.view',
        'personal.create',
        'personal.edit',
        'inventory.view_consolidated',
        'reports.view',
        'controlled-ledger.view',
        'audit.view_all',
    ];

    private const SITE_ADMIN_PERMISSIONS = [
        'dashboard.view',
        'personal.view',
        'personal.create',
        'personal.edit',
        'supplies.view',
        'supplies.requests.view',
        'supplies.request',
        'supplies.requests.resolve',
        'supplies.receive',
        'supplies.receive.unlinked',
        'supplies.quality.resolve',
        'inventory.view',
        'inventory.catalog.view',
        'inventory.catalog.manage',
        'inventory.products.view',
        'inventory.products.manage',
        'inventory.transfer',
        'inventory.adjust.request',
        'inventory.adjust.resolve',
        'inventory.limits.manage',
        'alerts.view',
        'alerts.manage',
        'alerts.replenish',
        'reports.view',
        'users.view',
        'users.manage',
        'facilities.view',
        'facilities.manage',
    ];

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        foreach (PermissionCatalog::definitions() as $permission) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $permission['slug']],
                collect($permission)->only(['name', 'module', 'module_name', 'action', 'locked'])->all()
            );
        }

        $role = DB::table('roles')->where('slug', 'gerencia')->first();
        $legacyRole = DB::table('roles')->where('slug', 'admin_sistema')->first();

        if ($role === null && $legacyRole !== null) {
            DB::table('roles')->where('rol_id', $legacyRole->rol_id)->update([
                'slug' => 'gerencia',
                'nombre' => 'Gerencia',
                'descripcion' => 'Supervisa la red asistencial y consulta información institucional',
            ]);
            $role = DB::table('roles')->where('rol_id', $legacyRole->rol_id)->first();
        }

        if ($role === null) {
            $roleId = DB::table('roles')->insertGetId([
                'public_id' => (string) \Illuminate\Support\Str::uuid(),
                'nombre' => 'Gerencia',
                'slug' => 'gerencia',
                'descripcion' => 'Supervisa la red asistencial y consulta información institucional',
                'permissions_initialized' => false,
                'activo' => true,
            ]);
            $role = DB::table('roles')->where('rol_id', $roleId)->first();
        }

        foreach ([
            ['sites.scope_change', 'Cambiar ámbito de consulta institucional', 'sites', 'Sedes', 'scope_change'],
            ['inventory.view_consolidated', 'Consultar inventario consolidado', 'institutional_inventory', 'Inventario institucional', 'view'],
            ['audit.view_all', 'Consultar auditoría institucional', 'audit', 'Auditoría', 'view'],
        ] as [$slug, $name, $module, $moduleName, $action]) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'module' => $module, 'module_name' => $moduleName, 'action' => $action, 'locked' => true]
            );
        }

        DB::table('permission_role')->where('rol_id', $role->rol_id)->delete();
        foreach (self::GERENCIA_PERMISSIONS as $slug) {
            $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
            if ($permissionId !== null) {
                DB::table('permission_role')->insertOrIgnore([
                    'rol_id' => $role->rol_id,
                    'permission_id' => $permissionId,
                ]);
            }
        }
        DB::table('roles')->where('rol_id', $role->rol_id)->update([
            'permissions_initialized' => true,
            'descripcion' => 'Supervisa la red asistencial y consulta información institucional',
        ]);

        $siteAdminRole = DB::table('roles')->where('slug', 'admin_sede')->first();
        if ($siteAdminRole !== null && DB::getSchemaBuilder()->hasTable('permission_role')) {
            DB::table('permission_role')->where('rol_id', $siteAdminRole->rol_id)->delete();
            foreach (self::SITE_ADMIN_PERMISSIONS as $slug) {
                $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
                if ($permissionId !== null) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $siteAdminRole->rol_id,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
            DB::table('roles')->where('rol_id', $siteAdminRole->rol_id)->update([
                'permissions_initialized' => true,
                'descripcion' => 'Administra cuentas, infraestructura y operaciones autorizadas de su sede',
            ]);
        }
    }

    public function down(): void
    {
        $role = DB::table('roles')->where('slug', 'gerencia')->first();
        if ($role === null) {
            return;
        }

        DB::table('roles')->where('rol_id', $role->rol_id)->update([
            'slug' => 'admin_sistema',
            'nombre' => 'admin_sistema',
            'descripcion' => 'Administra todas las sedes y permisos del sistema',
            'permissions_initialized' => false,
        ]);
        $newPermissionIds = DB::table('permissions')->whereIn('slug', [
            'sites.scope_change',
            'inventory.view_consolidated',
            'audit.view_all',
        ])->pluck('permission_id');
        DB::table('permission_role')->whereIn('permission_id', $newPermissionIds)->delete();
        DB::table('permissions')->whereIn('permission_id', $newPermissionIds)->delete();
    }
};
