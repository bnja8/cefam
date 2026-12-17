<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use App\Models\Concerns\ReadsCanonicalPersonIdentity;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PersonalSalud extends Model
{
    use ReadsCanonicalPersonIdentity;

    protected $table = 'personal_salud';

    protected $primaryKey = 'persona_id';

    public $incrementing = false;

    protected $keyType = 'int';

    public $timestamps = false;

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_rut', 'rut');
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(Persona::class, 'persona_id', 'persona_id');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id', 'sede_id');
    }
}
