<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ProfileIdentityNormalizationMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_identity_is_reconciled_without_removing_domain_or_snapshot_fields_and_can_be_restored(): void
    {
        $this->addLegacyIdentityColumns();

        $patientId = $this->addPerson('100000001');
        DB::table('pacientes')->insert([
            'rut' => '100000001',
            'persona_id' => $patientId,
            'nombre' => 'Ana',
            'apellidoPaterno' => 'Paciente',
            'apellidoMaterno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-02',
            'telefono' => '+56 9 12345678',
            'activo' => true,
            'direccion' => 'Calle de prueba 123',
            'contacto_emergencia_nombre' => 'Contacto de emergencia',
            'contacto_emergencia_telefono' => '+56 9 11112222',
        ]);

        $staffId = $this->addPerson('100000002');
        DB::table('personal_salud')->insert([
            'rut' => '100000002',
            'persona_id' => $staffId,
            'nombre' => 'Sofía',
            'apellidoPaterno' => 'Personal',
            'apellidoMaterno' => 'Salud',
            'tipo_profesional' => 'Médico',
            'activo' => true,
        ]);

        $userId = $this->addPerson('100000003');
        DB::table('usuarios')->insert([
            'rut' => '100000003',
            'persona_id' => $userId,
            'nombre' => 'Luis',
            'apellidoPaterno' => 'Usuario',
            'apellidoMaterno' => 'Prueba',
            'telefono' => '+56 9 87654321',
            'password_hash' => 'hash',
            'activo' => true,
        ]);

        $authorizedId = $this->addPerson('100000004');
        DB::table('personas_autorizadas')->insert([
            'paciente_rut' => '100000001',
            'rut' => '100000004',
            'persona_id' => $authorizedId,
            'nombre' => 'Elena',
            'apellidoPaterno' => 'Autorizada',
            'apellidoMaterno' => 'Prueba',
            'vinculo' => 'Familiar',
            'activo' => true,
        ]);

        $migration = $this->identityMigration();
        $migration->up();

        $this->assertDatabaseHas('personas', [
            'persona_id' => $patientId,
            'nombres' => 'Ana',
            'apellido_paterno' => 'Paciente',
            'apellido_materno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-02',
            'telefono' => '+56 9 12345678',
        ]);
        $this->assertDatabaseHas('personas', [
            'persona_id' => $staffId,
            'nombres' => 'Sofía',
            'apellido_paterno' => 'Personal',
            'apellido_materno' => 'Salud',
        ]);
        $this->assertDatabaseHas('personas', [
            'persona_id' => $userId,
            'nombres' => 'Luis',
            'telefono' => '+56 9 87654321',
        ]);
        $this->assertDatabaseHas('personas', [
            'persona_id' => $authorizedId,
            'nombres' => 'Elena',
            'apellido_paterno' => 'Autorizada',
        ]);
        $this->assertSame('Ana', \App\Models\Paciente::query()->findOrFail($patientId)->nombre);
        $this->assertSame('1990-01-02', \App\Models\Paciente::query()->findOrFail($patientId)->fecha_nacimiento);
        $this->assertSame('Sofía', \App\Models\PersonalSalud::query()->findOrFail($staffId)->nombre);
        $this->assertSame('+56 9 87654321', \App\Models\Usuario::query()->findOrFail('100000003')->telefono);
        $this->assertSame('Elena', \App\Models\PersonaAutorizada::query()->where('persona_id', $authorizedId)->firstOrFail()->nombre);

        foreach (['pacientes', 'personal_salud', 'usuarios', 'personas_autorizadas'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'nombre'));
            $this->assertFalse(Schema::hasColumn($table, 'apellidoPaterno'));
            $this->assertFalse(Schema::hasColumn($table, 'apellidoMaterno'));
        }
        $this->assertFalse(Schema::hasColumn('pacientes', 'fecha_nacimiento'));
        $this->assertFalse(Schema::hasColumn('pacientes', 'telefono'));
        $this->assertFalse(Schema::hasColumn('usuarios', 'telefono'));
        $this->assertTrue(Schema::hasColumn('pacientes', 'contacto_emergencia_telefono'));
        $this->assertTrue(Schema::hasColumn('personas_autorizadas', 'vinculo'));
        $this->assertDatabaseHas('pacientes', [
            'persona_id' => $patientId,
            'direccion' => 'Calle de prueba 123',
            'contacto_emergencia_nombre' => 'Contacto de emergencia',
            'contacto_emergencia_telefono' => '+56 9 11112222',
        ]);
        $this->assertDatabaseHas('personas_autorizadas', [
            'persona_id' => $authorizedId,
            'vinculo' => 'Familiar',
        ]);
        $userPrimaryKey = collect(Schema::getIndexes('usuarios'))
            ->first(static fn (array $index): bool => $index['primary'] ?? false);
        $this->assertSame(['rut'], $userPrimaryKey['columns'] ?? []);
        $this->assertHistoricalSnapshotsRemain();

        $migration->down();

        $this->assertSame('Ana', DB::table('pacientes')->where('persona_id', $patientId)->value('nombre'));
        $this->assertSame('1990-01-02', DB::table('pacientes')->where('persona_id', $patientId)->value('fecha_nacimiento'));
        $this->assertSame('Luis', DB::table('usuarios')->where('persona_id', $userId)->value('nombre'));
        $this->assertSame('Elena', DB::table('personas_autorizadas')->where('persona_id', $authorizedId)->value('nombre'));
        $this->assertHistoricalSnapshotsRemain();
    }

    public function test_identity_conflict_aborts_before_writing_canonical_data_or_dropping_legacy_columns(): void
    {
        $this->addLegacyIdentityColumns();
        $personaId = $this->addPerson('100000005', [
            'nombre' => 'Ana',
            'apellidoPaterno' => 'Original',
            'apellidoMaterno' => 'Prueba',
        ]);
        DB::table('pacientes')->insert([
            'rut' => '100000005',
            'persona_id' => $personaId,
            'nombre' => 'Ana',
            'apellidoPaterno' => 'Perfil',
            'apellidoMaterno' => 'Prueba',
            'activo' => true,
        ]);
        DB::table('usuarios')->insert([
            'rut' => '100000005',
            'persona_id' => $personaId,
            'nombre' => 'Eva',
            'apellidoPaterno' => 'Original',
            'apellidoMaterno' => 'Prueba',
            'password_hash' => 'hash',
            'activo' => true,
        ]);

        try {
            $this->identityMigration()->up();
            $this->fail('Se esperaba que el conflicto de identidad impidiera la migración.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('conflicto no resoluble', $exception->getMessage());
        }

        $this->assertDatabaseHas('personas', [
            'persona_id' => $personaId,
            'nombres' => '',
            'apellido_paterno' => '',
            'apellido_materno' => '',
        ]);
        $this->assertSame('Ana', DB::table('pacientes')->where('persona_id', $personaId)->value('nombre'));
        $this->assertSame('Eva', DB::table('usuarios')->where('persona_id', $personaId)->value('nombre'));
        $this->assertTrue(Schema::hasColumn('pacientes', 'nombre'));
        $this->assertTrue(Schema::hasColumn('usuarios', 'nombre'));
    }

    private function addLegacyIdentityColumns(): void
    {
        foreach ([
            'pacientes' => ['nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono'],
            'personal_salud' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
            'usuarios' => ['nombre', 'apellidoPaterno', 'apellidoMaterno', 'telefono'],
            'personas_autorizadas' => ['nombre', 'apellidoPaterno', 'apellidoMaterno'],
        ] as $table => $columns) {
            Schema::table($table, function ($blueprint) use ($columns): void {
                foreach ($columns as $column) {
                    if ($column === 'fecha_nacimiento') {
                        $blueprint->date($column)->nullable();
                    } else {
                        $blueprint->string($column, $column === 'telefono' ? 30 : 50)->nullable();
                    }
                }
            });
        }
    }

    private function addPerson(string $rut): int
    {
        return (int) DB::table('personas')->insertGetId([
            'rut' => $rut,
            'nombres' => '',
            'apellido_paterno' => '',
            'apellido_materno' => '',
            'fecha_nacimiento' => null,
            'telefono' => null,
        ], 'persona_id');
    }

    private function identityMigration(): object
    {
        return require database_path('migrations/2026_12_31_000008_normalize_profile_identity.php');
    }

    private function assertHistoricalSnapshotsRemain(): void
    {
        $snapshots = [
            ['entrega_detalle', 'cantidad_indicada_snapshot'],
            ['entrega_detalle', 'duracion_dias_snapshot'],
            ['entregas', 'paciente_nombre_snapshot'],
            ['entregas', 'persona_autorizada_nombre_snapshot'],
            ['entregas', 'persona_autorizada_rut_snapshot'],
            ['entrega_detalle', 'producto_nombre_snapshot'],
            ['entrega_detalle', 'unidad_base_codigo_snapshot'],
            ['entrega_detalle', 'numero_lote_snapshot'],
            ['entrega_detalle', 'fecha_vencimiento_lote_snapshot'],
            ['antecedentes_pacientes', 'programas_salud_snapshot'],
            ['receta_detalle', 'producto_nombre_snapshot'],
            ['receta_detalle', 'producto_concentracion_snapshot'],
            ['receta_detalle', 'producto_forma_snapshot'],
        ];

        $this->assertCount(13, $snapshots);
        foreach ($snapshots as [$table, $column]) {
            $this->assertTrue(Schema::hasColumn($table, $column), "{$table}.{$column} debe preservarse.");
        }
    }
}
