<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('usuarios')) {
            Schema::table('usuarios', function (Blueprint $table): void {
                if (! Schema::hasColumn('usuarios', 'intentos_fallidos')) {
                    $table->unsignedTinyInteger('intentos_fallidos')->default(0);
                }
                if (! Schema::hasColumn('usuarios', 'bloqueada_at')) {
                    $table->timestamp('bloqueada_at')->nullable();
                }
                if (! Schema::hasIndex('usuarios', 'usuarios_bloqueada_at_idx')) {
                    $table->index('bloqueada_at', 'usuarios_bloqueada_at_idx');
                }
            });
        }

        if (Schema::hasTable('auditoria')) {
            Schema::table('auditoria', function (Blueprint $table): void {
                if (! Schema::hasColumn('auditoria', 'navegador')) {
                    $table->string('navegador', 500)->nullable();
                }
                if (! Schema::hasIndex('auditoria', 'auditoria_accion_fecha_idx')) {
                    $table->index(['accion', 'fecha_hora'], 'auditoria_accion_fecha_idx');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('auditoria') && Schema::hasColumn('auditoria', 'navegador')) {
            Schema::table('auditoria', function (Blueprint $table): void {
                if (Schema::hasIndex('auditoria', 'auditoria_accion_fecha_idx')) {
                    $table->dropIndex('auditoria_accion_fecha_idx');
                }
                $table->dropColumn('navegador');
            });
        }

        if (Schema::hasTable('usuarios')) {
            $columns = array_values(array_filter(
                ['intentos_fallidos', 'bloqueada_at'],
                static fn (string $column): bool => Schema::hasColumn('usuarios', $column)
            ));
            if ($columns !== []) {
                Schema::table('usuarios', function (Blueprint $table) use ($columns): void {
                    if (Schema::hasIndex('usuarios', 'usuarios_bloqueada_at_idx')) {
                        $table->dropIndex('usuarios_bloqueada_at_idx');
                    }
                    $table->dropColumn($columns);
                });
            }
        }
    }
};
