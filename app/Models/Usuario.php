<?php

namespace App\Models;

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

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
            'creado_at' => 'datetime',
            'bloqueada_at' => 'datetime',
            'intentos_fallidos' => 'integer',
            'sede_id' => 'integer',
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
        return $names !== []
            && $this->roles()->where(function ($query) use ($names): void {
                $query->whereIn('nombre', $names)->orWhereIn('slug', $names);
            })->exists();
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
        return ! $this->isSystemAdmin()
            && $this->hasAnyRole(['admin_sede', 'Administrador', 'Administrador de sede']);
    }

    public function hasPermission(string $slug): bool
    {
        return in_array($slug, $this->effectivePermissions(), true);
    }

    public function hasAnyPermission(array $slugs): bool
    {
        return array_intersect($slugs, $this->effectivePermissions()) !== [];
    }

    public function effectivePermissions(): array
    {
        if ($this->isSystemAdmin()) {
            return PermissionCatalog::allSystemPermissions();
        }
        if ($this->isGerencia() && app(SedeContext::class)->isAuditingSite($this)) {
            return PermissionCatalog::defaultsForRole('admin_sede');
        }
        if ($this->isSiteAdmin()) {
            $siteRole = $this->roles()
                ->where('roles.sede_id', $this->sede_id)
                ->where('roles.slug', 'like', 'admin-sede-%')
                ->with('permissions:permission_id,slug,locked')
                ->first();

            if ($siteRole !== null) {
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

            return PermissionCatalog::defaultsForRole('admin_sede');
        }

        $permissions = $this->roles()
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
}
