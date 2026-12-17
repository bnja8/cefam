<?php
// Propósito: Representa una entidad persistida y expone sus relaciones y conversiones de datos.

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Persona extends Model
{
    protected $table = 'personas';

    protected $primaryKey = 'persona_id';

    protected $keyType = 'int';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'fecha_nacimiento' => 'date',
        ];
    }

    public function usuario(): HasOne
    {
        return $this->hasOne(Usuario::class, 'persona_id', 'persona_id');
    }

    public function paciente(): HasOne
    {
        return $this->hasOne(Paciente::class, 'persona_id', 'persona_id');
    }

    public function personalSalud(): HasOne
    {
        return $this->hasOne(PersonalSalud::class, 'persona_id', 'persona_id');
    }

    public function personasAutorizadas(): HasMany
    {
        return $this->hasMany(PersonaAutorizada::class, 'persona_id', 'persona_id');
    }
}
