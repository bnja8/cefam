<?php
// Propósito: Migra incrementalmente la estructura o los datos y conserva una reversión segura cuando el contexto lo permite.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Aplica integridad referencial y reglas de coherencia entre tratamientos,
    // preparados unidosis, alertas y el catálogo normalizado de permisos.
    public function up(): void
    {
        $this->assertSchemaReady();
        $this->assertTreatmentIntegrity();
        $this->assertUnidosisIntegrity();
        $this->assertAlertIntegrity();
        $this->assertPermissionModuleIntegrity();

        $this->ensureTreatmentUniqueness();
        $this->ensureProgramUniqueness();
        $this->ensureUnidosisUniqueness();
        $this->ensureAlertIntegrityIndexes();
        $this->ensurePermissionModules();

        if (DB::getDriverName() === 'mysql') {
            $this->ensureMysqlTreatmentForeignKeys();
            $this->ensureMysqlUnidosisForeignKeys();
            $this->ensureMysqlAlertForeignKeys();
            $this->ensureMysqlPermissionForeignKey();
            $this->ensureMysqlChecks();
            return;
        }

        if (DB::getDriverName() === 'sqlite') {
            $this->ensureSqliteTriggers();
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            if ($this->mysqlTriggerExists('alertas_active_dedup_insert')) {
                DB::statement('DROP TRIGGER `alertas_active_dedup_insert`');
            }
            if ($this->mysqlTriggerExists('alertas_active_dedup_update')) {
                DB::statement('DROP TRIGGER `alertas_active_dedup_update`');
            }
            foreach ([
                'tratamientos_origin_patient_insert',
                'tratamientos_origin_patient_update',
                'unidosis_detail_recipe_insert',
                'unidosis_detail_recipe_update',
                'unidosis_detail_lot_insert',
                'unidosis_detail_lot_update',
            ] as $trigger) {
                if ($this->mysqlTriggerExists($trigger)) {
                    DB::statement('DROP TRIGGER `'.$trigger.'`');
                }
            }
            foreach ([
                ['tratamientos', 'tratamientos_ingreso_patient_site_fk'],
                ['tratamientos', 'tratamientos_origin_patient_fk'],
                ['preparaciones_unidosis', 'preparaciones_tratamiento_receta_fk'],
                ['alertas', 'alertas_lot_product_fk'],
                ['alertas', 'alertas_location_site_fk'],
                ['permissions', 'permissions_module_fk'],
            ] as [$table, $name]) {
                if ($this->foreignKeyExists($table, $name)) {
                    Schema::table($table, fn (Blueprint $table) => $table->dropForeign($name));
                }
            }
            foreach ([
                ['tratamientos', 'tratamientos_ingreso_requires_site_check'],
                ['preparaciones_unidosis', 'preparaciones_confirmation_check'],
                ['alertas', 'alertas_attendance_check'],
            ] as [$table, $name]) {
                if ($this->mysqlCheckExists($table, $name)) {
                    DB::statement('ALTER TABLE `'.$table.'` DROP CHECK `'.$name.'`');
                }
            }
        }

        if (DB::getDriverName() === 'sqlite') {
            foreach ($this->sqliteTriggerNames() as $name) {
                DB::unprepared('DROP TRIGGER IF EXISTS "'.$name.'"');
            }
        }

        foreach ([
            ['tratamientos', 'tratamientos_ingreso_patient_site_unique'],
            ['tratamientos', 'tratamientos_origin_patient_unique'],
            ['recetas', 'recetas_id_treatment_unique'],
            ['recetas', 'recetas_treatment_id_unique'],
            ['receta_detalle', 'receta_detail_id_recipe_unique'],
            ['lotes', 'lotes_receipt_lot_product_unique'],
            ['ubicaciones', 'ubicaciones_id_site_unique'],
            ['carros', 'carros_id_site_unique'],
            ['tratamiento_indicaciones', 'tratamiento_indicaciones_treatment_order_unique'],
            ['cuotas_paciente', 'cuotas_affiliation_product_period_unique'],
            ['alertas', 'alertas_active_dedup_unique'],
        ] as [$table, $index]) {
            if (Schema::hasTable($table) && Schema::hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $table) => $table->dropUnique($index));
            }
        }

        if (Schema::hasTable('permissions')
            && Schema::hasTable('modulos_permisos')
            && ! Schema::hasColumn('permissions', 'module_name')) {
            Schema::table('permissions', fn (Blueprint $table) => $table
                ->string('module_name', 100)
                ->nullable());
        }
        if (Schema::hasTable('permissions') && Schema::hasColumn('permissions', 'module_name')) {
            foreach (DB::table('permissions')->get(['permission_id', 'module']) as $permission) {
                $name = DB::table('modulos_permisos')->where('codigo', $permission->module)->value('nombre');
                if ($name !== null) {
                    DB::table('permissions')->where('permission_id', $permission->permission_id)->update(['module_name' => $name]);
                }
            }
            if (! DB::table('permissions')->whereNull('module_name')->exists()) {
                Schema::table('permissions', fn (Blueprint $table) => $table
                    ->string('module_name', 100)
                    ->nullable(false)
                    ->change());
            }
        }

        if (Schema::hasTable('permissions') && Schema::hasColumn('permissions', 'module')) {
            if ($this->foreignKeyExists('permissions', 'permissions_module_fk')) {
                Schema::table('permissions', fn (Blueprint $table) => $table->dropForeign('permissions_module_fk'));
            }
        }
        Schema::dropIfExists('modulos_permisos');
    }

    private function assertSchemaReady(): void
    {
        foreach ([
            'tratamientos' => ['tratamiento_id', 'paciente_rut', 'ingreso_id', 'sede_id', 'tratamiento_origen_id'],
            'ingresos_pacientes' => ['ingreso_id', 'paciente_rut', 'sede_id'],
            'preparaciones_unidosis' => ['preparacion_id', 'tratamiento_id', 'carro_id', 'receta_id', 'sede_id', 'usuario_confirma_rut', 'fecha_confirmacion', 'estado'],
            'preparacion_unidosis_detalle' => ['preparacion_detalle_id', 'preparacion_id', 'lote_id', 'receta_detalle_id', 'cantidad'],
            'recetas' => ['receta_id', 'tratamiento_id', 'paciente_rut'],
            'receta_detalle' => ['receta_detalle_id', 'receta_id', 'producto_id'],
            'lotes' => ['lote_id', 'producto_id'],
            'carros' => ['carro_id', 'ubicacion_id', 'sede_id'],
            'ubicaciones' => ['ubicacion_id', 'sede_id'],
            'alertas' => ['alerta_id', 'producto_id', 'lote_id', 'ubicacion_id', 'sede_id', 'estado', 'atendida', 'clave_deduplicacion'],
            'permissions' => ['permission_id', 'slug', 'module'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("No se puede reforzar la integridad: falta la tabla {$table}.");
            }
            foreach ($columns as $column) {
                if (! Schema::hasColumn($table, $column)) {
                    throw new RuntimeException("No se puede reforzar la integridad: falta {$table}.{$column}.");
                }
            }
        }
    }

    private function assertTreatmentIntegrity(): void
    {
        $intakeMismatch = DB::table('tratamientos as t')
            ->leftJoin('ingresos_pacientes as i', 'i.ingreso_id', '=', 't.ingreso_id')
            ->whereNotNull('t.ingreso_id')
            ->where(function ($query): void {
                $query->whereNull('i.ingreso_id')
                    ->orWhereColumn('t.paciente_rut', '<>', 'i.paciente_rut')
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('t.sede_id')->whereColumn('t.sede_id', '<>', 'i.sede_id');
                    });
            })
            ->exists();
        if ($intakeMismatch) {
            throw new RuntimeException('No se pueden reforzar tratamientos: hay ingresos incompatibles con paciente o sede.');
        }

        $originMismatch = DB::table('tratamientos as t')
            ->leftJoin('tratamientos as origin', 'origin.tratamiento_id', '=', 't.tratamiento_origen_id')
            ->whereNotNull('t.tratamiento_origen_id')
            ->where(function ($query): void {
                $query->whereNull('origin.tratamiento_id')
                    ->orWhereColumn('t.paciente_rut', '<>', 'origin.paciente_rut');
            })
            ->exists();
        if ($originMismatch) {
            throw new RuntimeException('No se pueden reforzar tratamientos: hay tratamientos de origen de otro paciente.');
        }

        $invalidProfessional = DB::table('tratamientos')
            ->whereNotNull('profesional_rut')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))->from('personal_salud')
                    ->whereColumn('personal_salud.rut', 'tratamientos.profesional_rut');
            })
            ->exists();
        if ($invalidProfessional) {
            throw new RuntimeException('No se pueden reforzar tratamientos: existe un profesional inexistente.');
        }
    }

    private function assertUnidosisIntegrity(): void
    {
        $recipeMismatch = DB::table('preparaciones_unidosis as p')
            ->leftJoin('recetas as r', 'r.receta_id', '=', 'p.receta_id')
            ->leftJoin('tratamientos as t', 't.tratamiento_id', '=', 'p.tratamiento_id')
            ->whereNotNull('p.receta_id')
            ->where(function ($query): void {
                $query->whereNull('r.receta_id')
                    ->orWhereColumn('r.tratamiento_id', '<>', 'p.tratamiento_id')
                    ->orWhereColumn('r.paciente_rut', '<>', 't.paciente_rut');
            })
            ->exists();
        if ($recipeMismatch) {
            throw new RuntimeException('No se puede reforzar unidosis: receta y tratamiento no pertenecen al mismo paciente.');
        }

        $detailMismatch = DB::table('preparacion_unidosis_detalle as d')
            ->join('preparaciones_unidosis as p', 'p.preparacion_id', '=', 'd.preparacion_id')
            ->leftJoin('receta_detalle as rd', 'rd.receta_detalle_id', '=', 'd.receta_detalle_id')
            ->leftJoin('lotes as l', 'l.lote_id', '=', 'd.lote_id')
            ->where(function ($query): void {
                $query->where(function ($query): void {
                    $query->whereNotNull('d.receta_detalle_id')
                        ->where(function ($query): void {
                            $query->whereNull('rd.receta_detalle_id')
                                ->orWhereColumn('rd.receta_id', '<>', 'p.receta_id');
                        });
                })->orWhere(function ($query): void {
                    $query->whereNotNull('d.receta_detalle_id')
                        ->whereColumn('l.producto_id', '<>', 'rd.producto_id');
                });
            })
            ->exists();
        if ($detailMismatch) {
            throw new RuntimeException('No se puede reforzar unidosis: detalle, receta o lote son incompatibles.');
        }

        $carMismatch = DB::table('preparaciones_unidosis as p')
            ->leftJoin('carros as c', 'c.carro_id', '=', 'p.carro_id')
            ->where(function ($query): void {
                $query->whereNull('c.carro_id')
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('p.sede_id')->whereColumn('p.sede_id', '<>', 'c.sede_id');
                    });
            })
            ->exists();
        if ($carMismatch) {
            throw new RuntimeException('No se puede reforzar unidosis: el carro pertenece a otra sede.');
        }
    }

    private function assertAlertIntegrity(): void
    {
        $lotMismatch = DB::table('alertas as a')
            ->leftJoin('lotes as l', 'l.lote_id', '=', 'a.lote_id')
            ->whereNotNull('a.lote_id')
            ->where(function ($query): void {
                $query->whereNull('l.lote_id')
                    ->orWhere(function ($query): void {
                        $query->whereNotNull('a.producto_id')->whereColumn('a.producto_id', '<>', 'l.producto_id');
                    });
            })
            ->exists();
        if ($lotMismatch) {
            throw new RuntimeException('No se pueden reforzar alertas: producto y lote son incompatibles.');
        }

        $locationMismatch = DB::table('alertas as a')
            ->leftJoin('ubicaciones as u', 'u.ubicacion_id', '=', 'a.ubicacion_id')
            ->whereNotNull('a.ubicacion_id')
            ->where(function ($query): void {
                $query->whereNull('u.ubicacion_id')->orWhere(function ($query): void {
                    $query->whereNotNull('a.sede_id')->whereColumn('a.sede_id', '<>', 'u.sede_id');
                });
            })
            ->exists();
        if ($locationMismatch) {
            throw new RuntimeException('No se pueden reforzar alertas: ubicación y sede son incompatibles.');
        }
    }

    private function assertPermissionModuleIntegrity(): void
    {
        if (! Schema::hasColumn('permissions', 'module_name')) {
            if (Schema::hasTable('modulos_permisos')) {
                $missing = DB::table('permissions')
                    ->leftJoin('modulos_permisos', 'modulos_permisos.codigo', '=', 'permissions.module')
                    ->whereNull('modulos_permisos.modulo_id')
                    ->exists();
                if ($missing) {
                    throw new RuntimeException('No se pueden normalizar permisos: existe un módulo sin catálogo.');
                }
            }
            return;
        }
        $conflicts = DB::table('permissions')
            ->select('module')
            ->selectRaw('COUNT(DISTINCT module_name) AS names')
            ->groupBy('module')
            ->havingRaw('COUNT(DISTINCT module_name) > 1')
            ->exists();
        if ($conflicts) {
            throw new RuntimeException('No se pueden normalizar permisos: un código de módulo determina nombres distintos.');
        }
    }

    private function ensureTreatmentUniqueness(): void
    {
        if (! Schema::hasIndex('tratamientos', 'tratamientos_origin_patient_unique')) {
            Schema::table('tratamientos', fn (Blueprint $table) => $table
                ->unique(['tratamiento_origen_id', 'paciente_rut'], 'tratamientos_origin_patient_unique'));
        }
        if (! Schema::hasIndex('ingresos_pacientes', 'intake_site_unique')) {
            Schema::table('ingresos_pacientes', fn (Blueprint $table) => $table
                ->unique(['ingreso_id', 'paciente_rut', 'sede_id'], 'intake_site_unique'));
        }
    }

    private function ensureProgramUniqueness(): void
    {
        if (Schema::hasTable('tratamiento_indicaciones')
            && ! Schema::hasIndex('tratamiento_indicaciones', 'tratamiento_indicaciones_treatment_order_unique')) {
            $duplicates = DB::table('tratamiento_indicaciones')
                ->select('tratamiento_id', 'orden')
                ->groupBy('tratamiento_id', 'orden')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($duplicates) {
                throw new RuntimeException('No se puede reforzar tratamientos: existen órdenes repetidas en una indicación.');
            }
            Schema::table('tratamiento_indicaciones', fn (Blueprint $table) => $table
                ->unique(['tratamiento_id', 'orden'], 'tratamiento_indicaciones_treatment_order_unique'));
        }
        if (Schema::hasTable('cuotas_paciente')
            && ! Schema::hasIndex('cuotas_paciente', 'cuotas_affiliation_product_period_unique')) {
            $duplicates = DB::table('cuotas_paciente')
                ->select('paciente_programa_id', 'producto_id', 'periodo_inicio', 'periodo_termino')
                ->groupBy('paciente_programa_id', 'producto_id', 'periodo_inicio', 'periodo_termino')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($duplicates) {
                throw new RuntimeException('No se pueden reforzar cuotas: hay afiliaciones, productos y periodos duplicados.');
            }
            Schema::table('cuotas_paciente', fn (Blueprint $table) => $table
                ->unique(['paciente_programa_id', 'producto_id', 'periodo_inicio', 'periodo_termino'], 'cuotas_affiliation_product_period_unique'));
        }
    }

    private function ensureUnidosisUniqueness(): void
    {
        foreach ([
            ['recetas', 'recetas_id_treatment_unique', ['receta_id', 'tratamiento_id']],
            ['recetas', 'recetas_treatment_id_unique', ['tratamiento_id', 'receta_id']],
            ['receta_detalle', 'receta_detail_id_recipe_unique', ['receta_detalle_id', 'receta_id']],
            ['lotes', 'lotes_receipt_lot_product_unique', ['lote_id', 'producto_id']],
            ['ubicaciones', 'ubicaciones_id_site_unique', ['ubicacion_id', 'sede_id']],
            ['carros', 'carros_id_site_unique', ['carro_id', 'sede_id']],
        ] as [$table, $index, $columns]) {
            if (! Schema::hasIndex($table, $index)) {
                Schema::table($table, fn (Blueprint $table) => $table->unique($columns, $index));
            }
        }
    }

    private function ensureAlertIntegrityIndexes(): void
    {
        if (Schema::hasColumn('alertas', 'clave_deduplicacion')) {
            $duplicates = DB::table('alertas')
                ->where('estado', 'ACTIVA')
                ->whereNotNull('clave_deduplicacion')
                ->select('clave_deduplicacion')
                ->groupBy('clave_deduplicacion')
                ->havingRaw('COUNT(*) > 1')
                ->exists();
            if ($duplicates) {
                throw new RuntimeException('No se pueden reforzar alertas: existen alertas activas duplicadas.');
            }
            if (DB::getDriverName() === 'sqlite') {
                DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS "alertas_active_dedup_unique" ON "alertas" ("clave_deduplicacion") WHERE "estado" = \'ACTIVA\' AND "clave_deduplicacion" IS NOT NULL');
            } elseif (DB::getDriverName() === 'mysql') {
                if (! $this->mysqlTriggerExists('alertas_active_dedup_insert')) {
                    DB::statement(
                        'CREATE TRIGGER `alertas_active_dedup_insert` BEFORE INSERT ON `alertas` '
                        .'FOR EACH ROW BEGIN '
                        .'IF NEW.`estado` = \'ACTIVA\' AND NEW.`clave_deduplicacion` IS NOT NULL '
                        .'AND EXISTS (SELECT 1 FROM `alertas` a WHERE a.`estado` = \'ACTIVA\' '
                        .'AND a.`clave_deduplicacion` = NEW.`clave_deduplicacion`) '
                        .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Existe una alerta activa duplicada.\'; END IF; END'
                    );
                }
                if (! $this->mysqlTriggerExists('alertas_active_dedup_update')) {
                    DB::statement(
                        'CREATE TRIGGER `alertas_active_dedup_update` BEFORE UPDATE ON `alertas` '
                        .'FOR EACH ROW BEGIN '
                        .'IF NEW.`estado` = \'ACTIVA\' AND NEW.`clave_deduplicacion` IS NOT NULL '
                        .'AND EXISTS (SELECT 1 FROM `alertas` a WHERE a.`estado` = \'ACTIVA\' '
                        .'AND a.`clave_deduplicacion` = NEW.`clave_deduplicacion` '
                        .'AND a.`alerta_id` <> NEW.`alerta_id`) '
                        .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'Existe una alerta activa duplicada.\'; END IF; END'
                    );
                }
            }
        }
    }

    private function ensurePermissionModules(): void
    {
        if (! Schema::hasTable('modulos_permisos')) {
            Schema::create('modulos_permisos', function (Blueprint $table): void {
                $table->bigIncrements('modulo_id');
                $table->string('codigo', 60)->unique();
                $table->string('nombre', 100);
            });
        }

        if (Schema::hasColumn('permissions', 'module_name')) {
            foreach (DB::table('permissions')->select('module', 'module_name')->distinct()->get() as $module) {
                DB::table('modulos_permisos')->updateOrInsert(
                    ['codigo' => $module->module],
                    ['nombre' => $module->module_name]
                );
            }
        }

        if (Schema::hasColumn('permissions', 'module_name')) {
            Schema::table('permissions', fn (Blueprint $table) => $table->dropColumn('module_name'));
        }
    }

    private function ensureMysqlTreatmentForeignKeys(): void
    {
        foreach (['tratamientos_ingreso_fk', 'fk_tratamientos_ingreso'] as $name) {
            if ($this->foreignKeyExists('tratamientos', $name)) {
                Schema::table('tratamientos', fn (Blueprint $table) => $table->dropForeign($name));
            }
        }
        if ($this->foreignKeyExists('tratamientos', 'tratamientos_origen_fk')) {
            Schema::table('tratamientos', fn (Blueprint $table) => $table
                ->dropForeign('tratamientos_origen_fk'));
        }
        if (! $this->foreignKeyExists('tratamientos', 'tratamientos_ingreso_patient_site_fk')) {
            $this->ensureUnique('ingresos_pacientes', ['ingreso_id', 'paciente_rut', 'sede_id'], 'intake_site_unique');
            Schema::table('tratamientos', fn (Blueprint $table) => $table
                ->foreign(['ingreso_id', 'paciente_rut', 'sede_id'], 'tratamientos_ingreso_patient_site_fk')
                ->references(['ingreso_id', 'paciente_rut', 'sede_id'])
                ->on('ingresos_pacientes'));
        }
        if (! $this->foreignKeyExists('tratamientos', 'tratamientos_origin_patient_fk')) {
            $this->ensureUnique('tratamientos', ['tratamiento_id', 'paciente_rut'], 'treatment_patient_unique');
            Schema::table('tratamientos', fn (Blueprint $table) => $table
                ->foreign(['tratamiento_origen_id', 'paciente_rut'], 'tratamientos_origin_patient_fk')
                ->references(['tratamiento_id', 'paciente_rut'])
                ->on('tratamientos'));
        }
    }

    private function ensureMysqlUnidosisForeignKeys(): void
    {
        if (! $this->foreignKeyExists('preparaciones_unidosis', 'preparaciones_tratamiento_receta_fk')) {
            Schema::table('preparaciones_unidosis', fn (Blueprint $table) => $table
                ->foreign(['tratamiento_id', 'receta_id'], 'preparaciones_tratamiento_receta_fk')
                ->references(['tratamiento_id', 'receta_id'])
                ->on('recetas'));
        }
    }

    private function ensureMysqlAlertForeignKeys(): void
    {
        if (! $this->foreignKeyExists('alertas', 'alertas_lot_product_fk')) {
            Schema::table('alertas', fn (Blueprint $table) => $table
                ->foreign(['lote_id', 'producto_id'], 'alertas_lot_product_fk')
                ->references(['lote_id', 'producto_id'])
                ->on('lotes'));
        }
        if (! $this->foreignKeyExists('alertas', 'alertas_location_site_fk')) {
            Schema::table('alertas', fn (Blueprint $table) => $table
                ->foreign(['ubicacion_id', 'sede_id'], 'alertas_location_site_fk')
                ->references(['ubicacion_id', 'sede_id'])
                ->on('ubicaciones'));
        }
    }

    private function ensureMysqlPermissionForeignKey(): void
    {
        if (! $this->foreignKeyExists('permissions', 'permissions_module_fk')) {
            Schema::table('permissions', fn (Blueprint $table) => $table
                ->foreign('module', 'permissions_module_fk')
                ->references('codigo')
                ->on('modulos_permisos'));
        }
    }

    private function ensureMysqlChecks(): void
    {
        if (! $this->mysqlCheckExists('tratamientos', 'tratamientos_ingreso_requires_site_check')) {
            DB::statement('ALTER TABLE `tratamientos` ADD CONSTRAINT `tratamientos_ingreso_requires_site_check` CHECK (`ingreso_id` IS NULL OR `sede_id` IS NOT NULL)');
        }
        if (! $this->mysqlCheckExists('preparaciones_unidosis', 'preparaciones_confirmation_check')) {
            DB::statement('ALTER TABLE `preparaciones_unidosis` ADD CONSTRAINT `preparaciones_confirmation_check` CHECK ((`estado` = \'CONFIRMADA\' AND `usuario_confirma_rut` IS NOT NULL AND `fecha_confirmacion` IS NOT NULL) OR (`estado` <> \'CONFIRMADA\' AND `usuario_confirma_rut` IS NULL AND `fecha_confirmacion` IS NULL))');
        }
        if (! $this->mysqlCheckExists('alertas', 'alertas_attendance_check')) {
            DB::statement('ALTER TABLE `alertas` ADD CONSTRAINT `alertas_attendance_check` CHECK ((`atendida` = 0 AND `atendida_por_rut` IS NULL AND `atendida_at` IS NULL) OR (`atendida` = 1 AND `atendida_at` IS NOT NULL))');
        }

        $this->ensureMysqlTrigger(
            'tratamientos_origin_patient_insert',
            'CREATE TRIGGER `tratamientos_origin_patient_insert` BEFORE INSERT ON `tratamientos` FOR EACH ROW BEGIN '
            .'IF NEW.`tratamiento_origen_id` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `tratamientos` o WHERE o.`tratamiento_id` = NEW.`tratamiento_origen_id` AND o.`paciente_rut` = NEW.`paciente_rut`) '
            .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'El tratamiento de origen pertenece a otro paciente.\'; END IF; END'
        );
        $this->ensureMysqlTrigger(
            'tratamientos_origin_patient_update',
            'CREATE TRIGGER `tratamientos_origin_patient_update` BEFORE UPDATE ON `tratamientos` FOR EACH ROW BEGIN '
            .'IF NEW.`tratamiento_origen_id` IS NOT NULL AND NOT EXISTS (SELECT 1 FROM `tratamientos` o WHERE o.`tratamiento_id` = NEW.`tratamiento_origen_id` AND o.`paciente_rut` = NEW.`paciente_rut`) '
            .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'El tratamiento de origen pertenece a otro paciente.\'; END IF; END'
        );
        $this->ensureMysqlTrigger(
            'unidosis_detail_recipe_insert',
            'CREATE TRIGGER `unidosis_detail_recipe_insert` BEFORE INSERT ON `preparacion_unidosis_detalle` FOR EACH ROW BEGIN '
            .'IF NEW.`receta_detalle_id` IS NOT NULL AND NOT EXISTS ('
            .'SELECT 1 FROM `preparaciones_unidosis` p JOIN `receta_detalle` rd ON rd.`receta_id` = p.`receta_id` '
            .'WHERE p.`preparacion_id` = NEW.`preparacion_id` AND rd.`receta_detalle_id` = NEW.`receta_detalle_id`) '
            .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'El detalle no pertenece a la receta de la preparación.\'; END IF; END'
        );
        $this->ensureMysqlTrigger(
            'unidosis_detail_recipe_update',
            'CREATE TRIGGER `unidosis_detail_recipe_update` BEFORE UPDATE ON `preparacion_unidosis_detalle` FOR EACH ROW BEGIN '
            .'IF NEW.`receta_detalle_id` IS NOT NULL AND NOT EXISTS ('
            .'SELECT 1 FROM `preparaciones_unidosis` p JOIN `receta_detalle` rd ON rd.`receta_id` = p.`receta_id` '
            .'WHERE p.`preparacion_id` = NEW.`preparacion_id` AND rd.`receta_detalle_id` = NEW.`receta_detalle_id`) '
            .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'El detalle no pertenece a la receta de la preparación.\'; END IF; END'
        );
        $this->ensureMysqlTrigger(
            'unidosis_detail_lot_insert',
            'CREATE TRIGGER `unidosis_detail_lot_insert` BEFORE INSERT ON `preparacion_unidosis_detalle` FOR EACH ROW BEGIN '
            .'IF NEW.`receta_detalle_id` IS NOT NULL AND NOT EXISTS ('
            .'SELECT 1 FROM `receta_detalle` rd JOIN `lotes` l ON l.`lote_id` = NEW.`lote_id` '
            .'WHERE rd.`receta_detalle_id` = NEW.`receta_detalle_id` AND rd.`producto_id` = l.`producto_id`) '
            .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'El lote no corresponde al producto prescrito.\'; END IF; END'
        );
        $this->ensureMysqlTrigger(
            'unidosis_detail_lot_update',
            'CREATE TRIGGER `unidosis_detail_lot_update` BEFORE UPDATE ON `preparacion_unidosis_detalle` FOR EACH ROW BEGIN '
            .'IF NEW.`receta_detalle_id` IS NOT NULL AND NOT EXISTS ('
            .'SELECT 1 FROM `receta_detalle` rd JOIN `lotes` l ON l.`lote_id` = NEW.`lote_id` '
            .'WHERE rd.`receta_detalle_id` = NEW.`receta_detalle_id` AND rd.`producto_id` = l.`producto_id`) '
            .'THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'El lote no corresponde al producto prescrito.\'; END IF; END'
        );
    }

    private function ensureSqliteTriggers(): void
    {
        $this->createTrigger('tratamientos_ingreso_patient_insert', 'tratamientos', 'BEFORE INSERT', 'NEW."ingreso_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "ingresos_pacientes" i WHERE i."ingreso_id" = NEW."ingreso_id" AND i."paciente_rut" = NEW."paciente_rut" AND i."sede_id" = NEW."sede_id"))', 'El ingreso no corresponde al paciente o sede del tratamiento.');
        $this->createTrigger('tratamientos_ingreso_patient_update', 'tratamientos', 'BEFORE UPDATE OF "ingreso_id","paciente_rut","sede_id"', 'NEW."ingreso_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "ingresos_pacientes" i WHERE i."ingreso_id" = NEW."ingreso_id" AND i."paciente_rut" = NEW."paciente_rut" AND i."sede_id" = NEW."sede_id"))', 'El ingreso no corresponde al paciente o sede del tratamiento.');
        $this->createTrigger('tratamientos_origin_patient_insert', 'tratamientos', 'BEFORE INSERT', 'NEW."tratamiento_origen_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "tratamientos" o WHERE o."tratamiento_id" = NEW."tratamiento_origen_id" AND o."paciente_rut" = NEW."paciente_rut"))', 'El tratamiento de origen pertenece a otro paciente.');
        $this->createTrigger('tratamientos_origin_patient_update', 'tratamientos', 'BEFORE UPDATE OF "tratamiento_origen_id","paciente_rut"', 'NEW."tratamiento_origen_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "tratamientos" o WHERE o."tratamiento_id" = NEW."tratamiento_origen_id" AND o."paciente_rut" = NEW."paciente_rut"))', 'El tratamiento de origen pertenece a otro paciente.');

        $this->createTrigger('unidosis_recipe_treatment_insert', 'preparaciones_unidosis', 'BEFORE INSERT', 'NEW."receta_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "recetas" r JOIN "tratamientos" t ON t."tratamiento_id" = r."tratamiento_id" WHERE r."receta_id" = NEW."receta_id" AND r."tratamiento_id" = NEW."tratamiento_id" AND t."paciente_rut" = (SELECT paciente_rut FROM tratamientos WHERE tratamiento_id = NEW.tratamiento_id)))', 'La receta no corresponde al tratamiento.');
        $this->createTrigger('unidosis_recipe_treatment_update', 'preparaciones_unidosis', 'BEFORE UPDATE OF "receta_id","tratamiento_id"', 'NEW."receta_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "recetas" r JOIN "tratamientos" t ON t."tratamiento_id" = r."tratamiento_id" WHERE r."receta_id" = NEW."receta_id" AND r."tratamiento_id" = NEW."tratamiento_id" AND t."paciente_rut" = r."paciente_rut"))', 'La receta no corresponde al tratamiento.');
        $this->createTrigger('unidosis_detail_recipe_insert', 'preparacion_unidosis_detalle', 'BEFORE INSERT', 'NEW."receta_detalle_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "receta_detalle" rd JOIN "preparaciones_unidosis" p ON p."preparacion_id" = NEW."preparacion_id" WHERE rd."receta_detalle_id" = NEW."receta_detalle_id" AND rd."receta_id" = p."receta_id"))', 'El detalle no pertenece a la receta de la preparación.');
        $this->createTrigger('unidosis_detail_recipe_update', 'preparacion_unidosis_detalle', 'BEFORE UPDATE OF "receta_detalle_id","preparacion_id"', 'NEW."receta_detalle_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "receta_detalle" rd JOIN "preparaciones_unidosis" p ON p."preparacion_id" = NEW."preparacion_id" WHERE rd."receta_detalle_id" = NEW."receta_detalle_id" AND rd."receta_id" = p."receta_id"))', 'El detalle no pertenece a la receta de la preparación.');
        $this->createTrigger('unidosis_detail_lot_insert', 'preparacion_unidosis_detalle', 'BEFORE INSERT', 'NEW."receta_detalle_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "receta_detalle" rd JOIN "lotes" l ON l."lote_id" = NEW."lote_id" WHERE rd."receta_detalle_id" = NEW."receta_detalle_id" AND rd."producto_id" = l."producto_id"))', 'El lote no corresponde al producto prescrito.');
        $this->createTrigger('unidosis_detail_lot_update', 'preparacion_unidosis_detalle', 'BEFORE UPDATE OF "lote_id","receta_detalle_id"', 'NEW."receta_detalle_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "receta_detalle" rd JOIN "lotes" l ON l."lote_id" = NEW."lote_id" WHERE rd."receta_detalle_id" = NEW."receta_detalle_id" AND rd."producto_id" = l."producto_id"))', 'El lote no corresponde al producto prescrito.');

        $this->createTrigger('alert_lot_product_insert', 'alertas', 'BEFORE INSERT', 'NEW."lote_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "lotes" l WHERE l."lote_id" = NEW."lote_id" AND (NEW."producto_id" IS NULL OR l."producto_id" = NEW."producto_id")))', 'El lote no corresponde al producto de la alerta.');
        $this->createTrigger('alert_lot_product_update', 'alertas', 'BEFORE UPDATE OF "lote_id","producto_id"', 'NEW."lote_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "lotes" l WHERE l."lote_id" = NEW."lote_id" AND (NEW."producto_id" IS NULL OR l."producto_id" = NEW."producto_id")))', 'El lote no corresponde al producto de la alerta.');
        $this->createTrigger('alert_location_site_insert', 'alertas', 'BEFORE INSERT', 'NEW."ubicacion_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "ubicaciones" u WHERE u."ubicacion_id" = NEW."ubicacion_id" AND (NEW."sede_id" IS NULL OR u."sede_id" = NEW."sede_id")))', 'La ubicación no corresponde a la sede de la alerta.');
        $this->createTrigger('alert_location_site_update', 'alertas', 'BEFORE UPDATE OF "ubicacion_id","sede_id"', 'NEW."ubicacion_id" IS NOT NULL AND (NOT EXISTS (SELECT 1 FROM "ubicaciones" u WHERE u."ubicacion_id" = NEW."ubicacion_id" AND (NEW."sede_id" IS NULL OR u."sede_id" = NEW."sede_id")))', 'La ubicación no corresponde a la sede de la alerta.');
    }

    private function createTrigger(string $name, string $table, string $timing, string $condition, string $message): void
    {
        DB::unprepared(
            'CREATE TRIGGER IF NOT EXISTS "'.$name.'" '.$timing.' ON "'.$table.'" '
            .'WHEN '.$condition.' BEGIN SELECT RAISE(ABORT, \''.$message.'\'); END'
        );
    }

    private function sqliteTriggerNames(): array
    {
        return [
            'tratamientos_ingreso_patient_insert',
            'tratamientos_ingreso_patient_update',
            'tratamientos_origin_patient_insert',
            'tratamientos_origin_patient_update',
            'unidosis_recipe_treatment_insert',
            'unidosis_recipe_treatment_update',
            'unidosis_detail_recipe_insert',
            'unidosis_detail_recipe_update',
            'unidosis_detail_lot_insert',
            'unidosis_detail_lot_update',
            'alert_lot_product_insert',
            'alert_lot_product_update',
            'alert_location_site_insert',
            'alert_location_site_update',
        ];
    }

    private function ensureUnique(string $table, array $columns, string $name): void
    {
        if (! Schema::hasIndex($table, $name)) {
            Schema::table($table, fn (Blueprint $table) => $table->unique($columns, $name));
        }
    }

    private function foreignKeyExists(string $table, string $name): bool
    {
        return collect(Schema::getForeignKeys($table))->contains(
            static fn (array $foreignKey): bool => ($foreignKey['name'] ?? null) === $name
        );
    }

    private function mysqlCheckExists(string $table, string $name): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('CONSTRAINT_SCHEMA', DB::getDatabaseName())
            ->where('TABLE_NAME', $table)
            ->where('CONSTRAINT_NAME', $name)
            ->where('CONSTRAINT_TYPE', 'CHECK')
            ->exists();
    }

    private function mysqlTriggerExists(string $name): bool
    {
        return DB::table('information_schema.TRIGGERS')
            ->where('TRIGGER_SCHEMA', DB::getDatabaseName())
            ->where('TRIGGER_NAME', $name)
            ->exists();
    }

    private function ensureMysqlTrigger(string $name, string $statement): void
    {
        if (! $this->mysqlTriggerExists($name)) {
            DB::statement($statement);
        }
    }
};
