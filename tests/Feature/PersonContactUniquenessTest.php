<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Rules\UniquePersonContact;
use App\Services\People\PersonaService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonContactUniquenessTest extends TestCase
{
    use RefreshDatabase;

    public function test_same_person_can_share_contacts_across_user_and_patient_records(): void
    {
        $rut = '100000001';
        $email = 'persona@example.test';
        $phone = '+56 9 12345678';

        $this->createUser($rut, $email, $phone);
        $this->createPatient($rut, $email, $phone);

        $this->assertDatabaseHas('person_contact_claims', [
            'contact_type' => 'email',
            'normalized_value' => $email,
            'persona_id' => DB::table('personas')->where('rut', $rut)->value('persona_id'),
        ]);
        $this->assertDatabaseHas('person_contact_claims', [
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
            'persona_id' => DB::table('personas')->where('rut', $rut)->value('persona_id'),
        ]);
    }

    public function test_people_can_share_contacts_while_account_emails_remain_unique(): void
    {
        $this->createPatient('100000001', 'familia@example.test', '+56 9 12345678');
        $this->createPatient('100000019', 'familia@example.test', '+56 9 12345678');
        $this->assertDatabaseCount('person_contact_claims', 4);

        $this->createUser('100000027', 'cuenta@example.test', '+56 9 12345678');
        try {
            $this->createUser('100000035', 'cuenta@example.test', null);
            $this->fail('Las direcciones de acceso deben ser únicas entre cuentas.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('usuarios', ['rut' => '100000035']);
        }
    }

    public function test_shared_contacts_are_preserved_if_the_schema_change_is_reverted(): void
    {
        $this->createPatient('100000001', 'familia@example.test', '+56 9 12345678');
        $this->createPatient('100000019', 'familia@example.test', '+56 9 12345678');
        $migration = require database_path('migrations/2026_12_31_000001_transition_personas_to_numeric_primary_key.php');

        try {
            $migration->down();
            $this->fail('El rollback no debe descartar contactos compartidos.');
        } catch (\RuntimeException) {
            $this->assertDatabaseCount('person_contact_claims', 4);
        }
    }

    public function test_contact_claims_are_released_when_a_person_changes_or_removes_them(): void
    {
        $this->createUser('100000001', 'anterior@example.test', '+56 9 12345678');
        DB::table('usuarios')->where('rut', '100000001')->update([
            'email' => 'actual@example.test',
        ]);
        DB::table('personas')->where('rut', '100000001')->update(['telefono' => null]);
        app(PersonaService::class)->syncContactClaims('100000001');
        $this->assertDatabaseMissing('person_contact_claims', [
            'contact_type' => 'email',
            'normalized_value' => 'anterior@example.test',
            'persona_id' => DB::table('personas')->where('rut', '100000001')->value('persona_id'),
        ]);
        $this->assertDatabaseMissing('person_contact_claims', [
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
            'persona_id' => DB::table('personas')->where('rut', '100000001')->value('persona_id'),
        ]);

        $this->createPatient('100000019', 'anterior@example.test', '+56 9 12345678');

        $this->assertDatabaseHas('person_contact_claims', [
            'contact_type' => 'email',
            'normalized_value' => 'anterior@example.test',
            'persona_id' => DB::table('personas')->where('rut', '100000019')->value('persona_id'),
        ]);
        $this->assertDatabaseMissing('person_contact_claims', [
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
            'persona_id' => DB::table('personas')->where('rut', '100000001')->value('persona_id'),
        ]);
    }

    public function test_updating_identity_without_a_birthdate_preserves_the_known_date(): void
    {
        $rut = '100000001';
        $this->createPatient($rut, null, '+56 9 12345678');

        app(PersonaService::class)->update($rut, [
            'nombre' => 'Nombre Actualizado',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'Unicidad',
            'telefono' => '+56 9 12345678',
        ]);

        $this->assertDatabaseHas('personas', [
            'rut' => $rut,
            'nombres' => 'Nombre Actualizado',
            'fecha_nacimiento' => '1990-01-01',
        ]);
    }

    public function test_account_email_validation_is_scoped_to_accounts(): void
    {
        $this->createUser('100000001', 'persona@example.test', '+56 9 12345678');
        $this->createPatient('100000019', 'compartido@example.test', null);

        $emailValidation = Validator::make(
            ['email' => '  PERSONA@example.test '],
            ['email' => [new UniquePersonContact('email', '100000019')]]
        );
        $sharedPatientEmail = Validator::make(
            ['email' => 'compartido@example.test'],
            ['email' => [new UniquePersonContact('email', '100000027')]]
        );

        $this->assertTrue($emailValidation->fails());
        $this->assertTrue($sharedPatientEmail->passes());
        $this->assertTrue(Validator::make(
            ['email' => 'persona@example.test'],
            ['email' => [new UniquePersonContact('email', '100000001')]]
        )->passes());
    }

    private function createUser(string $rut, ?string $email, ?string $phone): void
    {
        DB::transaction(function () use ($rut, $email, $phone): void {
            $personas = app(PersonaService::class);
            $personaId = $personas->createIfMissing([
                'rut' => $rut,
                'nombre' => 'Persona',
                'apellidoPaterno' => 'Prueba',
                'apellidoMaterno' => 'Unicidad',
                'fecha_nacimiento' => '1990-01-01',
                'telefono' => $phone,
            ]);
            DB::table('usuarios')->insert([
                'rut' => $rut,
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'email' => $email,
                'password_hash' => Hash::make('Password-Unicidad-2026'),
                'activo' => true,
            ]);
            $personas->syncContactClaims($rut);
        });
    }

    private function createPatient(string $rut, ?string $email, ?string $phone): void
    {
        DB::transaction(function () use ($rut, $email, $phone): void {
            $personas = app(PersonaService::class);
            $personaId = $personas->createIfMissing([
                'rut' => $rut,
                'nombre' => 'Paciente',
                'apellidoPaterno' => 'Prueba',
                'apellidoMaterno' => 'Unicidad',
                'fecha_nacimiento' => '1990-01-01',
                'telefono' => $phone,
            ]);
            DB::table('pacientes')->insert([
                'rut' => $rut,
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'email' => $email,
                'activo' => true,
            ]);
            $personas->syncContactClaims($rut);
        });
    }
}
