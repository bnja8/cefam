<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class ClinicalEpisodeNormalizationMigrationTest extends TestCase
{
    private string $originalDefaultConnection;

    private string $connectionName = 'clinical_episode_normalization_sqlite';

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = config('database.default');
        $connection = config('database.connections.sqlite');
        $connection['database'] = ':memory:';
        config(["database.connections.{$this->connectionName}" => $connection]);
        config(['database.default' => $this->connectionName]);
        DB::setDefaultConnection($this->connectionName);
        DB::purge($this->connectionName);
        DB::connection()->statement('PRAGMA foreign_keys = ON');
    }

    protected function tearDown(): void
    {
        foreach ([
            'entregas',
            'recetas',
            'consultas_medicas',
            'antecedentes_pacientes',
            'evaluaciones_iniciales',
            'tratamientos',
            'ingresos_pacientes',
            'pacientes',
            'sedes',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        DB::purge($this->connectionName);
        config(['database.default' => $this->originalDefaultConnection]);
        DB::setDefaultConnection($this->originalDefaultConnection);

        parent::tearDown();
    }

    public function test_normalization_is_reversible_and_preserves_clinical_links_and_sos_deliveries(): void
    {
        $this->createLegacySchema();
        $this->seedClinicalHistory();
        $migration = require database_path('migrations/2027_01_01_000001_normalize_clinical_episode_links.php');

        $migration->up();

        $this->assertFalse(Schema::hasColumn('antecedentes_pacientes', 'paciente_rut'));
        $this->assertFalse(Schema::hasColumn('antecedentes_pacientes', 'sede_id'));
        $this->assertFalse(Schema::hasColumn('consultas_medicas', 'sede_id'));
        $this->assertTrue(Schema::hasColumn('consultas_medicas', 'sede_derivacion_id'));
        $this->assertDatabaseHas('antecedentes_pacientes', ['antecedente_id' => 301, 'ingreso_id' => 101]);
        $this->assertDatabaseHas('consultas_medicas', [
            'consulta_id' => 201,
            'ingreso_id' => 101,
            'sede_derivacion_id' => 2,
        ]);
        $this->assertDatabaseHas('recetas', [
            'receta_id' => 401,
            'ingreso_id' => 101,
            'consulta_id' => 201,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
        ]);
        $this->assertDatabaseHas('entregas', [
            'entrega_id' => 501,
            'receta_id' => 401,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
            'es_sos' => true,
        ]);

        $derivedBackground = DB::table('antecedentes_pacientes')
            ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'antecedentes_pacientes.ingreso_id')
            ->where('antecedentes_pacientes.antecedente_id', 301)
            ->first(['ingresos_pacientes.paciente_rut', 'ingresos_pacientes.sede_id']);
        $this->assertSame('PATIENT-A', $derivedBackground->paciente_rut);
        $this->assertSame(1, (int) $derivedBackground->sede_id);
        $derivedConsultationSite = DB::table('consultas_medicas')
            ->join('ingresos_pacientes', 'ingresos_pacientes.ingreso_id', '=', 'consultas_medicas.ingreso_id')
            ->where('consultas_medicas.consulta_id', 201)
            ->value('ingresos_pacientes.sede_id');
        $this->assertSame(1, (int) $derivedConsultationSite);

        $this->assertForeignKeyExists(
            'recetas',
            ['ingreso_id', 'consulta_id'],
            'consultas_medicas',
            ['ingreso_id', 'consulta_id']
        );
        $this->assertForeignKeyExists(
            'recetas',
            ['ingreso_id', 'paciente_rut', 'sede_id'],
            'ingresos_pacientes',
            ['ingreso_id', 'paciente_rut', 'sede_id']
        );

        try {
            DB::table('recetas')->insert([
                'receta_id' => 402,
                'paciente_rut' => 'PATIENT-B',
                'sede_id' => 2,
                'ingreso_id' => 101,
                'consulta_id' => 202,
            ]);
            $this->fail('La receta no debe cruzar paciente, sede ni consulta entre ingresos.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseMissing('recetas', ['receta_id' => 402]);
        }

        try {
            DB::table('ingresos_pacientes')->where('ingreso_id', 101)->update(['sede_id' => 2]);
            $this->fail('Un ingreso con historia clínica no debe poder reasignarse de sede.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('ingresos_pacientes', [
                'ingreso_id' => 101,
                'paciente_rut' => 'PATIENT-A',
                'sede_id' => 1,
            ]);
        }
        try {
            DB::table('ingresos_pacientes')->where('ingreso_id', 101)->update(['paciente_rut' => 'PATIENT-B']);
            $this->fail('Un ingreso con historia clínica no debe poder reasignarse a otro paciente.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('ingresos_pacientes', [
                'ingreso_id' => 101,
                'paciente_rut' => 'PATIENT-A',
                'sede_id' => 1,
            ]);
        }

        try {
            DB::table('consultas_medicas')->where('consulta_id', 201)->update(['ingreso_id' => 102]);
            $this->fail('Una consulta no debe poder reasignarse a otro ingreso.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('consultas_medicas', ['consulta_id' => 201, 'ingreso_id' => 101]);
        }

        try {
            DB::table('recetas')->where('receta_id', 401)->update(['sede_id' => 2]);
            $this->fail('El contexto de una receta vinculada a un ingreso no debe poder reasignarse.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('recetas', ['receta_id' => 401, 'sede_id' => 1]);
        }
        try {
            DB::table('recetas')->where('receta_id', 401)->update(['ingreso_id' => 102]);
            $this->fail('Una receta vinculada a un ingreso no debe poder reasignarse.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('recetas', ['receta_id' => 401, 'ingreso_id' => 101]);
        }

        $migration->down();

        $this->assertTrue(Schema::hasColumns('antecedentes_pacientes', ['paciente_rut', 'sede_id']));
        $this->assertTrue(Schema::hasColumn('consultas_medicas', 'sede_id'));
        $this->assertDatabaseHas('antecedentes_pacientes', [
            'antecedente_id' => 301,
            'ingreso_id' => 101,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
        ]);
        $this->assertDatabaseHas('consultas_medicas', [
            'consulta_id' => 201,
            'ingreso_id' => 101,
            'sede_id' => 1,
            'sede_derivacion_id' => 2,
        ]);
        $this->assertDatabaseHas('entregas', ['entrega_id' => 501, 'es_sos' => true]);

        $migration->up();
        $this->assertFalse(Schema::hasColumn('antecedentes_pacientes', 'paciente_rut'));
        $this->assertFalse(Schema::hasColumn('consultas_medicas', 'sede_id'));
        $this->assertDatabaseHas('recetas', ['receta_id' => 401, 'consulta_id' => 201]);
        $this->assertDatabaseHas('entregas', ['entrega_id' => 501, 'es_sos' => true]);
    }

    public function test_inconsistent_copied_identity_is_rejected_before_schema_changes(): void
    {
        $this->createLegacySchema(false);
        DB::table('ingresos_pacientes')->insert([
            'ingreso_id' => 101,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
        ]);
        DB::table('antecedentes_pacientes')->insert([
            'antecedente_id' => 301,
            'paciente_rut' => 'PATIENT-B',
            'ingreso_id' => 101,
            'sede_id' => 2,
        ]);

        $migration = require database_path('migrations/2027_01_01_000001_normalize_clinical_episode_links.php');

        try {
            $migration->up();
            $this->fail('La migración debe rechazar las copias incompatibles antes de eliminarlas.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('incompatibles', $exception->getMessage());
        }

        $this->assertTrue(Schema::hasColumn('antecedentes_pacientes', 'paciente_rut'));
        $this->assertTrue(Schema::hasColumn('consultas_medicas', 'sede_id'));
        $this->assertDatabaseHas('antecedentes_pacientes', [
            'antecedente_id' => 301,
            'paciente_rut' => 'PATIENT-B',
            'sede_id' => 2,
        ]);
    }

    public function test_recipe_context_checks_reject_partial_episode_links_and_preserve_optional_flows(): void
    {
        $this->createLegacySchema();
        $this->seedClinicalHistory();
        $clinicalMigration = require database_path('migrations/2027_01_01_000001_normalize_clinical_episode_links.php');
        $clinicalMigration->up();

        $contextMigration = require database_path('migrations/2027_01_02_000001_enforce_recipe_context_checks.php');
        $contextMigration->up();

        DB::table('recetas')->insert([
            'receta_id' => 402,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => null,
            'ingreso_id' => null,
            'consulta_id' => null,
        ]);
        DB::table('recetas')->insert([
            'receta_id' => 403,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
            'ingreso_id' => 101,
            'consulta_id' => null,
        ]);
        DB::table('recetas')->insert([
            'receta_id' => 404,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
            'ingreso_id' => 101,
            'consulta_id' => 201,
        ]);

        foreach ([
            ['receta_id' => 405, 'ingreso_id' => null, 'consulta_id' => 201, 'sede_id' => 1],
            ['receta_id' => 406, 'ingreso_id' => 101, 'consulta_id' => null, 'sede_id' => null],
            ['receta_id' => 407, 'ingreso_id' => 999, 'consulta_id' => null, 'sede_id' => 1],
            ['receta_id' => 408, 'ingreso_id' => 101, 'consulta_id' => 999, 'sede_id' => 1],
            ['receta_id' => 409, 'paciente_rut' => 'PATIENT-B', 'ingreso_id' => 102, 'consulta_id' => 201, 'sede_id' => 2],
            ['receta_id' => 410, 'paciente_rut' => 'PATIENT-B', 'ingreso_id' => 101, 'consulta_id' => null, 'sede_id' => 1],
            ['receta_id' => 411, 'ingreso_id' => 101, 'consulta_id' => null, 'sede_id' => 2],
        ] as $invalid) {
            try {
                DB::table('recetas')->insert([
                    'paciente_rut' => 'PATIENT-A',
                    ...$invalid,
                ]);
                $this->fail("La receta {$invalid['receta_id']} debe ser rechazada por la base de datos.");
            } catch (\Illuminate\Database\QueryException) {
                $this->assertDatabaseMissing('recetas', ['receta_id' => $invalid['receta_id']]);
            }
        }

        try {
            DB::table('recetas')->where('receta_id', 402)->update([
                'consulta_id' => 201,
                'ingreso_id' => null,
            ]);
            $this->fail('Una actualización SQL no debe crear una receta con consulta y sin ingreso.');
        } catch (\Illuminate\Database\QueryException) {
            $this->assertDatabaseHas('recetas', [
                'receta_id' => 402,
                'consulta_id' => null,
                'ingreso_id' => null,
            ]);
        }

        $contextMigration->down();
        $contextMigration->up();
        $this->assertDatabaseHas('recetas', ['receta_id' => 404, 'consulta_id' => 201, 'ingreso_id' => 101]);
    }

    private function createLegacySchema(bool $constraints = true): void
    {
        Schema::create('sedes', function (Blueprint $table): void {
            $table->bigInteger('sede_id')->primary();
        });
        Schema::create('pacientes', function (Blueprint $table): void {
            $table->string('rut', 12)->primary();
        });
        Schema::create('ingresos_pacientes', function (Blueprint $table) use ($constraints): void {
            $table->bigInteger('ingreso_id')->primary();
            $table->string('paciente_rut', 12);
            $table->bigInteger('sede_id');
            $table->unique(['ingreso_id', 'paciente_rut', 'sede_id'], 'intake_patient_site_unique');
            $table->unique(['ingreso_id', 'sede_id'], 'intake_site_unique');
            if ($constraints) {
                $table->foreign('paciente_rut')->references('rut')->on('pacientes');
                $table->foreign('sede_id')->references('sede_id')->on('sedes');
            }
        });
        Schema::create('antecedentes_pacientes', function (Blueprint $table) use ($constraints): void {
            $table->bigInteger('antecedente_id')->primary();
            $table->string('paciente_rut', 12);
            $table->bigInteger('ingreso_id');
            $table->bigInteger('sede_id');
            $table->text('alergias')->nullable();
            $table->text('medicamentos_habituales')->nullable();
            $table->text('enfermedades_cronicas')->nullable();
            $table->text('medicamentos_ges')->nullable();
            $table->json('programas_salud_snapshot')->nullable();
            $table->string('registrado_por_rut', 12)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['paciente_rut', 'antecedente_id'], 'antecedentes_paciente_version_idx');
            if ($constraints) {
                $table->foreign('paciente_rut')->references('rut')->on('pacientes');
                $table->foreign('ingreso_id')->references('ingreso_id')->on('ingresos_pacientes');
                $table->foreign('sede_id')->references('sede_id')->on('sedes');
                $table->foreign(['ingreso_id', 'paciente_rut', 'sede_id'])
                    ->references(['ingreso_id', 'paciente_rut', 'sede_id'])->on('ingresos_pacientes');
            }
        });
        Schema::create('evaluaciones_iniciales', function (Blueprint $table): void {
            $table->bigInteger('evaluacion_id')->primary();
            $table->bigInteger('ingreso_id');
        });
        Schema::create('tratamientos', function (Blueprint $table): void {
            $table->bigInteger('tratamiento_id')->primary();
            $table->bigInteger('ingreso_id')->nullable();
        });
        Schema::create('consultas_medicas', function (Blueprint $table) use ($constraints): void {
            $table->bigInteger('consulta_id')->primary();
            $table->bigInteger('ingreso_id');
            $table->bigInteger('sede_id');
            $table->bigInteger('sede_derivacion_id')->nullable();
            $table->string('estado', 20);
            $table->timestamp('fecha_hora_inicio')->nullable();
            $table->unique(['consulta_id', 'ingreso_id', 'sede_id'], 'consultation_intake_site_unique');
            $table->index(['sede_id', 'estado', 'fecha_hora_inicio'], 'consultas_medicas_sede_state_idx');
            if ($constraints) {
                $table->foreign('ingreso_id')->references('ingreso_id')->on('ingresos_pacientes');
                $table->foreign('sede_id')->references('sede_id')->on('sedes');
                $table->foreign('sede_derivacion_id')->references('sede_id')->on('sedes');
                $table->foreign(['ingreso_id', 'sede_id'])
                    ->references(['ingreso_id', 'sede_id'])->on('ingresos_pacientes');
            }
        });
        Schema::create('recetas', function (Blueprint $table) use ($constraints): void {
            $table->bigInteger('receta_id')->primary();
            $table->string('paciente_rut', 12);
            $table->bigInteger('sede_id')->nullable();
            $table->bigInteger('ingreso_id')->nullable();
            $table->bigInteger('consulta_id')->nullable();
            $table->unique(['receta_id', 'paciente_rut', 'sede_id'], 'prescription_patient_site_unique');
            if ($constraints) {
                $table->foreign('paciente_rut')->references('rut')->on('pacientes');
                $table->foreign('sede_id')->references('sede_id')->on('sedes');
                $table->foreign('ingreso_id')->references('ingreso_id')->on('ingresos_pacientes');
                $table->foreign('consulta_id')->references('consulta_id')->on('consultas_medicas');
                $table->foreign(['ingreso_id', 'paciente_rut', 'sede_id'])
                    ->references(['ingreso_id', 'paciente_rut', 'sede_id'])->on('ingresos_pacientes');
                $table->foreign(['consulta_id', 'ingreso_id', 'sede_id'])
                    ->references(['consulta_id', 'ingreso_id', 'sede_id'])->on('consultas_medicas');
            }
        });
        Schema::create('entregas', function (Blueprint $table) use ($constraints): void {
            $table->bigInteger('entrega_id')->primary();
            $table->bigInteger('receta_id');
            $table->string('paciente_rut', 12);
            $table->bigInteger('sede_id');
            $table->boolean('es_sos')->default(false);
            if ($constraints) {
                $table->foreign(['receta_id', 'paciente_rut', 'sede_id'])
                    ->references(['receta_id', 'paciente_rut', 'sede_id'])->on('recetas');
            }
        });
    }

    private function seedClinicalHistory(): void
    {
        DB::table('sedes')->insert([['sede_id' => 1], ['sede_id' => 2]]);
        DB::table('pacientes')->insert([
            ['rut' => 'PATIENT-A'],
            ['rut' => 'PATIENT-B'],
        ]);
        DB::table('ingresos_pacientes')->insert([
            ['ingreso_id' => 101, 'paciente_rut' => 'PATIENT-A', 'sede_id' => 1],
            ['ingreso_id' => 102, 'paciente_rut' => 'PATIENT-B', 'sede_id' => 2],
        ]);
        DB::table('antecedentes_pacientes')->insert([
            'antecedente_id' => 301,
            'paciente_rut' => 'PATIENT-A',
            'ingreso_id' => 101,
            'sede_id' => 1,
            'alergias' => 'Polen',
        ]);
        DB::table('consultas_medicas')->insert([
            [
                'consulta_id' => 201,
                'ingreso_id' => 101,
                'sede_id' => 1,
                'sede_derivacion_id' => 2,
                'estado' => 'FINALIZADA',
            ],
            [
                'consulta_id' => 202,
                'ingreso_id' => 102,
                'sede_id' => 2,
                'sede_derivacion_id' => null,
                'estado' => 'FINALIZADA',
            ],
        ]);
        DB::table('recetas')->insert([
            'receta_id' => 401,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
            'ingreso_id' => 101,
            'consulta_id' => 201,
        ]);
        DB::table('entregas')->insert([
            'entrega_id' => 501,
            'receta_id' => 401,
            'paciente_rut' => 'PATIENT-A',
            'sede_id' => 1,
            'es_sos' => true,
        ]);
    }

    private function assertForeignKeyExists(
        string $table,
        array $columns,
        string $referencedTable,
        array $referencedColumns
    ): void {
        $foreignKey = collect(Schema::getForeignKeys($table))->first(
            static fn (array $candidate): bool => ($candidate['columns'] ?? []) === $columns
        );

        $this->assertNotNull($foreignKey);
        $this->assertSame($referencedTable, $foreignKey['foreign_table']);
        $this->assertSame($referencedColumns, $foreignKey['foreign_columns']);
    }
}
