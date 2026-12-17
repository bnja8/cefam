<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROFILES = [
        'usuarios' => 'usuarios_persona_id_fk',
        'pacientes' => 'pacientes_persona_id_fk',
        'personal_salud' => 'personal_salud_persona_id_fk',
        'personas_autorizadas' => 'personas_autorizadas_persona_id_fk',
    ];

    private const PROFILE_IDENTITY_FOREIGN_KEYS = [
        ['usuarios', 'usuarios_rut_persona_fk'],
        ['pacientes', 'pacientes_rut_persona_fk'],
        ['personal_salud', 'personal_salud_rut_persona_fk'],
        ['personas_autorizadas', 'personas_autorizadas_rut_persona_fk'],
    ];

    private const STAFF_ACCOUNT_FOREIGN_KEY = 'personal_salud_account_persona_fk';

    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertProfileIdentitiesMatch();
        $this->assertStaffAccountsMatchTheirIdentity();

        $this->ensureUniqueIndex('personas', ['rut', 'persona_id'], 'personas_rut_persona_unique');
        $this->ensureUniqueIndex('usuarios', ['rut', 'persona_id'], 'usuarios_rut_persona_unique');

        foreach (self::PROFILES as $table => $foreignKey) {
            $this->dropForeignKeyIfPresent($table, ['persona_id']);
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->unsignedBigInteger('persona_id')->nullable(false)->change());
            $this->addForeignKeyIfMissing(
                $table,
                ['persona_id'],
                'personas',
                ['persona_id'],
                $foreignKey
            );
        }

        foreach (self::PROFILE_IDENTITY_FOREIGN_KEYS as [$table, $name]) {
            $this->addForeignKeyIfMissing(
                $table,
                ['rut', 'persona_id'],
                'personas',
                ['rut', 'persona_id'],
                $name
            );
        }

        $this->addForeignKeyIfMissing(
            'personal_salud',
            ['usuario_rut', 'persona_id'],
            'usuarios',
            ['rut', 'persona_id'],
            self::STAFF_ACCOUNT_FOREIGN_KEY
        );
    }

    public function down(): void
    {
        $this->dropForeignKeyIfPresent('personal_salud', ['usuario_rut', 'persona_id']);
        foreach (array_reverse(self::PROFILE_IDENTITY_FOREIGN_KEYS) as [$table]) {
            $this->dropForeignKeyIfPresent($table, ['rut', 'persona_id']);
        }

        foreach (self::PROFILES as $table => $foreignKey) {
            $this->dropForeignKeyIfPresent($table, ['persona_id']);
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                ->unsignedBigInteger('persona_id')->nullable()->change());
            $this->addForeignKeyIfMissing(
                $table,
                ['persona_id'],
                'personas',
                ['persona_id'],
                $foreignKey
            );
        }

        foreach ([
            ['usuarios', 'usuarios_rut_persona_unique'],
            ['personas', 'personas_rut_persona_unique'],
        ] as [$table, $name]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropUnique($name));
            }
        }
    }

    private function assertSchemaReady(): void
    {
        $required = [
            'personas' => ['rut', 'persona_id'],
            'usuarios' => ['rut', 'persona_id'],
            'pacientes' => ['rut', 'persona_id'],
            'personal_salud' => ['rut', 'persona_id', 'usuario_rut'],
            'personas_autorizadas' => ['rut', 'persona_id'],
        ];

        foreach ($required as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede exigir identidad de perfil: falta {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede exigir identidad de perfil: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertProfileIdentitiesMatch(): void
    {
        foreach (self::PROFILES as $table => $_foreignKey) {
            $mismatch = DB::table($table.' as profile')
                ->leftJoin('personas as person', 'person.persona_id', '=', 'profile.persona_id')
                ->where(function ($query): void {
                    $query->whereNull('profile.persona_id')
                        ->orWhereNull('person.persona_id')
                        ->orWhereColumn('profile.rut', '<>', 'person.rut');
                })
                ->exists();

            if ($mismatch) {
                throw new RuntimeException(
                    "No se puede exigir identidad canónica: {$table} contiene perfiles sin persona o con RUT y persona_id incompatibles."
                );
            }
        }
    }

    private function assertStaffAccountsMatchTheirIdentity(): void
    {
        $mismatch = DB::table('personal_salud as staff')
            ->leftJoin('usuarios as users', 'users.rut', '=', 'staff.usuario_rut')
            ->whereNotNull('staff.usuario_rut')
            ->where(function ($query): void {
                $query->whereNull('users.rut')
                    ->orWhereColumn('staff.persona_id', '<>', 'users.persona_id');
            })
            ->exists();

        if ($mismatch) {
            throw new RuntimeException(
                'No se puede exigir identidad de perfil: existen cuentas asociadas a profesionales distintos.'
            );
        }
    }

    private function ensureUniqueIndex(string $table, array $columns, string $name): void
    {
        $exists = collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === $columns
        );
        if (! $exists) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unique($columns, $name));
        }
    }

    private function addForeignKeyIfMissing(
        string $table,
        array $columns,
        string $referencedTable,
        array $referencedColumns,
        string $name
    ): void {
        $existing = collect(Schema::getForeignKeys($table))->first(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
        );
        if ($existing !== null) {
            if (($existing['foreign_table'] ?? null) !== $referencedTable
                || ($existing['foreign_columns'] ?? []) !== $referencedColumns) {
                throw new RuntimeException("La FK {$table}(".implode(', ', $columns).') ya apunta a otra identidad.');
            }

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
            ->foreign($columns, $name)
            ->references($referencedColumns)
            ->on($referencedTable));
    }

    private function dropForeignKeyIfPresent(string $table, array $columns): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) !== $columns) {
                continue;
            }

            if (DB::getDriverName() === 'sqlite') {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint
                    ->dropForeign($columns));
            } elseif ($foreignKey['name'] ?? null) {
                DB::statement(
                    'ALTER TABLE `'.$table.'` DROP FOREIGN KEY `'.$foreignKey['name'].'`'
                );
            }
        }
    }
};
