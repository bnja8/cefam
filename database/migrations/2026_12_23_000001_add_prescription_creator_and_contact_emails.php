<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recetas', function (Blueprint $table): void {
            if (! Schema::hasColumn('recetas', 'creado_por_rut')) {
                $table->string('creado_por_rut', 12)->nullable();
            }
        });

        if (! Schema::hasForeignKey('recetas', ['creado_por_rut'])) {
            Schema::table('recetas', fn (Blueprint $table) => $table
                ->foreign('creado_por_rut', 'recetas_creado_por_rut_foreign')
                ->references('rut')
                ->on('usuarios')
                ->nullOnDelete());
        }

        Schema::table('usuarios', function (Blueprint $table): void {
            if (! Schema::hasColumn('usuarios', 'email')) {
                $table->string('email')->nullable();
                $table->unique('email', 'usuarios_email_unique');
            }
            if (! Schema::hasColumn('usuarios', 'email_verified_at')) {
                $table->timestamp('email_verified_at')->nullable();
            }
        });

        Schema::table('pacientes', function (Blueprint $table): void {
            if (! Schema::hasColumn('pacientes', 'email')) {
                $table->string('email')->nullable();
            }
            if (! Schema::hasColumn('pacientes', 'email_verified_at')) {
                $table->timestamp('email_verified_at')->nullable();
            }
            if (! Schema::hasColumn('pacientes', 'email_consent_at')) {
                $table->timestamp('email_consent_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasForeignKey('recetas', ['creado_por_rut'])) {
            Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign(['creado_por_rut']));
        }
        Schema::table('recetas', function (Blueprint $table): void {
            if (Schema::hasColumn('recetas', 'creado_por_rut')) {
                $table->dropColumn('creado_por_rut');
            }
        });

        Schema::table('usuarios', function (Blueprint $table): void {
            if (Schema::hasIndex('usuarios', 'usuarios_email_unique')) {
                $table->dropUnique('usuarios_email_unique');
            }
            foreach (['email', 'email_verified_at'] as $column) {
                if (Schema::hasColumn('usuarios', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('pacientes', function (Blueprint $table): void {
            foreach (['email', 'email_verified_at', 'email_consent_at'] as $column) {
                if (Schema::hasColumn('pacientes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
