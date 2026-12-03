<?php

namespace App\Http\Controllers\Prescriptions;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Patients\MedicalProfessionalService;
use App\Services\Notifications\PatientEmailNotificationService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
        $treatments = $query->paginate(15, [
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

    public function create(Request $request, AuditLogger $audit): View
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
        $selectedPatient = $this->selectedPatient($patientRut);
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
        RecordAccessService $recordAccess
    ): View {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $treatment = app(SedeContext::class)->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
            ->where('tratamientos.public_id', $treatmentPublicId)
            ->first();
        abort_unless($treatment, 404);
        $selectedEpisode = null;
        $selectedPatient = $this->selectedPatient($treatment->paciente_rut);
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

    public function patientOptions(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12'],
            'exclude_tratamiento_id' => ['nullable', 'integer'],
        ]);
        $patientRut = $this->resolvePatientRut($data['paciente_rut'], true);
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
        PatientEmailNotificationService $patientEmails
    ): RedirectResponse|JsonResponse {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $treatmentId = $this->save($request, null, $audit, $professionals);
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
        MedicalProfessionalService $professionals
    ): RedirectResponse {
        $this->authorizePermission('recipes.create', $audit, 'tratamientos');
        $this->save($request, $treatmentPublicId, $audit, $professionals);

        return redirect()->route('treatments.index')->with('status', 'Plan de tratamiento actualizado.');
    }

    private function save(
        Request $request,
        ?string $treatmentPublicId,
        AuditLogger $audit,
        MedicalProfessionalService $professionals
    ): int {
        $sedeContext = app(SedeContext::class);
        $sedeId = $sedeContext->writeSedeId();
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12'],
            'ingreso_id' => ['nullable', 'integer'],
            'tratamiento_origen_id' => ['nullable', 'integer'],
            'nombre' => ['required', 'string', 'max:500'],
            'tipo_tratamiento' => ['required', Rule::in(['FARMACOLOGICO', 'NO_FARMACOLOGICO', 'MIXTO', 'SEGUIMIENTO'])],
            'objetivo' => ['required', 'string', 'max:4000'],
            'fecha_inicio' => ['required', 'bail', new FourDigitDate],
            'fecha_termino' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:fecha_inicio'],
            'estado' => [$treatmentPublicId ? 'required' : 'nullable', Rule::in(['ACTIVO', 'SUSPENDIDO', 'FINALIZADO', 'CANCELADO'])],
            'medicamentos' => ['nullable', 'array', 'max:30'],
            'medicamentos.*.producto_id' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'integer', 'distinct'],
            'medicamentos.*.unidades_por_toma' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'numeric', 'decimal:0,2', 'gt:0'],
            'medicamentos.*.via_administracion' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'string', Rule::in(array_keys(config('pharmacy.administration_routes')))],
            'medicamentos.*.frecuencia' => ['required_if:tipo_tratamiento,FARMACOLOGICO,MIXTO', 'string', 'max:100'],
            'medicamentos.*.fecha_inicio' => ['nullable', 'bail', new FourDigitDate],
            'medicamentos.*.fecha_termino' => ['nullable', 'bail', new FourDigitDate],
            'medicamentos.*.indicaciones' => ['nullable', 'string', 'max:1000'],
            'indicaciones' => ['nullable', 'array', 'max:30'],
            'indicaciones.*.indicacion' => ['required_if:tipo_tratamiento,NO_FARMACOLOGICO,MIXTO', 'string', 'max:2000'],
            'frecuencia_seguimiento' => ['nullable', 'string', 'max:120'],
            'proximo_control' => ['nullable', 'bail', new FourDigitDate],
            'observaciones' => ['nullable', 'string', 'max:4000'],
        ]);
        $patientRut = $this->resolvePatientRut($data['paciente_rut']);
        if ($patientRut === null) {
            throw ValidationException::withMessages([
                'paciente_rut' => 'El paciente seleccionado no está activo o dejó de estar disponible. Búscalo nuevamente y selecciónalo.',
            ]);
        }
        $data['paciente_rut'] = $patientRut;
        $hasMedicationPlan = in_array($data['tipo_tratamiento'], ['FARMACOLOGICO', 'MIXTO'], true);
        $hasNonPharmacologicalPlan = in_array($data['tipo_tratamiento'], ['NO_FARMACOLOGICO', 'MIXTO'], true);
        $medications = array_values(array_filter($data['medicamentos'] ?? [], fn ($row) => ! empty($row['producto_id'])));
        $indications = array_values(array_filter(
            $data['indicaciones'] ?? [],
            fn ($row) => trim((string) ($row['indicacion'] ?? '')) !== ''
        ));
        if ($hasMedicationPlan && $medications === []) {
            throw ValidationException::withMessages(['medicamentos' => 'Agrega al menos un medicamento para este tipo de tratamiento.']);
        }
        if ($hasNonPharmacologicalPlan && $indications === []) {
            throw ValidationException::withMessages(['indicaciones' => 'Agrega al menos una indicación para este tipo de tratamiento.']);
        }
        if (! $hasMedicationPlan && $medications !== []) {
            throw ValidationException::withMessages(['medicamentos' => 'Este tipo de tratamiento no admite componentes farmacológicos.']);
        }
        foreach ($medications as $index => $medication) {
            if (($medication['fecha_inicio'] ?? null) && ($medication['fecha_termino'] ?? null)
                && $medication['fecha_termino'] < $medication['fecha_inicio']) {
                throw ValidationException::withMessages(["medicamentos.{$index}.fecha_termino" => 'La fecha de término debe ser posterior al inicio.']);
            }
        }

        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $userRut = (string) $user->getAuthIdentifier();
        $professional = $professionals->findForSite($user, $sedeId);

        return DB::transaction(function () use (
            $data,
            $medications,
            $indications,
            $sedeId,
            $userRut,
            $professional,
            $treatmentPublicId,
            $audit,
            $sedeContext
        ): int {
            $patient = DB::table('pacientes')
                ->where('rut', $data['paciente_rut'])
                ->where('activo', true)
                ->lockForUpdate()
                ->first(['rut']);
            if (! $patient) {
                throw ValidationException::withMessages([
                    'paciente_rut' => 'El paciente seleccionado ya no está activo. Actualiza su ficha y vuelve a seleccionarlo.',
                ]);
            }
            if (! empty($data['ingreso_id'])) {
                $episode = $sedeContext->scope(DB::table('ingresos_pacientes'), 'ingresos_pacientes.sede_id')
                    ->where('ingreso_id', $data['ingreso_id'])
                    ->where('paciente_rut', $data['paciente_rut'])
                    ->lockForUpdate()
                    ->first(['ingreso_id']);
                if (! $episode) {
                    throw ValidationException::withMessages(['ingreso_id' => 'El episodio no corresponde al paciente o a la sede activa.']);
                }
            }
            $productIds = array_values(array_unique(array_map('intval', array_column($medications, 'producto_id'))));
            $products = $productIds === [] ? collect() : DB::table('productos')
                ->whereIn('productos.producto_id', $productIds)
                ->where('productos.activo', true)
                ->where('productos.tipo_producto', 'MEDICAMENTO')
                ->lockForUpdate()
                ->get(['productos.producto_id'])
                ->keyBy('producto_id');
            if ($products->count() !== count($productIds)) {
                throw ValidationException::withMessages(['medicamentos' => 'Selecciona medicamentos activos del catálogo de la sede.']);
            }

            $existing = null;
            if ($treatmentPublicId !== null) {
                $existing = $sedeContext->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
                    ->where('tratamientos.public_id', $treatmentPublicId)
                    ->lockForUpdate()
                    ->first();
                abort_unless($existing, 404);
                if ((string) $existing->paciente_rut !== (string) $data['paciente_rut']) {
                    throw ValidationException::withMessages(['paciente_rut' => 'No se puede cambiar el paciente de un plan de tratamiento existente.']);
                }
            }
            if (! empty($data['tratamiento_origen_id'])) {
                $origin = $sedeContext->scope(DB::table('tratamientos'), 'tratamientos.sede_id')
                    ->where('tratamientos.tratamiento_id', $data['tratamiento_origen_id'])
                    ->where('tratamientos.paciente_rut', $data['paciente_rut'])
                    ->where('tratamientos.estado', 'ACTIVO')
                    ->whereDate('tratamientos.fecha_inicio', '<=', now()->toDateString())
                    ->where(fn ($query) => $query->whereNull('tratamientos.fecha_termino')
                        ->orWhereDate('tratamientos.fecha_termino', '>=', now()->toDateString()))
                    ->lockForUpdate()
                    ->first(['tratamientos.tratamiento_id', 'tratamientos.tratamiento_origen_id']);
                if (! $origin) {
                    throw ValidationException::withMessages([
                        'tratamiento_origen_id' => 'Selecciona un tratamiento vigente del mismo paciente y de la sede activa.',
                    ]);
                }

                $currentTreatmentId = $existing ? (int) $existing->tratamiento_id : null;
                $ancestorId = (int) $origin->tratamiento_id;
                $visitedIds = [];
                while ($currentTreatmentId !== null) {
                    if ($ancestorId === $currentTreatmentId) {
                        throw ValidationException::withMessages([
                            'tratamiento_origen_id' => 'No se puede asociar un plan consigo mismo ni con uno de sus seguimientos.',
                        ]);
                    }
                    if (in_array($ancestorId, $visitedIds, true)) {
                        break;
                    }
                    $visitedIds[] = $ancestorId;
                    $ancestorId = (int) DB::table('tratamientos')
                        ->where('tratamiento_id', $ancestorId)
                        ->value('tratamiento_origen_id');
                    if ($ancestorId === 0) {
                        break;
                    }
                }
            }
            $state = $data['estado'] ?? 'ACTIVO';
            $values = [
                'paciente_rut' => $data['paciente_rut'],
                'descripcion' => $data['nombre'].' — '.$data['objetivo'],
                'nombre' => $data['nombre'],
                'tipo_tratamiento' => $data['tipo_tratamiento'],
                'objetivo' => $data['objetivo'],
                'ingreso_id' => $data['ingreso_id'] ?? null,
                'tratamiento_origen_id' => array_key_exists('tratamiento_origen_id', $data)
                    ? $data['tratamiento_origen_id']
                    : ($existing->tratamiento_origen_id ?? null),
                'responsable_rut' => $userRut,
                'profesional_rut' => $professional->rut ?? null,
                'fecha_inicio' => $data['fecha_inicio'],
                'fecha_termino' => $data['fecha_termino'] ?? null,
                'frecuencia_seguimiento' => $data['frecuencia_seguimiento'] ?? null,
                'proximo_control' => $data['proximo_control'] ?? null,
                'observaciones' => $data['observaciones'] ?? null,
                'estado' => $state,
                'activo' => $state === 'ACTIVO',
                'sede_id' => $sedeId,
            ];
            if ($existing) {
                DB::table('tratamientos')->where('tratamiento_id', $existing->tratamiento_id)->update($values);
                $treatmentId = (int) $existing->tratamiento_id;
                DB::table('tratamiento_medicamentos')->where('tratamiento_id', $treatmentId)->delete();
                DB::table('tratamiento_indicaciones')->where('tratamiento_id', $treatmentId)->delete();
                $action = 'ACTUALIZACION';
            } else {
                $treatmentId = DB::table('tratamientos')->insertGetId([
                    ...$values,
                    'public_id' => (string) Str::uuid(),
                ]);
                $action = 'CREACION';
            }

            foreach ($medications as $medication) {
                DB::table('tratamiento_medicamentos')->insert([
                    'tratamiento_id' => $treatmentId,
                    'producto_id' => $medication['producto_id'],
                    'unidades_por_toma' => $medication['unidades_por_toma'],
                    'via_administracion' => $medication['via_administracion'],
                    'frecuencia' => $medication['frecuencia'],
                    // Keep legacy rows consistent after removing clock-time entry from the treatment form.
                    'horario' => null,
                    'fecha_inicio' => $medication['fecha_inicio'] ?? null,
                    'fecha_termino' => $medication['fecha_termino'] ?? null,
                    'indicaciones' => $medication['indicaciones'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            foreach ($indications as $index => $indication) {
                DB::table('tratamiento_indicaciones')->insert([
                    'tratamiento_id' => $treatmentId,
                    'indicacion' => trim($indication['indicacion']),
                    'orden' => $index,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            if (($data['frecuencia_seguimiento'] ?? null) || ($data['proximo_control'] ?? null) || ($data['observaciones'] ?? null)) {
                DB::table('tratamiento_seguimientos')->insert([
                    'tratamiento_id' => $treatmentId,
                    'frecuencia' => $data['frecuencia_seguimiento'] ?? null,
                    'proximo_control' => $data['proximo_control'] ?? null,
                    'observaciones' => $data['observaciones'] ?? null,
                    'registrado_por_rut' => $userRut,
                    'created_at' => now(),
                ]);
            }
            $audit->record($action, 'tratamientos', $treatmentId, 'EXITOSO', [
                'paciente_rut' => $data['paciente_rut'],
                'tipo_tratamiento' => $data['tipo_tratamiento'],
                'estado' => $state,
                'recetas_vinculadas' => DB::table('recetas')->where('tratamiento_id', $treatmentId)->count(),
            ]);

            return $treatmentId;
        });
    }

    private function selectedPatient(?string $patientRut): ?object
    {
        if (! $patientRut) {
            return null;
        }

        return DB::table('pacientes')
            ->where('rut', $patientRut)
            ->where('activo', true)
            ->first(['rut', 'public_id', PersonName::expression('pacientes', 'nombre_completo')]);
    }

    private function resolvePatientRut(string $rut, bool $requireActive = false): ?string
    {
        $query = DB::table('pacientes');
        Rut::whereEquals($query, 'pacientes.rut', $rut);
        $patients = $query->get(['rut', 'activo']);

        if ($patients->count() > 1) {
            throw ValidationException::withMessages([
                'paciente_rut' => 'Hay más de un registro para este RUT. Contacta a un administrador para revisar la ficha.',
            ]);
        }

        $patient = $patients->first();
        if (! $patient || ($requireActive && ! $patient->activo)) {
            return null;
        }

        return (string) $patient->rut;
    }
}
