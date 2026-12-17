<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Sede extends Model
{
    protected $table = 'sedes';

    protected $primaryKey = 'sede_id';

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class, 'region_id', 'region_id');
    }

    public function ciudad(): BelongsTo
    {
        return $this->belongsTo(Ciudad::class, 'ciudad_id', 'ciudad_id');
    }

    public function edificios(): HasMany
    {
        return $this->hasMany(Edificio::class, 'sede_id', 'sede_id');
    }
}
