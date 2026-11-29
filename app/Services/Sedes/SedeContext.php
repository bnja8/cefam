<?php

namespace App\Services\Sedes;

use App\Models\Usuario;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;

class SedeContext
{
    public function isSystemAdmin(?Usuario $user = null): bool
    {
        return ($user ?? Auth::user()) instanceof Usuario
            && ($user ?? Auth::user())->isSystemAdmin();
    }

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
