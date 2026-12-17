<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\AvailableStaffRut;
use App\Rules\UniquePersonContact;
use App\Rules\PatientBirthDate;
use App\Services\Audit\AuditLogger;
use App\Services\Modules\ModuleUserManagementService;
use App\Services\Notifications\EmailContactService;
use App\Services\People\PersonaService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use App\Services\Sedes\StaffSiteTransfer;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class UserManagementController extends Controller
{
    public function __construct(
        private readonly ModuleUserManagementService $management,
        private readonly StaffSiteTransfer $transfers
    ) {}

    public function storeUser(
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks,
        EmailContactService $emailContacts,
        PersonaService $personas
    ): RedirectResponse|JsonResponse {
        $this->authorizeAdministrator($audit, 'usuarios');

        $managementSedeId = $this->management->userManagementSiteId(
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
                'bail',
                'required',
                'string',
                'max:9',
                'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                new AvailableStaffRut('usuarios', $managementSedeId),
            ],
            // El nombre es opcional en esta primera validación porque puede provenir de la ficha de personal.
            'nombre' => ['nullable', 'string', 'max:50'],
            'apellidoPaterno' => ['nullable', 'string', 'max:50'],
            'apellidoMaterno' => ['nullable', 'string', 'max:50'],
            'fecha_nacimiento' => ['nullable', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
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
            'fecha_nacimiento' => 'Fecha de nacimiento',
            'password' => 'Contraseña',
            'rol_id' => 'Rol',
        ]);

        $role = DB::table('roles')->where('rol_id', $data['rol_id'])->first();
        abort_unless($role && $role->activo, 422);
        abort_unless($this->management->canAssignRole($role, $managementSedeId), 403);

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
                ->join('personas', 'personas.persona_id', '=', 'personal_salud.persona_id')
                ->where('personal_salud.rut', $data['rut'])
                ->where('personal_salud.sede_id', $sedeId)
                ->where('personal_salud.activo', true)
                ->first([
                    'personal_salud.rut',
                    'personas.nombres as nombre',
                    'personas.apellido_paterno as apellidoPaterno',
                    'personas.apellido_materno as apellidoMaterno',
                    'personas.fecha_nacimiento',
                    'personas.telefono',
                    'personal_salud.usuario_rut',
                ]);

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
            $data['fecha_nacimiento'] = $professional->fecha_nacimiento;
            $data['telefono'] = $professional->telefono;
            $data['personal_rut'] = $professional->rut;
        } else {
            $identity = $request->validate([
                'nombre' => ['required', 'string', 'max:50'],
                'apellidoPaterno' => ['required', 'string', 'max:50'],
                'apellidoMaterno' => ['required', 'string', 'max:50'],
                'fecha_nacimiento' => ['required', 'bail', new PatientBirthDate],
            ], [], [
                'nombre' => 'Nombre',
                'apellidoPaterno' => 'Apellido paterno',
                'apellidoMaterno' => 'Apellido materno',
                'fecha_nacimiento' => 'Fecha de nacimiento',
            ]);
            $data = array_merge($data, $identity);
            $data['personal_rut'] = null;
        }

        $userRut = DB::transaction(function () use ($data, $audit, $sedeId, $personas) {
            $personaId = $personas->createIfMissing($data);
            DB::table('usuarios')->insert([
                'rut' => $data['rut'],
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'email' => $data['email'] ?? null,
                'email_verified_at' => null,
                'password_hash' => Hash::make($data['password']),
                'activo' => true,
                'sede_id' => $sedeId,
            ]);
            $personas->syncContactClaims($data['rut']);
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
        $managementSedeId = $this->management->userManagementSiteId($request, $siteLinks);
        $userRut = $this->management->userRutForPublicId($userPublicId, $managementSedeId);
        $this->authorizeAdministrator($audit, 'usuarios', $userRut);
        $user = $this->management->usersForManagementSite($managementSedeId)
            ->leftJoin('personas', 'personas.persona_id', '=', 'usuarios.persona_id')
            ->leftJoin('usuario_rol', 'usuario_rol.usuario_rut', '=', 'usuarios.rut')
            ->leftJoin('personal_salud', 'personal_salud.usuario_rut', '=', 'usuarios.rut')
            ->where('usuarios.rut', $userRut)
            ->first([
                'usuarios.rut',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'personas.telefono',
                'usuarios.email',
                'usuarios.email_verified_at',
                'usuarios.activo',
                'usuarios.sede_id',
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
        $roles = $this->management->availableRoles((int) $user->rol_id, $managementSedeId);
        $sites = $user->sede_id !== null && $this->transfers->allowed($request->user(), $userRut)
            ? $this->transfers->destinations(true)
            : collect();

        if ($request->expectsJson()) {
            return response()->json([
                'data' => $user,
                'options' => [
                    'roles' => $roles,
                    'personal' => $this->management->availablePersonal($userRut, $managementSedeId),
                    'canChangeRole' => $userRut !== Auth::id(),
                    'sites' => $sites,
                ],
            ]);
        }

        return view('modules.user-edit', [
            'user' => $user,
            'canToggleAccount' => $user->rut !== $request->user()?->rut,
            'roles' => $roles,
            'sites' => $sites,
            'personal' => $this->management->availablePersonal($userRut, $managementSedeId),
            'managementSedeId' => $managementSedeId,
            'usersIndexUrl' => $siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request),
        ]);
    }

    public function updateUser(
        Request $request,
        string $userPublicId,
        AuditLogger $audit,
        SedeManagementLinkService $siteLinks,
        EmailContactService $emailContacts,
        PersonaService $personas
    ): RedirectResponse|JsonResponse {
        $managementSedeId = $this->management->userManagementSiteId($request, $siteLinks);
        $userRut = $this->management->userRutForPublicId($userPublicId, $managementSedeId);
        $this->authorizeAdministrator($audit, 'usuarios', $userRut);
        $user = $this->management->usersForManagementSite($managementSedeId)->where('rut', $userRut)->first();
        abort_unless($user, 404);

        $actor = $request->user();
        $canTransfer = $user->sede_id !== null && $this->transfers->allowed($actor, $userRut);
        $site = $request->validate([
            'sede_id' => ['prohibited'],
            'sede_public_id' => $canTransfer
                ? ['sometimes', 'uuid', Rule::exists('sedes', 'public_id')->where('activa', true)]
                : ['prohibited'],
        ]);
        $targetSiteId = isset($site['sede_public_id'])
            ? (int) DB::table('sedes')->where('public_id', $site['sede_public_id'])->value('sede_id')
            : $user->sede_id;
        $moving = (int) $targetSiteId !== (int) $user->sede_id;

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
            'fecha_nacimiento' => ['required', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
            'email' => ['nullable', 'email:rfc', 'max:254', new UniquePersonContact('email', $userRut)],
        ];
        if ($moving) {
            $rules['rol_destino_id'] = ['required', 'integer'];
        } elseif ($userRut !== Auth::id()) {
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
        $rules['personal_rut'] = $moving ? ['prohibited'] : [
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
            abort_unless($requestedRole && $this->management->canAssignRole($requestedRole, $managementSedeId), 403);
        }

        DB::transaction(function () use ($data, $userRut, $user, $emailChanged, $personas, $actor, $moving, $targetSiteId) {
            if ($moving) {
                $this->transfers->moveAccount($actor, $userRut, $user->sede_id, $targetSiteId, $data['rol_destino_id']);
            }
            $personas->update($userRut, [
                'nombre' => $data['nombre'],
                'apellidoPaterno' => $data['apellidoPaterno'],
                'apellidoMaterno' => $data['apellidoMaterno'],
                'telefono' => $data['telefono'] ?? null,
                'fecha_nacimiento' => $data['fecha_nacimiento'],
            ]);
            $changes = [
                'email' => $data['email'] ?? null,
            ];
            if ($emailChanged) {
                $changes['email_verified_at'] = null;
                DB::table('email_verification_tokens')
                    ->where('subject_type', 'usuario')
                    ->where('subject_rut', $userRut)
                    ->delete();
            }
            DB::table('usuarios')->where('rut', $userRut)->update($changes);
            $personas->syncContactClaims($userRut);

            if (! $moving && array_key_exists('personal_rut', $data)) {
                DB::table('personal_salud')->where('usuario_rut', $userRut)->update(['usuario_rut' => null]);
                if ($data['personal_rut'] !== null) {
                    DB::table('personal_salud')->where('rut', $data['personal_rut'])
                        ->where('sede_id', $user->sede_id)
                        ->whereNull('usuario_rut')->update(['usuario_rut' => $userRut]);
                }
            }

            if (! $moving && $userRut !== Auth::id()) {
                DB::table('usuario_rol')->where('usuario_rut', $userRut)->delete();
                DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $data['rol_id']]);
            }
        });
        if ($moving) {
            $managementSedeId = $targetSiteId;
            $data['rol_id'] = $data['rol_destino_id'];
        }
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
        $managementSedeId = $this->management->userManagementSiteId($request, $siteLinks);
        $userRut = $this->management->userRutForPublicId($userPublicId, $managementSedeId);
        $this->authorizeAdministrator($audit, 'usuarios', $userRut);
        abort_if($userRut === Auth::id(), 422, 'No puedes desactivar tu propia cuenta.');

        $user = $this->management->usersForManagementSite($managementSedeId)->where('rut', $userRut)->first();
        abort_unless($user, 404);

        $active = ! $user->activo;
        DB::table('usuarios')->where('rut', $userRut)->update([
            'activo' => $active,
            'auth_session_version' => DB::raw('auth_session_version + 1'),
        ]);
        $audit->record('CAMBIO_ESTADO', 'usuarios', null, 'EXITOSO', ['rut' => $userRut, 'activo' => $active]);

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Estado de la cuenta actualizado.', 'data' => ['activo' => $active]]);
        }

        return redirect()->to($siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request))
            ->with('status', 'Estado de la cuenta actualizado.');
    }
}
