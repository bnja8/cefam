<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const PHARMACY_ROLES = [
        [
            'nombre' => 'Químico Farmacéutico',
            'descripcion' => 'Supervisa tratamientos farmacológicos e inventario',
        ],
        [
            'nombre' => 'Técnico Farmacéutico',
            'descripcion' => 'Operación de farmacia e inventario',
        ],
    ];

    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('sedes')
            || ! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')
            || ! DB::getSchemaBuilder()->hasColumn('roles', 'sede_id')) {
            return;
        }

        foreach (DB::table('sedes')->orderBy('sede_id')->get(['sede_id']) as $site) {
            $siteId = (int) $site->sede_id;

            foreach (self::PHARMACY_ROLES as $role) {
                $roleExists = DB::table('roles')
                    ->where('sede_id', $siteId)
                    ->where('nombre', $role['nombre'])
                    ->exists();
                if ($roleExists) {
                    continue;
                }

                $roleId = DB::table('roles')->insertGetId([
                    'public_id' => (string) Str::uuid(),
                    'sede_id' => $siteId,
                    'nombre' => $role['nombre'],
                    'descripcion' => $role['descripcion'],
                    'slug' => Str::slug($role['nombre']).'-sede-'.$siteId,
                    'permissions_initialized' => true,
                    'activo' => true,
                ]);
                $permissionIds = DB::table('permissions')
                    ->whereIn('slug', PermissionCatalog::defaultsForRole($role['nombre']))
                    ->pluck('permission_id');

                foreach ($permissionIds as $permissionId) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        // Keep site roles because users may have been assigned to them after migration.
    }
};
