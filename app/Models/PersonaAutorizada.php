<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use App\Models\Concerns\ReadsCanonicalPersonIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonaAutorizada extends Model
{
    use ReadsCanonicalPersonIdentity;

    protected $table = 'personas_autorizadas';

    protected $primaryKey = 'persona_autorizada_id';

    public $timestamps = false;

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id', 'persona_id');
    }
}
