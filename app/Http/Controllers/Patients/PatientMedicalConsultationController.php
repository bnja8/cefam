<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Actions\Patients\SaveMedicalConsultationAction;
use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PatientMedicalConsultationController extends Controller
{
    private const OUTCOMES = [
        'ALTA' => 'Alta',
        'SEGUIMIENTO' => 'Seguimiento',
        'DERIVACION' => 'Derivación a otra sede',
    ];

    public function show(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();
        $professional = $professionals->forAttendingUser($user, $sedeId);

        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('pacientes.public_id', $patientPublicId)
            ->where('pacientes.activo', true)
            ->first([
                'pacientes.rut',
                'pacientes.public_id',
                PersonName::expression('pacientes', 'nombre_completo'),
                'personas.fecha_nacimiento',
                'pacientes.sexo_registral',
            ]);
        abort_unless($patient, 404);

        $intake = DB::table('ingresos_pacientes')
            ->where('public_id', $intakePublicId)
            ->where('paciente_rut', $patient->rut)
            ->where('sede_id', $sedeId)
            ->where('estado', 'EN_CONSULTA')
            ->where('atendido_por_rut', $userId)
            ->first();
        abort_unless($intake, 404);

        $consultation = DB::table('consultas_medicas')
            ->where('public_id', $consultationPublicId)
            ->where('ingreso_id', $intake->ingreso_id)
            ->when(
                $professional !== null,
                fn ($query) => $query->where('profesional_rut', $professional->rut),
                fn ($query) => $query->whereNull('profesional_rut')
            )
            ->where('usuario_rut', $userId)
            ->where('estado', 'BORRADOR')
            ->first();
        abort_unless($consultation, 404);

        $assessments = DB::table('evaluaciones_iniciales')
            ->join('usuarios as evaluator', 'evaluator.rut', '=', 'evaluaciones_iniciales.registrado_por_rut')
            ->where('evaluaciones_iniciales.ingreso_id', $intake->ingreso_id)
            ->orderByDesc('evaluaciones_iniciales.evaluacion_id')
            ->limit(5)
            ->get([
                'evaluaciones_iniciales.*',
                PersonName::expression('evaluator', 'evaluador_nombre'),
            ]);
        $previousConsultations = DB::table('consultas_medicas')
            ->leftJoin('personal_salud as clinician', 'clinician.rut', '=', 'consultas_medicas.profesional_rut')
            ->where('consultas_medicas.ingreso_id', $intake->ingreso_id)
            ->where('consultas_medicas.estado', 'FINALIZADA')
            ->orderByDesc('consultas_medicas.consulta_id')
            ->limit(5)
            ->get([
                'consultas_medicas.anamnesis',
                'consultas_medicas.examen_fisico',
                'consultas_medicas.diagnostico',
                'consultas_medicas.plan',
                'consultas_medicas.resultado',
                'consultas_medicas.fecha_seguimiento',
                'consultas_medicas.fecha_hora_inicio',
                PersonName::expression('clinician', 'profesional_nombre'),
            ]);
        $historyScope = $clinicalHistory->scopeForPatient($user, (string) $patient->rut);
        $background = DB::table('antecedentes_pacientes')
            ->join('ingresos_pacientes as background_intake', 'background_intake.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
            ->join('sedes', 'sedes.sede_id', '=', 'background_intake.sede_id')
            ->join('usuarios as background_registrador', 'background_registrador.rut', '=', 'antecedentes_pacientes.registrado_por_rut')
            ->where('background_intake.paciente_rut', $patient->rut)
            ->whereIn('background_intake.sede_id', $historyScope['clinical_site_ids'])
            ->orderByDesc('antecedente_id')
            ->first([
                'antecedentes_pacientes.antecedente_id',
                'background_intake.sede_id',
                'sedes.nombre as sede_nombre',
                'antecedentes_pacientes.created_at',
                PersonName::expression('background_registrador', 'registrado_por'),
                'enfermedades_cronicas',
                'alergias',
                'medicamentos_habituales',
                'antecedentes_quirurgicos',
                'discapacidad_dependencia',
                'medicamentos_ges',
            ]);
        if ($background
            && $historyScope['can_view_inter_site']
            && (int) $background->sede_id !== $historyScope['active_sede_id']) {
            $audit->record('CONSULTA_HISTORIAL_CLINICO_INTERSEDE', 'antecedentes_pacientes', (int) $background->antecedente_id, 'EXITOSO', [
                'sede_contexto_id' => $historyScope['active_sede_id'],
                'sede_origen_id' => (int) $background->sede_id,
                'contexto_ingreso_id' => $historyScope['context_intake_id'],
            ]);
        }
        $regionId = DB::table('sedes')->where('sede_id', $sedeId)->value('region_id');
        $referralSites = $regionId === null
            ? collect()
            : DB::table('sedes')
                ->where('activa', true)
                ->where('region_id', $regionId)
                ->where('sede_id', '<>', $sedeId)
                ->orderBy('nombre')
                ->get(['sede_id', 'nombre']);
        $prescriptions = DB::table('recetas')
            ->where('consulta_id', $consultation->consulta_id)
            ->orderByDesc('fecha_registro')
            ->orderByDesc('receta_id')
            ->get([
                'receta_id',
                'public_id',
                'numero_receta',
                'fecha_emision',
                'fecha_vencimiento',
                'tipo_receta',
                'estado',
            ]);
        if ($user->hasPermission('recipes.print')) {
            $prescriptions->each(function ($prescription) use ($recordAccess, $request): void {
                if (is_string($prescription->public_id) && $prescription->public_id !== '') {
                    $prescription->print_url = $recordAccess->signedRoute(
                        'recipes.print',
                        'recetas',
                        $prescription->public_id,
                        ['prescriptionPublicId' => $prescription->public_id],
                        $request
                    );
                }
            });
        }
        $prescriptionDetails = DB::table('receta_detalle')
            ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
            ->whereIn('receta_detalle.receta_id', $prescriptions->pluck('receta_id'))
            ->orderBy('productos.nombre')
            ->get([
                'receta_detalle.receta_id',
                'productos.nombre as producto',
                'receta_detalle.cantidad_indicada',
                'receta_detalle.dosis',
                'receta_detalle.frecuencia',
            ])->groupBy('receta_id');
        $canEnrollProgram = $user->hasPermission('programs.enroll');
        $enrollmentPrograms = $canEnrollProgram
            ? DB::table('programas_salud')
                ->where('sede_id', $sedeId)
                ->where('activo', true)
                ->whereNotNull('fecha_inicio')
                ->whereNotNull('fecha_termino')
                ->whereDate('fecha_termino', '>=', now()->toDateString())
                ->orderBy('nombre')
                ->get(['public_id', 'nombre', 'fecha_inicio', 'fecha_termino'])
            : collect();

        return view('patients.consultations.show', [
            'patient' => $patient,
            'intake' => $intake,
            'consultation' => $consultation,
            'professional' => $professional,
            'assessments' => $assessments,
            'previousConsultations' => $previousConsultations,
            'prescriptions' => $prescriptions,
            'prescriptionDetails' => $prescriptionDetails,
            'background' => $background,
            'referralSites' => $referralSites,
            'canEnrollProgram' => $canEnrollProgram,
            'enrollmentPrograms' => $enrollmentPrograms,
            'programEnrollmentUrl' => $canEnrollProgram
                ? $recordAccess->signedRoute(
                    'patients.consultations.programs.enroll',
                    'ingresos_pacientes',
                    $intakePublicId,
                    [
                        'patientPublicId' => $patientPublicId,
                        'intakePublicId' => $intakePublicId,
                        'consultationPublicId' => $consultationPublicId,
                    ],
                    $request
                )
                : null,
            'programOptionsUrlTemplate' => route('api.v1.programs.enrollment-options', [
                'programPublicId' => '__PROGRAM__',
            ]),
            'outcomes' => self::OUTCOMES,
            'canCreateTreatment' => $user->hasPermission('recipes.create'),
            'prescriptionUrl' => $user->hasPermission('recipes.create')
                ? $recordAccess->signedRoute(
                    'recipes.consultation.create',
                    'ingresos_pacientes',
                    $intakePublicId,
                    [
                        'patientPublicId' => $patientPublicId,
                        'intakePublicId' => $intakePublicId,
                        'consultationPublicId' => $consultationPublicId,
                    ],
                    $request
                )
                : null,
            'storeUrl' => $recordAccess->signedRoute(
                'patients.consultations.store',
                'ingresos_pacientes',
                $intakePublicId,
                [
                    'patientPublicId' => $patientPublicId,
                    'intakePublicId' => $intakePublicId,
                    'consultationPublicId' => $consultationPublicId,
                ],
                $request
            ),
        ]);
    }

    public function store(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        SaveMedicalConsultationAction $saveConsultation,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.consultations.attend', $audit, 'consultas_medicas');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();
        $professional = $professionals->forAttendingUser($user, $sedeId);

        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->first(['rut']);
        abort_unless($patient, 404);
        $intakeId = DB::table('ingresos_pacientes')
            ->where('public_id', $intakePublicId)
            ->where('paciente_rut', $patient->rut)
            ->where('sede_id', $sedeId)
            ->value('ingreso_id');
        abort_unless($intakeId !== null, 404);

        $consultation = DB::table('consultas_medicas')
            ->where('public_id', $consultationPublicId)
            ->where('ingreso_id', $intakeId)
            ->when(
                $professional !== null,
                fn ($query) => $query->where('profesional_rut', $professional->rut),
                fn ($query) => $query->whereNull('profesional_rut')
            )
            ->where('usuario_rut', $userId)
            ->first(['consulta_id', 'estado']);
        abort_unless($consultation, 404);

        if ($consultation->estado === 'FINALIZADA') {
            return redirect()->route('patients.consultations.queue')
                ->with('status', 'Esta consulta ya fue finalizada; no se registró un envío duplicado.');
        }

        $data = $request->validate([
            'accion' => ['required', Rule::in(['BORRADOR', 'FINALIZAR'])],
            'anamnesis' => ['nullable', 'string', 'max:10000'],
            'examen_fisico' => ['nullable', 'string', 'max:10000'],
            'diagnostico' => ['nullable', 'string', 'max:5000'],
            'plan' => ['nullable', 'string', 'max:10000'],
            'resultado' => ['nullable', Rule::in(array_keys(self::OUTCOMES))],
            'fecha_seguimiento' => ['nullable', 'bail', new FourDigitDate()],
            'sede_derivacion_id' => ['nullable', 'integer'],
        ]);
        if ($data['accion'] === 'FINALIZAR') {
            $request->validate([
                'diagnostico' => ['required', 'string', 'max:5000'],
                'plan' => ['required', 'string', 'max:10000'],
                'resultado' => ['required', Rule::in(array_keys(self::OUTCOMES))],
            ]);
            if (($data['resultado'] ?? null) === 'SEGUIMIENTO') {
                $request->validate([
                    'fecha_seguimiento' => ['required', 'bail', new FourDigitDate(), 'after_or_equal:today'],
                ]);
            }
        }

        $regionId = DB::table('sedes')->where('sede_id', $sedeId)->value('region_id');
        if ($data['accion'] === 'FINALIZAR' && ($data['resultado'] ?? null) === 'DERIVACION') {
            $request->validate([
                'sede_derivacion_id' => [
                    'required',
                    'integer',
                    Rule::exists('sedes', 'sede_id')->where(fn ($query) => $query
                        ->where('activa', true)
                        ->where('region_id', $regionId ?? 0)
                        ->where('sede_id', '<>', $sedeId)),
                ],
            ]);
        }

        $saved = $saveConsultation->execute(
            $data,
            (int) $intakeId,
            (int) $consultation->consulta_id,
            $sedeId,
            $userId,
            $regionId === null ? null : (int) $regionId,
            $audit
        );
        if (! $saved) {
            return redirect()->route('patients.consultations.queue')
                ->with('status', 'Esta consulta ya fue finalizada; no se registró un envío duplicado.');
        }

        if ($data['accion'] === 'FINALIZAR') {
            return redirect()->route('patients.consultations.queue')
                ->with('status', 'Consulta finalizada y episodio derivado a su siguiente estado.');
        }

        return redirect()->to($recordAccess->signedRoute(
            'patients.consultations.show',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            $request
        ))->with('status', 'Borrador de consulta guardado.');
    }
}
