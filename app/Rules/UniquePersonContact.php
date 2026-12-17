<?php
// Propósito: Define una regla de validación reutilizable para datos ingresados por usuarios.

namespace App\Rules;

use App\Support\People\PersonContactValue;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Facades\DB;

final class UniquePersonContact implements ValidationRule
{
    public function __construct(
        private readonly string $type,
        private readonly string $rut
    ) {
        if (! in_array($type, ['email', 'telefono'], true)) {
            throw new \InvalidArgumentException('Tipo de contacto no soportado.');
        }
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->type !== 'email') {
            return;
        }

        $normalizedValue = PersonContactValue::normalize($this->type, $value);
        if ($normalizedValue === null) {
            return;
        }

        $claimedByAnotherAccount = DB::table('usuarios')
            ->whereRaw('LOWER(TRIM(email)) = ?', [$normalizedValue])
            ->where('rut', '<>', $this->rut)
            ->exists();

        if ($claimedByAnotherAccount) {
            $fail('Este correo electrónico ya está asociado a otra cuenta.');
        }
    }
}
