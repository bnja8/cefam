<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROFILES = ['pacientes', 'personal_salud'];

    public function up(): void
    {
        $this->assertProfilesReady();

        foreach (self::PROFILES as $table) {
            $this->ensureRutUniqueIndex($table);
            $this->switchPrimaryKey($table, 'persona_id');
            $this->dropUniqueIndexIfPresent($table, $table.'_persona_id_unique');
        }
    }

    public function down(): void
    {
        $this->assertProfilesReady();

        foreach (array_reverse(self::PROFILES) as $table) {
            $this->switchPrimaryKey($table, 'rut');
            if ($this->primaryKeyColumns($table) !== ['rut']) {
                throw new RuntimeException("No se pudo restaurar la clave primaria heredada de {$table}.");
            }
            $this->ensurePersonaUniqueIndex($table);
            $this->dropUniqueIndexIfPresent($table, $table.'_rut_unique');
        }
    }

    private function assertProfilesReady(): void
    {
        if (! Schema::hasTable('personas')) {
            throw new RuntimeException('No se puede migrar la PK de perfiles: falta la tabla personas.');
        }

        foreach (self::PROFILES as $table) {
            foreach (['rut', 'persona_id'] as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede migrar la PK de {$table}: falta {$table}.{$column}.");
                }
            }

            $invalidProfile = DB::table($table.' as profile')
                ->leftJoin('personas as person', 'person.persona_id', '=', 'profile.persona_id')
                ->whereNull('profile.persona_id')
                ->orWhereNull('person.persona_id')
                ->orWhereColumn('profile.rut', '<>', 'person.rut')
                ->exists();
            if ($invalidProfile) {
                throw new RuntimeException(
                    "No se puede migrar la PK de {$table}: hay identidades incompletas o incompatibles."
                );
            }

            $duplicatePersona = DB::table($table)
                ->select('persona_id')
                ->groupBy('persona_id')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($duplicatePersona) {
                throw new RuntimeException("No se puede migrar la PK de {$table}: persona_id no es único.");
            }
        }
    }

    private function ensureRutUniqueIndex(string $table): void
    {
        $hasAlternateUniqueRut = collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ! ($index['primary'] ?? false)
                && ($index['columns'] ?? []) === ['rut']
        );
        if (! $hasAlternateUniqueRut) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->unique('rut', $table.'_rut_unique'));
        }
    }

    private function ensurePersonaUniqueIndex(string $table): void
    {
        $hasAlternateUniquePersona = collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ! ($index['primary'] ?? false)
                && ($index['columns'] ?? []) === ['persona_id']
        );
        if (! $hasAlternateUniquePersona) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->unique('persona_id', $table.'_persona_id_unique'));
        }
    }

    private function switchPrimaryKey(string $table, string $target): void
    {
        $current = $this->primaryKeyColumns($table);
        if ($current === [$target]) {
            return;
        }

        if (! in_array($current, [['rut'], ['persona_id']], true)) {
            throw new RuntimeException(
                "No se puede migrar la PK de {$table}: clave primaria inesperada (".implode(', ', $current).').'
            );
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildPrimaryKeyOnSqlite($table, $target);

            return;
        }

        DB::statement(
            'ALTER TABLE `'.$table.'` DROP PRIMARY KEY, ADD PRIMARY KEY (`'.$target.'`)'
        );
    }

    private function rebuildPrimaryKeyOnSqlite(string $table, string $target): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($table, $target): void {
            if ($target === 'rut') {
                // SQLite introspects INTEGER PRIMARY KEY as auto-increment; clear that generated-column state before rebuilding.
                $blueprint->unsignedBigInteger('persona_id')->nullable(false)->change();
            }

            $blueprint->dropPrimary();
            $blueprint->primary($target, $table.'_'.$target.'_primary');

            if ($target === 'persona_id' && Schema::hasIndex($table, $table.'_persona_id_unique')) {
                $blueprint->dropUnique($table.'_persona_id_unique');
            }
            if ($target === 'rut' && Schema::hasIndex($table, $table.'_rut_unique')) {
                $blueprint->dropUnique($table.'_rut_unique');
            }
        });
    }

    private function dropUniqueIndexIfPresent(string $table, string $index): void
    {
        $definition = collect(Schema::getIndexes($table))->first(
            static fn (array $candidate): bool => ($candidate['name'] ?? null) === $index
                && ! ($candidate['primary'] ?? false)
        );
        if ($definition !== null) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($index));
        }
    }

    private function primaryKeyColumns(string $table): array
    {
        return collect(Schema::getIndexes($table))
            ->first(static fn (array $index): bool => $index['primary'] ?? false)['columns'] ?? [];
    }
};
