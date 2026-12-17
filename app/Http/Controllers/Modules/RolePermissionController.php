<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\Rol;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class RolePermissionController extends Controller
{
    public function index(
        Request $request,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View {
        $siteId = $this->roleManagerSiteId($request, $siteLinks);

        $roles = DB::table('roles')
            ->when($siteId !== null, fn ($query) => $query->where('sede_id', $siteId))
            ->orderBy('nombre')
            ->get()
            ->reject(fn (object $role): bool => $this->isRetiredLegacySiteRole($role))
            ->values();
        $assignedUsers = DB::table('usuario_rol')
            ->selectRaw('rol_id, COUNT(*) as total')
            ->groupBy('rol_id')
            ->pluck('total', 'rol_id');
        foreach ($roles as $role) {
            $role->assigned_users = (int) $assignedUsers->get($role->rol_id, 0);
            $role->can_toggle = ! $this->isProtectedRole($role, true);
            if (! is_string($role->public_id) || $role->public_id === '') {
                continue;
            }

            $roleSiteId = $siteId ?? ($role->sede_id === null ? null : (int) $role->sede_id);
            $roleSitePublicId = $siteLinks->publicIdFor($roleSiteId);
            $scopedParameters = ['rolePublicId' => $role->public_id];
            if ($roleSitePublicId !== null) {
                $scopedParameters['sede'] = $roleSitePublicId;
            }
            $role->details_url = $recordAccess->signedRoute(
                'roles.permissions.show', 'roles', $role->public_id,
                $scopedParameters, $request
            );
            $role->update_url = $recordAccess->signedRoute(
                'roles.permissions.update', 'roles', $role->public_id,
                $scopedParameters, $request
            );
            $role->toggle_url = $recordAccess->signedRoute(
                'roles.toggle', 'roles', $role->public_id,
                $scopedParameters, $request
            );
        }

        return view('modules.permissions', [
            'roles' => $roles,
            'siteId' => $siteId,
            'usersIndexUrl' => $siteLinks->signedRoute('users.index', 'usuarios', $siteId, $request),
            'permissionsIndexUrl' => $siteLinks->signedRoute('permissions.index', 'roles', $siteId, $request),
            'roleCreateUrl' => $siteLinks->signedRoute('roles.create', 'roles', $siteId, $request),
        ]);
    }

    public function create(Request $request, SedeManagementLinkService $siteLinks): View
    {
        $siteId = $this->roleManagerSiteId($request, $siteLinks);
        $groups = $this->permissionGroups($siteId);
        $definitions = PermissionCatalog::definitions();
        if ($siteId !== null) {
            $definitions = $definitions->whereIn('module', array_keys($groups));
        }

        return view('modules.roles.create', [
            'groups' => $groups,
            'permissions' => $definitions->keyBy('slug'),
            'siteId' => $siteId,
            'permissionsIndexUrl' => $siteLinks->signedRoute('permissions.index', 'roles', $siteId, $request),
            'roleStoreUrl' => $siteLinks->signedRoute('roles.store', 'roles', $siteId, $request),
        ]);
    }

    public function showPermissions(
        string $rolePublicId,
        Request $request,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): View {
        $siteId = $this->roleManagerSiteId($request, $siteLinks);

        $role = Rol::query()
            ->where('public_id', $rolePublicId)
            ->when($siteId !== null, fn ($query) => $query->where('sede_id', $siteId))
            ->firstOrFail();
        abort_if($this->isRetiredLegacySiteRole($role), 404);
        $role->update_url = $recordAccess->signedRoute(
            'roles.permissions.update', 'roles', $rolePublicId,
            array_filter([
                'rolePublicId' => $rolePublicId,
                'sede' => $siteLinks->publicIdFor($siteId),
            ]), $request
        );
        $grants = $role->permissions()->pluck('slug')->all();
        if (! $role->permissions_initialized) {
            $grants = array_values(array_unique(array_merge(
                $grants,
                PermissionCatalog::defaultsForRole($role->nombre)
            )));
        }

        $groups = $this->permissionGroups($siteId);
        $definitions = PermissionCatalog::definitions();
        if ($siteId !== null) {
            $allowedModules = array_keys($groups);
            $definitions = $definitions->whereIn('module', $allowedModules);
            if (! $this->mayGrantInstitutionalClinicalAccess($siteId)) {
                $definitions = $definitions->reject(
                    static fn (array $permission): bool => $permission['slug'] === 'patients.clinical.inter_site.view'
                );
            }
            $grants = array_values(array_intersect($grants, $definitions->pluck('slug')->all()));
        }

        return view('modules.roles.permissions', [
            'role' => $role,
            'groups' => $groups,
            'permissions' => $definitions->keyBy('slug'),
            'roleGrants' => $grants,
            'siteId' => $siteId,
            'permissionsIndexUrl' => $siteLinks->signedRoute('permissions.index', 'roles', $siteId, $request),
        ]);
    }

    public function store(
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): RedirectResponse {
        $siteId = $this->roleManagerSiteId($request, $siteLinks);
        $allowedPermissionSlugs = $this->assignablePermissionSlugs($siteId);
        $nameRules = ['required', 'string', 'max:50'];
        $nameRules[] = $siteId === null
            ? Rule::unique('roles', 'nombre')
            : Rule::unique('roles', 'nombre')->where(fn ($query) => $query->where('sede_id', $siteId));
        if ($siteId !== null) {
            $nameRules[] = static function (string $attribute, mixed $value, \Closure $fail): void {
                if (in_array(mb_strtolower(trim((string) $value)), [
                    'gerencia', 'administrador', 'administrador de sede', 'admin_sistema', 'admin_sede',
                ], true)) {
                    $fail('Ese nombre está reservado para un rol del sistema.');
                }
            };
        }
        $data = $request->validate([
            'nombre' => $nameRules,
            'descripcion' => ['nullable', 'string', 'max:255'],
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in($allowedPermissionSlugs)],
        ]);
        $requestedPermissions = collect($data['permissions'] ?? []);
        $grantedPermissions = DB::table('permissions')
            ->whereIn('slug', $requestedPermissions)
            ->where('locked', false)
            ->whereIn('slug', $allowedPermissionSlugs)
            ->get(['permission_id', 'slug']);
        $permissionIds = $grantedPermissions->pluck('permission_id');

        $baseSlug = Str::slug($data['nombre']);
        if ($baseSlug === '') {
            $baseSlug = 'role';
        }
        $slug = $baseSlug;
        $suffix = 2;
        while (DB::table('roles')->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix++;
        }

        $roleId = DB::transaction(function () use ($data, $slug, $audit, $permissionIds, $grantedPermissions, $siteId): int {
            $roleId = DB::table('roles')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'nombre' => $data['nombre'],
                'descripcion' => $data['descripcion'] ?? null,
                'slug' => $slug,
                'permissions_initialized' => true,
                'sede_id' => $siteId,
            ]);
            if ($permissionIds->isNotEmpty()) {
                DB::table('permission_role')->insert(
                    $permissionIds->map(static fn (int $permissionId): array => [
                        'rol_id' => $roleId,
                        'permission_id' => $permissionId,
                    ])->all()
                );
            }
            $audit->record('CREACION', 'roles', $roleId, 'EXITOSO', [
                'nombre' => $data['nombre'],
                'permisos' => $grantedPermissions->pluck('slug')->values()->all(),
                'sede_id' => $siteId,
            ]);

            return $roleId;
        });

        $rolePublicId = (string) DB::table('roles')->where('rol_id', $roleId)->value('public_id');

        return redirect()->to($recordAccess->signedRoute(
            'roles.permissions.show', 'roles', $rolePublicId,
            array_filter([
                'rolePublicId' => $rolePublicId,
                'sede' => $siteLinks->publicIdFor($siteId),
            ]), $request
        ))->with('status', 'Rol creado correctamente.');
    }

    public function updatePermissions(
        Request $request,
        string $rolePublicId,
        AuditLogger $audit,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks
    ): RedirectResponse {
        $siteId = $this->roleManagerSiteId($request, $siteLinks);

        $role = Rol::query()
            ->where('public_id', $rolePublicId)
            ->when($siteId !== null, fn ($query) => $query->where('sede_id', $siteId))
            ->firstOrFail();
        abort_if($this->isRetiredLegacySiteRole($role), 404);
        abort_if($this->isProtectedRole($role, false), 403);

        $allowedPermissionSlugs = $this->assignablePermissionSlugs($siteId);
        $data = $request->validate([
            'permissions' => ['sometimes', 'array'],
            'permissions.*' => ['string', 'distinct', Rule::in($allowedPermissionSlugs)],
        ]);

        $requested = collect($data['permissions'] ?? []);
        $unlockedRequested = DB::table('permissions')
            ->whereIn('slug', $requested)
            ->where('locked', false)
            ->whereIn('slug', $allowedPermissionSlugs)
            ->pluck('slug');
        $currentLocked = $role->permissions()->where('locked', true)->pluck('slug');
        $currentInterSiteGrant = $this->mayGrantInstitutionalClinicalAccess($siteId)
            ? collect()
            : $role->permissions()->where('slug', 'patients.clinical.inter_site.view')->pluck('slug');
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', $unlockedRequested->merge($currentLocked)->merge($currentInterSiteGrant)->unique())
            ->pluck('permission_id');

        DB::transaction(function () use (
            $role,
            $permissionIds,
            $audit,
            $unlockedRequested,
            $currentLocked,
            $currentInterSiteGrant
        ): void {
            $role->permissions()->sync($permissionIds);
            $role->forceFill(['permissions_initialized' => true])->save();
            $audit->record('ACTUALIZACION_PERMISOS', 'roles', $role->rol_id, 'EXITOSO', [
                'permisos' => $unlockedRequested
                    ->merge($currentLocked)
                    ->merge($currentInterSiteGrant)
                    ->unique()
                    ->values()
                    ->all(),
            ]);
        });

        if (Auth::user() instanceof Usuario) {
            Auth::user()->clearAuthorizationCache();
        }

        return redirect()->to($recordAccess->signedRoute(
            'roles.permissions.show', 'roles', $rolePublicId,
            array_filter([
                'rolePublicId' => $rolePublicId,
                'sede' => $siteLinks->publicIdFor($siteId),
            ]), $request
        ))->with('status', 'Permisos actualizados correctamente.');
    }

    public function toggleStatus(
        string $rolePublicId,
        AuditLogger $audit,
        Request $request,
        SedeManagementLinkService $siteLinks
    ): RedirectResponse {
        $siteId = $this->roleManagerSiteId($request, $siteLinks);

        $role = Rol::query()
            ->where('public_id', $rolePublicId)
            ->when($siteId !== null, fn ($query) => $query->where('sede_id', $siteId))
            ->firstOrFail();
        abort_if($this->isRetiredLegacySiteRole($role), 404);
        abort_if($this->isProtectedRole($role, true), 403);

        $active = ! $role->activo;
        $role->forceFill(['activo' => $active])->save();
        $audit->record('CAMBIO_ESTADO', 'roles', $role->rol_id, 'EXITOSO', [
            'nombre' => $role->nombre,
            'activo' => $active,
        ]);

        return redirect()->to($siteLinks->signedRoute('permissions.index', 'roles', $siteId, $request))->with(
            'status',
            $active ? 'Rol activado correctamente.' : 'Rol desactivado; sus permisos dejaron de aplicarse a las cuentas asignadas.'
        );
    }

    private function roleManagerSiteId(Request $request, SedeManagementLinkService $siteLinks): ?int
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 403);
        $requestedSiteId = $siteLinks->resolveSiteId($request);

        if ($user->isSystemAdmin()) {
            return $requestedSiteId;
        }

        if ($user->isGerencia()) {
            if (app(SedeContext::class)->isAuditingSite($user)) {
                $currentSiteId = app(SedeContext::class)->currentSedeId($user);
                abort_unless($requestedSiteId === null || $requestedSiteId === $currentSiteId, 404);
                abort_unless($user->hasPermission('roles.manage'), 403);

                return $currentSiteId;
            }

            if ($requestedSiteId !== null) {
                abort_unless($user->hasPermission('sites.manage'), 403);

                return $requestedSiteId;
            }
            if (app(SedeContext::class)->isAuditingSite($user)) {
                abort_unless($user->hasPermission('roles.manage'), 403);

                return app(SedeContext::class)->currentSedeId($user);
            }

            abort(403);
        }

        abort_unless($user->isSiteAdmin() && $user->hasPermission('roles.manage'), 403);
        $siteId = app(SedeContext::class)->currentSedeId($user);
        abort_unless($siteId !== null && ($requestedSiteId === null || $requestedSiteId === $siteId), 404);

        return $siteId;
    }

    private function assignablePermissionSlugs(?int $siteId): array
    {
        if ($siteId !== null) {
            return PermissionCatalog::siteRolePermissionSlugs($this->mayGrantInstitutionalClinicalAccess($siteId));
        }

        return PermissionCatalog::definitions()
            ->reject(static fn (array $permission): bool => $permission['slug'] === 'patients.clinical.inter_site.view')
            ->pluck('slug')
            ->all();
    }

    private function permissionGroups(?int $siteId): array
    {
        if ($siteId === null) {
            $groups = PermissionCatalog::groups();
            $groups['patients']['actions'] = array_values(array_filter(
                $groups['patients']['actions'],
                static fn (array $action): bool => $action['slug'] !== 'patients.clinical.inter_site.view'
            ));

            return $groups;
        }

        return PermissionCatalog::siteRoleGroups($this->mayGrantInstitutionalClinicalAccess($siteId));
    }

    private function mayGrantInstitutionalClinicalAccess(?int $siteId): bool
    {
        $user = Auth::user();

        return $siteId !== null
            && $user instanceof Usuario
            && ($user->isSystemAdmin()
                || ($user->isGerencia() && ! app(SedeContext::class)->isAuditingSite($user)));
    }

    private function isProtectedRole(object $role, bool $protectSiteAdministrator): bool
    {
        if (in_array($role->slug, ['admin_sistema', 'gerencia'], true)) {
            return true;
        }

        if ($role->slug === 'admin_sede' && $role->sede_id === null) {
            return true;
        }

        return $protectSiteAdministrator && $role->nombre === 'Administrador de sede';
    }

    private function isRetiredLegacySiteRole(object $role): bool
    {
        if ($role->sede_id === null) {
            return false;
        }

        return in_array($role->slug, [
            'enfermeria-sede-'.$role->sede_id,
            'personal-administrativo-sede-'.$role->sede_id,
        ], true);
    }
}
