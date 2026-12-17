<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Edificio extends Model
{
    protected $table = 'edificios';

    protected $primaryKey = 'edificio_id';

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id', 'sede_id');
    }

    public function boxes(): HasMany
    {
        return $this->hasMany(Box::class, 'edificio_id', 'edificio_id');
    }
}
