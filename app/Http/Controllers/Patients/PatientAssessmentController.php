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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PatientAssessmentController extends Controller
{
    private const OBSERVATION_OPTIONS = [
        'estado_conciencia' => [
            'CONSCIENTE' => 'Consciente',
            'SOMNOLIENTO' => 'Somnoliento',
            'DESORIENTADO' => 'Desorientado',
            'INCONSCIENTE' => 'Inconsciente',
        ],
        'estado_movilidad' => [
            'SIN_AYUDA' => 'Camina sin ayuda',
            'REQUIERE_ASISTENCIA' => 'Requiere asistencia',
            'SILLA_RUEDAS' => 'Silla de ruedas',
            'CAMILLA' => 'Camilla',
        ],
        'estado_respiratorio' => [
            'SIN_DIFICULTAD_APARENTE' => 'Sin dificultad aparente',
            'DIFICULTAD_OBSERVADA' => 'Dificultad respiratoria observada',
        ],
        'estado_general' => [
            'SIN_ALTERACIONES_EVIDENTES' => 'Sin alteraciones evidentes',
            'REQUIERE_EVALUACION' => 'Requiere evaluación clínica',
            'COMPROMISO_EVIDENTE' => 'Compromiso evidente',
        ],
    ];

    private const PRIORITIES = [
        'INMEDIATA' => 'Atención inmediata',
        'PRIORITARIA' => 'Atención prioritaria',
        'HABITUAL' => 'Atención habitual',
    ];

    public function create(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        SedeContext $sedeContext,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.assessments.evaluate', $audit, 'ingresos_pacientes');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();

        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('public_id', $patientPublicId)
            ->first([
                'pacientes.rut',
                'pacientes.public_id',
                'personas.fecha_nacimiento',
                PersonName::expression('pacientes', 'nombre_completo'),
            ]);
        abort_unless($patient, 404);
        $isPediatric = $this->isPediatric($patient->fecha_nacimiento);

        $intake = $this->assignedIntake($intakePublicId, (string) $patient->rut, $sedeId, (string) $user->getAuthIdentifier());
        $priorEvaluations = DB::table('evaluaciones_iniciales')
            ->join('usuarios as evaluador', 'evaluador.rut', '=', 'evaluaciones_iniciales.registrado_por_rut')
            ->where('evaluaciones_iniciales.ingreso_id', $intake->ingreso_id)
            ->orderByDesc('evaluaciones_iniciales.evaluacion_id')
            ->limit(5)
            ->get([
                'evaluaciones_iniciales.evaluacion_id',
                'evaluaciones_iniciales.fecha_hora_evaluacion',
                'evaluaciones_iniciales.resultado_evaluacion',
                'evaluaciones_iniciales.prioridad_atencion',
                'evaluaciones_iniciales.estado_evaluacion',
                'evaluaciones_iniciales.accion_evaluacion',
                'evaluaciones_iniciales.prioridad_anterior',
                'evaluaciones_iniciales.motivo_reevaluacion',
                PersonName::expression('evaluador', 'evaluador_nombre'),
            ]);
        $draft = DB::table('evaluaciones_iniciales')
            ->where('ingreso_id', $intake->ingreso_id)
            ->where('estado_evaluacion', 'BORRADOR')
            ->orderByDesc('evaluacion_id')
            ->first();
        $effectiveEvaluation = DB::table('evaluaciones_iniciales')
            ->where('ingreso_id', $intake->ingreso_id)
            ->where(function ($query): void {
                $query->whereIn('estado_evaluacion', ['FINALIZADA', 'REEVALUACION'])
                    ->orWhere(function ($legacy): void {
                        $legacy->whereNull('estado_evaluacion')
                            ->whereIn('prioridad_atencion', ['INMEDIATA', 'PRIORITARIA', 'HABITUAL']);
                    });
            })
            ->orderByDesc('evaluacion_id')
            ->first([
                'evaluacion_id',
                'prioridad_atencion',
                'resultado_evaluacion',
                'estado_evaluacion',
            ]);
        $regionId = DB::table('sedes')->where('sede_id', $sedeId)->value('region_id');
        $referralSites = $regionId === null
            ? collect()
            : DB::table('sedes')
                ->where('activa', true)
                ->where('region_id', $regionId)
                ->where('sede_id', '<>', $sedeId)
                ->orderBy('nombre')
                ->get(['sede_id', 'nombre']);

        return view('patients.assessments.create', [
            'patient' => $patient,
            'intake' => $intake,
            'priorEvaluations' => $priorEvaluations,
            'draft' => $draft,
            'effectiveEvaluation' => $effectiveEvaluation,
            'sede' => DB::table('sedes')->where('sede_id', $sedeId)->first(['nombre']),
            'ageAtAttention' => $patient->fecha_nacimiento
                ? Carbon::parse($patient->fecha_nacimiento)->age
                : null,
            'referralSites' => $referralSites,
            'canRecordObservations' => $user->hasPermission('patients.observations.record'),
            'respiratoryRateMax' => $isPediatric ? 100 : 60,
            'respiratoryRateDigits' => $isPediatric ? 3 : 2,
            'observationOptions' => self::OBSERVATION_OPTIONS,
            'priorities' => self::PRIORITIES,
            'storeUrl' => $recordAccess->signedRoute(
                'patients.assessments.store',
                'ingresos_pacientes',
                $intakePublicId,
                ['patientPublicId' => $patientPublicId, 'intakePublicId' => $intakePublicId],
                $request
            ),
        ]);
    }

    public function store(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): RedirectResponse {
        return $this->storeWithAction($request, $patientPublicId, $intakePublicId, $sedeContext, $audit);
        $this->authorizePermission('patients.assessments.evaluate', $audit, 'ingresos_pacientes');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();

        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('public_id', $patientPublicId)
            ->first(['pacientes.rut', 'personas.fecha_nacimiento']);
        abort_unless($patient, 404);
        $isPediatric = $this->isPediatric($patient->fecha_nacimiento);
        $intake = $this->assignedIntake($intakePublicId, (string) $patient->rut, $sedeId, (string) $user->getAuthIdentifier());
        $regionId = DB::table('sedes')->where('sede_id', $sedeId)->value('region_id');

        $rules = [
            'resultado_evaluacion' => ['required', 'string', 'max:3000'],
            'prioridad_atencion' => ['required', Rule::in(array_keys(self::PRIORITIES))],
            'observaciones_clinicas' => ['nullable', 'string', 'max:3000'],
            'derivacion_externa' => ['required', 'boolean'],
        ];
        if ($request->boolean('derivacion_externa')) {
            $rules['sede_derivacion_id'] = [
                'required',
                'integer',
                Rule::exists('sedes', 'sede_id')->where(fn ($query) => $query
                    ->where('activa', true)
                    ->where('region_id', $regionId ?? 0)
                    ->where('sede_id', '<>', $sedeId)),
            ];
        } else {
            $rules['sede_derivacion_id'] = ['prohibited'];
        }

        $observationFields = [
            'estado_conciencia', 'estado_movilidad', 'estado_respiratorio', 'estado_general',
            'dolor', 'intensidad_dolor', 'sangrado', 'observaciones', 'presion_sistolica',
            'presion_diastolica', 'frecuencia_cardiaca', 'frecuencia_respiratoria',
            'temperatura_celsius', 'saturacion_oxigeno', 'glicemia_capilar',
        ];
        if (! $user->hasPermission('patients.observations.record')) {
            $rules += array_fill_keys($observationFields, ['prohibited']);
        } else {
            foreach (self::OBSERVATION_OPTIONS as $field => $options) {
                $rules[$field] = ['required', Rule::in(array_keys($options))];
            }
            $respiratoryRateDigitsRule = $isPediatric ? 'digits_between:1,3' : 'digits_between:1,2';
            $respiratoryRateMax = $isPediatric ? 100 : 60;
            $rules += [
                'dolor' => ['required', 'boolean'],
                'intensidad_dolor' => ['nullable', 'required_if:dolor,1', 'integer', 'digits_between:1,2', 'min:0', 'max:10'],
                'sangrado' => ['required', 'boolean'],
                'observaciones' => ['nullable', 'string', 'max:3000'],
                'presion_sistolica' => ['nullable', 'integer', 'digits_between:2,3', 'min:40', 'max:300'],
                'presion_diastolica' => ['nullable', 'integer', 'digits_between:2,3', 'min:20', 'max:200'],
                'frecuencia_cardiaca' => ['nullable', 'integer', 'digits_between:2,3', 'min:20', 'max:250'],
                'frecuencia_respiratoria' => ['nullable', 'integer', $respiratoryRateDigitsRule, 'min:5', 'max:'.$respiratoryRateMax],
                'temperatura_celsius' => ['nullable', 'numeric', 'regex:/^\d{2}\.\d$/', 'min:32', 'max:43'],
                'saturacion_oxigeno' => ['nullable', 'integer', 'digits_between:2,3', 'min:50', 'max:100'],
                'glicemia_capilar' => ['nullable', 'integer', 'digits_between:2,3', 'min:20', 'max:600'],
            ];
        }

        $data = $request->validate($rules, [
            'saturacion_oxigeno.max' => 'La saturación de oxígeno no puede superar el 100 %.',
        ]);
        if (($data['dolor'] ?? null) === '0' || ($data['dolor'] ?? null) === 0 || ($data['dolor'] ?? null) === false) {
            $data['intensidad_dolor'] = null;
        }
        $classificationPending = ! (bool) $data['derivacion_externa']
            && ! in_array($data['prioridad_atencion'] ?? null, ['INMEDIATA', 'PRIORITARIA', 'HABITUAL'], true);

        DB::transaction(function () use ($data, $intake, $sedeId, $regionId, $audit, $classificationPending, $user): void {
            $lockedIntake = DB::table('ingresos_pacientes')
                ->where('ingreso_id', $intake->ingreso_id)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['estado', 'atendido_por_rut']);
            if (! $lockedIntake
                || $lockedIntake->estado !== 'EN_EVALUACION'
                || (string) $lockedIntake->atendido_por_rut !== (string) Auth::id()) {
                throw ValidationException::withMessages([
                    'ingreso' => 'Este ingreso ya no está asignado para evaluación. Actualiza la bandeja.',
                ]);
            }

            $referralSite = null;
            if (isset($data['sede_derivacion_id'])) {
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

            $observationData = array_intersect_key($data, array_flip([
                'estado_conciencia', 'estado_movilidad', 'estado_respiratorio', 'estado_general',
                'dolor', 'intensidad_dolor', 'sangrado', 'observaciones', 'presion_sistolica',
                'presion_diastolica', 'frecuencia_cardiaca', 'frecuencia_respiratoria',
                'temperatura_celsius', 'saturacion_oxigeno', 'glicemia_capilar',
            ]));
            $evaluationId = DB::table('evaluaciones_iniciales')->insertGetId([
                'ingreso_id' => $intake->ingreso_id,
                ...$observationData,
                'resultado_evaluacion' => trim($data['resultado_evaluacion']),
                'prioridad_atencion' => $data['prioridad_atencion'] ?? null,
                'observaciones_clinicas' => isset($data['observaciones_clinicas']) ? trim($data['observaciones_clinicas']) : null,
                'derivacion_externa' => (bool) $data['derivacion_externa'],
                'sede_derivacion_id' => $data['sede_derivacion_id'] ?? null,
                'establecimiento_derivacion' => $referralSite?->nombre,
                'registrado_por_rut' => (string) Auth::id(),
                'fecha_hora_evaluacion' => now(),
                'created_at' => now(),
            ]);
            $continuesEvaluation = $classificationPending && ! (bool) $data['derivacion_externa'];
            DB::table('ingresos_pacientes')
                ->where('ingreso_id', $intake->ingreso_id)
                ->update([
                    'estado' => $data['derivacion_externa'] ? 'DERIVADO' : ($continuesEvaluation ? 'EN_EVALUACION' : 'LISTO_MEDICO'),
                    'atendido_por_rut' => $continuesEvaluation ? (string) $user->getAuthIdentifier() : null,
                    'inicio_atencion_en' => $continuesEvaluation ? ($intake->inicio_atencion_en ?? now()) : null,
                    'updated_at' => now(),
                ]);
            $audit->record('REGISTRO_EVALUACION_EPISODIO', 'evaluaciones_iniciales', $evaluationId, 'EXITOSO', [
                'ingreso_id' => $intake->ingreso_id,
                'sede_id' => $sedeId,
                'derivacion_externa' => (bool) $data['derivacion_externa'],
            ]);
        });

        return redirect()->route('patients.queue.index')->with(
            'status',
            $data['derivacion_externa']
                ? 'Evaluación registrada; el episodio quedó derivado al establecimiento indicado.'
                : ($classificationPending
                    ? 'Evaluación guardada con clasificación pendiente; continúa en la cola de evaluación inicial.'
                    : 'Evaluación registrada y enviada a la cola médica de la sede.')
        );
    }

    private function storeWithAction(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): RedirectResponse {
        $this->authorizePermission('patients.assessments.evaluate', $audit, 'ingresos_pacientes');
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $sedeId = $sedeContext->writeSedeId();

        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('public_id', $patientPublicId)
            ->first(['pacientes.rut', 'personas.fecha_nacimiento']);
        abort_unless($patient, 404);
        $isPediatric = $this->isPediatric($patient->fecha_nacimiento);
        $intake = $this->assignedIntake($intakePublicId, (string) $patient->rut, $sedeId, (string) $user->getAuthIdentifier());
        $regionId = DB::table('sedes')->where('sede_id', $sedeId)->value('region_id');

        $rawAction = $request->input('accion_evaluacion', $request->input('action', 'GUARDAR_AVANCE'));
        $action = match (strtoupper((string) $rawAction)) {
            'ADVANCE', 'SAVE_DRAFT', 'GUARDAR_AVANCE', 'BORRADOR' => 'GUARDAR_AVANCE',
            'FINALIZE', 'FINALIZAR', 'CONSULTA_LOCAL' => 'FINALIZAR',
            'REFER', 'DERIVAR', 'DERIVACION', 'CONFIRMAR_DERIVACION' => 'DERIVAR',
            'REEVALUATE', 'REEVALUAR', 'RECLASIFICAR' => 'REEVALUAR',
            default => 'GUARDAR_AVANCE',
        };
        $isFinalAction = in_array($action, ['FINALIZAR', 'DERIVAR', 'REEVALUAR'], true);

        $rules = [
            'resultado_evaluacion' => [$isFinalAction ? 'required' : 'nullable', 'string', 'max:3000'],
            'prioridad_atencion' => [$isFinalAction ? 'required' : 'nullable', 'string', Rule::in(array_keys(self::PRIORITIES))],
            'observaciones_clinicas' => ['nullable', 'string', 'max:3000'],
            'fundamento_evaluacion' => ['nullable', 'string', 'max:3000'],
            'motivo_reevaluacion' => [$action === 'REEVALUAR' ? 'required' : 'nullable', 'string', 'max:3000'],
            'destino_atencion' => ['nullable', Rule::in(['CONSULTA_LOCAL', 'DERIVACION'])],
            'derivacion_externa' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'uuid'],
        ];

        $observationFields = [
            'estado_conciencia', 'estado_movilidad', 'estado_respiratorio', 'estado_general',
            'dolor', 'intensidad_dolor', 'sangrado', 'observaciones', 'presion_sistolica',
            'presion_diastolica', 'frecuencia_cardiaca', 'frecuencia_respiratoria',
            'temperatura_celsius', 'saturacion_oxigeno', 'glicemia_capilar',
        ];
        if (! $user->hasPermission('patients.observations.record')) {
            $rules += array_fill_keys($observationFields, ['prohibited']);
        } else {
            foreach (self::OBSERVATION_OPTIONS as $field => $options) {
                $rules[$field] = [$isFinalAction ? 'required' : 'nullable', Rule::in(array_keys($options))];
            }
            $respiratoryRateMax = $isPediatric ? 100 : 60;
            $respiratoryRateRule = $isPediatric ? 'digits_between:1,3' : 'digits_between:1,2';
            $rules += [
                'dolor' => [$isFinalAction ? 'required' : 'nullable', 'boolean'],
                'intensidad_dolor' => ['nullable', 'required_if:dolor,1', 'integer', 'digits_between:1,2', 'min:0', 'max:10'],
                'sangrado' => [$isFinalAction ? 'required' : 'nullable', 'boolean'],
                'observaciones' => ['nullable', 'string', 'max:3000'],
                'presion_sistolica' => ['nullable', 'integer', 'digits_between:2,3', 'min:40', 'max:300'],
                'presion_diastolica' => ['nullable', 'integer', 'digits_between:2,3', 'min:20', 'max:200'],
                'frecuencia_cardiaca' => ['nullable', 'integer', 'digits_between:2,3', 'min:20', 'max:250'],
                'frecuencia_respiratoria' => ['nullable', 'integer', $respiratoryRateRule, 'min:5', 'max:'.$respiratoryRateMax],
                'temperatura_celsius' => ['nullable', 'numeric', 'regex:/^\d{2}[.,]\d$/', 'min:32', 'max:43'],
                'saturacion_oxigeno' => ['nullable', 'integer', 'digits_between:2,3', 'min:50', 'max:100'],
                'glicemia_capilar' => ['nullable', 'integer', 'digits_between:2,3', 'min:20', 'max:600'],
            ];
        }

        $data = $request->validate($rules, [
            'resultado_evaluacion.required' => 'Completa el resultado antes de finalizar.',
            'prioridad_atencion.required' => 'Selecciona una prioridad antes de finalizar.',
            'motivo_reevaluacion.required' => 'Indica el fundamento del cambio de prioridad.',
        ]);

        if (array_key_exists('temperatura_celsius', $data) && is_string($data['temperatura_celsius'])) {
            $data['temperatura_celsius'] = str_replace(',', '.', $data['temperatura_celsius']);
        }
        if (($data['dolor'] ?? null) === '0' || ($data['dolor'] ?? null) === 0 || ($data['dolor'] ?? null) === false) {
            $data['intensidad_dolor'] = null;
        }

        $destination = $data['destino_atencion'] ?? null;
        if ($destination === null) {
            $destination = $request->boolean('derivacion_externa') ? 'DERIVACION' : 'CONSULTA_LOCAL';
        }
        $derivation = $action === 'DERIVAR' || $destination === 'DERIVACION';

        if ($derivation) {
            $derivationData = $request->validate([
                'sede_derivacion_id' => [
                    'required',
                    'integer',
                    Rule::exists('sedes', 'sede_id')->where(fn ($query) => $query
                        ->where('activa', true)
                        ->where('region_id', $regionId ?? 0)
                        ->where('sede_id', '<>', $sedeId)),
                ],
                'fundamento_evaluacion' => ['required', 'string', 'max:3000'],
            ], [
                'sede_derivacion_id.required' => 'Selecciona el establecimiento al que se deriva.',
                'fundamento_evaluacion.required' => 'Indica el motivo o fundamento de la derivación.',
            ]);
            $data = array_merge($data, $derivationData);
        } else {
            $request->validate([
                'sede_derivacion_id' => ['prohibited'],
            ]);
        }

        $idempotencyKey = $data['idempotency_key'] ?? null;
        if (! is_string($idempotencyKey) || $idempotencyKey === '') {
            $idempotencyKey = (string) Str::uuid();
        }

        $statusMessage = 'Avance guardado.';
        $evaluationId = DB::transaction(function () use (
            &$statusMessage,
            $data,
            $action,
            $destination,
            $derivation,
            $idempotencyKey,
            $intake,
            $sedeId,
            $regionId,
            $audit,
            $user
        ): int {
            $existing = DB::table('evaluaciones_iniciales')
                ->where('idempotency_key', $idempotencyKey)
                ->first(['evaluacion_id']);
            if ($existing) {
                $statusMessage = 'La operación ya fue registrada; no se duplicó la evaluación.';
                return (int) $existing->evaluacion_id;
            }

            $lockedIntake = DB::table('ingresos_pacientes')
                ->where('ingreso_id', $intake->ingreso_id)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['estado', 'atendido_por_rut']);
            if (! $lockedIntake
                || $lockedIntake->estado !== 'EN_EVALUACION'
                || (string) $lockedIntake->atendido_por_rut !== (string) Auth::id()) {
                throw ValidationException::withMessages([
                    'ingreso' => 'Este ingreso ya no está asignado para evaluación. Actualiza la bandeja.',
                ]);
            }

            $referralSite = null;
            if ($derivation) {
                $referralSite = DB::table('sedes')
                    ->where('sede_id', $data['sede_derivacion_id'] ?? null)
                    ->where('activa', true)
                    ->where('region_id', $regionId ?? 0)
                    ->where('sede_id', '<>', $sedeId)
                    ->lockForUpdate()
                    ->first(['nombre']);
            }

            $previousPriority = null;
            if ($action === 'REEVALUAR') {
                $previousPriority = DB::table('evaluaciones_iniciales')
                    ->where('ingreso_id', $intake->ingreso_id)
                    ->orderByDesc('evaluacion_id')
                    ->value('prioridad_atencion');
            }

            $observationData = array_intersect_key($data, array_flip([
                'estado_conciencia', 'estado_movilidad', 'estado_respiratorio', 'estado_general',
                'dolor', 'intensidad_dolor', 'sangrado', 'observaciones', 'presion_sistolica',
                'presion_diastolica', 'frecuencia_cardiaca', 'frecuencia_respiratoria',
                'temperatura_celsius', 'saturacion_oxigeno', 'glicemia_capilar',
            ]));
            $evaluationId = DB::table('evaluaciones_iniciales')->insertGetId([
                'ingreso_id' => $intake->ingreso_id,
                ...$observationData,
                'resultado_evaluacion' => isset($data['resultado_evaluacion']) ? trim($data['resultado_evaluacion']) : null,
                'prioridad_atencion' => $data['prioridad_atencion'] ?? null,
                'estado_evaluacion' => $action === 'GUARDAR_AVANCE' ? 'BORRADOR' : 'FINALIZADA',
                'accion_evaluacion' => $action,
                'destino' => $destination === 'DERIVACION' ? 'DERIVACION' : 'CONSULTA',
                'destino_atencion' => $destination,
                'observaciones_clinicas' => isset($data['observaciones_clinicas']) ? trim($data['observaciones_clinicas']) : null,
                'fundamento_evaluacion' => isset($data['fundamento_evaluacion']) ? trim($data['fundamento_evaluacion']) : null,
                'prioridad_anterior' => $action === 'REEVALUAR' ? $previousPriority : null,
                'motivo_reevaluacion' => $action === 'REEVALUAR' ? trim($data['motivo_reevaluacion']) : null,
                'idempotency_key' => $idempotencyKey,
                'derivacion_externa' => $derivation,
                'sede_derivacion_id' => $derivation ? ($data['sede_derivacion_id'] ?? null) : null,
                'establecimiento_derivacion' => $referralSite?->nombre,
                'registrado_por_rut' => (string) Auth::id(),
                'fecha_hora_evaluacion' => now(),
                'created_at' => now(),
            ]);

            if ($action === 'GUARDAR_AVANCE') {
                DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
                    'estado' => 'EN_EVALUACION',
                    'atendido_por_rut' => (string) $user->getAuthIdentifier(),
                    'inicio_atencion_en' => $intake->inicio_atencion_en ?? now(),
                    'updated_at' => now(),
                ]);
                $statusMessage = 'Avance guardado. El episodio continúa en evaluación.';
            } elseif ($action === 'DERIVAR') {
                DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
                    'estado' => 'DERIVADO',
                    'atendido_por_rut' => null,
                    'inicio_atencion_en' => null,
                    'updated_at' => now(),
                ]);
                $statusMessage = 'Derivación registrada. El episodio salió de la cola de origen.';
            } else {
                DB::table('ingresos_pacientes')->where('ingreso_id', $intake->ingreso_id)->update([
                    'estado' => 'LISTO_MEDICO',
                    'atendido_por_rut' => null,
                    'inicio_atencion_en' => null,
                    'updated_at' => now(),
                ]);
                $statusMessage = $action === 'REEVALUAR'
                    ? 'Reevaluación registrada y prioridad efectiva actualizada.'
                    : 'Evaluación finalizada y enviada a la cola médica.';
            }

            $audit->record('REGISTRO_EVALUACION_EPISODIO', 'evaluaciones_iniciales', $evaluationId, 'EXITOSO', [
                'ingreso_id' => $intake->ingreso_id,
                'sede_id' => $sedeId,
                'accion' => $action,
                'derivacion_externa' => $derivation,
            ]);
            return $evaluationId;
        });

        return redirect()->route('patients.queue.index')->with('status', $statusMessage);
    }

    private function assignedIntake(string $intakePublicId, string $patientRut, int $sedeId, string $userId): object
    {
        $intake = DB::table('ingresos_pacientes')
            ->where('public_id', $intakePublicId)
            ->where('paciente_rut', $patientRut)
            ->where('sede_id', $sedeId)
            ->first([
                'ingreso_id',
                'public_id',
                'numero_ingreso',
                'tipo_atencion',
                'motivo_consulta',
                'sintomas_principales',
                'fecha_hora_ingreso',
                'estado',
                'atendido_por_rut',
                'inicio_atencion_en',
                'atencion_preferente_estado',
                'atencion_preferente_tipo',
                'atencion_preferente_fundamento',
            ]);
        abort_unless($intake, 404);
        abort_unless(
            $intake->estado === 'EN_EVALUACION'
            && (string) $intake->atendido_por_rut === $userId,
            403
        );

        return $intake;
    }

    private function isPediatric(?string $birthDate): bool
    {
        return $birthDate !== null && trim($birthDate) !== '' && Carbon::parse($birthDate)->age < 18;
    }
}
