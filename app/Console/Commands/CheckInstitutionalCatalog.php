<?php
// Propósito: Implementa una tarea administrable desde la consola y reporta su resultado.

namespace App\Console\Commands;

use App\Services\Inventory\Catalog\InstitutionalCatalogPreflight;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckInstitutionalCatalog extends Command
{
    protected $signature = 'farmacia:catalogo:preflight {--database= : Conexión Laravel que se inspeccionará}';

    protected $description = 'Detecta conflictos de unicidad del catálogo institucional sin modificar datos ni esquema';

    public function handle(InstitutionalCatalogPreflight $preflight): int
    {
        $connectionName = $this->option('database') ?: config('database.default');
        $connection = DB::connection($connectionName);
        $this->line("Conexión: {$connectionName}; base: {$connection->getDatabaseName()}");

        $conflicts = $preflight->conflicts($connectionName);
        if ($conflicts === []) {
            $this->info('No se detectaron conflictos de identidad institucional.');

            return self::SUCCESS;
        }

        $this->error('Se detectaron conflictos; la migración institucional debe detenerse para revisión manual:');
        foreach ($conflicts as $conflict) {
            $this->line(sprintf(
                '- %s.%s=%s (%d registros; valor de muestra)',
                $conflict['table'],
                $conflict['column'],
                var_export($conflict['sample'], true),
                $conflict['count'],
            ));
        }
        $this->warn('El diagnóstico no fusiona, elimina ni modifica registros. Revise las referencias antes de resolver conflictos.');

        return self::FAILURE;
    }
}
