<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\Authorization\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('programas_salud')) {
            Schema::table('programas_salud', function (Blueprint $table): void {
                if (! Schema::hasColumn('programas_salud', 'fecha_inicio')) {
                    $table->date('fecha_inicio')->nullable();
                }
                if (! Schema::hasColumn('programas_salud', 'fecha_termino')) {
                    $table->date('fecha_termino')->nullable();
                }
            });
        }

        if (Schema::hasTable('programas_salud')
            && Schema::hasTable('productos')
            && ! Schema::hasTable('programa_productos')) {
            Schema::create('programa_productos', function (Blueprint $table): void {
                $table->bigInteger('programa_producto_id')->autoIncrement();
                $table->bigInteger('programa_id');
                $table->bigInteger('producto_id');
                $table->decimal('cantidad_maxima', 12, 2);
                $table->unique(['programa_id', 'producto_id'], 'programa_productos_programa_producto_unique');
                $table->index('producto_id', 'programa_productos_producto_index');
                $table->foreign('programa_id', 'programa_productos_programa_fk')
                    ->references('programa_id')->on('programas_salud')->cascadeOnDelete();
                $table->foreign('producto_id', 'programa_productos_producto_fk')
                    ->references('producto_id')->on('productos');
            });
        }

        $this->updateProgramPermissions();
    }

    public function down(): void
    {
        Schema::dropIfExists('programa_productos');

        if (Schema::hasTable('programas_salud')) {
            Schema::table('programas_salud', function (Blueprint $table): void {
                if (Schema::hasColumn('programas_salud', 'fecha_inicio')) {
                    $table->dropColumn('fecha_inicio');
                }
                if (Schema::hasColumn('programas_salud', 'fecha_termino')) {
                    $table->dropColumn('fecha_termino');
                }
            });
        }
    }

    private function updateProgramPermissions(): void
    {
        if (! Schema::hasTable('permissions')
            || ! Schema::hasTable('roles')
            || ! Schema::hasTable('permission_role')) {
            return;
        }

        $programPermissions = PermissionCatalog::definitions()
            ->whereIn('slug', [
                'programs.view',
                'programs.manage',
                'programs.affiliations.view',
                'programs.enroll',
            ]);
        foreach ($programPermissions as $permission) {
            DB::table('permissions')->insertOrIgnore(collect($permission)->only([
                'slug', 'name', 'module', 'module_name', 'action', 'locked',
            ])->all());
        }
        DB::table('permissions')->where('slug', 'programs.manage')->update(['locked' => true]);

        $gerenciaRoleIds = DB::table('roles')
            ->whereNull('sede_id')
            ->where(function ($query): void {
                $query->where('slug', 'gerencia')->orWhere('nombre', 'Gerencia');
            })
            ->pluck('rol_id');
        $managePermissionId = DB::table('permissions')->where('slug', 'programs.manage')->value('permission_id');
        if ($managePermissionId !== null) {
            DB::table('permission_role')
                ->where('permission_id', $managePermissionId)
                ->when($gerenciaRoleIds->isNotEmpty(), fn ($query) => $query->whereNotIn('rol_id', $gerenciaRoleIds))
                ->delete();
        }

        foreach ($gerenciaRoleIds as $roleId) {
            foreach (['programs.view', 'programs.manage', 'programs.affiliations.view'] as $slug) {
                $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
                if ($permissionId !== null) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }

        $siteAdministratorRoleIds = DB::table('roles')
            ->whereNotNull('sede_id')
            ->where(function ($query): void {
                $query->where('slug', 'like', 'admin-sede-%')
                    ->orWhereIn('nombre', ['Administrador', 'Administrador de sede']);
            })
            ->pluck('rol_id');
        foreach ($siteAdministratorRoleIds as $roleId) {
            foreach (['programs.view', 'programs.affiliations.view'] as $slug) {
                $permissionId = DB::table('permissions')->where('slug', $slug)->value('permission_id');
                if ($permissionId !== null) {
                    DB::table('permission_role')->insertOrIgnore([
                        'rol_id' => $roleId,
                        'permission_id' => $permissionId,
                    ]);
                }
            }
        }

        $enrollmentPermissionId = DB::table('permissions')->where('slug', 'programs.enroll')->value('permission_id');
        $consultationPermissionId = DB::table('permissions')->where('slug', 'patients.consultations.attend')->value('permission_id');
        if ($enrollmentPermissionId === null || $consultationPermissionId === null) {
            return;
        }

        $eligibleRoleIds = DB::table('permission_role')
            ->where('permission_id', $consultationPermissionId)
            ->pluck('rol_id');
        foreach ($eligibleRoleIds as $roleId) {
            DB::table('permission_role')->insertOrIgnore([
                'rol_id' => $roleId,
                'permission_id' => $enrollmentPermissionId,
            ]);
        }
    }
};
