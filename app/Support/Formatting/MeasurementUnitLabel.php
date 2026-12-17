<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Formatting;

use Illuminate\Support\Str;

final class MeasurementUnitLabel
{
    public static function format(?string $code, ?string $name): string
    {
        $code = trim((string) $code);
        $name = trim((string) $name);

        if ($name === '') {
            return $code;
        }

        if ($code === '' || self::normalize($code) === self::normalize($name)) {
            return $name;
        }

        return "{$name} ({$code})";
    }

    private static function normalize(string $value): string
    {
        return Str::lower(Str::ascii($value));
    }
}
