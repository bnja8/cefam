<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountLockoutSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Institutional-test-password-2026']);
        $this->seed();
    }

    public function test_three_failed_logins_disable_the_account_and_notify_gerencia_with_audit_context(): void
    {
        $rut = '111111111';
        $this->createAccount($rut);

        foreach (range(1, 3) as $attempt) {
            $this->withHeader('User-Agent', 'Audit Browser 1.0')
                ->post(route('login.store'), ['rut' => $rut, 'password' => 'incorrect-password'])
                ->assertSessionHasErrors(['rut' => 'Credenciales inválidas']);
        }

        $account = DB::table('usuarios')->where('rut', $rut)->first();
        $this->assertFalse((bool) $account->activo);
        $this->assertSame(3, (int) $account->intentos_fallidos);
        $this->assertNotNull($account->bloqueada_at);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'CUENTA_BLOQUEADA',
            'ip_origen' => '127.0.0.1',
            'navegador' => 'Audit Browser 1.0',
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'tipo' => 'CUENTA_BLOQUEADA',
            'usuario_rut' => '12345674',
        ]);

        $gerencia = Usuario::query()->findOrFail('12345674');
        $this->actingAs($gerencia)
            ->get(route('institutional-account-security.index'))
            ->assertOk()
            ->assertSee('Cuentas bloqueadas')
            ->assertSee('Audit Browser 1.0')
            ->assertSee($rut);
        $this->assertDatabaseHas('auditoria', [
            'usuario_rut' => '12345674',
            'accion' => 'CONSULTA_USUARIO',
            'entidad' => 'actividad_usuario',
        ]);

        $publicId = (string) $account->public_id;
        $this->actingAs($gerencia)
            ->patch(route('institutional-account-security.activate', $publicId))
            ->assertRedirect(route('institutional-account-security.index'));
        $this->assertDatabaseHas('usuarios', [
            'rut' => $rut,
            'activo' => true,
            'intentos_fallidos' => 0,
            'bloqueada_at' => null,
        ]);
    }

    public function test_gerencia_can_create_another_gerencia_account_without_site_administrator_mode(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $roleId = (int) DB::table('roles')->where('slug', 'gerencia')->value('rol_id');

        $this->actingAs($gerencia)
            ->get(route('users.create'))
            ->assertOk()
            ->assertSee('<option value="'.$roleId.'"', false)
            ->assertSee('Gerencia');

        $this->post(route('users.store'), [
            'rut' => '105555555',
            'nombre' => 'Nueva',
            'apellidoPaterno' => 'Gerencia',
            'apellidoMaterno' => 'Institucional',
            'password' => 'Password-temporal-2026',
            'rol_id' => $roleId,
        ])->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('usuarios', ['rut' => '105555555', 'sede_id' => null]);
        $this->assertDatabaseHas('usuario_rol', ['usuario_rut' => '105555555', 'rol_id' => $roleId]);
    }

    public function test_gerencia_can_reset_a_locked_users_password(): void
    {
        $rut = '111111111';
        $this->createAccount($rut, false);
        DB::table('usuarios')->where('rut', $rut)->update([
            'activo' => false,
            'intentos_fallidos' => 3,
            'bloqueada_at' => now(),
        ]);
        $publicId = (string) DB::table('usuarios')->where('rut', $rut)->value('public_id');
        $gerencia = Usuario::query()->findOrFail('12345674');

        $this->actingAs($gerencia)
            ->put(route('institutional-account-security.password', $publicId), [
                'password' => 'Nueva-clave-segura-2026',
                'password_confirmation' => 'Nueva-clave-segura-2026',
            ])
            ->assertRedirect(route('institutional-account-security.index'));

        $this->assertTrue(Hash::check(
            'Nueva-clave-segura-2026',
            (string) DB::table('usuarios')->where('rut', $rut)->value('password_hash')
        ));
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'RESTABLECIMIENTO_CONTRASENA',
            'entidad' => 'usuarios',
        ]);
    }

    private function createAccount(string $rut, bool $active = true): void
    {
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Cuenta',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'Bloqueo',
            'password_hash' => Hash::make('known-password-2026'),
            'activo' => $active,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $rut,
            'rol_id' => DB::table('roles')->where('slug', 'tecnico-farmaceutico')->value('rol_id'),
        ]);
    }
}
