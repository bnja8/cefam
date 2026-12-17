<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Patients;

use App\Services\Audit\AuditLogger;
use App\Services\People\PersonaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PatientIntakeWriteService
{
    public const ATTENTION_TYPES = [
        'PRIMERA_CONSULTA' => 'Primera consulta',
        'CONTROL' => 'Control',
        'ESPONTANEA' => 'Consulta espontánea',
        'DERIVACION' => 'Derivación',
    ];

    public const BACKGROUND_PRESENCE_FIELDS = [
        'enfermedades_cronicas' => 'enfermedades_cronicas_presentes',
        'alergias' => 'alergias_presentes',
        'medicamentos_habituales' => 'medicamentos_habituales_presentes',
        'antecedentes_quirurgicos' => 'antecedentes_quirurgicos_presentes',
        'discapacidad_dependencia' => 'discapacidad_dependencia_presente',
        'medicamentos_ges' => 'medicamentos_ges_presentes',
        'programas_salud_detalle' => 'programas_salud_presentes',
    ];

    public function validatedIntakePayload(
        Request $request,
        bool $canManageBackgrounds,
        string $patientRut,
        int $sedeId,
        PatientIntakePrefillService $intakePrefill,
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
            'atencion_preferente_estado' => ['nullable', 'bail', 'string', Rule::in(['POR_VERIFICAR', 'ACREDITADA', 'NO_APLICA'])],
            'atencion_preferente_tipo' => ['nullable', 'string', 'max:80'],
            'atencion_preferente_fundamento' => ['nullable', 'string', 'max:3000'],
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
        if (($data['atencion_preferente_estado'] ?? null) === 'ACREDITADA') {
            if (! filled($data['atencion_preferente_tipo'] ?? null)) {
                throw ValidationException::withMessages([
                    'atencion_preferente_tipo' => 'Indica el tipo de preferencia acreditada.',
                ]);
            }
            if (! filled($data['atencion_preferente_fundamento'] ?? null)) {
                throw ValidationException::withMessages([
                    'atencion_preferente_fundamento' => 'Registra el fundamento verificable de la preferencia.',
                ]);
            }
        }
        if (($data['atencion_preferente_estado'] ?? null) !== 'ACREDITADA') {
            $data['atencion_preferente_tipo'] = null;
            $data['atencion_preferente_fundamento'] = null;
        }
        $data['atencion_preferente_estado'] = $data['atencion_preferente_estado'] ?? 'POR_VERIFICAR';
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
            ? $intakePrefill->activeProgramsForPatient($patientRut, $sedeId)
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

    public function persistIntake(
        array $payload,
        ?object $patient,
        int $sedeId,
        bool $canManageBackgrounds,
        AuditLogger $audit,
        PersonaService $personas,
        ?array $newPatientData = null,
        ?PatientFileService $patientFiles = null
    ): array {
        return DB::transaction(function () use (
            $payload,
            $patient,
            $sedeId,
            $canManageBackgrounds,
            $audit,
            $personas,
            $newPatientData,
            $patientFiles
        ): array {
            if ($newPatientData !== null) {
                // Repeat the unique-RUT check inside the write transaction so a concurrent registration cannot duplicate a person.
                if (DB::table('pacientes')->where('rut', $newPatientData['rut'])->exists()) {
                    throw ValidationException::withMessages(['rut' => 'Ya existe un paciente registrado con este RUT.']);
                }

                $personaId = $personas->createIfMissing($newPatientData);
                unset(
                    $newPatientData['nombre'],
                    $newPatientData['apellidoPaterno'],
                    $newPatientData['apellidoMaterno'],
                    $newPatientData['fecha_nacimiento'],
                    $newPatientData['telefono']
                );
                $newPatientData['public_id'] = (string) Str::uuid();
                $newPatientData['persona_id'] = $personaId;
                $newPatientData['activo'] = true;
                DB::table('pacientes')->insert($newPatientData);
                $personas->syncContactClaims((string) $newPatientData['rut']);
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
                'atencion_preferente_estado' => $data['atencion_preferente_estado'] ?? 'POR_VERIFICAR',
                'atencion_preferente_tipo' => $data['atencion_preferente_tipo'] ?? null,
                'atencion_preferente_fundamento' => $data['atencion_preferente_fundamento'] ?? null,
                'atencion_preferente_verificada_at' => ($data['atencion_preferente_estado'] ?? null) === 'ACREDITADA' ? $now : null,
                'atencion_preferente_verificada_por_rut' => ($data['atencion_preferente_estado'] ?? null) === 'ACREDITADA' ? (string) Auth::id() : null,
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
                    'ingreso_id' => $intakeId,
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
}
