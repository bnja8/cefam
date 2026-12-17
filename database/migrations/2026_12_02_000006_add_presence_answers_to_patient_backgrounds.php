<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PRESENCE_FIELDS = [
        'enfermedades_cronicas' => 'enfermedades_cronicas_presentes',
        'alergias' => 'alergias_presentes',
        'medicamentos_habituales' => 'medicamentos_habituales_presentes',
        'antecedentes_quirurgicos' => 'antecedentes_quirurgicos_presentes',
        'discapacidad_dependencia' => 'discapacidad_dependencia_presente',
        'medicamentos_ges' => 'medicamentos_ges_presentes',
        'programas_salud_detalle' => 'programas_salud_presentes',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('antecedentes_pacientes')) {
            return;
        }

        Schema::table('antecedentes_pacientes', function (Blueprint $table): void {
            foreach (self::PRESENCE_FIELDS as $field => $answer) {
                if (! Schema::hasColumn('antecedentes_pacientes', $answer)) {
                    $table->boolean($answer)->nullable();
                }
                if (! Schema::hasColumn('antecedentes_pacientes', $field)) {
                    $table->text($field)->nullable();
                }
            }
        });

        foreach (self::PRESENCE_FIELDS as $field => $answer) {
            if (Schema::hasColumn('antecedentes_pacientes', $field)) {
                DB::table('antecedentes_pacientes')
                    ->whereNotNull($field)
                    ->where($field, '<>', '')
                    ->update([$answer => true]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('antecedentes_pacientes')) {
            return;
        }

        Schema::table('antecedentes_pacientes', function (Blueprint $table): void {
            foreach (array_merge(array_keys(self::PRESENCE_FIELDS), array_values(self::PRESENCE_FIELDS)) as $column) {
                if (Schema::hasColumn('antecedentes_pacientes', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
