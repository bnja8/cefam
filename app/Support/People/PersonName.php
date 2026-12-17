<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.
// Normaliza nombres para su consulta y presentación.


namespace App\Support\People;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Facades\DB;
use LogicException;

class PersonName
{
    // Construye la expresión de consulta para el nombre.
    public static function expression(string $table, string $alias): Expression
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $sql = "(SELECT CONCAT_WS(' ', NULLIF(personas.nombres, ''), NULLIF(personas.apellido_paterno, ''), NULLIF(personas.apellido_materno, '')) "
                ."FROM personas WHERE personas.persona_id = {$table}.persona_id) AS {$alias}";
        } elseif ($driver === 'sqlite') {
            $sql = "(SELECT TRIM(COALESCE(personas.nombres, '') || ' ' || COALESCE(personas.apellido_paterno, '') || ' ' || COALESCE(personas.apellido_materno, '')) "
                ."FROM personas WHERE personas.persona_id = {$table}.persona_id) AS {$alias}";
        } else {
            throw new LogicException("Unsupported database driver [{$driver}] for person names.");
        }

        return DB::raw($sql);
    }

    // Formatea el valor para presentarlo de forma consistente.
    public static function format(object $person): string
    {
        if ($person instanceof Model) {
            $identity = $person->persona;
            if ($identity !== null) {
                return self::joinParts([
                    $identity->nombres,
                    $identity->apellido_paterno,
                    $identity->apellido_materno,
                ]);
            }
        }

        $attributes = get_object_vars($person);
        if (isset($attributes['nombre_completo'])) {
            return trim((string) $attributes['nombre_completo']);
        }

        return self::joinParts([
            $person->nombres ?? $person->nombre ?? null,
            $person->apellido_paterno ?? $person->apellidoPaterno ?? null,
            $person->apellido_materno ?? $person->apellidoMaterno ?? null,
        ]);
    }

    // Filtra los registros que coinciden con el término.
    public static function whereMatches(QueryBuilder|EloquentBuilder $query, string $table, string $term): void
    {
        $tokens = preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($tokens as $token) {
            $like = '%'.$token.'%';
            $query->whereExists(function (QueryBuilder $nameQuery) use ($table, $like): void {
                $nameQuery->selectRaw('1')
                    ->from('personas')
                    ->whereColumn('personas.persona_id', "{$table}.persona_id")
                    ->where(function (QueryBuilder $fields) use ($like): void {
                        $fields->where('personas.nombres', 'like', $like)
                            ->orWhere('personas.apellido_paterno', 'like', $like)
                            ->orWhere('personas.apellido_materno', 'like', $like);
                    });
            });
        }
    }

    public static function orderBy(QueryBuilder|EloquentBuilder $query, string $table, string $direction = 'asc'): void
    {
        if (! in_array(strtolower($direction), ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('La dirección de orden debe ser asc o desc.');
        }

        $driver = DB::connection()->getDriverName();
        $nameExpression = in_array($driver, ['mysql', 'mariadb'], true)
            ? "CONCAT_WS(' ', personas.apellido_paterno, personas.apellido_materno, personas.nombres)"
            : "COALESCE(personas.apellido_paterno, '') || ' ' || COALESCE(personas.apellido_materno, '') || ' ' || COALESCE(personas.nombres, '')";

        $query->orderByRaw(
            "(SELECT {$nameExpression} FROM personas WHERE personas.persona_id = {$table}.persona_id) {$direction}"
        );
    }

    private static function joinParts(array $parts): string
    {
        return implode(' ', array_filter(array_map(
            static fn ($part): string => trim((string) ($part ?? '')),
            $parts
        ), static fn (string $part): bool => $part !== ''));
    }
}
