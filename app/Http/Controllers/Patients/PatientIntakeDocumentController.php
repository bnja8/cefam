<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Support\People\PersonName;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PatientIntakeDocumentController extends Controller
{
    public function show(
        string $patientPublicId,
        string $intakePublicId,
        Request $request,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.clinical.view', $audit, 'ingresos_pacientes');

        $patient = DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->where('pacientes.public_id', $patientPublicId)
            ->first([
                'pacientes.rut',
                'pacientes.public_id',
                PersonName::expression('pacientes', 'nombre_completo'),
                'personas.fecha_nacimiento',
            ]);
        abort_unless($patient, 404);

        $intake = DB::table('ingresos_pacientes')
            ->join('pacientes', 'pacientes.rut', '=', 'ingresos_pacientes.paciente_rut')
            ->join('sedes', 'sedes.sede_id', '=', 'ingresos_pacientes.sede_id')
            ->join('usuarios as intake_registrador', 'intake_registrador.rut', '=', 'ingresos_pacientes.registrado_por_rut')
            ->leftJoin('usuarios as intake_atendedor', 'intake_atendedor.rut', '=', 'ingresos_pacientes.atendido_por_rut')
            ->where('pacientes.public_id', $patientPublicId)
            ->where('ingresos_pacientes.public_id', $intakePublicId)
            ->first([
                'ingresos_pacientes.*',
                'sedes.nombre as sede_nombre',
                PersonName::expression('intake_registrador', 'registrado_por'),
                PersonName::expression('intake_atendedor', 'atendido_por'),
            ]);
        abort_unless($intake, 404);

        $user = $request->user();
        $clinicalScope = $user instanceof Usuario
            ? $clinicalHistory->scopeForPatient($user, (string) $patient->rut)
            : null;
        abort_unless(
            $user instanceof Usuario
                && $clinicalScope['can_view_clinical']
                && $clinicalHistory->allowsRecordRead($user, (string) $patient->rut, (int) $intake->sede_id),
            404
        );

        $followUpSource = $intake->consulta_origen_id
            ? DB::table('consultas_medicas')
                ->join('ingresos_pacientes as source_intake', 'source_intake.ingreso_id', '=', 'consultas_medicas.ingreso_id')
                ->where('consultas_medicas.consulta_id', $intake->consulta_origen_id)
                ->whereIn('source_intake.sede_id', $clinicalScope['clinical_site_ids'])
                ->first([
                    'source_intake.numero_ingreso',
                    'consultas_medicas.fecha_hora_inicio',
                    'consultas_medicas.fecha_seguimiento',
                    'consultas_medicas.diagnostico',
                    'consultas_medicas.plan',
                ])
            : null;

        $evaluations = DB::table('evaluaciones_iniciales')
            ->join('usuarios as evaluation_registrador', 'evaluation_registrador.rut', '=', 'evaluaciones_iniciales.registrado_por_rut')
            ->where('evaluaciones_iniciales.ingreso_id', $intake->ingreso_id)
            ->orderBy('evaluaciones_iniciales.fecha_hora_evaluacion')
            ->orderBy('evaluaciones_iniciales.evaluacion_id')
            ->get([
                'evaluaciones_iniciales.*',
                PersonName::expression('evaluation_registrador', 'evaluacion_registrada_por'),
            ]);

        $consultations = DB::table('consultas_medicas')
            ->leftJoin('personal_salud as clinician', 'clinician.rut', '=', 'consultas_medicas.profesional_rut')
            ->leftJoin('usuarios as consultation_operator', 'consultation_operator.rut', '=', 'consultas_medicas.usuario_rut')
            ->where('consultas_medicas.ingreso_id', $intake->ingreso_id)
            ->orderBy('consultas_medicas.fecha_hora_inicio')
            ->orderBy('consultas_medicas.consulta_id')
            ->get([
                'consultas_medicas.*',
                PersonName::expression('clinician', 'profesional_nombre'),
                PersonName::expression('consultation_operator', 'operador_nombre'),
            ]);

        return view('patients.intakes.document', compact('patient', 'intake', 'evaluations', 'consultations', 'followUpSource'));
    }
}
