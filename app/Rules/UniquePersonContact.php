<?php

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
        $normalizedValue = PersonContactValue::normalize($this->type, $value);
        if ($normalizedValue === null) {
            return;
        }

        $claimedByAnotherPerson = DB::table('person_contact_claims')
            ->where('contact_type', $this->type)
            ->where('normalized_value', $normalizedValue)
            ->where('rut', '<>', $this->rut)
            ->exists();

        if ($claimedByAnotherPerson) {
            $fail($this->type === 'email'
                ? 'Este correo electrónico ya está asociado a otra persona.'
                : 'Este teléfono ya está asociado a otra persona.');
        }
    }
}
