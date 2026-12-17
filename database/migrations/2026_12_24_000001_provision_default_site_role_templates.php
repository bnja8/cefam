<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Services\Sedes\SiteRoleTemplateService;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('sedes') || ! Schema::hasTable('roles') || ! Schema::hasTable('permissions')) {
            return;
        }

        $roleTemplates = app(SiteRoleTemplateService::class);
        foreach (DB::table('sedes')->orderBy('sede_id')->pluck('sede_id') as $siteId) {
            $roleTemplates->provisionForSite((int) $siteId);
        }

        $gerenciaRoleId = DB::table('roles')->whereNull('sede_id')->where('slug', 'gerencia')->value('rol_id');
        if ($gerenciaRoleId === null) {
            return;
        }

        $permissionIds = DB::table('permissions')
            ->whereIn('slug', PermissionCatalog::defaultsForRole('gerencia'))
            ->pluck('permission_id');
        foreach ($permissionIds as $permissionId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $gerenciaRoleId,
                'permission_id' => $permissionId,
            ]);
        }
    }

    public function down(): void
    {
    }
};
