<?php

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\UniquePersonContact;
use App\Services\Audit\AuditLogger;
use App\Services\Modules\ModuleQueryService;
use App\Services\Notifications\EmailContactService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class ModuleController extends Controller
{
    private const MODULES = [
        'recetas' => ['Recetas médicas', 'Consulta de prescripciones y su vigencia.'],
        'programas' => ['Programas de Salud', 'Cobertura y programas activos de la red asistencial.'],
        'remesas' => ['Remesas', 'Recepciones y remesas de abastecimiento registradas.'],
        'personas-autorizadas' => ['Personas Autorizadas', 'Personas autorizadas a retirar medicamentos por pacientes.'],
        'reportes' => ['Reportes de farmacia e inventario', 'Entregas, existencias por categoría, movimientos, lotes agotados y medicamentos controlados.'],
        'administracion' => ['Administración', 'Usuarios y roles del sistema.'],
        'libro-digital' => ['Libro digital', 'Movimientos de medicamentos controlados.'],
        'alertas' => ['Alertas', 'Supervisión de stock crítico y situaciones operativas.'],
    ];

    public function show(
        string $module,
        Request $request,
        AuditLogger $audit,
        ModuleQueryService $moduleQuery,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View|JsonResponse {
        abort_unless(isset(self::MODULES[$module]), 404);

        $user = Auth::user();
        $requiredPermission = match ($module) {
            'administracion' => 'users.view',
            'reportes' => 'reports.view',
            default => null,
        };
        if ($requiredPermission !== null
            && (! $user instanceof Usuario || ! $user->hasPermission($requiredPermission))) {
            $audit->record('ACCESO_DENEGADO', $module, null, 'RECHAZADO');
            abort(403);
        }

        $screen = $request->route('screen', 'list');
        $managementSedeId = $module === 'administracion'
            ? $this->userManagementSiteId($request, $siteLinks)
            : null;
        $managementSedePublicId = $siteLinks->publicIdFor($managementSedeId);
        $usersIndexUrl = $siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request);
        $usersCreateUrl = $siteLinks->signedRoute('users.create', 'usuarios', $managementSedeId, $request);
        $personLookupUrl = $module === 'administracion'
            && $screen === 'create-user'
            && $managementSedeId !== null
            && $user instanceof Usuario
                ? $siteLinks->signedRoute('people.lookup', 'roles', $managementSedeId, $request)
                : route('people.lookup');
        // Issue a signed POST destination only on the account form; list pages do not need another live session context.
        $usersStoreUrl = $screen === 'create-user'
            ? $siteLinks->signedRoute('users.store', 'usuarios', $managementSedeId, $request)
            : null;

        if ($module === 'administracion' && $screen === 'create-user') {
            $this->authorizeAdministrator($audit, 'usuarios');
            $systemAdminSites = $user instanceof Usuario && $user->isSystemAdmin()
                ? DB::table('sedes')->where('activa', true)->orderBy('nombre')->get(['sede_id', 'nombre'])
                : collect();
            $personLookupSiteUrls = $systemAdminSites
                ->mapWithKeys(fn ($sede) => [
                    (string) $sede->sede_id => $siteLinks->signedRoute(
                        'people.lookup',
                        'roles',
                        (int) $sede->sede_id,
                        $request
                    ),
                ])
                ->all();

            if ($request->expectsJson()) {
                return response()->json(['data' => [], 'options' => [
                    'roles' => $this->availableRoles(null, $managementSedeId),
                    'personal' => $this->availablePersonal(null, $managementSedeId),
                    'sedes' => $systemAdminSites,
                    'activeSedeId' => $managementSedeId,
                    'personLookupSiteUrls' => $personLookupSiteUrls,
                ]]);
            }

            return view('modules.show', [
                'title' => self::MODULES[$module][0],
                'description' => self::MODULES[$module][1],
                'module' => $module,
                'screen' => $screen,
                'roles' => $this->availableRoles(null, $managementSedeId),
                'personal' => $this->availablePersonal(null, $managementSedeId),
                'sedes' => $systemAdminSites,
                'activeSedeId' => $managementSedeId,
                'managementSedeId' => $managementSedeId,
                'managementSedePublicId' => $managementSedePublicId,
                'usersIndexUrl' => $usersIndexUrl,
                'usersCreateUrl' => $usersCreateUrl,
                'usersStoreUrl' => $usersStoreUrl,
                'personLookupUrl' => $personLookupUrl,
                'personLookupSiteUrls' => $personLookupSiteUrls,
            ]);
        }

        $filters = $module === 'administracion'
            ? $request->validate([
                'buscar' => ['nullable', 'string', 'max:100'],
                'estado' => ['nullable', Rule::in(['activo', 'inactivo'])],
                'rol_id' => ['nullable', 'integer', 'exists:roles,rol_id'],
            ])
            : [];
        $filters += ['buscar' => null, 'estado' => null, 'rol_id' => null];

        $rows = $moduleQuery->rows($module, $filters, $managementSedeId);
        if ($module === 'administracion'
            && $rows instanceof LengthAwarePaginator
            && $user instanceof Usuario
            && $user->hasPermission('users.manage')) {
            $routePrefix = $request->routeIs('api.v1.*') ? 'api.v1.' : '';
            $rows->getCollection()->each(function ($row) use ($request, $recordAccess, $routePrefix, $managementSedePublicId): void {
                if (! is_string($row->public_id) || $row->public_id === '') {
                    return;
                }

                $recordParameters = ['userPublicId' => $row->public_id];
                if ($managementSedePublicId !== null) {
                    $recordParameters['sede'] = $managementSedePublicId;
                }
                $row->edit_url = $recordAccess->signedRoute(
                    $routePrefix.'users.edit', 'usuarios', $row->public_id,
                    $recordParameters, $request
                );
                $row->update_url = $recordAccess->signedRoute(
                    $routePrefix.'users.update', 'usuarios', $row->public_id,
                    $recordParameters, $request
                );
                $row->toggle_url = $recordAccess->signedRoute(
                    $routePrefix.'users.toggle', 'usuarios', $row->public_id,
                    $recordParameters, $request
                );
            });
        }

        if ($request->expectsJson()) {
            $isPaginated = $rows instanceof LengthAwarePaginator;

            return response()->json([
                'data' => $isPaginated ? $rows->items() : $rows,
                'meta' => $isPaginated ? [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                ] : null,
                'options' => ['roles' => $this->availableRoles(null, $managementSedeId)],
            ]);
        }

        return view('modules.show', [
            'title' => self::MODULES[$module][0],
            'description' => self::MODULES[$module][1],
            'rows' => $rows,
            'module' => $module,
            'screen' => 'list',
            'filters' => $filters,
            'roles' => $module === 'administracion' ? $this->availableRoles(null, $managementSedeId) : collect(),
            'managementSedeId' => $managementSedeId,
            'managementSedePublicId' => $managementSedePublicId,
            'usersIndexUrl' => $usersIndexUrl,
            'usersCreateUrl' => $usersCreateUrl,
            'usersStoreUrl' => $usersStoreUrl,
        ]);
    }

    public function storeUser(
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks,
        EmailContactService $emailContacts
    ): RedirectResponse|JsonResponse {
        $this->authorizeAdministrator($audit, 'usuarios');

        $managementSedeId = $this->userManagementSiteId(
            $request,
            $siteLinks,
            Auth::user()?->isSystemAdmin() === true && $request->isMethod('post')
        );

        $emailInput = $request->input('email');
        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
            'email' => is_string($emailInput) ? mb_strtolower(trim($emailInput)) : $emailInput,
        ]);
        $data = $request->validate([
            'rut' => [
                'required',
                'string',
                'max:9',
                'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('usuarios', 'rut'),
            ],
            // El nombre es opcional en esta primera validación porque puede provenir de la ficha de personal.
            'nombre' => ['nullable', 'string', 'max:50'],
            'apellidoPaterno' => ['nullable', 'string', 'max:50'],
            'apellidoMaterno' => ['nullable', 'string', 'max:50'],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/', new UniquePersonContact('telefono', (string) $request->input('rut'))],
            'email' => ['nullable', 'email:rfc', 'max:254', new UniquePersonContact('email', (string) $request->input('rut'))],
            'password' => ['required', 'string', 'min:12'],
            'sede_id' => Auth::user()?->isSystemAdmin() === true
                ? ['nullable', 'integer', 'exists:sedes,sede_id']
                : ['prohibited'],
            'rol_id' => ['required', 'integer', Rule::exists('roles', 'rol_id')->where(fn ($query) => $query->where('activo', true))],
        ], [
            'required' => 'El campo :attribute es obligatorio.',
        ], [
            'rut' => 'RUT',
            'nombre' => 'Nombre',
            'apellidoPaterno' => 'Apellido paterno',
            'apellidoMaterno' => 'Apellido materno',
            'password' => 'Contraseña',
            'rol_id' => 'Rol',
        ]);

        $role = DB::table('roles')->where('rol_id', $data['rol_id'])->first();
        abort_unless($role && $role->activo, 422);
        abort_unless($this->canAssignRole($role, $managementSedeId), 403);

        $currentUser = Auth::user();
        $isCentralGerenciaAccount = $currentUser instanceof Usuario
            && $currentUser->isGerencia()
            && $managementSedeId === null
            && $role->slug === 'gerencia';
        $sedeId = $isCentralGerenciaAccount
            ? null
            : ($managementSedeId
                ?? app(SedeContext::class)->writeSedeId($request->filled('sede_id') ? $request->integer('sede_id') : null));

        // La asociación se determina con RUT y sede; no se acepta que el formulario elija otra persona.
        $professional = $sedeId === null
            ? null
            : DB::table('personal_salud')
                ->where('rut', $data['rut'])
                ->where('sede_id', $sedeId)
                ->where('activo', true)
                ->first(['rut', 'nombre', 'apellidoPaterno', 'apellidoMaterno', 'usuario_rut']);

        if ($professional !== null) {
            if ($professional->usuario_rut !== null && $professional->usuario_rut !== $data['rut']) {
                throw ValidationException::withMessages([
                    'rut' => 'Este registro de personal ya está vinculado a otra cuenta.',
                ]);
            }

            // La ficha de personal es la fuente de identidad para evitar duplicar o alterar sus datos al crear el acceso.
            $data['nombre'] = $professional->nombre;
            $data['apellidoPaterno'] = $professional->apellidoPaterno;
            $data['apellidoMaterno'] = $professional->apellidoMaterno;
            $data['personal_rut'] = $professional->rut;
        } else {
            $identity = $request->validate([
                'nombre' => ['required', 'string', 'max:50'],
                'apellidoPaterno' => ['required', 'string', 'max:50'],
                'apellidoMaterno' => ['required', 'string', 'max:50'],
            ], [], [
                'nombre' => 'Nombre',
                'apellidoPaterno' => 'Apellido paterno',
                'apellidoMaterno' => 'Apellido materno',
            ]);
            $data = array_merge($data, $identity);
            $data['personal_rut'] = null;
        }

        $userRut = DB::transaction(function () use ($data, $audit, $sedeId) {
            DB::table('usuarios')->insert([
                'rut' => $data['rut'],
                'public_id' => (string) Str::uuid(),
                'nombre' => $data['nombre'],
                'apellidoPaterno' => $data['apellidoPaterno'],
                'apellidoMaterno' => $data['apellidoMaterno'] ?? null,
                'telefono' => $data['telefono'] ?? null,
                'email' => $data['email'] ?? null,
                'email_verified_at' => null,
                'password_hash' => Hash::make($data['password']),
                'activo' => true,
                'sede_id' => $sedeId,
            ]);
            DB::table('usuario_rol')->insert([
                'usuario_rut' => $data['rut'],
                'rol_id' => $data['rol_id'],
            ]);
            if (! empty($data['personal_rut'])) {
                $linked = DB::table('personal_salud')
                    ->where('rut', $data['personal_rut'])
                    ->where('sede_id', $sedeId)
                    ->where('activo', true)
                    ->whereNull('usuario_rut')
                    ->update(['usuario_rut' => $data['rut']]);
                if ($linked !== 1) {
                    throw ValidationException::withMessages([
                        'rut' => 'No fue posible vincular el personal con la cuenta. Verifica que siga activo y sin otra cuenta asociada.',
                    ]);
                }
            }
            $audit->record('CREACION', 'usuarios', null, 'EXITOSO', [
                'rut' => $data['rut'],
                'rol_id' => $data['rol_id'],
                'sede_id' => $sedeId,
                'personal_rut' => $data['personal_rut'],
            ]);

            return $data['rut'];
        });
        if (! empty($data['email'])) {
            $emailContacts->sendVerification('usuario', $userRut);
        }

        if ($request->expectsJson()) {
            $publicId = (string) DB::table('usuarios')->where('rut', $userRut)->value('public_id');
            $editRoute = $request->routeIs('api.v1.*') ? 'api.v1.users.edit' : 'users.edit';

            return response()->json([
                'message' => 'Usuario creado correctamente.',
                'data' => [
                    'rut' => $data['rut'],
                    'public_id' => $publicId,
                    'edit_url' => $recordAccess->signedRoute(
                        $editRoute,
                        'usuarios',
                        $publicId,
                        array_filter([
                            'userPublicId' => $publicId,
                            'sede' => $siteLinks->publicIdFor($sedeId),
                        ]),
                        $request
                    ),
                    'nombre' => $data['nombre'],
                    'apellidoPaterno' => $data['apellidoPaterno'],
                    'apellidoMaterno' => $data['apellidoMaterno'] ?? null,
                    'telefono' => $data['telefono'] ?? null,
                    'email' => $data['email'] ?? null,
                    'rol_id' => $data['rol_id'],
                    'personal_rut' => $data['personal_rut'] ?? null,
                    'activo' => true,
                ],
            ], 201);
        }

        return redirect()->to($siteLinks->signedRoute('users.index', 'usuarios', $sedeId, $request))
            ->with('status', 'Usuario creado correctamente.');
    }

    public function editUser(
        string $userPublicId,
        AuditLogger $audit,
        Request $request,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View|JsonResponse {
        $managementSedeId = $this->userManagementSiteId($request, $siteLinks);
        $userRut = $this->userRutForPublicId($userPublicId, $managementSedeId);
        $this->authorizeAdministrator($audit, 'usuarios', $userRut);
        $user = $this->usersForManagementSite($managementSedeId)->leftJoin('usuario_rol', 'usuario_rol.usuario_rut', '=', 'usuarios.rut')
            ->leftJoin('personal_salud', 'personal_salud.usuario_rut', '=', 'usuarios.rut')
            ->where('usuarios.rut', $userRut)
            ->first([
                'usuarios.rut',
                'usuarios.nombre',
                'usuarios.apellidoPaterno',
                'usuarios.apellidoMaterno',
                'usuarios.telefono',
                'usuarios.email',
                'usuarios.email_verified_at',
                'usuarios.activo',
                'usuario_rol.rol_id',
                'personal_salud.rut as personal_rut',
            ]);
        abort_unless($user, 404);
        $user->public_id = $userPublicId;
        $updateRoute = $request->routeIs('api.v1.*') ? 'api.v1.users.update' : 'users.update';
        $user->update_url = $recordAccess->signedRoute(
            $updateRoute, 'usuarios', $userPublicId,
            array_filter([
                'userPublicId' => $userPublicId,
                'sede' => $siteLinks->publicIdFor($managementSedeId),
            ]), $request
        );
        $roles = $this->availableRoles((int) $user->rol_id, $managementSedeId);

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $user,
                'options' => [
                    'roles' => $roles,
                    'personal' => $this->availablePersonal($userRut, $managementSedeId),
                    'canChangeRole' => $userRut !== Auth::id(),
                ],
            ]);
        }

        return view('modules.user-edit', [
            'user' => $user,
            'roles' => $roles,
            'personal' => $this->availablePersonal($userRut, $managementSedeId),
            'managementSedeId' => $managementSedeId,
            'usersIndexUrl' => $siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request),
        ]);
    }

    public function updateUser(
        Request $request,
        string $userPublicId,
        AuditLogger $audit,
        SedeManagementLinkService $siteLinks,
        EmailContactService $emailContacts
    ): RedirectResponse|JsonResponse {
        $managementSedeId = $this->userManagementSiteId($request, $siteLinks);
        $userRut = $this->userRutForPublicId($userPublicId, $managementSedeId);
        $this->authorizeAdministrator($audit, 'usuarios', $userRut);
        $user = $this->usersForManagementSite($managementSedeId)->where('rut', $userRut)->first();
        abort_unless($user, 404);

        $emailInput = $request->input('email', $user->email);
        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
            'email' => is_string($emailInput) ? mb_strtolower(trim($emailInput)) : $emailInput,
        ]);
        $rules = [
            'rut' => [
                'required', 'string', 'max:9', 'regex:/^\d{7,8}[0-9K]$/',
                // Selecciona el primer elemento disponible.
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('usuarios', 'rut')->ignore($user->rut, 'rut'),
                // Selecciona el primer elemento disponible.
                fn ($attribute, $value, $fail) => $value === $user->rut ?: $fail('El RUT no se puede modificar porque identifica la cuenta.'),
            ],
            'nombre' => ['required', 'string', 'max:50'],
            'apellidoPaterno' => ['required', 'string', 'max:50'],
            'apellidoMaterno' => ['required', 'string', 'max:50'],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/', new UniquePersonContact('telefono', $userRut)],
            'email' => ['nullable', 'email:rfc', 'max:254', new UniquePersonContact('email', $userRut)],
            'password' => ['nullable', 'string', 'min:12'],
        ];
        if ($userRut !== Auth::id()) {
            $currentRoleId = DB::table('usuario_rol')
                ->where('usuario_rut', $userRut)
                ->value('rol_id');
            $rules['rol_id'] = [
                'required',
                'integer',
                function ($attribute, $value, $fail) use ($currentRoleId): void {
                    $isActiveRole = DB::table('roles')
                        ->where('rol_id', $value)
                        ->where('activo', true)
                        ->exists();
                    if (! $isActiveRole && (int) $value !== (int) $currentRoleId) {
                        $fail('Selecciona un rol activo.');
                    }
                },
            ];
        }
        $rules['personal_rut'] = [
            'nullable',
            'string',
            Rule::exists('personal_salud', 'rut')->where(fn ($query) => $query
                ->where('sede_id', $user->sede_id)
                ->where(function ($query) use ($userRut) {
                    $query->where(fn ($query) => $query->whereNull('usuario_rut')->where('activo', true))
                        ->orWhere('usuario_rut', $userRut);
                })),
        ];
        $data = $request->validate($rules);
        $emailChanged = mb_strtolower((string) ($user->email ?? '')) !== mb_strtolower((string) ($data['email'] ?? ''));
        if (! Auth::user()?->isSystemAdmin() && isset($data['rol_id']) && (int) $data['rol_id'] !== (int) $currentRoleId) {
            $requestedRole = DB::table('roles')->where('rol_id', $data['rol_id'])->first();
            abort_unless($requestedRole && $this->canAssignRole($requestedRole, $managementSedeId), 403);
        }

        DB::transaction(function () use ($data, $userRut, $user, $emailChanged) {
            $changes = [
                'nombre' => $data['nombre'],
                'apellidoPaterno' => $data['apellidoPaterno'],
                'apellidoMaterno' => $data['apellidoMaterno'],
                'telefono' => $data['telefono'] ?? null,
                'email' => $data['email'] ?? null,
            ];
            if ($emailChanged) {
                $changes['email_verified_at'] = null;
                DB::table('email_verification_tokens')
                    ->where('subject_type', 'usuario')
                    ->where('subject_rut', $userRut)
                    ->delete();
            }
            if (! empty($data['password'])) {
                $changes['password_hash'] = Hash::make($data['password']);
            }
            DB::table('usuarios')->where('rut', $userRut)->update($changes);

            if (array_key_exists('personal_rut', $data)) {
                DB::table('personal_salud')->where('usuario_rut', $userRut)->update(['usuario_rut' => null]);
                if ($data['personal_rut'] !== null) {
                    DB::table('personal_salud')->where('rut', $data['personal_rut'])
                        ->where('sede_id', $user->sede_id)
                        ->whereNull('usuario_rut')->update(['usuario_rut' => $userRut]);
                }
            }

            if ($userRut !== Auth::id()) {
                DB::table('usuario_rol')->where('usuario_rut', $userRut)->delete();
                DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $data['rol_id']]);
            }
        });
        if ($emailChanged && ! empty($data['email'])) {
            $emailContacts->sendVerification('usuario', $userRut);
        }
        $audit->record('ACTUALIZACION', 'usuarios', null, 'EXITOSO', [
            'rut' => $userRut,
            'rol_id' => $userRut === Auth::id() ? null : $data['rol_id'],
        ]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Datos del usuario actualizados.', 'data' => [
                'rut' => $userRut,
                'nombre' => $data['nombre'],
                'apellidoPaterno' => $data['apellidoPaterno'],
                'apellidoMaterno' => $data['apellidoMaterno'],
                'telefono' => $data['telefono'] ?? null,
                'email' => $data['email'] ?? null,
                'rol_id' => $userRut === Auth::id() ? null : $data['rol_id'],
            ]]);
        }

        return redirect()->to($siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request))
            ->with('status', 'Datos del usuario actualizados.');
    }

    public function toggleUser(
        string $userPublicId,
        AuditLogger $audit,
        Request $request,
        SedeManagementLinkService $siteLinks
    ): RedirectResponse|JsonResponse {
        $managementSedeId = $this->userManagementSiteId($request, $siteLinks);
        $userRut = $this->userRutForPublicId($userPublicId, $managementSedeId);
        $this->authorizeAdministrator($audit, 'usuarios', $userRut);
        abort_if($userRut === Auth::id(), 422, 'No puedes desactivar tu propia cuenta.');

        $user = $this->usersForManagementSite($managementSedeId)->where('rut', $userRut)->first();
        abort_unless($user, 404);

        $active = ! $user->activo;
        DB::table('usuarios')->where('rut', $userRut)->update([
            'activo' => $active,
            'intentos_fallidos' => 0,
            'bloqueada_at' => null,
        ]);
        $audit->record('CAMBIO_ESTADO', 'usuarios', null, 'EXITOSO', ['rut' => $userRut, 'activo' => $active]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Estado de la cuenta actualizado.', 'data' => ['activo' => $active]]);
        }

        return redirect()->to($siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request))
            ->with('status', 'Estado de la cuenta actualizado.');
    }

    private function availablePersonal(?string $userRut = null, ?int $managementSedeId = null): Collection
    {
        $query = $this->siteScopedQuery(DB::table('personal_salud'), 'personal_salud.sede_id', $managementSedeId)
            ->where(function ($query) use ($userRut) {
                $query->where(function ($query) {
                    $query->whereNull('usuario_rut')->where('activo', true);
                });
                if ($userRut !== null) {
                    $query->orWhere('usuario_rut', $userRut);
                }
            });

        return $query
            ->orderBy('apellidoPaterno')->orderBy('apellidoMaterno')->orderBy('nombre')
            ->get(['rut', PersonName::expression('personal_salud', 'nombre_completo')]);
    }

    private function userRutForPublicId(string $userPublicId, ?int $managementSedeId = null): string
    {
        $userRut = $this->usersForManagementSite($managementSedeId)
            ->where('public_id', $userPublicId)->value('rut');
        abort_unless(is_string($userRut), 404);

        return $userRut;
    }

    private function availableRoles(?int $currentRoleId = null, ?int $managementSedeId = null): Collection
    {
        $user = Auth::user();

        $query = DB::table('roles')
            ->where(function ($query) use ($currentRoleId): void {
                $query->where('roles.activo', true);
                if ($currentRoleId !== null) {
                    $query->orWhere('roles.rol_id', $currentRoleId);
                }
            });

        $isAuditingSite = $user instanceof Usuario
            && $user->isGerencia()
            && app(SedeContext::class)->isAuditingSite($user);

        if (! $user instanceof Usuario) {
            $query->whereRaw('1 = 0');
        } elseif ($user->isSystemAdmin()) {
            if ($managementSedeId !== null) {
                $query->where('roles.sede_id', $managementSedeId);
            }
        } elseif ($user->isGerencia() && $managementSedeId !== null) {
            $query->where('roles.sede_id', $managementSedeId);
        } elseif ($user->isGerencia() && $isAuditingSite) {
            $query->where(function ($query) use ($managementSedeId): void {
                $query->where('roles.sede_id', $managementSedeId)
                    ->orWhere(function ($query): void {
                        $query->whereNull('roles.sede_id')
                            ->whereIn('roles.slug', ['admin_sede', 'personal-administrativo']);
                    });
            });
        } elseif ($user->isGerencia()) {
            $query->where('roles.slug', 'gerencia');
        } elseif ($user->isSiteAdmin()) {
            $siteId = $managementSedeId ?? app(SedeContext::class)->currentSedeId($user);
            $query->where('roles.sede_id', $siteId)
                ->where('roles.slug', '<>', 'admin-sede-'.$siteId);
        } else {
            $query->whereNotIn('roles.slug', ['admin_sistema', 'gerencia'])
                ->whereNotIn('roles.nombre', ['Gerencia', 'admin_sistema']);
        }

        return $query->orderBy('roles.nombre')->get(['roles.rol_id', 'roles.nombre', 'roles.activo', 'roles.sede_id', 'roles.slug']);
    }

    private function canAssignRole(object $role, ?int $managementSedeId = null): bool
    {
        $user = Auth::user();
        if (! $user instanceof Usuario) {
            return false;
        }
        if ($user->isSystemAdmin()) {
            return true;
        }
        if ($user->isGerencia()) {
            if ($managementSedeId !== null) {
                return (int) $role->sede_id === $managementSedeId;
            }

            return ! app(SedeContext::class)->isAuditingSite($user) && $role->slug === 'gerencia';
        }
        if ($user->isSiteAdmin() && $user->hasPermission('roles.manage')) {
            $siteId = $managementSedeId ?? app(SedeContext::class)->currentSedeId($user);
            $isReserved = in_array($role->slug, ['admin_sistema', 'gerencia'], true)
                || in_array($role->nombre, ['Gerencia', 'admin_sistema', 'Administrador', 'Administrador de sede', 'admin_sede'], true);

            return ! $isReserved
                && (int) $role->sede_id === $siteId;
        }

        return false;
    }

    private function userManagementSiteId(
        Request $request,
        SedeManagementLinkService $siteLinks,
        bool $allowPostedNumericId = false
    ): ?int {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 403);
        $requestedSiteId = $siteLinks->resolveSiteId($request, $allowPostedNumericId);

        if ($user->isSystemAdmin()) {
            return $requestedSiteId ?? app(SedeContext::class)->currentSedeId($user);
        }

        if ($user->isGerencia()) {
            $siteId = $requestedSiteId ?? app(SedeContext::class)->currentSedeId($user);
            if ($siteId === null) {
                return null;
            }

            if (app(SedeContext::class)->isAuditingSite($user)) {
                abort_unless(app(SedeContext::class)->currentSedeId($user) === $siteId, 404);

                return $siteId;
            }

            abort_unless($user->hasPermission('sites.manage'), 403);

            return $siteId;
        }

        abort_unless($user->isSiteAdmin() && $user->hasAnyPermission(['users.view', 'users.manage']), 403);
        $siteId = app(SedeContext::class)->currentSedeId($user);
        abort_unless($siteId !== null && ($requestedSiteId === null || $requestedSiteId === $siteId), 404);

        return $siteId;
    }

    private function usersForManagementSite(?int $managementSedeId)
    {
        return $this->siteScopedQuery(DB::table('usuarios'), 'usuarios.sede_id', $managementSedeId);
    }

    private function siteScopedQuery($query, string $column, ?int $managementSedeId)
    {
        $user = Auth::user();
        if ($managementSedeId !== null && $user instanceof Usuario && ($user->isSystemAdmin() || $user->isGerencia())) {
            return $query->where($column, $managementSedeId);
        }

        return app(SedeContext::class)->scope($query, $column)
            ->when($managementSedeId !== null, fn ($query) => $query->where($column, $managementSedeId));
    }
}
