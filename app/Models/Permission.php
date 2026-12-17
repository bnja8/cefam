<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Permission extends Model
{
    protected $table = 'permissions';

    protected $primaryKey = 'permission_id';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['locked' => 'boolean'];
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(
            Rol::class,
            'permission_role',
            'permission_id',
            'rol_id',
            'permission_id',
            'rol_id'
        );
    }

    public function modulo(): BelongsTo
    {
        return $this->belongsTo(ModuloPermiso::class, 'module', 'codigo');
    }
}
