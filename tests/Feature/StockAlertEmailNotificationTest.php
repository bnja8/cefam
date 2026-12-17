<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Mail\SystemMessage;
use App\Services\Notifications\UserNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class StockAlertEmailNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Institutional-test-password-2026']);
        $this->seed();
    }

    public function test_low_stock_notifies_only_users_authorized_to_request_replenishment(): void
    {
        Mail::fake();
        $siteId = (int) DB::table('sedes')->value('sede_id');
        $productId = (int) DB::table('productos')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->value('ubicacion_id');
        $permissionId = (int) DB::table('permissions')
            ->where('slug', 'supplies.request')
            ->value('permission_id');

        $warehouseRoleId = $this->createRole('Bodeguero');
        $readOnlyRoleId = $this->createRole('Solo lectura');
        $migration = require database_path('migrations/2026_12_23_000003_grant_replenishment_requests_to_warehouse_role.php');
        $migration->up();
        $this->assertDatabaseHas('permission_role', [
            'rol_id' => $warehouseRoleId,
            'permission_id' => $permissionId,
        ]);
        $authorizedRut = $this->createUser(
            '188888883',
            $siteId,
            $warehouseRoleId,
            'bodeguero@example.test'
        );
        $unauthorizedRut = $this->createUser(
            '177777772',
            $siteId,
            $readOnlyRoleId,
            'lectura@example.test'
        );

        $alertId = DB::table('alertas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'mensaje' => 'Quedan pocas unidades disponibles.',
            'fecha_generacion' => now(),
            'atendida' => false,
        ]);

        app(UserNotificationService::class)->stockAlertCreated($alertId);

        $this->assertDatabaseHas('notificaciones', [
            'usuario_rut' => $authorizedRut,
            'tipo' => 'STOCK_BAJO',
        ]);
        $this->assertDatabaseMissing('notificaciones', [
            'usuario_rut' => $unauthorizedRut,
            'tipo' => 'STOCK_BAJO',
        ]);
        Mail::assertQueued(SystemMessage::class, fn (SystemMessage $mail): bool => $mail->hasTo('bodeguero@example.test'));
        Mail::assertQueuedTimes(SystemMessage::class, 1);
    }

    private function createRole(string $name): int
    {
        return (int) DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => $name,
            'slug' => Str::slug($name),
            'descripcion' => 'Rol creado para pruebas.',
            'activo' => true,
            'permissions_initialized' => true,
        ]);
    }

    private function createUser(
        string $rut,
        int $siteId,
        int $roleId,
        string $email
    ): string {
        $personaId = DB::table('personas')->insertGetId([
            'rut' => $rut,
            'nombres' => 'Usuario',
            'apellido_paterno' => 'Prueba',
            'apellido_materno' => 'Notificación',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'email' => $email,
            'email_verified_at' => now(),
            'password_hash' => bcrypt('Test-only-password-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $rut,
            'rol_id' => $roleId,
        ]);

        return $rut;
    }
}
