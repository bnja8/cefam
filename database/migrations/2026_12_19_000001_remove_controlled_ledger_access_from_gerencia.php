<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        $permissionId = DB::table('permissions')
            ->where('slug', 'controlled-ledger.view')
            ->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        $gerenciaRoleIds = DB::table('roles')
            ->whereNull('sede_id')
            ->where(function ($query): void {
                $query->where('slug', 'gerencia')
                    ->orWhere('nombre', 'Gerencia');
            })
            ->pluck('rol_id');

        DB::table('permission_role')
            ->whereIn('rol_id', $gerenciaRoleIds)
            ->where('permission_id', $permissionId)
            ->delete();
    }

    public function down(): void
    {
        if (! DB::getSchemaBuilder()->hasTable('roles')
            || ! DB::getSchemaBuilder()->hasTable('permissions')
            || ! DB::getSchemaBuilder()->hasTable('permission_role')) {
            return;
        }

        $permissionId = DB::table('permissions')
            ->where('slug', 'controlled-ledger.view')
            ->value('permission_id');
        if ($permissionId === null) {
            return;
        }

        foreach (DB::table('roles')
            ->whereNull('sede_id')
            ->where(function ($query): void {
                $query->where('slug', 'gerencia')
                    ->orWhere('nombre', 'Gerencia');
            })
            ->pluck('rol_id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ]);
        }
    }
};
