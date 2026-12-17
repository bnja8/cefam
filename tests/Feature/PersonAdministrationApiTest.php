<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PersonAdministrationApiTest extends TestCase
{
    use RefreshDatabase;

    private int $testSystemRoleId;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Module-migration-test-secret-2026']);
        $this->seed();
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->testSystemRoleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'admin_sistema',
            'descripcion' => 'Administrador de pruebas',
            'slug' => 'admin_sistema',
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        $testSystemRoleId = $this->testSystemRoleId;
        DB::table('permission_role')->insert(
            DB::table('permissions')->pluck('permission_id')
                ->map(static fn (int $permissionId): array => [
                    'rol_id' => $testSystemRoleId,
                    'permission_id' => $permissionId,
                ])->all()
        );
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $this->testSystemRoleId]);
        DB::table('usuarios')->where('rut', '12345674')->update(['sede_id' => $siteId]);
        $this->withSession(['active_sede_id' => $siteId]);
    }

    public function test_module_json_endpoints_require_authentication_and_return_json(): void
    {
        foreach (['patients', 'professionals', 'authorized-people', 'programs', 'users'] as $module) {
            $this->getJson("/api/v1/{$module}")
                ->assertUnauthorized()
                ->assertJsonStructure(['message']);
        }

        $this->actingAs(Usuario::query()->findOrFail('12345674'));

        foreach (['patients', 'professionals', 'authorized-people', 'programs', 'users'] as $module) {
            $this->getJson("/api/v1/{$module}")
                ->assertOk()
                ->assertJsonStructure(['data', 'meta']);
        }
        $this->getJson('/api/v1/authorized-people')
            ->assertOk()
            ->assertJsonMissingPath('options.patients');
    }

    public function test_personnel_program_and_user_crud_uses_json_and_keeps_user_credentials_private(): void
    {
        $this->actingAs(Usuario::query()->findOrFail('12345674'));

        $patient = $this->postJson('/api/v1/patients', [
            'rut' => '22.222.222-2',
            'nombre' => 'Paciente API',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'CESFAM',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => '964253187',
        ])->assertCreated()
            ->assertJsonPath('data.rut', '222222222')
            ->assertJsonPath('data.telefono', '+56 9 64253187')
            ->json('data');
        $patientPublicId = (string) DB::table('pacientes')->where('rut', '222222222')->value('public_id');
        $patientShowUrl = $this->signedRecordUrl('api.v1.patients.edit', 'pacientes', $patientPublicId, 'patientPublicId');
        $patientUpdateUrl = $this->signedRecordUrl('api.v1.patients.update', 'pacientes', $patientPublicId, 'patientPublicId');

        $this->putJson($patientUpdateUrl, $patient + ['activo' => false])
            ->assertOk()
            ->assertJsonPath('data.activo', false);
        $this->getJson($patientShowUrl)->assertOk()->assertJsonPath('data.rut', '222222222');

        $professional = $this->postJson('/api/v1/professionals', [
            'rut' => '22.222.222-2',
            'nombre' => 'Profesional API',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'CESFAM',
            'tipo_profesional' => 'Enfermera',
            'fecha_nacimiento' => '1985-06-15',
            'sede_public_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('public_id'),
        ])->assertCreated()->json('data');
        $this->assertArrayNotHasKey('registro_profesional', $professional);
        $professionalPublicId = (string) DB::table('personal_salud')->where('rut', '222222222')->value('public_id');
        $professionalShowUrl = $this->signedRecordUrl('api.v1.professionals.edit', 'personal', $professionalPublicId, 'professionalPublicId');
        $professionalUpdateUrl = $this->signedRecordUrl('api.v1.professionals.update', 'personal', $professionalPublicId, 'professionalPublicId');
        $professionalToggleUrl = $this->signedRecordUrl('api.v1.professionals.toggle', 'personal', $professionalPublicId, 'professionalPublicId');

        $this->putJson($professionalUpdateUrl, $professional + [
            'activo' => false,
            'sede_public_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('public_id'),
        ])
            ->assertOk();
        $this->getJson($professionalShowUrl)->assertOk()->assertJsonPath('data.rut', '222222222');
        $this->patchJson($professionalToggleUrl)
            ->assertOk()
            ->assertJsonPath('data.activo', true);

        $authorizedPerson = $this->postJson('/api/v1/authorized-people', [
            'paciente_rut' => '123456785',
            'rut' => '11.111.111-1',
            'nombre' => 'Persona API',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'CESFAM',
            'fecha_nacimiento' => '1980-04-20',
            'vinculo' => 'Cuidador',
        ])->assertCreated()->json('data');
        $authorizedPersonId = (int) DB::table('personas_autorizadas')
            ->where('rut', $authorizedPerson['rut'])
            ->where('paciente_rut', '123456785')
            ->value('persona_autorizada_id');
        $authorizedPersonPublicId = (string) DB::table('personas_autorizadas')
            ->where('persona_autorizada_id', $authorizedPersonId)
            ->value('public_id');
        $authorizedPersonShowUrl = $this->signedRecordUrl(
            'api.v1.authorized-people.edit',
            'personas_autorizadas',
            $authorizedPersonPublicId,
            'authorizedPersonPublicId'
        );
        $authorizedPersonUpdateUrl = $this->signedRecordUrl(
            'api.v1.authorized-people.update',
            'personas_autorizadas',
            $authorizedPersonPublicId,
            'authorizedPersonPublicId'
        );
        $authorizedPersonToggleUrl = $this->signedRecordUrl(
            'api.v1.authorized-people.toggle',
            'personas_autorizadas',
            $authorizedPersonPublicId,
            'authorizedPersonPublicId'
        );

        $this->putJson($authorizedPersonUpdateUrl, $authorizedPerson + ['activo' => false])
            ->assertOk();
        $this->getJson($authorizedPersonShowUrl)
            ->assertOk()
            ->assertJsonPath('data.persona_autorizada_id', $authorizedPersonId);
        $this->patchJson($authorizedPersonToggleUrl)
            ->assertOk()
            ->assertJsonPath('data.activo', true);

        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $gerenciaRoleId = (int) DB::table('roles')->whereNull('sede_id')->where('slug', 'gerencia')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $gerenciaRoleId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
        $program = $this->postJson('/api/v1/programs', [
            'sede_id' => $siteId,
            'nombre' => 'Programa API de prueba',
            'descripcion' => 'Cobertura para pruebas de API.',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addYear()->toDateString(),
            'productos' => [['producto_id' => $productId, 'cantidad_maxima' => 20]],
        ])->assertCreated()->json('data');
        $programPublicId = (string) DB::table('programas_salud')->where('programa_id', $program['programa_id'])->value('public_id');
        $programShowUrl = $this->signedRecordUrl('api.v1.programs.edit', 'programas', $programPublicId, 'programPublicId');
        $programUpdateUrl = $this->signedRecordUrl('api.v1.programs.update', 'programas', $programPublicId, 'programPublicId');
        $programToggleUrl = $this->signedRecordUrl('api.v1.programs.toggle', 'programas', $programPublicId, 'programPublicId');

        $this->putJson($programUpdateUrl, [
            'nombre' => 'Programa API actualizado',
            'descripcion' => 'Descripción actualizada.',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addYear()->toDateString(),
            'productos' => [['producto_id' => $productId, 'cantidad_maxima' => 15]],
        ])->assertOk();
        $this->getJson($programShowUrl)
            ->assertOk()
            ->assertJsonPath('data.programa_id', $program['programa_id']);
        $this->patchJson($programToggleUrl)
            ->assertOk()
            ->assertJsonPath('data.activo', false);

        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $this->testSystemRoleId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
        $roleId = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        $this->postJson('/api/v1/users', [
            'rut' => '11.111.111-1',
            'nombre' => 'Usuario API',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'CESFAM',
            'telefono' => '964253188',
            'fecha_nacimiento' => '1990-08-12',
            'password' => 'Temporary-user-secret-2026',
            'rol_id' => $roleId,
        ])->assertCreated()
            ->assertJsonMissingPath('data.password_hash');

        $userPublicId = (string) DB::table('usuarios')->where('rut', '111111111')->value('public_id');
        $userShowUrl = $this->signedRecordUrl('api.v1.users.edit', 'usuarios', $userPublicId, 'userPublicId');
        $userUpdateUrl = $this->signedRecordUrl('api.v1.users.update', 'usuarios', $userPublicId, 'userPublicId');
        $userToggleUrl = $this->signedRecordUrl('api.v1.users.toggle', 'usuarios', $userPublicId, 'userPublicId');
        $this->putJson($userUpdateUrl, [
            'rut' => '11.111.111-1',
            'nombre' => 'Usuario API actualizado',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'CESFAM',
            'telefono' => '987654321',
            'fecha_nacimiento' => '1990-08-12',
            'rol_id' => $roleId,
        ])->assertOk()
            ->assertJsonPath('data.telefono', '+56 9 87654321');
        $this->getJson($userShowUrl)
            ->assertOk()
            ->assertJsonMissingPath('data.password_hash')
            ->assertJsonPath('data.telefono', '+56 9 87654321');
        $this->patchJson($userToggleUrl)
            ->assertOk()
            ->assertJsonPath('data.activo', false);

        $this->assertDatabaseHas('pacientes', ['rut' => '222222222', 'activo' => false]);
        $this->assertDatabaseHas('personas', ['rut' => '111111111', 'telefono' => '+56 9 87654321']);
        $this->assertDatabaseHas('personal_salud', ['rut' => '222222222', 'activo' => true]);
        $this->assertDatabaseHas('personas_autorizadas', ['persona_autorizada_id' => $authorizedPersonId, 'activo' => true]);
        $this->assertDatabaseHas('programas_salud', ['programa_id' => $program['programa_id'], 'nombre' => 'Programa API actualizado', 'activo' => false]);
        $this->assertDatabaseHas('usuarios', ['rut' => '111111111', 'activo' => false]);
    }

    public function test_existing_role_rules_and_validation_errors_are_preserved(): void
    {
        $user = Usuario::query()->findOrFail('12345674');
        $technicianRole = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $user->rut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $user->rut, 'rol_id' => $technicianRole]);
        $this->actingAs($user);

        $this->postJson('/api/v1/patients', [])->assertForbidden();
        $this->getJson('/api/v1/users')->assertForbidden();
        $this->postJson('/api/v1/programs', [])->assertForbidden();

        $admin = Usuario::query()->findOrFail('12345674');
        DB::table('usuario_rol')->where('usuario_rut', $admin->rut)->delete();
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $admin->rut,
            'rol_id' => $this->testSystemRoleId,
        ]);
        $this->actingAs($admin);

        $this->postJson('/api/v1/patients', ['rut' => 'bad-rut'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rut', 'nombre', 'apellidoPaterno', 'apellidoMaterno']);
    }

    public function test_program_affiliation_options_are_json_and_affiliations_are_read_only_api_resources(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $technicianRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $technicianRoleId]);
        DB::table('usuarios')->where('rut', '12345674')->update(['sede_id' => $siteId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));

        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $programId = DB::table('programas_salud')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Programa API de afiliación',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addMonth()->toDateString(),
            'activo' => true,
        ]);
        DB::table('programa_productos')->insert([
            'programa_id' => $programId,
            'producto_id' => $productId,
            'cantidad_maxima' => 25,
        ]);
        $programPublicId = (string) DB::table('programas_salud')->where('programa_id', $programId)->value('public_id');
        $options = $this->getJson(route('api.v1.programs.enrollment-options', ['programPublicId' => $programPublicId]))
            ->assertOk()
            ->assertJsonPath('data.program.public_id', $programPublicId)
            ->assertJsonPath('data.products.0.producto_id', $productId);
        $this->assertSame(25.0, (float) $options->json('data.products.0.cantidad_maxima'));

        $this->getJson('/api/v1/programs/affiliations')
            ->assertOk()
            ->assertJsonStructure(['data', 'meta', 'options' => ['allPrograms']]);

        $this->postJson('/api/v1/programs/affiliations', [])->assertMethodNotAllowed();
        $this->assertDatabaseCount('paciente_programa', 0);
    }

    private function signedRecordUrl(string $routeName, string $section, string $publicId, string $parameter): string
    {
        $request = request();
        $request->setUserResolver(static fn () => auth()->user());
        $request->setLaravelSession(app('session.store'));

        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            $section,
            $publicId,
            [$parameter => $publicId],
            $request
        );
    }
}
