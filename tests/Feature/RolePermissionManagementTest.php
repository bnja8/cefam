<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use App\Services\Reports\ReportQueryService;
use App\Services\Search\GlobalSearchService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RolePermissionManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_administrators_can_manage_roles_and_locked_permissions_cannot_be_granted(): void
    {
        $admin = $this->createUserWithRole('12345674', 'admin_sistema');
        $this->actingAs($admin)
            ->get('/permisos')
            ->assertOk()
            ->assertSee('Roles y permisos')
            ->assertSee('Registrar rol');
        $this->actingAs($admin)
            ->get(route('roles.create'))
            ->assertOk()
            ->assertSee('Nombre del rol *')
            ->assertSee('Descripción')
            ->assertSee('Permisos del rol')
            ->assertSee('Asigna solo los permisos necesarios')
            ->assertSee('Protegido')
            ->assertSee('data-permission-confirmation', false)
            ->assertSee('Confirmar y guardar')
            ->assertSee('data-permission-form', false);
        $this->actingAs($admin)
            ->get(route('roles.create'))
            ->assertSee('No hay cambios pendientes.')
            ->assertDontSee('Permisos seleccionados')
            ->assertDontSee('data-selected-permissions', false);
        $adminRoleId = DB::table('roles')->where('nombre', 'Administrador')->value('rol_id');
        $this->actingAs($admin)->patch($this->signedRoleRoute('roles.toggle', $adminRoleId))->assertForbidden();
        $this->assertDatabaseHas('roles', ['rol_id' => $adminRoleId, 'activo' => true]);

        $this->post('/roles', [
            'nombre' => 'Auxiliar',
            'descripcion' => 'Acceso acotado',
            'permissions' => ['patients.view', 'patients.create', 'users.manage'],
        ]);
        $roleId = DB::table('roles')->where('nombre', 'Auxiliar')->value('rol_id');
        $this->assertDatabaseHas('roles', ['rol_id' => $roleId, 'activo' => true]);
        $this->assertDatabaseHas('permission_role', [
            'rol_id' => $roleId,
            'permission_id' => DB::table('permissions')->where('slug', 'patients.view')->value('permission_id'),
        ]);
        $this->assertDatabaseMissing('permission_role', [
            'rol_id' => $roleId,
            'permission_id' => DB::table('permissions')->where('slug', 'users.manage')->value('permission_id'),
        ]);
        $this->get($this->signedRoleRoute('roles.permissions.show', $roleId))
            ->assertOk()
            ->assertSee('Permisos de Auxiliar')
            ->assertSee('Guardar permisos')
            ->assertSee('Principio de mínimo privilegio')
            ->assertSee('Consulta')
            ->assertSee('Acción')
            ->assertSee('No hay cambios pendientes.')
            ->assertDontSee('Permisos seleccionados')
            ->assertDontSee('data-selected-permissions', false)
            ->assertSee('data-permission-toggle', false)
            ->assertSee('Volver a revisar')
            ->assertSee('data-permission-confirmation', false);

        $this->actingAs($admin)->put($this->signedRoleRoute('roles.permissions.update', $roleId), [
            'permissions' => ['patients.view', 'patients.create', 'users.manage', 'permissions.manage'],
        ])->assertRedirect();

        $patientViewId = DB::table('permissions')->where('slug', 'patients.view')->value('permission_id');
        $patientCreateId = DB::table('permissions')->where('slug', 'patients.create')->value('permission_id');
        $usersManageId = DB::table('permissions')->where('slug', 'users.manage')->value('permission_id');
        $permissionsManageId = DB::table('permissions')->where('slug', 'permissions.manage')->value('permission_id');

        $this->assertDatabaseHas('permission_role', ['rol_id' => $roleId, 'permission_id' => $patientViewId]);
        $this->assertDatabaseHas('permission_role', ['rol_id' => $roleId, 'permission_id' => $patientCreateId]);
        $this->assertDatabaseMissing('permission_role', ['rol_id' => $roleId, 'permission_id' => $usersManageId]);
        $this->assertDatabaseMissing('permission_role', ['rol_id' => $roleId, 'permission_id' => $permissionsManageId]);

        $user = $this->createUserWithRole('158765438', 'Auxiliar', $roleId);
        $this->actingAs($user)->get('/pacientes')->assertOk();
        $this->actingAs($admin)->put($this->signedRoleRoute('roles.permissions.update', $roleId), [
            'permissions' => ['patients.view'],
        ])->assertRedirect()
            ->assertSessionHas('status', 'Permisos actualizados correctamente.');
        $this->actingAs($admin)
            ->get($this->signedRoleRoute('roles.permissions.show', $roleId))
            ->assertSee('Operación realizada con éxito.')
            ->assertSee('Permisos actualizados correctamente.')
            ->assertDontSee('Permisos del rol actualizados.');

        $this->actingAs(Usuario::query()->findOrFail($user->rut))
            ->get('/pacientes/crear')
            ->assertForbidden();

        $this->actingAs($user)->get('/permisos')->assertForbidden();
    }

    public function test_partial_navigation_returns_only_the_page_content(): void
    {
        $admin = $this->createUserWithRole('12345674', 'admin_sistema');
        $response = $this->actingAs($admin)->get(route('permissions.index'), [
            'X-Partial-Navigation' => 'true',
        ]);

        $response->assertOk()
            ->assertSee('data-partial-content', false)
            ->assertSee('data-page-route="permissions.index"', false)
            ->assertSee('Roles registrados')
            ->assertDontSee('<html', false)
            ->assertDontSee('sidebar-nav')
            ->assertDontSee('notification-menu');
    }

    public function test_deactivating_a_role_revokes_permissions_and_prevents_new_assignments(): void
    {
        $admin = $this->createUserWithRole('12345674', 'admin_sistema');
        $this->actingAs($admin)->post(route('roles.store'), [
            'nombre' => 'Rol temporal',
            'descripcion' => 'Acceso temporal',
            'permissions' => ['patients.view'],
        ])->assertRedirect();
        $roleId = DB::table('roles')->where('nombre', 'Rol temporal')->value('rol_id');
        $user = $this->createUserWithRole('158765438', 'Rol temporal', $roleId);

        $this->actingAs($user)->get(route('patients.index'))->assertOk();
        $this->actingAs($admin)
            ->patch($this->signedRoleRoute('roles.toggle', $roleId))
            ->assertRedirect(route('permissions.index'));
        $this->assertDatabaseHas('roles', ['rol_id' => $roleId, 'activo' => false]);
        $this->actingAs($user)->get(route('patients.index'))->assertForbidden();

        $this->actingAs($admin)
            ->get(route('users.create'))
            ->assertOk()
            ->assertDontSee('Rol temporal');
        $this->actingAs($admin)
            ->patch($this->signedRoleRoute('roles.toggle', $roleId))
            ->assertRedirect(route('permissions.index'));
        $this->actingAs($user)->get(route('patients.index'))->assertOk();
    }

    public function test_global_role_admin_can_manage_custom_site_roles_with_site_scoped_permissions(): void
    {
        $admin = $this->createUserWithRole('12345674', 'admin_sistema');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $roleId = (int) DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Rol heredado fuera de lista',
            'descripcion' => 'Rol local anterior.',
            'slug' => 'rol-heredado-fuera-de-lista-'.$siteId,
            'permissions_initialized' => true,
            'activo' => true,
        ]);

        $this->actingAs($admin)
            ->get(route('permissions.index'))
            ->assertOk()
            ->assertSee('Rol heredado fuera de lista');

        $rolePublicId = (string) DB::table('roles')->where('rol_id', $roleId)->value('public_id');
        $sitePublicId = (string) DB::table('sedes')->where('sede_id', $siteId)->value('public_id');
        $showUrl = app(RecordAccessService::class)->signedRoute(
            'roles.permissions.show',
            'roles',
            $rolePublicId,
            ['rolePublicId' => $rolePublicId, 'sede' => $sitePublicId],
            request()
        );
        $this->get($showUrl)
            ->assertOk()
            ->assertSee('Permisos de Rol heredado fuera de lista')
            ->assertDontSee('Consultar auditoría institucional');

        $toggleUrl = app(RecordAccessService::class)->signedRoute(
            'roles.toggle',
            'roles',
            $rolePublicId,
            ['rolePublicId' => $rolePublicId, 'sede' => $sitePublicId],
            request()
        );
        $this->patch($toggleUrl)->assertRedirect();
        $this->assertDatabaseHas('roles', ['rol_id' => $roleId, 'activo' => false]);
    }

    public function test_retired_site_defaults_are_hidden_without_hiding_custom_roles(): void
    {
        $admin = $this->createUserWithRole('12345674', 'admin_sistema');
        $site = DB::table('sedes')->where('nombre', 'Sede Principal')->first(['sede_id', 'public_id']);
        $siteId = (int) $site->sede_id;
        $sitePublicId = is_string($site->public_id) && Str::isUuid($site->public_id)
            ? $site->public_id
            : (string) Str::uuid();
        DB::table('sedes')->where('sede_id', $siteId)->update(['public_id' => $sitePublicId]);
        $legacyRoles = [
            ['Enfermería', 'enfermeria-sede-'.$siteId],
            ['Personal Administrativo', 'personal-administrativo-sede-'.$siteId],
        ];
        $legacyRolePublicIds = [];

        foreach ($legacyRoles as [$name, $slug]) {
            $legacyRoleId = (int) DB::table('roles')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $siteId,
                'nombre' => $name,
                'descripcion' => 'Perfil anterior.',
                'slug' => $slug,
                'permissions_initialized' => true,
                'activo' => false,
            ]);
            $legacyRolePublicIds[] = (string) DB::table('roles')
                ->where('rol_id', $legacyRoleId)
                ->value('public_id');
        }
        DB::table('roles')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Rol personalizado inactivo',
            'descripcion' => 'Rol local que se conserva.',
            'slug' => 'rol-personalizado-inactivo',
            'permissions_initialized' => true,
            'activo' => false,
        ]);

        $this->actingAs($admin)
            ->get(route('permissions.index'))
            ->assertOk()
            ->assertDontSee('Perfil anterior.')
            ->assertSee('Rol personalizado inactivo');

        foreach ($legacyRolePublicIds as $legacyRolePublicId) {
            $parameters = ['rolePublicId' => $legacyRolePublicId, 'sede' => $sitePublicId];
            $showUrl = app(RecordAccessService::class)->signedRoute(
                'roles.permissions.show',
                'roles',
                $legacyRolePublicId,
                $parameters,
                request()
            );
            $toggleUrl = app(RecordAccessService::class)->signedRoute(
                'roles.toggle',
                'roles',
                $legacyRolePublicId,
                $parameters,
                request()
            );

            $this->get($showUrl)->assertNotFound();
            $this->patch($toggleUrl)->assertNotFound();
        }
    }

    public function test_patient_list_exposes_programs_and_authorized_people_only_with_their_permissions(): void
    {
        config(['app.administrator_initial_password' => 'Patient-list-access-test-2026']);
        $this->seed();
        $this->seed(DemoDataSeeder::class);
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $patient = DB::table('pacientes')
            ->join('personas_autorizadas', 'personas_autorizadas.paciente_rut', '=', 'pacientes.rut')
            ->join('paciente_programa', 'paciente_programa.paciente_rut', '=', 'pacientes.rut')
            ->join('programas_salud', 'programas_salud.programa_id', '=', 'paciente_programa.programa_id')
            ->where('programas_salud.nombre', 'DEMO-Programa Cardiovascular')
            ->where('paciente_programa.activo', true)
            ->where('programas_salud.activo', true)
            ->whereDate('paciente_programa.fecha_inicio', '<=', now()->toDateString())
            ->where(function ($query) {
                $query->whereNull('paciente_programa.fecha_termino')
                    ->orWhereDate('paciente_programa.fecha_termino', '>=', now()->toDateString());
            })
            ->first([
                'pacientes.rut',
                'personas_autorizadas.rut as authorized_rut',
                'programas_salud.nombre as program_name',
            ]);
        $this->assertNotNull($patient);

        $patientViewer = $this->createUserWithPermissions(
            '180000001',
            'Patient list viewer',
            $siteId,
            ['patients.view']
        );
        $response = $this->actingAs($patientViewer)
            ->getJson(route('patients.index', ['buscar' => $patient->rut]))
            ->assertOk()
            ->assertJsonPath('options.activePrograms', [])
            ->assertDontSee($patient->authorized_rut)
            ->assertDontSee($patient->program_name);
        $patientData = collect($response->json('data'))->firstWhere('rut', $patient->rut);
        $this->assertNotNull($patientData);
        $this->assertSame([], $patientData['programas']);
        $this->assertSame([], $patientData['personas_autorizadas']);

        $this->actingAs($patientViewer)
            ->getJson(route('patients.index', ['programa_estado' => 'con_programa']))
            ->assertUnprocessable();
        $this->actingAs($patientViewer)
            ->getJson(route('patients.index', ['programa_id' => DB::table('programas_salud')->value('programa_id')]))
            ->assertUnprocessable();
        $htmlResponse = $this->actingAs($patientViewer)
            ->get(route('patients.index', ['buscar' => $patient->rut]));
        if ($htmlResponse->getStatusCode() === 302) {
            $htmlResponse = $this->actingAs($patientViewer)
                ->get((string) $htmlResponse->headers->get('Location'));
        }
        $htmlResponse
            ->assertOk()
            ->assertDontSee('Personas autorizadas')
            ->assertDontSee('Programa activo')
            ->assertDontSee($patient->authorized_rut)
            ->assertDontSee($patient->program_name);

        $programViewer = $this->createUserWithPermissions(
            '180000002',
            'Patient program viewer',
            $siteId,
            ['patients.view', 'programs.view']
        );
        $programResponse = $this->actingAs($programViewer)
            ->getJson(route('patients.index', ['buscar' => $patient->rut]))
            ->assertOk()
            ->assertSee($patient->program_name)
            ->assertDontSee($patient->authorized_rut);
        $programPatient = collect($programResponse->json('data'))->firstWhere('rut', $patient->rut);
        $this->assertSame($patient->program_name, $programPatient['programas'][0]['nombre']);
        $this->assertSame([], $programPatient['personas_autorizadas']);

        $authorizedPeopleViewer = $this->createUserWithPermissions(
            '180000003',
            'Authorized people viewer',
            $siteId,
            ['patients.view', 'authorized-people.view']
        );
        $authorizedResponse = $this->actingAs($authorizedPeopleViewer)
            ->getJson(route('patients.index', ['buscar' => $patient->rut]))
            ->assertOk()
            ->assertSee($patient->authorized_rut)
            ->assertDontSee($patient->program_name)
            ->assertJsonPath('options.activePrograms', []);
        $authorizedPatient = collect($authorizedResponse->json('data'))->firstWhere('rut', $patient->rut);
        $this->assertSame([], $authorizedPatient['programas']);
        $this->assertSame($patient->authorized_rut, $authorizedPatient['personas_autorizadas'][0]['rut']);
    }

    public function test_account_can_be_linked_to_and_unlinked_from_staff(): void
    {
        $admin = $this->createUserWithRole('12345674', 'admin_sistema');
        $adminRoleId = (int) DB::table('usuario_rol')->where('usuario_rut', $admin->rut)->value('rol_id');
        DB::table('permission_role')->insertOrIgnore([
            'rol_id' => $adminRoleId,
            'permission_id' => DB::table('permissions')->where('slug', 'users.manage')->value('permission_id'),
        ]);
        $sedeId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $roleId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('slug', 'tecnico-farmaceutico-sede-'.$sedeId)
            ->value('rol_id');
        if (! DB::table('personas')->where('rut', '158765438')->exists()) {
            DB::table('personas')->insert([
                'rut' => '158765438',
                'nombres' => 'Camila',
                'apellido_paterno' => 'Fuentes',
                'apellido_materno' => 'Soto',
            ]);
        }
        $staffPersonaId = DB::table('personas')->where('rut', '158765438')->value('persona_id');
        DB::table('personal_salud')->insert([
            'rut' => '158765438',
            'persona_id' => $staffPersonaId,
            'sede_id' => $sedeId,
            'tipo_profesional' => 'Técnico Farmacéutico',
            'activo' => true,
        ]);

        $createResponse = $this->actingAs($admin)
            ->withSession(['active_sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id')])
            ->post('/usuarios', [
                'rut' => '15.876.543-8',
                'nombre' => 'Ana',
                'apellidoPaterno' => 'Pérez',
                'apellidoMaterno' => 'Rojas',
                'rol_id' => $roleId,
                'personal_rut' => '123456785',
                'password' => 'temporary-password-2026',
            ]);
        $createResponse->assertSessionHasNoErrors();
        $this->assertSignedUsersRedirect($createResponse, (int) $sedeId);

        $this->assertDatabaseHas('personal_salud', [
            'rut' => '158765438',
            'usuario_rut' => '158765438',
        ]);

        $userPublicId = (string) DB::table('usuarios')->where('rut', '158765438')->value('public_id');
        $updateResponse = $this->put($this->signedUserRoute('users.update', $userPublicId), [
            'rut' => '158765438',
            'nombre' => 'Ana',
            'apellidoPaterno' => 'Pérez',
            'apellidoMaterno' => 'Rojas',
            'fecha_nacimiento' => '1990-01-01',
            'rol_id' => $roleId,
            'personal_rut' => '',
        ]);
        $this->assertSignedUsersRedirect($updateResponse, (int) $sedeId);

        $this->assertDatabaseHas('personal_salud', [
            'rut' => '158765438',
            'usuario_rut' => null,
        ]);
    }

    public function test_view_only_permission_does_not_grant_access_to_creation_screens(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Solo lectura',
            'descripcion' => 'Consulta de dispensaciones',
            'slug' => 'solo-lectura',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Solo lectura', $roleId);
        $viewPermissionId = DB::table('permissions')->where('slug', 'dispensations.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $viewPermissionId,
        ]);

        $user = Usuario::query()->findOrFail('158765438');
        $this->actingAs($user)->get(route('dispensations.index'))->assertForbidden();
        $this->actingAs($user)->get(route('dispensations.deliveries'))->assertOk();
    }

    public function test_sidebar_and_program_routes_follow_granted_permissions(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Consulta de programas',
            'descripcion' => 'Solo lectura de programas',
            'slug' => 'consulta-programas',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Consulta de programas', $roleId);
        $permissionId = DB::table('permissions')->where('slug', 'programs.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $permissionId,
        ]);

        $user = Usuario::query()->findOrFail('158765438');
        $this->actingAs($user)
            ->get(route('programs.index'))
            ->assertOk()
            ->assertSee('Programas de Salud')
            ->assertDontSee('Inicio / Panel de Control')
            ->assertDontSee('Pacientes inscritos')
            ->assertDontSee('Afiliar paciente');
        $this->actingAs($user)->get(route('programs.affiliations.index'))->assertForbidden();

        $affiliationsPermissionId = DB::table('permissions')->where('slug', 'programs.affiliations.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $affiliationsPermissionId,
        ]);
        $response = $this->actingAs($user)
            ->get(route('programs.affiliations.index'))
            ->assertOk()
            ->assertSee('afiliaciones-recientes');
        $this->assertSame(1, substr_count($response->getContent(), 'id="afiliaciones-recientes"'));
        $response->assertDontSee('>Pacientes inscritos</span>', false);
    }

    public function test_dashboard_sections_and_receipts_follow_granted_permissions(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Panel limitado',
            'descripcion' => 'Panel de control sin módulos operativos',
            'slug' => 'panel-limitado',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Panel limitado', $roleId);
        $dashboardPermissionId = DB::table('permissions')->where('slug', 'dashboard.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $dashboardPermissionId,
        ]);
        $user = Usuario::query()->findOrFail('158765438');

        $this->actingAs($user)
            ->get(route('dashboard', ['comprobante' => 1]))
            ->assertOk()
            ->assertSee('Panel de Control')
            ->assertDontSee('Accesos rápidos')
            ->assertDontSee('Últimas entregas de hoy')
            ->assertDontSee('delivery-order-dialog');

        $patientViewPermissionId = DB::table('permissions')->where('slug', 'patients.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $patientViewPermissionId,
        ]);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Buscar y gestionar pacientes')
            ->assertDontSee('Consultar y registrar recetas')
            ->assertDontSee('Últimas entregas de hoy')
            ->assertDontSee('Alertas operativas')
            ->assertDontSee('Próximos vencimientos')
            ->assertDontSee('Salud del inventario')
            ->assertDontSee('Productos más dispensados');
    }

    public function test_read_permissions_do_not_expose_other_submodule_lists_or_actions(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Consulta de catálogos',
            'descripcion' => 'Solo lectura de catálogos y remesas',
            'slug' => 'consulta-catalogos',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Consulta de catálogos', $roleId);
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', [
                'inventory.view',
                'inventory.products.view',
                'inventory.catalog.view',
                'supplies.view',
            ])
            ->pluck('permission_id');
        DB::table('permission_role')->insert(
            $permissionIds->map(static fn (int $permissionId): array => [
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ])->all()
        );
        $user = Usuario::query()->findOrFail('158765438');

        $this->actingAs($user)
            ->get(route('inventory.catalog'))
            ->assertOk()
            ->assertSee('Productos del catálogo')
            ->assertDontSee('Nuevo producto')
            ->assertDontSee('Editar');
        $this->actingAs($user)
            ->get(route('categories.index'))
            ->assertOk()
            ->assertSee('Categorías de productos')
            ->assertDontSee('Nueva categoría')
            ->assertDontSee('Editar');
        $this->actingAs($user)
            ->get(route('locations.index'))
            ->assertOk()
            ->assertDontSee('Agregar ubicación')
            ->assertDontSee('Editar');
        $this->actingAs($user)
            ->get(route('supplies.index'))
            ->assertOk()
            ->assertDontSee('Registrar recepción');
        $this->actingAs($user)->get(route('supplies.requests.index'))->assertForbidden();
        $requestsPermissionId = DB::table('permissions')->where('slug', 'supplies.requests.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $requestsPermissionId,
        ]);
        $this->actingAs($user)
            ->get(route('supplies.requests.index'))
            ->assertOk()
            ->assertDontSee('Solicitar reposición');
        $this->actingAs($user)->get(route('supplies.requests.create'))->assertForbidden();
    }

    public function test_reports_view_and_export_do_not_grant_controlled_movements_access(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Reportes generales',
            'descripcion' => 'Reportes no controlados',
            'slug' => 'reportes-generales',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Reportes generales', $roleId);
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', ['reports.view', 'reports.export'])
            ->pluck('permission_id');
        DB::table('permission_role')->insert(
            $permissionIds->map(static fn (int $permissionId): array => [
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ])->all()
        );
        $user = Usuario::query()->findOrFail('158765438');

        $this->actingAs($user)
            ->get(route('reports.deliveries'))
            ->assertForbidden();
        $this->actingAs($user)->get(route('reports.movements'))->assertOk();
        $this->actingAs($user)->get(route('reports.controlled'))->assertForbidden();
        $this->actingAs($user)
            ->get(route('reports.export', ['tipo' => 'controlados']))
            ->assertForbidden();
        $this->actingAs($user)
            ->get(route('reports.export', ['tipo' => 'entregas']))
            ->assertForbidden();
        $this->actingAs($user)->get(route('reports.export'))->assertDownload('reporte-movimientos-inventario.xlsx');

        $dispensationsPermissionId = DB::table('permissions')
            ->where('slug', 'dispensations.view')
            ->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $dispensationsPermissionId,
        ]);
        $this->actingAs($user)->get(route('reports.deliveries'))->assertOk();
        $this->actingAs($user)
            ->get(route('reports.export', ['tipo' => 'entregas']))
            ->assertDownload('reporte-entregas-dispensaciones.xlsx');
    }

    public function test_global_report_permissions_do_not_expose_inventory_without_a_site_scope(): void
    {
        config(['app.administrator_initial_password' => 'Report-scope-test-secret-2026']);
        $this->seed();
        $this->seed(DemoDataSeeder::class);
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->assertTrue(DB::table('inventario')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('ubicaciones.sede_id', $siteId)
            ->where('inventario.cantidad', '>', 0)
            ->exists());

        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Reportes globales sin sede',
            'descripcion' => 'Reportes sin alcance institucional asignado',
            'slug' => 'reportes-globales-sin-sede',
            'permissions_initialized' => true,
        ]);
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', ['reports.view', 'reports.export'])
            ->pluck('permission_id');
        DB::table('permission_role')->insert(
            $permissionIds->map(static fn (int $permissionId): array => [
                'rol_id' => $roleId,
                'permission_id' => $permissionId,
            ])->all()
        );
        $user = $this->createUserWithRole('158765439', 'Reportes globales sin sede', $roleId);

        $response = $this->actingAs($user)->getJson(route('reports.stock'))->assertOk();
        $categoryRows = $response->json('data.stockByCategory.data');
        $this->assertIsArray($categoryRows);
        $this->assertNotEmpty($categoryRows);
        $this->assertSame(0, array_sum(array_map(
            static fn (array $row): int => (int) $row['total'],
            $categoryRows
        )));

        $queries = app(ReportQueryService::class);
        $this->assertFalse($queries->deliveries([])->exists());
        $this->assertFalse($queries->inventory()->exists());
        $this->assertFalse($queries->expiring()->exists());
        $this->assertFalse($queries->movements([])->exists());
        $this->assertFalse($queries->controlledMovements([])->exists());
        $this->assertFalse($queries->kardex([])->exists());
        $this->assertFalse($queries->archivedInventory([])->exists());
        $this->actingAs($user)
            ->get(route('reports.export', ['tipo' => 'existencias']))
            ->assertDownload('reporte-existencias-por-lote.xlsx');
        foreach ([
            'movimientos' => 'reporte-movimientos-inventario.xlsx',
            'vencimientos' => 'reporte-lotes-vencidos-y-proximos.xlsx',
            'kardex' => 'reporte-kardex-movimientos.xlsx',
        ] as $type => $filename) {
            $this->actingAs($user)
                ->get(route('reports.export', ['tipo' => $type]))
                ->assertDownload($filename);
        }
        $this->actingAs($user)->get(route('reports.export', ['tipo' => 'entregas']))->assertForbidden();
        $this->actingAs($user)->get(route('reports.export', ['tipo' => 'controlados']))->assertForbidden();

        DB::table('usuarios')->where('rut', $user->rut)->update(['sede_id' => $siteId]);
        $siteUser = Usuario::query()->findOrFail($user->rut);
        $this->actingAs($siteUser);
        $this->assertTrue($queries->inventory()->exists());
    }

    public function test_global_search_returns_only_results_the_user_can_open(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Solo programas',
            'descripcion' => 'Consulta limitada a programas',
            'slug' => 'solo-programas',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Solo programas', $roleId);
        $permissionId = DB::table('permissions')->where('slug', 'programs.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $permissionId,
        ]);
        $patientRut = '123456785';
        $patientPublicId = (string) Str::uuid();
        if (! DB::table('personas')->where('rut', $patientRut)->exists()) {
            DB::table('personas')->insert([
                'rut' => $patientRut,
                'nombres' => 'Test',
                'apellido_paterno' => 'Patient',
                'apellido_materno' => 'Fixture',
                'fecha_nacimiento' => '1990-01-01',
            ]);
        }
        DB::table('pacientes')->insert([
            'rut' => $patientRut,
            'persona_id' => DB::table('personas')->where('rut', $patientRut)->value('persona_id'),
            'public_id' => $patientPublicId,
            'activo' => true,
        ]);
        app(PatientFileService::class)->ensureForPatient($patientRut);
        $fichaPublicId = (string) DB::table('fichas_pacientes')->where('paciente_rut', $patientRut)->value('public_id');

        $searchResults = [
            ['type' => 'patient', 'title' => 'Test Patient', 'detail' => $patientRut, 'identifier' => $patientRut, 'public_id' => $patientPublicId],
            ['type' => 'product', 'title' => 'Test Product', 'detail' => 'MED-001', 'identifier' => 'MED-001'],
            ['type' => 'lot', 'title' => 'LOT-001 · Test Product', 'detail' => 'MED-001 · Vence 01/01/2027', 'identifier' => 'LOT-001'],
        ];
        $this->mock(GlobalSearchService::class)
            ->shouldReceive('search')
            ->with('Camila')
            ->twice()
            ->andReturn($searchResults);

        $user = Usuario::query()->findOrFail('158765438');
        $this->actingAs($user)->getJson(route('search', ['q' => 'Camila']))->assertOk()->assertExactJson([]);

        $permissionId = DB::table('permissions')->where('slug', 'patients.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $permissionId,
        ]);
        $response = $this->actingAs($user)
            ->getJson(route('search', ['q' => 'Camila']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.tipo', 'Paciente');
        $url = $response->json('0.url');
        $this->assertSame(
            parse_url(route('patients.file', $fichaPublicId), PHP_URL_PATH),
            parse_url($url, PHP_URL_PATH)
        );
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertArrayHasKey('contexto', $query);
        $this->assertArrayHasKey('expires', $query);
        $this->assertArrayHasKey('signature', $query);
    }

    public function test_prescription_api_aliases_require_the_matching_recipe_permissions(): void
    {
        $roleId = DB::table('roles')->insertGetId([
            'nombre' => 'Consulta de recetas',
            'descripcion' => 'Solo lectura de recetas',
            'slug' => 'consulta-recetas',
            'permissions_initialized' => true,
        ]);
        $this->createUserWithRole('158765438', 'Consulta de recetas', $roleId);
        $permissionId = DB::table('permissions')->where('slug', 'recipes.view')->value('permission_id');
        DB::table('permission_role')->insert([
            'rol_id' => $roleId,
            'permission_id' => $permissionId,
        ]);
        $user = Usuario::query()->findOrFail('158765438');

        $this->actingAs($user)->getJson(route('api.v1.prescriptions.index'))->assertOk();
        $this->actingAs($user)->getJson(route('api.v1.prescriptions.options'))->assertForbidden();
        $this->actingAs($user)->getJson(route('api.v1.prescriptions.products', ['q' => 'am']))->assertForbidden();
        $patientPublicId = (string) Str::uuid();
        $storeUrl = app(RecordAccessService::class)->signedRoute(
            'api.v1.prescriptions.store',
            'pacientes',
            $patientPublicId,
            ['patientPublicId' => $patientPublicId],
            request()
        );
        $this->actingAs($user)->postJson($storeUrl, [])->assertForbidden();
    }

    private function createUserWithRole(string $rut, string $roleName, ?int $roleId = null): Usuario
    {
        $roleId ??= DB::table('roles')->where('nombre', $roleName)->value('rol_id');
        $roleId ??= DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => $roleName,
            'descripcion' => $roleName,
            'slug' => strtolower(str_replace(' ', '-', $roleName)),
            'permissions_initialized' => true,
        ]);

        if (! DB::table('personas')->where('rut', $rut)->exists()) {
            DB::table('personas')->insert([
                'rut' => $rut,
                'nombres' => 'Test',
                'apellido_paterno' => 'User',
                'apellido_materno' => 'Account',
            ]);
        }
        $personaId = DB::table('personas')->where('rut', $rut)->value('persona_id');
        DB::table('usuarios')->insert([
            'rut' => $rut,
            'persona_id' => $personaId,
            'password_hash' => Hash::make('test-password-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $rut, 'rol_id' => $roleId]);

        return Usuario::query()->findOrFail($rut);
    }

    private function createUserWithPermissions(string $rut, string $roleName, int $siteId, array $permissions): Usuario
    {
        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => $roleName,
            'descripcion' => $roleName,
            'slug' => Str::slug($roleName),
            'permissions_initialized' => true,
        ]);
        foreach ($permissions as $permission) {
            DB::table('permission_role')->insert([
                'rol_id' => $roleId,
                'permission_id' => DB::table('permissions')->where('slug', $permission)->value('permission_id'),
            ]);
        }
        $user = $this->createUserWithRole($rut, $roleName, $roleId);
        DB::table('usuarios')->where('rut', $rut)->update(['sede_id' => $siteId]);

        return Usuario::query()->findOrFail($user->rut);
    }

    private function assertSignedUsersRedirect(TestResponse $response, int $siteId): void
    {
        $location = (string) $response->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        $this->assertSame('/usuarios', parse_url($location, PHP_URL_PATH));
        $this->assertSame(
            (string) DB::table('sedes')->where('sede_id', $siteId)->value('public_id'),
            $query['sede'] ?? null
        );
        $this->assertArrayHasKey('signature', $query);
        $this->get($location)->assertOk();
    }

    private function signedRoleRoute(string $routeName, int $roleId): string
    {
        $publicId = (string) DB::table('roles')->where('rol_id', $roleId)->value('public_id');

        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            'roles',
            $publicId,
            ['rolePublicId' => $publicId],
            request()
        );
    }

    private function signedUserRoute(string $routeName, string $publicId): string
    {
        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            'usuarios',
            $publicId,
            ['userPublicId' => $publicId],
            request()
        );
    }
}
