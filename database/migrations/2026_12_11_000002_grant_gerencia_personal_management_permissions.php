<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PERMISSIONS = ['personal.create', 'personal.edit'];

    public function up(): void
    {
        if (! Schema::hasTable('roles')
            || ! Schema::hasTable('permissions')
            || ! Schema::hasTable('permission_role')) {
            return;
        }

        $gerenciaRoleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        if ($gerenciaRoleId === null) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('slug', self::PERMISSIONS)
            ->pluck('permission_id');

        // Gerencia administra el registro institucional del personal sin activar el modo Auditor de una sede.
        foreach ($permissionIds as $permissionId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $gerenciaRoleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')
            || ! Schema::hasTable('permissions')
            || ! Schema::hasTable('permission_role')) {
            return;
        }

        $gerenciaRoleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', self::PERMISSIONS)
            ->pluck('permission_id');

        if ($gerenciaRoleId !== null && $permissionIds->isNotEmpty()) {
            DB::table('permission_role')
                ->where('rol_id', $gerenciaRoleId)
                ->whereIn('permission_id', $permissionIds)
                ->delete();
        }
    }
};
