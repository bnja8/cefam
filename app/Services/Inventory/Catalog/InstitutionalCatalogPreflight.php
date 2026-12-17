<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Inventory\Catalog;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class InstitutionalCatalogPreflight
{
    private const IDENTITIES = [
        'categorias_producto' => 'nombre',
        'productos' => 'numero_serie',
        'productos_codigo_barra' => 'codigo_barra',
    ];

    public function conflicts(?string $connectionName = null): array
    {
        $connection = DB::connection($connectionName);
        $schema = Schema::connection($connection->getName());
        $grammar = $connection->getQueryGrammar();
        $conflicts = [];

        foreach (self::IDENTITIES as $table => $column) {
            if (! $schema->hasTable($table) || ! $schema->hasColumn($table, $column)) {
                continue;
            }

            $wrappedColumn = $grammar->wrap($column);
            $normalisedIdentity = "LOWER(TRIM({$wrappedColumn}))";
            $duplicates = $connection->table($table)
                ->whereNotNull($column)
                ->selectRaw("MIN({$wrappedColumn}) as sample_value")
                ->selectRaw('COUNT(*) as duplicate_count')
                ->groupByRaw($normalisedIdentity)
                ->havingRaw('COUNT(*) > 1')
                ->get();

            foreach ($duplicates as $duplicate) {
                $conflicts[] = [
                    'table' => $table,
                    'column' => $column,
                    'sample' => $duplicate->sample_value,
                    'count' => (int) $duplicate->duplicate_count,
                ];
            }
        }

        return $conflicts;
    }
}
