<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Patients;

use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaveMedicalConsultationAction
{
    public function execute(
        array $data,
        int $intakeId,
        int $consultationId,
        int $sedeId,
        string $userId,
        ?int $regionId,
        AuditLogger $audit
    ): bool {
        return DB::transaction(function () use ($data, $intakeId, $consultationId, $sedeId, $userId, $regionId, $audit): bool {
            $intake = DB::table('ingresos_pacientes')
                ->where('ingreso_id', $intakeId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['estado', 'atendido_por_rut']);
            $consultation = DB::table('consultas_medicas')
                ->where('consulta_id', $consultationId)
                ->where('ingreso_id', $intakeId)
                ->lockForUpdate()
                ->first();
            if ($consultation?->estado === 'FINALIZADA') {
                return false;
            }
            if (! $intake
                || $intake->estado !== 'EN_CONSULTA'
                || (string) $intake->atendido_por_rut !== $userId
                || ! $consultation
                || $consultation->estado !== 'BORRADOR'
                || (string) $consultation->usuario_rut !== $userId) {
                throw ValidationException::withMessages([
                    'consulta' => 'La consulta dejó de estar asignada a tu usuario. Actualiza la bandeja.',
                ]);
            }

            $finalizing = $data['accion'] === 'FINALIZAR';
            $outcome = $finalizing ? $data['resultado'] : null;
            $referralSite = null;
            if ($outcome === 'DERIVACION') {
                $referralSite = DB::table('sedes')
                    ->where('sede_id', $data['sede_derivacion_id'])
                    ->where('activa', true)
                    ->where('region_id', $regionId ?? 0)
                    ->where('sede_id', '<>', $sedeId)
                    ->lockForUpdate()
                    ->first(['nombre']);
                if (! $referralSite) {
                    throw ValidationException::withMessages([
                        'sede_derivacion_id' => 'Selecciona una sede activa de la misma región.',
                    ]);
                }
            }

            $now = now();
            DB::table('consultas_medicas')->where('consulta_id', $consultationId)->update([
                'anamnesis' => isset($data['anamnesis']) ? trim($data['anamnesis']) : null,
                'examen_fisico' => isset($data['examen_fisico']) ? trim($data['examen_fisico']) : null,
                'diagnostico' => isset($data['diagnostico']) ? trim($data['diagnostico']) : null,
                'plan' => isset($data['plan']) ? trim($data['plan']) : null,
                'estado' => $finalizing ? 'FINALIZADA' : 'BORRADOR',
                'resultado' => $outcome,
                'fecha_seguimiento' => $outcome === 'SEGUIMIENTO' ? $data['fecha_seguimiento'] : null,
                'sede_derivacion_id' => $outcome === 'DERIVACION' ? $data['sede_derivacion_id'] : null,
                'establecimiento_derivacion' => $referralSite?->nombre,
                'finalizada_at' => $finalizing ? $now : null,
                'updated_at' => $now,
            ]);

            if ($finalizing) {
                $episodeState = match ($outcome) {
                    'SEGUIMIENTO' => 'EN_SEGUIMIENTO',
                    'DERIVACION' => 'DERIVADO',
                    default => 'ATENDIDO',
                };
                DB::table('ingresos_pacientes')->where('ingreso_id', $intakeId)->update([
                    'estado' => $episodeState,
                    'atendido_por_rut' => null,
                    'inicio_atencion_en' => null,
                    'updated_at' => $now,
                ]);
            }

            $audit->record(
                $finalizing ? 'FINALIZACION_CONSULTA_MEDICA' : 'GUARDADO_BORRADOR_CONSULTA_MEDICA',
                'consultas_medicas',
                $consultationId,
                'EXITOSO',
                [
                    'ingreso_id' => $intakeId,
                    'sede_id' => $sedeId,
                    'resultado' => $outcome,
                ]
            );

            return true;
        });
    }
}
