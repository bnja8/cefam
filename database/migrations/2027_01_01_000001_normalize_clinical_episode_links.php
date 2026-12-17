<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INTAKE_GUARD = 'ingresos_pacientes_guard_clinical_identity';

    private const CONSULTATION_GUARD = 'consultas_medicas_guard_intake';

    private const PRESCRIPTION_GUARD = 'recetas_guard_clinical_context';

    private const PRESCRIPTION_INSERT_GUARD = 'recetas_validate_clinical_context';

    public function up(): void
    {
        $this->assertSchemaReady();
        $before = $this->clinicalRecordCounts();
        $this->assertClinicalLinksAreConsistent();
        $this->dropGuards();

        foreach ([
            ['antecedentes_pacientes', ['paciente_rut']],
            ['antecedentes_pacientes', ['sede_id']],
            ['antecedentes_pacientes', ['ingreso_id', 'paciente_rut', 'sede_id']],
            ['consultas_medicas', ['sede_id']],
            ['consultas_medicas', ['ingreso_id', 'sede_id']],
            ['recetas', ['ingreso_id']],
            ['recetas', ['consulta_id']],
            ['recetas', ['consulta_id', 'ingreso_id', 'sede_id']],
        ] as [$table, $columns]) {
            $this->dropForeignKey($table, $columns);
        }

        $this->dropIndexIfExists('antecedentes_pacientes', 'antecedentes_paciente_version_idx');
        $this->dropIndexIfExists('consultas_medicas', 'consultas_medicas_sede_state_idx');
        $this->dropIndexIfExists('consultas_medicas', 'consultas_medicas_ingreso_idx');
        $this->dropIndexIfExists('consultas_medicas', 'consultation_intake_site_unique');

        Schema::table('antecedentes_pacientes', function (Blueprint $table): void {
            $table->dropColumn(['paciente_rut', 'sede_id']);
        });
        Schema::table('consultas_medicas', function (Blueprint $table): void {
            $table->dropColumn('sede_id');
        });

        $this->ensureIndex('antecedentes_pacientes', ['ingreso_id', 'antecedente_id'], 'antecedentes_ingreso_idx');
        $this->ensureIndex(
            'consultas_medicas',
            ['ingreso_id', 'consulta_id'],
            'consultas_medicas_ingreso_unique',
            true
        );

        $this->ensureForeignKey(
            'recetas',
            ['ingreso_id', 'consulta_id'],
            'consultas_medicas',
            ['ingreso_id', 'consulta_id'],
            'recetas_consulta_ingreso_fk'
        );
        // Keep prescription patient/site fields for unlinked legacy recipes and SOS delivery keys; linked episodes enforce their match.
        $this->ensureForeignKey(
            'recetas',
            ['ingreso_id', 'paciente_rut', 'sede_id'],
            'ingresos_pacientes',
            ['ingreso_id', 'paciente_rut', 'sede_id'],
            'recetas_ingreso_patient_site_fk'
        );

        $this->ensureGuards();
        $this->assertClinicalRecordCountsPreserved($before);
    }

    public function down(): void
    {
        $this->assertSchemaReady(true);
        $this->assertNormalizedLinksAreConsistent();
        $this->dropGuards();

        $this->dropForeignKey('recetas', ['ingreso_id', 'consulta_id']);
        $this->dropForeignKey('recetas', ['ingreso_id', 'paciente_rut', 'sede_id']);
        $this->dropForeignKey('antecedentes_pacientes', ['ingreso_id']);
        $this->dropForeignKey('consultas_medicas', ['ingreso_id']);

        Schema::table('antecedentes_pacientes', function (Blueprint $table): void {
            $table->string('paciente_rut', 12)->nullable();
            $table->bigInteger('sede_id')->nullable();
        });
        DB::table('antecedentes_pacientes')->update([
            'paciente_rut' => DB::raw('(SELECT paciente_rut FROM ingresos_pacientes WHERE ingresos_pacientes.ingreso_id = antecedentes_pacientes.ingreso_id)'),
            'sede_id' => DB::raw('(SELECT sede_id FROM ingresos_pacientes WHERE ingresos_pacientes.ingreso_id = antecedentes_pacientes.ingreso_id)'),
        ]);
        if (DB::table('antecedentes_pacientes')->whereNull('paciente_rut')->orWhereNull('sede_id')->exists()) {
            throw new RuntimeException('No se puede restaurar antecedentes_pacientes: falta el ingreso de origen.');
        }
        Schema::table('antecedentes_pacientes', function (Blueprint $table): void {
            $table->string('paciente_rut', 12)->nullable(false)->change();
            $table->bigInteger('sede_id')->nullable(false)->change();
        });

        Schema::table('consultas_medicas', function (Blueprint $table): void {
            $table->bigInteger('sede_id')->nullable();
        });
        DB::table('consultas_medicas')->update([
            'sede_id' => DB::raw('(SELECT sede_id FROM ingresos_pacientes WHERE ingresos_pacientes.ingreso_id = consultas_medicas.ingreso_id)'),
        ]);
        if (DB::table('consultas_medicas')->whereNull('sede_id')->exists()) {
            throw new RuntimeException('No se puede restaurar consultas_medicas: falta el ingreso de origen.');
        }
        Schema::table('consultas_medicas', function (Blueprint $table): void {
            $table->bigInteger('sede_id')->nullable(false)->change();
        });

        $this->dropIndexIfExists('antecedentes_pacientes', 'antecedentes_ingreso_idx');
        $this->dropIndexIfExists('consultas_medicas', 'consultas_medicas_ingreso_unique');
        $this->ensureIndex(
            'antecedentes_pacientes',
            ['paciente_rut', 'antecedente_id'],
            'antecedentes_paciente_version_idx'
        );
        $this->ensureIndex(
            'consultas_medicas',
            ['sede_id', 'estado', 'fecha_hora_inicio'],
            'consultas_medicas_sede_state_idx'
        );
        $this->ensureIndex(
            'consultas_medicas',
            ['ingreso_id', 'consulta_id'],
            'consultas_medicas_ingreso_idx'
        );
        $this->ensureIndex(
            'consultas_medicas',
            ['consulta_id', 'ingreso_id', 'sede_id'],
            'consultation_intake_site_unique',
            true
        );

        $this->ensureForeignKey(
            'antecedentes_pacientes',
            ['paciente_rut'],
            'pacientes',
            ['rut'],
            'antecedentes_pacientes_paciente_fk'
        );
        $this->ensureForeignKey(
            'antecedentes_pacientes',
            ['sede_id'],
            'sedes',
            ['sede_id'],
            'antecedentes_pacientes_sede_fk'
        );
        $this->ensureForeignKey(
            'antecedentes_pacientes',
            ['ingreso_id', 'paciente_rut', 'sede_id'],
            'ingresos_pacientes',
            ['ingreso_id', 'paciente_rut', 'sede_id'],
            'antecedentes_ingreso_patient_site_fk'
        );
        $this->ensureForeignKey(
            'antecedentes_pacientes',
            ['ingreso_id'],
            'ingresos_pacientes',
            ['ingreso_id'],
            'antecedentes_pacientes_ingreso_fk'
        );
        $this->ensureForeignKey(
            'consultas_medicas',
            ['sede_id'],
            'sedes',
            ['sede_id'],
            'consultas_medicas_sede_fk'
        );
        $this->ensureForeignKey(
            'consultas_medicas',
            ['ingreso_id', 'sede_id'],
            'ingresos_pacientes',
            ['ingreso_id', 'sede_id'],
            'consultas_ingreso_site_fk'
        );
        $this->ensureForeignKey(
            'consultas_medicas',
            ['ingreso_id'],
            'ingresos_pacientes',
            ['ingreso_id'],
            'consultas_medicas_ingreso_fk'
        );
        $this->ensureForeignKey(
            'recetas',
            ['ingreso_id'],
            'ingresos_pacientes',
            ['ingreso_id'],
            'recetas_ingreso_fk'
        );
        $this->ensureForeignKey(
            'recetas',
            ['consulta_id'],
            'consultas_medicas',
            ['consulta_id'],
            'recetas_consulta_fk'
        );
        $this->ensureForeignKey(
            'recetas',
            ['consulta_id', 'ingreso_id', 'sede_id'],
            'consultas_medicas',
            ['consulta_id', 'ingreso_id', 'sede_id'],
            'recetas_consulta_ingreso_site_fk'
        );
    }

    private function assertSchemaReady(bool $normalized = false): void
    {
        $columns = [
            'ingresos_pacientes' => ['ingreso_id', 'paciente_rut', 'sede_id'],
            'antecedentes_pacientes' => ['antecedente_id', 'ingreso_id'],
            'consultas_medicas' => ['consulta_id', 'ingreso_id', 'estado', 'fecha_hora_inicio', 'sede_derivacion_id'],
            'recetas' => ['receta_id', 'paciente_rut', 'sede_id', 'ingreso_id', 'consulta_id'],
            'evaluaciones_iniciales' => ['ingreso_id'],
            'tratamientos' => ['ingreso_id'],
        ];
        if (! $normalized) {
            $columns['antecedentes_pacientes'] = [
                'antecedente_id', 'ingreso_id', 'paciente_rut', 'sede_id',
            ];
            $columns['consultas_medicas'][] = 'sede_id';
        }

        foreach ($columns as $table => $requiredColumns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede normalizar la historia clínica: falta la tabla {$table}.");
            }
            foreach ($requiredColumns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede normalizar la historia clínica: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertClinicalLinksAreConsistent(): void
    {
        $backgroundMismatch = DB::table('antecedentes_pacientes as a')
            ->leftJoin('ingresos_pacientes as i', 'i.ingreso_id', '=', 'a.ingreso_id')
            ->whereNull('i.ingreso_id')
            ->orWhereColumn('a.paciente_rut', '<>', 'i.paciente_rut')
            ->orWhereColumn('a.sede_id', '<>', 'i.sede_id')
            ->exists();
        $consultationMismatch = DB::table('consultas_medicas as c')
            ->leftJoin('ingresos_pacientes as i', 'i.ingreso_id', '=', 'c.ingreso_id')
            ->whereNull('i.ingreso_id')
            ->orWhereColumn('c.sede_id', '<>', 'i.sede_id')
            ->exists();
        $prescriptionMismatch = DB::table('recetas as r')
            ->leftJoin('ingresos_pacientes as i', 'i.ingreso_id', '=', 'r.ingreso_id')
            ->whereNotNull('r.ingreso_id')
            ->where(function ($query): void {
                $query->whereNull('i.ingreso_id')
                    ->orWhereColumn('r.paciente_rut', '<>', 'i.paciente_rut')
                    ->orWhereColumn('r.sede_id', '<>', 'i.sede_id');
            })
            ->exists();
        $prescriptionConsultationMismatch = DB::table('recetas as r')
            ->leftJoin('consultas_medicas as c', 'c.consulta_id', '=', 'r.consulta_id')
            ->whereNotNull('r.consulta_id')
            ->where(function ($query): void {
                $query->whereNull('c.consulta_id')
                    ->orWhereNull('r.ingreso_id')
                    ->orWhereColumn('r.ingreso_id', '<>', 'c.ingreso_id');
            })
            ->exists();
        $incompletePrescriptionContext = DB::table('recetas')
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNotNull('ingreso_id')
                        ->where(function ($query): void {
                            $query->whereNull('paciente_rut')->orWhereNull('sede_id');
                        });
                })->orWhere(function ($query): void {
                    $query->whereNotNull('consulta_id')->whereNull('ingreso_id');
                });
            })
            ->exists();

        if ($backgroundMismatch || $consultationMismatch || $prescriptionMismatch
            || $prescriptionConsultationMismatch || $incompletePrescriptionContext) {
            throw new RuntimeException(
                'No se puede normalizar la historia clínica: hay antecedentes, consultas o recetas con paciente/sede/ingreso incompatibles.'
            );
        }
    }

    private function assertNormalizedLinksAreConsistent(): void
    {
        $missingBackgroundIntake = DB::table('antecedentes_pacientes as a')
            ->leftJoin('ingresos_pacientes as i', 'i.ingreso_id', '=', 'a.ingreso_id')
            ->whereNull('i.ingreso_id')
            ->exists();
        $missingConsultationIntake = DB::table('consultas_medicas as c')
            ->leftJoin('ingresos_pacientes as i', 'i.ingreso_id', '=', 'c.ingreso_id')
            ->whereNull('i.ingreso_id')
            ->exists();
        $incompatiblePrescriptionIntake = DB::table('recetas as r')
            ->leftJoin('ingresos_pacientes as i', function ($join): void {
                $join->on('i.ingreso_id', '=', 'r.ingreso_id')
                    ->on('i.paciente_rut', '=', 'r.paciente_rut')
                    ->on('i.sede_id', '=', 'r.sede_id');
            })
            ->whereNotNull('r.ingreso_id')
            ->whereNull('i.ingreso_id')
            ->exists();
        $incompatiblePrescriptionConsultation = DB::table('recetas as r')
            ->leftJoin('consultas_medicas as c', function ($join): void {
                $join->on('c.ingreso_id', '=', 'r.ingreso_id')
                    ->on('c.consulta_id', '=', 'r.consulta_id');
            })
            ->whereNotNull('r.consulta_id')
            ->whereNull('c.consulta_id')
            ->exists();

        if ($missingBackgroundIntake || $missingConsultationIntake
            || $incompatiblePrescriptionIntake || $incompatiblePrescriptionConsultation) {
            throw new RuntimeException(
                'No se puede revertir la normalización: hay historias sin ingreso de origen reconstruible.'
            );
        }
    }

    private function clinicalRecordCounts(): array
    {
        return [
            'antecedentes_pacientes' => DB::table('antecedentes_pacientes')->count(),
            'consultas_medicas' => DB::table('consultas_medicas')->count(),
            'recetas' => DB::table('recetas')->count(),
        ];
    }

    private function assertClinicalRecordCountsPreserved(array $before): void
    {
        foreach ($before as $table => $count) {
            if (! Schema::hasTable($table) || DB::table($table)->count() !== $count) {
                throw new RuntimeException("La migración no preservó las filas de {$table}.");
            }
        }
    }

    private function ensureGuards(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::unprepared(
                'CREATE TRIGGER `'.self::INTAKE_GUARD.'` BEFORE UPDATE ON `ingresos_pacientes` '
                .'FOR EACH ROW BEGIN '
                .'IF NOT (NEW.`paciente_rut` <=> OLD.`paciente_rut`) OR NOT (NEW.`sede_id` <=> OLD.`sede_id`) THEN '
                .'IF EXISTS (SELECT 1 FROM `antecedentes_pacientes` WHERE `ingreso_id` = OLD.`ingreso_id`) '
                .'OR EXISTS (SELECT 1 FROM `evaluaciones_iniciales` WHERE `ingreso_id` = OLD.`ingreso_id`) '
                .'OR EXISTS (SELECT 1 FROM `consultas_medicas` WHERE `ingreso_id` = OLD.`ingreso_id`) '
                .'OR EXISTS (SELECT 1 FROM `recetas` WHERE `ingreso_id` = OLD.`ingreso_id`) '
                .'OR EXISTS (SELECT 1 FROM `tratamientos` WHERE `ingreso_id` = OLD.`ingreso_id`) THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'No se puede reasignar un ingreso con historia clínica.\'; '
                .'END IF; END IF; END'
            );
            DB::unprepared(
                'CREATE TRIGGER `'.self::CONSULTATION_GUARD.'` BEFORE UPDATE ON `consultas_medicas` '
                .'FOR EACH ROW BEGIN '
                .'IF NOT (NEW.`ingreso_id` <=> OLD.`ingreso_id`) THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'No se puede reasignar una consulta a otro ingreso.\'; '
                .'END IF; END'
            );
            DB::unprepared(
                'CREATE TRIGGER `'.self::PRESCRIPTION_GUARD.'` BEFORE UPDATE ON `recetas` '
                .'FOR EACH ROW BEGIN '
                .'IF (NEW.`consulta_id` IS NOT NULL AND NEW.`ingreso_id` IS NULL) '
                .'OR (NEW.`ingreso_id` IS NOT NULL AND (NEW.`paciente_rut` IS NULL OR NEW.`sede_id` IS NULL)) THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'La receta requiere un contexto clínico completo.\'; '
                .'END IF; '
                .'IF NOT (NEW.`ingreso_id` <=> OLD.`ingreso_id`) '
                .'OR NOT (NEW.`consulta_id` <=> OLD.`consulta_id`) '
                .'OR NOT (NEW.`paciente_rut` <=> OLD.`paciente_rut`) '
                .'OR NOT (NEW.`sede_id` <=> OLD.`sede_id`) THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'No se puede reasignar el contexto clínico de una receta.\'; '
                .'END IF; END'
            );
            DB::unprepared(
                'CREATE TRIGGER `'.self::PRESCRIPTION_INSERT_GUARD.'` BEFORE INSERT ON `recetas` '
                .'FOR EACH ROW BEGIN '
                .'IF (NEW.`consulta_id` IS NOT NULL AND NEW.`ingreso_id` IS NULL) '
                .'OR (NEW.`ingreso_id` IS NOT NULL AND (NEW.`paciente_rut` IS NULL OR NEW.`sede_id` IS NULL)) THEN '
                .'SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'La receta requiere un contexto clínico completo.\'; '
                .'END IF; END'
            );

            return;
        }

        if (DB::getDriverName() !== 'sqlite') {
            throw new RuntimeException('La protección de reasignación solo está implementada para MySQL y SQLite.');
        }

        DB::unprepared(
            'CREATE TRIGGER "'.self::INTAKE_GUARD.'" BEFORE UPDATE OF "paciente_rut", "sede_id" ON "ingresos_pacientes" '
            .'WHEN (NEW."paciente_rut" <> OLD."paciente_rut" OR NEW."sede_id" <> OLD."sede_id") '
            .'AND (EXISTS (SELECT 1 FROM "antecedentes_pacientes" WHERE "ingreso_id" = OLD."ingreso_id") '
            .'OR EXISTS (SELECT 1 FROM "evaluaciones_iniciales" WHERE "ingreso_id" = OLD."ingreso_id") '
            .'OR EXISTS (SELECT 1 FROM "consultas_medicas" WHERE "ingreso_id" = OLD."ingreso_id") '
            .'OR EXISTS (SELECT 1 FROM "recetas" WHERE "ingreso_id" = OLD."ingreso_id") '
            .'OR EXISTS (SELECT 1 FROM "tratamientos" WHERE "ingreso_id" = OLD."ingreso_id")) '
            .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar un ingreso con historia clínica.\'); END'
        );
        DB::unprepared(
            'CREATE TRIGGER "'.self::CONSULTATION_GUARD.'" BEFORE UPDATE OF "ingreso_id" ON "consultas_medicas" '
            .'WHEN NEW."ingreso_id" <> OLD."ingreso_id" '
            .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar una consulta a otro ingreso.\'); END'
        );
        DB::unprepared(
            'CREATE TRIGGER "'.self::PRESCRIPTION_GUARD.'" BEFORE UPDATE OF "ingreso_id", "consulta_id", "paciente_rut", "sede_id" ON "recetas" '
            .'WHEN (NEW."consulta_id" IS NOT NULL AND NEW."ingreso_id" IS NULL) '
            .'OR (NEW."ingreso_id" IS NOT NULL AND (NEW."paciente_rut" IS NULL OR NEW."sede_id" IS NULL)) '
            .'OR NEW."ingreso_id" IS NOT OLD."ingreso_id" '
            .'OR NEW."consulta_id" IS NOT OLD."consulta_id" '
            .'OR NEW."paciente_rut" IS NOT OLD."paciente_rut" '
            .'OR NEW."sede_id" IS NOT OLD."sede_id" '
            .'BEGIN SELECT RAISE(ABORT, \'No se puede reasignar el contexto clínico de una receta.\'); END'
        );
        DB::unprepared(
            'CREATE TRIGGER "'.self::PRESCRIPTION_INSERT_GUARD.'" BEFORE INSERT ON "recetas" '
            .'WHEN (NEW."consulta_id" IS NOT NULL AND NEW."ingreso_id" IS NULL) '
            .'OR (NEW."ingreso_id" IS NOT NULL AND (NEW."paciente_rut" IS NULL OR NEW."sede_id" IS NULL)) '
            .'BEGIN SELECT RAISE(ABORT, \'La receta requiere un contexto clínico completo.\'); END'
        );
    }

    private function dropGuards(): void
    {
        foreach ([
            self::INTAKE_GUARD,
            self::CONSULTATION_GUARD,
            self::PRESCRIPTION_GUARD,
            self::PRESCRIPTION_INSERT_GUARD,
        ] as $trigger) {
            if (DB::getDriverName() === 'mysql') {
                DB::unprepared('DROP TRIGGER IF EXISTS `'.$trigger.'`');
            } elseif (DB::getDriverName() === 'sqlite') {
                DB::unprepared('DROP TRIGGER IF EXISTS "'.$trigger.'"');
            }
        }
    }

    private function ensureIndex(string $table, array $columns, string $name, bool $unique = false): void
    {
        if ($this->hasIndex($table, $columns, $unique)) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($columns, $name, $unique): void {
            $unique
                ? $blueprint->unique($columns, $name)
                : $blueprint->index($columns, $name);
        });
    }

    private function hasIndex(string $table, array $columns, bool $unique = false): bool
    {
        return collect(Schema::getIndexes($table))->contains(
            static fn (array $index): bool => ($index['columns'] ?? []) === $columns
                && (bool) ($index['unique'] ?? false) === $unique
        );
    }

    private function ensureForeignKey(
        string $table,
        array $columns,
        string $referencedTable,
        array $referencedColumns,
        string $name
    ): void {
        $existing = $this->foreignKey($table, $columns);
        if ($existing !== null) {
            if (($existing['foreign_table'] ?? null) !== $referencedTable
                || ($existing['foreign_columns'] ?? []) !== $referencedColumns) {
                throw new RuntimeException("No se puede crear la FK {$name}: existe una relación incompatible.");
            }

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
            ->foreign($columns, $name)
            ->references($referencedColumns)
            ->on($referencedTable));
    }

    private function dropForeignKey(string $table, array $columns): void
    {
        $foreignKey = $this->foreignKey($table, $columns);
        if ($foreignKey === null) {
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropForeign($columns));

            return;
        }

        Schema::table($table, fn (Blueprint $blueprint) => $blueprint
            ->dropForeign($foreignKey['name'] ?? $columns));
    }

    private function foreignKey(string $table, array $columns): ?array
    {
        return collect(Schema::getForeignKeys($table))->first(
            static fn (array $foreignKey): bool => ($foreignKey['columns'] ?? []) === $columns
        );
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        if (Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
        }
    }
};
