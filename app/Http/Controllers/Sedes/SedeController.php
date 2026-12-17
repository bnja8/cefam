<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Sedes;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Rules\PatientBirthDate;
use App\Services\Audit\AuditLogger;
use App\Services\People\PersonaService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use App\Services\Sedes\SiteRoleTemplateService;
use App\Support\Authorization\PermissionCatalog;
use App\Support\People\ChileanMobilePhone;
use App\Support\People\Rut;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SedeController extends Controller
{
    public function create(): View
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && $user->hasPermission('sites.manage'), 403);

        return view('sedes.create', [
            'regiones' => DB::table('regiones')->orderBy('nombre')->get(['region_id', 'nombre']),
        ]);
    }

    public function index(Request $request, SedeContext $context, RecordAccessService $recordAccess): View
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && (
            $user->hasPermission('sites.view') || $user->isSystemAdmin()
        ), 403);

        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:120'],
            'region_id' => ['nullable', 'integer', 'exists:regiones,region_id'],
            'ciudad_id' => [
                'nullable',
                'integer',
                Rule::exists('ciudades', 'ciudad_id')->where(fn ($query) => $query
                    ->where('region_id', $request->integer('region_id'))),
            ],
        ]);
        $selectedSedeId = $user->isSystemAdmin() ? $context->currentSedeId($user) : null;

        $sedes = DB::table('sedes')
            ->leftJoin('regiones', 'regiones.region_id', '=', 'sedes.region_id')
            ->leftJoin('ciudades', 'ciudades.ciudad_id', '=', 'sedes.ciudad_id')
            ->when($selectedSedeId !== null, fn ($query) => $query->where('sedes.sede_id', $selectedSedeId))
            ->when($filters['buscar'] ?? null, fn ($query, string $search) => $query
                ->where('sedes.nombre', 'like', '%'.$search.'%'))
            ->when($filters['region_id'] ?? null, fn ($query, int $regionId) => $query->where('sedes.region_id', $regionId))
            ->when($filters['ciudad_id'] ?? null, fn ($query, int $cityId) => $query->where('sedes.ciudad_id', $cityId))
            ->orderBy('sedes.nombre')
            ->get([
                'sedes.sede_id', 'sedes.public_id', 'sedes.nombre', 'sedes.calle', 'sedes.activa',
                'regiones.nombre as region', 'ciudades.nombre as ciudad',
            ]);
        foreach ($sedes as $site) {
            // Each link is bound to this user's session and this site's UUID, so editing the path invalidates the signature.
            $site->show_url = $recordAccess->signedRoute('sedes.show', 'sedes', (string) $site->public_id, [
                'sitePublicId' => (string) $site->public_id,
            ], $request);
        }

        return view('sedes.index', [
            'sedes' => $sedes,
            'regiones' => DB::table('regiones')->orderBy('nombre')->get(['region_id', 'nombre']),
            'ciudades' => ! empty($filters['region_id'])
                ? DB::table('ciudades')->where('region_id', $filters['region_id'])->orderBy('nombre')->get(['ciudad_id', 'nombre'])
                : collect(),
            'filters' => $filters,
            'selectedRegionId' => $filters['region_id'] ?? null,
            'activeSedeId' => $selectedSedeId,
            'canManageSites' => $user->hasPermission('sites.manage') || $user->isSystemAdmin(),
            'isGerencia' => $user->isGerencia(),
        ]);
    }

    public function show(
        string $sitePublicId,
        Request $request,
        SedeContext $context,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && (
            $user->hasPermission('sites.view') || $user->isSystemAdmin()
        ), 403);

        $site = DB::table('sedes')
            ->leftJoin('regiones', 'regiones.region_id', '=', 'sedes.region_id')
            ->leftJoin('ciudades', 'ciudades.ciudad_id', '=', 'sedes.ciudad_id')
            ->where('sedes.public_id', $sitePublicId)
            ->first([
                'sedes.sede_id', 'sedes.public_id', 'sedes.nombre', 'sedes.calle', 'sedes.activa',
                'regiones.nombre as region', 'ciudades.nombre as ciudad',
            ]);
        abort_unless($site, 404);
        $sedeId = (int) $site->sede_id;
        if (! $user->isSystemAdmin() && ! $user->isGerencia()) {
            $context->assertCurrentSede($sedeId, $user);
        }

        $buildings = DB::table('edificios')
            ->leftJoin('boxes', function ($join): void {
                $join->on('boxes.edificio_id', '=', 'edificios.edificio_id')
                    ->where('boxes.activo', true);
            })
            ->where('edificios.sede_id', $sedeId)
            ->where('edificios.activo', true)
            ->groupBy('edificios.edificio_id', 'edificios.public_id', 'edificios.nombre', 'edificios.descripcion')
            ->orderBy('edificios.nombre')
            ->get([
                'edificios.edificio_id', 'edificios.public_id', 'edificios.nombre', 'edificios.descripcion',
                DB::raw('COUNT(boxes.box_id) as total_boxes'),
            ]);
        $boxes = DB::table('boxes')
            ->join('edificios', 'edificios.edificio_id', '=', 'boxes.edificio_id')
            ->where('edificios.sede_id', $sedeId)
            ->where('edificios.activo', true)
            ->where('boxes.activo', true)
            ->orderBy('edificios.nombre')->orderBy('boxes.nombre')
            ->get(['edificios.edificio_id', 'boxes.nombre']);

        $roles = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->orderBy('nombre')
            ->get(['rol_id', 'nombre', 'descripcion', 'slug', 'activo', 'permissions_initialized']);
        $roleIds = $roles->pluck('rol_id');
        $assignedUsers = DB::table('usuario_rol')
            ->join('usuarios', 'usuarios.rut', '=', 'usuario_rol.usuario_rut')
            ->where('usuarios.sede_id', $sedeId)
            ->whereIn('usuario_rol.rol_id', $roleIds)
            ->selectRaw('usuario_rol.rol_id, COUNT(*) as total')
            ->groupBy('usuario_rol.rol_id')
            ->pluck('total', 'rol_id');
        $rolePermissions = DB::table('permission_role')
            ->join('permissions', 'permissions.permission_id', '=', 'permission_role.permission_id')
            ->whereIn('permission_role.rol_id', $roleIds)
            ->leftJoin('modulos_permisos', 'modulos_permisos.codigo', '=', 'permissions.module')
            ->orderBy('modulos_permisos.nombre')->orderBy('permissions.name')
            ->get(['permission_role.rol_id', 'permissions.slug', 'permissions.name'])
            ->groupBy('rol_id');
        foreach ($roles as $role) {
            $role->assigned_users = (int) $assignedUsers->get($role->rol_id, 0);
            $role->permission_names = $role->slug === 'admin_sede'
                ? collect(PermissionCatalog::defaultsForRole('admin_sede'))
                    ->map(fn (string $slug) => PermissionCatalog::definitions()->firstWhere('slug', $slug)['name'] ?? $slug)
                : $rolePermissions->get($role->rol_id, collect())->pluck('name')->unique()->values();
        }

        $isManagerInSiteContext = $user->isGerencia() && $context->currentSedeId($user) === $sedeId;
        $isAssignedSiteAdministrator = $user->isSiteAdmin() && $context->currentSedeId($user) === $sedeId;
        $site->facilities_url = $recordAccess->signedRoute('facilities.show', 'sedes', $sitePublicId, [
            'sitePublicId' => $sitePublicId,
        ], $request);
        $site->audit_url = $recordAccess->signedRoute('sedes.audit.enter', 'sedes', $sitePublicId, [
            'sitePublicId' => $sitePublicId,
        ], $request);
        $site->roles_url = $siteLinks->signedRoute('permissions.index', 'roles', $sedeId, $request);
        $site->users_url = $siteLinks->signedRoute('users.index', 'usuarios', $sedeId, $request);
        $site->create_user_url = $siteLinks->signedRoute('users.create', 'usuarios', $sedeId, $request);
        foreach ($buildings as $building) {
            $building->boxes_url = $recordAccess->signedRoute('facilities.buildings.boxes', 'edificios', (string) $building->public_id, [
                'sitePublicId' => $sitePublicId,
                'buildingPublicId' => (string) $building->public_id,
            ], $request);
        }

        return view('sedes.show', [
            'site' => $site,
            'buildings' => $buildings,
            'boxesByBuilding' => $boxes->groupBy('edificio_id'),
            'roles' => $roles,
            'canEnterAudit' => $user->isGerencia()
                && $user->hasPermission('sites.audit.enter')
                && ! $isManagerInSiteContext,
            'canManageSite' => $user->isSystemAdmin()
                || ($user->isGerencia()
                    && ($user->hasPermission('sites.manage')
                        || ($isManagerInSiteContext && $user->hasAnyPermission(['users.manage', 'roles.manage', 'facilities.manage']))))
                || ($isAssignedSiteAdministrator
                    && $user->hasAnyPermission(['users.manage', 'roles.manage', 'facilities.manage'])),
        ]);
    }

    public function store(
        Request $request,
        AuditLogger $audit,
        SiteRoleTemplateService $siteRoleTemplates,
        PersonaService $personas
    ): RedirectResponse {
        abort_unless(Auth::user()?->hasPermission('sites.manage'), 403);

        $request->merge([
            'rut' => Rut::limpiarRut((string) $request->input('rut', '')),
            'telefono' => ChileanMobilePhone::normalize($request->input('telefono')),
        ]);
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:120', Rule::unique('sedes', 'nombre')],
            'region_id' => ['required', 'integer', 'exists:regiones,region_id'],
            'ciudad_id' => [
                'required', 'integer',
                Rule::exists('ciudades', 'ciudad_id')->where(fn ($query) => $query->where('region_id', $request->integer('region_id'))),
            ],
            'calle' => ['required', 'string', 'max:180'],
            'rut' => [
                'required', 'string', 'max:9', 'regex:/^\d{7,8}[0-9K]$/',
                fn ($attribute, $value, $fail) => Rut::validarRut($value) ?: $fail('El RUT ingresado no es válido.'),
                Rule::unique('usuarios', 'rut'),
            ],
            'nombre_administrador' => ['required', 'string', 'max:50'],
            'apellido_paterno_administrador' => ['required', 'string', 'max:50'],
            'apellido_materno_administrador' => ['required', 'string', 'max:50'],
            'fecha_nacimiento_administrador' => ['required', 'bail', new PatientBirthDate],
            'telefono' => ['nullable', 'string', 'regex:/^\+56 9 \d{8}$/'],
            'password_administrador' => ['required', 'string', 'min:12'],
        ], [
            'required' => 'El campo :attribute es obligatorio.',
            'password_administrador.min' => 'La contraseña temporal debe tener al menos 12 caracteres.',
        ], [
            'nombre_administrador' => 'Nombre del administrador',
            'apellido_paterno_administrador' => 'Apellido paterno del administrador',
            'apellido_materno_administrador' => 'Apellido materno del administrador',
            'fecha_nacimiento_administrador' => 'Fecha de nacimiento del administrador',
            'password_administrador' => 'Contraseña temporal',
        ]);

        $sedeId = DB::transaction(function () use ($data, $audit, $siteRoleTemplates, $personas): int {
            $sedeId = DB::table('sedes')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'nombre' => trim($data['nombre']),
                'region_id' => $data['region_id'],
                'ciudad_id' => $data['ciudad_id'],
                'calle' => trim($data['calle']),
                'activa' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $siteAdminRoleId = $siteRoleTemplates->provisionForSite($sedeId);
            $personaId = $personas->createIfMissing([
                'rut' => $data['rut'],
                'nombre' => trim($data['nombre_administrador']),
                'apellidoPaterno' => trim($data['apellido_paterno_administrador']),
                'apellidoMaterno' => trim($data['apellido_materno_administrador']),
                'fecha_nacimiento' => $data['fecha_nacimiento_administrador'],
                'telefono' => $data['telefono'] ?? null,
            ]);
            DB::table('usuarios')->insert([
                'rut' => $data['rut'],
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'password_hash' => Hash::make($data['password_administrador']),
                'activo' => true,
                'sede_id' => $sedeId,
            ]);
            $personas->syncContactClaims($data['rut']);
            DB::table('usuario_rol')->insert([
                'usuario_rut' => $data['rut'],
                'rol_id' => $siteAdminRoleId,
            ]);

            $audit->record('CREACION', 'sedes', $sedeId, 'EXITOSO', ['nombre' => $data['nombre']]);
            $audit->record('CREACION', 'usuarios', null, 'EXITOSO', [
                'rut' => $data['rut'],
                'rol_id' => $siteAdminRoleId,
                'sede_id' => $sedeId,
            ]);

            return $sedeId;
        });

        return redirect()->route('sedes.index')->with('status', 'Sede y cuenta Administrador de sede creadas correctamente.');
    }

    public function setActive(Request $request, AuditLogger $audit): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && (
            $user->isSystemAdmin()
        ), 403);

        $data = $request->validate([
            'sede_id' => ['nullable', 'integer', 'exists:sedes,sede_id'],
        ]);
        $sessionKey = 'active_sede_id';
        if (! empty($data['sede_id'])) {
            abort_unless(DB::table('sedes')->where('sede_id', $data['sede_id'])->where('activa', true)->exists(), 422);
            $request->session()->put($sessionKey, (int) $data['sede_id']);
        } else {
            $request->session()->forget($sessionKey);
        }
        $audit->record('CAMBIO_SEDE_OPERATIVA', 'sedes', $data['sede_id'] ?? null, 'EXITOSO', [
            'ambito' => 'sede_operacional',
            'sede_id' => $data['sede_id'] ?? null,
        ]);

        return back()->with('status', 'Sede de trabajo actualizada.');
    }

    public function enterAudit(
        string $sitePublicId,
        Request $request,
        AuditLogger $audit,
        SiteRoleTemplateService $siteRoleTemplates
    ): RedirectResponse {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && $user->isGerencia() && $user->hasPermission('sites.audit.enter'), 403);
        $site = DB::table('sedes')->where('public_id', $sitePublicId)->where('activa', true)->first(['sede_id', 'public_id', 'nombre']);
        abort_unless($site, 404);
        $siteRoleTemplates->provisionForSite((int) $site->sede_id);
        $siteAdminRole = DB::table('roles')
            ->where('sede_id', $site->sede_id)
            ->where('slug', 'admin-sede-'.$site->sede_id)
            ->where('activo', true)
            ->first(['rol_id']);
        abort_unless($siteAdminRole, 409, 'La sede no tiene un rol Administrador de sede activo.');

        $request->session()->put('auditor_site_id', (int) $site->sede_id);
        $request->session()->put('auditor_role_id', (int) $siteAdminRole->rol_id);
        $request->session()->forget('consultation_sede_id');
        $audit->record('INGRESO_AUDITORIA_SEDE', 'sedes', (int) $site->sede_id, 'EXITOSO', [
            'sede' => $site->nombre,
            'rol_operativo' => $siteAdminRole->rol_id,
        ]);

        return redirect()->route('dashboard')->with('status', 'Ingresaste al modo Auditor de sede.');
    }

    public function exitAudit(Request $request, AuditLogger $audit): RedirectResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario && $user->isGerencia(), 403);
        $sedeId = $request->session()->get('auditor_site_id');
        abort_unless(is_numeric($sedeId) && (int) $sedeId > 0, 403);

        $activeRole = app(SedeContext::class)->currentAuditorRole($user);
        $audit->record('SALIDA_AUDITORIA_SEDE', 'sedes', (int) $sedeId, 'EXITOSO', [
            'rol_operativo' => $activeRole?->rol_id,
        ]);
        $request->session()->forget(['auditor_site_id', 'auditor_role_id']);

        return redirect()->route('sedes.index')->with('status', 'Volviste a la vista gerencial.');
    }

    public function switchAuditRole(
        Request $request,
        SedeContext $sedeContext,
        AuditLogger $audit
    ): RedirectResponse {
        $user = Auth::user();
        abort_unless(
            $user instanceof Usuario
                && $user->isGerencia()
                && $sedeContext->isAuditingSite($user),
            403
        );

        $data = $request->validate([
            'rol_id' => ['required', 'integer'],
        ]);
        $role = $sedeContext->selectAuditorRole((int) $data['rol_id'], $user);
        $siteId = $sedeContext->currentSedeId($user);
        $audit->record('CAMBIO_ROL_AUDITORIA', 'roles', (int) $role->rol_id, 'EXITOSO', [
            'sede_id' => $siteId,
            'rol_slug' => $role->slug,
        ]);

        return back()->with('status', 'Perfil operativo de auditoría actualizado.');
    }

    public function cities(int $regionId)
    {
        return response()->json(DB::table('ciudades')->where('region_id', $regionId)->orderBy('nombre')->get(['ciudad_id', 'nombre']));
    }
}
