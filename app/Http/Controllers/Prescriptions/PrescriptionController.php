<?php

namespace App\Http\Controllers\Prescriptions;

use App\Http\Controllers\Controller;
use App\Rules\FourDigitDate;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\PatientFileService;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Patients\PatientRecordArchiver;
use App\Services\Notifications\PatientEmailNotificationService;
use App\Services\Prescriptions\PrescriptionQueryService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\Rut;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PrescriptionController extends Controller
{
    public function index(
        Request $request,
        PatientRecordArchiver $recordArchiver,
        PrescriptionQueryService $queries,
        AuditLogger $audit,
        RecordAccessService $recordAccess
    ): View|JsonResponse
    {
        $this->authorizePermission('recipes.view', $audit, 'recetas');
        $screen = $request->route('screen', 'list');
        if ($screen === 'create') {
            $data = [
                'screen' => 'create',
            ] + $queries->patientOptions(true);
            $selectedPatient = $data['selectedPatient'];
            $storeRoute = $request->routeIs('api.v1.*')
                ? 'api.v1.prescriptions.store'
                : 'recipes.store';
            $data['selectedPatientStoreUrl'] = $selectedPatient
                ? $recordAccess->signedRoute(
                    $storeRoute,
                    'pacientes',
                    $selectedPatient->public_id,
                    ['patientPublicId' => $selectedPatient->public_id],
                    $request
                )
                : null;

            return ($request->routeIs('api.v1.*') || $request->expectsJson())
                ? response()->json(['data' => $data])
                : view('prescriptions.index', $data);
        }

        $recordArchiver->archiveExpired();
        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(['VIGENTE', 'VENCIDA', 'UTILIZADA', 'ANULADA'])],
            'tipo_receta' => ['nullable', Rule::in(['ESTANDAR', 'RETENIDA'])],
        ]);

        $prescriptions = $queries->prescriptions($filters);
        $printRoute = $request->routeIs('api.v1.*')
            ? 'api.v1.prescriptions.print'
            : 'recipes.print';
        $prescriptions->getCollection()->each(function ($prescription) use ($request, $recordAccess, $printRoute): void {
            if (! is_string($prescription->public_id) || $prescription->public_id === '') {
                $prescription->print_url = null;

                return;
            }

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
        $confirmedPrescriptionId = (int) ($request->session()->pull('recipe_prescription_id') ?: 0);
        $confirmedPrescriptionPublicId = $confirmedPrescriptionId > 0
            ? DB::table('recetas')->where('receta_id', $confirmedPrescriptionId)->value('public_id')
            : null;
        $canPrintConfirmedPrescription = $request->user()?->hasPermission('recipes.print') ?? false;
        $confirmedPrescriptionPrintParameters = $confirmedPrescriptionPublicId
            ? ['prescriptionPublicId' => $confirmedPrescriptionPublicId]
            : [];
        if (! $request->routeIs('api.v1.*') && $confirmedPrescriptionPublicId) {
            $confirmedPrescriptionPrintParameters['vista_previa'] = '1';
        }
        $data = [
            'screen' => 'list',
            'prescriptions' => $prescriptions,
            'filters' => $filters,
            'confirmedPrescriptionId' => $confirmedPrescriptionId,
            'confirmedPrescriptionPublicId' => $confirmedPrescriptionPublicId,
            'confirmedPrescriptionPrintUrl' => $confirmedPrescriptionPublicId && $canPrintConfirmedPrescription
                ? $recordAccess->signedRoute(
                    $printRoute,
                    'recetas',
                    $confirmedPrescriptionPublicId,
                    $confirmedPrescriptionPrintParameters,
                    $request
                )
                : null,
            'confirmedPrescriptionPreviewUrl' => $confirmedPrescriptionPublicId && $canPrintConfirmedPrescription
                ? $recordAccess->signedRoute(
                    $printRoute,
                    'recetas',
                    $confirmedPrescriptionPublicId,
                    ['prescriptionPublicId' => $confirmedPrescriptionPublicId, 'vista_previa' => '1'],
                    $request
                )
                : null,
        ] + $queries->patientOptions(false);

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => $data])
            : view('prescriptions.index', $data);
    }

    public function createFromConsultation(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        PrescriptionQueryService $queries,
        MedicalProfessionalService $professionals,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('recipes.create', $audit, 'recetas');
        $context = $this->consultationContext(
            $request,
            $patientPublicId,
            $intakePublicId,
            $consultationPublicId,
            $professionals
        );
        $data = [
            'screen' => 'create',
            'consultationContext' => $context,
        ] + $queries->patientOptions(true, (string) $context->paciente_rut, (string) $context->profesional_rut);
        $data['selectedPatientStoreUrl'] = $recordAccess->signedRoute(
            'recipes.consultation.store',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            $request
        );

        return view('prescriptions.index', $data);
    }

    public function storeFromConsultation(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        MedicalProfessionalService $professionals,
        AuditLogger $audit,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        PatientEmailNotificationService $patientEmails
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('recipes.create', $audit, 'recetas');
        $context = $this->consultationContext(
            $request,
            $patientPublicId,
            $intakePublicId,
            $consultationPublicId,
            $professionals
        );
        $request->attributes->set('prescription_context', [
            'ingreso_id' => (int) $context->ingreso_id,
            'consulta_id' => (int) $context->consulta_id,
            'profesional_rut' => $context->profesional_rut,
            'usuario_rut' => (string) $context->usuario_rut,
        ]);

        return $this->store(
            $request,
            $patientPublicId,
            $audit,
            $patientFiles,
            $recordAccess,
            $professionals,
            $patientEmails
        );
    }

    public function searchProducts(Request $request, PrescriptionQueryService $queries): JsonResponse
    {
        $data = $request->validate([
            'q' => ['required', 'string', 'max:100'],
        ]);
        $term = trim($data['q']);
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        return response()->json($queries->searchProducts($term));
    }

    public function print(
        Request $request,
        string $prescriptionPublicId,
        PrescriptionQueryService $queries,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View|JsonResponse
    {
        $this->authorizePermission('recipes.print', $audit, 'recetas');
        $prescriptionId = DB::table('recetas')
            ->where('public_id', $prescriptionPublicId)
            ->value('receta_id');
        abort_unless($prescriptionId !== null, 404);
        $prescriptionId = (int) $prescriptionId;
        ['prescription' => $prescription, 'details' => $details] = $queries->printable($prescriptionId);
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $scope = $clinicalHistory->scopeForPatient($user, (string) $prescription->paciente_rut);
        if (! $clinicalHistory->allowsRecordRead($user, (string) $prescription->paciente_rut, (int) $prescription->sede_id)) {
            $clinicalHistory->recordDenied(
                $user,
                'recetas',
                $prescriptionId,
                (int) ($scope['active_sede_id'] ?? 0),
                (int) $prescription->sede_id,
                $audit
            );
        }
        if ($scope['can_view_inter_site'] && (int) $prescription->sede_id !== $scope['active_sede_id']) {
            $audit->record('CONSULTA_DOCUMENTO_CLINICO_INTERSEDE', 'recetas', $prescriptionId, 'EXITOSO', [
                'sede_contexto_id' => $scope['active_sede_id'],
                'sede_origen_id' => (int) $prescription->sede_id,
                'contexto_ingreso_id' => $scope['context_intake_id'],
            ]);
        }

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => compact('prescription', 'details')])
            : view('prescriptions.print', compact('prescription', 'details'));
    }

    // Valida y guarda un nuevo registro.
    public function store(
        Request $request,
        string $patientPublicId,
        AuditLogger $audit,
        PatientFileService $patientFiles,
        RecordAccessService $recordAccess,
        MedicalProfessionalService $medicalProfessionals,
        PatientEmailNotificationService $patientEmails
    ): RedirectResponse|JsonResponse
    {
        $this->authorizePermission('recipes.create', $audit, 'recetas');
        $patientRut = DB::table('pacientes')
            ->where('public_id', $patientPublicId)
            ->where('activo', true)
            ->value('rut');
        abort_unless(is_string($patientRut), 404);

        if ($request->filled('paciente_rut')
            && Rut::limpiarRut((string) $request->input('paciente_rut')) !== Rut::limpiarRut($patientRut)) {
            $audit->record('ACCESO_DENEGADO', 'pacientes', null, 'RECHAZADO', [
                'motivo' => 'IDENTIFICADOR_DE_PACIENTE_NO_COINCIDE',
                'ruta' => $request->route()?->getName(),
            ]);
            abort(403);
        }
        $request->merge(['paciente_rut' => $patientRut]);
        $sedeId = app(SedeContext::class)->writeSedeId();
        $activeSedeName = DB::table('sedes')->where('sede_id', $sedeId)->where('activa', true)->value('nombre');
        $submittedProfessionalRut = $request->input('profesional_rut');
        if (is_string($submittedProfessionalRut) && $submittedProfessionalRut !== '') {
            $canonicalProfessionalRut = DB::table('personal_salud')
                ->where('rut', $submittedProfessionalRut)
                ->where('activo', true)
                ->where('sede_id', $sedeId)
                ->value('rut');
            if (! is_string($canonicalProfessionalRut)) {
                // The dropdown normally submits the stored RUT; normalize only as a fallback for requests that submit punctuation differently.
                $normalizedProfessionalRut = Rut::limpiarRut($submittedProfessionalRut);
                $canonicalProfessionalRut = DB::table('personal_salud')
                    ->whereRaw("REPLACE(REPLACE(UPPER(rut), '.', ''), '-', '') = ?", [$normalizedProfessionalRut])
                    ->where('activo', true)
                    ->where('sede_id', $sedeId)
                    ->value('rut');
            }
            if (is_string($canonicalProfessionalRut)) {
                $request->merge(['profesional_rut' => $canonicalProfessionalRut]);
            }
        }
        $prescriptionContext = $request->attributes->get('prescription_context');
        if ($prescriptionContext !== null && ! is_array($prescriptionContext)) {
            abort(403);
        }
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $creatorRut = (string) $user->getAuthIdentifier();
        $request->merge(['fecha_emision' => now()->toDateString()]);

        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12', 'exists:pacientes,rut,activo,1'],
            'profesional_rut' => [
                'required',
                'string',
                'max:12',
                Rule::exists('personal_salud', 'rut')->where(fn ($query) => $query->where('activo', true)->where('sede_id', $sedeId)),
            ],
            'fecha_emision' => ['required', 'bail', new FourDigitDate(), 'before_or_equal:today'],
            'fecha_vencimiento' => ['required', 'bail', new FourDigitDate(), 'after_or_equal:fecha_emision'],
            'tipo_receta' => ['required', 'in:ESTANDAR,RETENIDA'],
            'observacion' => ['nullable', 'string', 'max:2000'],
            'tratamiento_id' => ['nullable', 'integer', 'exists:tratamientos,tratamiento_id'],
            'detalles' => ['required', 'array', 'min:1', 'max:30'],
            'detalles.*.producto_id' => ['required', 'integer', 'distinct', Rule::exists('productos', 'producto_id')->where('activo', true)],
            'detalles.*.cantidad_indicada' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'detalles.*.unidades_por_toma' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'detalles.*.duracion_dias' => ['required', 'integer', 'min:1', 'max:365'],
            'detalles.*.es_sos' => ['prohibited'],
            'detalles.*.dosis' => ['nullable', 'string', 'max:100'],
            'detalles.*.frecuencia' => ['required', 'string', 'max:100'],
            'detalles.*.horario' => ['nullable', 'date_format:H:i'],
            'detalles.*.indicaciones' => ['nullable', 'string', 'max:1000'],
        ], [
            'paciente_rut.exists' => 'El paciente seleccionado ya no está activo o disponible.',
            'profesional_rut.exists' => 'El profesional debe estar activo y asociado a '.($activeSedeName ?: 'la sede operativa').'. Revisa su estado y sede en Personal por sede.',
            'tratamiento_id.exists' => 'El plan de tratamiento seleccionado ya no existe. Selecciona otro plan.',
            'detalles.*.producto_id.exists' => 'El medicamento seleccionado no está activo en el catálogo compartido. Búscalo nuevamente.',
        ]);
        if (is_array($prescriptionContext)
            && $prescriptionContext['profesional_rut'] !== null
            && (string) $data['profesional_rut'] !== (string) $prescriptionContext['profesional_rut']) {
            throw ValidationException::withMessages([
                'profesional_rut' => 'La receta contextual debe ser emitida por el profesional asignado a la consulta.',
            ]);
        }

        $result = DB::transaction(function () use (
            $data,
            $audit,
            $patientFiles,
            $medicalProfessionals,
            $prescriptionContext,
            $user,
            $creatorRut,
            $sedeId
        ) {
            $patientIsActive = DB::table('pacientes')
                ->where('rut', $data['paciente_rut'])
                ->where('activo', true)
                ->lockForUpdate()
                ->first(['rut']);
            if (! $patientIsActive) {
                throw ValidationException::withMessages(['paciente_rut' => 'El paciente no está activo.']);
            }
            if (! empty($data['tratamiento_id'])) {
                $treatment = DB::table('tratamientos')
                    ->where('tratamiento_id', $data['tratamiento_id'])
                    ->where('paciente_rut', $data['paciente_rut'])
                    ->where('sede_id', $sedeId)
                    ->where('estado', 'ACTIVO')
                    ->whereDate('fecha_inicio', '<=', $data['fecha_emision'])
                    ->where(fn ($query) => $query->whereNull('fecha_termino')->orWhereDate('fecha_termino', '>=', $data['fecha_emision']))
                    ->lockForUpdate()
                    ->first(['tratamiento_id']);
                if (! $treatment) {
                    throw ValidationException::withMessages([
                        'tratamiento_id' => 'Selecciona un plan activo del paciente y de la sede, vigente en la fecha de emisión.',
                    ]);
                }
            }
            $fichaId = $patientFiles->ensureForPatient($data['paciente_rut']);
            if (is_array($prescriptionContext)) {
                $professional = $medicalProfessionals->forAttendingUser($user, $sedeId, true);
                $intake = DB::table('ingresos_pacientes')
                    ->where('ingreso_id', $prescriptionContext['ingreso_id'])
                    ->where('paciente_rut', $data['paciente_rut'])
                    ->where('sede_id', $sedeId)
                    ->where('estado', 'EN_CONSULTA')
                    ->where('atendido_por_rut', $creatorRut)
                    ->lockForUpdate()
                    ->first(['ingreso_id']);
                $consultation = DB::table('consultas_medicas')
                    ->where('consulta_id', $prescriptionContext['consulta_id'])
                    ->where('ingreso_id', $prescriptionContext['ingreso_id'])
                    ->where('sede_id', $sedeId)
                    ->when(
                        $professional !== null,
                        fn ($query) => $query->where('profesional_rut', $professional->rut),
                        fn ($query) => $query->whereNull('profesional_rut')
                    )
                    ->where('usuario_rut', $creatorRut)
                    ->where('estado', 'BORRADOR')
                    ->lockForUpdate()
                    ->first(['consulta_id']);
                if (! $intake || ! $consultation
                    || ($professional !== null
                        && (string) $professional->rut !== (string) $prescriptionContext['profesional_rut'])) {
                    throw ValidationException::withMessages([
                        'consulta' => 'La consulta ya no está activa o asignada a este usuario.',
                    ]);
                }
            }
            $professionalIsActive = DB::table('personal_salud')
                ->where('rut', $data['profesional_rut'])
                ->where('activo', true)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['rut']);
            if (! $professionalIsActive) {
                throw ValidationException::withMessages(['profesional_rut' => 'El profesional no está activo.']);
            }
            $products = [];
            foreach ($data['detalles'] as $detail) {
                $product = DB::table('productos')
                    ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
                    ->leftJoin('formas_farmaceuticas', 'formas_farmaceuticas.forma_farmaceutica_id', '=', 'productos.forma_farmaceutica_id')
                    ->where('productos.producto_id', $detail['producto_id'])
                    ->where('productos.activo', true)
                    ->lockForUpdate()
                    ->first([
                        'productos.producto_id',
                        'productos.nombre',
                        'productos.tipo_producto',
                        'productos.via_administracion',
                        'formas_farmaceuticas.nombre as forma_farmaceutica',
                        'unidades_medida.codigo as unidad_base_codigo',
                    ]);
                if (! $product || $product->tipo_producto !== 'MEDICAMENTO') {
                    throw ValidationException::withMessages(['detalles' => 'La receta solo puede incluir medicamentos activos con unidad base configurada.']);
                }
                $products[$detail['producto_id']] = $product;
            }
            $concentrations = DB::table('productos_principios_activos')
                ->join('principios_activos', 'principios_activos.principio_activo_id', '=', 'productos_principios_activos.principio_activo_id')
                ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos_principios_activos.concentracion_unidad_id')
                ->whereIn('productos_principios_activos.producto_id', array_keys($products))
                ->orderBy('productos_principios_activos.principio_activo_id')
                ->get([
                    'productos_principios_activos.producto_id',
                    'principios_activos.nombre',
                    'productos_principios_activos.concentracion_cantidad',
                    'unidades_medida.codigo as unidad',
                ])
                ->groupBy('producto_id')
                ->map(fn ($ingredients) => $ingredients->map(
                    fn ($ingredient) => rtrim(rtrim(number_format((float) $ingredient->concentracion_cantidad, 4, '.', ''), '0'), '.').' '.$ingredient->unidad.' '.$ingredient->nombre
                )->implode('; '));

            $folio = 'REC-'.now()->format('Y').'-'.Str::upper((string) Str::uuid());
            $prescriptionId = DB::table('recetas')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'paciente_rut' => $data['paciente_rut'],
                'ficha_id' => $fichaId,
                'ingreso_id' => is_array($prescriptionContext) ? $prescriptionContext['ingreso_id'] : null,
                'consulta_id' => is_array($prescriptionContext) ? $prescriptionContext['consulta_id'] : null,
                'profesional_rut' => $data['profesional_rut'],
                'creado_por_rut' => $creatorRut,
                'sede_id' => $sedeId,
                'tratamiento_id' => $data['tratamiento_id'] ?? null,
                'numero_receta' => $folio,
                'fecha_emision' => $data['fecha_emision'],
                'fecha_vencimiento' => $data['fecha_vencimiento'],
                'tipo_receta' => $data['tipo_receta'],
                'estado' => $data['fecha_vencimiento'] < now()->toDateString() ? 'VENCIDA' : 'VIGENTE',
                'fecha_registro' => now(),
                'estado_ficha' => 'RECIENTE',
                'observacion' => $data['observacion'] ?? null,
            ]);

            foreach ($data['detalles'] as $detail) {
                $product = $products[$detail['producto_id']];
                $dose = $detail['dosis'] ?? null;
                if (! $dose && isset($detail['unidades_por_toma'])) {
                    $doseAmount = rtrim(rtrim(number_format((float) $detail['unidades_por_toma'], 2, '.', ''), '0'), '.');
                    $dose = $doseAmount.' '.$product->unidad_base_codigo;
                }
                DB::table('receta_detalle')->insert([
                    'receta_id' => $prescriptionId,
                    'producto_id' => $detail['producto_id'],
                    'via_administracion' => $product->via_administracion,
                    'dosis' => $dose,
                    'frecuencia' => $detail['frecuencia'],
                    'cantidad_indicada' => $detail['cantidad_indicada'],
                    'unidades_por_toma' => $detail['unidades_por_toma'] ?? null,
                    'duracion_dias' => $detail['duracion_dias'],
                    'horario' => $detail['horario'] ?? null,
                    'es_sos' => false,
                    'indicaciones' => $detail['indicaciones'] ?? null,
                    'producto_nombre_snapshot' => $product->nombre,
                    'producto_concentracion_snapshot' => $concentrations->get($product->producto_id),
                    'producto_forma_snapshot' => $product->forma_farmaceutica,
                ]);
            }

            $audit->record('CREACION', 'recetas', $prescriptionId, 'EXITOSO', [
                'numero_receta' => $folio,
                'creado_por_rut' => $creatorRut,
                'paciente_rut' => $data['paciente_rut'],
                'detalle_count' => count($data['detalles']),
                'ingreso_id' => is_array($prescriptionContext) ? $prescriptionContext['ingreso_id'] : null,
                'consulta_id' => is_array($prescriptionContext) ? $prescriptionContext['consulta_id'] : null,
                'tratamiento_id' => $data['tratamiento_id'] ?? null,
            ]);

            return [
                'receta_id' => $prescriptionId,
                'numero_receta' => $folio,
                'tratamiento_id' => $data['tratamiento_id'] ?? null,
            ];
        });
        $patientEmails->prescriptionCreated($patientRut, (int) $result['receta_id']);

        if ($request->routeIs('api.v1.*') || $request->expectsJson()) {
            $publicId = DB::table('recetas')->where('receta_id', $result['receta_id'])->value('public_id');
            return response()->json(['data' => [
                ...$result,
                'public_id' => $publicId,
                'print_url' => $recordAccess->signedRoute(
                    'api.v1.prescriptions.print',
                    'recetas',
                    $publicId,
                    ['prescriptionPublicId' => $publicId],
                    $request
                ),
                'message' => $result['tratamiento_id']
                    ? 'Receta registrada y vinculada al plan seleccionado.'
                    : 'Receta registrada correctamente.',
            ]], 201);
        }

        if (is_array($prescriptionContext)) {
            return redirect()->to($recordAccess->signedRoute(
                'patients.consultations.show',
                'ingresos_pacientes',
                $request->route('intakePublicId'),
                [
                    'patientPublicId' => $patientPublicId,
                    'intakePublicId' => $request->route('intakePublicId'),
                    'consultationPublicId' => $request->route('consultationPublicId'),
                ],
                $request
            ))->with('status', 'Receta registrada y asociada al episodio clínico.');
        }

        return redirect()->route('recipes.index')
                ->with('recipe_prescription_id', $result['receta_id'])
                ->with('status', 'Receta '.$result['numero_receta'].' registrada correctamente.');
    }

    private function consultationContext(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        MedicalProfessionalService $professionals
    ): object {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $userId = (string) $user->getAuthIdentifier();
        $sedeId = app(SedeContext::class)->writeSedeId();
        $professional = $professionals->forAttendingUser($user, $sedeId);
        $patient = DB::table('pacientes')
            ->where('public_id', $patientPublicId)
            ->where('activo', true)
            ->first([
                'rut',
                'public_id',
                PersonName::expression('pacientes', 'nombre_completo'),
            ]);
        abort_unless($patient, 404);

        $intake = DB::table('ingresos_pacientes')
            ->where('public_id', $intakePublicId)
            ->where('paciente_rut', $patient->rut)
            ->where('sede_id', $sedeId)
            ->where('estado', 'EN_CONSULTA')
            ->where('atendido_por_rut', $userId)
            ->first(['ingreso_id', 'numero_ingreso']);
        abort_unless($intake, 404);

        $consultation = DB::table('consultas_medicas')
            ->where('public_id', $consultationPublicId)
            ->where('ingreso_id', $intake->ingreso_id)
            ->where('sede_id', $sedeId)
            ->when(
                $professional !== null,
                fn ($query) => $query->where('profesional_rut', $professional->rut),
                fn ($query) => $query->whereNull('profesional_rut')
            )
            ->where('usuario_rut', $userId)
            ->where('estado', 'BORRADOR')
            ->first(['consulta_id']);
        abort_unless($consultation, 404);

        $professionalName = $professional === null
            ? null
            : DB::table('personal_salud')
                ->where('rut', $professional->rut)
                ->first([PersonName::expression('personal_salud', 'nombre_completo')]);

        return (object) [
            'paciente_rut' => (string) $patient->rut,
            'paciente_nombre' => $patient->nombre_completo,
            'ingreso_id' => (int) $intake->ingreso_id,
            'numero_ingreso' => $intake->numero_ingreso,
            'consulta_id' => (int) $consultation->consulta_id,
            'profesional_rut' => $professional?->rut,
            'profesional_nombre' => $professionalName?->nombre_completo ?? 'Elige un profesional médico activo',
            'usuario_rut' => $userId,
        ];
    }
}
