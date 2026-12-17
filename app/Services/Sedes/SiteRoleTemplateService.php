<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Sedes;

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SiteRoleTemplateService
{
    public function provisionForSite(int $sedeId): int
    {
        $administratorRoleId = 0;

        foreach ($this->templates() as $template) {
            $slug = $this->roleSlug($template, $sedeId);
            $role = DB::table('roles')
                ->where('sede_id', $sedeId)
                ->where('slug', $slug)
                ->first(['rol_id']);

            if ($role === null && $template['key'] === 'admin_sede') {
                $role = DB::table('roles')
                    ->where('sede_id', $sedeId)
                    ->whereIn('slug', ['admin_sede', 'administrador'])
                    ->first(['rol_id']);

                if ($role !== null) {
                    DB::table('roles')
                        ->where('rol_id', $role->rol_id)
                        ->update([
                            'nombre' => $template['name'],
                            'descripcion' => $template['description'],
                            'slug' => $slug,
                        ]);
                }
            }

            if ($role === null) {
                $roleId = (int) DB::table('roles')->insertGetId([
                    'public_id' => (string) Str::uuid(),
                    'sede_id' => $sedeId,
                    'nombre' => $template['name'],
                    'descripcion' => $template['description'],
                    'slug' => $slug,
                    'permissions_initialized' => true,
                    'activo' => true,
                ]);
                $permissionIds = DB::table('permissions')
                    ->whereIn('slug', PermissionCatalog::defaultsForRole($template['permission_key']))
                    ->pluck('permission_id');

                foreach ($permissionIds as $permissionId) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            } else {
                $roleId = (int) $role->rol_id;
            }

            if ($template['key'] === 'admin_sede') {
                $administratorRoleId = $roleId;
            }
        }

        if ($administratorRoleId === 0) {
            throw new \LogicException('The site administrator role template is missing.');
        }

        return $administratorRoleId;
    }

    public function migrateLegacyDefaultRoles(int $sedeId): void
    {
        $this->provisionForSite($sedeId);
        $tensRoleId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('slug', $this->roleSlug(['key' => 'tens', 'name' => 'TENS'], $sedeId))
            ->value('rol_id');
        if ($tensRoleId === null) {
            throw new \LogicException('The TENS site role template is missing.');
        }
        $legacyRoles = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->whereIn('slug', [
                'enfermeria-sede-'.$sedeId,
                'personal-administrativo-sede-'.$sedeId,
            ])
            ->get(['rol_id']);
        $legacyRoleIds = $legacyRoles->pluck('rol_id')->all();

        foreach ($legacyRoles as $role) {
            $userRuts = DB::table('usuario_rol')
                ->where('rol_id', $role->rol_id)
                ->pluck('usuario_rut');

            foreach ($userRuts as $userRut) {
                $hasAllowedSiteRole = DB::table('usuario_rol')
                    ->join('roles', 'roles.rol_id', '=', 'usuario_rol.rol_id')
                    ->where('usuario_rol.usuario_rut', $userRut)
                    ->where('roles.sede_id', $sedeId)
                    ->where('roles.activo', true)
                    ->whereNotIn('roles.rol_id', $legacyRoleIds)
                    ->exists();

                if (! $hasAllowedSiteRole) {
                    DB::table('usuario_rol')->insertOrIgnore([
                        'usuario_rut' => $userRut,
                        'rol_id' => $tensRoleId,
                    ]);
                }
            }

            DB::table('usuario_rol')->where('rol_id', $role->rol_id)->delete();
            DB::table('roles')->where('rol_id', $role->rol_id)->update(['activo' => false]);
        }
    }

    private function roleSlug(array $template, int $sedeId): string
    {
        return $template['key'] === 'admin_sede'
            ? 'admin-sede-'.$sedeId
            : Str::slug($template['name']).'-sede-'.$sedeId;
    }

    private function templates(): array
    {
        return [
            [
                'key' => 'admin_sede',
                'permission_key' => 'admin_sede',
                'name' => 'Administrador de sede',
                'description' => 'Administra las cuentas, los permisos y las operaciones autorizadas de esta sede',
            ],
            [
                'key' => 'quimico_farmaceutico',
                'permission_key' => 'Químico Farmacéutico',
                'name' => 'Químico Farmacéutico',
                'description' => 'Supervisa tratamientos farmacológicos e inventario',
            ],
            [
                'key' => 'tecnico_farmaceutico',
                'permission_key' => 'Técnico Farmacéutico',
                'name' => 'Técnico Farmacéutico',
                'description' => 'Operación de farmacia e inventario',
            ],
            [
                'key' => 'tens',
                'permission_key' => 'TENS',
                'name' => 'TENS',
                'description' => 'Registra ingresos y observaciones de pacientes',
            ],
            [
                'key' => 'bodeguero',
                'permission_key' => 'Bodeguero',
                'name' => 'Bodeguero',
                'description' => 'Gestiona la recepción y el movimiento de existencias de la sede',
            ],
            [
                'key' => 'medico',
                'permission_key' => 'Médico',
                'name' => 'Médico',
                'description' => 'Registra atenciones clínicas y prescripciones médicas',
            ],
        ];
    }
}
