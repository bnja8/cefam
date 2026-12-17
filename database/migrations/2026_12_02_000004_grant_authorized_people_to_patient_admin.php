<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const ROLE = 'Personal Administrativo';

    private const PERMISSIONS = ['authorized-people.view', 'authorized-people.manage'];

    public function up(): void
    {
        $roleId = DB::table('roles')->where('nombre', self::ROLE)->value('rol_id');
        if ($roleId === null) {
            return;
        }

        $permissionIds = DB::table('permissions')->whereIn('slug', self::PERMISSIONS)->pluck('permission_id');
        foreach ($permissionIds as $permissionId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
        $roleId = DB::table('roles')->where('nombre', self::ROLE)->value('rol_id');
        if ($roleId === null) {
            return;
        }

        DB::table('permission_role')
            ->where('rol_id', $roleId)
            ->whereIn('permission_id', DB::table('permissions')->whereIn('slug', self::PERMISSIONS)->select('permission_id'))
            ->delete();
    }
};
