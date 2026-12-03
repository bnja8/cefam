<?php

namespace Tests\Feature;

use App\Rules\UniquePersonContact;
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
            'rut' => $rut,
        ]);
        $this->assertDatabaseHas('person_contact_claims', [
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
            'rut' => $rut,
        ]);
    }

    public function test_contacts_cannot_be_claimed_by_a_different_person_in_the_database(): void
    {
        $this->createUser('100000001', 'persona@example.test', '+56 9 12345678');

        try {
            $this->createPatient('100000019', 'persona@example.test', null);
            $this->fail('La base de datos debe impedir correos duplicados entre personas.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('pacientes', ['rut' => '100000019']);
        }

        try {
            $this->createPatient('100000027', null, '+56 9 12345678');
            $this->fail('La base de datos debe impedir teléfonos duplicados entre personas.');
        } catch (QueryException) {
            $this->assertDatabaseMissing('pacientes', ['rut' => '100000027']);
        }
    }

    public function test_contact_claims_are_released_when_a_person_changes_or_removes_them(): void
    {
        $this->createUser('100000001', 'anterior@example.test', '+56 9 12345678');
        DB::table('usuarios')->where('rut', '100000001')->update([
            'email' => 'actual@example.test',
            'telefono' => null,
        ]);
        $this->assertDatabaseMissing('person_contact_claims', [
            'contact_type' => 'email',
            'normalized_value' => 'anterior@example.test',
            'rut' => '100000001',
        ]);
        $this->assertDatabaseMissing('person_contact_claims', [
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
            'rut' => '100000001',
        ]);

        $this->createPatient('100000019', 'anterior@example.test', '+56 9 12345678');

        $this->assertDatabaseHas('person_contact_claims', [
            'contact_type' => 'email',
            'normalized_value' => 'anterior@example.test',
            'rut' => '100000019',
        ]);
        $this->assertDatabaseMissing('person_contact_claims', [
            'contact_type' => 'telefono',
            'normalized_value' => '12345678',
            'rut' => '100000001',
        ]);
    }

    public function test_validation_compares_normalized_email_and_phone_across_person_types(): void
    {
        $this->createUser('100000001', 'persona@example.test', '+56 9 12345678');

        $emailValidation = Validator::make(
            ['email' => '  PERSONA@example.test '],
            ['email' => [new UniquePersonContact('email', '100000019')]]
        );
        $phoneValidation = Validator::make(
            ['telefono' => '912345678'],
            ['telefono' => [new UniquePersonContact('telefono', '100000019')]]
        );

        $this->assertTrue($emailValidation->fails());
        $this->assertTrue($phoneValidation->fails());
        $this->assertTrue(Validator::make(
            ['email' => 'persona@example.test'],
            ['email' => [new UniquePersonContact('email', '100000001')]]
        )->passes());
    }

    private function createUser(string $rut, ?string $email, ?string $phone): void
    {
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Persona',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'Unicidad',
            'telefono' => $phone,
            'email' => $email,
            'password_hash' => Hash::make('Password-Unicidad-2026'),
            'activo' => true,
        ]);
    }

    private function createPatient(string $rut, ?string $email, ?string $phone): void
    {
        DB::table('pacientes')->insert([
            'rut' => $rut,
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Paciente',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'Unicidad',
            'telefono' => $phone,
            'email' => $email,
            'activo' => true,
        ]);
    }
}
