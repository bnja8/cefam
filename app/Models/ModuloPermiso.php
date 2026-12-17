<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModuloPermiso extends Model
{
    protected $table = 'modulos_permisos';

    protected $primaryKey = 'modulo_id';

    public $timestamps = false;

    protected $fillable = [
        'codigo',
        'nombre',
    ];

    public function permisos(): HasMany
    {
        return $this->hasMany(Permission::class, 'module', 'codigo');
    }
}
