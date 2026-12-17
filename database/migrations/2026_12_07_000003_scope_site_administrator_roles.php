<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('sedes')
            || ! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')
            || ! DB::getSchemaBuilder()->hasTable('usuario_rol')
            || ! DB::getSchemaBuilder()->hasColumn('roles', 'sede_id')) {
            return;
        }

        $legacyRoleId = DB::table('roles')->where('slug', 'admin_sede')->value('rol_id');
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', PermissionCatalog::defaultsForRole('admin_sede'))
            ->pluck('permission_id');

        foreach (DB::table('sedes')->orderBy('sede_id')->get(['sede_id']) as $site) {
            $siteId = (int) $site->sede_id;
            $slug = 'admin-sede-'.$siteId;
            $roleId = DB::table('roles')->where('slug', $slug)->value('rol_id');

            if ($roleId === null) {
                $roleId = DB::table('roles')->insertGetId([
                    'public_id' => (string) Str::uuid(),
                    'sede_id' => $siteId,
                    'nombre' => 'Administrador de sede',
                    'descripcion' => 'Administra las cuentas, los permisos y las operaciones autorizadas de esta sede',
                    'slug' => $slug,
                    'permissions_initialized' => true,
                    'activo' => true,
                ]);
            }

            foreach ($permissionIds as $permissionId) {
                DB::table('permission_role')->insertOrIgnore([
                    'rol_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }

            if ($legacyRoleId !== null) {
                $userRuts = DB::table('usuarios')
                    ->where('sede_id', $siteId)
                    ->whereIn('rut', DB::table('usuario_rol')->select('usuario_rut')->where('rol_id', $legacyRoleId))
                    ->pluck('rut');

                foreach ($userRuts as $userRut) {
                    DB::table('usuario_rol')->insertOrIgnore([
                        'usuario_rut' => $userRut,
                        'rol_id' => $roleId,
                    ]);
                    DB::table('usuario_rol')->where('usuario_rut', $userRut)
                        ->where('rol_id', $legacyRoleId)
                        ->delete();
                }
            }
        }
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('sedes')
            || ! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('usuario_rol')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        $legacyRoleId = DB::table('roles')->where('slug', 'admin_sede')->value('rol_id');
        foreach (DB::table('roles')->where('slug', 'like', 'admin-sede-%')->get(['rol_id']) as $role) {
            $userRuts = DB::table('usuario_rol')->where('rol_id', $role->rol_id)->pluck('usuario_rut');
            if ($legacyRoleId !== null) {
                foreach ($userRuts as $userRut) {
                    DB::table('usuario_rol')->insertOrIgnore([
                        'usuario_rut' => $userRut,
                        'rol_id' => $legacyRoleId,
                    ]);
                }
            }

            DB::table('usuario_rol')->where('rol_id', $role->rol_id)->delete();
            DB::table('permission_role')->where('rol_id', $role->rol_id)->delete();
            DB::table('roles')->where('rol_id', $role->rol_id)->delete();
        }
    }
};
