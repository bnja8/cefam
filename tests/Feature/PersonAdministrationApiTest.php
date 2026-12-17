<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SiteRoleTemplateService;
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

    public function test_patient_lookup_prefills_contact_and_consent_only_for_the_patient_form(): void
    {
        $this->actingAs(Usuario::findOrFail('12345674'));
        $rut = '123456785';
        DB::table('pacientes')->where('rut', $rut)->update([
            'email' => 'paciente@example.test',
            'email_consent_at' => now(),
        ]);

        $this->getJson(route('people.lookup', ['rut' => $rut, 'tipo' => 'pacientes']))->assertOk()
            ->assertJsonPath('records.pacientes.email', 'paciente@example.test')
            ->assertJsonPath('records.pacientes.email_consent', true)
            ->assertJsonMissingPath('records.pacientes.email_consent_at');

        $this->getJson(route('people.lookup', ['rut' => $rut, 'tipo' => 'personal_salud']))->assertOk()
            ->assertJsonMissingPath('records.pacientes.email')
            ->assertJsonMissingPath('records.pacientes.email_consent');
    }

    public function test_staff_account_actions_follow_the_site_and_prevent_duplicate_accounts(): void
    {
        $site = $this->anotherSite();
        $actor = '12345674';
        DB::table('usuarios')->where('rut', $actor)->update(['sede_id' => $site->sede_id]);
        $asRole = function (string $slug) use ($actor, $site): void {
            $role = DB::table('roles')->where('sede_id', $site->sede_id)->where('slug', $slug)->firstOrFail();
            DB::table('usuario_rol')->where('usuario_rut', $actor)->update(['rol_id' => $role->rol_id]);
            $this->actingAs(Usuario::findOrFail($actor));
        };
        $asRole('admin-sede-'.$site->sede_id);
        $list = route('professionals.index');
        $empty = $this->get($list)->assertOk()->assertSee('No se encontró personal')
            ->assertSee('Crear cuenta para esta sede');
        $this->get($empty->viewData('siteAccountUrl'))->assertOk()
            ->assertViewHas('activeSedeId', $site->sede_id);

        $rut = '123456785';
        $staff = DB::table('personal_salud')->where('rut', $rut);
        $staff->update(['sede_id' => $site->sede_id]);
        $page = $this->get($list)->assertOk();
        $link = $page->viewData('professionals')->first()->create_user_url;
        $page->assertSee($link);
        $form = $this->get($link)->assertOk()->assertViewHas('activeSedeId', $site->sede_id)
            ->assertSee('name="rut" value="'.$rut.'"', false);
        $this->postJson($form->viewData('usersStoreUrl'), [
            'rut' => $rut, 'password' => 'Clave-temporal-2026',
            'rol_id' => DB::table('roles')->where('sede_id', $site->sede_id)->where('nombre', 'Médico')->value('rol_id'),
        ])->assertCreated();
        $this->assertDatabaseHas('usuarios', ['rut' => $rut, 'sede_id' => $site->sede_id]);
        $this->get($list)->assertOk()->assertSee('Crear cuenta para esta sede')
            ->assertSee('disabled title="Esta persona ya tiene una cuenta vinculada."', false)
            ->assertViewHas('professionals', fn ($rows) => ! isset($rows->first()->create_user_url));

        $asRole('tecnico-farmaceutico-sede-'.$site->sede_id);
        $this->get($list)->assertOk()->assertDontSee('Crear cuenta');
    }

    public function test_gerencia_can_open_account_creation_for_each_selected_site_from_personnel(): void
    {
        $sites = [DB::table('sedes')->where('nombre', 'Sede Principal')->first(), $this->anotherSite()];
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update([
            'rol_id' => DB::table('roles')->where('slug', 'gerencia')->value('rol_id'),
        ]);
        $this->actingAs(Usuario::findOrFail('12345674'));
        foreach ($sites as $site) {
            $page = $this->getFollowingPaginationRedirects(route('professionals.index', ['sede_id' => $site->sede_id]))
                ->assertOk()->assertSee('Crear cuenta para esta sede');
            $this->get($page->viewData('siteAccountUrl'))->assertOk()->assertViewHas('activeSedeId', $site->sede_id);
        }
        DB::table('personal_salud')->where('rut', '123456785')->update(['activo' => false]);
        $this->get(route('professionals.index'))->assertOk()
            ->assertSee('disabled title="Activa el registro de personal antes de crear una cuenta."', false);
    }

    public function test_staff_lookup_returns_the_record_and_rejects_duplicate_registrations_across_sites(): void
    {
        $this->actingAs(Usuario::findOrFail('12345674'));
        $source = DB::table('sedes')->where('nombre', 'Sede Principal')->first();
        $target = $this->anotherSite();
        $rut = '123456785';
        DB::table('personal_salud')->where('rut', $rut)->update(['especialidad' => 'Pediatría']);
        $lookup = route('people.lookup', ['rut' => '12.345.678-5', 'tipo' => 'personal_salud']);
        $this->getJson($lookup)->assertOk()
            ->assertJsonPath('records.personal_salud.nombre', 'María')
            ->assertJsonPath('records.personal_salud.especialidad', 'Pediatría')
            ->assertJsonPath('records.personal_salud.tipo_profesional', 'Médico Cirujano')
            ->assertJsonPath('records.personal_salud.sede_public_id', $source->public_id)
            ->assertJsonPath('records.personal_salud.tiene_cuenta', false)
            ->assertJsonPath('conflict', 'Ya existe un registro de personal de salud con este RUT.');

        $role = DB::table('roles')->where('sede_id', $source->sede_id)->where('nombre', 'Médico')->value('rol_id');
        $this->postJson(route('users.store'), [
            'rut' => $rut, 'rol_id' => $role, 'password' => 'Clave-temporal-2026',
        ])->assertCreated()->assertJsonPath('data.personal_rut', $rut);

        $message = 'Este personal ya se encuentra en una sede activa. Solo Gerencia puede cambiarlo de sede.';
        $this->getJson($lookup)->assertOk()->assertJsonPath('conflict', $message)
            ->assertJsonPath('records.personal_salud.tiene_cuenta', true);
        $this->postJson(route('professionals.store'), [
            'rut' => '12.345.678-5', 'sede_public_id' => $target->public_id,
            'nombre' => 'Otra', 'apellidoPaterno' => 'Ficha', 'apellidoMaterno' => 'Duplicada',
            'tipo_profesional' => 'Enfermera', 'fecha_nacimiento' => '1990-01-01',
        ])->assertUnprocessable()->assertJsonPath('errors.rut.0', $message);

        $admin = DB::table('roles')->where('slug', 'admin-sede-'.$target->sede_id)->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $admin]);
        DB::table('usuarios')->where('rut', '12345674')->update(['sede_id' => $target->sede_id]);
        $this->actingAs(Usuario::findOrFail('12345674'));
        $this->getJson($lookup)->assertOk()->assertJsonPath('conflict', $message)
            ->assertJsonMissingPath('records.personal_salud.nombre')->assertJsonMissingPath('records.usuarios');
        $this->getJson(route('people.lookup', ['rut' => $rut, 'tipo' => 'usuarios']))
            ->assertOk()->assertJsonPath('conflict', $message)->assertJsonMissingPath('records.usuarios')
            ->assertJsonMissingPath('staffIdentity');
        $this->postJson(route('users.store'), [
            'rut' => $rut, 'rol_id' => $admin, 'password' => 'Clave-temporal-2026',
        ])->assertUnprocessable()->assertJsonPath('errors.rut.0', $message);
        $this->assertDatabaseHas('personal_salud', ['rut' => $rut, 'sede_id' => $source->sede_id, 'usuario_rut' => $rut]);
    }

    public function test_account_conflict_keeps_visible_staff_details_without_linking_across_sites(): void
    {
        $this->actingAs(Usuario::findOrFail('12345674'));
        $staff = DB::table('personal_salud')->where('rut', '123456785')->first();
        $other = $this->anotherSite();
        DB::table('usuarios')->insert([
            'rut' => $staff->rut, 'persona_id' => $staff->persona_id, 'sede_id' => $other->sede_id,
            'public_id' => (string) Str::uuid(), 'password_hash' => bcrypt('Test-only-password'), 'activo' => true,
        ]);
        $lookup = route('people.lookup', ['rut' => '12.345.678-5', 'tipo' => 'usuarios']);
        $message = 'Este personal ya se encuentra en una sede activa. Solo Gerencia puede cambiarlo de sede.';
        $this->getJson($lookup)->assertOk()->assertJsonPath('conflict', $message)
            ->assertJsonMissingPath('records.usuarios')
            ->assertJsonPath('records.personal_salud.nombre', 'María')
            ->assertJsonPath('records.personal_salud.apellidoPaterno', 'González')
            ->assertJsonPath('records.personal_salud.apellidoMaterno', 'López')
            ->assertJsonPath('records.personal_salud.fecha_nacimiento', '1958-03-12')
            ->assertJsonPath('records.personal_salud.telefono', '912345678');

        $third = $this->anotherSite('Sede adicional');
        $this->withSession(['active_sede_id' => $third->sede_id])->getJson($lookup)
            ->assertOk()->assertJsonPath('conflict', $message)
            ->assertJsonMissingPath('records.personal_salud')->assertJsonMissingPath('records.usuarios')
            ->assertJsonPath('staffIdentity.nombre', 'María');
        $this->assertDatabaseHas('personal_salud', ['rut' => $staff->rut, 'usuario_rut' => null, 'sede_id' => $staff->sede_id]);
        $this->assertDatabaseHas('usuarios', ['rut' => $staff->rut, 'sede_id' => $other->sede_id]);
    }

    public function test_an_account_created_first_can_only_be_registered_as_staff_at_its_own_site(): void
    {
        $this->actingAs(Usuario::findOrFail('12345674'));
        $source = DB::table('sedes')->where('nombre', 'Sede Principal')->first();
        $target = $this->anotherSite();
        $identity = [
            'rut' => '11.111.111-1', 'nombre' => 'Prueba', 'apellidoPaterno' => 'Cuenta',
            'apellidoMaterno' => 'Local', 'fecha_nacimiento' => '1990-01-01',
        ];
        $this->postJson(route('users.store'), $identity + [
            'rol_id' => DB::table('roles')->where('sede_id', $source->sede_id)->where('nombre', 'Médico')->value('rol_id'),
            'password' => 'Clave-temporal-2026',
        ])->assertCreated()->assertJsonPath('data.personal_rut', null);

        $staff = $identity + ['tipo_profesional' => 'Médico General'];
        $this->getJson(route('people.lookup', [
            'rut' => $identity['rut'], 'tipo' => 'personal_salud', 'sede_public_id' => $target->public_id,
        ]))->assertOk()->assertJsonMissingPath('records.usuarios')
            ->assertJsonPath('conflict', 'Este personal ya se encuentra en una sede activa. Solo Gerencia puede cambiarlo de sede.');
        $this->postJson(route('professionals.store'), $staff + ['sede_public_id' => $target->public_id])
            ->assertUnprocessable()->assertJsonValidationErrors('rut');
        $this->postJson(route('professionals.store'), $staff + ['sede_public_id' => $source->public_id])
            ->assertCreated()->assertJsonPath('data.cuenta_vinculada', true);
        $this->assertDatabaseHas('personal_salud', ['rut' => '111111111', 'usuario_rut' => '111111111', 'sede_id' => $source->sede_id]);
    }

    public function test_only_institutional_gerencia_can_transfer_staff_and_their_account_with_a_destination_role(): void
    {
        $this->actingAs(Usuario::findOrFail('12345674'));
        $source = DB::table('sedes')->where('nombre', 'Sede Principal')->first();
        $target = $this->anotherSite();
        $staff = DB::table('personal_salud')->where('rut', '123456785')->first();
        $sourceRole = DB::table('roles')->where('sede_id', $source->sede_id)->where('nombre', 'Médico')->value('rol_id');
        $targetRole = DB::table('roles')->where('sede_id', $target->sede_id)->where('nombre', 'Médico')->value('rol_id');
        $accountId = $this->postJson(route('users.store'), [
            'rut' => $staff->rut, 'rol_id' => $sourceRole, 'password' => 'Clave-temporal-2026',
        ])->assertCreated()->json('data.public_id');
        $staffUrl = fn ($action) => $this->signedRecordUrl('professionals.'.$action, 'personal', $staff->public_id, 'professionalPublicId');
        $userUrl = fn ($action) => $this->signedRecordUrl('users.'.$action, 'usuarios', $accountId, 'userPublicId');
        $data = [
            'rut' => $staff->rut, 'nombre' => 'María', 'apellidoPaterno' => 'González', 'apellidoMaterno' => 'López',
            'fecha_nacimiento' => '1958-03-12', 'tipo_profesional' => 'Médico Cirujano', 'activo' => true,
            'sede_public_id' => $target->public_id,
        ];
        $this->getJson($staffUrl('edit'))->assertOk()->assertJsonPath('options.canChooseSede', false);
        $this->putJson($staffUrl('update'), $data)->assertUnprocessable()->assertJsonValidationErrors('sede_public_id');
        $this->putJson($userUrl('update'), $data)->assertUnprocessable()->assertJsonValidationErrors('sede_public_id');

        $gerencia = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $gerencia]);
        $this->actingAs(Usuario::findOrFail('12345674'))->withSession(['auditor_site_id' => $source->sede_id]);
        $this->putJson($staffUrl('update'), $data)->assertUnprocessable()->assertJsonValidationErrors('sede_public_id');
        session()->forget(['auditor_site_id', 'auditor_role_id']);
        $this->get($staffUrl('edit'))->assertOk()->assertSee('name="rol_destino_id"', false);
        $this->putJson($staffUrl('update'), $data + ['rol_destino_id' => $sourceRole])
            ->assertUnprocessable()->assertJsonValidationErrors('rol_destino_id');
        $this->assertDatabaseHas('usuarios', ['rut' => $staff->rut, 'sede_id' => $source->sede_id]);
        $this->putJson($staffUrl('update'), $data + ['rol_destino_id' => $targetRole])->assertOk();
        $this->assertDatabaseHas('personal_salud', ['rut' => $staff->rut, 'sede_id' => $target->sede_id, 'usuario_rut' => $staff->rut]);
        $this->assertDatabaseHas('usuarios', ['rut' => $staff->rut, 'sede_id' => $target->sede_id, 'auth_session_version' => 1]);
        $this->assertDatabaseHas('usuario_rol', ['usuario_rut' => $staff->rut, 'rol_id' => $targetRole]);
        $this->assertDatabaseMissing('usuario_rol', ['usuario_rut' => $staff->rut, 'rol_id' => $sourceRole]);

        $this->get($userUrl('edit'))->assertOk()->assertSee('name="rol_destino_id"', false);
        $data['sede_public_id'] = $source->public_id;
        $this->putJson($userUrl('update'), $data + ['rol_destino_id' => $sourceRole])->assertOk();
        $this->assertDatabaseHas('personal_salud', ['rut' => $staff->rut, 'sede_id' => $source->sede_id]);
        $this->assertDatabaseHas('usuarios', ['rut' => $staff->rut, 'sede_id' => $source->sede_id, 'auth_session_version' => 2]);
    }

    private function anotherSite(string $name = 'Sede destino'): object
    {
        $city = DB::table('ciudades')->first();
        $id = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(), 'nombre' => $name, 'activa' => true,
            'region_id' => $city->region_id, 'ciudad_id' => $city->ciudad_id, 'calle' => 'Calle 123',
        ]);
        app(SiteRoleTemplateService::class)->provisionForSite($id);

        return DB::table('sedes')->where('sede_id', $id)->first();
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
