<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use App\Support\People\PersonContactValue;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROFILE_COLUMNS = [
        'pacientes' => [
            'nombre' => 'nombres',
            'apellidoPaterno' => 'apellido_paterno',
            'apellidoMaterno' => 'apellido_materno',
            'fecha_nacimiento' => 'fecha_nacimiento',
            'telefono' => 'telefono',
        ],
        'personal_salud' => [
            'nombre' => 'nombres',
            'apellidoPaterno' => 'apellido_paterno',
            'apellidoMaterno' => 'apellido_materno',
        ],
        'usuarios' => [
            'nombre' => 'nombres',
            'apellidoPaterno' => 'apellido_paterno',
            'apellidoMaterno' => 'apellido_materno',
            'telefono' => 'telefono',
        ],
        'personas_autorizadas' => [
            'nombre' => 'nombres',
            'apellidoPaterno' => 'apellido_paterno',
            'apellidoMaterno' => 'apellido_materno',
        ],
    ];

    private const IDENTITY_COLUMNS = [
        'nombres',
        'apellido_paterno',
        'apellido_materno',
        'fecha_nacimiento',
        'telefono',
    ];

    public function up(): void
    {
        $this->assertSchemaReady();
        $identities = $this->reconciledIdentities();

        DB::transaction(function () use ($identities): void {
            foreach ($identities as $personaId => $values) {
                if ($values === []) {
                    continue;
                }

                DB::table('personas')->where('persona_id', $personaId)->update($values);
            }
        });

        foreach (self::PROFILE_COLUMNS as $table => $columns) {
            $columnsToDrop = array_values(array_filter(
                array_keys($columns),
                static fn (string $column): bool => Schema::hasColumn($table, $column),
            ));

            if ($columnsToDrop !== []) {
                $this->dropColumns($table, $columnsToDrop);
            }
        }
    }

    public function down(): void
    {
        $this->assertSchemaReady();

        foreach (self::PROFILE_COLUMNS as $table => $columns) {
            $columnsToRestore = array_filter(
                $columns,
                static fn (string $column): bool => ! Schema::hasColumn($table, $column),
            );
            if ($columnsToRestore === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columnsToRestore): void {
                foreach ($columnsToRestore as $column => $canonicalColumn) {
                    if ($canonicalColumn === 'fecha_nacimiento') {
                        $blueprint->date($column)->nullable();
                    } else {
                        $blueprint->string($column, $column === 'telefono' ? 30 : 50)->nullable();
                    }
                }
            });

            DB::table($table)
                ->join('personas', 'personas.persona_id', '=', $table.'.persona_id')
                ->select($table.'.persona_id', ...array_map(
                    static fn (string $column): string => 'personas.'.$column,
                    array_values($columnsToRestore),
                ))
                ->orderBy($table.'.persona_id')
                ->chunk(500, function ($profiles) use ($table, $columnsToRestore): void {
                    foreach ($profiles as $profile) {
                        $values = [];
                        foreach ($columnsToRestore as $column => $canonicalColumn) {
                            $values[$column] = $profile->{$canonicalColumn};
                        }
                        DB::table($table)->where('persona_id', $profile->persona_id)->update($values);
                    }
                });
        }
    }

    private function assertSchemaReady(): void
    {
        foreach (['personas' => ['persona_id', 'rut', ...self::IDENTITY_COLUMNS]] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede normalizar identidad de perfiles: falta {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede normalizar identidad de perfiles: falta {$table}.{$column}.");
                }
            }
        }

        foreach (array_keys(self::PROFILE_COLUMNS) as $table) {
            if (! Schema::hasTable($table)
                || ! Schema::hasColumn($table, 'persona_id')
                || ! Schema::hasColumn($table, 'rut')) {
                throw new RuntimeException("No se puede normalizar identidad de perfiles: {$table} no tiene identidad completa.");
            }
        }
    }

    private function reconciledIdentities(): array
    {
        $canonical = DB::table('personas')->get(['persona_id', 'rut', ...self::IDENTITY_COLUMNS])->keyBy('persona_id');
        $reconciled = [];
        $updates = [];

        foreach ($canonical as $personaId => $person) {
            $reconciled[$personaId] = [];
            foreach (self::IDENTITY_COLUMNS as $column) {
                $reconciled[$personaId][$column] = $person->{$column};
            }
        }

        foreach (self::PROFILE_COLUMNS as $table => $mapping) {
            $availableColumns = array_filter(
                $mapping,
                static fn (string $canonicalColumn, string $profileColumn): bool => Schema::hasColumn($table, $profileColumn),
                ARRAY_FILTER_USE_BOTH,
            );
            if ($availableColumns === []) {
                continue;
            }

            foreach (DB::table($table)->get(['persona_id', 'rut', ...array_keys($availableColumns)]) as $profile) {
                $personaId = (int) $profile->persona_id;
                $person = $canonical->get($personaId);
                if ($person === null || (string) $person->rut !== (string) $profile->rut) {
                    throw new RuntimeException(
                        "No se puede normalizar identidad de perfiles: hay una relación RUT/persona_id inválida en {$table}."
                    );
                }

                foreach ($availableColumns as $profileColumn => $canonicalColumn) {
                    $candidate = $profile->{$profileColumn};
                    $current = $reconciled[$personaId][$canonicalColumn];

                    if ($this->isEmpty($candidate)) {
                        continue;
                    }

                    if ($this->isEmpty($current)) {
                        $reconciled[$personaId][$canonicalColumn] = $candidate;
                        $updates[$personaId][$canonicalColumn] = $candidate;

                        continue;
                    }

                    if (! $this->valuesAreEquivalent($canonicalColumn, $current, $candidate)) {
                        throw new RuntimeException(
                            "No se puede normalizar identidad de perfiles: conflicto no resoluble en persona_id {$personaId}, campo {$canonicalColumn}."
                        );
                    }
                }
            }
        }

        return $updates;
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    private function valuesAreEquivalent(string $column, mixed $left, mixed $right): bool
    {
        if ($column === 'telefono') {
            return PersonContactValue::normalize('telefono', $left)
                === PersonContactValue::normalize('telefono', $right);
        }

        return trim((string) $left) === trim((string) $right);
    }

    private function dropColumns(string $table, array $columns): void
    {
        if (DB::getDriverName() === 'sqlite') {
            foreach ($columns as $column) {
                DB::statement('ALTER TABLE "'.$table.'" DROP COLUMN "'.$column.'"');
            }

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
    }
};
