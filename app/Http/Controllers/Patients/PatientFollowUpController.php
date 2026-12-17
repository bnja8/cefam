<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class PatientFollowUpController extends Controller
{
    public function index(
        Request $request,
        SedeContext $sedeContext,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $sedeId = $sedeContext->writeSedeId();
        $followUpColumns = [
            'consultas_medicas.consulta_id',
            'consultas_medicas.public_id as consulta_public_id',
            'consultas_medicas.fecha_seguimiento',
            'consultas_medicas.diagnostico',
            'consultas_medicas.plan',
            'ingresos_pacientes.public_id as ingreso_public_id',
            'ingresos_pacientes.numero_ingreso',
            'pacientes.public_id as paciente_public_id',
            'pacientes.rut as paciente_rut',
            PersonName::expression('pacientes', 'paciente_nombre'),
            PersonName::expression('clinician', 'profesional_nombre'),
            PersonName::expression('assigned_user', 'responsable_nombre'),
        ];
        $dueFollowUps = $this->dueFollowUps($sedeId);
        $todayCount = (clone $dueFollowUps)
            ->whereDate('consultas_medicas.fecha_seguimiento', today()->toDateString())
            ->count();
        // Limita las filas descargadas a una página; el nombre propio conserva el paginador al navegar.
        $followUps = $dueFollowUps
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('seguimientos_page'), $followUpColumns, 'seguimientos_page')
            ->withQueryString();
        $followUps->getCollection()->each(function ($followUp) use ($recordAccess, $request): void {
            $followUp->responsable_nombre = $followUp->profesional_nombre ?: $followUp->responsable_nombre;
            $followUp->create_url = $recordAccess->signedRoute(
                'patients.followups.create',
                'ingresos_pacientes',
                $followUp->ingreso_public_id,
                [
                    'intakePublicId' => $followUp->ingreso_public_id,
                    'consultationPublicId' => $followUp->consulta_public_id,
                ],
                $request
            );
        });

        return view('patients.followups.index', [
            'canViewQueue' => $request->user()->hasRoutePermissions('patients.queue.index'),
            'followUps' => $followUps,
            'todayCount' => $todayCount,
        ]);
    }

    public function create(
        Request $request,
        string $intakePublicId,
        string $consultationPublicId,
        SedeContext $sedeContext,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $source = $this->dueFollowUps($sedeContext->writeSedeId())
            ->where('ingresos_pacientes.public_id', $intakePublicId)
            ->where('consultas_medicas.public_id', $consultationPublicId)
            ->first([
                'consultas_medicas.consulta_id',
                'consultas_medicas.fecha_seguimiento',
                'consultas_medicas.diagnostico',
                'consultas_medicas.plan',
                'ingresos_pacientes.numero_ingreso',
                'pacientes.rut as paciente_rut',
                PersonName::expression('pacientes', 'paciente_nombre'),
            ]);
        abort_unless($source, 404);

        return view('patients.followups.create', [
            'source' => $source,
            'storeUrl' => $recordAccess->signedRoute(
                'patients.followups.store',
                'ingresos_pacientes',
                $intakePublicId,
                [
                    'intakePublicId' => $intakePublicId,
                    'consultationPublicId' => $consultationPublicId,
                ],
                $request
            ),
        ]);
    }

    public function store(
        Request $request,
        string $intakePublicId,
        string $consultationPublicId,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $data = $request->validate([
            'motivo_consulta' => ['required', 'string', 'max:3000'],
            'sintomas_principales' => ['nullable', 'string', 'max:3000'],
            'acompanante' => ['required', 'boolean'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();

        $this->createEpisode(
            $intakePublicId,
            $consultationPublicId,
            $sedeId,
            $userId,
            $data,
            $audit
        );

        return $user->hasPermission('patients.assessments.evaluate')
            ? redirect()->route('patients.queue.index')->with('status', 'Nuevo episodio de control agregado a la cola de evaluación inicial.')
            : redirect()->route('patients.followups.index')->with('status', 'Nuevo episodio de control registrado y vinculado al seguimiento.');
    }

    private function dueFollowUps(int $sedeId)
    {
        return DB::table('consultas_medicas')
            ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'consultas_medicas.ingreso_id')
            ->join('pacientes', 'pacientes.rut', '=', 'ingresos_pacientes.paciente_rut')
            ->leftJoin('personal_salud as clinician', 'clinician.rut', '=', 'consultas_medicas.profesional_rut')
            ->leftJoin('usuarios as assigned_user', 'assigned_user.rut', '=', 'consultas_medicas.usuario_rut')
            ->where('ingresos_pacientes.sede_id', $sedeId)
            ->where('ingresos_pacientes.estado', 'EN_SEGUIMIENTO')
            ->where('consultas_medicas.estado', 'FINALIZADA')
            ->where('consultas_medicas.resultado', 'SEGUIMIENTO')
            ->whereNotNull('consultas_medicas.fecha_seguimiento')
            ->whereDate('consultas_medicas.fecha_seguimiento', '<=', today()->toDateString())
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('ingresos_pacientes as follow_up_intake')
                    ->whereColumn('follow_up_intake.consulta_origen_id', 'consultas_medicas.consulta_id');
            })
            ->orderBy('consultas_medicas.fecha_seguimiento')
            ->orderBy('consultas_medicas.consulta_id');
    }

    private function createEpisode(
        string $intakePublicId,
        string $consultationPublicId,
        int $sedeId,
        string $userId,
        array $data,
        AuditLogger $audit
    ): int {
        return DB::transaction(function () use ($intakePublicId, $consultationPublicId, $sedeId, $userId, $data, $audit): int {
            $source = DB::table('consultas_medicas')
                ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'consultas_medicas.ingreso_id')
                ->where('ingresos_pacientes.public_id', $intakePublicId)
                ->where('ingresos_pacientes.sede_id', $sedeId)
                ->where('ingresos_pacientes.estado', 'EN_SEGUIMIENTO')
                ->where('consultas_medicas.public_id', $consultationPublicId)
                ->where('consultas_medicas.estado', 'FINALIZADA')
                ->where('consultas_medicas.resultado', 'SEGUIMIENTO')
                ->whereNotNull('consultas_medicas.fecha_seguimiento')
                ->whereDate('consultas_medicas.fecha_seguimiento', '<=', today()->toDateString())
                ->lockForUpdate()
                ->first([
                    'consultas_medicas.consulta_id',
                    'ingresos_pacientes.ingreso_id',
                    'ingresos_pacientes.paciente_rut',
                ]);
            abort_unless($source, 404);

            if (DB::table('ingresos_pacientes')->where('consulta_origen_id', $source->consulta_id)->exists()) {
                abort(409, 'Este seguimiento ya tiene un episodio de control registrado.');
            }

            $now = now();
            $episodeId = DB::table('ingresos_pacientes')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $sedeId,
                'paciente_rut' => $source->paciente_rut,
                'tipo_atencion' => 'CONTROL',
                'motivo_consulta' => trim($data['motivo_consulta']),
                'sintomas_principales' => isset($data['sintomas_principales']) ? trim($data['sintomas_principales']) : null,
                'acompanante' => (bool) $data['acompanante'],
                'estado' => 'REGISTRADO',
                'consulta_origen_id' => $source->consulta_id,
                'registrado_por_rut' => $userId,
                'fecha_hora_ingreso' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('ingresos_pacientes')->where('ingreso_id', $episodeId)->update([
                'numero_ingreso' => 'ING-'.$now->format('Ymd').'-'.str_pad((string) $episodeId, 8, '0', STR_PAD_LEFT),
            ]);

            $audit->record('REGISTRO_EPISODIO_CONTROL', 'ingresos_pacientes', $episodeId, 'EXITOSO', [
                'consulta_origen_id' => $source->consulta_id,
                'ingreso_origen_id' => $source->ingreso_id,
                'sede_id' => $sedeId,
            ]);

            return $episodeId;
        });
    }
}
