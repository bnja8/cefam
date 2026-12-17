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
        if (Schema::hasColumn('consultas_medicas', 'fecha_hora_inicio')) {
            Schema::table('consultas_medicas', function (Blueprint $table): void {
                $table->timestamp('fecha_hora_inicio')->nullable()->change();
            });
        }

        if (! Schema::hasColumn('ingresos_pacientes', 'consulta_origen_id')) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                $table->unsignedBigInteger('consulta_origen_id')->nullable()->after('estado');
            });
        }
        if (! Schema::hasIndex('ingresos_pacientes', 'ingresos_consulta_origen_unique')) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                $table->unique('consulta_origen_id', 'ingresos_consulta_origen_unique');
            });
        }
        $foreignKeyExists = collect(Schema::getForeignKeys('ingresos_pacientes'))
            ->contains(static fn (array $foreignKey): bool => ($foreignKey['name'] ?? null) === 'ingresos_consulta_origen_fk');
        if (! $foreignKeyExists) {
            Schema::table('ingresos_pacientes', function (Blueprint $table): void {
                $table->foreign('consulta_origen_id', 'ingresos_consulta_origen_fk')
                    ->references('consulta_id')->on('consultas_medicas');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('ingresos_pacientes', 'consulta_origen_id')) {
            $foreignKeyExists = collect(Schema::getForeignKeys('ingresos_pacientes'))
                ->contains(static fn (array $foreignKey): bool => ($foreignKey['name'] ?? null) === 'ingresos_consulta_origen_fk');
            if ($foreignKeyExists) {
                Schema::table('ingresos_pacientes', fn (Blueprint $table) => $table->dropForeign('ingresos_consulta_origen_fk'));
            }
            if (Schema::hasIndex('ingresos_pacientes', 'ingresos_consulta_origen_unique')) {
                Schema::table('ingresos_pacientes', fn (Blueprint $table) => $table->dropUnique('ingresos_consulta_origen_unique'));
            }
            Schema::table('ingresos_pacientes', fn (Blueprint $table) => $table->dropColumn('consulta_origen_id'));
        }

        DB::table('consultas_medicas')
            ->whereNull('fecha_hora_inicio')
            ->update(['fecha_hora_inicio' => DB::raw('created_at')]);

        Schema::table('consultas_medicas', function (Blueprint $table): void {
            $table->timestamp('fecha_hora_inicio')->useCurrent()->nullable(false)->change();
        });
    }
};
