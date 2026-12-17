<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Modules;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use App\Services\Sedes\SedeManagementLinkService;
use App\Support\People\PersonName;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class ModuleUserManagementService
{
    public function availablePersonal(?string $userRut = null, ?int $managementSedeId = null): Collection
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
            ->tap(fn ($query) => PersonName::orderBy($query, 'personal_salud'))
            ->get(['rut', PersonName::expression('personal_salud', 'nombre_completo')]);
    }

    public function userRutForPublicId(string $userPublicId, ?int $managementSedeId = null): string
    {
        $userRut = $this->usersForManagementSite($managementSedeId)
            ->where('public_id', $userPublicId)->value('rut');
        abort_unless(is_string($userRut), 404);

        return $userRut;
    }

    public function availableRoles(?int $currentRoleId = null, ?int $managementSedeId = null): Collection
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
            $query->where('roles.sede_id', $managementSedeId);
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

        if ($managementSedeId !== null) {
            $query->where('roles.sede_id', $managementSedeId);
        } else {
            $query->whereNull('roles.sede_id');
        }

        return $query->orderBy('roles.nombre')->get(['roles.rol_id', 'roles.nombre', 'roles.activo', 'roles.sede_id', 'roles.slug']);
    }

    public function canAssignRole(object $role, ?int $managementSedeId = null): bool
    {
        $user = Auth::user();
        if (! $user instanceof Usuario) {
            return false;
        }
        if ($user->isSystemAdmin()) {
            return $managementSedeId === null
                ? $role->sede_id === null
                : $this->belongsToSite($role, $managementSedeId);
        }
        if ($user->isGerencia()) {
            if ($managementSedeId !== null) {
                return $this->belongsToSite($role, $managementSedeId);
            }

            return ! app(SedeContext::class)->isAuditingSite($user)
                && $role->sede_id === null
                && $role->slug === 'gerencia';
        }
        if ($user->isSiteAdmin() && $user->hasPermission('roles.manage')) {
            $siteId = $managementSedeId ?? app(SedeContext::class)->currentSedeId($user);
            $isReserved = in_array($role->slug, ['admin_sistema', 'gerencia'], true)
                || in_array($role->nombre, ['Gerencia', 'admin_sistema', 'Administrador', 'Administrador de sede', 'admin_sede'], true);

            return ! $isReserved
                && $siteId !== null
                && $this->belongsToSite($role, $siteId);
        }

        return false;
    }

    private function belongsToSite(object $role, int $siteId): bool
    {
        return (int) $role->sede_id === $siteId;
    }

    public function userManagementSiteId(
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

    public function usersForManagementSite(?int $managementSedeId)
    {
        return $this->siteScopedQuery(DB::table('usuarios'), 'usuarios.sede_id', $managementSedeId);
    }

    public function siteScopedQuery($query, string $column, ?int $managementSedeId)
    {
        $user = Auth::user();
        if ($managementSedeId !== null && $user instanceof Usuario && ($user->isSystemAdmin() || $user->isGerencia())) {
            return $query->where($column, $managementSedeId);
        }

        return app(SedeContext::class)->scope($query, $column)
            ->when($managementSedeId !== null, fn ($query) => $query->where($column, $managementSedeId));
    }
}
