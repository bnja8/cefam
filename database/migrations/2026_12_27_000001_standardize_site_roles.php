<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Services\Sedes\SiteRoleTemplateService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $schema = DB::getSchemaBuilder();
        if (! $schema->hasTable('sedes')
            || ! $schema->hasTable('roles')
            || ! $schema->hasTable('permissions')
            || ! $schema->hasTable('permission_role')
            || ! $schema->hasTable('usuario_rol')
            || ! $schema->hasColumn('roles', 'sede_id')) {
            return;
        }

        $roleTemplates = app(SiteRoleTemplateService::class);
        foreach (DB::table('sedes')->orderBy('sede_id')->pluck('sede_id') as $siteId) {
            DB::transaction(
                fn () => $roleTemplates->migrateLegacyDefaultRoles((int) $siteId)
            );
        }
    }

    public function down(): void
    {
        // Keep migrated assignments and deactivated roles to avoid restoring removed access.
    }
};
