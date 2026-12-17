<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Modules\ModuleUserManagementService;
use App\Services\Records\RecordAccessService;
use App\Services\Reports\ReportQueryService;
use App\Services\Sedes\SedeManagementLinkService;
use App\Services\Sedes\SiteRoleTemplateService;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader;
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

    public function test_effective_permissions_are_reused_within_a_request(): void
    {
        $userRut = '12345674';
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $roleId = (int) DB::table('roles')->where('slug', 'tecnico-farmaceutico')->value('rol_id');
        DB::table('usuarios')->where('rut', $userRut)->update(['sede_id' => $siteId]);
        DB::table('usuario_rol')->where('usuario_rut', $userRut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $roleId]);

        $this->app->instance('request', HttpRequest::create('/'));
        $user = Usuario::query()->findOrFail($userRut);
        $this->actingAs($user);
        $queryCount = 0;
        DB::listen(function () use (&$queryCount): void {
            $queryCount++;
        });

        $permissions = $user->effectivePermissions();
        $queriesAfterFirstResolution = $queryCount;

        $this->assertNotEmpty($permissions);
        $this->assertSame($permissions, $user->effectivePermissions());
        $this->assertGreaterThan(0, $queriesAfterFirstResolution);
        $this->assertSame($queriesAfterFirstResolution, $queryCount);
    }

    public function test_auditor_permissions_are_recalculated_when_the_selected_role_changes(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $administratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        $warehouseRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Bodeguero')
            ->value('rol_id');

        $this->actingAs($gerencia);
        $request = HttpRequest::create('/');
        $request->setLaravelSession(app('session')->driver());
        $this->app->instance('request', $request);
        $request->session()->replace([
            'auditor_site_id' => $siteId,
            'auditor_role_id' => $administratorRoleId,
        ]);
        $user = $gerencia->fresh();

        $this->assertTrue($user->hasPermission('users.view'));

        $request->session()->put('auditor_role_id', $warehouseRoleId);

        $this->assertFalse($user->hasPermission('users.view'));
        $this->assertTrue($user->hasPermission('supplies.request'));
    }

    public function test_dashboard_prioritizes_clinical_queues_for_medical_staff(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $user = $this->assignDashboardRole('Médico', $siteId);
        $patientRut = (string) DB::table('pacientes')->value('rut');

        DB::table('ingresos_pacientes')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Prueba de tareas del panel.',
            'estado' => 'REGISTRADO',
            'registrado_por_rut' => $user->rut,
            'fecha_hora_ingreso' => now(),
        ]);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Tu jornada de hoy')
            ->assertSee('Evaluación inicial')
            ->assertSee('Atención médica')
            ->assertSee('1')
            ->assertDontSee('Stock crítico')
            ->assertDontSee('Salud del inventario');
    }

    public function test_dashboard_prioritizes_pharmacy_work_for_technicians(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $user = $this->assignDashboardRole('Técnico Farmacéutico', $siteId);

        $this->actingAs($user)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Tu jornada de hoy')
            ->assertSee('Registrar dispensación')
            ->assertSee('Registrar recepción de remesa')
            ->assertSee('Solicitar reposición')
            ->assertSee('Stock crítico')
            ->assertDontSee('Evaluación inicial')
            ->assertDontSee('Atención médica');
    }

    public function test_pharmacist_can_list_patients_without_intake_or_account_management_links(): void
    {
        $user = Usuario::query()->findOrFail('12345674');
        $user->sede_id = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $user->save();
        $user->roles()->sync([DB::table('roles')->where('slug', 'quimico-farmaceutico')->value('rol_id')]);

        $this->actingAs($user)->get(route('patients.index'))
            ->assertOk()
            ->assertSee('Ficha de Paciente')
            ->assertDontSee('Registrar ingreso')
            ->assertDontSee('href="'.route('users.index').'"', false);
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
            'fecha_nacimiento_administrador' => '1985-01-01',
            'password_administrador' => 'Password-Admin-Sede-2026',
        ])->assertRedirect(route('sedes.index'));

        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede con roles de farmacia')->value('sede_id');
        $this->assertGreaterThan(0, $siteId);
        $this->assertPharmacyRolesExistForSite($siteId, true);
    }

    public function test_site_role_template_provisioning_preserves_existing_custom_permissions(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $warehouseRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Bodeguero')
            ->value('rol_id');
        $requestPermissionId = (int) DB::table('permissions')->where('slug', 'supplies.request')->value('permission_id');
        $customPermissionId = (int) DB::table('permissions')->where('slug', 'reports.view')->value('permission_id');

        DB::table('permission_role')
            ->where('rol_id', $warehouseRoleId)
            ->where('permission_id', $requestPermissionId)
            ->delete();
        DB::table('permission_role')->insertOrIgnore([
            'rol_id' => $warehouseRoleId,
            'permission_id' => $customPermissionId,
        ]);
        $permissionCount = DB::table('permission_role')->where('rol_id', $warehouseRoleId)->count();

        app(SiteRoleTemplateService::class)->provisionForSite($siteId);

        $this->assertDatabaseMissing('permission_role', [
            'rol_id' => $warehouseRoleId,
            'permission_id' => $requestPermissionId,
        ]);
        $this->assertDatabaseHas('permission_role', [
            'rol_id' => $warehouseRoleId,
            'permission_id' => $customPermissionId,
        ]);
        $this->assertSame($permissionCount, DB::table('permission_role')->where('rol_id', $warehouseRoleId)->count());
    }

    public function test_migration_retires_legacy_defaults_preserves_custom_roles_and_uses_tens_as_fallback(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $userWithAllowedRoleRut = '12345674';
        $userWithoutAllowedRoleRut = '166666665';
        $userWithCustomRoleRut = '177777774';
        $quimicoRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'quimico-farmaceutico-sede-'.$siteId)
            ->value('rol_id');
        DB::table('usuario_rol')->insertOrIgnore([
            'usuario_rut' => $userWithAllowedRoleRut,
            'rol_id' => $quimicoRoleId,
        ]);
        foreach ([$userWithoutAllowedRoleRut, $userWithCustomRoleRut] as $userRut) {
            $this->insertCanonicalIdentity($userRut, 'Cuenta', 'Sin', 'Rol');
            DB::table('usuarios')->insert([
                'rut' => $userRut,
                'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
                'public_id' => (string) Str::uuid(),
                'password_hash' => bcrypt('legacy-role-test-password'),
                'activo' => true,
                'sede_id' => $siteId,
            ]);
        }

        $legacyRoleIds = [];
        foreach (['Enfermería', 'Personal Administrativo'] as $name) {
            $roleId = (int) DB::table('roles')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $siteId,
                'nombre' => $name,
                'descripcion' => 'Rol predeterminado anterior.',
                'slug' => Str::slug($name).'-sede-'.$siteId,
                'permissions_initialized' => true,
                'activo' => true,
            ]);
            $legacyRoleIds[] = $roleId;
            DB::table('usuario_rol')->insertOrIgnore([
                'usuario_rut' => $userWithAllowedRoleRut,
                'rol_id' => $roleId,
            ]);
            if ($name === 'Enfermería') {
                DB::table('usuario_rol')->insertOrIgnore([
                    'usuario_rut' => $userWithoutAllowedRoleRut,
                    'rol_id' => $roleId,
                ]);
                DB::table('usuario_rol')->insertOrIgnore([
                    'usuario_rut' => $userWithCustomRoleRut,
                    'rol_id' => $roleId,
                ]);
            }
        }

        $customRoleId = (int) DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Rol personalizado de prueba',
            'descripcion' => 'Rol personalizado conservado.',
            'slug' => 'rol-personalizado-de-prueba-sede-'.$siteId,
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $userWithCustomRoleRut,
            'rol_id' => $customRoleId,
        ]);

        $migration = require database_path('migrations/2026_12_27_000001_standardize_site_roles.php');
        $migration->up();
        $migration->up();

        $tensRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'tens-sede-'.$siteId)
            ->value('rol_id');
        $this->assertGreaterThan(0, $tensRoleId);
        $this->assertDatabaseHas('usuario_rol', [
            'usuario_rut' => $userWithAllowedRoleRut,
            'rol_id' => $quimicoRoleId,
        ]);
        $this->assertDatabaseMissing('usuario_rol', [
            'usuario_rut' => $userWithAllowedRoleRut,
            'rol_id' => $tensRoleId,
        ]);
        $this->assertDatabaseHas('usuario_rol', [
            'usuario_rut' => $userWithoutAllowedRoleRut,
            'rol_id' => $tensRoleId,
        ]);
        $this->assertDatabaseMissing('usuario_rol', [
            'usuario_rut' => $userWithCustomRoleRut,
            'rol_id' => $tensRoleId,
        ]);
        $this->assertDatabaseHas('roles', ['rol_id' => $customRoleId, 'activo' => true]);
        $this->assertDatabaseHas('usuario_rol', [
            'usuario_rut' => $userWithCustomRoleRut,
            'rol_id' => $customRoleId,
        ]);
        foreach ($legacyRoleIds as $roleId) {
            $this->assertDatabaseHas('roles', ['rol_id' => $roleId, 'activo' => false]);
            $this->assertDatabaseMissing('usuario_rol', [
                'usuario_rut' => $userWithAllowedRoleRut,
                'rol_id' => $roleId,
            ]);
            $this->assertDatabaseMissing('usuario_rol', [
                'usuario_rut' => $userWithCustomRoleRut,
                'rol_id' => $roleId,
            ]);
        }
        $this->assertSame(1, DB::table('usuario_rol')
            ->where('usuario_rut', $userWithoutAllowedRoleRut)
            ->where('rol_id', $tensRoleId)
            ->count());
    }

    public function test_audit_entry_adopts_the_existing_site_administrator_role(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $administratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        $permissionCount = DB::table('permission_role')->where('rol_id', $administratorRoleId)->count();
        $assignmentCount = DB::table('usuario_rol')->where('rol_id', $administratorRoleId)->count();

        DB::table('roles')->where('rol_id', $administratorRoleId)->update([
            'nombre' => 'Administrador',
            'slug' => 'administrador',
        ]);

        $this->actingAs($gerencia)->get(route('dashboard'))->assertOk();
        $signedAuditUrl = $this->signedSiteRoute('sedes.audit.enter', $siteId);
        $this->post($signedAuditUrl)
            ->assertRedirect(route('dashboard'));

        $this->assertSame($administratorRoleId, (int) session('auditor_role_id'));
        $this->assertDatabaseHas('roles', [
            'rol_id' => $administratorRoleId,
            'sede_id' => $siteId,
            'nombre' => 'Administrador de sede',
            'slug' => 'admin-sede-'.$siteId,
        ]);
        $this->assertSame($permissionCount, DB::table('permission_role')->where('rol_id', $administratorRoleId)->count());
        $this->assertSame($assignmentCount, DB::table('usuario_rol')->where('rol_id', $administratorRoleId)->count());
    }

    public function test_template_migration_refreshes_missing_gerencia_default_permissions(): void
    {
        $gerenciaRoleId = (int) DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        $permissionId = (int) DB::table('permissions')->where('slug', 'reports.export')->value('permission_id');
        DB::table('permission_role')
            ->where('rol_id', $gerenciaRoleId)
            ->where('permission_id', $permissionId)
            ->delete();

        $migration = require database_path('migrations/2026_12_24_000001_provision_default_site_role_templates.php');
        $migration->up();

        $this->assertDatabaseHas('permission_role', [
            'rol_id' => $gerenciaRoleId,
            'permission_id' => $permissionId,
        ]);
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

    public function test_gerencia_can_switch_the_audited_site_role_and_use_its_permissions(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');

        $this->actingAs($gerencia)->post(route('sedes.store'), [
            'nombre' => 'Sede para cambio de perfil',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Avenida de simulación 100',
            'rut' => '111111111',
            'nombre_administrador' => 'Admin',
            'apellido_paterno_administrador' => 'Sede',
            'apellido_materno_administrador' => 'Prueba',
            'fecha_nacimiento_administrador' => '1985-01-01',
            'password_administrador' => 'Password-Admin-Sede-2026',
        ])->assertRedirect(route('sedes.index'));

        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede para cambio de perfil')->value('sede_id');
        $administratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        $warehouseRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Bodeguero')
            ->value('rol_id');
        $physicianRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Médico')
            ->value('rol_id');

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('>Sedes</span>', false)
            ->assertSee('href="'.route('sedes.index').'"', false);
        $this->post($this->signedSiteRoute('sedes.audit.enter', $siteId))
            ->assertRedirect(route('dashboard'));
        $this->assertSame($administratorRoleId, (int) session('auditor_role_id'));
        $this->assertTrue($gerencia->fresh()->hasPermission('users.manage'));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Administrador de sede')
            ->assertSee('id="auditor-active-role"', false)
            ->assertSee('Sede para cambio de perfil');
        $this->get(route('users.index'))->assertOk();
        $this->get(route('controlled-ledger.index'))->assertOk();
        $this->get(route('controlled-ledger.create'))->assertOk();
        $this->get(route('controlled-ledger.reconcile.form'))->assertOk();

        $this->post(route('sedes.audit.role'), ['rol_id' => $warehouseRoleId])
            ->assertRedirect();
        $this->assertSame($warehouseRoleId, (int) session('auditor_role_id'));
        $this->assertTrue($gerencia->fresh()->hasPermission('supplies.request'));
        $this->assertFalse($gerencia->fresh()->hasPermission('users.view'));
        $this->get(route('supplies.requests.create'))->assertOk();
        $this->get(route('controlled-ledger.index'))->assertForbidden();
        $this->get(route('users.index'))->assertForbidden();
        $this->get(route('patients.index'))->assertForbidden();

        $this->post(route('sedes.audit.role'), ['rol_id' => $physicianRoleId])
            ->assertRedirect();
        $this->assertTrue($gerencia->fresh()->hasPermission('patients.consultations.attend'));
        $this->assertFalse($gerencia->fresh()->hasPermission('supplies.request'));
        $this->get(route('patients.index'))->assertOk();
        $this->get(route('supplies.requests.create'))->assertForbidden();

        $this->post(route('sedes.audit.role'), ['rol_id' => $warehouseRoleId])
            ->assertRedirect();
        $otherSiteRoleId = (int) DB::table('roles')
            ->where('sede_id', '<>', $siteId)
            ->where('activo', true)
            ->value('rol_id');
        if ($otherSiteRoleId > 0) {
            $this->post(route('sedes.audit.role'), ['rol_id' => $otherSiteRoleId])->assertNotFound();
            $this->assertSame($warehouseRoleId, (int) session('auditor_role_id'));
        }

        $this->post(route('sedes.audit.exit'))->assertRedirect(route('sedes.index'));
        $this->assertNull(session('auditor_site_id'));
        $this->assertNull(session('auditor_role_id'));
        $this->assertTrue($gerencia->fresh()->hasPermission('sites.audit.enter'));
        $roleChange = DB::table('auditoria')
            ->where('registro_id', $warehouseRoleId)
            ->where('accion', 'CAMBIO_ROL_AUDITORIA')
            ->first();
        $this->assertNotNull($roleChange);
        $this->assertSame('12345674', $roleChange->usuario_rut);
        $roleChangeDetails = json_decode($roleChange->detalle, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('auditoria_sede', $roleChangeDetails['modo_operacion']);
        $this->assertSame($siteId, $roleChangeDetails['sede_operativa_id']);
        $this->assertSame($warehouseRoleId, $roleChangeDetails['rol_operativo_id']);
        $this->assertDatabaseHas('auditoria', [
            'usuario_rut' => '12345674',
            'accion' => 'CAMBIO_ROL_AUDITORIA',
            'resultado' => 'EXITOSO',
        ]);
    }

    public function test_invalid_or_inactive_auditor_role_does_not_fall_back_to_site_administrator(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $warehouseRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Bodeguero')
            ->value('rol_id');

        $this->actingAs($gerencia)->withSession([
            'auditor_site_id' => $siteId,
            'auditor_role_id' => PHP_INT_MAX,
        ]);
        $this->assertFalse($gerencia->fresh()->hasPermission('users.view'));
        $this->get(route('users.index'))->assertForbidden();

        DB::table('roles')->where('rol_id', $warehouseRoleId)->update(['activo' => false]);
        $this->withSession([
            'auditor_site_id' => $siteId,
            'auditor_role_id' => $warehouseRoleId,
        ]);
        $this->assertFalse($gerencia->fresh()->hasPermission('users.view'));
        $this->get(route('users.index'))->assertForbidden();
    }

    public function test_gerencia_dashboard_summarizes_active_sites_and_respects_the_selected_period(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $main = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $secondary = DB::table('sedes')->insertGetId(['nombre' => 'Sede Norte de prueba', 'activa' => true, 'public_id' => (string) Str::uuid()]);
        $inactive = DB::table('sedes')->insertGetId(['nombre' => 'Sede inactiva de prueba', 'activa' => false, 'public_id' => (string) Str::uuid()]);
        $patientRut = DB::table('pacientes')->value('rut');
        $fileId = DB::table('fichas_pacientes')->where('paciente_rut', $patientRut)->value('ficha_id');

        foreach ([[$main, 0, 'CONFIRMADA'], [$secondary, 10, 'CONFIRMADA'], [$inactive, 0, 'CONFIRMADA'], [$main, 0, 'ANULADA']] as [$siteId, $daysAgo, $status]) {
            DB::table('entregas')->insert([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $siteId,
                'paciente_rut' => $patientRut,
                'ficha_id' => $fileId,
                'usuario_rut' => $gerencia->rut,
                'estado' => $status,
                'fecha_hora' => today()->subDays($daysAgo)->addHour(),
            ]);
        }
        DB::table('solicitudes_reposicion')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $secondary,
            'usuario_rut' => $gerencia->rut,
            'estado' => 'SOLICITADA',
        ]);

        $this->actingAs($gerencia)->get(route('dashboard'))
            ->assertOk()
            ->assertViewHas('activeSites', 2)
            ->assertViewHas('confirmedDeliveries', 1)
            ->assertViewHas('pendingReplenishments', 1)
            ->assertViewHas('sitesWithPendingWork', 1)
            ->assertSee('Prioridades de la red')
            ->assertSee('1 reposición por autorizar')
            ->assertSeeInOrder(['Comparación por establecimientos', 'Sede Norte de prueba', 'Sede Principal'])
            ->assertDontSee('Sede inactiva de prueba')
            ->assertDontSee((string) $patientRut);

        $this->get(route('dashboard', ['periodo_red' => 30]))
            ->assertOk()
            ->assertViewHas('confirmedDeliveries', 2)
            ->assertSee('Dispensaciones · 30 días');

        $this->getJson('/api/v1/dashboard')->assertOk()->assertJsonCount(0, 'data.deliveries');
        $this->from(route('dashboard'))->get(route('dashboard', ['periodo_red' => 14]))
            ->assertSessionHasErrors('periodo_red');
    }

    public function test_gerencia_can_create_sites_and_enter_audited_site_admin_mode(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $originalSiteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteLinks = app(SedeManagementLinkService::class);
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
            ->assertSee('Panel de Gerencia')
            ->assertSee('Resumen de la red')
            ->assertSee('Comparación por establecimientos')
            ->assertSee('Existencias consolidadas')
            ->assertDontSee('Últimas entregas de hoy')
            ->assertDontSee('Registrar dispensación');

        $this->get(route('inventory.institutional'))
            ->assertOk()
            ->assertSee('Existencias consolidadas')
            ->assertSee('Buscar producto o código')
            ->assertSee('data-live-search', false)
            ->assertSee('Todas las categorías')
            ->assertSeeInOrder(['PRODUCTO', 'CÓDIGO INTERNO', 'CATEGORÍA', 'STOCK REGISTRADO', 'DISPONIBLE', 'VENCIDO', 'BLOQUEADO'], false)
            ->assertSee('Ver sedes')
            ->assertDontSee('Registrar recepción')
            ->assertDontSee('CEAFAM Cordillera Norte');
        $product = DB::table('productos')->where('activo', true)->first([
            'producto_id',
            'nombre',
            'categoria_id',
            'tipo_control_legal',
        ]);
        if ($product !== null) {
            $this->get(route('inventory.institutional', [
                'buscar' => $product->nombre,
                'categoria_id' => $product->categoria_id,
                'psicotropico' => $product->tipo_control_legal === 'PSICOTROPICO' ? 'si' : 'no',
            ]))
                ->assertOk()
                ->assertViewHas('products', fn ($products) => $products->getCollection()->contains(
                    fn ($item) => $item->nombre === $product->nombre
                        && isset($item->cantidad_total, $item->cantidad_disponible, $item->cantidad_vencida, $item->cantidad_bloqueada)
                ));
            $partialName = Str::substr($product->nombre, 1, 5);
            $this->get(route('inventory.institutional', [
                    'buscar' => $partialName,
            ]))
                    ->assertOk()
                    ->assertViewHas('products', fn ($products) => $products->getCollection()->contains(
                        fn ($item) => $item->nombre === $product->nombre
                    ));
            $this->get(route('inventory.institutional.product-sites', $product->producto_id))
                ->assertOk()
                ->assertSee('Existencias por sede');
        }
        $this->get(route('reports.deliveries'))
            ->assertOk()
            ->assertSee('Entregas y dispensaciones confirmadas')
            ->assertSee('data-live-search', false)
            ->assertSee('Descargar Excel');
        $this->get(route('reports.stock'))->assertOk()->assertSee('Resumen de existencias por categoría');
        $this->get(route('reports.movements'))->assertOk();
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
            'fecha_nacimiento_administrador' => '1985-01-01',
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
            ->assertSee('Crear sede y administrador')
            ->assertSee('data-person-lookup', false)
            ->assertSee('data-person-create-site', false)
            ->assertSee('data-person-identity-field', false)
            ->assertSee('data-person-password-field', false)
            ->assertSee('name="nombre" value=', false)
            ->assertSee('name="nombre_administrador"', false)
            ->assertSee('data-person-field="nombre"', false);

        $this->getJson(route('people.lookup', [
            'rut' => '12345674',
            'tipo' => 'usuarios',
            'sede_creacion' => 1,
        ]))->assertOk()
            ->assertJsonPath('records.usuarios.rut', '12345674')
            ->assertJsonPath('records.usuarios.nombre', 'Administración');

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
            ->assertSee('Panel de sede')
            ->assertSee('Sede de prueba Gerencial')
            ->assertSee('Salir de Auditoría')
            ->assertSee('Administrador de sede')
            ->assertSee('Administración de sede')
            ->assertSee('Usuarios')
            ->assertDontSee('href="'.route('sedes.index').'"', false)
            ->assertSee('Carro de Paro')
            ->assertSee('Unidosis')
            ->assertSee('href="'.route('carts.index').'"', false)
            ->assertSee('href="'.route('carts.unidosis.create').'"', false)
            ->assertDontSee('Panel gerencial');
        $this->get(route('inventory.index'))->assertOk();
        $this->get(route('inventory.institutional'))->assertForbidden();
        $this->get(route('permissions.index'))
            ->assertOk()
            ->assertSee('Roles registrados')
            ->assertSee('Roles y permisos');
        $this->get(route('roles.create'))
            ->assertOk()
            ->assertSee('Permisos del rol');
        $this->post(route('roles.store'), [
            'nombre' => 'Rol creado en auditoría',
            'permissions' => ['inventory.view'],
        ])->assertRedirect();
        $this->assertDatabaseHas('roles', [
            'nombre' => 'Rol creado en auditoría',
            'sede_id' => $siteId,
        ]);
        $this->get($this->signedSiteRoute('facilities.show', $siteId))->assertOk();
        $this->get($this->signedSiteRoute('facilities.buildings.create', $siteId))
            ->assertOk()
            ->assertSee('Agregar edificio')
            ->assertSee('Nombre del edificio *');
        $this->get($this->signedSiteRoute('facilities.show', $originalSiteId))->assertNotFound();
        $this->get(route('users.create'))->assertOk();
        $siteAdministratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)->where('slug', 'admin-sede-'.$siteId)->value('rol_id');
        $creationResponse = $this->post(route('users.store'), [
            'rut' => '105555555',
            'nombre' => 'Cuenta',
            'apellidoPaterno' => 'Auditoría',
            'apellidoMaterno' => 'Sede',
            'fecha_nacimiento' => '1990-01-01',
            'password' => 'Password-temporal-2026',
            'rol_id' => $siteAdministratorRoleId,
        ])->assertRedirect();
        $usersIndexUrl = $creationResponse->headers->get('Location');
        $this->assertStringContainsString('sede='.$siteLinks->publicIdFor($siteId), $usersIndexUrl);
        $this->get($usersIndexUrl)->assertOk()->assertSee('Cuenta Auditoría');
        $this->assertDatabaseHas('usuarios', [
            'rut' => '105555555',
            'sede_id' => $siteId,
        ]);
        $this->assertDatabaseHas('usuario_rol', [
            'usuario_rut' => '105555555',
            'rol_id' => $siteAdministratorRoleId,
        ]);
        $this->get(route('reports.controlled'))->assertOk();
        $this->post($this->signedSiteRoute('facilities.buildings.store', $siteId), [
            'nombre' => 'Edificio Auditoría',
            'descripcion' => 'Edificio creado desde auditoría',
        ])->assertRedirect();
        $this->assertDatabaseHas('edificios', [
            'sede_id' => $siteId,
            'nombre' => 'Edificio Auditoría',
        ]);

        $siteAdminPublicId = (string) DB::table('roles')->where('rol_id', $siteAdministratorRoleId)->value('public_id');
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
        $this->assertFalse($gerencia->fresh()->hasPermission('facilities.view'));
        $this->assertTrue($gerencia->fresh()->hasPermission('inventory.view'));

        $this->post(route('sedes.audit.exit'))
            ->assertRedirect(route('sedes.index'));
        $this->assertNull(session('auditor_site_id'));
        $this->get(route('permissions.index'))->assertForbidden();
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Panel de Gerencia')
            ->assertSee('Resumen de la red')
            ->assertSee('Administración institucional')
            ->assertDontSee('Administración de sede');
        $this->get(route('sedes.index'))->assertOk();
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'INGRESO_AUDITORIA_SEDE',
            'entidad' => 'sedes',
            'resultado' => 'EXITOSO',
        ]);
    }

    public function test_gerencia_can_open_health_programs_from_the_institutional_sidebar(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');

        $this->actingAs($gerencia)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Programas de Salud')
            ->assertSee('Programas')
            ->assertDontSee('Consultar programas')
            ->assertSee('href="'.route('programs.index').'"', false)
            ->assertSeeInOrder(['Red de establecimientos', 'Sedes', 'Programas de Salud', 'Programas', 'Usuarios y personal'], false);

        $this->get(route('programs.index'))
            ->assertOk()
            ->assertSee(route('programs.create'), false);
    }

    public function test_gerencia_can_manage_a_site_without_entering_its_operational_context(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->actingAs($gerencia);
        $this->get(route('sedes.index'))
            ->assertOk()
            ->assertSee('data-live-search', false)
            ->assertSee('site-network-grid', false)
            ->assertSee('site-network-card', false);
        $this->get(route('sedes.index', ['buscar' => 'Principal']))
            ->assertOk()
            ->assertViewHas('sedes', fn ($sites) => $sites->contains(
                fn ($site) => $site->nombre === 'Sede Principal'
            ));

        $this->get($this->signedSiteRoute('sedes.show', $siteId))
            ->assertOk()
            ->assertSee('site-detail-metrics', false)
            ->assertSee('site-building-grid', false)
            ->assertSee('site-role-grid', false)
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
        $this->get($this->signedSiteRoute('facilities.show', $siteId))
            ->assertOk()
            ->assertSee('facility-overview', false)
            ->assertSee('facility-building-grid', false)
            ->assertSee('Edificio gestionado sin ingresar');
        $this->get($this->signedBuildingRoute('facilities.buildings.boxes', $siteId, $buildingId))
            ->assertOk()
            ->assertSee('facility-box-grid', false)
            ->assertSee('data-facility-box-row', false)
            ->assertDontSee('facility-building-banner', false)
            ->assertSee('Box gestionado sin ingresar');
        $this->assertNull(session('auditor_site_id'));

        $siteLinks = app(SedeManagementLinkService::class);
        $this->get($siteLinks->signedRoute('permissions.index', 'roles', $siteId, request()))
            ->assertOk()
            ->assertSee('Roles registrados')
            ->assertSee('Registrar rol');
        $this->get(route('permissions.index'))->assertForbidden();
        $this->get($siteLinks->signedRoute('roles.create', 'roles', $siteId, request()))
            ->assertOk()
            ->assertSee('Registrar rol');
        $this->post($siteLinks->signedRoute('roles.store', 'roles', $siteId, request()), [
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
        $personaId = $this->insertCanonicalIdentity('105555555', 'Personal', 'De Sede', 'Prueba');
        DB::table('personal_salud')->insert([
            'rut' => '105555555',
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'tipo_profesional' => 'TENS',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => $siteId,
        ]);
        $siteDetailResponse = $this->get($this->signedSiteRoute('sedes.show', $siteId))
            ->assertOk()
            ->assertSee('Crear cuenta para esta sede');
        preg_match('/href="([^"]+)"[^>]*>Crear cuenta para esta sede/', $siteDetailResponse->getContent(), $createLink);
        $this->assertArrayHasKey(1, $createLink);
        $createUserUrl = html_entity_decode($createLink[1], ENT_QUOTES | ENT_HTML5);
        $this->get(route('users.create', ['sede_id' => $siteId]))->assertNotFound();
        $createFormResponse = $this->get($createUserUrl)
            ->assertOk()
            ->assertSee('Crear cuenta de usuario')
            ->assertDontSee('name="sede_id"', false);
        preg_match('/data-person-lookup-url="([^"]+)"/', $createFormResponse->getContent(), $lookupLink);
        $this->assertArrayHasKey(1, $lookupLink);
        $lookupUrl = html_entity_decode($lookupLink[1], ENT_QUOTES | ENT_HTML5);
        $lookupUrl .= '&'.http_build_query(['rut' => '105555555', 'tipo' => 'usuarios']);
        $this->getJson($lookupUrl)
            ->assertOk()
            ->assertJsonPath('records.personal_salud.nombre', 'Personal')
            ->assertJsonPath('records.personal_salud.tiene_cuenta', false);
        $this->getJson($lookupUrl.'&sede_id='.$siteId)->assertNotFound();
        $invalidSignatureUrl = preg_replace('/signature=[^&]+/', 'signature=invalid', $lookupUrl);
        $this->getJson($invalidSignatureUrl)->assertForbidden();
        $this->getJson(route('people.lookup', ['rut' => '105555555', 'tipo' => 'usuarios']))
            ->assertOk()
            ->assertJsonMissingPath('records.personal_salud');

        $regionId = (int) DB::table('regiones')->value('region_id');
        $cityId = (int) DB::table('ciudades')->where('region_id', $regionId)->value('ciudad_id');
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede operativa cambiada durante la solicitud',
            'region_id' => $regionId,
            'ciudad_id' => $cityId,
            'calle' => 'Calle de prueba 900',
            'activa' => true,
        ]);
        $otherStaffRut = '10.000.013-K';
        $personaId = $this->insertCanonicalIdentity($otherStaffRut, 'Personal de Otra Sede', 'Fuera', 'Alcance');
        DB::table('personal_salud')->insert([
            'rut' => $otherStaffRut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'tipo_profesional' => 'TENS',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => $otherSiteId,
        ]);
        $otherSiteLookupUrl = $siteLinks->signedRoute('people.lookup', 'roles', $otherSiteId, request());
        $this->getJson($otherSiteLookupUrl.'&'.http_build_query([
            'rut' => $otherStaffRut,
            'tipo' => 'usuarios',
        ]))
            ->assertOk()
            ->assertJsonPath('records.personal_salud.nombre', 'Personal de Otra Sede');

        session(['auditor_site_id' => $otherSiteId]);
        $this->getJson($lookupUrl)->assertForbidden();
        session()->forget('auditor_site_id');

        $creationResponse = $this->post($siteLinks->signedRoute('users.store', 'usuarios', $siteId, request()), [
            'rut' => '105555555',
            'password' => 'Password-temporal-2026',
            'rol_id' => $adminRoleId,
        ])->assertRedirect();
        $this->assertDatabaseHas('usuarios', ['rut' => '105555555', 'sede_id' => $siteId]);
        $this->assertDatabaseHas('personal_salud', [
            'rut' => '105555555',
            'usuario_rut' => '105555555',
            'sede_id' => $siteId,
        ]);
        $this->get($creationResponse->headers->get('Location'))
            ->assertOk()
            ->assertSee('Personal De Sede Prueba');
        $userPublicId = (string) DB::table('usuarios')->where('rut', '105555555')->value('public_id');
        $sitePublicId = $siteLinks->publicIdFor($siteId);
        $editUrl = app(RecordAccessService::class)->signedRoute(
            'users.edit',
            'usuarios',
            $userPublicId,
            ['userPublicId' => $userPublicId, 'sede' => $sitePublicId],
            request()
        );
        $this->get($editUrl)->assertOk()->assertSee('Editar usuario');
        $updateUrl = app(RecordAccessService::class)->signedRoute(
            'users.update',
            'usuarios',
            $userPublicId,
            ['userPublicId' => $userPublicId, 'sede' => $sitePublicId],
            request()
        );
        $this->put($updateUrl, [
            'rut' => '105555555',
            'nombre' => 'Cuenta editada',
            'apellidoPaterno' => 'Gestionada',
            'apellidoMaterno' => 'Sin ingreso',
            'rol_id' => $adminRoleId,
            'personal_rut' => null,
        ])->assertRedirect();
        $toggleUrl = app(RecordAccessService::class)->signedRoute(
            'users.toggle',
            'usuarios',
            $userPublicId,
            ['userPublicId' => $userPublicId, 'sede' => $sitePublicId],
            request()
        );
        $sessionVersionBeforeDisable = (int) DB::table('usuarios')
            ->where('rut', '105555555')
            ->value('auth_session_version');
        $this->patch($toggleUrl)->assertRedirect();
        $this->assertDatabaseHas('usuarios', ['rut' => '105555555', 'activo' => false]);
        $this->assertDatabaseHas('usuarios', [
            'rut' => '105555555',
            'auth_session_version' => $sessionVersionBeforeDisable + 1,
        ]);
        $this->assertNull(session('auditor_site_id'));

        $this->travel(1)->day();
        $this->getJson($otherSiteLookupUrl.'&'.http_build_query([
            'rut' => '15.876.543-8',
            'tipo' => 'usuarios',
        ]))->assertForbidden();
        $this->travelBack();

        $sitesManagePermissionId = (int) DB::table('permissions')->where('slug', 'sites.manage')->value('permission_id');
        DB::table('permission_role')
            ->where('rol_id', DB::table('roles')->where('slug', 'gerencia')->value('rol_id'))
            ->where('permission_id', $sitesManagePermissionId)
            ->delete();
        $this->getJson($otherSiteLookupUrl.'&'.http_build_query([
            'rut' => '15.876.543-8',
            'tipo' => 'usuarios',
        ]))->assertForbidden();
    }

    public function test_gerencia_can_grant_inter_site_clinical_access_to_a_site_role(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteLinks = app(SedeManagementLinkService::class);
        $this->assertTrue($gerencia->isGerencia());
        $this->assertTrue($gerencia->hasPermission('sites.manage'));
        $this->assertNotNull($siteLinks->publicIdFor($siteId));
        $this->actingAs($gerencia);
        $this->get(route('dashboard'))->assertOk();

        $this->get($siteLinks->signedRoute('roles.create', 'roles', $siteId, request()))
            ->assertOk()
            ->assertSee('Consultar historial clínico institucional entre sedes');
        $this->post($siteLinks->signedRoute('roles.store', 'roles', $siteId, request()), [
            'nombre' => 'Rol clínico intersede',
            'permissions' => ['patients.clinical.inter_site.view'],
        ])->assertRedirect();

        $role = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Rol clínico intersede')
            ->first(['rol_id']);
        $this->assertNotNull($role);

        $this->assertDatabaseHas('permission_role', [
            'rol_id' => $role->rol_id,
            'permission_id' => DB::table('permissions')
                ->where('slug', 'patients.clinical.inter_site.view')
                ->value('permission_id'),
        ]);
    }

    public function test_gerencia_uses_only_the_selected_site_profile_while_auditing(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->actingAs($gerencia);
        $this->get(route('dashboard'))->assertOk();

        foreach ([
            'sites.view',
            'sites.manage',
            'sites.audit.enter',
            'users.view',
            'users.manage',
            'roles.view',
            'roles.manage',
            'facilities.manage',
            'inventory.view_consolidated',
            'reports.view',
            'reports.export',
            'dashboard.view',
        ] as $permission) {
            $this->assertTrue($gerencia->hasPermission($permission), "Gerencia debe conservar {$permission}.");
        }

        $this->post($this->signedSiteRoute('sedes.audit.enter', $siteId))
            ->assertRedirect(route('dashboard'));
        $this->assertTrue($gerencia->fresh()->hasPermission('patients.clinical.view'));
        $this->assertTrue($gerencia->fresh()->hasPermission('recipes.create'));
        $warehouseRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Bodeguero')
            ->value('rol_id');
        $this->post(route('sedes.audit.role'), ['rol_id' => $warehouseRoleId])->assertRedirect();

        foreach ([
            'patients.clinical.view',
            'patients.assessments.evaluate',
            'recipes.view',
            'recipes.create',
            'dispensations.view',
            'dispensations.create',
            'programs.manage',
            'controlled-ledger.view',
        ] as $permission) {
            $this->assertFalse($gerencia->fresh()->hasPermission($permission), "Bodeguero no debe heredar {$permission}.");
        }

        $this->assertTrue($gerencia->fresh()->hasPermission('supplies.request'));
        $this->get(route('patients.index'))->assertForbidden();
        $this->post(route('sedes.audit.exit'))->assertRedirect(route('sedes.index'));
    }

    public function test_medical_queue_access_follows_the_active_site_role(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        DB::table('personal_salud')->where('usuario_rut', $gerencia->rut)->delete();
        $this->actingAs($gerencia);
        $this->get(route('sedes.index'))->assertOk();

        $this->post($this->signedSiteRoute('sedes.audit.enter', $siteId))
            ->assertRedirect(route('dashboard'));
        $this->get(route('patients.consultations.queue'))->assertOk();

        $warehouseRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Bodeguero')
            ->value('rol_id');
        $this->post(route('sedes.audit.role'), ['rol_id' => $warehouseRoleId])->assertRedirect();
        $this->get(route('patients.consultations.queue'))->assertForbidden();

        $this->post(route('sedes.audit.exit'))->assertRedirect(route('sedes.index'));
        $this->get(route('patients.consultations.queue'))->assertForbidden();
    }

    public function test_gerencia_can_download_excel_from_each_requested_report(): void
    {
        $this->actingAs(Usuario::query()->findOrFail('12345674'));

        foreach (['reports.stock', 'reports.movements'] as $reportRoute) {
            $this->get(route($reportRoute))
                ->assertOk()
                ->assertSee('Descargar Excel');
        }
        $this->get(route('reports.deliveries'))
            ->assertOk()
            ->assertSee('Entregas y dispensaciones confirmadas')
            ->assertSee('Descargar Excel');
        $this->get(route('reports.controlled'))->assertForbidden();

        foreach ([
            'existencias' => 'reporte-existencias-por-lote.xlsx',
            'movimientos' => 'reporte-movimientos-inventario.xlsx',
        ] as $type => $filename) {
            $this->get(route('reports.export', ['tipo' => $type]))->assertDownload($filename);
        }
        $this->get(route('reports.export', ['tipo' => 'entregas']))
            ->assertDownload('reporte-entregas-dispensaciones.xlsx');
        $this->get(route('reports.export', ['tipo' => 'controlados']))->assertForbidden();
    }

    public function test_gerencia_inventory_report_and_export_are_consolidated_and_auditor_scope_is_site_limited(): void
    {
        $gerencia = Usuario::query()->findOrFail('12345674');
        $principalSiteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede sintética para informe consolidado',
            'activa' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $principalLocationId = DB::table('ubicaciones')->insertGetId([
            'sede_id' => $principalSiteId,
            'nombre' => 'Ubicación sintética principal para informe',
            'tipo' => 'BODEGA',
        ]);
        $otherLocationId = DB::table('ubicaciones')->insertGetId([
            'sede_id' => $otherSiteId,
            'nombre' => 'Ubicación sintética secundaria para informe',
            'tipo' => 'BODEGA',
        ]);
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $principalLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'GERENCIA-REPORT-PRINCIPAL',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        $otherLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'GERENCIA-REPORT-SECUNDARIA',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        DB::table('inventario')->insert([
            ['lote_id' => $principalLotId, 'ubicacion_id' => $principalLocationId, 'cantidad' => 3],
            ['lote_id' => $otherLotId, 'ubicacion_id' => $otherLocationId, 'cantidad' => 5],
        ]);

        $this->actingAs($gerencia);
        $this->get(route('dashboard'))->assertOk();
        $queries = app(ReportQueryService::class);
        $consolidatedRows = $queries->inventory()->get();
        $this->assertTrue($consolidatedRows->contains('numero_lote', 'GERENCIA-REPORT-PRINCIPAL'));
        $this->assertTrue($consolidatedRows->contains('numero_lote', 'GERENCIA-REPORT-SECUNDARIA'));
        $consolidatedExport = $this->get(route('reports.export', ['tipo' => 'existencias']))
            ->assertDownload('reporte-existencias-por-lote.xlsx');
        $consolidatedValues = $this->spreadsheetValues($consolidatedExport->streamedContent());
        $this->assertContains('GERENCIA-REPORT-PRINCIPAL', $consolidatedValues);
        $this->assertContains('GERENCIA-REPORT-SECUNDARIA', $consolidatedValues);

        $this->post($this->signedSiteRoute('sedes.audit.enter', $principalSiteId))
            ->assertRedirect(route('dashboard'));
        $auditedRows = $queries->inventory()->get();
        $this->assertTrue($auditedRows->contains('numero_lote', 'GERENCIA-REPORT-PRINCIPAL'));
        $this->assertFalse($auditedRows->contains('numero_lote', 'GERENCIA-REPORT-SECUNDARIA'));
        $auditedExport = $this->get(route('reports.export', ['tipo' => 'existencias']))
            ->assertDownload('reporte-existencias-por-lote.xlsx');
        $auditedValues = $this->spreadsheetValues($auditedExport->streamedContent());
        $this->assertContains('GERENCIA-REPORT-PRINCIPAL', $auditedValues);
        $this->assertNotContains('GERENCIA-REPORT-SECUNDARIA', $auditedValues);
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
            'fecha_nacimiento_administrador' => '1985-01-01',
            'password_administrador' => 'Password-Admin-Sede-2026',
        ])->assertRedirect(route('sedes.index'));
        $sites = DB::table('sedes')->where('activa', true)->orderBy('sede_id')->limit(2)->get(['sede_id']);
        $this->assertCount(2, $sites);
        foreach ([
            [$sites[0]->sede_id, 'PersonalPrimeraSede'],
            [$sites[1]->sede_id, 'PersonalSegundaSede'],
        ] as [$siteId, $name]) {
            $rut = $name === 'PersonalPrimeraSede' ? '707070701' : '707070719';
            $personaId = $this->insertCanonicalIdentity($rut, $name, 'Filtro', 'Sede');
            DB::table('personal_salud')->insert([
                'rut' => $rut,
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'tipo_profesional' => 'Enfermera',
                'creado_at' => now(),
                'activo' => true,
                'sede_id' => $siteId,
            ]);
        }

        $this->getFollowingPaginationRedirects(route('professionals.index', [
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
        $roleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        $this->insertCanonicalIdentity('158765438', 'Administrador', 'Local', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => '158765438',
            'persona_id' => DB::table('personas')->where('rut', '158765438')->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'password_hash' => bcrypt('site-admin-test-password'),
            'activo' => true,
            'sede_id' => $siteId,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => '158765438', 'rol_id' => $roleId]);

        $otherSiteId = DB::table('sedes')->insertGetId(['nombre' => 'Otra sede para comparar', 'activa' => true, 'public_id' => (string) Str::uuid()]);
        foreach ([$siteId, $otherSiteId] as $requestSite) {
            DB::table('solicitudes_reposicion')->insert([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $requestSite,
                'usuario_rut' => '158765438',
                'estado' => 'SOLICITADA',
            ]);
        }

        $administrator = Usuario::query()->findOrFail('158765438');
        $this->actingAs($administrator)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Panel de sede')
            ->assertSee('Pendientes de la sede')
            ->assertSee('Gestionar la sede')
            ->assertDontSee('Comparación por establecimientos')
            ->assertViewHas('siteOverview', fn (array $overview): bool => collect($overview['priorities'])->firstWhere('title', 'Reposición')['count'] === 1)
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

    public function test_system_admin_site_selector_uses_a_signed_lookup_url_for_each_site(): void
    {
        $roleId = DB::table('roles')->where('slug', 'admin_sistema')->value('rol_id');
        if ($roleId === null) {
            $roleId = DB::table('roles')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'nombre' => 'Administrador de sistema de prueba',
                'descripcion' => 'Acceso institucional de prueba',
                'slug' => 'admin_sistema',
                'permissions_initialized' => true,
                'activo' => true,
            ]);
        }
        $this->insertCanonicalIdentity('166666665', 'Administración', 'Institucional', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => '166666665',
            'persona_id' => DB::table('personas')->where('rut', '166666665')->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'password_hash' => bcrypt('System-admin-test-password-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => '166666665',
            'rol_id' => $roleId,
        ]);

        $site = DB::table('sedes')->where('nombre', 'Sede Principal')->first(['sede_id', 'public_id']);
        $response = $this->actingAs(Usuario::query()->findOrFail('166666665'))
            ->get(route('users.create'))
            ->assertOk();
        preg_match(
            '/<option value="'.(int) $site->sede_id.'" data-person-lookup-url="([^"]+)"/',
            $response->getContent(),
            $lookupLink
        );
        $this->assertArrayHasKey(1, $lookupLink);
        $lookupUrl = html_entity_decode($lookupLink[1], ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('sede='.$site->public_id, $lookupUrl);
        $this->assertStringContainsString('signature=', $lookupUrl);

        $this->getJson($lookupUrl.'&'.http_build_query([
            'rut' => '12.345.678-5',
            'tipo' => 'usuarios',
        ]))
            ->assertOk()
            ->assertJsonPath('records.personal_salud.nombre', 'María');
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
        $siteAdminRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        $personaId = $this->insertCanonicalIdentity('155555551', 'Administradora', 'De Sede', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => '155555551',
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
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
            ->assertSee('Roles registrados')
            ->assertSee('Administrador de sede')
            ->assertSee('Químico Farmacéutico')
            ->assertSee('Técnico Farmacéutico')
            ->assertSee('TENS')
            ->assertSee('Bodeguero')
            ->assertSee('Médico')
            ->assertDontSee('Enfermería')
            ->assertDontSee('Personal Administrativo');
        $localPersonaId = $this->insertCanonicalIdentity('15.876.543-8', 'Personal Local', 'De Sede', 'Prueba');
        DB::table('personal_salud')->insert([
            'rut' => '15.876.543-8',
            'persona_id' => $localPersonaId,
            'public_id' => (string) Str::uuid(),
            'tipo_profesional' => 'TENS',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => $siteId,
        ]);
        $remotePersonaId = $this->insertCanonicalIdentity('9.876.543-3', 'Personal Remoto', 'Otra', 'Sede');
        DB::table('personal_salud')->insert([
            'rut' => '9.876.543-3',
            'persona_id' => $remotePersonaId,
            'public_id' => (string) Str::uuid(),
            'tipo_profesional' => 'TENS',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => $otherSiteId,
        ]);
        $this->getJson(route('people.lookup', [
            'rut' => '15.876.543-8',
            'tipo' => 'usuarios',
        ]))
            ->assertOk()
            ->assertJsonPath('records.personal_salud.nombre', 'Personal Local');
        $this->getJson(route('people.lookup', [
            'rut' => '9.876.543-3',
            'tipo' => 'usuarios',
            'sede_id' => $otherSiteId,
        ]))->assertNotFound();
        $otherSiteLookupUrl = app(SedeManagementLinkService::class)
            ->signedRoute('people.lookup', 'roles', $otherSiteId, request());
        $this->getJson($otherSiteLookupUrl.'&'.http_build_query([
            'rut' => '9.876.543-3',
            'tipo' => 'usuarios',
        ]))->assertNotFound();
        $this->get($this->signedSiteRoute('facilities.show', $otherSiteId))->assertNotFound();
        $this->get(route('permissions.index', ['sede_id' => $otherSiteId]))->assertNotFound();
        $this->get(route('roles.create'))
            ->assertOk()
            ->assertSee('Permisos del rol');

        $tensRole = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'tens-sede-'.$siteId)
            ->first(['rol_id', 'public_id']);
        $tensPermissionUrl = app(RecordAccessService::class)->signedRoute(
            'roles.permissions.update',
            'roles',
            $tensRole->public_id,
            ['rolePublicId' => $tensRole->public_id],
            request()
        );
        $this->put($tensPermissionUrl, [
            'permissions' => ['patients.clinical.inter_site.view'],
        ])->assertSessionHasErrors('permissions.0');
        $this->assertDatabaseMissing('permission_role', [
            'rol_id' => $tensRole->rol_id,
            'permission_id' => DB::table('permissions')
                ->where('slug', 'patients.clinical.inter_site.view')
                ->value('permission_id'),
        ]);

        $customRoleId = (int) DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Rol local fuera de lista',
            'descripcion' => 'Rol heredado de prueba.',
            'slug' => 'rol-local-fuera-de-lista-sede-'.$siteId,
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        $customRole = DB::table('roles')->where('rol_id', $customRoleId)->first();
        $roleManagement = app(ModuleUserManagementService::class);
        $this->assertTrue($roleManagement->canAssignRole($customRole, $siteId));
        $this->assertEqualsCanonicalizing(
            [
                'Químico Farmacéutico',
                'Técnico Farmacéutico',
                'TENS',
                'Bodeguero',
                'Médico',
                'Rol local fuera de lista',
            ],
            $roleManagement->availableRoles(null, $siteId)->pluck('nombre')->all()
        );
        $this->get(route('permissions.index'))
            ->assertOk()
            ->assertSee('Rol local fuera de lista');
        $this->get(app(RecordAccessService::class)->signedRoute(
            'roles.permissions.show',
            'roles',
            $customRole->public_id,
            ['rolePublicId' => $customRole->public_id],
            request()
        ))->assertOk()
            ->assertSee('Permisos de Rol local fuera de lista');
        $this->post(route('roles.store'), [
            'nombre' => 'Otro rol personalizado',
            'permissions' => ['inventory.view'],
        ])->assertRedirect();
        $this->assertDatabaseHas('roles', [
            'nombre' => 'Otro rol personalizado',
            'sede_id' => $siteId,
        ]);
        $this->get(route('users.create'))
            ->assertOk()
            ->assertSee('Rol local fuera de lista')
            ->assertSee('Otro rol personalizado');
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

    private function insertCanonicalIdentity(
        string $rut,
        string $nombres,
        string $apellidoPaterno,
        string $apellidoMaterno
    ): int {
        if (DB::table('personas')->where('rut', $rut)->exists()) {
            return (int) DB::table('personas')->where('rut', $rut)->value('persona_id');
        }

        DB::table('personas')->insert([
            'rut' => $rut,
            'nombres' => $nombres,
            'apellido_paterno' => $apellidoPaterno,
            'apellido_materno' => $apellidoMaterno,
        ]);

        return (int) DB::table('personas')->where('rut', $rut)->value('persona_id');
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

    private function assignDashboardRole(string $roleName, int $siteId): Usuario
    {
        $user = Usuario::query()->findOrFail('12345674');
        $roleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', $roleName)
            ->value('rol_id');
        $this->assertGreaterThan(0, $roleId);

        DB::table('usuarios')->where('rut', $user->rut)->update(['sede_id' => $siteId]);
        DB::table('usuario_rol')->where('usuario_rut', $user->rut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $user->rut, 'rol_id' => $roleId]);

        return $user->fresh();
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

    private function spreadsheetValues(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cefam-report-xlsx-');
        if ($path === false) {
            throw new \RuntimeException('No fue posible preparar el archivo Excel de prueba.');
        }

        $reader = new Reader;
        $readerOpened = false;
        $values = [];

        try {
            if (file_put_contents($path, $content) === false) {
                throw new \RuntimeException('No fue posible guardar el archivo Excel de prueba.');
            }

            $reader->open($path);
            $readerOpened = true;
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $values = array_merge($values, $row->toArray());
                }
                break;
            }
        } finally {
            try {
                if ($readerOpened) {
                    $reader->close();
                }
            } finally {
                if (is_file($path) && ! unlink($path)) {
                    throw new \RuntimeException('No fue posible limpiar el archivo Excel de prueba.');
                }
            }
        }

        return $values;
    }

    private function assertPharmacyRolesExistForSite(int $siteId, bool $assertAllSiteRoles = false): void
    {
        $roleNames = ['Químico Farmacéutico', 'Técnico Farmacéutico'];
        if ($assertAllSiteRoles) {
            $roleNames = [
                'Administrador de sede',
                ...$roleNames,
                'TENS',
                'Bodeguero',
                'Médico',
            ];
        }

        foreach ($roleNames as $name) {
            $role = DB::table('roles')
                ->where('sede_id', $siteId)
                ->where('nombre', $name)
                ->first();

            $this->assertNotNull($role, "No se encontró el rol {$name} para la sede {$siteId}.");
            $this->assertTrue((bool) $role->activo);
            $permissionKey = $name === 'Administrador de sede' ? 'admin_sede' : $name;
            $this->assertEqualsCanonicalizing(
                PermissionCatalog::defaultsForRole($permissionKey),
                DB::table('permission_role')
                    ->join('permissions', 'permissions.permission_id', '=', 'permission_role.permission_id')
                    ->where('permission_role.rol_id', $role->rol_id)
                    ->pluck('permissions.slug')
                    ->all()
            );
        }

        if ($assertAllSiteRoles) {
            $this->assertEqualsCanonicalizing(
                $roleNames,
                DB::table('roles')->where('sede_id', $siteId)->where('activo', true)->pluck('nombre')->all()
            );
            $warehouseRole = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Bodeguero')->value('rol_id');
            $physicianRole = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Médico')->value('rol_id');
            $warehousePermissions = DB::table('permission_role')->join('permissions', 'permissions.permission_id', '=', 'permission_role.permission_id')->where('permission_role.rol_id', $warehouseRole)->pluck('permissions.slug')->all();
            $physicianPermissions = DB::table('permission_role')->join('permissions', 'permissions.permission_id', '=', 'permission_role.permission_id')->where('permission_role.rol_id', $physicianRole)->pluck('permissions.slug')->all();

            $this->assertContains('supplies.receive', $warehousePermissions);
            $this->assertNotContains('patients.clinical.view', $warehousePermissions);
            $this->assertContains('patients.consultations.attend', $physicianPermissions);
            $this->assertNotContains('supplies.receive', $physicianPermissions);
        }
    }
}
