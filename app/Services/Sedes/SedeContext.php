<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Sedes;

use App\Models\Usuario;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class SedeContext
{
    private const AUDITOR_ROLE_SESSION_KEY = 'auditor_role_id';

    public function isSystemAdmin(?Usuario $user = null): bool
    {
        return ($user ?? Auth::user()) instanceof Usuario
            && ($user ?? Auth::user())->isSystemAdmin();
    }

    // Obtiene la sede operativa según el tipo de cuenta y el modo de auditoría activo.
    public function currentSedeId(?Usuario $user = null): ?int
    {
        $user ??= Auth::user();
        if (! $user instanceof Usuario) {
            return null;
        }

        $sedeId = $user->isGerencia()
            ? Session::get('auditor_site_id')
            : ($user->isSystemAdmin() ? Session::get('active_sede_id') : $user->sede_id);

        return is_numeric($sedeId) && (int) $sedeId > 0 ? (int) $sedeId : null;
    }

    public function currentAuditorRole(?Usuario $user = null): ?object
    {
        $user ??= Auth::user();
        if (! $this->isAuditingSite($user)) {
            return null;
        }

        $siteId = $this->currentSedeId($user);
        $roleId = Session::get(self::AUDITOR_ROLE_SESSION_KEY);
        $role = is_numeric($roleId)
            ? DB::table('roles')
                ->where('rol_id', (int) $roleId)
                ->where('sede_id', $siteId)
                ->where('activo', true)
                ->first(['rol_id', 'nombre', 'slug', 'permissions_initialized'])
            : null;

        if ($role !== null) {
            return $role;
        }

        if (Session::has(self::AUDITOR_ROLE_SESSION_KEY)) {
            return null;
        }

        $administratorRole = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->where('activo', true)
            ->first(['rol_id', 'nombre', 'slug', 'permissions_initialized']);

        if ($administratorRole !== null) {
            Session::put(self::AUDITOR_ROLE_SESSION_KEY, (int) $administratorRole->rol_id);
        }

        return $administratorRole;
    }

    public function auditorRoleOptions(?Usuario $user = null): Collection
    {
        $user ??= Auth::user();
        if (! $this->isAuditingSite($user)) {
            return collect();
        }

        return DB::table('roles')
            ->where('sede_id', $this->currentSedeId($user))
            ->where('activo', true)
            ->orderBy('nombre')
            ->get(['rol_id', 'nombre', 'slug']);
    }

    public function selectAuditorRole(int $roleId, ?Usuario $user = null): object
    {
        $user ??= Auth::user();
        abort_unless($this->isAuditingSite($user), 403);

        $role = DB::table('roles')
            ->where('rol_id', $roleId)
            ->where('sede_id', $this->currentSedeId($user))
            ->where('activo', true)
            ->first(['rol_id', 'nombre', 'slug']);
        abort_unless($role, 404);

        Session::put(self::AUDITOR_ROLE_SESSION_KEY, $roleId);

        return $role;
    }

    public function clearAuditorRole(): void
    {
        Session::forget(self::AUDITOR_ROLE_SESSION_KEY);
    }

    public function scope(Builder|EloquentBuilder $query, string $column = 'sede_id', ?Usuario $user = null): Builder|EloquentBuilder
    {
        $user ??= Auth::user();
        $sedeId = $this->currentSedeId($user);

        if ($sedeId !== null) {
            return $query->where($column, $sedeId);
        }

        return $this->isSystemAdmin($user) || ($user instanceof Usuario && $user->isGerencia())
            ? $query
            : $query->whereRaw('1 = 0');
    }

    public function scopeProcess(Builder|EloquentBuilder $query, string $column = 'sede_id'): Builder|EloquentBuilder
    {
        return Auth::user() === null ? $query : $this->scope($query, $column);
    }

    // Resuelve el contexto que puede escribirse y bloquea operaciones fuera de la sede activa.
    public function writeSedeId(?int $requestedSedeId = null, ?Usuario $user = null): int
    {
        $user ??= Auth::user();
        if (! $user instanceof Usuario) {
            throw ValidationException::withMessages(['sede_id' => 'Inicia sesión para seleccionar una sede.']);
        }

        if ($user->isGerencia() && ! $this->isAuditingSite($user)) {
            abort(403, 'Ingresa al modo Auditor de una sede para realizar operaciones locales.');
        }

        $sedeId = $user->isSystemAdmin()
            ? ($requestedSedeId ?? $this->currentSedeId($user))
            : ($user->isGerencia() ? $this->currentSedeId($user) : (int) $user->sede_id);

        if (! $sedeId || ($requestedSedeId !== null && ! $user->isSystemAdmin() && $requestedSedeId !== $sedeId)) {
            throw ValidationException::withMessages(['sede_id' => 'Selecciona una sede válida antes de continuar.']);
        }

        $active = DB::table('sedes')->where('sede_id', $sedeId)->where('activa', true)->exists();
        if (! $active) {
            throw ValidationException::withMessages(['sede_id' => 'La sede seleccionada no está activa.']);
        }

        return (int) $sedeId;
    }

    // Comprueba que una operación solicitada pertenezca a la sede que el usuario puede administrar.
    public function assertCurrentSede(int $sedeId, ?Usuario $user = null): void
    {
        $user ??= Auth::user();
        if ($user instanceof Usuario && $user->isSystemAdmin()) {
            return;
        }
        if ($user instanceof Usuario && $user->isGerencia()) {
            if ($this->isAuditingSite($user) && $this->currentSedeId($user) === $sedeId) {
                return;
            }

            abort(404);
        }

        if (! $user instanceof Usuario || $this->currentSedeId($user) !== $sedeId) {
            abort(404);
        }
    }

    public function assertCanManageSite(int $sedeId, ?Usuario $user = null, string $siteAdminPermission = 'facilities.manage'): void
    {
        $user ??= Auth::user();
        abort_unless($user instanceof Usuario, 403);

        if ($user->isSystemAdmin()) {
            return;
        }

        if ($user->isGerencia()) {
            if ($this->isAuditingSite($user)) {
                abort_unless($this->currentSedeId($user) === $sedeId, 404);
                abort_unless($user->hasPermission($siteAdminPermission), 403);

                return;
            }

            abort_unless($user->hasPermission('sites.manage'), 403);

            return;
        }

        $this->assertCurrentSede($sedeId, $user);
        abort_unless($user->hasPermission($siteAdminPermission), 403);
    }

    public function isAuditingSite(?Usuario $user = null): bool
    {
        $user ??= Auth::user();

        return $user instanceof Usuario
            && $user->isGerencia()
            && $this->currentSedeId($user) !== null;
    }
}
