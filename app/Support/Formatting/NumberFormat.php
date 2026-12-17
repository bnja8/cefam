<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.


namespace App\Support\Formatting;

class NumberFormat
{
    // Formatea el valor para presentarlo de forma consistente.
    public static function format(int|float|string|null $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        $formatted = number_format((float) $value, 2, ',', '.');

        return rtrim(rtrim($formatted, '0'), ',');
    }

    public static function forInput(mixed $value): string
    {
        if (! is_numeric($value)) {
            return '';
        }

        $number = trim((string) $value);

        return preg_match('/^[+-]?\d*\.\d+$/D', $number) ? rtrim(rtrim($number, '0'), '.') : $number;
    }
}
