<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recetas', function (Blueprint $table): void {
            if (! Schema::hasColumn('recetas', 'validacion_estado')) {
                $table->string('validacion_estado', 16)->default('PENDIENTE')->after('estado');
            }
            if (! Schema::hasColumn('recetas', 'creado_por_rut')) {
                $table->string('creado_por_rut', 12)->nullable()->after('profesional_rut');
            }
        });

        if (! Schema::hasForeignKey('recetas', ['creado_por_rut'])) {
            Schema::table('recetas', fn (Blueprint $table) => $table
                ->foreign('creado_por_rut', 'recetas_creado_por_fk')
                ->references('rut')->on('usuarios'));
        }

        if (! Schema::hasTable('receta_validaciones')) {
            Schema::create('receta_validaciones', function (Blueprint $table): void {
                    $table->engine = 'InnoDB';
                $table->bigIncrements('validacion_id');
                $table->bigInteger('receta_id');
                $table->string('usuario_rut', 12);
                $table->string('estado', 16);
                $table->text('observacion')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['receta_id', 'validacion_id'], 'receta_validaciones_receta_idx');
                $table->foreign('receta_id', 'receta_validaciones_receta_fk')
                    ->references('receta_id')->on('recetas');
                $table->foreign('usuario_rut', 'receta_validaciones_usuario_fk')
                    ->references('rut')->on('usuarios');
            });
        }

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => 'recipes.validation.manage'],
                [
                    'name' => 'Validar recetas farmacéuticamente',
                    'module' => 'recipes',
                    'module_name' => 'Recetas',
                    'action' => 'validation.manage',
                    'locked' => false,
                ]
            );
        }

        if (Schema::hasTable('roles') && Schema::hasTable('permissions') && Schema::hasTable('permission_role')) {
            $roleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
            $permissionId = DB::table('permissions')->where('slug', 'recipes.validation.manage')->value('permission_id');
            if ($roleId !== null && $permissionId !== null) {
                DB::table('permission_role')->insertOrIgnore([
                    'rol_id' => $roleId,
                    'permission_id' => $permissionId,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('receta_validaciones')) {
            Schema::drop('receta_validaciones');
        }
        if (Schema::hasForeignKey('recetas', ['creado_por_rut'])) {
            Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign(['creado_por_rut']));
        }
        Schema::table('recetas', function (Blueprint $table): void {
            foreach (['validacion_estado', 'creado_por_rut'] as $column) {
                if (Schema::hasColumn('recetas', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
