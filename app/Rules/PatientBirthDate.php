<?php
// Propósito: Define una regla de validación reutilizable para datos ingresados por usuarios.

namespace App\Rules;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Carbon;

class PatientBirthDate implements ValidationRule
{
    public const MINIMUM_DATE = '1950-01-01';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::hasValidFormat($value)) {
            $fail('Ingresa una fecha válida con año de cuatro dígitos.');

            return;
        }

        if ($value < self::MINIMUM_DATE) {
            $fail('La fecha de nacimiento debe ser igual o posterior al 01/01/1950.');

            return;
        }

        if ($value > now()->toDateString()) {
            $fail('La fecha de nacimiento no puede ser posterior a hoy.');
        }
    }

    public static function ageLabel(mixed $birthDate, string $emptyLabel = 'Sin informar'): string
    {
        if ($birthDate === null || $birthDate === '') {
            return $emptyLabel;
        }

        $normalizedDate = self::normalize($birthDate);
        if (! self::isCoherent($normalizedDate)) {
            return 'Fecha por revisar';
        }

        return Carbon::parse($normalizedDate)->age.' años';
    }

    private static function isCoherent(?string $birthDate): bool
    {
        return self::hasValidFormat($birthDate)
            && $birthDate >= self::MINIMUM_DATE
            && $birthDate <= now()->toDateString();
    }

    private static function hasValidFormat(mixed $birthDate): bool
    {
        if (! is_string($birthDate)
            || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $birthDate, $parts) !== 1) {
            return false;
        }

        return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function normalize(mixed $birthDate): ?string
    {
        if ($birthDate instanceof DateTimeInterface) {
            return $birthDate->format('Y-m-d');
        }

        return is_string($birthDate) ? $birthDate : null;
    }
}
