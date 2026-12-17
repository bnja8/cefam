<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Prescriptions;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\PatientEmailNotificationService;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Prescriptions\TreatmentPlanService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class TreatmentController extends Controller
{
    public function index(Request $request, AuditLogger $audit, RecordAccessService $recordAccess): View
    {
        $this->authorizePermission('recipes.view', $audit, 'tratamientos');
        $user = $request->user();
        $canCreate = $user instanceof Usuario && $user->hasPermission('recipes.create');
        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(['ACTIVO', 'SUSPENDIDO', 'FINALIZADO', 'CANCELADO'])],
        ]);
        $query = app(SedeContext::class)->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
            ->join('pacientes', 'pacientes.rut', '=', 'tratamientos.paciente_rut')
            ->leftJoin('usuarios as responsable', 'responsable.rut', '=', 'tratamientos.responsable_rut')
            ->when($filters['estado'] ?? null, fn ($query, $state) => $query->where('tratamientos.estado', $state))
            ->when($filters['buscar'] ?? null, function ($query, string $search): void {
                $like = '%'.$search.'%';
                $query->where(function ($query) use ($like, $search): void {
                    $query->where('tratamientos.nombre', 'like', $like)
                        ->orWhere('tratamientos.objetivo', 'like', $like)
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'pacientes.rut', $search))
                        ->orWhere(fn ($nameQuery) => PersonName::whereMatches($nameQuery, 'pacientes', $search));
                });
            })
            ->orderByDesc('tratamientos.fecha_inicio')
            ->orderByDesc('tratamientos.tratamiento_id');
        $treatments = $query->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
            'tratamientos.tratamiento_id',
            'tratamientos.public_id',
            'tratamientos.paciente_rut',
            'tratamientos.nombre',
            'tratamientos.tipo_tratamiento',
            'tratamientos.objetivo',
            'tratamientos.fecha_inicio',
            'tratamientos.fecha_termino',
            'tratamientos.estado',
            PersonName::expression('pacientes', 'paciente'),
            PersonName::expression('responsable', 'responsable'),
        ])->withQueryString();
        $ids = $treatments->getCollection()->pluck('tratamiento_id')->all();
        $medicationCounts = DB::table('tratamiento_medicamentos')
            ->whereIn('tratamiento_id', $ids)
            ->select('tratamiento_id')
            ->selectRaw('COUNT(*) as total')
            ->groupBy('tratamiento_id')
            ->pluck('total', 'tratamiento_id');
        $treatments->getCollection()->each(function ($treatment) use ($medicationCounts, $recordAccess, $request): void {
            $treatment->medicamentos_count = (int) ($medicationCounts->get($treatment->tratamiento_id) ?? 0);
            $treatment->show_url = $recordAccess->signedRoute(
                'treatments.show',
                'tratamientos',
                $treatment->public_id,
                ['treatmentPublicId' => $treatment->public_id],
                $request
            );
        });

        return view('treatments.index', compact('treatments', 'filters', 'canCreate'));
    }

    public function show(
        string $treatmentPublicId,
        AuditLogger $audit
    ): View {
        $this->authorizePermission('recipes.view', $audit, 'tratamientos');
        $treatment = app(SedeContext::class)->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
            ->join('pacientes', 'pacientes.rut', '=', 'tratamientos.paciente_rut')
            ->leftJoin('usuarios as responsable', 'responsable.rut', '=', 'tratamientos.responsable_rut')
            ->where('tratamientos.public_id', $treatmentPublicId)
            ->first([
                'tratamientos.*',
                PersonName::expression('pacientes', 'paciente'),
                PersonName::expression('responsable', 'responsable'),
            ]);
        abort_unless($treatment, 404);

        $medications = DB::table('tratamiento_medicamentos')
            ->join('productos', 'productos.producto_id', '=', 'tratamiento_medicamentos.producto_id')
            ->leftJoin('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('tratamiento_medicamentos.tratamiento_id', $treatment->tratamiento_id)
            ->orderBy('tratamiento_medicamento_id')
            ->get([
                'tratamiento_medicamentos.*',
                'productos.nombre as producto',
                'unidades_medida.codigo as unidad_base_codigo',
            ]);
        $indications = DB::table('tratamiento_indicaciones')
            ->where('tratamiento_id', $treatment->tratamiento_id)
            ->orderBy('orden')
            ->get();
        $followups = DB::table('tratamiento_seguimientos')
            ->join('usuarios', 'usuarios.rut', '=', 'tratamiento_seguimientos.registrado_por_rut')
            ->where('tratamiento_seguimientos.tratamiento_id', $treatment->tratamiento_id)
            ->orderByDesc('tratamiento_seguimientos.created_at')
            ->limit(20)
            ->get([
                'tratamiento_seguimientos.*',
                PersonName::expression('usuarios', 'responsable'),
            ]);
        $originTreatment = $treatment->tratamiento_origen_id
            ? DB::table('tratamientos')
                ->where('tratamiento_id', $treatment->tratamiento_origen_id)
                ->where('sede_id', $treatment->sede_id)
                ->value('nombre')
            : null;

        return view('treatments.show', [
            'treatment' => $treatment,
            'medications' => $medications,
            'indications' => $indications,
            'followups' => $followups,
            'originTreatment' => $originTreatment,
            'administrationRoutes' => config('pharmacy.administration_routes'),
            'treatmentTypes' => [
                'FARMACOLOGICO' => 'Farmacológico',
                'NO_FARMACOLOGICO' => 'No farmacológico',
                'MIXTO' => 'Mixto',
                'SEGUIMIENTO' => 'Seguimiento o control',
            ],
        ]);
    }

    public function create(Request $request, AuditLogger $audit, TreatmentPlanService $treatmentPlans): View
    {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $selectedEpisode = null;
        if ($request->filled('ingreso_id')) {
            $sedeId = app(SedeContext::class)->writeSedeId();
            $selectedEpisode = DB::table('ingresos_pacientes')
                ->where('ingreso_id', $request->integer('ingreso_id'))
                ->where('sede_id', $sedeId)
                ->first([
                    'ingreso_id',
                    'paciente_rut',
                    'numero_ingreso',
                    'fecha_hora_ingreso',
                    'estado',
                ]);
            abort_unless($selectedEpisode, 404);
        }
        $patientRut = $selectedEpisode?->paciente_rut
            ?? old('paciente_rut', $request->query('paciente_rut'));
        $selectedPatient = $treatmentPlans->selectedPatient($patientRut);
        if ($selectedEpisode) {
            abort_unless($selectedPatient, 404);
        }

        return view('treatments.form', [
            'treatment' => null,
            'selectedPatient' => $selectedPatient,
            'selectedEpisode' => $selectedEpisode,
            'medications' => old('medicamentos', [[]]),
            'indications' => old('indicaciones', [['indicacion' => '']]),
            'followups' => collect(),
            'updateUrl' => null,
            'administrationRoutes' => config('pharmacy.administration_routes'),
        ]);
    }

    public function edit(
        Request $request,
        string $treatmentPublicId,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        TreatmentPlanService $treatmentPlans
    ): View {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $treatment = app(SedeContext::class)->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
            ->where('tratamientos.public_id', $treatmentPublicId)
            ->first();
        abort_unless($treatment, 404);
        $selectedEpisode = null;
        $selectedPatient = $treatmentPlans->selectedPatient($treatment->paciente_rut);
        $medications = DB::table('tratamiento_medicamentos')
            ->join('productos', 'productos.producto_id', '=', 'tratamiento_medicamentos.producto_id')
            ->where('tratamiento_medicamentos.tratamiento_id', $treatment->tratamiento_id)
            ->orderBy('tratamiento_medicamento_id')
            ->get([
                'tratamiento_medicamentos.*',
                'productos.nombre as producto',
            ]);
        $indications = DB::table('tratamiento_indicaciones')
            ->where('tratamiento_id', $treatment->tratamiento_id)
            ->orderBy('orden')
            ->get();
        $followups = DB::table('tratamiento_seguimientos')
            ->join('usuarios', 'usuarios.rut', '=', 'tratamiento_seguimientos.registrado_por_rut')
            ->where('tratamiento_seguimientos.tratamiento_id', $treatment->tratamiento_id)
            ->orderByDesc('tratamiento_seguimientos.created_at')
            ->limit(20)
            ->get([
                'tratamiento_seguimientos.*',
                PersonName::expression('usuarios', 'responsable'),
            ]);
        $updateUrl = $recordAccess->signedRoute(
            'treatments.update',
            'tratamientos',
            $treatment->public_id,
            ['treatmentPublicId' => $treatment->public_id],
            $request
        );

        $administrationRoutes = config('pharmacy.administration_routes');

        return view('treatments.form', compact(
            'treatment',
            'selectedPatient',
            'selectedEpisode',
            'medications',
            'indications',
            'followups',
            'updateUrl',
            'administrationRoutes'
        ));
    }

    public function patientOptions(Request $request, AuditLogger $audit, TreatmentPlanService $treatmentPlans): JsonResponse
    {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12'],
            'exclude_tratamiento_id' => ['nullable', 'integer'],
        ]);
        $patientRut = $treatmentPlans->resolvePatientRut($data['paciente_rut'], true);
        if ($patientRut === null) {
            throw ValidationException::withMessages([
                'paciente_rut' => 'El paciente seleccionado no está activo o dejó de estar disponible. Búscalo nuevamente y selecciónalo.',
            ]);
        }
        $data['paciente_rut'] = $patientRut;
        $sedeContext = app(SedeContext::class);
        $sedeId = $sedeContext->writeSedeId();
        $today = now()->toDateString();
        $episodes = $sedeContext->scope(DB::table('ingresos_pacientes'), 'ingresos_pacientes.sede_id')
            ->where('ingresos_pacientes.paciente_rut', $data['paciente_rut'])
            ->orderByDesc('ingresos_pacientes.fecha_hora_ingreso')
            ->get([
                'ingresos_pacientes.ingreso_id',
                'ingresos_pacientes.numero_ingreso',
                'ingresos_pacientes.fecha_hora_ingreso',
                'ingresos_pacientes.estado',
            ]);
        $treatments = $sedeContext->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
            ->where('tratamientos.paciente_rut', $data['paciente_rut'])
            ->where('tratamientos.estado', 'ACTIVO')
            ->whereDate('tratamientos.fecha_inicio', '<=', $today)
            ->where(fn ($query) => $query->whereNull('tratamientos.fecha_termino')->orWhereDate('tratamientos.fecha_termino', '>=', $today))
            ->when(
                ! empty($data['exclude_tratamiento_id']),
                fn ($query) => $query->where('tratamientos.tratamiento_id', '<>', $data['exclude_tratamiento_id'])
            )
            ->orderByDesc('tratamientos.fecha_inicio')
            ->get([
                'tratamientos.tratamiento_id',
                'tratamientos.nombre',
                'tratamientos.tipo_tratamiento',
                'tratamientos.fecha_inicio',
                'tratamientos.fecha_termino',
            ]);
        $medications = DB::table('tratamiento_medicamentos')
            ->join('productos', 'productos.producto_id', '=', 'tratamiento_medicamentos.producto_id')
            ->leftJoin('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->whereIn('tratamiento_medicamentos.tratamiento_id', $treatments->pluck('tratamiento_id'))
            ->orderBy('tratamiento_medicamento_id')
            ->get([
                'tratamiento_medicamentos.tratamiento_id',
                'tratamiento_medicamentos.producto_id',
                'tratamiento_medicamentos.unidades_por_toma',
                'tratamiento_medicamentos.via_administracion',
                'tratamiento_medicamentos.frecuencia',
                'tratamiento_medicamentos.horario',
                'tratamiento_medicamentos.fecha_inicio',
                'tratamiento_medicamentos.fecha_termino',
                'tratamiento_medicamentos.indicaciones',
                'productos.nombre as producto',
                'unidades_medida.codigo as unidad_base_codigo',
            ])
            ->groupBy('tratamiento_id');
        $treatments->each(function ($treatment) use ($medications): void {
            $treatment->medicamentos = $medications->get($treatment->tratamiento_id, collect())->values();
        });

        return response()->json([
            'episodios' => $episodes,
            'tratamientos' => $treatments,
            'sede_id' => $sedeId,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(
        Request $request,
        AuditLogger $audit,
        MedicalProfessionalService $professionals,
        PatientEmailNotificationService $patientEmails,
        TreatmentPlanService $treatmentPlans
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $treatmentId = $treatmentPlans->save($request, null, $audit, $professionals);
        $patientRut = (string) DB::table('tratamientos')->where('tratamiento_id', $treatmentId)->value('paciente_rut');
        $patientEmails->treatmentCreated($patientRut, $treatmentId);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Plan de tratamiento registrado.'], 201);
        }

        return redirect()->route('treatments.index')->with('status', 'Plan de tratamiento registrado.');
    }

    public function update(
        Request $request,
        string $treatmentPublicId,
        AuditLogger $audit,
        MedicalProfessionalService $professionals,
        TreatmentPlanService $treatmentPlans
    ): RedirectResponse {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $treatmentPlans->save($request, $treatmentPublicId, $audit, $professionals);

        return redirect()->route('treatments.index')->with('status', 'Plan de tratamiento actualizado.');
    }
}
