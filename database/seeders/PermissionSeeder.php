<?php
// Propósito: Carga datos semilla de forma coherente con las reglas y dependencias del dominio.

namespace Database\Seeders;

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PermissionSeeder extends Seeder
{
    public function run(): void
    {
        foreach (PermissionCatalog::definitions() as $permission) {
            if (\Illuminate\Support\Facades\Schema::hasTable('modulos_permisos')) {
                DB::table('modulos_permisos')->updateOrInsert(
                    ['codigo' => $permission['module']],
                    ['nombre' => $permission['module_name']]
                );
            }
            $columns = collect($permission)->only(['name', 'module', 'action', 'locked']);
            if (\Illuminate\Support\Facades\Schema::hasColumn('permissions', 'module_name')) {
                $columns = $columns->merge(['module_name' => $permission['module_name']]);
            }
            DB::table('permissions')->updateOrInsert(
                ['slug' => $permission['slug']],
                $columns->all()
            );
        }

        foreach (DB::table('roles')->get(['rol_id', 'nombre', 'permissions_initialized']) as $role) {
            if ($role->permissions_initialized) {
                continue;
            }

            foreach (PermissionCatalog::defaultsForRole($role->nombre) as $slug) {
                $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
                if ($permissionId !== null) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $role->rol_id,
                        'permission_id' => $permissionId,
                    ]);
                }
            }

            DB::table('roles')->where('rol_id', $role->rol_id)->update(['permissions_initialized' => true]);
        }
    }
}
