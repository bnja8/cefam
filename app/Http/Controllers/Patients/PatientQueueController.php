<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PatientQueueController extends Controller
{
    private const PRIORITIES = [
        'INMEDIATA' => 'Atención inmediata',
        'PRIORITARIA' => 'Atención prioritaria',
        'HABITUAL' => 'Atención habitual',
    ];

    public function index(
        Request $request,
        SedeContext $sedeContext,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): View|RedirectResponse {
        $this->authorizePermission('patients.assessments.evaluate', $audit, 'ingresos_pacientes');
        $user = $request->user();
        $sedeId = $user instanceof Usuario ? $sedeContext->currentSedeId($user) : null;
        if ($sedeId === null && $user instanceof Usuario && $user->isSystemAdmin()) {
            return redirect()->route('sedes.index')->with(
                'status',
                'Selecciona una sede para ver su lista de atención.'
            );
        }
        $sedeId = $sedeContext->writeSedeId();
        $sede = DB::table('sedes')->where('sede_id', $sedeId)->first(['sede_id', 'nombre']);
        abort_unless($sede, 404);
        $requestedListing = $request->header('X-Pagination-Listing');
        $isFullPage = ! is_string($requestedListing) || $requestedListing === '';

        // Restringe el resumen de evaluaciones a ingresos de esta sede y a estados que aparecen en estas bandejas.
        $latestAssessment = DB::table('evaluaciones_iniciales')
            ->join('ingresos_pacientes as assessment_intakes', 'assessment_intakes.ingreso_id', '=', 'evaluaciones_iniciales.ingreso_id')
            ->where('assessment_intakes.sede_id', $sedeId)
            ->whereIn('assessment_intakes.estado', ['REGISTRADO', 'EN_EVALUACION'])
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
        $currentUserId = (string) $user?->getAuthIdentifier();
        $intakesQuery = DB::table('ingresos_pacientes')
            ->join('pacientes', 'pacientes.rut', '=', 'ingresos_pacientes.paciente_rut')
            ->leftJoinSub($latestAssessment, 'latest_assessment', function ($join): void {
                $join->on('latest_assessment.ingreso_id', '=', 'ingresos_pacientes.ingreso_id');
            })
            ->leftJoin('evaluaciones_iniciales', 'evaluaciones_iniciales.evaluacion_id', '=', 'latest_assessment.latest_evaluacion_id')
            ->leftJoin('usuarios as atendedor', 'atendedor.rut', '=', 'ingresos_pacientes.atendido_por_rut')
            ->where('ingresos_pacientes.sede_id', $sedeId)
            ->where('ingresos_pacientes.estado', 'REGISTRADO')
            ->orderByRaw("CASE WHEN evaluaciones_iniciales.evaluacion_id IS NULL OR evaluaciones_iniciales.prioridad_atencion IS NULL THEN 0 WHEN evaluaciones_iniciales.prioridad_atencion = 'INMEDIATA' THEN 1 WHEN evaluaciones_iniciales.prioridad_atencion = 'PRIORITARIA' THEN 2 ELSE 3 END")
            ->orderBy('ingresos_pacientes.fecha_hora_ingreso')
            ->orderBy('ingresos_pacientes.ingreso_id');
        $intakeColumns = [
            'ingresos_pacientes.ingreso_id',
            'ingresos_pacientes.public_id as ingreso_public_id',
            'ingresos_pacientes.numero_ingreso',
            'ingresos_pacientes.estado',
            'ingresos_pacientes.tipo_atencion',
            'ingresos_pacientes.motivo_consulta',
            'ingresos_pacientes.sintomas_principales',
            'ingresos_pacientes.fecha_hora_ingreso',
            'ingresos_pacientes.atendido_por_rut',
            'ingresos_pacientes.inicio_atencion_en',
            'evaluaciones_iniciales.prioridad_atencion',
            'ingresos_pacientes.atencion_preferente_estado',
            'pacientes.rut as paciente_rut',
            'pacientes.public_id as paciente_public_id',
            PersonName::expression('pacientes', 'paciente_nombre'),
            PersonName::expression('atendedor', 'atendedor_nombre'),
        ];

        // Cada bandeja trae como máximo 15 filas; usar nombres distintos permite paginarlas sin interferencias.
        $waiting = ($isFullPage || $requestedListing === 'patients.queue.index.pendientes_page')
            ? (clone $intakesQuery)
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('pendientes_page'), $intakeColumns, 'pendientes_page')
            ->withQueryString()
            : null;

        foreach (array_filter([$waiting]) as $intakePage) {
            $intakePage->getCollection()->each(function ($intake) use ($request, $recordAccess): void {
                $intake->prioridad_label = self::PRIORITIES[$intake->prioridad_atencion] ?? 'Sin clasificar';
                $intake->select_url = $intake->estado === 'REGISTRADO'
                    && $intake->atendido_por_rut === null
                    ? $recordAccess->signedRoute(
                        'patients.queue.select',
                        'ingresos_pacientes',
                        $intake->ingreso_public_id,
                        ['intakePublicId' => $intake->ingreso_public_id],
                        $request
                    )
                    : null;
                $intake->state_url = auth()->user()?->hasPermission('patients.clinical.view')
                    ? $recordAccess->signedRoute(
                        'patients.intakes.document',
                        'ingresos_pacientes',
                        $intake->ingreso_public_id,
                        ['patientPublicId' => $intake->paciente_public_id, 'intakePublicId' => $intake->ingreso_public_id],
                        $request
                    )
                    : null;
            });
        }

        $latestCompletedAssessment = $isFullPage ? DB::table('evaluaciones_iniciales')
            ->join('ingresos_pacientes as completed_intakes', 'completed_intakes.ingreso_id', '=', 'evaluaciones_iniciales.ingreso_id')
            ->where('completed_intakes.sede_id', $sedeId)
            ->where('completed_intakes.estado', '<>', 'EN_EVALUACION')
            ->select('evaluaciones_iniciales.ingreso_id')
            ->selectRaw('MAX(evaluaciones_iniciales.evaluacion_id) as latest_evaluacion_id')
            ->groupBy('evaluaciones_iniciales.ingreso_id') : null;
        $completedToday = $latestCompletedAssessment ? DB::table('ingresos_pacientes')
            ->joinSub($latestCompletedAssessment, 'latest_assessment', function ($join): void {
                $join->on('latest_assessment.ingreso_id', '=', 'ingresos_pacientes.ingreso_id');
            })
            ->join('evaluaciones_iniciales', 'evaluaciones_iniciales.evaluacion_id', '=', 'latest_assessment.latest_evaluacion_id')
            ->where('ingresos_pacientes.sede_id', $sedeId)
            ->where('ingresos_pacientes.estado', '<>', 'EN_EVALUACION')
            ->whereDate('evaluaciones_iniciales.fecha_hora_evaluacion', today()->toDateString())
            ->where(function ($query): void {
                $query->whereIn('evaluaciones_iniciales.prioridad_atencion', ['INMEDIATA', 'PRIORITARIA', 'HABITUAL'])
                    ->orWhere('evaluaciones_iniciales.derivacion_externa', true);
            })
            ->count(DB::raw('DISTINCT ingresos_pacientes.ingreso_id')) : 0;

        return view('patients.queue.index', [
            'canViewFollowUps' => $user->hasRoutePermissions('patients.followups.index'),
            'sede' => $sede,
            'partialListingId' => $isFullPage ? null : $requestedListing,
            'waiting' => $waiting,
            'completedToday' => $completedToday,
        ]);
    }

    public function select(
        Request $request,
        string $intakePublicId,
        SedeContext $sedeContext,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.assessments.evaluate', $audit, 'ingresos_pacientes');
        $sedeId = $sedeContext->writeSedeId();
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);

        $patientRut = DB::transaction(function () use ($intakePublicId, $sedeId, $user, $audit): ?string {
            $intake = DB::table('ingresos_pacientes')
                ->where('public_id', $intakePublicId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['ingreso_id', 'paciente_rut', 'estado', 'atendido_por_rut']);
            abort_unless($intake, 404);

            if ($intake->estado === 'EN_EVALUACION' && (string) $intake->atendido_por_rut === (string) $user->getAuthIdentifier()) {
                return (string) $intake->paciente_rut;
            }

            if (! in_array($intake->estado, ['REGISTRADO', 'EN_EVALUACION'], true) || $intake->atendido_por_rut !== null) {
                return null;
            }

            $now = now();
            DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
                'estado' => 'EN_EVALUACION',
                'atendido_por_rut' => (string) $user->getAuthIdentifier(),
                'inicio_atencion_en' => $now,
                'updated_at' => $now,
            ]);
            $audit->record('SELECCION_PACIENTE_LISTA_ATENCION', 'ingresos_pacientes', $intake->ingreso_id, 'EXITOSO', [
                'sede_id' => $sedeId,
            ]);

            return (string) $intake->paciente_rut;
        });

        if ($patientRut === null) {
            return redirect()->route('patients.queue.index')->with(
                'status',
                'Este paciente ya fue seleccionado o su ingreso dejó de estar disponible. Actualiza la lista.'
            );
        }

        $patientFiles->ensureForPatient($patientRut);
        $patientPublicId = DB::table('pacientes')->where('rut', $patientRut)->value('public_id');
        abort_unless(is_string($patientPublicId) && $patientPublicId !== '', 404);

        return redirect()->to($recordAccess->signedRoute(
            'patients.assessments.create',
            'ingresos_pacientes',
            $intakePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $intakePublicId],
            $request
        ))->with('status', 'Ingreso abierto para registrar la evaluación del episodio.');
    }
}
