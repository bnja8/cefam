<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ROLE_TABLES = ['usuarios', 'pacientes', 'personal_salud', 'personas_autorizadas'];

    public function up(): void
    {
        $identities = $this->collectIdentities();
        $this->dropContactTriggers();

        if (! Schema::hasTable('personas')) {
            Schema::create('personas', function (Blueprint $table): void {
                $table->string('rut', 12)->primary();
                $table->string('nombres', 100);
                $table->string('apellido_paterno', 100);
                $table->string('apellido_materno', 100);
                $table->date('fecha_nacimiento')->nullable();
                $table->string('telefono', 30)->nullable();
            });
        }
        foreach ($identities as $identity) {
            DB::table('personas')->insertOrIgnore($identity);
        }

        foreach (self::ROLE_TABLES as $table) {
            $this->makeLegacyIdentityColumnsNullable($table);
        }

        if (Schema::hasTable('person_contact_claims')) {
            if (! Schema::hasForeignKey('person_contact_claims', 'person_contact_claims_personas_rut_foreign')) {
                Schema::table('person_contact_claims', function (Blueprint $table): void {
                    $table->foreign('rut', 'person_contact_claims_personas_rut_foreign')
                        ->references('rut')->on('personas');
                });
            }
        }

        Schema::table('usuarios', function (Blueprint $table): void {
            if (! Schema::hasForeignKey('usuarios', 'usuarios_personas_rut_foreign')) {
                $table->foreign('rut', 'usuarios_personas_rut_foreign')->references('rut')->on('personas');
            }
        });

        Schema::table('pacientes', function (Blueprint $table): void {
            if (! Schema::hasForeignKey('pacientes', 'pacientes_personas_rut_foreign')) {
                $table->foreign('rut', 'pacientes_personas_rut_foreign')->references('rut')->on('personas');
            }
        });

        Schema::table('personal_salud', function (Blueprint $table): void {
            if (! Schema::hasForeignKey('personal_salud', 'personal_salud_personas_rut_foreign')) {
                $table->foreign('rut', 'personal_salud_personas_rut_foreign')->references('rut')->on('personas');
            }
        });

        Schema::table('personas_autorizadas', function (Blueprint $table): void {
            if (! Schema::hasForeignKey('personas_autorizadas', 'personas_autorizadas_personas_rut_foreign')) {
                $table->foreign('rut', 'personas_autorizadas_personas_rut_foreign')->references('rut')->on('personas');
            }
        });
    }

    public function down(): void
    {
        $this->dropContactTriggers();
        if (Schema::hasTable('person_contact_claims')
            && Schema::hasForeignKey('person_contact_claims', ['rut'])) {
            Schema::table('person_contact_claims', fn (Blueprint $table) => $table->dropForeign(['rut']));
        }

        $identities = DB::table('personas')->get()->keyBy('rut');

        Schema::table('personas_autorizadas', function (Blueprint $table): void {
            if (Schema::hasForeignKey('personas_autorizadas', 'personas_autorizadas_personas_rut_foreign')) {
                $table->dropForeign('personas_autorizadas_personas_rut_foreign');
            }
        });

        Schema::table('personal_salud', function (Blueprint $table): void {
            if (Schema::hasForeignKey('personal_salud', 'personal_salud_personas_rut_foreign')) {
                $table->dropForeign('personal_salud_personas_rut_foreign');
            }
        });

        Schema::table('pacientes', function (Blueprint $table): void {
            if (Schema::hasForeignKey('pacientes', 'pacientes_personas_rut_foreign')) {
                $table->dropForeign('pacientes_personas_rut_foreign');
            }
        });

        Schema::table('usuarios', function (Blueprint $table): void {
            if (Schema::hasForeignKey('usuarios', 'usuarios_personas_rut_foreign')) {
                $table->dropForeign('usuarios_personas_rut_foreign');
            }
        });

        foreach ([
            'personas_autorizadas' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
            'personal_salud' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
            'pacientes' => ['nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono'],
            'usuarios' => ['nombre', 'apellidoPaterno', 'apellidoMaterno', 'telefono'],
        ] as $table => $columns) {
            $this->ensureLegacyIdentityColumns($table, $columns);
        }

        foreach (self::ROLE_TABLES as $table) {
            foreach ($identities as $identity) {
                if (! DB::table($table)->where('rut', $identity->rut)->exists()) {
                    continue;
                }
                $values = [
                    'nombre' => $identity->nombres,
                    'apellidoPaterno' => $identity->apellido_paterno,
                    'apellidoMaterno' => $identity->apellido_materno,
                ];
                if ($table === 'usuarios' || $table === 'pacientes') {
                    $values['telefono'] = $identity->telefono;
                }
                if ($table === 'pacientes') {
                    $values['fecha_nacimiento'] = $identity->fecha_nacimiento;
                }
                DB::table($table)->where('rut', $identity->rut)->update($values);
            }
        }

        foreach ([
            'usuarios' => ['apellidoPaterno', 'apellidoMaterno'],
            'pacientes' => ['apellidoPaterno', 'apellidoMaterno'],
            'personal_salud' => ['apellidoPaterno', 'apellidoMaterno'],
            'personas_autorizadas' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
        ] as $table => $columns) {
            $this->makeLegacyIdentityColumnsRequired($table, $columns);
        }

        Schema::drop('personas');
    }

    private function collectIdentities(): array
    {
        $identities = [];
        foreach (self::ROLE_TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'rut')) {
                continue;
            }

            $columns = ['rut'];
            foreach (['nombre', 'nombres', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono'] as $column) {
                if (Schema::hasColumn($table, $column)) {
                    $columns[] = $column;
                }
            }

            foreach (DB::table($table)->get($columns) as $row) {
                $rut = (string) $row->rut;
                $candidate = [
                    'rut' => $rut,
                    'nombres' => trim((string) ($row->nombres ?? $row->nombre ?? '')),
                    'apellido_paterno' => trim((string) ($row->apellidoPaterno ?? '')),
                    'apellido_materno' => trim((string) ($row->apellidoMaterno ?? '')),
                    'fecha_nacimiento' => $row->fecha_nacimiento ?? null,
                    'telefono' => $row->telefono ?? null,
                ];

                if (! isset($identities[$rut])) {
                    $identities[$rut] = $candidate;

                    continue;
                }

                foreach (['nombres', 'apellido_paterno', 'apellido_materno', 'fecha_nacimiento', 'telefono'] as $field) {
                    $existing = $identities[$rut][$field];
                    $incoming = $candidate[$field];
                    if ($existing === null || $existing === '') {
                        $identities[$rut][$field] = $incoming;
                    } elseif ($incoming !== null && $incoming !== ''
                        && mb_strtolower(trim((string) $existing)) !== mb_strtolower(trim((string) $incoming))) {
                        throw new RuntimeException("Identidad contradictoria para RUT {$rut} en columna {$field}. Resuelve los datos antes de migrar.");
                    }
                }
            }
        }

        $invalidRuts = [];
        foreach ($identities as $rut => $identity) {
            if ($identity['nombres'] === ''
                || $identity['apellido_paterno'] === ''
                || $identity['apellido_materno'] === '') {
                $invalidRuts[] = $rut;
            }
        }
        if ($invalidRuts !== []) {
            throw new RuntimeException(
                'No se puede normalizar personas: faltan nombres o apellidos para los RUT: '
                .implode(', ', array_slice($invalidRuts, 0, 20))
                .(count($invalidRuts) > 20 ? ' (lista truncada)' : '')
                .'. Completa esos datos y vuelve a ejecutar las migraciones.'
            );
        }

        return array_values($identities);
    }

    private function ensureLegacyIdentityColumns(string $table, array $columns): void
    {
        Schema::table($table, function (Blueprint $blueprint) use ($table, $columns): void {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    continue;
                }

                if ($column === 'fecha_nacimiento') {
                    $blueprint->date($column)->nullable();

                    continue;
                }

                $blueprint->string($column, $column === 'telefono' ? 30 : 50)->nullable();
            }
        });
    }

    private function makeLegacyIdentityColumnsNullable(string $table): void
    {
        $columns = array_values(array_filter(
            ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
            static function (string $column) use ($table): bool {
                return Schema::hasColumn($table, $column);
            },
        ));
        if ($columns === []) {
            return;
        }

        $metadata = collect(Schema::getColumns($table))->keyBy('name');
        Schema::table($table, function (Blueprint $blueprint) use ($columns, $metadata): void {
            foreach ($columns as $column) {
                $length = $metadata->get($column)['length'] ?? 50;
                $blueprint->string($column, $length)->nullable()->change();
            }
        });
    }

    private function makeLegacyIdentityColumnsRequired(string $table, array $columns): void
    {
        $metadata = collect(Schema::getColumns($table))->keyBy('name');
        Schema::table($table, function (Blueprint $blueprint) use ($columns, $metadata): void {
            foreach ($columns as $column) {
                $length = $metadata->get($column)['length'] ?? 50;
                $blueprint->string($column, $length)->nullable(false)->change();
            }
        });
    }

    private function dropContactTriggers(): void
    {
        foreach (['usuarios', 'pacientes'] as $table) {
            foreach (['insert', 'update', 'delete'] as $event) {
                DB::unprepared("DROP TRIGGER IF EXISTS {$table}_contacts_after_{$event}");
            }
        }
    }
};
