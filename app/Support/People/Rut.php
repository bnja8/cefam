<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\People;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class Rut
{
    // Limpia el RUT y conserva sus caracteres válidos.
    public static function limpiarRut(string $rut): string
    {
        return strtoupper((string) preg_replace('/[\s.-]+/u', '', trim($rut)));
    }

    public static function formatearRut(string $rut): string
    {
        $cleanRut = self::limpiarRut($rut);
        if (! preg_match('/^\d{1,8}[0-9K]?$/', $cleanRut)) {
            return trim($rut);
        }

        $hasVerifier = strlen($cleanRut) > 8
            || (strlen($cleanRut) === 8 && self::validarRut($cleanRut));
        $body = $hasVerifier ? substr($cleanRut, 0, -1) : $cleanRut;
        $formattedBody = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $body);

        return $hasVerifier ? $formattedBody.'-'.substr($cleanRut, -1) : $formattedBody;
    }

    // Valida el RUT mediante su dígito verificador.
    public static function validarRut(string $rut): bool
    {
        $cleanRut = self::limpiarRut($rut);
        if (! preg_match('/^\d{7,8}[0-9K]$/', $cleanRut)) {
            return false;
        }

        $body = substr($cleanRut, 0, -1);
        $expectedVerifier = substr($cleanRut, -1);
        $sum = 0;
        $weight = 2;

        for ($index = strlen($body) - 1; $index >= 0; $index--) {
            $sum += (int) $body[$index] * $weight;
            $weight = $weight === 7 ? 2 : $weight + 1;
        }

        $modulo = $sum % 11;
        $verifier = match ($modulo) {
            0 => '0',
            1 => 'K',
            default => (string) (11 - $modulo),
        };

        return $verifier === $expectedVerifier;
    }

    public static function whereMatches(QueryBuilder|EloquentBuilder $query, string $column, string $term): void
    {
        $normalizedTerm = self::limpiarRut($term);
        if ($normalizedTerm === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereRaw(
            "REPLACE(REPLACE(REPLACE(UPPER({$column}), '.', ''), '-', ''), ' ', '') LIKE ?",
            ['%'.$normalizedTerm.'%']
        );
    }

    public static function whereEquals(QueryBuilder|EloquentBuilder $query, string $column, string $term): void
    {
        $normalizedTerm = self::limpiarRut($term);
        if ($normalizedTerm === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereRaw(
            "REPLACE(REPLACE(REPLACE(UPPER({$column}), '.', ''), '-', ''), ' ', '') = ?",
            [$normalizedTerm]
        );
    }
}
