<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Box extends Model
{
    protected $table = 'boxes';

    protected $primaryKey = 'box_id';

    protected function casts(): array
    {
        return ['activo' => 'boolean'];
    }

    public function edificio(): BelongsTo
    {
        return $this->belongsTo(Edificio::class, 'edificio_id', 'edificio_id');
    }
}
