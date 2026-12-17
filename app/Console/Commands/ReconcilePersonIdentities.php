<?php
// Propósito: Implementa una tarea administrable desde la consola y reporta su resultado.

namespace App\Console\Commands;

use App\Support\People\Rut;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class ReconcilePersonIdentities extends Command
{
    protected $signature = 'farmacia:identidades:conciliar
        {--database= : Conexión Laravel que se inspeccionará}
        {--export= : Nombre de archivo JSON para guardar el reporte sensible en almacenamiento privado}';

    protected $description = 'Diagnostica conflictos de identidad y referencias RUT sin modificar datos';

    private const PROFILE_TABLES = ['usuarios', 'pacientes', 'personal_salud', 'personas_autorizadas'];

    public function handle(): int
    {
        $connectionName = $this->option('database') ?: config('database.default');
        $connection = DB::connection($connectionName);
        $report = [
            'generated_at' => now()->toIso8601String(),
            'connection' => $connectionName,
            'database' => $connection->getDatabaseName(),
            'diagnostic_only' => true,
            'summary' => [],
            'conflicts' => [],
            'rut_reference_columns' => [],
            'rut_equivalence_map' => [],
        ];

        $this->collectRutFindings($connectionName, $report);
        $this->collectIdentityDifferences($connectionName, $report);
        $this->collectBrokenReferences($connectionName, $report);
        $this->collectLegacyRutOrphans($connectionName, $report);
        $this->collectUserProfessionalAssociations($connectionName, $report);
        $this->collectMigrationReferences($connectionName, $report);

        foreach ($report['conflicts'] as $type => $rows) {
            $report['summary'][$type] = count($rows);
        }

        if ($this->option('export')) {
            $path = $this->writePrivateReport((string) $this->option('export'), $report);
            $this->line('Reporte sensible exportado a almacenamiento privado: '.$path);
        }

        $this->line("Conexión inspeccionada: {$connectionName}; base: ".$connection->getDatabaseName());
        $this->line('El diagnóstico no modifica registros ni esquema.');
        $this->line('Columnas con referencias RUT pendientes de evaluar: '.count($report['rut_reference_columns']));
        if ($report['summary'] === []) {
            $this->info('No se detectaron conflictos en las categorías inspeccionadas.');
        } else {
            $this->table(
                ['Categoría', 'Registros detectados'],
                collect($report['summary'])->map(
                    static fn (int $count, string $category): array => [$category, $count]
                )->values()->all()
            );
            $this->warn('La consola muestra solo conteos. Revise un reporte privado para consultar referencias y valores.');
        }

        return $report['summary'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private function collectRutFindings(string $connectionName, array &$report): void
    {
        $normalizedValues = [];
        $formattedReferences = [];
        foreach ($this->tableNames($connectionName) as $table) {
            foreach (Schema::connection($connectionName)->getColumns($table) as $column) {
                $columnName = (string) $column['name'];
                if ($columnName !== 'rut' && ! str_ends_with($columnName, '_rut')) {
                    continue;
                }

                $primaryColumns = $this->primaryKeyColumns($connectionName, $table);
                $selectColumns = array_values(array_unique([...$primaryColumns, $columnName]));
                foreach (DB::connection($connectionName)->table($table)
                    ->select($selectColumns)
                    ->whereNotNull($columnName)
                    ->cursor() as $row) {
                    $raw = (string) $row->{$columnName};
                    $normalized = Rut::limpiarRut($raw);
                    $reference = [
                        'table' => $table,
                        'column' => $columnName,
                        'key' => $this->rowKey($row, $primaryColumns),
                        'raw_value' => $raw,
                        'normalized_value' => $normalized,
                    ];
                    if (! Rut::validarRut($raw)) {
                        $report['conflicts']['invalid_ruts'][] = $reference;
                    }
                    if ($normalized !== '') {
                        $normalizedValues[$normalized][$raw][] = $reference;
                    }
                    if (Rut::validarRut($raw) && $normalized !== $raw) {
                        $formattedReferences[$normalized][$raw][] = $reference;
                    }
                }
            }
        }

        foreach ($normalizedValues as $normalized => $rawValues) {
            if (count($rawValues) < 2) {
                continue;
            }
            $report['conflicts']['normalization_collisions'][] = [
                'normalized_value' => (string) $normalized,
                'source_values' => array_values($rawValues),
            ];
        }

        foreach ($formattedReferences as $normalized => $formats) {
            $report['rut_equivalence_map'][] = [
                'normalized_value' => (string) $normalized,
                'source_formats' => array_map(
                    static fn (string $raw, array $references): array => [
                        'raw_value' => $raw,
                        'references' => $references,
                    ],
                    array_keys($formats),
                    array_values($formats),
                ),
            ];
        }
    }

    private function collectIdentityDifferences(string $connectionName, array &$report): void
    {
        if (! Schema::connection($connectionName)->hasTable('personas')
            || ! Schema::connection($connectionName)->hasColumn('personas', 'rut')) {
            $report['conflicts']['missing_canonical_identity_table'][] = [
                'message' => 'No existe la tabla personas con una columna rut.',
            ];

            return;
        }

        $identityFields = [
            'nombre' => 'nombres',
            'apellidoPaterno' => 'apellido_paterno',
            'apellidoMaterno' => 'apellido_materno',
            'fecha_nacimiento' => 'fecha_nacimiento',
            'telefono' => 'telefono',
        ];
        foreach (self::PROFILE_TABLES as $table) {
            if (! Schema::connection($connectionName)->hasTable($table)
                || ! Schema::connection($connectionName)->hasColumn($table, 'rut')) {
                continue;
            }
            $availableFields = array_filter(
                $identityFields,
                static fn (string $canonicalField, string $legacyField): bool => (
                    Schema::connection($connectionName)->hasColumn($table, $legacyField)
                    && Schema::connection($connectionName)->hasColumn('personas', $canonicalField)
                ),
                ARRAY_FILTER_USE_BOTH
            );

            foreach (DB::connection($connectionName)->table($table)->orderBy('rut')->cursor() as $profile) {
                $person = DB::connection($connectionName)->table('personas')
                    ->where('rut', $profile->rut)->first();
                if ($person === null) {
                    continue;
                }
                foreach ($availableFields as $legacyField => $canonicalField) {
                    $legacyValue = $profile->{$legacyField};
                    $canonicalValue = $person->{$canonicalField};
                    if ($legacyValue === null || trim((string) $legacyValue) === ''
                        || $canonicalValue === null || trim((string) $canonicalValue) === ''
                        || $this->normalizeIdentityValue($legacyField, (string) $legacyValue)
                            === $this->normalizeIdentityValue($legacyField, (string) $canonicalValue)) {
                        continue;
                    }
                    $report['conflicts']['identity_differences'][] = [
                        'table' => $table,
                        'rut' => (string) $profile->rut,
                        'field' => $legacyField,
                        'profile_value' => (string) $legacyValue,
                        'canonical_value' => (string) $canonicalValue,
                    ];
                }
            }
        }
    }

    private function collectBrokenReferences(string $connectionName, array &$report): void
    {
        $schema = Schema::connection($connectionName);
        foreach ($this->tableNames($connectionName) as $table) {
            foreach ($schema->getForeignKeys($table) as $foreignKey) {
                $referencedTable = $foreignKey['foreign_table'] ?? null;
                $sourceColumns = $foreignKey['columns'] ?? [];
                $targetColumns = $foreignKey['foreign_columns'] ?? [];
                if (! is_string($referencedTable) || $sourceColumns === [] || count($sourceColumns) !== count($targetColumns)) {
                    continue;
                }
                if (! array_filter($sourceColumns, static fn (string $column): bool =>
                    $column === 'rut' || str_ends_with($column, '_rut'))) {
                    continue;
                }

                $query = DB::connection($connectionName)->table($table.' as source')
                    ->leftJoin($referencedTable.' as target', function ($join) use ($sourceColumns, $targetColumns): void {
                        foreach ($sourceColumns as $index => $sourceColumn) {
                            $join->on('source.'.$sourceColumn, '=', 'target.'.$targetColumns[$index]);
                        }
                    });
                foreach ($sourceColumns as $sourceColumn) {
                    $query->whereNotNull('source.'.$sourceColumn);
                }
                $query->whereNull('target.'.$targetColumns[0]);
                $orphanRows = $query->select([
                    ...array_map(static fn (string $column): string => 'source.'.$column, $this->primaryKeyColumns($connectionName, $table)),
                    ...array_map(static fn (string $column): string => 'source.'.$column, $sourceColumns),
                ])->get();

                foreach ($orphanRows as $orphan) {
                    $report['conflicts']['orphan_references'][] = [
                        'table' => $table,
                        'referenced_table' => $referencedTable,
                        'key' => (array) $orphan,
                    ];
                }
            }
        }
    }

    private function collectUserProfessionalAssociations(string $connectionName, array &$report): void
    {
        $schema = Schema::connection($connectionName);
        if (! $schema->hasTable('personal_salud')
            || ! $schema->hasColumn('personal_salud', 'usuario_rut')
            || ! $schema->hasTable('usuarios')) {
            return;
        }

        $staff = DB::connection($connectionName)->table('personal_salud as staff')
            ->leftJoin('usuarios as users', 'users.rut', '=', 'staff.usuario_rut')
            ->whereNotNull('staff.usuario_rut')
            ->select([
                'staff.rut as staff_rut',
                'staff.usuario_rut',
                'staff.persona_id as staff_persona_id',
                'users.rut as matched_user_rut',
                'users.persona_id as user_persona_id',
            ])
            ->get();

        foreach ($staff as $association) {
            $sameIdentity = $association->matched_user_rut !== null
                && ($association->staff_persona_id !== null
                && $association->user_persona_id !== null
                ? (string) $association->staff_persona_id === (string) $association->user_persona_id
                : Rut::limpiarRut((string) $association->staff_rut)
                    === Rut::limpiarRut((string) $association->usuario_rut));
            if ($sameIdentity) {
                continue;
            }
            $report['conflicts']['user_professional_mismatches'][] = [
                'professional_rut' => (string) $association->staff_rut,
                'user_rut' => (string) $association->usuario_rut,
            ];
        }
    }

    private function collectLegacyRutOrphans(string $connectionName, array &$report): void
    {
        $schema = Schema::connection($connectionName);
        foreach ($this->tableNames($connectionName) as $table) {
            if (in_array($table, [...self::PROFILE_TABLES, 'personas'], true)) {
                continue;
            }

            $foreignKeys = $schema->getForeignKeys($table);
            foreach ($schema->getColumns($table) as $column) {
                $columnName = (string) $column['name'];
                if (! str_ends_with($columnName, '_rut')) {
                    continue;
                }

                $targetTable = $this->inferredRutTarget($columnName);
                if ($targetTable === null || ! $schema->hasTable($targetTable)
                    || collect($foreignKeys)->contains(
                        static fn (array $foreignKey): bool =>
                            ($foreignKey['columns'] ?? []) === [$columnName]
                            && ($foreignKey['foreign_table'] ?? null) === $targetTable
                    )) {
                    continue;
                }

                $primaryColumns = $this->primaryKeyColumns($connectionName, $table);
                $query = DB::connection($connectionName)->table($table.' as source')
                    ->leftJoin($targetTable.' as target', 'target.rut', '=', 'source.'.$columnName)
                    ->whereNotNull('source.'.$columnName)
                    ->whereNull('target.rut')
                    ->select([
                        ...array_map(static fn (string $key): string => 'source.'.$key, $primaryColumns),
                        'source.'.$columnName,
                    ]);

                foreach ($query->cursor() as $orphan) {
                    $report['conflicts']['orphan_references'][] = [
                        'table' => $table,
                        'column' => $columnName,
                        'referenced_table' => $targetTable,
                        'key' => (array) $orphan,
                    ];
                }
            }
        }
    }

    private function inferredRutTarget(string $column): ?string
    {
        if (str_contains($column, 'paciente')) {
            return 'pacientes';
        }
        if (str_contains($column, 'profesional')
            || str_contains($column, 'medico')
            || str_contains($column, 'farmaceutico')
            || str_contains($column, 'quimico')) {
            return 'personal_salud';
        }
        if (str_contains($column, 'usuario')
            || str_contains($column, 'responsable')
            || str_contains($column, 'autorizador')
            || str_contains($column, 'autoriza')
            || str_contains($column, 'atendida')
            || str_contains($column, 'reconocida')
            || str_contains($column, 'registrado')
            || str_contains($column, 'creado')
            || str_contains($column, 'firmado')
            || str_contains($column, 'verifica')
            || str_contains($column, 'solicita')
            || str_contains($column, 'ejecutado')) {
            return 'usuarios';
        }

        return null;
    }

    private function collectMigrationReferences(string $connectionName, array &$report): void
    {
        foreach ($this->tableNames($connectionName) as $table) {
            foreach (Schema::connection($connectionName)->getColumns($table) as $column) {
                $columnName = (string) $column['name'];
                if ($columnName === 'rut' || str_ends_with($columnName, '_rut')) {
                    $report['rut_reference_columns'][] = [
                        'table' => $table,
                        'column' => $columnName,
                        'count' => DB::connection($connectionName)->table($table)
                            ->whereNotNull($columnName)->count(),
                    ];
                }
            }
        }
    }

    private function tableNames(string $connectionName): array
    {
        return array_values(array_filter(
            array_map(
                static fn (array $table): ?string => $table['name'] ?? null,
                Schema::connection($connectionName)->getTables()
            ),
            static fn (?string $name): bool => is_string($name) && $name !== ''
        ));
    }

    private function primaryKeyColumns(string $connectionName, string $table): array
    {
        $primary = collect(Schema::connection($connectionName)->getIndexes($table))->first(
            static fn (array $index): bool => ($index['primary'] ?? false)
        );

        return $primary['columns'] ?? [];
    }

    private function rowKey(object $row, array $columns): array
    {
        $key = [];
        foreach ($columns as $column) {
            $key[$column] = $row->{$column} ?? null;
        }

        return $key;
    }

    private function normalizeIdentityValue(string $field, string $value): string
    {
        if ($field === 'telefono') {
            return (string) preg_replace('/\D+/', '', $value);
        }

        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value));
    }

    private function writePrivateReport(string $filename, array $report): string
    {
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,119}\.json$/', $filename)) {
            throw new RuntimeException('El nombre del reporte debe ser un nombre JSON simple sin rutas.');
        }

        $directory = storage_path('app/private/reconciliation');
        File::ensureDirectoryExists($directory, 0700, true);
        $path = $directory.DIRECTORY_SEPARATOR.$filename;
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (! is_string($json) || file_put_contents($path, $json.PHP_EOL, LOCK_EX) === false) {
            throw new RuntimeException('No fue posible escribir el reporte en almacenamiento privado.');
        }
        if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($path, 0600)) {
            File::delete($path);
            throw new RuntimeException('No fue posible restringir los permisos del reporte sensible.');
        }

        return $path;
    }
}
