<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        $permissionId = DB::table('permissions')
            ->where('slug', 'audit.view_all')
            ->value('permission_id');

        if ($permissionId === null) {
            return;
        }

        if (Schema::hasTable('permission_role')) {
            DB::table('permission_role')->where('permission_id', $permissionId)->delete();
        }

        DB::table('permissions')->where('permission_id', $permissionId)->delete();
    }

    public function down(): void
    {
        throw new RuntimeException('La auditoría institucional de actividad fue retirada; esta migración no puede revertirse sin restaurar esa funcionalidad.');
    }
};
