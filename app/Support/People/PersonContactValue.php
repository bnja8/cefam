<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\People;

final class PersonContactValue
{
    public static function normalize(string $type, mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        if ($type === 'email') {
            return mb_strtolower(trim($value));
        }

        if ($type !== 'telefono') {
            throw new \InvalidArgumentException('Tipo de contacto no soportado.');
        }

        $normalized = ChileanMobilePhone::normalize(trim($value));
        $digits = preg_replace('/\D/', '', (string) $normalized) ?? '';

        if (preg_match('/^569\d{8}$/', $digits)) {
            return substr($digits, 3);
        }

        if (preg_match('/^9\d{8}$/', $digits)) {
            return substr($digits, 1);
        }

        return $digits;
    }
}
