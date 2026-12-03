<?php

namespace App\Http\Controllers\Patients;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class PatientFileController extends Controller
{
    public function show(
        Request $request,
        string $fichaPublicId,
        RecordAccessService $recordAccess,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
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

        $user = $request->user();
        $scope = $user instanceof Usuario
            ? $clinicalHistory->scopeForPatient($user, $patientRut)
            : [
                'active_sede_id' => null,
                'can_view_clinical' => false,
                'can_view_inter_site' => false,
                'context_intake_id' => null,
                'clinical_site_ids' => [],
                'operational_site_ids' => [],
            ];
        $canViewClinical = $scope['can_view_clinical'];
        $canViewInterSite = $scope['can_view_inter_site'];
        $activeSedeId = $scope['active_sede_id'];
        $canViewPrescriptions = $scope['active_sede_id'] !== null
            && ($canViewClinical || ($user instanceof Usuario && $user->hasPermission('recipes.view')));
        $canViewDispensations = $scope['active_sede_id'] !== null
            && ($canViewClinical || ($user instanceof Usuario && $user->hasPermission('dispensations.view')));
        $canPrintPrescriptions = $canViewPrescriptions
            && $user instanceof Usuario
            && $user->hasPermission('recipes.print');
        $canPrintDispensations = $canViewDispensations
            && $user instanceof Usuario
            && $user->hasPermission('dispensations.print');
        $canViewAuthorizedPeople = $scope['active_sede_id'] !== null
            && $user instanceof Usuario
            && $user->hasPermission('authorized-people.view');
        $canManageAuthorizedPeople = $scope['active_sede_id'] !== null
            && $user instanceof Usuario
            && $user->hasPermission('authorized-people.manage');
        $canRegisterIntake = $scope['active_sede_id'] !== null
            && $user instanceof Usuario
            && $user->hasPermission('patients.intakes.register');
        $availableSiteIds = $canViewClinical
            ? $scope['clinical_site_ids']
            : $scope['operational_site_ids'];
        $allowedRecordTypes = [];
        if ($canViewClinical) {
            $allowedRecordTypes = ['ingreso', 'antecedente'];
        }
        if ($canViewPrescriptions) {
            $allowedRecordTypes[] = 'receta';
        }
        if ($canViewDispensations) {
            $allowedRecordTypes[] = 'dispensacion';
        }
        $filters = $request->validate([
            'sede_id' => ['nullable', 'integer', Rule::in($availableSiteIds)],
            'tipo_registro' => ['nullable', Rule::in($allowedRecordTypes)],
        ]);
        $selectedSiteIds = isset($filters['sede_id'])
            ? [(int) $filters['sede_id']]
            : $availableSiteIds;
        $siteOptions = DB::table('sedes')
            ->whereIn('sede_id', $availableSiteIds)
            ->orderBy('nombre')
            ->get(['sede_id', 'nombre']);
        $activeSedeName = $siteOptions->firstWhere('sede_id', $activeSedeId)?->nombre;
        $historyFilterUrl = $recordAccess->signedRoute(
            'patients.file',
            'fichas',
            $ficha->public_id,
            ['fichaPublicId' => $ficha->public_id],
            $request
        );
        $historyFilterQuery = [];
        parse_str((string) parse_url($historyFilterUrl, PHP_URL_QUERY), $historyFilterQuery);
        $historyFilterAction = route('patients.file', ['fichaPublicId' => $ficha->public_id], false);
        $historyFilterParameters = array_intersect_key(
            $historyFilterQuery,
            array_flip(['contexto', 'expires', 'signature'])
        );
        $showIntakes = ! isset($filters['tipo_registro']) || $filters['tipo_registro'] === 'ingreso';
        $showBackgrounds = ! isset($filters['tipo_registro']) || $filters['tipo_registro'] === 'antecedente';
        $showPrescriptions = ! isset($filters['tipo_registro']) || $filters['tipo_registro'] === 'receta';
        $showDispensations = ! isset($filters['tipo_registro']) || $filters['tipo_registro'] === 'dispensacion';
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
        $intakes = $canViewClinical
            && $showIntakes
            ? DB::table('ingresos_pacientes')
                ->join('sedes', 'sedes.sede_id', '=', 'ingresos_pacientes.sede_id')
                ->join('usuarios as intake_registrador', 'intake_registrador.rut', '=', 'ingresos_pacientes.registrado_por_rut')
                ->leftJoin('usuarios as intake_atendedor', 'intake_atendedor.rut', '=', 'ingresos_pacientes.atendido_por_rut')
                ->where('ingresos_pacientes.paciente_rut', $patientRut)
                ->whereIn('ingresos_pacientes.sede_id', $selectedSiteIds)
                ->orderByDesc('ingresos_pacientes.fecha_hora_ingreso')
                ->orderByDesc('ingresos_pacientes.ingreso_id')
                ->get([
                    'ingresos_pacientes.ingreso_id',
                    'ingresos_pacientes.public_id',
                    'ingresos_pacientes.sede_id',
                    'ingresos_pacientes.fecha_hora_ingreso',
                    'sedes.nombre as sede_nombre',
                    PersonName::expression('intake_registrador', 'registrado_por'),
                    PersonName::expression('intake_atendedor', 'atendido_por'),
                ])
            : collect();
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

        if ($canViewClinical && $showBackgrounds) {
            $backgroundVersions = DB::table('antecedentes_pacientes')
                ->join('sedes', 'sedes.sede_id', '=', 'antecedentes_pacientes.sede_id')
                ->join('usuarios as background_registrador', 'background_registrador.rut', '=', 'antecedentes_pacientes.registrado_por_rut')
                ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
                ->where('antecedentes_pacientes.paciente_rut', $patientRut)
                ->whereIn('antecedentes_pacientes.sede_id', $selectedSiteIds)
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
                ->whereIn('programas_salud.sede_id', $selectedSiteIds)
                ->whereDate('paciente_programa.fecha_inicio', '<=', $today)
                ->where(fn ($query) => $query->whereNull('paciente_programa.fecha_termino')->orWhereDate('paciente_programa.fecha_termino', '>=', $today))
                ->orderBy('programas_salud.nombre')
                ->get([
                    'programas_salud.nombre', 'sedes.nombre as sede_nombre',
                    'paciente_programa.fecha_inicio', 'paciente_programa.fecha_termino',
                ]);
        }

        $prescriptions = $canViewPrescriptions
            && $showPrescriptions
            ? DB::table('recetas')
                ->join('personal_salud', 'personal_salud.rut', '=', 'recetas.profesional_rut')
                ->leftJoin('sedes', 'sedes.sede_id', '=', 'recetas.sede_id')
                ->where('recetas.ficha_id', $fichaId)
                ->whereIn('recetas.sede_id', $selectedSiteIds)
                ->orderByDesc('recetas.fecha_registro')
                ->orderByDesc('recetas.receta_id')
                ->get([
                    'recetas.receta_id',
                    'recetas.public_id',
                    'recetas.sede_id',
                    'recetas.numero_receta',
                    'recetas.fecha_emision',
                    'recetas.fecha_vencimiento',
                    'recetas.fecha_registro',
                    'recetas.tipo_receta',
                    'recetas.estado',
                    'recetas.estado_ficha',
                    'recetas.ingreso_id',
                    'recetas.consulta_id',
                    'sedes.nombre as sede_nombre',
                    PersonName::expression('personal_salud', 'profesional'),
                ])
            : collect();
        $prescriptionDetails = $canViewPrescriptions
            ? DB::table('receta_detalle')
                ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
                ->whereIn('receta_detalle.receta_id', $prescriptions->pluck('receta_id'))
                ->orderBy('productos.nombre')
                ->get([
                    'receta_detalle.receta_id',
                    'productos.nombre as producto',
                    'receta_detalle.cantidad_indicada',
                ])
                ->groupBy('receta_id')
            : collect();
        $prescriptions->each(function ($prescription) use ($prescriptionDetails) {
            $prescription->detalles = $prescriptionDetails->get($prescription->receta_id, collect());
        });

        $deliveries = $canViewDispensations
            && $showDispensations
            ? DB::table('entregas')
                ->join('usuarios', 'usuarios.rut', '=', 'entregas.usuario_rut')
                ->leftJoin('sedes', 'sedes.sede_id', '=', 'entregas.sede_id')
                ->leftJoin('personas_autorizadas', 'personas_autorizadas.persona_autorizada_id', '=', 'entregas.persona_autorizada_id')
                ->leftJoin('ordenes_entrega', 'ordenes_entrega.entrega_id', '=', 'entregas.entrega_id')
                ->where('entregas.ficha_id', $fichaId)
                ->whereIn('entregas.sede_id', $selectedSiteIds)
                ->orderByDesc('entregas.fecha_hora')
                ->orderByDesc('entregas.entrega_id')
                ->get([
                    'entregas.entrega_id',
                    'entregas.sede_id',
                    'entregas.fecha_hora',
                    'entregas.estado',
                    'entregas.estado_ficha',
                    'ordenes_entrega.orden_entrega_id',
                    'ordenes_entrega.public_id as orden_public_id',
                    'ordenes_entrega.numero_orden',
                    'sedes.nombre as sede_nombre',
                    PersonName::expression('usuarios', 'responsable'),
                    PersonName::expression('personas_autorizadas', 'persona_autorizada'),
                ])
            : collect();
        $deliveryDetails = $canViewDispensations
            ? DB::table('entrega_detalle')
                ->join('productos', 'productos.producto_id', '=', 'entrega_detalle.producto_id')
                ->whereIn('entrega_detalle.entrega_id', $deliveries->pluck('entrega_id'))
                ->orderBy('productos.nombre')
                ->get([
                    'entrega_detalle.entrega_id',
                    'productos.nombre as producto',
                    'entrega_detalle.cantidad',
                ])
                ->groupBy('entrega_id')
            : collect();
        $deliveries->each(function ($delivery) use ($deliveryDetails) {
            $delivery->detalles = $deliveryDetails->get($delivery->entrega_id, collect());
        });

        if ($canPrintPrescriptions) {
            $prescriptions->each(function ($prescription) use ($request, $recordAccess): void {
                if (! is_string($prescription->public_id) || $prescription->public_id === '') {
                    return;
                }
                $printRoute = $request->routeIs('api.v1.*')
                    ? 'api.v1.prescriptions.print'
                    : 'recipes.print';
                $printParameters = ['prescriptionPublicId' => $prescription->public_id];
                if (! $request->routeIs('api.v1.*')) {
                    $printParameters['vista_previa'] = '1';
                }
                $prescription->print_url = $recordAccess->signedRoute(
                    $printRoute,
                    'recetas',
                    $prescription->public_id,
                    $printParameters,
                    $request
                );
            });
        }
        if ($canPrintDispensations) {
            $deliveries->each(function ($delivery) use ($request, $recordAccess): void {
                if (! is_string($delivery->orden_public_id) || $delivery->orden_public_id === '') {
                    return;
                }
                $delivery->order_url = $recordAccess->signedRoute(
                    $request->routeIs('api.v1.*') ? 'api.v1.delivery-orders.show' : 'delivery-orders.receipt',
                    'entregas',
                    $delivery->orden_public_id,
                    ['orderPublicId' => $delivery->orden_public_id],
                    $request
                );
            });
        }

        $timeline = collect();
        $intakes->each(static function ($intake) use ($timeline): void {
            $timeline->push((object) [
                'fecha' => $intake->fecha_hora_ingreso,
                'tipo' => 'Ingreso',
                'sede' => $intake->sede_nombre,
                'responsable' => $intake->atendido_por ?: $intake->registrado_por,
                'detalle' => 'Atención asistencial',
                'url' => $intake->document_url,
                'action' => 'Ver ingreso',
            ]);
        });
        $backgroundVersions->each(static function ($version) use ($timeline): void {
            $timeline->push((object) [
                'fecha' => $version->created_at,
                'tipo' => 'Antecedentes',
                'sede' => $version->sede_nombre,
                'responsable' => $version->registrado_por,
                'detalle' => 'Versión de antecedentes de salud',
                'url' => null,
                'action' => null,
            ]);
        });
        $prescriptions->each(static function ($prescription) use ($timeline): void {
            $timeline->push((object) [
                'fecha' => $prescription->fecha_registro,
                'tipo' => 'Receta',
                'sede' => $prescription->sede_nombre,
                'responsable' => $prescription->profesional,
                'detalle' => $prescription->numero_receta,
                'url' => $prescription->print_url ?? null,
                'action' => 'Ver receta',
            ]);
        });
        $deliveries->each(static function ($delivery) use ($timeline): void {
            $timeline->push((object) [
                'fecha' => $delivery->fecha_hora,
                'tipo' => 'Dispensación',
                'sede' => $delivery->sede_nombre,
                'responsable' => $delivery->responsable,
                'detalle' => $delivery->numero_orden ?: 'Dispensación',
                'url' => $delivery->order_url ?? null,
                'action' => 'Ver comprobante',
            ]);
        });
        $timeline = $timeline->sortByDesc('fecha')->values();

        if ($scope['can_view_inter_site']) {
            $sourceSiteIds = $intakes->pluck('sede_id')
                ->merge($backgroundVersions->pluck('sede_id'))
                ->merge($prescriptions->pluck('sede_id'))
                ->merge($deliveries->pluck('sede_id'))
                ->map(static fn ($id): int => (int) $id)
                ->unique()
                ->values();
            if ($sourceSiteIds->contains(fn (int $siteId): bool => $siteId !== $scope['active_sede_id'])) {
                $audit->record('CONSULTA_HISTORIAL_CLINICO_INTERSEDE', 'fichas_pacientes', $fichaId, 'EXITOSO', [
                    'sede_contexto_id' => $scope['active_sede_id'],
                    'sedes_origen_id' => $sourceSiteIds->all(),
                    'contexto_ingreso_id' => $scope['context_intake_id'],
                ]);
            }
        }

        $data = compact(
            'patient',
            'prescriptions',
            'deliveries',
            'intakes',
            'backgroundVersions',
            'activePrograms',
            'authorizedPeople',
            'canViewClinical',
            'canViewInterSite',
            'canViewPrescriptions',
            'canViewDispensations',
            'canPrintPrescriptions',
            'canPrintDispensations',
            'canViewAuthorizedPeople',
            'canManageAuthorizedPeople',
            'intakeCreateUrl',
            'filters',
            'siteOptions',
            'historyFilterUrl',
            'historyFilterAction',
            'historyFilterParameters',
            'showIntakes',
            'showBackgrounds',
            'showPrescriptions',
            'showDispensations',
            'activeSedeId',
            'activeSedeName',
            'allowedRecordTypes',
            'timeline'
        );

        return $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('patients.file', $data);
    }

    public function intakeDocument(
        string $patientPublicId,
        string $intakePublicId,
        Request $request,
        ClinicalHistoryAccessService $clinicalHistory,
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
        $user = $request->user();
        abort_unless(
            $user instanceof Usuario
                && $clinicalHistory->scopeForPatient($user, (string) $patient->rut)['can_view_clinical']
                && $clinicalHistory->allowsRecordRead($user, (string) $patient->rut, (int) $intake->sede_id),
            404
        );

        $followUpSource = $intake->consulta_origen_id
            ? DB::table('consultas_medicas')
                ->join('ingresos_pacientes as source_intake', 'source_intake.ingreso_id', '=', 'consultas_medicas.ingreso_id')
                ->where('consultas_medicas.consulta_id', $intake->consulta_origen_id)
                ->whereIn(
                    'source_intake.sede_id',
                    $clinicalHistory->scopeForPatient($user, (string) $patient->rut)['clinical_site_ids']
                )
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
