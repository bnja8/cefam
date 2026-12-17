<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Services\Inventory\Catalog\InstitutionalCatalogPreflight;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CATALOG_IDENTITIES = [
        'categorias_producto' => [
            'column' => 'nombre',
            'global_index' => 'categorias_producto_nombre_global_unique',
            'site_index' => 'categorias_producto_sede_nombre_unique',
        ],
        'productos' => [
            'column' => 'numero_serie',
            'global_index' => 'productos_numero_serie_global_unique',
            'site_index' => 'productos_sede_numero_serie_unique',
        ],
        'productos_codigo_barra' => [
            'column' => 'codigo_barra',
            'global_index' => 'productos_codigo_barra_global_unique',
            'site_index' => 'productos_codigo_barra_sede_codigo_barra_unique',
        ],
    ];

    public function up(): void
    {
        $this->assertNoInstitutionalDuplicates();

        foreach (self::CATALOG_IDENTITIES as $tableName => $identity) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $columns = [$identity['column']];
            $globalIndexName = $identity['global_index'];
            if (! $this->hasUniqueIndex($tableName, $columns)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->unique($columns, $globalIndexName));
            }

            if (Schema::hasColumn($tableName, 'sede_id')) {
                $this->dropUniqueIndexes($tableName, ['sede_id', ...$columns]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::CATALOG_IDENTITIES as $tableName => $identity) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            $columns = [$identity['column']];
            if (Schema::hasColumn($tableName, 'sede_id')) {
                $siteColumns = ['sede_id', ...$columns];
                if (! $this->hasUniqueIndex($tableName, $siteColumns)) {
                    Schema::table($tableName, fn (Blueprint $table) => $table->unique($siteColumns, $identity['site_index']));
                }
            }

            $globalIndexName = $identity['global_index'];
            if (Schema::hasIndex($tableName, $globalIndexName)) {
                Schema::table($tableName, fn (Blueprint $table) => $table->dropUnique($globalIndexName));
            }
        }
    }

    private function assertNoInstitutionalDuplicates(): void
    {
        $duplicates = app(InstitutionalCatalogPreflight::class)->conflicts(DB::getDefaultConnection());

        if ($duplicates !== []) {
            $formattedDuplicates = array_map(
                static fn (array $duplicate): string => "{$duplicate['table']}.{$duplicate['column']}="
                    .var_export($duplicate['sample'], true)
                    ." ({$duplicate['count']} registros; valor de muestra)",
                $duplicates,
            );
            throw new RuntimeException(
                'No se puede aplicar el catálogo institucional mientras existan identidades duplicadas. '
                .'Revise y resuelva manualmente sin fusionar ni borrar referencias: '.implode('; ', $formattedDuplicates)
            );
        }
    }

    private function hasUniqueIndex(string $tableName, array $columns): bool
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === $columns) {
                return true;
            }
        }

        return false;
    }

    private function dropUniqueIndexes(string $tableName, array $columns): void
    {
        foreach (Schema::getIndexes($tableName) as $index) {
            if (($index['unique'] ?? false) && ($index['columns'] ?? []) === $columns) {
                $indexName = $index['name'];
                Schema::table($tableName, fn (Blueprint $table) => $table->dropUnique($indexName));
            }
        }
    }
};
