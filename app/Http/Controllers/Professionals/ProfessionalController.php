<?php

namespace App\Http\Controllers\Professionals;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ProfessionalController extends Controller
{
    private const PROFESSIONAL_TYPES = [
        'Médico General',
        'Médico Cirujano',
        'Médico Especialista',
        'Enfermera',
        'Enfermero',
        'Técnico en Enfermería (TENS)',
        'Matrona',
        'Matrón',
        'Kinesiólogo',
        'Kinesióloga',
        'Nutricionista',
        'Psicólogo',
        'Psicóloga',
        'Odontólogo',
        'Odontóloga',
        'Químico Farmacéutico',
        'Tecnólogo Médico',
        'Fonoaudiólogo',
        'Fonoaudióloga',
        'Terapeuta Ocupacional',
        'Trabajador Social',
        'Asistente Social',
        'Técnico Farmacéutico',
    ];

    public function index(
        Request $request,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View|JsonResponse {
        $user = Auth::user();
        abort_unless(
            $user instanceof Usuario && $user->hasPermission('personal.view'),
            403
        );
        /** @var Usuario $user */
        $screen = $request->boolean('mostrar_formulario') ? 'create' : $request->route('screen', 'list');
        if ($screen === 'create') {
            abort_unless($user->hasPermission('personal.create'), 403);
            $canChooseSede = $user->isGerencia() || $user->isSystemAdmin();
            $currentSedeId = app(SedeContext::class)->currentSedeId($user);
            $sites = $this->siteOptions($canChooseSede, $currentSedeId);

            if ($request->expectsJson()) {
                return response()->json(['data' => [], 'options' => [
                    'professionalTypes' => self::PROFESSIONAL_TYPES,
                    'sites' => $sites->map(fn ($site) => [
                        'public_id' => $site->public_id,
                        'nombre' => $site->nombre,
                    ]),
                ]]);
            }

            return view('professionals.index', [
                'screen' => 'create',
                'canRegister' => true,
                'canManage' => true,
                'canChooseSede' => $canChooseSede,
                'sites' => $sites,
                'professionals' => null,
                'professionalTypes' => self::PROFESSIONAL_TYPES,
            ]);
        }

        $sedeContext = app(SedeContext::class);
        $sites = $sedeContext->scope(DB::table('sedes'), 'sedes.sede_id')
            ->where('sedes.activa', true)
            ->orderBy('sedes.nombre')
            ->get(['sedes.sede_id', 'sedes.nombre']);
        $siteIds = $sites->pluck('sede_id')->map(static fn ($id): string => (string) $id)->all();
        $types = $sedeContext->scope(DB::table('personal_salud'))
            ->select('tipo_profesional')
            ->distinct()
            ->orderBy('tipo_profesional')
            ->pluck('tipo_profesional');
        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'tipo_profesional' => ['nullable', 'string', Rule::in($types->all())],
            'estado' => ['nullable', Rule::in(['activo', 'inactivo'])],
            'sede_id' => ['nullable', 'integer', Rule::in($siteIds)],
        ]);

        $professionals = $sedeContext->scope(DB::table('personal_salud'), 'personal_salud.sede_id')
            ->leftJoin('sedes', 'sedes.sede_id', '=', 'personal_salud.sede_id')
            ->select('personal_salud.*', 'sedes.nombre as sede_nombre', PersonName::expression('personal_salud', 'nombre_completo'))
            ->when($filters['sede_id'] ?? null, fn ($query, int $siteId) => $query->where('personal_salud.sede_id', $siteId))
            ->when(($filters['estado'] ?? null) === 'activo', fn ($query) => $query->where('personal_salud.activo', true))
            ->when(($filters['estado'] ?? null) === 'inactivo', fn ($query) => $query->where('personal_salud.activo', false))
            ->when($filters['tipo_profesional'] ?? null, fn ($query, string $type) => $query->where('tipo_profesional', $type))
            ->when($filters['buscar'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($search, $term) {
                    $query->where(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'personal_salud.rut', $search))
                        ->orWhere('personal_salud.tipo_profesional', 'like', $term)
                        ->orWhere(fn ($nameQuery) => PersonName::whereMatches($nameQuery, 'personal_salud', $search));
                });
            })
            ->orderByDesc('personal_salud.creado_at')
            ->orderByDesc('personal_salud.rut')
            ->paginate(12)
            ->withQueryString();

        $professionals->getCollection()->each(function ($professional) use ($request, $recordAccess, $siteLinks, $user): void {
            if (! $request->expectsJson()) {
                if ($user->hasPermission('users.manage') && $professional->activo && $professional->usuario_rut === null) {
                    $professional->create_user_url = $siteLinks->signedRoute(
                        'users.create',
                        'usuarios',
                        (int) $professional->sede_id,
                        $request,
                        ['rut' => $professional->rut]
                    );
                }

                return;
            }
            $professional->edit_url = $recordAccess->signedRoute(
                'api.v1.professionals.edit', 'personal', $professional->public_id,
                ['professionalPublicId' => $professional->public_id], $request
            );
            $professional->update_url = $recordAccess->signedRoute(
                'api.v1.professionals.update', 'personal', $professional->public_id,
                ['professionalPublicId' => $professional->public_id], $request
            );
            $professional->toggle_url = $recordAccess->signedRoute(
                'api.v1.professionals.toggle', 'personal', $professional->public_id,
                ['professionalPublicId' => $professional->public_id], $request
            );
        });

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $professionals->items(),
                'meta' => [
                    'current_page' => $professionals->currentPage(),
                    'last_page' => $professionals->lastPage(),
                    'per_page' => $professionals->perPage(),
                    'total' => $professionals->total(),
                ],
                'options' => ['types' => $types, 'professionalTypes' => self::PROFESSIONAL_TYPES, 'sites' => $sites],
            ]);
        }

        return view('professionals.index', [
            'screen' => 'list',
            'professionals' => $professionals,
            'types' => $types,
            'sites' => $sites,
            'canRegister' => $user->hasPermission('personal.create'),
            'canManage' => $user->hasPermission('personal.edit'),
            'canCreateAccount' => $user->hasPermission('users.manage'),
        ]);
    }

    // Valida y guarda un nuevo registro.
    public function store(
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission('personal.create')) {
            $audit->record('ACCESO_DENEGADO', 'personal_salud', null, 'RECHAZADO');
            abort(403);
        }

        $request->merge(['rut' => Rut::limpiarRut((string) $request->input('rut', ''))]);
        $sedeContext = app(SedeContext::class);
        $canChooseSede = $user->isGerencia() || $user->isSystemAdmin();
        $rules = [
            'rut' => [
                'required',
                'string',
                'max:9',
                'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('personal_salud', 'rut'),
                function ($attribute, $value, $fail): void {
                    $query = DB::table('personal_salud');
                    Rut::whereEquals($query, 'personal_salud.rut', $value);
                    $storedRut = $query->value('rut');

                    if (is_string($storedRut) && $storedRut !== $value) {
                        $fail('Ya existe un registro de personal de salud con este RUT.');
                    }
                },
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'tipo_profesional' => ['required', 'string', 'max:50'],
            'especialidad' => ['nullable', 'string', 'max:100'],
        ];
        $rules['sede_public_id'] = $canChooseSede
            ? ['required', 'uuid', Rule::exists('sedes', 'public_id')->where('activa', true)]
            : ['prohibited'];
        $data = $request->validate($rules, [
            'sede_public_id.required' => 'Selecciona la sede donde quedará registrado el personal.',
            'sede_public_id.exists' => 'La sede seleccionada no está activa. Elige una sede disponible.',
            'sede_public_id.uuid' => 'Selecciona una sede de la lista.',
        ]);
        if ($canChooseSede) {
            $sedeId = (int) DB::table('sedes')
                ->where('public_id', $data['sede_public_id'])
                ->where('activa', true)
                ->value('sede_id');
            unset($data['sede_public_id']);
            abort_unless($sedeId > 0, 422);
        } else {
            $sedeId = $sedeContext->writeSedeId();
        }

        $publicId = (string) Str::uuid();
        $accountRut = DB::transaction(function () use ($data, $sedeId, $publicId, $audit): ?string {
            // Si el acceso se creó primero, se enlaza únicamente la cuenta del mismo RUT y sede.
            $accountRut = DB::table('usuarios')
                ->where('rut', $data['rut'])
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->value('rut');

            DB::table('personal_salud')->insert($data + [
                'sede_id' => $sedeId,
                'public_id' => $publicId,
                'usuario_rut' => $accountRut,
                'creado_at' => now(),
            ]);
            $audit->record('CREACION', 'personal_salud', null, 'EXITOSO', [
                'rut' => $data['rut'],
                'cuenta_vinculada' => $accountRut !== null,
            ]);

            return $accountRut === null ? null : (string) $accountRut;
        });

        if ($request->expectsJson()) {
            $data['public_id'] = $publicId;
            $data['cuenta_vinculada'] = $accountRut !== null;
            if ($user->hasPermission('personal.edit')) {
                $routePrefix = $request->routeIs('api.v1.*') ? 'api.v1.' : '';
                $data['edit_url'] = $recordAccess->signedRoute(
                    $routePrefix.'professionals.edit', 'personal', $publicId,
                    ['professionalPublicId' => $publicId], $request
                );
                $data['update_url'] = $recordAccess->signedRoute(
                    $routePrefix.'professionals.update', 'personal', $publicId,
                    ['professionalPublicId' => $publicId], $request
                );
                $data['toggle_url'] = $recordAccess->signedRoute(
                    $routePrefix.'professionals.toggle', 'personal', $publicId,
                    ['professionalPublicId' => $publicId], $request
                );
            }

            return response()->json(['message' => 'Personal de salud registrado correctamente.', 'data' => $data], 201);
        }

        return redirect()->route('professionals.index')->with('status', 'Personal de salud registrado correctamente.');
    }

    public function edit(
        string $professionalPublicId,
        AuditLogger $audit,
        Request $request,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $this->authorizeManagement($audit, $professionalPublicId, 'personal.edit');
        $professional = app(SedeContext::class)->scope(DB::table('personal_salud'), 'personal_salud.sede_id')->where('public_id', $professionalPublicId)->first();
        abort_unless($professional, 404);
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 403);
        $canChooseSede = $user->isGerencia() || $user->isSystemAdmin();
        $sites = $this->siteOptions($canChooseSede, (int) $professional->sede_id);

        if ($request->expectsJson()) {
            $updateRoute = $request->routeIs('api.v1.*') ? 'api.v1.professionals.update' : 'professionals.update';
            $professional->update_url = $recordAccess->signedRoute(
                $updateRoute,
                'personal',
                $professional->public_id,
                ['professionalPublicId' => $professional->public_id],
                $request
            );

            return response()->json([
                'data' => $professional,
                'options' => [
                    'professionalTypes' => self::PROFESSIONAL_TYPES,
                    'canChooseSede' => $canChooseSede,
                    'sites' => $sites->map(fn ($site) => [
                        'public_id' => $site->public_id,
                        'nombre' => $site->nombre,
                    ]),
                ],
            ]);
        }

        return view('professionals.edit', compact('professional', 'sites', 'canChooseSede'));
    }

    // Valida y actualiza el registro existente.
    public function update(Request $request, string $professionalPublicId, AuditLogger $audit): RedirectResponse|JsonResponse
    {
        $this->authorizeManagement($audit, $professionalPublicId, 'personal.edit');
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 403);
        $sedeContext = app(SedeContext::class);
        $professional = app(SedeContext::class)->scope(DB::table('personal_salud'), 'personal_salud.sede_id')->where('public_id', $professionalPublicId)->first();
        abort_unless($professional, 404);

        $canChooseSede = $user->isGerencia() || $user->isSystemAdmin();
        $rules = [
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'tipo_profesional' => ['required', 'string', 'max:50'],
            'especialidad' => ['nullable', 'string', 'max:100'],
            'activo' => ['nullable', 'boolean'],
        ];
        $rules['sede_public_id'] = $canChooseSede
            ? ['required', 'uuid', Rule::exists('sedes', 'public_id')->where('activa', true)]
            : ['prohibited'];
        $data = $request->validate($rules, [
            'sede_public_id.required' => 'Selecciona la sede a la que quedará asignado el personal.',
            'sede_public_id.exists' => 'La sede seleccionada no está activa. Elige una sede disponible.',
            'sede_public_id.uuid' => 'Selecciona una sede de la lista.',
        ]);
        $data['activo'] = $request->boolean('activo');
        $previousSedeId = (int) $professional->sede_id;
        $targetSedeId = $previousSedeId;
        if ($canChooseSede) {
            $targetSedeId = (int) DB::table('sedes')
                ->where('public_id', $data['sede_public_id'])
                ->where('activa', true)
                ->value('sede_id');
            unset($data['sede_public_id']);
            abort_unless($targetSedeId > 0, 422);
        }

        DB::transaction(function () use ($sedeContext, $professionalPublicId, $targetSedeId, $data): void {
            $lockedProfessional = $sedeContext->scope(DB::table('personal_salud'), 'personal_salud.sede_id')
                ->where('public_id', $professionalPublicId)
                ->lockForUpdate()
                ->first(['rut', 'sede_id']);
            abort_unless($lockedProfessional, 404);

            $targetSiteIsActive = DB::table('sedes')
                ->where('sede_id', $targetSedeId)
                ->where('activa', true)
                ->lockForUpdate()
                ->exists();
            abort_unless($targetSiteIsActive, 422);

            DB::table('personal_salud')
                ->where('rut', $lockedProfessional->rut)
                ->where('sede_id', $lockedProfessional->sede_id)
                ->update($data + ['sede_id' => $targetSedeId]);
        });
        $audit->record('ACTUALIZACION', 'personal_salud', null, 'EXITOSO', [
            'public_id' => $professionalPublicId,
            'activo' => $data['activo'],
            'sede_anterior_id' => $previousSedeId,
            'sede_nueva_id' => $targetSedeId,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Datos del personal actualizados.', 'data' => [
                ...$data,
                'sede_public_id' => DB::table('sedes')->where('sede_id', $targetSedeId)->value('public_id'),
            ]]);
        }

        return redirect()->route('professionals.index')->with('status', 'Datos del personal actualizados.');
    }

    public function toggle(string $professionalPublicId, AuditLogger $audit, Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeManagement($audit, $professionalPublicId, 'personal.edit');
        $professional = app(SedeContext::class)->scope(DB::table('personal_salud'), 'personal_salud.sede_id')->where('public_id', $professionalPublicId)->first();
        abort_unless($professional, 404);

        $active = ! $professional->activo;
        app(SedeContext::class)->scope(DB::table('personal_salud'))->where('rut', $professional->rut)->update(['activo' => $active]);
        $audit->record('CAMBIO_ESTADO', 'personal_salud', null, 'EXITOSO', [
            'public_id' => $professionalPublicId,
            'activo' => $active,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Estado del personal actualizado.', 'data' => ['activo' => $active]]);
        }

        return redirect()->route('professionals.index')->with('status', 'Estado del personal actualizado.');
    }

    private function authorizeManagement(AuditLogger $audit, string $professionalPublicId, string $permission): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission($permission)) {
            $audit->record('ACCESO_DENEGADO', 'personal_salud', null, 'RECHAZADO', ['public_id' => $professionalPublicId]);
            abort(403);
        }
    }

    private function siteOptions(bool $canChooseAnySite, ?int $currentSedeId): Collection
    {
        return DB::table('sedes')
            ->where('activa', true)
            ->when(
                ! $canChooseAnySite,
                fn ($query) => $currentSedeId !== null
                    ? $query->where('sede_id', $currentSedeId)
                    : $query->whereRaw('1 = 0')
            )
            ->orderBy('nombre')
            ->get(['sede_id', 'public_id', 'nombre']);
    }
}
