<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\QueryException;
use Tests\TestCase;

class MigrationsCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private string $originalDefaultConnection;

    protected function beforeRefreshingDatabase(): void
    {
        RefreshDatabaseState::$migrated = false;

        $this->originalDefaultConnection = config('database.default');
        $connectionName = 'migration_compatibility_sqlite';
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';

        config(["database.connections.{$connectionName}" => $connection]);
        config(['database.default' => $connectionName]);
        DB::setDefaultConnection($connectionName);
    }

    protected function tearDown(): void
    {
        config(['database.default' => $this->originalDefaultConnection]);
        DB::setDefaultConnection($this->originalDefaultConnection);

        try {
            parent::tearDown();
        } finally {
            unset(RefreshDatabaseState::$inMemoryConnections['migration_compatibility_sqlite']);
            RefreshDatabaseState::$migrated = false;
        }
    }

    public function test_initial_migration_creates_only_the_historical_baseline(): void
    {
        $connectionName = 'migration_baseline_test';
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config(["database.connections.{$connectionName}" => $connection]);

        try {
            $exitCode = Artisan::call('migrate:fresh', [
                '--database' => $connectionName,
                '--path' => array_map(
                    static fn (string $path): string => 'database'.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.basename($path),
                    glob(database_path('migrations/2026_09_08_*.php'))
                ),
                '--force' => true,
            ]);

            $this->assertSame(0, $exitCode, Artisan::output());

            $schema = Schema::connection($connectionName);
            $this->assertTrue($schema->hasTable('roles'));
            $this->assertTrue($schema->hasTable('personas_autorizadas'));
            $this->assertFalse($schema->hasTable('unidades_medida'));
            $this->assertFalse($schema->hasTable('fichas_pacientes'));
            $this->assertFalse($schema->hasView('vw_stock_producto_ubicacion'));
            $this->assertFalse($schema->hasColumn('lotes', 'estado'));
            $this->assertFalse($schema->hasColumn('alertas', 'resuelta_at'));
            $this->assertFalse($schema->hasColumn('categorias_producto', 'activo'));
            $this->assertTrue($schema->hasColumn('preparacion_unidosis_detalle', 'dosis'));
            $this->assertTrue($schema->hasColumn('profesionales_salud', 'registro_profesional'));
        } finally {
            DB::purge($connectionName);
        }
    }

    public function test_fresh_migrations_create_the_pharmacy_schema_without_sql_imports(): void
    {
        foreach ([
            'alertas',
            'auditoria',
            'entregas',
            'entrega_detalle',
            'fichas_pacientes',
            'historial_alertas',
            'inventario',
            'kardex_inventario',
            'lotes',
            'notificaciones',
            'pacientes',
            'personal_salud',
            'personas_autorizadas',
            'presentaciones_producto',
            'productos',
            'productos_nombres_comerciales',
            'receta_detalle',
            'recetas',
            'remesas',
            'solicitudes_ajuste_inventario',
            'solicitudes_ajuste_grupos',
            'tratamientos',
            'unidades_medida',
            'usuarios',
        ] as $table) {
            $this->assertTrue(Schema::hasTable($table), "Missing migrated table: {$table}");
        }

        $this->assertTrue(Schema::hasView('vw_stock_producto_ubicacion'));
        $this->assertFalse(Schema::hasTable('profesionales_salud'));
        $this->assertFalse(Schema::hasTable('receta_validaciones'));
        $this->assertFalse(Schema::hasColumn('recetas', 'validacion_estado'));
        $this->assertTrue(Schema::hasColumn('recetas', 'creado_por_rut'));
        $this->assertDatabaseMissing('permissions', ['slug' => 'recipes.validation.manage']);
        $this->assertTrue(Schema::hasColumn('personal_salud', 'usuario_rut'));
        $this->assertFalse(Schema::hasColumn('productos', 'presentaciones_comerciales'));
        $this->assertTrue(Schema::hasTable('permissions'));
        $this->assertTrue(Schema::hasColumn('solicitudes_ajuste_inventario', 'grupo_ajuste_id'));
        $this->assertDatabaseHas('roles', ['slug' => 'admin_sede', 'nombre' => 'Administrador']);
        $this->assertDatabaseHas('roles', ['slug' => 'gerencia', 'nombre' => 'Gerencia']);
        $this->assertDatabaseMissing('categorias_producto', ['nombre' => 'Medicamentos']);
        $this->assertDatabaseCount('formas_farmaceuticas', 0);
        $this->assertDatabaseCount('unidades_medida', 0);
    }

    public function test_treatment_unidosis_alert_integrity_migration_is_reversible(): void
    {
        $migration = require database_path('migrations/2027_01_03_000001_harden_treatment_unidosis_alert_integrity.php');

        $migration->down();
        $this->assertFalse(Schema::hasTable('modulos_permisos'));
        $this->assertTrue(Schema::hasColumn('permissions', 'module_name'));
        $this->assertTrue(Schema::hasColumn('tratamientos', 'ingreso_id'));

        $migration->up();
        $this->assertTrue(Schema::hasTable('modulos_permisos'));
        $this->assertFalse(Schema::hasColumn('permissions', 'module_name'));
        $this->assertTrue(Schema::hasIndex('tratamiento_indicaciones', 'tratamiento_indicaciones_treatment_order_unique'));
        $this->assertTrue(Schema::hasIndex('cuotas_paciente', 'cuotas_affiliation_product_period_unique'));
        $this->assertTrue(Schema::hasIndex('recetas', 'recetas_treatment_id_unique'));
        $this->assertFalse(Schema::hasColumn('preparacion_unidosis_detalle', 'receta_id'));
    }

    public function test_auth_session_version_migration_can_be_reapplied_before_any_session_is_revoked(): void
    {
        $migration = require database_path('migrations/2026_12_31_000005_add_auth_session_version.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('usuarios', 'auth_session_version'));

        $migration->up();
        $this->assertTrue(Schema::hasColumn('usuarios', 'auth_session_version'));
    }

    public function test_auth_session_version_migration_refuses_to_drop_revocation_history(): void
    {
        $personaId = DB::table('personas')->insertGetId([
            'rut' => '100000001',
            'nombres' => 'Sesión',
            'apellido_paterno' => 'Revocada',
            'apellido_materno' => 'Prueba',
        ]);
        DB::table('usuarios')->insert([
            'rut' => '100000001',
            'persona_id' => $personaId,
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'password_hash' => 'hash',
            'activo' => true,
            'auth_session_version' => 1,
        ]);
        $migration = require database_path('migrations/2026_12_31_000005_add_auth_session_version.php');

        $this->expectException(\RuntimeException::class);
        $migration->down();
    }

    public function test_person_identity_uses_numeric_primary_key_with_unique_business_rut(): void
    {
        $personPrimaryKey = collect(Schema::getIndexes('personas'))->first(
            static fn (array $index): bool => ($index['primary'] ?? false)
        );
        $rutUnique = collect(Schema::getIndexes('personas'))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['rut']
        );

        $this->assertSame(['persona_id'], $personPrimaryKey['columns'] ?? []);
        $this->assertTrue($rutUnique);
        $this->assertTrue(Schema::hasColumn('pacientes', 'persona_id'));
        $this->assertTrue(collect(Schema::getIndexes('pacientes'))->contains(
            static fn (array $index): bool => ($index['unique'] ?? false)
                && ($index['columns'] ?? []) === ['persona_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'pacientes',
            ['persona_id'],
            'personas',
            ['persona_id']
        ));
        foreach (['usuarios', 'pacientes', 'personal_salud', 'personas_autorizadas'] as $profile) {
            $personaIdColumn = collect(Schema::getColumns($profile))->first(
                static fn (array $column): bool => $column['name'] === 'persona_id'
            );
            $this->assertNotNull($personaIdColumn);
            $this->assertFalse($personaIdColumn['nullable']);
            $this->assertTrue($this->hasForeignKey(
                $profile,
                ['rut', 'persona_id'],
                'personas',
                ['rut', 'persona_id']
            ));
        }
        $this->assertTrue($this->hasForeignKey(
            'personal_salud',
            ['usuario_rut', 'persona_id'],
            'usuarios',
            ['rut', 'persona_id']
        ));
        $authorizationPersonaIndex = collect(Schema::getIndexes('personas_autorizadas'))->first(
            static fn (array $index): bool => ($index['columns'] ?? []) === ['persona_id']
        );
        $this->assertNotNull($authorizationPersonaIndex);
        $this->assertFalse($authorizationPersonaIndex['unique'] ?? false);
        $this->assertTrue(Schema::hasColumn('person_contact_claims', 'persona_id'));
        $this->assertFalse(Schema::hasColumn('person_contact_claims', 'rut'));
    }

    public function test_patient_and_staff_profiles_use_persona_ids_as_primary_keys_with_rut_compatibility(): void
    {
        $patientRut = '100000001';
        $staffRut = '100000002';
        $patientPersonaId = $this->createPersonIdentity($patientRut);
        $staffPersonaId = $this->createPersonIdentity($staffRut);

        DB::table('pacientes')->insert([
            'rut' => $patientRut,
            'persona_id' => $patientPersonaId,
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'activo' => true,
        ]);
        DB::table('personal_salud')->insert([
            'rut' => $staffRut,
            'persona_id' => $staffPersonaId,
            'tipo_profesional' => 'Médico',
        ]);

        $migration = require database_path('migrations/2026_12_31_000006_transition_patients_and_staff_to_person_id.php');
        $migration->up();

        foreach (['pacientes', 'personal_salud'] as $table) {
            $indexes = collect(Schema::getIndexes($table));
            $primaryKey = $indexes->first(static fn (array $index): bool => $index['primary'] ?? false);

            $this->assertSame(['persona_id'], $primaryKey['columns'] ?? []);
            $this->assertTrue($indexes->contains(
                static fn (array $index): bool => ($index['unique'] ?? false)
                    && ! ($index['primary'] ?? false)
                    && ($index['columns'] ?? []) === ['rut']
            ));
            $this->assertFalse($indexes->contains(
                static fn (array $index): bool => ($index['unique'] ?? false)
                    && ! ($index['primary'] ?? false)
                    && ($index['columns'] ?? []) === ['persona_id']
            ));
        }

        $this->assertDatabaseHas('pacientes', ['rut' => $patientRut, 'persona_id' => $patientPersonaId]);
        $this->assertDatabaseHas('personal_salud', ['rut' => $staffRut, 'persona_id' => $staffPersonaId]);
        $this->assertSame($patientPersonaId, \App\Models\Paciente::query()->findOrFail($patientPersonaId)->getKey());
        $this->assertSame($staffPersonaId, \App\Models\PersonalSalud::query()->findOrFail($staffPersonaId)->getKey());
        $this->assertTrue($this->hasForeignKey(
            'fichas_pacientes',
            ['paciente_rut'],
            'pacientes',
            ['rut']
        ));

        $migration->down();

        foreach (['pacientes', 'personal_salud'] as $table) {
            $primaryKey = collect(Schema::getIndexes($table))->first(
                static fn (array $index): bool => $index['primary'] ?? false
            );
            $this->assertSame(['rut'], $primaryKey['columns'] ?? [], $table);
            $this->assertTrue(collect(Schema::getIndexes($table))->contains(
                static fn (array $index): bool => ($index['unique'] ?? false)
                    && ($index['columns'] ?? []) === ['persona_id']
            ));
        }

        $migration->up();
        $this->assertSame(['persona_id'], collect(Schema::getIndexes('pacientes'))->first(
            static fn (array $index): bool => $index['primary'] ?? false
        )['columns']);
    }

    public function test_person_numeric_identity_migration_can_be_reversed_and_reapplied_on_sqlite(): void
    {
        $rut = '100000001';
        DB::table('personas')->insert([
            'rut' => $rut,
            'nombres' => 'Identidad',
            'apellido_paterno' => 'Reversible',
            'apellido_materno' => 'Prueba',
            'telefono' => null,
        ]);
        DB::table('pacientes')->insert([
            'rut' => $rut,
            'persona_id' => DB::table('personas')->where('rut', $rut)->value('persona_id'),
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'activo' => true,
        ]);

        $pharmaceuticalMigration = require database_path('migrations/2026_12_31_000004_enforce_product_pharmaceutical_foreign_keys.php');
        $profileMigration = require database_path('migrations/2026_12_31_000003_enforce_profile_person_identity.php');
        $lotMigration = require database_path('migrations/2026_12_31_000002_enforce_lot_product_consistency.php');
        $productNormalizationMigration = require database_path('migrations/2027_01_01_000002_normalize_delivery_and_controlled_product.php');
        $profileKeyMigration = require database_path('migrations/2026_12_31_000006_transition_patients_and_staff_to_person_id.php');
        $profileKeyMigration->down();
        $pharmaceuticalMigration->down();
        $profileMigration->down();
        $productNormalizationMigration->down();
        $lotMigration->down();
        $migration = require database_path('migrations/2026_12_31_000001_transition_personas_to_numeric_primary_key.php');
        $migration->down();

        $this->assertSame(['rut'], collect(Schema::getIndexes('personas'))->first(
            static fn (array $index): bool => ($index['primary'] ?? false)
        )['columns']);
        $this->assertFalse(Schema::hasColumn('pacientes', 'persona_id'));

        $migration->up();
        $lotMigration->up();
        $productNormalizationMigration->up();
        $profileMigration->up();
        $pharmaceuticalMigration->up();
        $profileKeyMigration->up();

        $this->assertDatabaseHas('personas', ['rut' => $rut]);
        $this->assertDatabaseHas('pacientes', ['rut' => $rut]);
        $this->assertSame(['persona_id'], collect(Schema::getIndexes('personas'))->first(
            static fn (array $index): bool => ($index['primary'] ?? false)
        )['columns']);
    }

    public function test_person_profile_backfill_processes_multiple_chunks_without_skipping_rows(): void
    {
        for ($index = 1; $index <= 260; $index++) {
            $rut = '91'.str_pad((string) $index, 9, '0', STR_PAD_LEFT);
            $personaId = DB::table('personas')->insertGetId([
                'rut' => $rut,
                'nombres' => 'Persona',
                'apellido_paterno' => 'Lote',
                'apellido_materno' => 'Prueba',
            ]);
            DB::table('pacientes')->insert([
                'rut' => $rut,
                'persona_id' => $personaId,
                'public_id' => (string) \Illuminate\Support\Str::uuid(),
                'activo' => true,
            ]);
        }

        $profileKeyMigration = require database_path('migrations/2026_12_31_000006_transition_patients_and_staff_to_person_id.php');
        $profileKeyMigration->down();
        $profileMigration = require database_path('migrations/2026_12_31_000003_enforce_profile_person_identity.php');
        $profileMigration->down();
        DB::table('pacientes')->update(['persona_id' => null]);
        $migration = require database_path('migrations/2026_12_31_000001_transition_personas_to_numeric_primary_key.php');
        $migration->up();
        $profileMigration->up();
        $profileKeyMigration->up();

        $this->assertSame(260, DB::table('pacientes')->whereNotNull('persona_id')->count());
        $this->assertSame(0, DB::table('pacientes')->whereNull('persona_id')->count());
        $this->assertSame(260, DB::table('pacientes')
            ->join('personas', 'personas.persona_id', '=', 'pacientes.persona_id')
            ->count());
    }

    public function test_profile_identity_constraints_reject_mismatched_people_and_accounts(): void
    {
        $this->createPersonIdentity('100000001');
        $personB = $this->createPersonIdentity('100000002');

        try {
            DB::table('pacientes')->insert([
                'rut' => '100000001',
                'persona_id' => $personB,
                'public_id' => (string) \Illuminate\Support\Str::uuid(),
                'activo' => true,
            ]);
            $this->fail('A patient profile must reference the person with the same RUT.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('pacientes', ['rut' => '100000001']);
        }

        DB::table('usuarios')->insert([
            'rut' => '100000002',
            'persona_id' => $personB,
            'password_hash' => 'test-only',
        ]);
        DB::table('personas')->insert([
            'rut' => '100000003',
            'nombres' => 'Profesional',
            'apellido_paterno' => 'Prueba',
            'apellido_materno' => 'Identidad',
        ]);
        $personC = (int) DB::table('personas')->where('rut', '100000003')->value('persona_id');

        $this->expectException(QueryException::class);
        DB::table('personal_salud')->insert([
            'rut' => '100000003',
            'persona_id' => $personC,
            'tipo_profesional' => 'Médico',
            'usuario_rut' => '100000002',
        ]);
    }

    public function test_pharmaceutical_catalog_foreign_keys_reject_unknown_reference_ids(): void
    {
        $categoryId = DB::table('categorias_producto')->insertGetId(['nombre' => 'Catálogo FK']);

        $this->expectException(QueryException::class);
        DB::table('productos')->insert([
            'numero_serie' => 'CATALOGO-FK-INVALIDO',
            'nombre' => 'Producto con forma inválida',
            'categoria_id' => $categoryId,
            'forma_farmaceutica_id' => 999999,
        ]);
    }

    public function test_domain_integrity_migration_adds_candidate_and_cross_record_foreign_keys(): void
    {
        $this->assertFalse(Schema::hasColumn('entrega_detalle', 'producto_id'));
        $this->assertFalse(Schema::hasColumn('movimientos_controlados', 'producto_id'));
        $this->assertTrue($this->hasForeignKey(
            'entrega_detalle',
            ['lote_id'],
            'lotes',
            ['lote_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'movimientos_controlados',
            ['lote_id'],
            'lotes',
            ['lote_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'productos',
            ['unidad_base_inventario_id'],
            'unidades_medida',
            ['unidad_medida_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'documentos_remesa',
            ['remesa_id'],
            'remesas',
            ['remesa_id']
        ));
        $this->assertTrue($this->hasForeignKey(
            'recetas',
            ['ficha_id', 'paciente_rut'],
            'fichas_pacientes',
            ['ficha_id', 'paciente_rut']
        ));
        $this->assertTrue($this->hasForeignKey(
            'entregas',
            ['persona_autorizada_id', 'paciente_rut'],
            'personas_autorizadas',
            ['persona_autorizada_id', 'paciente_rut']
        ));
        $this->assertFalse(Schema::hasColumn('resoluciones_recepcion', 'remesa_id'));
        $this->assertTrue($this->hasForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id'],
            'remesa_detalle',
            ['remesa_detalle_id']
        ));
        $this->assertFalse($this->hasForeignKey(
            'resoluciones_recepcion',
            ['remesa_detalle_id', 'remesa_id'],
            'remesa_detalle',
            ['remesa_detalle_id', 'remesa_id']
        ));
        $this->assertFalse(Schema::hasIndex('remesa_detalle', 'remesa_detail_parent_unique'));
        $this->assertTrue($this->hasForeignKey(
            'solicitudes_ajuste_inventario',
            ['grupo_ajuste_id', 'sede_id'],
            'solicitudes_ajuste_grupos',
            ['grupo_ajuste_id', 'sede_id']
        ));
        foreach ([
            'estado',
            'usuario_solicita_rut',
            'solicitante_es_qf',
            'usuario_autoriza_rut',
            'motivo_resolucion',
            'fecha_solicitud',
            'fecha_resolucion',
        ] as $column) {
            $this->assertFalse(Schema::hasColumn('solicitudes_ajuste_inventario', $column));
        }
    }

    public function test_controlled_ledger_history_derives_its_product_from_the_lot(): void
    {
        $this->assertFalse(Schema::hasColumn('movimientos_controlados', 'producto_id'));
        $this->assertTrue(Schema::hasForeignKey('movimientos_controlados', ['lote_id']));
    }

    public function test_schema_normalization_batch_rolls_back_and_reapplies(): void
    {
        $stepsToRollback = DB::table('migrations')
            ->where('migration', '>=', '2026_12_29_000003_normalize_commercial_product_names')
            ->count();

        $this->assertSame(0, Artisan::call('migrate:rollback', [
            '--step' => $stepsToRollback,
            '--force' => true,
        ]), Artisan::output());

        $this->assertTrue(Schema::hasColumn('productos', 'presentaciones_comerciales'));
        $this->assertFalse(Schema::hasTable('productos_nombres_comerciales'));
        $this->assertTrue(Schema::hasColumn('solicitudes_ajuste_inventario', 'estado'));

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
        $this->assertFalse(Schema::hasColumn('productos', 'presentaciones_comerciales'));
        $this->assertTrue(Schema::hasTable('productos_nombres_comerciales'));
        $this->assertFalse(Schema::hasColumn('solicitudes_ajuste_inventario', 'estado'));
    }

    public function test_migrations_are_a_noop_when_the_latest_schema_is_already_recorded(): void
    {
        $migrationCount = DB::table('migrations')->count();

        $exitCode = Artisan::call('migrate', ['--force' => true]);

        $this->assertSame(0, $exitCode, Artisan::output());
        $this->assertSame($migrationCount, DB::table('migrations')->count());
        $this->assertTrue(Schema::hasTable('personas_autorizadas'));
        $this->assertTrue(Schema::hasColumn('entregas', 'paciente_nombre_snapshot'));
        $this->assertTrue(Schema::hasTable('jobs'));
    }

    public function test_permission_migration_repairs_a_pivot_table_left_without_foreign_keys(): void
    {
        Schema::drop('permission_role');
        Schema::create('permission_role', function (Blueprint $table): void {
            $table->bigInteger('rol_id');
            $table->unsignedBigInteger('permission_id');
            $table->primary(['rol_id', 'permission_id']);
        });

        $migration = require database_path('migrations/2026_11_29_000001_rename_professionals_and_link_users.php');
        $migration->up();

        $foreignKeys = DB::select("PRAGMA foreign_key_list('permission_role')");
        $this->assertCount(2, $foreignKeys);
        $this->assertEqualsCanonicalizing(['roles', 'permissions'], array_column($foreignKeys, 'table'));
    }

    public function test_legacy_staff_records_survive_the_table_rename(): void
    {
        $connectionName = 'staff_rename_test';
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config(["database.connections.{$connectionName}" => $connection]);

        try {
            $baselinePath = array_map(
                static fn (string $path): string => 'database'.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.basename($path),
                glob(database_path('migrations/2026_09_08_*.php'))
            );
            $this->assertSame(0, Artisan::call('migrate:fresh', [
                '--database' => $connectionName,
                '--path' => $baselinePath,
                '--force' => true,
            ]), Artisan::output());

            Schema::connection($connectionName)->table('profesionales_salud', function (Blueprint $table): void {
                $table->date('fecha_nacimiento')->nullable();
            });
            DB::connection($connectionName)->table('profesionales_salud')->insert([
                'rut' => '123456785',
                'nombre' => 'Camila',
                'apellidoPaterno' => 'Fuentes',
                'apellidoMaterno' => 'Soto',
                'fecha_nacimiento' => '1990-01-01',
                'tipo_profesional' => 'Médico Cirujano',
            ]);

            $this->assertSame(0, Artisan::call('migrate', [
                '--database' => $connectionName,
                '--force' => true,
            ]), Artisan::output());

            $this->assertDatabaseHas('personas', ['rut' => '123456785', 'nombres' => 'Camila'], $connectionName);
            $this->assertFalse(Schema::connection($connectionName)->hasTable('profesionales_salud'));
        } finally {
            DB::purge($connectionName);
        }
    }

    public function test_legacy_staff_rows_merge_when_an_imported_schema_already_has_the_new_table(): void
    {
        $connectionName = 'staff_merge_test';
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config(["database.connections.{$connectionName}" => $connection]);

        try {
            $baselinePath = array_map(
                static fn (string $path): string => 'database'.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.basename($path),
                glob(database_path('migrations/2026_09_08_*.php'))
            );
            $this->assertSame(0, Artisan::call('migrate:fresh', [
                '--database' => $connectionName,
                '--path' => $baselinePath,
                '--force' => true,
            ]), Artisan::output());

            Schema::connection($connectionName)->create('personal_salud', function (Blueprint $table): void {
                $table->string('rut', 12)->primary();
                $table->string('nombre', 50)->nullable();
                $table->string('apellidoPaterno', 50);
                $table->string('apellidoMaterno', 50);
                $table->date('fecha_nacimiento')->nullable();
                $table->string('tipo_profesional', 50);
                $table->boolean('activo')->default(true);
            });
            Schema::connection($connectionName)->table('profesionales_salud', function (Blueprint $table): void {
                $table->date('fecha_nacimiento')->nullable();
            });
            DB::connection($connectionName)->table('personal_salud')->insert([
                'rut' => '111111111',
                'nombre' => 'Imported',
                'apellidoPaterno' => 'Staff',
                'apellidoMaterno' => 'Member',
                'fecha_nacimiento' => '1985-01-01',
                'tipo_profesional' => 'Médico Cirujano',
            ]);
            DB::connection($connectionName)->table('profesionales_salud')->insert([
                'rut' => '222222222',
                'nombre' => 'Legacy',
                'apellidoPaterno' => 'Staff',
                'apellidoMaterno' => 'Member',
                'fecha_nacimiento' => '1985-01-01',
                'tipo_profesional' => 'Enfermera',
            ]);

            $this->assertSame(0, Artisan::call('migrate', [
                '--database' => $connectionName,
                '--force' => true,
            ]), Artisan::output());

            $this->assertDatabaseHas('personal_salud', ['rut' => '111111111'], $connectionName);
            $this->assertDatabaseHas('personal_salud', ['rut' => '222222222'], $connectionName);
            $this->assertDatabaseHas('personas', ['rut' => '111111111', 'nombres' => 'Imported'], $connectionName);
            $this->assertDatabaseHas('personas', ['rut' => '222222222', 'nombres' => 'Legacy'], $connectionName);
            $this->assertFalse(Schema::connection($connectionName)->hasTable('profesionales_salud'));
            $recipeForeignKeys = DB::connection($connectionName)->select("PRAGMA foreign_key_list('recetas')");
            $this->assertTrue(collect($recipeForeignKeys)->contains(
                static fn (object $foreignKey): bool => $foreignKey->table === 'personal_salud'
            ));
        } finally {
            DB::purge($connectionName);
        }
    }

    public function test_authorized_people_without_birthdates_survive_identity_migration(): void
    {
        $connectionName = 'authorized_identity_test';
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config(["database.connections.{$connectionName}" => $connection]);

        try {
            $baselinePath = array_map(
                static fn (string $path): string => 'database'.DIRECTORY_SEPARATOR.'migrations'.DIRECTORY_SEPARATOR.basename($path),
                glob(database_path('migrations/2026_09_08_*.php'))
            );
            $this->assertSame(0, Artisan::call('migrate:fresh', [
                '--database' => $connectionName,
                '--path' => $baselinePath,
                '--force' => true,
            ]), Artisan::output());

            DB::connection($connectionName)->table('pacientes')->insert([
                'rut' => '123456785',
                'nombre' => 'Paciente',
                'apellidoPaterno' => 'De Prueba',
                'apellidoMaterno' => 'Uno',
            ]);
            DB::connection($connectionName)->table('personas_autorizadas')->insert([
                'paciente_rut' => '123456785',
                'rut' => '111111111',
                'nombre' => 'Persona',
                'apellidoPaterno' => 'Autorizada',
                'apellidoMaterno' => 'Sin Fecha',
                'vinculo' => 'Familiar',
            ]);

            $this->assertSame(0, Artisan::call('migrate', [
                '--database' => $connectionName,
                '--force' => true,
            ]), Artisan::output());

            $this->assertDatabaseHas('personas', [
                'rut' => '111111111',
                'nombres' => 'Persona',
                'fecha_nacimiento' => null,
            ], $connectionName);
            $this->assertFalse(Schema::connection($connectionName)->hasColumn('personas_autorizadas', 'nombre'));
            $this->assertDatabaseHas('personas_autorizadas', [
                'rut' => '111111111',
                'vinculo' => 'Familiar',
            ], $connectionName);
        } finally {
            DB::purge($connectionName);
        }
    }

    private function hasForeignKey(string $table, array $columns, string $referencedTable, array $referencedColumns): bool
    {
        $foreignKeys = collect(DB::select("PRAGMA foreign_key_list('{$table}')"))
            ->groupBy('id');

        return $foreignKeys->contains(function ($parts) use ($columns, $referencedTable, $referencedColumns): bool {
            $parts = $parts->sortBy('seq')->values();

            return $parts->first()->table === $referencedTable
                && $parts->pluck('from')->all() === $columns
                && $parts->pluck('to')->all() === $referencedColumns;
        });
    }

    private function createPersonIdentity(string $rut): int
    {
        return (int) DB::table('personas')->insertGetId([
            'rut' => $rut,
            'nombres' => 'Persona',
            'apellido_paterno' => 'Prueba',
            'apellido_materno' => 'Identidad',
        ]);
    }
}
