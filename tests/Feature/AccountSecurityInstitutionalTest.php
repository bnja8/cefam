<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Mail\SystemMessage;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class AccountSecurityInstitutionalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Institutional-test-password-2026']);
        $this->seed();
    }

    public function test_gerencia_can_open_security_area_with_canonical_identity_and_account_site(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->createAccount('100000001', false, now()->subMinutes(5), $siteId);
        $gerencia = Usuario::query()->where('rut', '12345674')->firstOrFail();

        $this->actingAs($gerencia)
            ->get(route('institutional-account-security.index'))
            ->assertOk()
            ->assertSee('Seguridad de cuentas')
            ->assertSee('Cuenta Bloqueada')
            ->assertSee('Sede Principal');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('institutional-account-security.index'), false);
    }

    public function test_gerencia_can_reactivate_a_security_block_and_old_sessions_stay_revoked(): void
    {
        $account = $this->createAccount('100000001', false, now()->subMinutes(5));
        $target = Usuario::query()->where('rut', $account['rut'])->firstOrFail();
        $this->actingAs($target)->withSession(['auth_session_version' => 0]);

        $gerencia = Usuario::query()->where('rut', '12345674')->firstOrFail();
        $this->actingAs($gerencia)
            ->patch(route('institutional-account-security.activate', $account['public_id']))
            ->assertRedirect(route('institutional-account-security.index'));

        $this->assertDatabaseHas('usuarios', [
            'rut' => $account['rut'],
            'activo' => true,
            'intentos_fallidos' => 0,
            'bloqueada_at' => null,
            'auth_session_version' => 1,
        ]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'REACTIVACION_CUENTA',
            'entidad' => 'usuarios',
        ]);

        $target->refresh();
        $this->actingAs($target)->withSession(['auth_session_version' => 0]);
        $this->get(route('profile.show'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_administrative_password_reset_preserves_account_state_and_revokes_old_sessions(): void
    {
        $blockedAt = now()->subMinutes(5);
        $account = $this->createAccount('100000001', false, $blockedAt);
        $target = Usuario::query()->where('rut', $account['rut'])->firstOrFail();
        $this->actingAs($target)->withSession(['auth_session_version' => 0]);

        $gerencia = Usuario::query()->where('rut', '12345674')->firstOrFail();
        $this->actingAs($gerencia)
            ->put(route('institutional-account-security.password', $account['public_id']), [
                'password' => 'Nueva-clave-segura-2026',
                'password_confirmation' => 'Nueva-clave-segura-2026',
            ])
            ->assertRedirect(route('institutional-account-security.index'));

        $updated = DB::table('usuarios')->where('rut', $account['rut'])->first();
        $this->assertTrue(Hash::check('Nueva-clave-segura-2026', $updated->password_hash));
        $this->assertFalse((bool) $updated->activo);
        $this->assertSame($blockedAt->format('Y-m-d H:i:s'), $updated->bloqueada_at);
        $this->assertSame(1, (int) $updated->auth_session_version);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'RESTABLECIMIENTO_CONTRASENA',
            'entidad' => 'usuarios',
        ]);

        $target->refresh();
        $this->actingAs($target)->withSession(['auth_session_version' => 0]);
        $this->get(route('profile.show'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_site_administrator_cannot_access_institutional_security_actions(): void
    {
        $account = $this->createAccount('100000001', false, now());
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteAdministrator = $this->createAccount('100000002', true, null, $siteId, 'admin_sede');
        $user = Usuario::query()->where('rut', $siteAdministrator['rut'])->firstOrFail();

        $this->actingAs($user)
            ->get(route('institutional-account-security.index'))
            ->assertForbidden();
        $this->patch(route('institutional-account-security.activate', $account['public_id']))
            ->assertForbidden();
        $this->assertDatabaseHas('usuarios', [
            'rut' => $account['rut'],
            'activo' => false,
            'bloqueada_at' => $account['blocked_at']->format('Y-m-d H:i:s'),
        ]);
    }

    public function test_gerencia_can_still_create_another_gerencia_account(): void
    {
        $gerencia = Usuario::query()->where('rut', '12345674')->firstOrFail();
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
            'fecha_nacimiento' => '1985-01-01',
            'password' => 'Password-temporal-2026',
            'rol_id' => $roleId,
        ])->assertRedirect(route('users.index'));

        $this->assertDatabaseHas('usuarios', ['rut' => '105555555', 'sede_id' => null]);
        $this->assertDatabaseHas('usuario_rol', ['usuario_rut' => '105555555', 'rol_id' => $roleId]);
    }

    public function test_temporary_password_recovery_does_not_reactivate_disabled_or_security_blocked_accounts(): void
    {
        Mail::fake();
        $disabled = $this->createAccount('100000001', false, null);
        $blocked = $this->createAccount('100000002', true, now());
        foreach ([$disabled, $blocked] as $index => $account) {
            DB::table('usuarios')->where('rut', $account['rut'])->update([
                'email' => 'verified-'.$index.'@example.test',
                'email_verified_at' => now(),
            ]);
        }

        foreach ([$disabled, $blocked] as $account) {
            $passwordHash = DB::table('usuarios')->where('rut', $account['rut'])->value('password_hash');
            $this->post(route('account-recovery.send'), ['rut' => $account['rut']])
                ->assertRedirect(route('account-recovery.request'));
            $this->post(route('login.store'), [
                'rut' => $account['rut'],
                'password' => 'known-password-2026',
            ])->assertSessionHasErrors(['rut' => 'Credenciales inválidas']);
            $this->assertDatabaseHas('usuarios', [
                'rut' => $account['rut'],
                'activo' => $account['rut'] === $disabled['rut'] ? false : true,
                'password_hash' => $passwordHash,
            ]);
        }

        Mail::assertNothingQueued();
    }

    public function test_expired_temporary_password_cannot_authenticate_or_change_account_state(): void
    {
        $account = $this->createAccount('100000001', true, null);
        DB::table('usuarios')->where('rut', $account['rut'])->update([
            'password_change_required' => true,
            'temporary_password_expires_at' => now()->subMinute(),
        ]);

        $this->post(route('login.store'), [
            'rut' => $account['rut'],
            'password' => 'known-password-2026',
        ])->assertSessionHasErrors(['rut' => 'Credenciales inválidas']);

        $this->assertGuest();
        $this->assertDatabaseHas('usuarios', [
            'rut' => $account['rut'],
            'activo' => true,
            'password_change_required' => true,
            'temporary_password_expires_at' => now()->subMinute()->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return array{rut: string, public_id: string, blocked_at: ?\Illuminate\Support\Carbon}
     */
    private function createAccount(
        string $rut,
        bool $active,
        ?\Illuminate\Support\Carbon $blockedAt,
        ?int $siteId = null,
        string $roleSlug = 'tecnico-farmaceutico'
    ): array {
        $personaId = DB::table('personas')->insertGetId([
            'rut' => $rut,
            'nombres' => 'Cuenta',
            'apellido_paterno' => 'Bloqueada',
            'apellido_materno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        $publicId = (string) Str::uuid();
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'persona_id' => $personaId,
            'public_id' => $publicId,
            'password_hash' => Hash::make('known-password-2026'),
            'activo' => $active,
            'intentos_fallidos' => $blockedAt === null ? 0 : 3,
            'bloqueada_at' => $blockedAt,
            'sede_id' => $siteId,
        ]);
        $roleId = DB::table('roles')->where('slug', $roleSlug)->value('rol_id');
        if ($roleId !== null) {
            DB::table('usuario_rol')->insert(['usuario_rut' => $rut, 'rol_id' => $roleId]);
        }

        return ['rut' => $rut, 'public_id' => $publicId, 'blocked_at' => $blockedAt];
    }
}
