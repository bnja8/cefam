<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class InstitutionalManagementAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Institutional-test-password-2026']);
        $this->seed();
    }

    public function test_new_site_is_created_with_pharmacy_roles_and_default_permissions(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $originalSiteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->assertPharmacyRolesExistForSite($originalSiteId);
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');

        $this->actingAs($gerencia)->post(route('sedes.store'), [
            'nombre' => 'Sede con roles de farmacia',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Avenida de prueba 100',
            'rut' => '111111111',
            'nombre_administrador' => 'Admin',
            'apellido_paterno_administrador' => 'Sede',
            'apellido_materno_administrador' => 'Prueba',
            'password_administrador' => 'Password-Admin-Sede-2026',
        ])->assertRedirect(route('sedes.index'));

        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede con roles de farmacia')->value('sede_id');
        $this->assertGreaterThan(0, $siteId);
        $this->assertPharmacyRolesExistForSite($siteId);
    }

    public function test_site_administrator_phone_field_has_a_fixed_mobile_prefix(): void
    {
        $this->actingAs(Usuario::query()->findOrFail('12345674'))
            ->get(route('sedes.create'))
            ->assertOk()
            ->assertSee('<span aria-hidden="true">+56 9</span>', false)
            ->assertSee('id="admin-sede-telefono"', false)
            ->assertSee('placeholder="12345678"', false)
            ->assertSee('maxlength="8"', false)
            ->assertDontSee('placeholder="+56 9 12345678"');
    }

    public function test_gerencia_can_create_sites_and_enter_audited_site_admin_mode(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $originalSiteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->assertPharmacyRolesExistForSite($originalSiteId);
        $gerenciaRoleId = (int) DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        $newPermissionIds = DB::table('permissions')
            ->whereIn('slug', ['sites.manage', 'sites.audit.enter', 'sites.scope_change'])
            ->pluck('permission_id');
        DB::table('permission_role')
            ->where('rol_id', $gerenciaRoleId)
            ->whereIn('permission_id', $newPermissionIds)
            ->delete();

        $this->actingAs($gerencia)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Panel de Control')
            ->assertSee('Todas las sedes')
            ->assertSee('Últimas entregas de hoy')
            ->assertSee('Salud del inventario')
            ->assertDontSee('Comparación por establecimientos')
            ->assertDontSee('Ámbito de consulta')
            ->assertDontSee('Registrar dispensación');

        $this->get(route('inventory.institutional'))
            ->assertOk()
            ->assertSeeInOrder(['Producto', 'Código', 'Unidad base', 'Total de red', 'Acciones'], false)
            ->assertDontSee('CEAFAM Cordillera Norte');
        $productId = DB::table('productos')->where('activo', true)->value('producto_id');
        if ($productId !== null) {
            $this->get(route('inventory.institutional.product-sites', $productId))
                ->assertOk()
                ->assertSee('Existencias por sede');
        }
        $this->get(route('reports.deliveries'))->assertOk()->assertSee('Sede');
        $this->get(route('inventory.index'))->assertForbidden();
        $this->assertTrue($gerencia->fresh()->hasPermission('sites.audit.enter'));
        $this->assertTrue($gerencia->fresh()->hasPermission('sites.manage'));
        $this->assertFalse($gerencia->fresh()->hasPermission('sites.scope_change'));
        $this->post(route('sedes.active'), ['sede_id' => $originalSiteId])->assertForbidden();
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');
        $this->post(route('sedes.store'), [
            'nombre' => 'Sede de prueba Gerencial',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Avenida de prueba 100',
            'rut' => '111111111',
            'nombre_administrador' => 'Admin',
            'apellido_paterno_administrador' => 'Sede',
            'apellido_materno_administrador' => 'Prueba',
            'password_administrador' => 'Password-Admin-Sede-2026',
        ])->assertRedirect(route('sedes.index'));
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede de prueba Gerencial')->value('sede_id');
        $this->assertGreaterThan(0, $siteId);
        $this->assertPharmacyRolesExistForSite($siteId);
        $this->assertDatabaseHas('usuarios', ['rut' => '111111111', 'sede_id' => $siteId]);
        $this->assertDatabaseHas('usuario_rol', [
            'usuario_rut' => '111111111',
            'rol_id' => (int) DB::table('roles')->where('sede_id', $siteId)->where('slug', 'admin-sede-'.$siteId)->value('rol_id'),
        ]);

        $this->get(route('sedes.index'))
            ->assertOk()
            ->assertSee('Ver sede')
            ->assertSee('Registrar sede')
            ->assertSee('Buscar sede')
            ->assertSee('Región')
            ->assertSee('Ciudad')
            ->assertDontSee('Calle y número *');
        $this->get(route('sedes.create'))
            ->assertOk()
            ->assertSee('Registrar sede')
            ->assertSee('Calle y número *')
            ->assertSee('Cuenta Administrador de sede')
            ->assertSee('Crear sede y administrador');

        $this->get($this->signedSiteRoute('sedes.show', $siteId))
            ->assertOk()
            ->assertSee('Edificios y boxes')
            ->assertSee('Roles y permisos')
            ->assertSee('Administrar esta sede')
            ->assertSee('Ingresar a sede');
        $this->post($this->signedSiteRoute('sedes.audit.enter', $siteId))
            ->assertRedirect(route('dashboard'));
        $this->assertSame($siteId, session('auditor_site_id'));
        $this->assertNull(session('active_sede_id'));
        $this->assertNull(session('consultation_sede_id'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Panel de Control')
            ->assertSee('Sede de prueba Gerencial')
            ->assertSee('Salir de Auditoría')
            ->assertSee('Auditor de sede')
            ->assertSee('Administración de sede')
            ->assertSee('Consultar usuarios')
            ->assertSee('Carro de Paro')
            ->assertSee('Consultar existencias de Carro de Paro y Unidosis')
            ->assertSee('Unidosis')
            ->assertSee('Preparar Unidosis')
            ->assertSee('Consultar preparaciones')
            ->assertSee('href="'.route('carts.usage.index').'"', false)
            ->assertSee('href="'.route('carts.index').'"', false)
            ->assertSee('href="'.route('carts.unidosis.create').'"', false)
            ->assertSee('href="'.route('carts.unidosis.index').'"', false)
            ->assertDontSee('Panel gerencial');
        $this->get(route('inventory.index'))->assertOk();
        $this->get(route('inventory.institutional'))->assertForbidden();
        $this->get(route('permissions.index'))
            ->assertOk()
            ->assertSee('Roles registrados')
            ->assertSee('Roles y permisos');
        $this->get(route('roles.create'))
            ->assertOk()
            ->assertSee('Permisos del rol')
            ->assertDontSee('Ingresar al modo Auditor de sede')
            ->assertDontSee('Consultar auditoría institucional');
        $this->post(route('roles.store'), [
            'nombre' => 'Rol creado en auditoría',
            'permissions' => ['inventory.view'],
        ])->assertRedirect();
        $this->assertDatabaseHas('roles', [
            'nombre' => 'Rol creado en auditoría',
            'sede_id' => $siteId,
        ]);
        $siteAdminRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)->where('slug', 'admin-sede-'.$siteId)->value('rol_id');
        $siteAdminPublicId = (string) DB::table('roles')->where('rol_id', $siteAdminRoleId)->value('public_id');
        $siteAdminPermissionUrl = app(RecordAccessService::class)->signedRoute(
            'roles.permissions.update',
            'roles',
            $siteAdminPublicId,
            ['rolePublicId' => $siteAdminPublicId],
            request()
        );
        $this->put($siteAdminPermissionUrl, ['permissions' => ['inventory.view']])->assertRedirect();
        $siteAdministrator = Usuario::query()->findOrFail('111111111');
        $this->assertTrue($siteAdministrator->hasPermission('inventory.view'));
        $this->assertFalse($siteAdministrator->hasPermission('recipes.create'));
        $this->assertTrue($siteAdministrator->hasPermission('users.manage'));
        $this->assertTrue($siteAdministrator->hasPermission('roles.manage'));
        $this->get($this->signedSiteRoute('facilities.show', $siteId))->assertOk();
        $this->get($this->signedSiteRoute('facilities.buildings.create', $siteId))
            ->assertOk()
            ->assertSee('Agregar edificio')
            ->assertSee('Nombre del edificio *');
        $this->get($this->signedSiteRoute('facilities.show', $originalSiteId))->assertNotFound();
        $this->get(route('users.create'))->assertOk();
        $siteAdministratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)->where('slug', 'admin-sede-'.$siteId)->value('rol_id');
        $this->post(route('users.store'), [
            'rut' => '105555555',
            'nombre' => 'Cuenta',
            'apellidoPaterno' => 'Auditoría',
            'apellidoMaterno' => 'Sede',
            'password' => 'Password-temporal-2026',
            'rol_id' => $siteAdministratorRoleId,
        ])->assertRedirect(route('users.index', ['sede_id' => $siteId]));
        $this->assertDatabaseHas('usuarios', [
            'rut' => '105555555',
            'sede_id' => $siteId,
        ]);
        $this->assertDatabaseHas('usuario_rol', [
            'usuario_rut' => '105555555',
            'rol_id' => $siteAdministratorRoleId,
        ]);
        $this->get(route('reports.controlled'))->assertForbidden();
        $this->post($this->signedSiteRoute('facilities.buildings.store', $siteId), [
            'nombre' => 'Edificio Auditoría',
            'descripcion' => 'Edificio creado desde auditoría',
        ])->assertRedirect();
        $this->assertDatabaseHas('edificios', [
            'sede_id' => $siteId,
            'nombre' => 'Edificio Auditoría',
        ]);

        $this->post(route('sedes.audit.exit'))
            ->assertRedirect(route('sedes.index'));
        $this->assertNull(session('auditor_site_id'));
        $this->get(route('permissions.index'))->assertForbidden();
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Panel de Control')
            ->assertSee('Todas las sedes')
            ->assertSee('Administración institucional')
            ->assertDontSee('Administración de sede');
        $this->get(route('sedes.index'))->assertOk();
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'INGRESO_AUDITORIA_SEDE',
            'entidad' => 'sedes',
            'resultado' => 'EXITOSO',
        ]);
    }

    public function test_gerencia_can_manage_a_site_without_entering_its_operational_context(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->actingAs($gerencia);
        $this->get(route('sedes.index'))->assertOk();

        $this->get($this->signedSiteRoute('sedes.show', $siteId))
            ->assertOk()
            ->assertSee('Administrar esta sede')
            ->assertSee('Ingresar a sede');
        $this->get($this->signedSiteRoute('facilities.show', $siteId))
            ->assertOk()
            ->assertSee('Roles y permisos')
            ->assertSee('Usuarios de la sede')
            ->assertSee('Crear cuenta');
        $this->get($this->signedSiteRoute('facilities.buildings.create', $siteId))
            ->assertOk()
            ->assertSee('Nombre del edificio *');
        $this->post($this->signedSiteRoute('facilities.buildings.store', $siteId), [
            'nombre' => 'Edificio gestionado sin ingresar',
            'descripcion' => 'Creado desde el panel institucional.',
        ])->assertRedirect();
        $buildingId = (int) DB::table('edificios')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Edificio gestionado sin ingresar')
            ->value('edificio_id');
        $this->post($this->signedBuildingRoute('facilities.boxes.store', $siteId, $buildingId), [
            'nombre' => 'Box gestionado sin ingresar',
            'descripcion' => 'Box creado desde el panel institucional.',
        ])->assertRedirect();
        $this->assertDatabaseHas('boxes', [
            'edificio_id' => $buildingId,
            'nombre' => 'Box gestionado sin ingresar',
        ]);
        $this->assertNull(session('auditor_site_id'));

        $this->get(route('permissions.index', ['sede_id' => $siteId]))
            ->assertOk()
            ->assertSee('Roles registrados');
        $this->get(route('permissions.index'))->assertForbidden();
        $this->get(route('roles.create', ['sede_id' => $siteId]))
            ->assertOk()
            ->assertSee('Registrar rol');
        $this->post(route('roles.store', ['sede_id' => $siteId]), [
            'nombre' => 'Rol gestionado sin ingresar',
            'permissions' => ['inventory.view'],
        ])->assertRedirect();
        $this->assertDatabaseHas('roles', [
            'nombre' => 'Rol gestionado sin ingresar',
            'sede_id' => $siteId,
        ]);

        $adminRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        $this->get(route('users.create', ['sede_id' => $siteId]))
            ->assertOk()
            ->assertSee('Crear cuenta de usuario')
            ->assertSee('name="sede_id" value="'.$siteId.'"', false);
        $this->post(route('users.store'), [
            'rut' => '105555555',
            'nombre' => 'Cuenta',
            'apellidoPaterno' => 'Gestionada',
            'apellidoMaterno' => 'Sin ingreso',
            'password' => 'Password-temporal-2026',
            'sede_id' => $siteId,
            'rol_id' => $adminRoleId,
        ])->assertRedirect(route('users.index', ['sede_id' => $siteId]));
        $this->assertDatabaseHas('usuarios', ['rut' => '105555555', 'sede_id' => $siteId]);
        $userPublicId = (string) DB::table('usuarios')->where('rut', '105555555')->value('public_id');
        $editUrl = app(RecordAccessService::class)->signedRoute(
            'users.edit',
            'usuarios',
            $userPublicId,
            ['userPublicId' => $userPublicId, 'sede_id' => $siteId],
            request()
        );
        $this->get($editUrl)->assertOk()->assertSee('Editar usuario');
        $updateUrl = app(RecordAccessService::class)->signedRoute(
            'users.update',
            'usuarios',
            $userPublicId,
            ['userPublicId' => $userPublicId, 'sede_id' => $siteId],
            request()
        );
        $this->put($updateUrl, [
            'rut' => '105555555',
            'nombre' => 'Cuenta editada',
            'apellidoPaterno' => 'Gestionada',
            'apellidoMaterno' => 'Sin ingreso',
            'rol_id' => $adminRoleId,
            'personal_rut' => null,
        ])->assertRedirect(route('users.index', ['sede_id' => $siteId]));
        $toggleUrl = app(RecordAccessService::class)->signedRoute(
            'users.toggle',
            'usuarios',
            $userPublicId,
            ['userPublicId' => $userPublicId, 'sede_id' => $siteId],
            request()
        );
        $this->patch($toggleUrl)->assertRedirect(route('users.index', ['sede_id' => $siteId]));
        $this->assertDatabaseHas('usuarios', ['rut' => '105555555', 'activo' => false]);
        $this->assertNull(session('auditor_site_id'));
    }

    public function test_gerencia_can_open_medical_queue_only_while_auditing_a_site(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        DB::table('personal_salud')->where('usuario_rut', $gerencia->rut)->delete();
        $this->actingAs($gerencia);
        $this->get(route('sedes.index'))->assertOk();

        $this->post($this->signedSiteRoute('sedes.audit.enter', $siteId))
            ->assertRedirect(route('dashboard'));
        $this->get(route('patients.consultations.queue'))
            ->assertOk()
            ->assertSee('Cola de atención médica');

        $this->post(route('sedes.audit.exit'))->assertRedirect(route('sedes.index'));
        $this->get(route('patients.consultations.queue'))->assertForbidden();
    }

    public function test_gerencia_can_download_csv_from_each_requested_report(): void
    {
        $this->actingAs(Usuario::query()->findOrFail('12345674'));

        foreach (['reports.deliveries', 'reports.stock', 'reports.movements', 'reports.controlled'] as $reportRoute) {
            $this->get(route($reportRoute))
                ->assertOk()
                ->assertSee('Descargar CSV');
        }

        foreach ([
            'entregas' => 'reporte-entregas.csv',
            'existencias' => 'reporte-existencias.csv',
            'movimientos' => 'reporte-inventario.csv',
            'controlados' => 'reporte-medicamentos-controlados.csv',
        ] as $type => $filename) {
            $this->get(route('reports.export', ['tipo' => $type]))->assertDownload($filename);
        }
    }

    public function test_personnel_list_can_be_filtered_by_an_available_site(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');
        $this->actingAs($gerencia)->post(route('sedes.store'), [
            'nombre' => 'Sede secundaria para filtro',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Calle de prueba 200',
            'rut' => '222222222',
            'nombre_administrador' => 'Admin',
            'apellido_paterno_administrador' => 'Filtro',
            'apellido_materno_administrador' => 'Sede',
            'password_administrador' => 'Password-Admin-Sede-2026',
        ])->assertRedirect(route('sedes.index'));
        $sites = DB::table('sedes')->where('activa', true)->orderBy('sede_id')->limit(2)->get(['sede_id']);
        $this->assertCount(2, $sites);
        foreach ([
            [$sites[0]->sede_id, 'PersonalPrimeraSede'],
            [$sites[1]->sede_id, 'PersonalSegundaSede'],
        ] as [$siteId, $name]) {
            DB::table('personal_salud')->insert([
                'rut' => $name === 'PersonalPrimeraSede' ? '707070701' : '707070719',
                'public_id' => (string) Str::uuid(),
                'nombre' => $name,
                'apellidoPaterno' => 'Filtro',
                'apellidoMaterno' => 'Sede',
                'tipo_profesional' => 'Enfermera',
                'creado_at' => now(),
                'activo' => true,
                'sede_id' => $siteId,
            ]);
        }

        $this->get(route('professionals.index', [
            'buscar' => 'Personal',
            'sede_id' => $sites[0]->sede_id,
        ]))
            ->assertOk()
            ->assertSee('PersonalPrimeraSede')
            ->assertDontSee('PersonalSegundaSede');
    }

    public function test_site_administrator_cannot_open_consolidated_inventory_or_change_working_site(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $roleId = (int) DB::table('roles')->where('slug', 'admin_sede')->value('rol_id');
        DB::table('usuarios')->insert([
            'rut' => '158765438',
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Administrador',
            'apellidoPaterno' => 'Local',
            'apellidoMaterno' => 'Prueba',
            'password_hash' => bcrypt('site-admin-test-password'),
            'activo' => true,
            'sede_id' => $siteId,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => '158765438', 'rol_id' => $roleId]);

        $administrator = Usuario::query()->findOrFail('158765438');
        $this->actingAs($administrator)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Panel de Control')
            ->assertSee('Sede Principal')
            ->assertSee('Administración de sede')
            ->assertSee('Roles y permisos')
            ->assertSee('Carro de Paro')
            ->assertSee('Consultar existencias de Carro de Paro y Unidosis')
            ->assertSee('Unidosis')
            ->assertSee('Preparar Unidosis')
            ->assertSee('Consultar preparaciones')
            ->assertSee('href="'.route('carts.usage.index').'"', false)
            ->assertSee('href="'.route('carts.index').'"', false)
            ->assertSee('href="'.route('carts.unidosis.create').'"', false)
            ->assertSee('href="'.route('carts.unidosis.index').'"', false)
            ->assertSee('href="'.route('permissions.index').'"', false)
            ->assertSee('Últimas entregas de hoy');
        $this->get(route('inventory.institutional'))->assertForbidden();
        $this->post(route('sedes.active'), ['sede_id' => $siteId])->assertForbidden();
    }

    public function test_site_administrator_can_manage_only_site_roles_and_cannot_grant_institutional_permissions(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Otra sede fuera del alcance local',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Calle de prueba 500',
            'activa' => true,
        ]);
        $siteAdminRoleId = (int) DB::table('roles')->where('slug', 'admin_sede')->value('rol_id');
        DB::table('usuarios')->insert([
            'rut' => '155555551',
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Administradora',
            'apellidoPaterno' => 'De Sede',
            'apellidoMaterno' => 'Prueba',
            'password_hash' => bcrypt('site-admin-role-test-password'),
            'activo' => true,
            'sede_id' => $siteId,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => '155555551', 'rol_id' => $siteAdminRoleId]);
        $administrator = Usuario::query()->findOrFail('155555551');
        $this->assertTrue($administrator->isSiteAdmin());
        $this->assertTrue($administrator->hasPermission('roles.view'));
        $this->assertTrue($administrator->hasPermission('roles.manage'));
        $this->assertTrue($administrator->hasPermission('patients.create'));
        $this->assertTrue($administrator->hasPermission('recipes.create'));
        $this->assertTrue($administrator->hasPermission('dispensations.create'));
        $this->assertTrue($administrator->hasPermission('carts.manage'));

        $this->actingAs($administrator)
            ->get(route('permissions.index'))
            ->assertOk()
            ->assertSee('Administración de sede')
            ->assertSee('Roles registrados');
        $this->get($this->signedSiteRoute('facilities.show', $otherSiteId))->assertNotFound();
        $this->get(route('permissions.index', ['sede_id' => $otherSiteId]))->assertNotFound();
        $this->get(route('roles.create'))
            ->assertOk()
            ->assertSee('Permisos del rol')
            ->assertSee('Consultar pacientes')
            ->assertSee('Registrar movimientos controlados')
            ->assertSee('Asignar permisos a roles')
            ->assertDontSee('Ingresar al modo Auditor de sede')
            ->assertDontSee('Cambiar ámbito de consulta institucional')
            ->assertDontSee('Consultar inventario consolidado')
            ->assertDontSee('Consultar auditoría institucional');

        $this->from(route('roles.create'))->post(route('roles.store'), [
            'nombre' => 'Rol local inválido',
            'permissions' => ['inventory.view', 'sites.audit.enter'],
        ])->assertSessionHasErrors('permissions.1');
        $this->from(route('roles.create'))->post(route('roles.store'), [
            'nombre' => 'Rol local protegido',
            'permissions' => ['permissions.manage'],
        ])->assertSessionHasErrors('permissions.0');
        $this->assertDatabaseMissing('roles', [
            'nombre' => 'Rol local inválido',
            'sede_id' => $siteId,
        ]);
        $this->assertDatabaseMissing('roles', [
            'nombre' => 'Rol local protegido',
            'sede_id' => $siteId,
        ]);

        $response = $this->post(route('roles.store'), [
            'nombre' => 'Farmacia auxiliar local',
            'permissions' => ['inventory.view'],
        ]);
        $response->assertRedirect();
        $roleId = (int) DB::table('roles')
            ->where('nombre', 'Farmacia auxiliar local')
            ->where('sede_id', $siteId)
            ->value('rol_id');
        $this->assertGreaterThan(0, $roleId);
        $this->assertDatabaseHas('permission_role', [
            'rol_id' => $roleId,
            'permission_id' => DB::table('permissions')->where('slug', 'inventory.view')->value('permission_id'),
        ]);
        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('Permisos de Farmacia auxiliar local')
            ->assertDontSee('Ingresar al modo Auditor de sede')
            ->assertDontSee('Consultar auditoría institucional');

        $this->get(route('users.create'))
            ->assertOk()
            ->assertSee('Farmacia auxiliar local');
    }

    public function test_site_record_urls_require_a_signed_session_context_and_public_uuid(): void
    {
        $manager = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede UUID de prueba',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Calle de prueba 700',
            'activa' => true,
        ]);
        $buildingId = DB::table('edificios')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Edificio con URL protegida',
            'activo' => true,
        ]);
        $otherBuildingId = DB::table('edificios')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $otherSiteId,
            'nombre' => 'Edificio de otra sede',
            'activo' => true,
        ]);
        $this->actingAs($manager);
        $this->get(route('dashboard'))->assertOk();

        $signedUrl = $this->signedSiteRoute('sedes.show', $siteId);
        $sitePublicId = (string) DB::table('sedes')->where('sede_id', $siteId)->value('public_id');
        $otherSitePublicId = (string) DB::table('sedes')->where('sede_id', $otherSiteId)->value('public_id');

        $this->get('/sedes/'.$siteId)->assertNotFound();
        $this->get(route('sedes.show', ['sitePublicId' => $sitePublicId]))->assertForbidden();
        $this->get($signedUrl)->assertOk()->assertSee('Sede Principal');

        $tamperedUrl = str_replace('/sedes/'.$sitePublicId, '/sedes/'.$otherSitePublicId, $signedUrl);
        $this->assertNotSame($signedUrl, $tamperedUrl);
        $this->get($tamperedUrl)->assertForbidden();

        $buildingUrl = $this->signedBuildingRoute('facilities.buildings.boxes', $siteId, $buildingId);
        $buildingPublicId = (string) DB::table('edificios')->where('edificio_id', $buildingId)->value('public_id');
        $otherBuildingPublicId = (string) DB::table('edificios')->where('edificio_id', $otherBuildingId)->value('public_id');
        $this->get($buildingUrl)->assertOk()->assertSee('Edificio con URL protegida');
        $this->get('/sedes/'.$siteId.'/edificios/'.$buildingId.'/boxes')->assertNotFound();
        $this->get('/sedes/'.$sitePublicId.'/edificios/'.$buildingId.'/boxes')->assertNotFound();

        $tamperedBuildingUrl = str_replace($buildingPublicId, $otherBuildingPublicId, $buildingUrl);
        $this->get($tamperedBuildingUrl)->assertForbidden();

        $crossSiteBuildingUrl = app(RecordAccessService::class)->signedRoute(
            'facilities.buildings.boxes',
            'edificios',
            $otherBuildingPublicId,
            [
                'sitePublicId' => $sitePublicId,
                'buildingPublicId' => $otherBuildingPublicId,
            ],
            request()
        );
        $this->get($crossSiteBuildingUrl)->assertNotFound();
    }

    private function signedSiteRoute(string $routeName, int $siteId): string
    {
        $publicId = (string) DB::table('sedes')->where('sede_id', $siteId)->value('public_id');

        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            'sedes',
            $publicId,
            ['sitePublicId' => $publicId],
            request()
        );
    }

    private function signedBuildingRoute(string $routeName, int $siteId, int $buildingId): string
    {
        $sitePublicId = (string) DB::table('sedes')->where('sede_id', $siteId)->value('public_id');
        $buildingPublicId = (string) DB::table('edificios')->where('edificio_id', $buildingId)->value('public_id');

        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            'edificios',
            $buildingPublicId,
            [
                'sitePublicId' => $sitePublicId,
                'buildingPublicId' => $buildingPublicId,
            ],
            request()
        );
    }

    private function assertPharmacyRolesExistForSite(int $siteId): void
    {
        foreach (['Químico Farmacéutico', 'Técnico Farmacéutico'] as $name) {
            $role = DB::table('roles')
                ->where('sede_id', $siteId)
                ->where('nombre', $name)
                ->first();

            $this->assertNotNull($role, "No se encontró el rol {$name} para la sede {$siteId}.");
            $this->assertTrue((bool) $role->activo);
            $this->assertEqualsCanonicalizing(
                PermissionCatalog::defaultsForRole($name),
                DB::table('permission_role')
                    ->join('permissions', 'permissions.permission_id', '=', 'permission_role.permission_id')
                    ->where('permission_role.rol_id', $role->rol_id)
                    ->pluck('permissions.slug')
                    ->all()
            );
        }
    }
}
