<?php

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\PatientFileService;
use App\Services\Patients\PatientRecordArchiver;
use App\Services\Records\RecordAccessService;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class PatientFileController extends Controller
{
    public function show(
        Request $request,
        string $fichaPublicId,
        PatientRecordArchiver $recordArchiver,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $ficha = DB::table('fichas_pacientes')
            ->where('public_id', $fichaPublicId)
            ->first(['ficha_id', 'paciente_rut', 'public_id']);
        abort_unless($ficha, 404);
        $patientRut = (string) $ficha->paciente_rut;

        $patient = DB::table('pacientes')
            ->where('rut', $patientRut)
            ->first([
                'rut',
                'public_id',
                PersonName::expression('pacientes', 'nombre_completo'),
                'fecha_nacimiento',
                'telefono',
                'direccion',
                'comuna',
                'sexo_registral',
                'prevision',
                'activo',
            ]);
        abort_unless($patient, 404);

        $fichaId = (int) $ficha->ficha_id;
        $patient->ficha_public_id = $ficha->public_id;
        $recordArchiver->archiveExpired();

        $user = $request->user();
        $canViewClinical = $user instanceof Usuario && $user->hasPermission('patients.clinical.view');
        $canViewAuthorizedPeople = $user instanceof Usuario && $user->hasPermission('authorized-people.view');
        $canManageAuthorizedPeople = $user instanceof Usuario && $user->hasPermission('authorized-people.manage');
        $canRegisterIntake = $user instanceof Usuario && $user->hasPermission('patients.intakes.register');
        $intakeCreateUrl = $canRegisterIntake && is_string($patient->public_id) && $patient->public_id !== ''
            ? $recordAccess->signedRoute(
                'patients.intakes.create',
                'pacientes',
                $patient->public_id,
                ['patientPublicId' => $patient->public_id],
                $request
            )
            : null;
        $intakes = collect();
        $backgroundVersions = collect();
        $activePrograms = collect();
        $authorizedPeople = $canViewAuthorizedPeople
            ? DB::table('personas_autorizadas')->where('paciente_rut', $patientRut)
                ->orderByDesc('persona_autorizada_id')
                ->get([
                    'persona_autorizada_id', 'public_id', 'rut', 'vinculo', 'activo',
                    PersonName::expression('personas_autorizadas', 'nombre_completo'),
                ])
            : collect();
        if ($canManageAuthorizedPeople) {
            $authorizedPeople->each(function ($person) use ($recordAccess, $request): void {
                if (is_string($person->public_id) && $person->public_id !== '') {
                    $person->edit_url = $recordAccess->signedRoute(
                        'authorized-people.edit',
                        'personas_autorizadas',
                        $person->public_id,
                        ['authorizedPersonPublicId' => $person->public_id],
                        $request
                    );
                }
            });
        }
        $intakes = DB::table('ingresos_pacientes')
            ->where('ingresos_pacientes.paciente_rut', $patientRut)
            ->orderByDesc('ingresos_pacientes.fecha_hora_ingreso')
            ->orderByDesc('ingresos_pacientes.ingreso_id')
            ->get([
                'ingresos_pacientes.ingreso_id',
                'ingresos_pacientes.public_id',
                'ingresos_pacientes.fecha_hora_ingreso',
            ]);
        $intakes->each(function ($intake) use ($patient, $recordAccess, $request, $canViewClinical): void {
            $intake->document_url = $canViewClinical && is_string($intake->public_id) && $intake->public_id !== ''
                ? $recordAccess->signedRoute(
                    'patients.intakes.document',
                    'ingresos_pacientes',
                    $intake->public_id,
                    ['patientPublicId' => $patient->public_id, 'intakePublicId' => $intake->public_id],
                    $request
                )
                : null;
        });

        if ($canViewClinical) {
            $backgroundVersions = DB::table('antecedentes_pacientes')
                ->join('sedes', 'sedes.sede_id', '=', 'antecedentes_pacientes.sede_id')
                ->join('usuarios as background_registrador', 'background_registrador.rut', '=', 'antecedentes_pacientes.registrado_por_rut')
                ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
                ->where('antecedentes_pacientes.paciente_rut', $patientRut)
                ->orderByDesc('antecedentes_pacientes.antecedente_id')
                ->get([
                    'antecedentes_pacientes.*',
                    'sedes.nombre as sede_nombre',
                    'ingresos_pacientes.numero_ingreso',
                    PersonName::expression('background_registrador', 'registrado_por'),
                ]);
            $backgroundVersions->each(function ($version): void {
                $snapshot = is_string($version->programas_salud_snapshot)
                    ? json_decode($version->programas_salud_snapshot, true)
                    : $version->programas_salud_snapshot;
                $version->programas = is_array($snapshot) ? $snapshot : [];
            });

            $today = now()->toDateString();
            $activePrograms = DB::table('paciente_programa')
                ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
                ->leftJoin('sedes', 'sedes.sede_id', '=', 'programas_salud.sede_id')
                ->where('paciente_programa.paciente_rut', $patientRut)
                ->where('paciente_programa.activo', true)
                ->where('programas_salud.activo', true)
                ->whereDate('paciente_programa.fecha_inicio', '<=', $today)
                ->where(fn ($query) => $query->whereNull('paciente_programa.fecha_termino')->orWhereDate('paciente_programa.fecha_termino', '>=', $today))
                ->orderBy('programas_salud.nombre')
                ->get([
                    'programas_salud.nombre', 'sedes.nombre as sede_nombre',
                    'paciente_programa.fecha_inicio', 'paciente_programa.fecha_termino',
                ]);
        }

        $prescriptions = DB::table('recetas')
            ->join('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
            ->where('recetas.ficha_id', $fichaId)
            ->orderByDesc('recetas.fecha_registro')
            ->orderByDesc('recetas.receta_id')
            ->get([
                'recetas.receta_id',
                'recetas.public_id',
                'recetas.numero_receta',
                'recetas.fecha_emision',
                'recetas.fecha_vencimiento',
                'recetas.fecha_registro',
                'recetas.tipo_receta',
                'recetas.estado',
                'recetas.estado_ficha',
                'recetas.ingreso_id',
                'recetas.consulta_id',
                PersonName::expression('personal_salud', 'profesional'),
            ]);
        $prescriptionDetails = DB::table('receta_detalle')
            ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
            ->whereIn('receta_detalle.receta_id', $prescriptions->pluck('receta_id'))
            ->orderBy('productos.nombre')
            ->get([
                'receta_detalle.receta_id',
                'productos.nombre as producto',
                'receta_detalle.cantidad_indicada',
            ])
            ->groupBy('receta_id');
        $prescriptions->each(function ($prescription) use ($prescriptionDetails) {
            $prescription->detalles = $prescriptionDetails->get($prescription->receta_id, collect());
        });

        $deliveries = DB::table('entregas')
            ->join('usuarios', 'usuarios.rut', '=', 'entregas.usuario_rut')
            ->leftJoin('personas_autorizadas', 'personas_autorizadas.persona_autorizada_id', '=', 'entregas.persona_autorizada_id')
            ->leftJoin('ordenes_entrega', 'ordenes_entrega.entrega_id', '=', 'entregas.entrega_id')
            ->where('entregas.ficha_id', $fichaId)
            ->orderByDesc('entregas.fecha_hora')
            ->orderByDesc('entregas.entrega_id')
            ->get([
                'entregas.entrega_id',
                'entregas.fecha_hora',
                'entregas.estado',
                'entregas.estado_ficha',
                'ordenes_entrega.orden_entrega_id',
                'ordenes_entrega.public_id as orden_public_id',
                'ordenes_entrega.numero_orden',
                PersonName::expression('usuarios', 'responsable'),
                PersonName::expression('personas_autorizadas', 'persona_autorizada'),
            ]);
        $deliveryDetails = DB::table('entrega_detalle')
            ->join('productos', 'productos.producto_id', '=', 'entrega_detalle.producto_id')
            ->whereIn('entrega_detalle.entrega_id', $deliveries->pluck('entrega_id'))
            ->orderBy('productos.nombre')
            ->get([
                'entrega_detalle.entrega_id',
                'productos.nombre as producto',
                'entrega_detalle.cantidad',
            ])
            ->groupBy('entrega_id');
        $deliveries->each(function ($delivery) use ($deliveryDetails) {
            $delivery->detalles = $deliveryDetails->get($delivery->entrega_id, collect());
        });

        if ($request->expectsJson()) {
            $prescriptions->each(function ($prescription) use ($request, $recordAccess): void {
                $prescription->print_url = $recordAccess->signedRoute(
                    'api.v1.prescriptions.print',
                    'recetas',
                    $prescription->public_id,
                    ['prescriptionPublicId' => $prescription->public_id],
                    $request
                );
            });
            $deliveries->each(function ($delivery) use ($request, $recordAccess): void {
                if (! $delivery->orden_public_id) {
                    return;
                }
                $delivery->order_url = $recordAccess->signedRoute(
                    'api.v1.delivery-orders.show',
                    'entregas',
                    $delivery->orden_public_id,
                    ['orderPublicId' => $delivery->orden_public_id],
                    $request
                );
            });
        }

        $data = compact('patient', 'prescriptions', 'deliveries', 'intakes', 'backgroundVersions', 'activePrograms', 'authorizedPeople', 'canViewClinical', 'canViewAuthorizedPeople', 'canManageAuthorizedPeople', 'intakeCreateUrl');

        return $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('patients.file', $data);
    }

    public function intakeDocument(
        string $patientPublicId,
        string $intakePublicId,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('patients.clinical.view', $audit, 'ingresos_pacientes');

        $patient = DB::table('pacientes')
            ->where('public_id', $patientPublicId)
            ->first([
                'rut',
                'public_id',
                PersonName::expression('pacientes', 'nombre_completo'),
                'fecha_nacimiento',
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

        $followUpSource = $intake->consulta_origen_id
            ? DB::table('consultas_medicas')
                ->join('ingresos_pacientes as source_intake', 'source_intake.ingreso_id', '=', 'consultas_medicas.ingreso_id')
                ->where('consultas_medicas.consulta_id', $intake->consulta_origen_id)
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
