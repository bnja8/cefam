<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.


namespace App\Models;

use App\Support\People\PersonName;
use App\Support\Records\HasPublicId;
use App\Models\Concerns\ReadsCanonicalPersonIdentity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Paciente extends Model
{
    use HasPublicId;
    use ReadsCanonicalPersonIdentity;

    protected $table = 'pacientes';

    protected $primaryKey = 'persona_id';

    public $incrementing = false;

    protected $keyType = 'int';

    public $timestamps = false;

    public function getNombreCompletoAttribute(): string
    {
        return PersonName::format($this);
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id', 'persona_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    protected function casts(): array
    {
        return [
            'activo' => 'boolean',
        ];
    }
}
