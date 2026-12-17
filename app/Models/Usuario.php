<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use App\Models\Concerns\ReadsCanonicalPersonIdentity;
use App\Services\Sedes\SedeContext;
use App\Support\Authorization\PermissionCatalog;
use App\Support\People\PersonName;
use App\Support\Records\HasPublicId;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class Usuario extends Authenticatable
{
    use HasPublicId;
    use Notifiable;
    use ReadsCanonicalPersonIdentity;

    protected $table = 'usuarios';

    protected $primaryKey = 'rut';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    protected $hidden = ['password_hash'];

    public function getNombreCompletoAttribute(): string
    {
        return PersonName::format($this);
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id', 'persona_id');
    }

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'creado_at' => 'datetime',
            'sede_id' => 'integer',
            'email_verified_at' => 'datetime',
            'password_change_required' => 'boolean',
            'temporary_password_expires_at' => 'datetime',
            'auth_session_version' => 'integer',
        ];
    }

    public function getAuthPasswordName(): string
    {
        return 'password_hash';
    }

    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Rol::class,
            'usuario_rol',
            'usuario_rut',
            'rol_id',
            'rut',
            'rol_id'
        )->where('roles.activo', true)->withPivot('asignado_at');
    }

    public function personalSalud(): HasOne
    {
        return $this->hasOne(PersonalSalud::class, 'usuario_rut', 'rut');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id', 'sede_id');
    }

    public function hasAnyRole(array $names): bool
    {
        if ($names === []) {
            return false;
        }

        sort($names);

        return $this->cachedAuthorizationValue('roles:'.implode('|', $names), fn (): bool => $this->roles()
            ->where(function ($query) use ($names): void {
                $query->whereIn('nombre', $names)->orWhereIn('slug', $names);
            })->exists());
    }

    public function hasAnyRoleInSite(array $names, int $sedeId): bool
    {
        if ($names === [] || $sedeId <= 0) {
            return false;
        }

        sort($names);

        return $this->cachedAuthorizationValue('site_roles:'.$sedeId.':'.implode('|', $names), fn (): bool => $this->roles()
            ->where('roles.sede_id', $sedeId)
            ->where(function ($query) use ($names): void {
                $query->whereIn('nombre', $names)->orWhereIn('slug', $names);
            })
            ->exists());
    }

    public function isSystemAdmin(): bool
    {
        return $this->hasAnyRole(['admin_sistema']);
    }

    public function isGerencia(): bool
    {
        return $this->hasAnyRole(['gerencia', 'Gerencia']);
    }

    public function isSiteAdmin(): bool
    {
        $sedeContext = app(SedeContext::class);
        $sedeId = $sedeContext->currentSedeId($this);

        return $this->cachedAuthorizationValue('site_admin:'.($sedeId ?? 'none'), function () use ($sedeContext, $sedeId): bool {
            if ($this->isGerencia() && $sedeContext->isAuditingSite($this)) {
                return $sedeContext->currentAuditorRole($this)?->slug === 'admin-sede-'.$sedeId;
            }

            return ! $this->isSystemAdmin()
                && $sedeId !== null
                && $this->hasAnyRoleInSite(['admin_sede', 'Administrador', 'Administrador de sede'], $sedeId);
        });
    }

    public function hasPermission(string $slug): bool
    {
        return in_array($slug, $this->effectivePermissions(), true);
    }

    public function hasAnyPermission(array $slugs): bool
    {
        return array_intersect($slugs, $this->effectivePermissions()) !== [];
    }

    public function hasRoutePermissions(string $route): bool
    {
        $required = PermissionCatalog::permissionsForRoute($route);

        return $required !== [] && array_diff($required, $this->effectivePermissions()) === [];
    }

    public function effectivePermissions(): array
    {
        $sedeContext = app(SedeContext::class);
        $siteId = $sedeContext->currentSedeId($this);
        $isAuditingSite = $sedeContext->isAuditingSite($this);
        $auditorRoleId = request()->hasSession()
            ? request()->session()->get('auditor_role_id')
            : null;

        return $this->cachedAuthorizationValue(
            'permissions:'.($siteId ?? 'none').':'.(int) $isAuditingSite.':'.($auditorRoleId ?? 'none'),
            function () use ($sedeContext): array {
                if ($sedeContext->isAuditingSite($this)) {
                    $activeRole = $sedeContext->currentAuditorRole($this);
                    if ($activeRole === null) {
                        return [];
                    }

                    $role = Rol::query()
                        ->where('rol_id', $activeRole->rol_id)
                        ->where('sede_id', $sedeContext->currentSedeId($this))
                        ->where('activo', true)
                        ->with('permissions:permission_id,slug')
                        ->first();
                    if ($role === null) {
                        return [];
                    }

                    $permissions = $role->permissions->pluck('slug')
                        ->merge($role->permissions_initialized ? [] : PermissionCatalog::defaultsForRole($role->nombre));

                    if ($activeRole->slug === 'admin-sede-'.$sedeContext->currentSedeId($this)) {
                        $permissions = $permissions->merge(
                            PermissionCatalog::definitions()
                                ->where('locked', true)
                                ->whereIn('slug', PermissionCatalog::defaultsForRole('admin_sede'))
                                ->pluck('slug')
                        );
                    }

                    return $permissions
                        ->unique()
                        ->values()
                        ->all();
                }

                if ($this->isSystemAdmin()) {
                    return PermissionCatalog::allSystemPermissions();
                }

                if ($this->isSiteAdmin()) {
                    $siteId = $sedeContext->currentSedeId($this);
                    $siteRole = $this->roles()
                        ->where('roles.sede_id', $siteId)
                        ->where('roles.slug', 'like', 'admin-sede-%')
                        ->with('permissions:permission_id,slug,locked')
                        ->first();

                    if ($siteRole === null) {
                        return [];
                    }

                    // Keep protected account-management grants while honoring the site-specific permissions configured by Gerencia.
                    $protectedDefaults = PermissionCatalog::definitions()
                        ->where('locked', true)
                        ->whereIn('slug', PermissionCatalog::defaultsForRole('admin_sede'))
                        ->pluck('slug');

                    return $siteRole->permissions->pluck('slug')
                        ->merge($protectedDefaults)
                        ->unique()
                        ->values()
                        ->all();
                }

                $siteId = $sedeContext->currentSedeId($this);
                $scopedRoles = $this->roles()->where(function ($query) use ($siteId): void {
                    $query->whereNull('roles.sede_id');
                    if ($siteId !== null) {
                        $query->orWhere('roles.sede_id', $siteId);
                    }
                });
                $permissions = $scopedRoles
                    ->with('permissions:permission_id,slug')
                    ->get()
                    ->flatMap(fn (Rol $role) => $role->permissions->pluck('slug')
                        ->merge($role->permissions_initialized ? [] : PermissionCatalog::defaultsForRole($role->nombre)))
                    ->unique()
                    ->values()
                    ->all();

                if ($this->isGerencia()) {
                    $permissions = array_values(array_diff($permissions, ['sites.scope_change']));
                    $permissions = array_merge($permissions, ['sites.manage', 'sites.audit.enter']);
                }

                return $permissions;
            }
        );
    }

    public function clearAuthorizationCache(): void
    {
        $attributes = request()->attributes;

        foreach (array_keys($attributes->all()) as $key) {
            if (str_starts_with($key, 'authorization.')) {
                $attributes->remove($key);
            }
        }
    }

    /**
     * Reuses authorization lookups during one request without retaining them across users or requests.
     *
     * @template TValue
     *
     * @param  callable(): TValue  $resolver
     * @return TValue
     */
    private function cachedAuthorizationValue(string $key, callable $resolver): mixed
    {
        $request = request();
        $cacheKey = 'authorization.'.hash('sha256', (string) $this->getAuthIdentifier()."\0".$key);
        if ($request->attributes->has($cacheKey)) {
            return $request->attributes->get($cacheKey);
        }

        $value = $resolver();
        $request->attributes->set($cacheKey, $value);

        return $value;
    }
}
