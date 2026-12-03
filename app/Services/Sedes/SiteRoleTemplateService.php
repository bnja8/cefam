<?php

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
            $slug = $template['key'] === 'admin_sede'
                ? 'admin-sede-'.$sedeId
                : Str::slug($template['name']).'-sede-'.$sedeId;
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
            [
                'key' => 'tens',
                'permission_key' => 'TENS',
                'name' => 'TENS',
                'description' => 'Registra ingresos y observaciones de pacientes',
            ],
            [
                'key' => 'enfermeria',
                'permission_key' => 'Enfermería',
                'name' => 'Enfermería',
                'description' => 'Realiza evaluaciones y gestiona antecedentes clínicos',
            ],
            [
                'key' => 'personal_administrativo',
                'permission_key' => 'Personal Administrativo',
                'name' => 'Personal Administrativo',
                'description' => 'Registra y actualiza datos administrativos de pacientes',
            ],
        ];
    }
}
