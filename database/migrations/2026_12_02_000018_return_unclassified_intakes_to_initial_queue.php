<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $latestAssessment = DB::table('evaluaciones_iniciales')
            ->select('ingreso_id')
            ->selectRaw('MAX(evaluacion_id) as latest_evaluacion_id')
            ->groupBy('ingreso_id');
        $pendingIntakeIds = DB::table('ingresos_pacientes')
            ->leftJoinSub($latestAssessment, 'latest_assessment', function ($join): void {
                $join->on('latest_assessment.ingreso_id', '=', 'ingresos_pacientes.ingreso_id');
            })
            ->leftJoin('evaluaciones_iniciales', 'evaluaciones_iniciales.evaluacion_id', '=', 'latest_assessment.latest_evaluacion_id')
            ->where('ingresos_pacientes.estado', 'LISTO_MEDICO')
            ->where(function ($query): void {
                $query->whereNull('evaluaciones_iniciales.evaluacion_id')
                    ->orWhereNull('evaluaciones_iniciales.prioridad_atencion')
                    ->orWhereNotIn('evaluaciones_iniciales.prioridad_atencion', ['INMEDIATA', 'PRIORITARIA', 'HABITUAL']);
            })
            ->pluck('ingresos_pacientes.ingreso_id');

        if ($pendingIntakeIds->isNotEmpty()) {
            DB::table('ingresos_pacientes')
                ->whereIn('ingreso_id', $pendingIntakeIds)
                ->update([
                    'estado' => 'REGISTRADO',
                    'atendido_por_rut' => null,
                    'inicio_atencion_en' => null,
                    'updated_at' => now(),
                ]);
        }
    }

    public function down(): void
    {
    }
};
