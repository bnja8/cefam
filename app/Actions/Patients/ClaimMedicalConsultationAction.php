<?php

namespace App\Actions\Patients;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\MedicalProfessionalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ClaimMedicalConsultationAction
{
    public function __construct(private readonly MedicalProfessionalService $professionals) {}

    public function execute(
        string $intakePublicId,
        int $sedeId,
        Usuario $user,
        AuditLogger $audit
    ): void {
        $userId = (string) $user->getAuthIdentifier();

        DB::transaction(function () use ($intakePublicId, $sedeId, $userId, $user, $audit): void {
            $intake = DB::table('ingresos_pacientes')
                ->where('public_id', $intakePublicId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['ingreso_id', 'estado', 'atendido_por_rut']);
            abort_unless($intake, 404);

            $professional = $this->professionals->forAttendingUser($user, $sedeId, true);
            if ($intake->estado === 'ASIGNADO_MEDICO'
                && (string) $intake->atendido_por_rut === $userId) {
                $assignedConsultation = DB::table('consultas_medicas')
                    ->where('ingreso_id', $intake->ingreso_id)
                    ->where('sede_id', $sedeId)
                    ->where('usuario_rut', $userId)
                    ->where('estado', 'ASIGNADA')
                    ->orderByDesc('consulta_id')
                    ->lockForUpdate()
                    ->first(['consulta_id']);
                if ($assignedConsultation) {
                    return;
                }

                throw ValidationException::withMessages([
                    'ingreso' => 'El episodio asignado no tiene una consulta pendiente de inicio. Solicita revisión.',
                ]);
            }

            if ($intake->estado === 'EN_CONSULTA'
                && (string) $intake->atendido_por_rut === $userId) {
                $activeConsultation = DB::table('consultas_medicas')
                    ->where('ingreso_id', $intake->ingreso_id)
                    ->where('sede_id', $sedeId)
                    ->where('usuario_rut', $userId)
                    ->where('estado', 'BORRADOR')
                    ->orderByDesc('consulta_id')
                    ->lockForUpdate()
                    ->first(['consulta_id']);
                if ($activeConsultation) {
                    return;
                }
            }

            if ($intake->estado !== 'LISTO_MEDICO' || $intake->atendido_por_rut !== null) {
                throw ValidationException::withMessages([
                    'ingreso' => 'Este episodio no está disponible para atención médica.',
                ]);
            }

            $latestAssessment = DB::table('evaluaciones_iniciales')
                ->where('ingreso_id', $intake->ingreso_id)
                ->orderByDesc('evaluacion_id')
                ->lockForUpdate()
                ->first(['prioridad_atencion']);
            if (! $latestAssessment
                || ! in_array($latestAssessment->prioridad_atencion, ['INMEDIATA', 'PRIORITARIA', 'HABITUAL'], true)) {
                throw ValidationException::withMessages([
                    'ingreso' => 'El episodio requiere una evaluación inicial completada y una clasificación válida antes de pasar a consulta médica.',
                ]);
            }

            $now = now();
            $consultationPublicId = (string) Str::uuid();
            $consultationId = DB::table('consultas_medicas')->insertGetId([
                'public_id' => $consultationPublicId,
                'ingreso_id' => $intake->ingreso_id,
                'sede_id' => $sedeId,
                'profesional_rut' => $professional?->rut,
                'usuario_rut' => $userId,
                'estado' => 'ASIGNADA',
                'fecha_hora_inicio' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
                'estado' => 'ASIGNADO_MEDICO',
                'atendido_por_rut' => $userId,
                'updated_at' => $now,
            ]);
            $audit->record('ASIGNACION_EPISODIO_COLA_MEDICA', 'consultas_medicas', $consultationId, 'EXITOSO', [
                'ingreso_id' => $intake->ingreso_id,
                'sede_id' => $sedeId,
            ]);

        });
    }
}
