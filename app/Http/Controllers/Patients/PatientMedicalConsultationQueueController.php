<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Actions\Patients\ClaimMedicalConsultationAction;
use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PatientMedicalConsultationQueueController extends Controller
{
    public function index(
        Request $request,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.consultations.attend', $audit, 'ingresos_pacientes');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $professionals->forAttendingUser($user, $sedeId);
        $requestedListing = $request->header('X-Pagination-Listing');
        $isFullPage = ! is_string($requestedListing) || $requestedListing === '';

        // Limita los cálculos de última evaluación y consulta a los ingresos que pueden aparecer en esta sede.
        $latestAssessment = DB::table('evaluaciones_iniciales')
            ->join('ingresos_pacientes as assessment_intakes', 'assessment_intakes.ingreso_id', '=', 'evaluaciones_iniciales.ingreso_id')
            ->where('assessment_intakes.sede_id', $sedeId)
            ->whereIn('assessment_intakes.estado', ['LISTO_MEDICO', 'ASIGNADO_MEDICO', 'EN_CONSULTA'])
            ->where(function ($query): void {
                $query->whereIn('evaluaciones_iniciales.estado_evaluacion', ['FINALIZADA', 'REEVALUACION'])
                    ->orWhere(function ($legacy): void {
                        $legacy->whereNull('evaluaciones_iniciales.estado_evaluacion')
                            ->whereIn('evaluaciones_iniciales.prioridad_atencion', ['INMEDIATA', 'PRIORITARIA', 'HABITUAL']);
                    });
            })
            ->select('evaluaciones_iniciales.ingreso_id')
            ->selectRaw('MAX(evaluaciones_iniciales.evaluacion_id) as latest_evaluacion_id')
            ->groupBy('evaluaciones_iniciales.ingreso_id');
        $latestConsultation = DB::table('consultas_medicas')
            ->join('ingresos_pacientes as consultation_intakes', 'consultation_intakes.ingreso_id', '=', 'consultas_medicas.ingreso_id')
            ->where('consultation_intakes.sede_id', $sedeId)
            ->whereIn('consultation_intakes.estado', ['ASIGNADO_MEDICO', 'EN_CONSULTA'])
            ->select('consultas_medicas.ingreso_id')
            ->selectRaw('MAX(consultas_medicas.consulta_id) as latest_consulta_id')
            ->groupBy('consultas_medicas.ingreso_id');

        $episodesQuery = DB::table('ingresos_pacientes')
            ->join('pacientes', 'pacientes.rut', '=', 'ingresos_pacientes.paciente_rut')
            ->leftJoinSub($latestAssessment, 'latest_assessment', function ($join): void {
                $join->on('latest_assessment.ingreso_id', '=', 'ingresos_pacientes.ingreso_id');
            })
            ->join('evaluaciones_iniciales', 'evaluaciones_iniciales.evaluacion_id', '=', 'latest_assessment.latest_evaluacion_id')
            ->leftJoinSub($latestConsultation, 'latest_consultation', function ($join): void {
                $join->on('latest_consultation.ingreso_id', '=', 'ingresos_pacientes.ingreso_id');
            })
            ->leftJoin('consultas_medicas', 'consultas_medicas.consulta_id', '=', 'latest_consultation.latest_consulta_id')
            ->leftJoin('usuarios as assigned_user', 'assigned_user.rut', '=', 'ingresos_pacientes.atendido_por_rut')
            ->where('ingresos_pacientes.sede_id', $sedeId)
            ->whereIn('evaluaciones_iniciales.prioridad_atencion', ['INMEDIATA', 'PRIORITARIA', 'HABITUAL'])
            ->whereIn('ingresos_pacientes.estado', ['LISTO_MEDICO', 'ASIGNADO_MEDICO', 'EN_CONSULTA'])
            ->orderByRaw("CASE evaluaciones_iniciales.prioridad_atencion WHEN 'INMEDIATA' THEN 1 WHEN 'PRIORITARIA' THEN 2 WHEN 'HABITUAL' THEN 3 ELSE 4 END")
            ->orderBy('ingresos_pacientes.fecha_hora_ingreso')
            ->orderBy('ingresos_pacientes.ingreso_id');
        $episodeColumns = [
            'ingresos_pacientes.ingreso_id',
            'ingresos_pacientes.public_id as ingreso_public_id',
            'ingresos_pacientes.numero_ingreso',
            'ingresos_pacientes.estado',
            'ingresos_pacientes.tipo_atencion',
            'ingresos_pacientes.motivo_consulta',
            'ingresos_pacientes.fecha_hora_ingreso',
            'ingresos_pacientes.atendido_por_rut',
            'evaluaciones_iniciales.prioridad_atencion',
            'evaluaciones_iniciales.resultado_evaluacion',
            'pacientes.public_id as paciente_public_id',
            'pacientes.rut as paciente_rut',
            PersonName::expression('pacientes', 'paciente_nombre'),
            PersonName::expression('assigned_user', 'atendedor_nombre'),
            'consultas_medicas.public_id as consulta_public_id',
            'consultas_medicas.estado as consulta_estado',
            'consultas_medicas.created_at as fecha_asignacion',
            'consultas_medicas.fecha_hora_inicio',
        ];

        $currentUserId = (string) $user->getAuthIdentifier();
        // Una paginación independiente por estado impide que los ingresos activos llenen una sola respuesta.
        $available = ($isFullPage || $requestedListing === 'patients.consultations.queue.disponibles_page')
            ? (clone $episodesQuery)
            ->where('ingresos_pacientes.estado', 'LISTO_MEDICO')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('disponibles_page'), $episodeColumns, 'disponibles_page')
            ->withQueryString()
            : null;
        $assignedToMe = ($isFullPage || $requestedListing === 'patients.consultations.queue.asignados_page')
            ? (clone $episodesQuery)
            ->where('ingresos_pacientes.estado', 'ASIGNADO_MEDICO')
            ->where('ingresos_pacientes.atendido_por_rut', $currentUserId)
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('asignados_page'), $episodeColumns, 'asignados_page')
            ->withQueryString()
            : null;
        $inProgress = ($isFullPage || $requestedListing === 'patients.consultations.queue.en_consulta_page')
            ? (clone $episodesQuery)
            ->where('ingresos_pacientes.estado', 'EN_CONSULTA')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('en_consulta_page'), $episodeColumns, 'en_consulta_page')
            ->withQueryString()
            : null;

        foreach (array_filter([$available, $assignedToMe, $inProgress]) as $episodePage) {
            $episodePage->getCollection()->each(function ($episode) use ($request, $recordAccess, $currentUserId): void {
                $episode->select_url = $episode->estado === 'LISTO_MEDICO'
                    && $episode->atendido_por_rut === null
                    ? $recordAccess->signedRoute(
                        'patients.consultations.select',
                        'ingresos_pacientes',
                        $episode->ingreso_public_id,
                        ['intakePublicId' => $episode->ingreso_public_id],
                        $request
                    )
                    : null;
                $episode->start_url = $episode->estado === 'ASIGNADO_MEDICO'
                    && (string) $episode->atendido_por_rut === $currentUserId
                    && $episode->consulta_estado === 'ASIGNADA'
                    ? $recordAccess->signedRoute(
                        'patients.consultations.start',
                        'ingresos_pacientes',
                        $episode->ingreso_public_id,
                        ['intakePublicId' => $episode->ingreso_public_id],
                        $request
                    )
                    : null;
                $episode->consultation_url = $episode->estado === 'EN_CONSULTA'
                    && (string) $episode->atendido_por_rut === $currentUserId
                    && $episode->consulta_estado === 'BORRADOR'
                    && is_string($episode->consulta_public_id)
                    ? $recordAccess->signedRoute(
                        'patients.consultations.episode',
                        'ingresos_pacientes',
                        $episode->ingreso_public_id,
                        ['intakePublicId' => $episode->ingreso_public_id],
                        $request
                    )
                    : null;
            });
        }

        return view('patients.consultations.queue', [
            'canViewQueue' => $user->hasRoutePermissions('patients.queue.index'),
            'partialListingId' => $isFullPage ? null : $requestedListing,
            'available' => $available,
            'assignedToMe' => $assignedToMe,
            'inProgress' => $inProgress,
        ]);
    }

    public function select(
        Request $request,
        string $intakePublicId,
        SedeContext $sedeContext,
        ClaimMedicalConsultationAction $claimConsultation,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.consultations.attend', $audit, 'ingresos_pacientes');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $claimConsultation->execute($intakePublicId, $sedeId, $user, $audit);

        return redirect()->route('patients.consultations.queue')
            ->with('status', 'Episodio asignado a tu bandeja. Inicia la consulta cuando corresponda.');
    }

    public function start(
        Request $request,
        string $intakePublicId,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();
        $professional = $professionals->forAttendingUser($user, $sedeId);

        DB::transaction(function () use ($intakePublicId, $sedeId, $userId, $professional, $audit): void {
            $intake = DB::table('ingresos_pacientes')
                ->where('public_id', $intakePublicId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['ingreso_id', 'estado', 'atendido_por_rut']);
            abort_unless($intake, 404);
            if ((string) $intake->atendido_por_rut !== $userId) {
                abort(404);
            }

            $consultation = DB::table('consultas_medicas')
                ->where('ingreso_id', $intake->ingreso_id)
                ->where('usuario_rut', $userId)
                ->when(
                    $professional !== null,
                    fn ($query) => $query->where('profesional_rut', $professional->rut),
                    fn ($query) => $query->whereNull('profesional_rut')
                )
                ->whereIn('estado', ['ASIGNADA', 'BORRADOR'])
                ->orderByDesc('consulta_id')
                ->lockForUpdate()
                ->first(['consulta_id', 'public_id', 'estado']);

            if ($intake->estado === 'EN_CONSULTA' && $consultation?->estado === 'BORRADOR') {
                return;
            }
            if ($intake->estado !== 'ASIGNADO_MEDICO' || $consultation?->estado !== 'ASIGNADA') {
                abort(409, 'El episodio ya no está asignado para iniciar una consulta.');
            }

            $now = now();
            DB::table('consultas_medicas')->where('consulta_id', $consultation->consulta_id)->update([
                'estado' => 'BORRADOR',
                'fecha_hora_inicio' => $now,
                'updated_at' => $now,
            ]);
            DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
                'estado' => 'EN_CONSULTA',
                'updated_at' => $now,
            ]);
            $audit->record('INICIO_CONSULTA_MEDICA', 'consultas_medicas', $consultation->consulta_id, 'EXITOSO', [
                'ingreso_id' => $intake->ingreso_id,
                'sede_id' => $sedeId,
            ]);

        });

        return redirect()->to($recordAccess->signedRoute(
            'patients.consultations.episode',
            'ingresos_pacientes',
            $intakePublicId,
            ['intakePublicId' => $intakePublicId],
            $request
        ));
    }

    public function openEpisode(
        Request $request,
        string $intakePublicId,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();
        $professional = $professionals->forAttendingUser($user, $sedeId);
        $episode = DB::table('ingresos_pacientes')
            ->join('pacientes', 'pacientes.rut', '=', 'ingresos_pacientes.paciente_rut')
            ->where('ingresos_pacientes.public_id', $intakePublicId)
            ->where('ingresos_pacientes.sede_id', $sedeId)
            ->where('ingresos_pacientes.estado', 'EN_CONSULTA')
            ->where('ingresos_pacientes.atendido_por_rut', $userId)
            ->first([
                'ingresos_pacientes.ingreso_id',
                'pacientes.public_id as paciente_public_id',
            ]);
        abort_unless($episode, 404);

        $consultation = DB::table('consultas_medicas')
            ->where('ingreso_id', $episode->ingreso_id)
            ->where('usuario_rut', $userId)
            ->when(
                $professional !== null,
                fn ($query) => $query->where('profesional_rut', $professional->rut),
                fn ($query) => $query->whereNull('profesional_rut')
            )
            ->where('estado', 'BORRADOR')
            ->orderByDesc('consulta_id')
            ->first(['public_id']);
        abort_unless($consultation, 404);

        return redirect()->to($recordAccess->signedRoute(
            'patients.consultations.show',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $episode->paciente_public_id,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultation->public_id,
            ],
            $request
        ));
    }
}
