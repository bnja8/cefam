<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use Database\Seeders\AdministratorSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdministratorSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_initial_administrator_creation_requires_a_minimum_length_secret(): void
    {
        config(['app.administrator_initial_password' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Define ADMINISTRATOR_INITIAL_PASSWORD con al menos 16 caracteres antes de crear la cuenta administradora.',
        );

        $this->seed(AdministratorSeeder::class);
    }

    public function test_initial_administrator_secret_length_counts_characters_not_bytes(): void
    {
        config(['app.administrator_initial_password' => str_repeat('á', 8)]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Define ADMINISTRATOR_INITIAL_PASSWORD con al menos 16 caracteres antes de crear la cuenta administradora.',
        );

        $this->seed(AdministratorSeeder::class);
    }

    public function test_new_administrator_uses_the_configured_initial_secret(): void
    {
        $password = 'test-only-initial-secret-2026';
        config(['app.administrator_initial_password' => $password]);

        $this->seed(AdministratorSeeder::class);

        $admin = DB::table('usuarios')->where('rut', '12345674')->first();

        $this->assertNotNull($admin);
        $this->assertTrue(Hash::check($password, $admin->password_hash));
    }

    public function test_legacy_administrator_account_moves_its_identity_to_the_new_rut(): void
    {
        $personaId = DB::table('personas')->insertGetId([
            'rut' => '111111111',
            'nombres' => 'Administración',
            'apellido_paterno' => 'CESFAM',
            'apellido_materno' => 'Farmacia',
            'fecha_nacimiento' => '1970-01-01',
            'telefono' => null,
        ]);
        DB::table('usuarios')->insert([
            'rut' => '111111111',
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'password_hash' => Hash::make('Legacy-account-secret-2026'),
            'activo' => true,
        ]);

        $this->seed(AdministratorSeeder::class);

        $this->assertDatabaseMissing('usuarios', ['rut' => '111111111']);
        $this->assertDatabaseHas('usuarios', ['rut' => '12345674']);
        $this->assertDatabaseMissing('personas', ['rut' => '111111111']);
        $this->assertDatabaseHas('personas', [
            'rut' => '12345674',
            'nombres' => 'Administración',
            'apellido_paterno' => 'CESFAM',
        ]);
    }
}
