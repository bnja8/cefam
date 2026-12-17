<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\PatientBirthDate;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Services\Patients\PatientFileService;
use App\Services\Patients\PatientIntakePrefillService;
use App\Services\Patients\PatientIntakeWriteService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PatientIntakeController extends Controller
{
    private const SEX_OPTIONS = [
        'FEMENINO' => 'Femenino',
        'MASCULINO' => 'Masculino',
        'INTERSEXUAL' => 'Intersexual',
        'NO_INFORMADO' => 'No informado',
    ];

    private const INSURANCE_OPTIONS = [
        'FONASA' => 'FONASA',
        'ISAPRE' => 'ISAPRE',
        'DIPRECA' => 'DIPRECA',
        'CAPREDENA' => 'CAPREDENA',
        'PARTICULAR' => 'Particular',
        'OTRA' => 'Otra',
        'SIN_PREVISION' => 'Sin previsión',
        'NO_INFORMADA' => 'No informada',
    ];

    public function start(
        Request $request,
        SedeContext $sedeContext,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory,
        PatientIntakePrefillService $intakePrefill
    ): View|RedirectResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $user = $request->user();
        $sedeId = $user instanceof Usuario ? $sedeContext->currentSedeId($user) : null;
        if ($sedeId === null && $user instanceof Usuario && $user->isSystemAdmin()) {
            return redirect()->route('sedes.index')->with(
                'status',
                'Selecciona una sede de trabajo antes de registrar un ingreso de paciente.'
            );
        }
        $sedeId = $sedeContext->writeSedeId();
        $sede = DB::table('sedes')->where('sede_id', $sedeId)->first(['sede_id', 'nombre']);
        abort_unless($sede, 404);

        $initialPrefill = null;
        $oldPatientPublicId = old('patient_public_id');
        if (is_string($oldPatientPublicId)
            && Str::isUuid($oldPatientPublicId)
            && DB::table('pacientes')->where('public_id', $oldPatientPublicId)->where('activo', true)->exists()) {
            $initialPrefill = $intakePrefill->intakePrefillData($request, $oldPatientPublicId, $recordAccess, $clinicalHistory);
        }

        return view('patients.intakes.start', [
            'sede' => $sede,
            'initialPrefill' => $initialPrefill,
            'canCreatePatients' => $user instanceof Usuario && $user->hasPermission('patients.create'),
            'sexOptions' => self::SEX_OPTIONS,
            'insuranceOptions' => self::INSURANCE_OPTIONS,
            'communeSuggestions' => DB::table('ciudades')->orderBy('nombre')->distinct()->pluck('nombre')
                ->merge(DB::table('pacientes')->whereNotNull('comuna')->where('comuna', '<>', '')->distinct()->pluck('comuna'))
                ->map(static fn ($name): string => trim((string) $name))
                ->filter()->unique()->sort(SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'canManageBackgrounds' => $user instanceof Usuario && $user->hasPermission('patients.backgrounds.manage'),
            'canViewClinical' => $user instanceof Usuario && $user->hasPermission('patients.clinical.view'),
            'backgroundQuestions' => $initialPrefill
                ? $initialPrefill['background_questions']
                : $intakePrefill->buildBackgroundQuestions(null, ''),
            'attentionTypes' => PatientIntakeWriteService::ATTENTION_TYPES,
        ]);
    }

    public function prefill(
        Request $request,
        string $patientPublicId,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory,
        PatientIntakePrefillService $intakePrefill,
        AuditLogger $audit
    ): JsonResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');

        return response()->json($intakePrefill->intakePrefillData($request, $patientPublicId, $recordAccess, $clinicalHistory));
    }

    public function lookupByRut(Request $request, RecordAccessService $recordAccess, AuditLogger $audit): JsonResponse
    {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $request->merge(['rut' => Rut::limpiarRut((string) $request->query('rut', ''))]);
        $data = $request->validate([
            'rut' => [
                'required', 'string', 'max:9', 'regex:/^\\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
            ],
        ]);
        $patients = DB::table('pacientes')
            ->whereRaw(
                "REPLACE(REPLACE(REPLACE(UPPER(pacientes.rut), '.', ''), '-', ''), ' ', '') = ?",
                [$data['rut']]
            )
            ->limit(2)
            ->get(['public_id', 'activo']);
        if ($patients->count() > 1) {
            return response()->json(['status' => 'ambiguous']);
        }
        $patient = $patients->first();
        if (! $patient) {
            return response()->json([
                'status' => 'not_found',
                'can_create' => $request->user()?->hasPermission('patients.create') ?? false,
            ]);
        }

        if (! $patient->activo) {
            return response()->json(['status' => 'inactive']);
        }

        return response()->json([
            'status' => 'found',
            'prefill_url' => $recordAccess->signedRoute(
                'patients.intakes.prefill',
                'pacientes',
                $patient->public_id,
                ['patientPublicId' => $patient->public_id],
                $request
            ),
        ]);
    }

    public function create(
        Request $request,
        string $patientPublicId,
        SedeContext $sedeContext,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory,
        PatientIntakePrefillService $intakePrefill,
        AuditLogger $audit
    ): View|RedirectResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('pacientes.public_id', $patientPublicId)
            ->where('pacientes.activo', true)
            ->select([
                'pacientes.*',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'personas.telefono',
            ])
            ->first();
        abort_unless($patient, 404);

        $user = $request->user();
        $sedeId = $user instanceof Usuario ? $sedeContext->currentSedeId($user) : null;
        if ($sedeId === null && $user instanceof Usuario && $user->isSystemAdmin()) {
            return redirect()->route('sedes.index')->with(
                'status',
                'Selecciona una sede de trabajo antes de registrar un ingreso de paciente.'
            );
        }
        $sedeId = $sedeContext->writeSedeId();
        $sede = DB::table('sedes')->where('sede_id', $sedeId)->first(['sede_id', 'nombre', 'region_id']);
        abort_unless($sede, 404);
        $scope = $user instanceof Usuario
            ? $clinicalHistory->scopeForPatient($user, (string) $patient->rut)
            : ['active_sede_id' => null, 'can_view_clinical' => false];
        $canViewClinical = $scope['can_view_clinical'];
        $canManageBackgrounds = $user instanceof Usuario
            && $scope['active_sede_id'] !== null
            && $user->hasPermission('patients.backgrounds.manage');
        $fichaId = $patientFiles->ensureForPatient((string) $patient->rut);
        $fichaPublicId = DB::table('fichas_pacientes')->where('ficha_id', $fichaId)->value('public_id');
        abort_unless(is_string($fichaPublicId) && $fichaPublicId !== '', 404);

        $background = ($canViewClinical || $canManageBackgrounds)
            ? DB::table('antecedentes_pacientes')
                ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
                ->where('ingresos_pacientes.paciente_rut', $patient->rut)
                ->where('ingresos_pacientes.sede_id', $sedeId)
                ->orderByDesc('antecedentes_pacientes.antecedente_id')
                ->select('antecedentes_pacientes.*')
                ->first()
            : null;
        $programs = ($canViewClinical || $canManageBackgrounds)
            ? $intakePrefill->activeProgramsForPatient((string) $patient->rut, $sedeId)
            : collect();
        $activeProgramNames = $programs->pluck('nombre')->filter()->unique()->implode(', ');
        $backgroundQuestions = $intakePrefill->buildBackgroundQuestions($background, $activeProgramNames);

        return view('patients.intakes.create', [
            'patient' => $patient,
            'fileUrl' => $recordAccess->signedRoute(
                'patients.file',
                'fichas',
                $fichaPublicId,
                ['fichaPublicId' => $fichaPublicId],
                $request
            ),
            'storeUrl' => $recordAccess->signedRoute(
                'patients.intakes.store',
                'pacientes',
                $patient->public_id,
                ['patientPublicId' => $patient->public_id],
                $request
            ),
            'sede' => $sede,
            'background' => $background,
            'backgroundQuestions' => $backgroundQuestions,
            'programs' => $programs,
            'canManageBackgrounds' => $canManageBackgrounds,
            'canViewClinical' => $canViewClinical,
            'attentionTypes' => PatientIntakeWriteService::ATTENTION_TYPES,
        ]);
    }

    public function store(
        Request $request,
        string $patientPublicId,
        SedeContext $sedeContext,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        PatientIntakePrefillService $intakePrefill,
        PatientIntakeWriteService $intakeWriter,
        AuditLogger $audit,
        \App\Services\People\PersonaService $personas
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->first();
        abort_unless($patient, 404);
        $sedeId = $sedeContext->writeSedeId();
        $user = $request->user();
        $canManageBackgrounds = $user instanceof Usuario && $user->hasPermission('patients.backgrounds.manage');
        $payload = $intakeWriter->validatedIntakePayload(
            $request,
            $canManageBackgrounds,
            (string) $patient->rut,
            $sedeId,
            $intakePrefill
        );
        $result = $intakeWriter->persistIntake($payload, $patient, $sedeId, $canManageBackgrounds, $audit, $personas);

        return $this->finishIntakeResponse($request, $result, $user, $patientFiles, $recordAccess);
    }

    public function storeNew(
        Request $request,
        SedeContext $sedeContext,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        PatientIntakePrefillService $intakePrefill,
        PatientIntakeWriteService $intakeWriter,
        AuditLogger $audit,
        \App\Services\People\PersonaService $personas
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $this->authorizePermission('patients.create', $audit, 'pacientes');

        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
        ]);
        $patientData = $request->validate([
            'rut' => [
                'required', 'string', 'max:9', 'regex:/^\\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('pacientes', 'rut'),
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'fecha_nacimiento' => ['required', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\\+56 9 \\d{8}$/'],
            'direccion' => ['nullable', 'string', 'max:180'],
            'comuna' => ['nullable', 'string', 'max:100'],
            'sexo_registral' => ['nullable', Rule::in(array_keys(self::SEX_OPTIONS))],
            'prevision' => ['nullable', Rule::in(array_keys(self::INSURANCE_OPTIONS))],
        ]);

        $user = $request->user();
        $canManageBackgrounds = $user instanceof Usuario && $user->hasPermission('patients.backgrounds.manage');
        $sedeId = $sedeContext->writeSedeId();
        $payload = $intakeWriter->validatedIntakePayload(
            $request,
            $canManageBackgrounds,
            $patientData['rut'],
            $sedeId,
            $intakePrefill,
            true
        );
        $result = $intakeWriter->persistIntake(
            $payload,
            null,
            $sedeId,
            $canManageBackgrounds,
            $audit,
            $personas,
            $patientData,
            $patientFiles
        );

        return $this->finishIntakeResponse($request, $result, $user, $patientFiles, $recordAccess);
    }

    private function finishIntakeResponse(
        Request $request,
        array $result,
        mixed $user,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse {
        $intakeId = $result['intake_id'];
        $patient = $result['patient'];

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Ingreso de paciente registrado correctamente.',
                'data' => DB::table('ingresos_pacientes')->where('ingreso_id', $intakeId)->first([
                    'public_id', 'numero_ingreso', 'estado', 'fecha_hora_ingreso',
                ]),
            ], 201);
        }

        $fichaId = $patientFiles->ensureForPatient((string) $patient->rut);
        $fichaPublicId = DB::table('fichas_pacientes')->where('ficha_id', $fichaId)->value('public_id');
        abort_unless(is_string($fichaPublicId) && $fichaPublicId !== '', 404);

        $intakeState = DB::table('ingresos_pacientes')->where('ingreso_id', $intakeId)->value('estado');
        if ($user instanceof Usuario
            && $user->hasPermission('patients.assessments.evaluate')
            && in_array($intakeState, ['REGISTRADO', 'EN_EVALUACION'], true)) {
            return redirect()->route('patients.queue.index')->with('status', 'Ingreso agregado a la lista de atención.');
        }

        return redirect()->to($recordAccess->signedRoute(
            'patients.file',
            'fichas',
            $fichaPublicId,
            ['fichaPublicId' => $fichaPublicId],
            $request
        ))->with('status', 'Ingreso registrado y agregado al historial de la ficha.');
    }

    public function updateState(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $data = $request->validate([
            'estado' => ['required', Rule::in(['DERIVADO', 'ATENDIDO'])],
        ]);
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->first(['rut']);
        abort_unless($patient, 404);
        $intake = DB::table('ingresos_pacientes')
            ->where('paciente_rut', $patient->rut)
            ->where('public_id', $intakePublicId)
            ->first(['ingreso_id', 'estado', 'sede_id']);
        abort_unless($intake, 404);
        $activeSedeId = $sedeContext->writeSedeId();
        abort_unless((int) $intake->sede_id === $activeSedeId, 404);

        $transitions = [
            'REGISTRADO' => [],
            'EN_EVALUACION' => [],
        ];
        if (! in_array($data['estado'], $transitions[$intake->estado] ?? [], true)) {
            throw ValidationException::withMessages(['estado' => 'El estado del ingreso ya no admite ese cambio.']);
        }

        DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
            'estado' => $data['estado'],
            'updated_at' => now(),
        ]);
        $audit->record('CAMBIO_ESTADO_INGRESO_PACIENTE', 'ingresos_pacientes', $intake->ingreso_id, 'EXITOSO', [
            'estado_anterior' => $intake->estado,
            'estado_nuevo' => $data['estado'],
            'sede_id' => $activeSedeId,
        ]);

        return $request->expectsJson()
            ? response()->json(['message' => 'Estado del ingreso actualizado.', 'data' => ['estado' => $data['estado']]])
            : back()->with('status', 'Estado del ingreso actualizado.');
    }
}
