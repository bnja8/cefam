<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Patients;

use App\Models\Usuario;
use App\Rules\PatientBirthDate;
use App\Services\Records\RecordAccessService;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\PersonName;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class PatientIntakePrefillService
{
    public const BACKGROUND_QUESTIONS = [
        ['field' => 'enfermedades_cronicas', 'answer' => 'enfermedades_cronicas_presentes', 'question' => '¿Tiene enfermedades crónicas?', 'detail_label' => 'Indique cuáles'],
        ['field' => 'alergias', 'answer' => 'alergias_presentes', 'question' => '¿Tiene alergias, especialmente a medicamentos?', 'detail_label' => 'Indique las alergias'],
        ['field' => 'medicamentos_habituales', 'answer' => 'medicamentos_habituales_presentes', 'question' => '¿Usa medicamentos habitualmente?', 'detail_label' => 'Indique cuáles'],
        ['field' => 'antecedentes_quirurgicos', 'answer' => 'antecedentes_quirurgicos_presentes', 'question' => '¿Tiene antecedentes quirúrgicos?', 'detail_label' => 'Indique cuáles y, si corresponde, cuándo'],
        ['field' => 'discapacidad_dependencia', 'answer' => 'discapacidad_dependencia_presente', 'question' => '¿Tiene discapacidad o dependencia?', 'detail_label' => 'Describa la discapacidad o dependencia'],
        ['field' => 'medicamentos_ges', 'answer' => 'medicamentos_ges_presentes', 'question' => '¿Tiene medicamentos asociados a tratamientos GES?', 'detail_label' => 'Indique cuáles'],
        ['field' => 'programas_salud_detalle', 'answer' => 'programas_salud_presentes', 'question' => '¿Participa en programas de salud vigentes?', 'detail_label' => 'Indique los programas vigentes'],
    ];

    public function activeProgramsForPatient(string $patientRut, int $sedeId)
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

    public function intakePrefillData(
        Request $request,
        string $patientPublicId,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory
    ): array {
        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('public_id', $patientPublicId)
            ->where('activo', true)
            ->first([
                'pacientes.rut',
                'pacientes.public_id',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'pacientes.sexo_registral',
                'pacientes.direccion',
                'pacientes.comuna',
                'personas.telefono',
                'pacientes.prevision',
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
                ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
                ->where('ingresos_pacientes.paciente_rut', $patient->rut)
                ->where('ingresos_pacientes.sede_id', $scope['active_sede_id'])
                ->orderByDesc('antecedentes_pacientes.antecedente_id')
                ->select('antecedentes_pacientes.*')
                ->first()
            : null;
        $activeProgramNames = ($canViewClinical || $canManageBackgrounds)
            ? $this->activeProgramsForPatient((string) $patient->rut, (int) $scope['active_sede_id'])
                ->pluck('nombre')->filter()->unique()->implode(', ')
            : '';
        $latestPreference = $scope['active_sede_id'] !== null
            ? DB::table('ingresos_pacientes')
                ->where('paciente_rut', $patient->rut)
                ->where('sede_id', (int) $scope['active_sede_id'])
                ->orderByDesc('ingreso_id')
                ->first([
                    'atencion_preferente_estado',
                    'atencion_preferente_tipo',
                    'atencion_preferente_fundamento',
                ])
            : null;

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
            'preference' => [
                'estado' => $latestPreference->atencion_preferente_estado ?? 'POR_VERIFICAR',
                'tipo' => $latestPreference->atencion_preferente_tipo ?? '',
                'fundamento' => $latestPreference->atencion_preferente_fundamento ?? '',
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

    public function buildBackgroundQuestions(?object $background, string $activeProgramNames): array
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
