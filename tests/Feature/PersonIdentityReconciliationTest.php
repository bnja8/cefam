<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Services\People\PersonaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PersonIdentityReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_numeric_person_identity_is_shared_by_profiles_and_contacts(): void
    {
        $rut = '100000001';
        $personaId = app(PersonaService::class)->createIfMissing([
            'rut' => $rut,
            'nombre' => 'Identidad',
            'apellidoPaterno' => 'Central',
            'apellidoMaterno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => '+56 9 12345678',
        ]);
        DB::table('pacientes')->insert([
            'rut' => $rut,
            'persona_id' => $personaId,
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'activo' => true,
        ]);
        app(PersonaService::class)->syncContactClaims($rut);

        $persona = \App\Models\Persona::query()->findOrFail($personaId);

        $this->assertIsInt($personaId);
        $this->assertSame($personaId, $persona->persona_id);
        $this->assertSame($personaId, $persona->paciente()->value('persona_id'));
        $this->assertDatabaseHas('person_contact_claims', [
            'persona_id' => $personaId,
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
        ]);
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('person_contact_claims', 'rut'));
    }

    public function test_persona_service_normalizes_equivalent_rut_formats_before_creating_identity(): void
    {
        $personas = app(PersonaService::class);
        $identity = [
            'nombre' => 'Identidad',
            'apellidoPaterno' => 'Normalizada',
            'apellidoMaterno' => 'Prueba',
        ];

        $formattedId = $personas->createIfMissing([
            ...$identity,
            'rut' => '12.345.678-5',
        ]);
        $canonicalId = $personas->createIfMissing([
            ...$identity,
            'rut' => '123456785',
        ]);

        $this->assertSame($formattedId, $canonicalId);
        $this->assertDatabaseCount('personas', 1);
        $this->assertDatabaseHas('personas', [
            'persona_id' => $formattedId,
            'rut' => '123456785',
        ]);
    }

    public function test_identity_diagnostic_is_read_only_and_keeps_personal_values_out_of_console_output(): void
    {
        $rut = 'NOT-A-RUT';
        DB::table('personas')->insert([
            'rut' => $rut,
            'nombres' => 'Dato',
            'apellido_paterno' => 'Privado',
            'apellido_materno' => 'Prueba',
        ]);
        $countBefore = DB::table('personas')->count();
        $filename = 'identity-reconciliation-test.json';
        $reportPath = storage_path('app/private/reconciliation/'.$filename);

        try {
            $exitCode = Artisan::call('farmacia:identidades:conciliar', ['--export' => $filename]);
            $output = Artisan::output();

            $this->assertSame(1, $exitCode);
            $this->assertStringNotContainsString($rut, $output);
            $this->assertStringContainsString('invalid_ruts', $output);
            $this->assertSame($countBefore, DB::table('personas')->count());
            $this->assertFileExists($reportPath);
            $this->assertStringContainsString($rut, File::get($reportPath));
        } finally {
            File::delete($reportPath);
        }
    }

    public function test_identity_report_exports_a_private_equivalence_map_for_formatted_legacy_ruts(): void
    {
        DB::table('personas')->insert([
            'rut' => '12.345.678-5',
            'nombres' => 'Dato',
            'apellido_paterno' => 'Privado',
            'apellido_materno' => 'Prueba',
        ]);
        $filename = 'identity-equivalence-map-test.json';
        $reportPath = storage_path('app/private/reconciliation/'.$filename);

        try {
            $exitCode = Artisan::call('farmacia:identidades:conciliar', ['--export' => $filename]);
            $report = json_decode(File::get($reportPath), true, 512, JSON_THROW_ON_ERROR);

            $this->assertSame(0, $exitCode);
            $this->assertSame('123456785', $report['rut_equivalence_map'][0]['normalized_value']);
            $this->assertSame('12.345.678-5', $report['rut_equivalence_map'][0]['source_formats'][0]['raw_value']);
            $this->assertSame('personas', $report['rut_equivalence_map'][0]['source_formats'][0]['references'][0]['table']);
        } finally {
            File::delete($reportPath);
        }
    }
}
