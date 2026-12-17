<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $permissionId = DB::table('permissions')->where('slug', 'supplies.request')->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        $warehouseRoleIds = DB::table('roles')
            ->where(function ($query): void {
                $query->whereRaw('LOWER(slug) = ?', ['bodeguero'])
                    ->orWhereRaw('LOWER(nombre) = ?', ['bodeguero']);
            })
            ->pluck('rol_id');

        foreach ($warehouseRoleIds as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        $permissionId = DB::table('permissions')->where('slug', 'supplies.request')->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        $warehouseRoleIds = DB::table('roles')
            ->where(function ($query): void {
                $query->whereRaw('LOWER(slug) = ?', ['bodeguero'])
                    ->orWhereRaw('LOWER(nombre) = ?', ['bodeguero']);
            })
            ->pluck('rol_id');

        DB::table('permission_role')
            ->whereIn('rol_id', $warehouseRoleIds)
            ->where('permission_id', $permissionId)
            ->delete();
    }
};
