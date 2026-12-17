<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const PERMISSIONS = [
        ['patients.intakes.register', 'Registrar ingresos de pacientes'],
        ['patients.clinical.view', 'Consultar antecedentes y evaluaciones clínicas'],
        ['patients.observations.record', 'Registrar condición observada y signos vitales'],
        ['patients.assessments.evaluate', 'Registrar evaluación y derivación'],
        ['patients.backgrounds.manage', 'Registrar antecedentes de salud'],
    ];

    private const ROLE_GRANTS = [
        'Químico Farmacéutico' => ['patients.clinical.view', 'patients.backgrounds.manage'],
        'Técnico Farmacéutico' => ['patients.clinical.view'],
        'Personal Administrativo' => ['patients.intakes.register'],
        'TENS' => ['patients.intakes.register', 'patients.clinical.view', 'patients.observations.record'],
        'Enfermería' => ['patients.intakes.register', 'patients.clinical.view', 'patients.observations.record', 'patients.assessments.evaluate', 'patients.backgrounds.manage'],
        'Profesional de Salud' => ['patients.intakes.register', 'patients.clinical.view', 'patients.observations.record', 'patients.assessments.evaluate', 'patients.backgrounds.manage'],
    ];

    public function up(): void
    {
        foreach (self::PERMISSIONS as [$slug, $name]) {
            DB::table('permissions')->updateOrInsert(['slug' => $slug], [
                'name' => $name,
                'module' => 'patients',
                'module_name' => 'Pacientes',
                'action' => Str::after($slug, 'patients.'),
                'locked' => false,
            ]);
        }

        $permissionIds = DB::table('permissions')->whereIn('slug', array_column(self::PERMISSIONS, 0))
            ->pluck('permission_id', 'slug');
        foreach (self::ROLE_GRANTS as $roleName => $slugs) {
            $roleId = DB::table('roles')->where('nombre', $roleName)->value('rol_id');
            if ($roleId === null) {
                DB::table('roles')->insertOrIgnore([
                    'public_id' => (string) Str::uuid(),
                    'nombre' => $roleName,
                    'descripcion' => match ($roleName) {
                        'Personal Administrativo' => 'Registro de datos personales e ingresos de pacientes',
                        'TENS' => 'Registro de ingresos y observaciones de pacientes',
                        'Enfermería', 'Profesional de Salud' => 'Evaluación inicial y antecedentes de pacientes',
                        default => $roleName === 'Técnico Farmacéutico' ? 'Operación de farmacia e inventario' : 'Supervisión y validación farmacéutica',
                    },
                    'slug' => Str::slug($roleName),
                    'permissions_initialized' => false,
                ]);
                $roleId = DB::table('roles')->where('nombre', $roleName)->value('rol_id');
            }

            foreach ($slugs as $slug) {
                if (isset($permissionIds[$slug])) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $roleId,
                        'permission_id' => $permissionIds[$slug],
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep role and permission assignments on rollback: they may have been
        // customized after installation and must not be silently removed.
    }
};
