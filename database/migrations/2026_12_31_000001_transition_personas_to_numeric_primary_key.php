<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROFILES = [
        'usuarios' => ['unique' => true, 'foreign' => 'usuarios_persona_id_fk'],
        'pacientes' => ['unique' => true, 'foreign' => 'pacientes_persona_id_fk'],
        'personal_salud' => ['unique' => true, 'foreign' => 'personal_salud_persona_id_fk'],
        'personas_autorizadas' => ['unique' => false, 'foreign' => 'personas_autorizadas_persona_id_fk'],
    ];

    private const LEGACY_RUT_FOREIGN_KEYS = [
        ['usuarios', 'rut'],
        ['pacientes', 'rut'],
        ['personal_salud', 'rut'],
        ['personas_autorizadas', 'rut'],
        ['person_contact_claims', 'rut'],
    ];

    private const CONTACTS_TABLE = 'person_contact_claims';

    private const CONTACTS_TEMPORARY_TABLE = 'person_contact_claims_person_id_tmp';

    private const PERSONAS_TEMPORARY_TABLE = 'personas_numeric_key_tmp';

    public function up(): void
    {
        $this->assertRequiredTablesExist();
        // El RUT permanece en los perfiles y en sus consumidores heredados; solo deja de ser la FK hacia la identidad central.
        $this->dropLegacyRutForeignKeys();
        $this->ensurePersonasNumericPrimaryKey();
        $this->addProfilePersonaReferences();
        $this->rebuildContactClaims(usePersonaId: true);
    }

    public function down(): void
    {
        $this->assertCanRestoreLegacyContactKey();
        $this->dropPersonaIdForeignKeys();
        $this->dropLegacyRutForeignKeys();
        $this->rebuildContactClaims(usePersonaId: false);
        $this->dropProfilePersonaIds();
        $this->restoreRutPrimaryKey();
        $this->restoreLegacyRutForeignKeys();
    }

    private function assertRequiredTablesExist(): void
    {
        foreach (['personas', self::CONTACTS_TABLE, ...array_keys(self::PROFILES)] as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede migrar la identidad: falta la tabla {$table}.");
            }
        }
    }

    private function dropLegacyRutForeignKeys(): void
    {
        foreach (self::LEGACY_RUT_FOREIGN_KEYS as [$table, $column]) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            if (DB::getDriverName() === 'sqlite') {
                foreach ($this->foreignKeysReferencing($table, 'personas') as $foreignKey) {
                    $columns = $foreignKey['columns'] ?? [];
                    if (in_array($column, $columns, true)) {
                        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                            ->dropForeign($columns));
                    }
                }
                continue;
            }

            foreach ($this->foreignKeysReferencing($table, 'personas') as $foreignKey) {
                if (! in_array($column, $foreignKey['columns'] ?? [], true)) {
                    continue;
                }
                $foreignKeyName = $foreignKey['name'] ?? null;
                if ($foreignKeyName === null) {
                    continue;
                }
                DB::statement(
                    'ALTER TABLE `'.$table.'` DROP FOREIGN KEY `'.$foreignKeyName.'`'
                );
            }
        }
    }

    private function ensurePersonasNumericPrimaryKey(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildPersonasTable(usePersonaId: true);

            return;
        }

        if (! Schema::hasIndex('personas', 'personas_rut_unique')) {
            Schema::table('personas', fn (Blueprint $blueprint) => $blueprint
                ->unique('rut', 'personas_rut_unique'));
        }

        if (! Schema::hasColumn('personas', 'persona_id')) {
            Schema::table('personas', fn (Blueprint $blueprint) => $blueprint
                ->unsignedBigInteger('persona_id')->nullable());
        }

        $this->fillMissingPersonaIds();

        // MySQL aplica DDL no transaccional; se conserva UNIQUE(rut) antes de cambiar la PK para mantener el dato de negocio.
        if ($this->primaryKeyColumns('personas') !== ['persona_id']) {
            DB::statement(
                'ALTER TABLE `personas` '
                .'DROP PRIMARY KEY, '
                .'MODIFY `persona_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, '
                .'ADD PRIMARY KEY (`persona_id`)'
            );
        } else {
            DB::statement(
                'ALTER TABLE `personas` '
                .'MODIFY `persona_id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT'
            );
        }
    }

    private function fillMissingPersonaIds(): void
    {
        $nextId = (int) DB::table('personas')->max('persona_id') + 1;
        DB::table('personas')
            ->whereNull('persona_id')
            ->orderBy('rut')
            ->chunkById(250, function ($people) use (&$nextId): void {
                foreach ($people as $person) {
                    DB::table('personas')
                        ->where('rut', $person->rut)
                        ->whereNull('persona_id')
                        ->update(['persona_id' => $nextId++]);
                }
            }, 'rut', 'rut');
    }

    private function addProfilePersonaReferences(): void
    {
        foreach (self::PROFILES as $table => $configuration) {
            if (! Schema::hasColumn($table, 'persona_id')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->unsignedBigInteger('persona_id')->nullable());
            }

            $this->backfillProfilePersonaIds($table);

            if ($configuration['unique'] && ! Schema::hasIndex($table, $table.'_persona_id_unique')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->unique('persona_id', $table.'_persona_id_unique'));
            } elseif (! $configuration['unique'] && ! Schema::hasIndex($table, $table.'_persona_id_index')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->index('persona_id', $table.'_persona_id_index'));
            }

            if (! Schema::hasForeignKey($table, $configuration['foreign'])) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->foreign('persona_id', $configuration['foreign'])
                    ->references('persona_id')->on('personas'));
            }
        }
    }

    private function backfillProfilePersonaIds(string $table): void
    {
        $primaryKeyColumns = $this->primaryKeyColumns($table);
        if (count($primaryKeyColumns) !== 1) {
            throw new RuntimeException("No se puede completar {$table}.persona_id: se requiere una clave primaria simple.");
        }
        $primaryKey = $primaryKeyColumns[0];

        DB::table($table)
            ->whereNull('persona_id')
            ->chunkById(250, function ($profiles) use ($table, $primaryKey): void {
                foreach ($profiles as $profile) {
                    $personaId = DB::table('personas')
                        ->where('rut', $profile->rut)
                        ->value('persona_id');
                    if ($personaId === null) {
                        throw new RuntimeException("No se puede completar {$table}.persona_id: hay referencias de identidad huérfanas.");
                    }

                    DB::table($table)
                        ->where($primaryKey, $profile->{$primaryKey})
                        ->whereNull('persona_id')
                        ->update(['persona_id' => $personaId]);
                }
            }, $primaryKey, $primaryKey);
    }

    private function rebuildContactClaims(bool $usePersonaId): void
    {
        $this->recoverContactRebuild();
        if (! Schema::hasTable(self::CONTACTS_TABLE)) {
            throw new RuntimeException('No se puede migrar la identidad: falta la tabla de contactos.');
        }

        $hasPersonaId = Schema::hasColumn(self::CONTACTS_TABLE, 'persona_id');
        $hasRut = Schema::hasColumn(self::CONTACTS_TABLE, 'rut');
        if ($usePersonaId && $hasPersonaId && ! $hasRut) {
            return;
        }
        if (! $usePersonaId && $hasRut && ! $hasPersonaId) {
            return;
        }
        if (! $hasRut && ! $hasPersonaId) {
            throw new RuntimeException('No se puede migrar la identidad: la tabla de contactos carece de una referencia recuperable.');
        }

        Schema::dropIfExists(self::CONTACTS_TEMPORARY_TABLE);
        Schema::create(self::CONTACTS_TEMPORARY_TABLE, function (Blueprint $blueprint) use ($usePersonaId): void {
            $blueprint->string('contact_type', 16);
            $blueprint->string('normalized_value', 254);
            if ($usePersonaId) {
                $blueprint->unsignedBigInteger('persona_id');
                $blueprint->primary(
                    ['contact_type', 'normalized_value', 'persona_id'],
                    'person_contact_claims_person_id_primary'
                );
                $blueprint->index('persona_id', 'person_contact_claims_persona_id_index');
                $blueprint->foreign('persona_id', 'person_contact_claims_persona_id_fk')
                    ->references('persona_id')->on('personas');
            } else {
                $blueprint->string('rut', 12);
                $blueprint->primary(
                    ['contact_type', 'normalized_value'],
                    'person_contact_claims_legacy_primary'
                );
                $blueprint->index('rut', 'person_contact_claims_legacy_rut_index');
            }
        });

        DB::table(self::CONTACTS_TABLE)
            ->orderBy('contact_type')
            ->orderBy('normalized_value')
            ->chunk(250, function ($claims) use ($usePersonaId): void {
                foreach ($claims as $claim) {
                    if ($usePersonaId) {
                        $rut = $claim->rut ?? DB::table('personas')
                            ->where('persona_id', $claim->persona_id)
                            ->value('rut');
                        $personaId = DB::table('personas')
                            ->where('rut', $rut)
                            ->value('persona_id');
                        if ($personaId === null) {
                            throw new RuntimeException('No se puede migrar un contacto: su identidad no tiene correspondencia.');
                        }
                        DB::table(self::CONTACTS_TEMPORARY_TABLE)->insertOrIgnore([
                            'contact_type' => $claim->contact_type,
                            'normalized_value' => $claim->normalized_value,
                            'persona_id' => $personaId,
                        ]);

                        continue;
                    }

                    $rut = $claim->rut ?? DB::table('personas')
                        ->where('persona_id', $claim->persona_id)
                        ->value('rut');
                    if ($rut === null) {
                        throw new RuntimeException('No se puede revertir un contacto: su identidad no tiene RUT disponible.');
                    }
                    DB::table(self::CONTACTS_TEMPORARY_TABLE)->insertOrIgnore([
                        'contact_type' => $claim->contact_type,
                        'normalized_value' => $claim->normalized_value,
                        'rut' => $rut,
                    ]);
                }
            });

        Schema::drop(self::CONTACTS_TABLE);
        Schema::rename(self::CONTACTS_TEMPORARY_TABLE, self::CONTACTS_TABLE);
    }

    private function recoverContactRebuild(): void
    {
        if (! Schema::hasTable(self::CONTACTS_TABLE) && Schema::hasTable(self::CONTACTS_TEMPORARY_TABLE)) {
            Schema::rename(self::CONTACTS_TEMPORARY_TABLE, self::CONTACTS_TABLE);
        }
    }

    private function rebuildPersonasTable(bool $usePersonaId): void
    {
        if (Schema::hasTable(self::PERSONAS_TEMPORARY_TABLE)) {
            if (! Schema::hasTable('personas')) {
                Schema::rename(self::PERSONAS_TEMPORARY_TABLE, 'personas');
            } else {
                Schema::drop(self::PERSONAS_TEMPORARY_TABLE);
            }
        }

        $hasPersonaId = Schema::hasColumn('personas', 'persona_id');
        if ($usePersonaId && $hasPersonaId && $this->primaryKeyColumns('personas') === ['persona_id']) {
            return;
        }
        if (! $usePersonaId && ! $hasPersonaId && $this->primaryKeyColumns('personas') === ['rut']) {
            return;
        }

        $this->assertSqlitePersonasCanBeRebuilt($usePersonaId);

        Schema::create(self::PERSONAS_TEMPORARY_TABLE, function (Blueprint $blueprint) use ($usePersonaId): void {
            if ($usePersonaId) {
                $blueprint->bigIncrements('persona_id');
                $blueprint->string('rut', 12)->unique('personas_rut_unique');
            } else {
                $blueprint->string('rut', 12)->primary();
            }
            $blueprint->string('nombres', 100);
            $blueprint->string('apellido_paterno', 100);
            $blueprint->string('apellido_materno', 100);
            $blueprint->date('fecha_nacimiento')->nullable();
            $blueprint->string('telefono', 30)->nullable();
        });

        $nextId = $usePersonaId && $hasPersonaId
            ? (int) DB::table('personas')->max('persona_id') + 1
            : 1;
        DB::table('personas')->orderBy('rut')->chunk(250, function ($people) use ($usePersonaId, &$nextId): void {
            foreach ($people as $person) {
                $row = [
                    'rut' => $person->rut,
                    'nombres' => $person->nombres,
                    'apellido_paterno' => $person->apellido_paterno,
                    'apellido_materno' => $person->apellido_materno,
                    'fecha_nacimiento' => $person->fecha_nacimiento,
                    'telefono' => $person->telefono,
                ];
                if ($usePersonaId) {
                    $row['persona_id'] = isset($person->persona_id) && $person->persona_id !== null
                        ? (int) $person->persona_id
                        : $nextId++;
                }
                DB::table(self::PERSONAS_TEMPORARY_TABLE)->insert($row);
            }
        });

        Schema::drop('personas');
        Schema::rename(self::PERSONAS_TEMPORARY_TABLE, 'personas');
    }

    private function assertSqlitePersonasCanBeRebuilt(bool $usePersonaId): void
    {
        $expectedColumns = [
            'rut',
            'nombres',
            'apellido_paterno',
            'apellido_materno',
            'fecha_nacimiento',
            'telefono',
        ];
        if (Schema::hasColumn('personas', 'persona_id')) {
            $expectedColumns[] = 'persona_id';
        }
        $actualColumns = array_column(Schema::getColumns('personas'), 'name');
        if (array_diff($actualColumns, $expectedColumns) !== []) {
            throw new RuntimeException(
                'No se puede reconstruir personas en SQLite: hay columnas adicionales que requieren preservación explícita.'
            );
        }

        foreach (Schema::getIndexes('personas') as $index) {
            if (($index['primary'] ?? false) || (($index['columns'] ?? []) === ['rut'] && ($index['unique'] ?? false))) {
                continue;
            }
            throw new RuntimeException(
                'No se puede reconstruir personas en SQLite: hay índices adicionales que requieren preservación explícita.'
            );
        }

        if (DB::table('sqlite_master')
            ->where('type', 'trigger')
            ->where('tbl_name', 'personas')
            ->exists()) {
            throw new RuntimeException(
                'No se puede reconstruir personas en SQLite mientras existan triggers personalizados.'
            );
        }
    }

    private function primaryKeyColumns(string $table): array
    {
        $primary = collect(Schema::getIndexes($table))->first(
            static fn (array $index): bool => ($index['primary'] ?? false)
        );

        return $primary['columns'] ?? [];
    }

    private function assertCanRestoreLegacyContactKey(): void
    {
        if (! Schema::hasTable(self::CONTACTS_TABLE)
            || ! Schema::hasColumn(self::CONTACTS_TABLE, 'persona_id')) {
            return;
        }

        $sharedContactExists = DB::table(self::CONTACTS_TABLE)
            ->select(['contact_type', 'normalized_value'])
            ->groupBy('contact_type', 'normalized_value')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($sharedContactExists) {
            throw new RuntimeException(
                'No se puede revertir la clave de contactos: hay valores compartidos por varias identidades.'
            );
        }
    }

    private function dropPersonaIdForeignKeys(): void
    {
        foreach (self::PROFILES as $table => $configuration) {
            if (! Schema::hasTable($table)) {
                continue;
            }
            if (DB::getDriverName() === 'sqlite') {
                foreach ($this->foreignKeysReferencing($table, 'personas') as $foreignKey) {
                    $columns = $foreignKey['columns'] ?? [];
                    if (in_array('persona_id', $columns, true)) {
                        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                            ->dropForeign($columns));
                    }
                }
                continue;
            }
            foreach ($this->foreignKeysReferencing($table, 'personas') as $foreignKey) {
                if (! in_array('persona_id', $foreignKey['columns'] ?? [], true)
                    || ($foreignKey['name'] ?? null) === null) {
                    continue;
                }
                DB::statement(
                    'ALTER TABLE `'.$table.'` DROP FOREIGN KEY `'.$foreignKey['name'].'`'
                );
            }
        }
        if (Schema::hasTable(self::CONTACTS_TABLE)
            && Schema::hasForeignKey(self::CONTACTS_TABLE, ['persona_id'])) {
            Schema::table(self::CONTACTS_TABLE, fn (Blueprint $blueprint) => $blueprint
                ->dropForeign(['persona_id']));
        }
    }

    private function dropProfilePersonaIds(): void
    {
        foreach (self::PROFILES as $table => $configuration) {
            if (! Schema::hasColumn($table, 'persona_id')) {
                continue;
            }

            $index = $configuration['unique'] ? $table.'_persona_id_unique' : $table.'_persona_id_index';
            if (Schema::hasIndex($table, $index)) {
                Schema::table($table, function (Blueprint $blueprint) use ($configuration, $index): void {
                    if ($configuration['unique']) {
                        $blueprint->dropUnique($index);
                    } else {
                        $blueprint->dropIndex($index);
                    }
                });
            }
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn('persona_id'));
        }
    }

    private function restoreRutPrimaryKey(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->rebuildPersonasTable(usePersonaId: false);

            return;
        }

        if ($this->primaryKeyColumns('personas') === ['persona_id']) {
            DB::statement(
                'ALTER TABLE `personas` '
                .'DROP PRIMARY KEY, '
                .'MODIFY `rut` VARCHAR(12) NOT NULL, '
                .'ADD PRIMARY KEY (`rut`), '
                .'DROP INDEX `personas_rut_unique`, '
                .'DROP COLUMN `persona_id`'
            );
        }
    }

    private function restoreLegacyRutForeignKeys(): void
    {
        foreach (self::LEGACY_RUT_FOREIGN_KEYS as [$table, $column]) {
            if (! Schema::hasTable($table)
                || $this->foreignKeyNamesForColumns($table, [$column]) !== []) {
                continue;
            }

            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->foreign($column)
                ->references('rut')
                ->on('personas'));
        }
    }

    private function foreignKeyNamesForColumns(string $table, array $columns): array
    {
        return collect(Schema::getForeignKeys($table))
            ->filter(static fn (array $foreignKey): bool =>
                ($foreignKey['columns'] ?? []) === $columns
            )
            ->pluck('name')
            ->filter()
            ->values()
            ->all();
    }

    private function foreignKeysReferencing(string $table, string $foreignTable): array
    {
        return collect(Schema::getForeignKeys($table))
            ->filter(static fn (array $foreignKey): bool =>
                ($foreignKey['foreign_table'] ?? null) === $foreignTable
            )
            ->values()
            ->all();
    }
};
