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
        if (! Schema::hasTable('recetas')) {
            return;
        }

        Schema::table('recetas', function (Blueprint $table): void {
            if (! Schema::hasColumn('recetas', 'ingreso_id')) {
                $table->bigInteger('ingreso_id')->nullable()->after('ficha_id');
            }
            if (! Schema::hasColumn('recetas', 'consulta_id')) {
                $table->unsignedBigInteger('consulta_id')->nullable()->after('ingreso_id');
            }
        });

        if (! Schema::hasForeignKey('recetas', 'recetas_ingreso_fk')) {
            Schema::table('recetas', fn (Blueprint $table) => $table
                ->foreign('ingreso_id', 'recetas_ingreso_fk')
                ->references('ingreso_id')->on('ingresos_pacientes'));
        }

        if (DB::getDriverName() === 'mysql') {
            $consultaColumn = DB::selectOne(
                'SELECT COLUMN_TYPE AS column_type
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = ?
                    AND COLUMN_NAME = ?',
                ['recetas', 'consulta_id']
            );

            if ($consultaColumn !== null && ! str_contains(strtolower($consultaColumn->column_type), 'unsigned')) {
                if (Schema::hasForeignKey('recetas', 'recetas_consulta_fk')) {
                    Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign('recetas_consulta_fk'));
                }
                Schema::table('recetas', fn (Blueprint $table) => $table
                    ->unsignedBigInteger('consulta_id')->nullable()->change());
            }
        }

        if (! Schema::hasForeignKey('recetas', 'recetas_consulta_fk')) {
            Schema::table('recetas', fn (Blueprint $table) => $table
                ->foreign('consulta_id', 'recetas_consulta_fk')
                ->references('consulta_id')->on('consultas_medicas'));
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('recetas')) {
            return;
        }

        if (Schema::hasForeignKey('recetas', 'recetas_consulta_fk')) {
            Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign('recetas_consulta_fk'));
        }
        if (Schema::hasForeignKey('recetas', 'recetas_ingreso_fk')) {
            Schema::table('recetas', fn (Blueprint $table) => $table->dropForeign('recetas_ingreso_fk'));
        }
        Schema::table('recetas', function (Blueprint $table): void {
            foreach (['consulta_id', 'ingreso_id'] as $column) {
                if (Schema::hasColumn('recetas', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
