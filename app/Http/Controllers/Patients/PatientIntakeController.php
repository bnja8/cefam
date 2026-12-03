<?php

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Rules\PatientBirthDate;
use App\Rules\UniquePersonContact;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\Rut;
use Illuminate\Support\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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

    private const ATTENTION_TYPES = [
        'PRIMERA_CONSULTA' => 'Primera consulta',
        'CONTROL' => 'Control',
        'ESPONTANEA' => 'Consulta espontánea',
        'DERIVACION' => 'Derivación',
    ];

    private const BACKGROUND_PRESENCE_FIELDS = [
        'enfermedades_cronicas' => 'enfermedades_cronicas_presentes',
        'alergias' => 'alergias_presentes',
        'medicamentos_habituales' => 'medicamentos_habituales_presentes',
        'antecedentes_quirurgicos' => 'antecedentes_quirurgicos_presentes',
        'discapacidad_dependencia' => 'discapacidad_dependencia_presente',
        'medicamentos_ges' => 'medicamentos_ges_presentes',
        'programas_salud_detalle' => 'programas_salud_presentes',
    ];

    private const BACKGROUND_QUESTIONS = [
        ['field' => 'enfermedades_cronicas', 'answer' => 'enfermedades_cronicas_presentes', 'question' => '¿Tiene enfermedades crónicas?', 'detail_label' => 'Indique cuáles'],
        ['field' => 'alergias', 'answer' => 'alergias_presentes', 'question' => '¿Tiene alergias, especialmente a medicamentos?', 'detail_label' => 'Indique las alergias'],
        ['field' => 'medicamentos_habituales', 'answer' => 'medicamentos_habituales_presentes', 'question' => '¿Usa medicamentos habitualmente?', 'detail_label' => 'Indique cuáles'],
        ['field' => 'antecedentes_quirurgicos', 'answer' => 'antecedentes_quirurgicos_presentes', 'question' => '¿Tiene antecedentes quirúrgicos?', 'detail_label' => 'Indique cuáles y, si corresponde, cuándo'],
        ['field' => 'discapacidad_dependencia', 'answer' => 'discapacidad_dependencia_presente', 'question' => '¿Tiene discapacidad o dependencia?', 'detail_label' => 'Describa la discapacidad o dependencia'],
        ['field' => 'medicamentos_ges', 'answer' => 'medicamentos_ges_presentes', 'question' => '¿Tiene medicamentos asociados a tratamientos GES?', 'detail_label' => 'Indique cuáles'],
        ['field' => 'programas_salud_detalle', 'answer' => 'programas_salud_presentes', 'question' => '¿Participa en programas de salud vigentes?', 'detail_label' => 'Indique los programas vigentes'],
    ];

    public function start(
        Request $request,
        SedeContext $sedeContext,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory
    ): View|RedirectResponse
    {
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
            $initialPrefill = $this->intakePrefillData($request, $oldPatientPublicId, $recordAccess, $clinicalHistory);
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
                : $this->buildBackgroundQuestions(null, ''),
            'attentionTypes' => self::ATTENTION_TYPES,
        ]);
    }

    public function prefill(
        Request $request,
        string $patientPublicId,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): JsonResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');

        return response()->json($this->intakePrefillData($request, $patientPublicId, $recordAccess, $clinicalHistory));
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
        AuditLogger $audit
    ): View|RedirectResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->first();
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
                ->where('paciente_rut', $patient->rut)
                ->where('sede_id', $sedeId)
                ->orderByDesc('antecedente_id')
                ->first()
            : null;
        $programs = ($canViewClinical || $canManageBackgrounds)
            ? $this->activeProgramsForPatient((string) $patient->rut, $sedeId)
            : collect();
        $activeProgramNames = $programs->pluck('nombre')->filter()->unique()->implode(', ');
        $backgroundQuestions = $this->buildBackgroundQuestions($background, $activeProgramNames);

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
            'attentionTypes' => self::ATTENTION_TYPES,
        ]);
    }

    public function store(
        Request $request,
        string $patientPublicId,
        SedeContext $sedeContext,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('patients.intakes.register', $audit, 'ingresos_pacientes');
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->first();
        abort_unless($patient, 404);
        $sedeId = $sedeContext->writeSedeId();
        $user = $request->user();
        $canManageBackgrounds = $user instanceof Usuario && $user->hasPermission('patients.backgrounds.manage');
        $payload = $this->validatedIntakePayload($request, $canManageBackgrounds, (string) $patient->rut, $sedeId);
        $result = $this->persistIntake($payload, $patient, $sedeId, $canManageBackgrounds, $audit);

        return $this->finishIntakeResponse($request, $result, $user, $patientFiles, $recordAccess);
    }

    public function storeNew(
        Request $request,
        SedeContext $sedeContext,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        AuditLogger $audit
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
            'fecha_nacimiento' => ['required', 'bail', new PatientBirthDate()],
            'telefono' => ['nullable', 'string', 'regex:/^\\+56 9 \\d{8}$/', new UniquePersonContact('telefono', $request->input('rut'))],
            'direccion' => ['nullable', 'string', 'max:180'],
            'comuna' => ['nullable', 'string', 'max:100'],
            'sexo_registral' => ['nullable', Rule::in(array_keys(self::SEX_OPTIONS))],
            'prevision' => ['nullable', Rule::in(array_keys(self::INSURANCE_OPTIONS))],
        ]);

        $user = $request->user();
        $canManageBackgrounds = $user instanceof Usuario && $user->hasPermission('patients.backgrounds.manage');
        $sedeId = $sedeContext->writeSedeId();
        $payload = $this->validatedIntakePayload($request, $canManageBackgrounds, $patientData['rut'], $sedeId, true);
        $result = $this->persistIntake(
            $payload,
            null,
            $sedeId,
            $canManageBackgrounds,
            $audit,
            $patientData,
            $patientFiles
        );

        return $this->finishIntakeResponse($request, $result, $user, $patientFiles, $recordAccess);
    }

    private function validatedIntakePayload(
        Request $request,
        bool $canManageBackgrounds,
        string $patientRut,
        int $sedeId,
        bool $creatingPatient = false
    ): array {
        $symptomYear = now()->year;
        $rules = [
            'tipo_atencion' => ['required', Rule::in(array_keys(self::ATTENTION_TYPES))],
            'motivo_consulta' => ['required', 'string', 'max:3000'],
            'sintomas_principales' => ['nullable', 'string', 'max:3000'],
            'inicio_sintomas' => [
                'nullable',
                'string',
                function (string $attribute, mixed $value, \Closure $fail) use ($symptomYear): void {
                    if ($value === null || $value === '') {
                        return;
                    }

                    if (! is_string($value)
                        || ! preg_match('/^(0[1-9]|[12][0-9]|3[01])\/(0[1-9]|1[0-2])$/', $value)) {
                        $fail('Ingresa el día y mes en formato DD/MM.');

                        return;
                    }

                    [$day, $month] = array_map('intval', explode('/', $value));
                    if (! checkdate($month, $day, $symptomYear)) {
                        $fail('La fecha ingresada no es válida para el año actual.');
                    }
                },
            ],
            'acompanante' => ['required', 'boolean'],
        ];
        $clinicalFields = [
            'estado_conciencia', 'estado_movilidad', 'estado_respiratorio', 'estado_general', 'dolor',
            'intensidad_dolor', 'sangrado', 'observaciones', 'presion_sistolica', 'presion_diastolica',
            'frecuencia_cardiaca', 'frecuencia_respiratoria', 'temperatura_celsius', 'saturacion_oxigeno',
            'glicemia_capilar',
        ];
        $evaluationFields = [
            'resultado_evaluacion', 'prioridad_atencion', 'destino', 'observaciones_clinicas',
            'derivacion_externa', 'sede_derivacion_id', 'establecimiento_derivacion', 'profesional_evaluador_rut',
        ];
        $rules += array_fill_keys(array_merge($clinicalFields, $evaluationFields), ['prohibited']);

        $backgroundFields = array_merge(
            array_keys(self::BACKGROUND_PRESENCE_FIELDS),
            array_values(self::BACKGROUND_PRESENCE_FIELDS)
        );
        if (! $canManageBackgrounds) {
            $rules += array_fill_keys($backgroundFields, ['prohibited']);
        } else {
            foreach (self::BACKGROUND_PRESENCE_FIELDS as $field => $answerField) {
                $rules[$answerField] = ['required', 'boolean'];
                $rules[$field] = ['nullable', 'required_if:'.$answerField.',1', 'string', 'max:5000'];
            }
        }

        // Only the new-patient endpoint may accept demographic fields; existing records remain immutable here.
        if (! $creatingPatient) {
            $rules += array_fill_keys([
                'nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'sexo_registral',
                'direccion', 'comuna', 'telefono', 'prevision',
            ], ['prohibited']);
        }

        $data = $request->validate($rules);
        if (! empty($data['inicio_sintomas'])) {
            [$day, $month] = array_map('intval', explode('/', $data['inicio_sintomas']));
            $data['inicio_sintomas'] = sprintf('%04d-%02d-%02d', $symptomYear, $month, $day);
        }
        $backgroundData = [];
        if ($canManageBackgrounds) {
            foreach (self::BACKGROUND_PRESENCE_FIELDS as $field => $answerField) {
                $present = (bool) $data[$answerField];
                $detail = trim((string) ($data[$field] ?? ''));
                $backgroundData[$answerField] = $present;
                $backgroundData[$field] = $present && $detail !== '' ? $detail : null;
            }
        }
        $programSnapshot = $canManageBackgrounds && ($backgroundData['programas_salud_presentes'] ?? false)
            ? $this->activeProgramsForPatient($patientRut, $sedeId)
                ->map(static fn ($program): array => [
                    'nombre' => $program->nombre,
                    'sede' => $program->sede_nombre,
                    'fecha_inicio' => $program->fecha_inicio,
                    'fecha_termino' => $program->fecha_termino,
                ])->values()->all()
            : [];

        return [
            'data' => $data,
            'background_data' => $backgroundData,
            'program_snapshot' => $programSnapshot,
        ];
    }

    private function persistIntake(
        array $payload,
        ?object $patient,
        int $sedeId,
        bool $canManageBackgrounds,
        AuditLogger $audit,
        ?array $newPatientData = null,
        ?PatientFileService $patientFiles = null
    ): array {
        return DB::transaction(function () use (
            $payload,
            $patient,
            $sedeId,
            $canManageBackgrounds,
            $audit,
            $newPatientData,
            $patientFiles
        ): array {
            if ($newPatientData !== null) {
                // Repeat the unique-RUT check inside the write transaction so a concurrent registration cannot duplicate a person.
                if (DB::table('pacientes')->where('rut', $newPatientData['rut'])->exists()) {
                    throw ValidationException::withMessages(['rut' => 'Ya existe un paciente registrado con este RUT.']);
                }

                $newPatientData['public_id'] = (string) Str::uuid();
                $newPatientData['activo'] = true;
                DB::table('pacientes')->insert($newPatientData);
                $patient = (object) $newPatientData;
                $patientFiles?->ensureForPatient((string) $patient->rut);
                // auditoria.registro_id stores numeric IDs; the patient's RUT remains in details because it is a string key.
                $audit->record('CREACION', 'pacientes', null, 'EXITOSO', ['rut' => $patient->rut]);
            }

            abort_unless($patient, 404);
            $data = $payload['data'];
            $now = now();
            $intakeId = DB::table('ingresos_pacientes')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $sedeId,
                'paciente_rut' => $patient->rut,
                'tipo_atencion' => $data['tipo_atencion'],
                'motivo_consulta' => trim($data['motivo_consulta']),
                'sintomas_principales' => $data['sintomas_principales'] ?? null,
                'inicio_sintomas' => $data['inicio_sintomas'] ?? null,
                'acompanante' => (bool) $data['acompanante'],
                'responsable_nombre' => null,
                'responsable_parentesco' => null,
                'estado' => 'REGISTRADO',
                'registrado_por_rut' => (string) Auth::id(),
                'fecha_hora_ingreso' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('ingresos_pacientes')->where('ingreso_id', $intakeId)->update([
                'numero_ingreso' => 'ING-'.$now->format('Ymd').'-'.str_pad((string) $intakeId, 8, '0', STR_PAD_LEFT),
            ]);

            if ($canManageBackgrounds) {
                $backgroundId = DB::table('antecedentes_pacientes')->insertGetId([
                    'paciente_rut' => $patient->rut,
                    'ingreso_id' => $intakeId,
                    'sede_id' => $sedeId,
                    ...$payload['background_data'],
                    'programas_salud_snapshot' => json_encode($payload['program_snapshot'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'registrado_por_rut' => (string) Auth::id(),
                    'created_at' => $now,
                ]);
                $audit->record('REGISTRO_ANTECEDENTES_PACIENTE', 'antecedentes_pacientes', $backgroundId, 'EXITOSO', [
                    'ingreso_id' => $intakeId,
                    'sede_id' => $sedeId,
                ]);
            }

            $audit->record('REGISTRO_INGRESO_PACIENTE', 'ingresos_pacientes', $intakeId, 'EXITOSO', [
                'sede_id' => $sedeId,
            ]);

            return ['intake_id' => $intakeId, 'patient' => $patient];
        });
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
            'REGISTRADO' => ['DERIVADO', 'ATENDIDO'],
            'EN_EVALUACION' => ['DERIVADO', 'ATENDIDO'],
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

    private function activeProgramsForPatient(string $patientRut, int $sedeId)
    {
        $today = now()->toDateString();

        return DB::table('paciente_programa')
            ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
            ->leftJoin('sedes', 'sedes.sede_id', '=', 'programas_salud.sede_id')
            ->where('paciente_programa.paciente_rut', $patientRut)
            ->where('programas_salud.sede_id', $sedeId)
            ->where('paciente_programa.activo', true)
            ->where('programas_salud.activo', true)
            ->whereDate('paciente_programa.fecha_inicio', '<=', $today)
            ->where(fn ($query) => $query->whereNull('paciente_programa.fecha_termino')->orWhereDate('paciente_programa.fecha_termino', '>=', $today))
            ->orderBy('programas_salud.nombre')
            ->get([
                'programas_salud.nombre',
                'sedes.nombre as sede_nombre',
                'paciente_programa.fecha_inicio',
                'paciente_programa.fecha_termino',
            ]);
    }

    private function intakePrefillData(
            Request $request,
            string $patientPublicId,
            RecordAccessService $recordAccess,
            ClinicalHistoryAccessService $clinicalHistory
    ): array {
            $patient = DB::table('pacientes')
                ->where('public_id', $patientPublicId)
                ->where('activo', true)
                ->first([
                    'rut',
                    'public_id',
                    'nombre',
                    'apellidoPaterno',
                    'apellidoMaterno',
                    'fecha_nacimiento',
                    'sexo_registral',
                    'direccion',
                    'comuna',
                    'telefono',
                    'prevision',
                ]);
            abort_unless($patient, 404);

            $user = $request->user();
            $scope = $user instanceof Usuario
                ? $clinicalHistory->scopeForPatient($user, (string) $patient->rut)
                : ['active_sede_id' => null, 'can_view_clinical' => false];
            $canViewClinical = $scope['can_view_clinical'];
            $canManageBackgrounds = $user instanceof Usuario
                && $scope['active_sede_id'] !== null
                && $user->hasPermission('patients.backgrounds.manage');
            $background = ($canViewClinical || $canManageBackgrounds)
                ? DB::table('antecedentes_pacientes')
                    ->where('paciente_rut', $patient->rut)
                    ->where('sede_id', $scope['active_sede_id'])
                    ->orderByDesc('antecedente_id')
                    ->first()
                : null;
            $activeProgramNames = ($canViewClinical || $canManageBackgrounds)
                ? $this->activeProgramsForPatient((string) $patient->rut, (int) $scope['active_sede_id'])
                    ->pluck('nombre')->filter()->unique()->implode(', ')
                : '';

            return [
                'patient' => [
                    'rut' => $patient->rut,
                    'public_id' => $patient->public_id,
                    'nombre' => $patient->nombre,
                    'apellidoPaterno' => $patient->apellidoPaterno,
                    'apellidoMaterno' => $patient->apellidoMaterno,
                    'nombre_completo' => PersonName::format($patient),
                    'fecha_nacimiento' => $patient->fecha_nacimiento
                        ? Carbon::parse($patient->fecha_nacimiento)->toDateString()
                        : '',
                    'edad' => PatientBirthDate::ageLabel($patient->fecha_nacimiento, ''),
                    'sexo_registral' => $patient->sexo_registral ?: '',
                    'direccion' => $patient->direccion ?: '',
                    'comuna' => $patient->comuna ?: '',
                    'telefono' => ChileanMobilePhone::inputValue($patient->telefono),
                    'prevision' => $patient->prevision ?: '',
                ],
                'store_url' => $recordAccess->signedRoute(
                    'patients.intakes.store',
                    'pacientes',
                    $patient->public_id,
                    ['patientPublicId' => $patient->public_id],
                    $request
                ),
                'background_questions' => $this->buildBackgroundQuestions($background, $activeProgramNames),
            ];
    }

    private function buildBackgroundQuestions(?object $background, string $activeProgramNames): array
    {
            return collect(self::BACKGROUND_QUESTIONS)->map(function (array $question) use ($background, $activeProgramNames): array {
                $detail = data_get($background, $question['field']);
                if ($question['field'] === 'programas_salud_detalle' && (! is_string($detail) || trim($detail) === '')) {
                    $detail = $activeProgramNames;
                }

                $answer = data_get($background, $question['answer']);
                $question['detail'] = $detail;
                $question['default'] = $answer !== null
                    ? ((bool) $answer ? '1' : '0')
                    : (is_string($detail) && trim($detail) !== '' ? '1' : '');

                return $question;
            })->all();
    }
}
