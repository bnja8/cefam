<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Mail\SystemMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthenticationRecoverySecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Institutional-test-password-2026']);
        $this->seed();
    }

    public function test_failed_logins_start_cooldown_without_disabling_the_account(): void
    {
        $rut = '111111111';
        $this->createAccount($rut);

        foreach (range(1, 3) as $attempt) {
            $response = $this->postJson('/api/v1/login', ['rut' => $rut, 'password' => 'incorrect-password'])
                ->assertUnprocessable();
            if ($attempt < 3) {
                $response->assertJsonMissingPath('retry_after');
            } else {
                $response->assertJsonPath('retry_after', 10);
            }
        }
        $this->postJson('/api/v1/login', ['rut' => $rut, 'password' => 'incorrect-password'])
            ->assertStatus(423)
            ->assertJsonStructure(['message', 'retry_after']);

        $this->assertDatabaseHas('usuarios', [
            'rut' => $rut,
            'activo' => true,
            'intentos_fallidos' => 0,
            'bloqueada_at' => null,
        ]);
        $this->assertDatabaseMissing('auditoria', ['accion' => 'CUENTA_BLOQUEADA']);
        $this->assertDatabaseMissing('notificaciones', ['tipo' => 'CUENTA_BLOQUEADA']);
    }

    public function test_temporary_password_request_uses_the_system_logo(): void
    {
        $this->get(route('account-recovery.request'))
            ->assertOk()
            ->assertSee('src="'.asset('icono.jpg').'"', false)
            ->assertSee('href="'.asset('icono.jpg').'?v=', false);
    }

    public function test_temporary_password_migration_preserves_existing_account_lock_state(): void
    {
        $rut = '111111111';
        $this->createAccount($rut);
        $blockedAt = now()->subMinute();
        DB::table('usuarios')->where('rut', $rut)->update([
            'activo' => false,
            'intentos_fallidos' => 3,
            'bloqueada_at' => $blockedAt,
        ]);

        $migration = require database_path('migrations/2026_12_24_000001_add_temporary_password_state.php');
        $migration->up();

        $this->assertDatabaseHas('usuarios', [
            'rut' => $rut,
            'activo' => false,
            'intentos_fallidos' => 3,
            'bloqueada_at' => $blockedAt->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_temporary_password_is_not_sent_to_an_unverified_email(): void
    {
        Mail::fake();
        $rut = '111111111';
        $this->createAccount($rut);
        DB::table('usuarios')->where('rut', $rut)->update(['email' => 'unverified@example.test']);
        $originalHash = DB::table('usuarios')->where('rut', $rut)->value('password_hash');

        $this->post(route('account-recovery.send'), ['rut' => $rut])
            ->assertRedirect(route('account-recovery.request'));

        Mail::assertNothingQueued();
        $this->assertDatabaseHas('usuarios', [
            'rut' => $rut,
            'password_hash' => $originalHash,
            'password_change_required' => false,
            'temporary_password_expires_at' => null,
        ]);
    }

    public function test_temporary_password_requires_a_change_and_unlocks_only_through_verified_email(): void
    {
        Mail::fake();
        $rut = '111111111';
        $this->createAccount($rut);
        DB::table('usuarios')->where('rut', $rut)->update([
            'email' => 'user@example.test',
            'email_verified_at' => now(),
        ]);

        $this->post(route('account-recovery.send'), ['rut' => $rut])
            ->assertRedirect(route('account-recovery.request'));

        $temporaryMail = null;
        Mail::assertSent(SystemMessage::class, function (SystemMessage $mail) use (&$temporaryMail): bool {
            if ($mail->title !== 'Contraseña temporal para tu cuenta') {
                return false;
            }
            $temporaryMail = $mail;

            return true;
        });
        self::assertNotNull($temporaryMail);
        self::assertSame(1, preg_match('/Tu nueva contraseña temporal es: ([A-Za-z0-9]+)/', $temporaryMail->message, $matches));
        $temporaryPassword = $matches[1];

        $this->post(route('login.store'), ['rut' => $rut, 'password' => $temporaryPassword])
            ->assertRedirect(route('temporary-password.form'));
        $this->getJson('/api/v1/user')->assertStatus(423)
            ->assertJsonPath('password_change_required', true);
        $this->get(route('dashboard'))->assertRedirect(route('temporary-password.form'));
        $this->get(route('temporary-password.form'))->assertOk()
            ->assertSee('Nueva contraseña')
            ->assertSee('Confirmar contraseña');

        $newPassword = 'Nueva-clave-segura-2026';
        $this->put(route('temporary-password.update'), [
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
        ])->assertRedirect(route('dashboard'));

        $account = DB::table('usuarios')->where('rut', $rut)->first();
        $this->assertFalse((bool) $account->password_change_required);
        $this->assertNull($account->temporary_password_expires_at);
        $this->assertTrue(Hash::check($newPassword, $account->password_hash));
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'RESTABLECIMIENTO_CONTRASENA',
            'usuario_rut' => $rut,
        ]);

        Mail::assertQueued(SystemMessage::class, fn (SystemMessage $mail): bool => $mail->title === 'Nuevo inicio de sesión en tu cuenta');

        $this->post(route('logout'))->assertRedirect(route('login'));
        $this->post(route('login.store'), ['rut' => $rut, 'password' => $temporaryPassword])
            ->assertSessionHasErrors(['rut' => 'Credenciales inválidas']);
        $this->post(route('login.store'), ['rut' => $rut, 'password' => $newPassword])
            ->assertRedirect(route('dashboard'));
    }

    public function test_login_notification_includes_device_and_ip_for_a_verified_email(): void
    {
        Mail::fake();
        $rut = '111111111';
        $this->createAccount($rut);
        DB::table('usuarios')->where('rut', $rut)->update([
            'email' => 'user@example.test',
            'email_verified_at' => now(),
        ]);

        $this->withHeader('User-Agent', 'Test Browser 1.0')
            ->post(route('login.store'), ['rut' => $rut, 'password' => 'known-password-2026'])
            ->assertRedirect(route('dashboard'));

        Mail::assertQueued(SystemMessage::class, function (SystemMessage $mail): bool {
            return $mail->title === 'Nuevo inicio de sesión en tu cuenta'
                && str_contains($mail->message, 'Test Browser 1.0')
                && str_contains($mail->message, '127.0.0.1');
        });
    }

    private function createAccount(string $rut): void
    {
        $personaId = DB::table('personas')->insertGetId([
            'rut' => $rut,
            'nombres' => 'Cuenta',
            'apellido_paterno' => 'Prueba',
            'apellido_materno' => 'Acceso',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'password_hash' => Hash::make('known-password-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $rut,
            'rol_id' => DB::table('roles')->where('slug', 'tecnico-farmaceutico')->value('rol_id'),
        ]);
    }
}
