<?php

namespace App\Http\Controllers\Programs;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Programs\HealthProgramEnrollmentService;
use App\Services\Programs\HealthProgramQueryService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Patients\MedicalProfessionalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class HealthProgramController extends Controller
{
    public function index(
        Request $request,
        HealthProgramQueryService $queries,
        RecordAccessService $recordAccess,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): View|JsonResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $screen = $request->route('screen', 'programs');
        if (in_array($screen, ['create', 'edit'], true)) {
            $this->authorizeProgramManager($user, $sedeContext, $audit);

            $program = $screen === 'edit'
                ? $sedeContext->scope(DB::table('programas_salud'))->where('public_id', $request->route('programPublicId'))->first() ?? abort(404)
                : null;
            if ($program) {
                $updateRoute = $request->routeIs('api.v1.*') ? 'api.v1.programs.update' : 'programs.update';
                $program->update_url = $recordAccess->signedRoute(
                    $updateRoute,
                    'programas',
                    $program->public_id,
                    ['programPublicId' => $program->public_id],
                    $request
                );
            }
            $sites = DB::table('sedes')
                ->where('activa', true)
                ->when($program !== null, fn ($query) => $query->orWhere('sede_id', $program->sede_id))
                ->orderBy('nombre')
                ->get(['sede_id', 'nombre']);
            $selectedSiteId = old('sede_id', $program->sede_id ?? ($sites->count() === 1 ? $sites->first()->sede_id : null));
            $programProductRows = $program
                ? DB::table('programa_productos')
                    ->where('programa_id', $program->programa_id)
                    ->orderBy('programa_producto_id')
                    ->get(['producto_id', 'cantidad_maxima'])
                    ->map(fn ($product) => [
                        'producto_id' => $product->producto_id,
                        'cantidad_maxima' => $product->cantidad_maxima,
                    ])->all()
                : [];
            $products = $selectedSiteId
                ? DB::table('productos')
                    ->where('sede_id', $selectedSiteId)
                    ->where(function ($query) use ($program): void {
                        $query->where('activo', true);
                        if ($program !== null) {
                            $query->orWhereIn('producto_id', DB::table('programa_productos')
                                ->select('producto_id')
                                ->where('programa_id', $program->programa_id));
                        }
                    })
                    ->orderBy('nombre')
                    ->get(['producto_id', 'nombre'])
                : collect();
            $productRows = old('productos', $programProductRows ?: [['producto_id' => '', 'cantidad_maxima' => '']]);
            if (! is_array($productRows)) {
                $productRows = [];
            }
            $productRows = array_slice(array_values($productRows), 0, 100);

            if ($request->expectsJson()) {
                return response()->json([
                    'data' => $program,
                    'options' => [
                        'sites' => $sites,
                        'products' => $products,
                        'programProducts' => $programProductRows,
                    ],
                ]);
            }

            return view('programs.index', [
                'screen' => $screen,
                'canCreateProgram' => true,
                'program' => $program,
                'sites' => $sites,
                'selectedSiteId' => $selectedSiteId,
                'products' => $products,
                'productRows' => $productRows,
            ]);
        }

        abort_unless(in_array($screen, ['programs', 'affiliations'], true), 404);

        $programFilters = $screen === 'programs' ? $request->validate([
            'buscar_programa' => ['nullable', 'string', 'max:100'],
            'estado_programa' => ['nullable', Rule::in(['activo', 'inactivo'])],
        ]) : [];
        $enrollmentFilters = $screen === 'affiliations' ? $request->validate([
            'buscar_afiliacion' => ['nullable', 'string', 'max:100'],
            'programa_id_afiliacion' => ['nullable', 'integer', 'exists:programas_salud,programa_id'],
            'estado_afiliacion' => ['nullable', Rule::in(['VIGENTE', 'PROGRAMADA', 'FINALIZADA', 'INACTIVA'])],
            'desde_afiliacion' => ['nullable', 'bail', new FourDigitDate()],
            'hasta_afiliacion' => ['nullable', 'bail', new FourDigitDate(), 'after_or_equal:desde_afiliacion'],
        ]) : [];
        $allPrograms = $screen === 'affiliations'
            ? $sedeContext->scope(DB::table('programas_salud'))->orderBy('nombre')->get(['programa_id', 'nombre'])
            : collect();
        $today = now()->toDateString();
        $programs = collect();
        if ($screen === 'programs') {
            $programs = $queries->programs($programFilters);
            $routePrefix = $request->routeIs('api.v1.*') ? 'api.v1.' : '';
            $canManagePrograms = $this->canManagePrograms($user, $sedeContext);
            $programs->getCollection()->each(function ($program) use ($request, $recordAccess, $routePrefix, $canManagePrograms): void {
                if (! $canManagePrograms) {
                    return;
                }
                if (! is_string($program->public_id) || $program->public_id === '') {
                    return;
                }
                $program->edit_url = $recordAccess->signedRoute(
                    $routePrefix.'programs.edit', 'programas', $program->public_id,
                    ['programPublicId' => $program->public_id], $request
                );
                $program->update_url = $recordAccess->signedRoute(
                    $routePrefix.'programs.update', 'programas', $program->public_id,
                    ['programPublicId' => $program->public_id], $request
                );
                $program->toggle_url = $recordAccess->signedRoute(
                    $routePrefix.'programs.toggle', 'programas', $program->public_id,
                    ['programPublicId' => $program->public_id], $request
                );
            });
        }

        $enrollments = collect();
        if ($screen === 'affiliations') {
            $enrollments = $queries->enrollments($enrollmentFilters, $today);
        }

        if ($request->expectsJson()) {
            $rows = $screen === 'programs' ? $programs : $enrollments;

            return response()->json([
                'data' => $rows->items(),
                'meta' => [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                ],
                'options' => ['allPrograms' => $screen === 'affiliations' ? $allPrograms : []],
            ]);
        }

        return view('programs.index', [
            'screen' => $screen,
            'programs' => $programs,
            'enrollments' => $enrollments,
            'programFilters' => $programFilters,
            'enrollmentFilters' => $enrollmentFilters,
            'canEnroll' => $user->hasPermission('programs.enroll'),
            'canCreateProgram' => $this->canManagePrograms($user, $sedeContext),
            'canViewAffiliations' => $user->hasPermission('programs.affiliations.view'),
            'activeProgramCount' => $screen === 'programs' ? $sedeContext->scope(DB::table('programas_salud'))->where('activo', true)->count() : 0,
            'activeEnrollmentCount' => $screen === 'programs' ? $queries->activeEnrollmentCount($today) : 0,
            'allPrograms' => $allPrograms,
        ]);
    }

    public function store(
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        SedeContext $sedeContext
    ): RedirectResponse|JsonResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $this->authorizeProgramManager($user, $sedeContext, $audit);

        $siteData = $request->validate([
            'sede_id' => ['required', 'integer', Rule::exists('sedes', 'sede_id')->where('activa', true)],
        ]);
        $sedeId = (int) $siteData['sede_id'];
        $data = $this->validateProgramData($request, $sedeId);

        $programId = DB::transaction(function () use ($data, $sedeId): int {
            $programId = DB::table('programas_salud')->insertGetId([
                'sede_id' => $sedeId,
                'public_id' => (string) Str::uuid(),
                'nombre' => $data['nombre'],
                'descripcion' => $data['descripcion'] ?? null,
                'fecha_inicio' => $data['fecha_inicio'],
                'fecha_termino' => $data['fecha_termino'],
                'activo' => true,
            ]);
            $this->syncProgramProducts($programId, $data['productos']);

            return (int) $programId;
        });

        $audit->record('CREACION', 'programas_salud', $programId, 'EXITOSO', [
            'nombre' => $data['nombre'],
            'sede_id' => $sedeId,
            'productos' => count($data['productos']),
        ]);
        $publicId = (string) DB::table('programas_salud')->where('programa_id', $programId)->value('public_id');

        if ($request->expectsJson()) {
            $editRoute = $request->routeIs('api.v1.*') ? 'api.v1.programs.edit' : 'programs.edit';

            return response()->json([
                'message' => 'Programa de salud creado.',
                'data' => [
                    'programa_id' => $programId,
                    'public_id' => $publicId,
                    'edit_url' => $recordAccess->signedRoute(
                        $editRoute,
                        'programas',
                        $publicId,
                        ['programPublicId' => $publicId],
                        $request
                    ),
                ] + collect($data)->except('productos')->all() + ['sede_id' => $sedeId, 'activo' => true],
            ], 201);
        }

        return redirect()->route('programs.index')->with('status', 'Programa de salud creado.');
    }

    public function show(
        string $programPublicId,
        Request $request,
        AuditLogger $audit,
        SedeContext $sedeContext
    ): JsonResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $this->authorizeProgramManager($user, $sedeContext, $audit);

        $program = $sedeContext->scope(DB::table('programas_salud'))
            ->where('public_id', $programPublicId)
            ->first();
        abort_unless($program, 404);
        $program->productos = DB::table('programa_productos')
            ->where('programa_id', $program->programa_id)
            ->orderBy('programa_producto_id')
            ->get(['producto_id', 'cantidad_maxima']);

        return response()->json(['data' => $program]);
    }

    public function update(
        Request $request,
        string $programPublicId,
        AuditLogger $audit,
        SedeContext $sedeContext
    ): RedirectResponse|JsonResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $this->authorizeProgramManager($user, $sedeContext, $audit);

        $program = $sedeContext->scope(DB::table('programas_salud'))->where('public_id', $programPublicId)->first();
        abort_unless($program, 404);
        $programId = (int) $program->programa_id;
        $sedeId = (int) $program->sede_id;
        $data = $this->validateProgramData($request, $sedeId, $programId);

        DB::transaction(function () use ($data, $programId, $sedeContext): void {
            $sedeContext->scope(DB::table('programas_salud'))
                ->where('programa_id', $programId)
                ->update([
                    'nombre' => $data['nombre'],
                    'descripcion' => $data['descripcion'] ?? null,
                    'fecha_inicio' => $data['fecha_inicio'],
                    'fecha_termino' => $data['fecha_termino'],
                ]);
            $this->syncProgramProducts($programId, $data['productos']);
        });
        $audit->record('ACTUALIZACION', 'programas_salud', $programId, 'EXITOSO', [
            'nombre' => $data['nombre'],
            'productos' => count($data['productos']),
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Programa de salud actualizado.',
                'data' => collect($data)->except('productos')->all() + ['programa_id' => $programId],
            ]);
        }

        return redirect()->route('programs.index')->with('status', 'Programa de salud actualizado.');
    }

    public function toggle(
        string $programPublicId,
        AuditLogger $audit,
        Request $request,
        SedeContext $sedeContext
    ): RedirectResponse|JsonResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $this->authorizeProgramManager($user, $sedeContext, $audit);

        $program = $sedeContext->scope(DB::table('programas_salud'))->where('public_id', $programPublicId)->first();
        abort_unless($program, 404);
        $programId = (int) $program->programa_id;
        $active = ! $program->activo;
        $sedeContext->scope(DB::table('programas_salud'))->where('programa_id', $programId)->update(['activo' => $active]);
        $audit->record('CAMBIO_ESTADO', 'programas_salud', $programId, 'EXITOSO', ['activo' => $active]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Estado del programa actualizado.', 'data' => ['activo' => $active]]);
        }

        return redirect()->route('programs.index')->with('status', 'Estado del programa actualizado.');
    }

    public function productOptions(Request $request, AuditLogger $audit, SedeContext $sedeContext): JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $this->authorizeProgramManager($user, $sedeContext, $audit);
        $data = $request->validate([
            'sede_id' => ['required', 'integer', Rule::exists('sedes', 'sede_id')->where('activa', true)],
        ]);

        return response()->json([
            'data' => DB::table('productos')
                ->where('sede_id', $data['sede_id'])
                ->where('activo', true)
                ->orderBy('nombre')
                ->get(['producto_id', 'nombre']),
        ]);
    }

    public function enrollmentOptions(
        string $programPublicId,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): JsonResponse {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission('programs.enroll')) {
            $audit->record('ACCESO_DENEGADO', 'programas_salud', null, 'RECHAZADO');
            abort(403);
        }
        $sedeId = $sedeContext->writeSedeId();
        $program = DB::table('programas_salud')
            ->where('public_id', $programPublicId)
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->whereNotNull('fecha_inicio')
            ->whereNotNull('fecha_termino')
            ->whereDate('fecha_termino', '>=', now()->toDateString())
            ->first(['programa_id', 'public_id', 'nombre', 'fecha_inicio', 'fecha_termino']);
        abort_unless($program, 404);

        return response()->json([
            'data' => [
                'program' => $program,
                'products' => DB::table('programa_productos')
                    ->join('productos', 'productos.producto_id', '=', 'programa_productos.producto_id')
                    ->where('programa_productos.programa_id', $program->programa_id)
                    ->where('productos.sede_id', $sedeId)
                    ->where('productos.activo', true)
                    ->orderBy('productos.nombre')
                    ->get([
                        'programa_productos.producto_id',
                        'programa_productos.cantidad_maxima',
                        'productos.nombre',
                    ]),
            ],
        ]);
    }

    public function enrollFromConsultation(
        Request $request,
        string $patientPublicId,
        string $intakePublicId,
        string $consultationPublicId,
        SedeContext $sedeContext,
        MedicalProfessionalService $professionals,
        HealthProgramEnrollmentService $enrollment,
        RecordAccessService $recordAccess,
        AuditLogger $audit
    ): RedirectResponse|JsonResponse {
        $user = Auth::user();
        if (! $user instanceof Usuario
            || ! $user->hasPermission('patients.consultations.attend')
            || ! $user->hasPermission('programs.enroll')) {
            $audit->record('ACCESO_DENEGADO', 'paciente_programa', null, 'RECHAZADO');
            abort(403);
        }

        $sedeId = $sedeContext->writeSedeId();
        $userId = (string) $user->getAuthIdentifier();
        $professional = $professionals->forAttendingUser($user, $sedeId);
        $patient = DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->first(['rut']);
        abort_unless($patient, 404);
        $intake = DB::table('ingresos_pacientes')
            ->where('public_id', $intakePublicId)
            ->where('paciente_rut', $patient->rut)
            ->where('sede_id', $sedeId)
            ->where('estado', 'EN_CONSULTA')
            ->where('atendido_por_rut', $userId)
            ->first(['ingreso_id']);
        abort_unless($intake, 404);
        $consultation = DB::table('consultas_medicas')
            ->where('public_id', $consultationPublicId)
            ->where('ingreso_id', $intake->ingreso_id)
            ->where('sede_id', $sedeId)
            ->where('usuario_rut', $userId)
            ->where('estado', 'BORRADOR')
            ->when(
                $professional !== null,
                fn ($query) => $query->where('profesional_rut', $professional->rut),
                fn ($query) => $query->whereNull('profesional_rut')
            )
            ->first(['consulta_id']);
        abort_unless($consultation, 404);

        $data = $request->validate([
            'programa_public_id' => [
                'required',
                'string',
                Rule::exists('programas_salud', 'public_id')
                    ->where('sede_id', $sedeId)
                    ->where('activo', true),
            ],
            'fecha_inicio' => ['required', 'bail', new FourDigitDate()],
            'fecha_termino' => ['required', 'bail', new FourDigitDate(), 'after_or_equal:fecha_inicio'],
            'cobertura' => ['nullable', 'string', 'max:255'],
            'detalles' => ['required', 'array', 'min:1', 'max:30'],
            'detalles.*' => ['required', 'array'],
            'detalles.*.producto_id' => ['required', 'integer', 'distinct'],
            'detalles.*.periodo_inicio' => ['required', 'bail', new FourDigitDate()],
            'detalles.*.periodo_termino' => ['required', 'bail', new FourDigitDate()],
            'detalles.*.cantidad_autorizada' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);
        foreach ($data['detalles'] as $index => $detail) {
            if ($detail['periodo_termino'] < $detail['periodo_inicio']) {
                throw ValidationException::withMessages([
                    "detalles.$index.periodo_termino" => 'El término del producto debe ser igual o posterior a su inicio.',
                ]);
            }
        }
        $program = DB::table('programas_salud')
            ->where('public_id', $data['programa_public_id'])
            ->where('sede_id', $sedeId)
            ->where('activo', true)
            ->first(['programa_id']);
        abort_unless($program, 404);

        $data['programa_id'] = (int) $program->programa_id;
        $data['paciente_rut'] = (string) $patient->rut;
        $enrollmentId = $enrollment->enroll($data, $audit, $sedeId);
        $message = 'Paciente afiliado al programa. Productos autorizados: '.count($data['detalles']).'.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'data' => ['paciente_programa_id' => $enrollmentId],
            ], 201);
        }

        return redirect()->to($recordAccess->signedRoute(
            'patients.consultations.show',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            $request
        ))->with('status', $message);
    }

    private function validateProgramData(Request $request, int $sedeId, ?int $programId = null): array
    {
        $nameRule = Rule::unique('programas_salud', 'nombre')->where('sede_id', $sedeId);
        if ($programId !== null) {
            $nameRule->ignore($programId, 'programa_id');
        }

        return $request->validate([
            'nombre' => ['required', 'string', 'max:100', $nameRule],
            'descripcion' => ['nullable', 'string', 'max:255'],
            'fecha_inicio' => ['required', 'bail', new FourDigitDate()],
            'fecha_termino' => ['required', 'bail', new FourDigitDate(), 'after_or_equal:fecha_inicio'],
            'productos' => ['required', 'array', 'min:1', 'max:100'],
            'productos.*' => ['required', 'array'],
            'productos.*.producto_id' => [
                'required',
                'integer',
                'distinct',
                Rule::exists('productos', 'producto_id')
                    ->where('sede_id', $sedeId)
                    ->where('activo', true),
            ],
            'productos.*.cantidad_maxima' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);
    }

    private function syncProgramProducts(int $programId, array $products): void
    {
        DB::table('programa_productos')->where('programa_id', $programId)->delete();
        foreach ($products as $product) {
            DB::table('programa_productos')->insert([
                'programa_id' => $programId,
                'producto_id' => $product['producto_id'],
                'cantidad_maxima' => $product['cantidad_maxima'],
            ]);
        }
    }

    private function authorizeProgramManager(Usuario $user, SedeContext $sedeContext, AuditLogger $audit): void
    {
        if (! $user->isGerencia()
            || $sedeContext->isAuditingSite($user)
            || ! $user->hasPermission('programs.manage')) {
            $audit->record('ACCESO_DENEGADO', 'programas_salud', null, 'RECHAZADO');
            abort(403);
        }
    }

    private function canManagePrograms(Usuario $user, SedeContext $sedeContext): bool
    {
        return $user->isGerencia()
            && ! $sedeContext->isAuditingSite($user)
            && $user->hasPermission('programs.manage');
    }
}
