<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Services\Modules\ModuleNavigation;
use App\Models\Rol;
use App\Models\Usuario;
use App\Providers\AppServiceProvider;
use App\Services\Alerts\StockAlertService;
use App\Services\Inventory\Catalog\ProductCatalogService;
use App\Services\Inventory\InventoryOperationService;
use App\Services\Inventory\InventoryStockService;
use App\Services\Patients\PatientFileService;
use App\Services\Records\RecordAccessService;
use App\Services\Reports\ReportQueryService;
use App\Support\Formatting\NumberFormat;
use App\Support\Inventory\InventoryQuantitySnapshot;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Database\Seeders\AdministratorSeeder;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;
use Tests\TestCase;

class FarmaciaFlowsTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_TEST_PASSWORD = 'Test-only-Admin-Password-2026';

    // Prepara los datos compartidos para las pruebas.
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => self::ADMIN_TEST_PASSWORD]);
        $this->seed();
        $testAdministratorRoleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'admin_sistema',
            'descripcion' => 'Administrador de pruebas',
            'slug' => 'admin_sistema',
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        DB::table('permission_role')->insert(
            DB::table('permissions')->pluck('permission_id')
                ->map(static fn (int $permissionId): array => [
                    'rol_id' => $testAdministratorRoleId,
                    'permission_id' => $permissionId,
                ])->all()
        );
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $testAdministratorRoleId]);
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $staffPersonaId = DB::table('personas')->where('rut', '12345674')->value('persona_id');
        DB::table('personal_salud')->insert([
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
            'creado_at' => now(),
            'public_id' => (string) Str::uuid(),
            'rut' => '12345674',
            'persona_id' => $staffPersonaId,
            'tipo_profesional' => 'Químico Farmacéutico',
            'usuario_rut' => '12345674',
            'activo' => true,
        ]);
        $this->withSession([
            'active_sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
        Storage::fake('local');
    }

    public function test_treatment_plan_from_menu_does_not_require_an_associated_intake(): void
    {
        $patient = $this->getJson(route('patients.api.search', ['q' => '123456785']))
            ->assertOk()
            ->json()[0];
        $patientRut = $patient['rut'];

        $this->get(route('treatments.create'))
            ->assertOk()
            ->assertSee('data-treatment-followup-select', false)
            ->assertDontSee('Atención asociada')
            ->assertDontSee('data-treatment-episode-select', false);

        $this->postJson(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'nombre' => 'Plan creado desde el menú',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Seguimiento del motivo de consulta',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'Mantener seguimiento clínico.']],
        ])->assertCreated();

        $this->assertDatabaseHas('tratamientos', [
            'paciente_rut' => $patientRut,
            'ingreso_id' => null,
            'responsable_rut' => '12345674',
            'nombre' => 'Plan creado desde el menú',
        ]);
    }

    private function createReceiptResolutionFixture(string $code, int $sedeId, ?int $locationId = null): array
    {
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = (int) DB::table('lotes')->where('producto_id', $productId)->value('lote_id');
        $locationId ??= (int) DB::table('ubicaciones')
            ->where('sede_id', $sedeId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        $shipmentId = DB::table('remesas')->insertGetId([
            'codigo_remesa' => $code.'-'.Str::uuid(),
            'origen' => 'Prueba de normalización de recepción',
            'fecha_recepcion' => now(),
            'usuario_rut' => Auth::id(),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
        ]);
        $detailId = DB::table('remesa_detalle')->insertGetId([
            'remesa_id' => $shipmentId,
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'numero_lote' => $code.'-'.Str::uuid(),
            'fecha_vencimiento' => today()->addYear()->toDateString(),
            'cantidad' => 2,
            'cantidad_aceptada' => 0,
            'cantidad_rechazada' => 0,
            'cantidad_cuarentena' => 2,
            'cantidad_excedente' => 0,
            'ubicacion_destino_id' => $locationId,
            'resultado_revision' => 'CUARENTENA',
            'motivo_cuarentena' => 'Inspección de prueba pendiente.',
        ]);

        return [
            'shipment' => DB::table('remesas')->where('remesa_id', $shipmentId)->first(),
            'detail' => DB::table('remesa_detalle')->where('remesa_detalle_id', $detailId)->first(),
        ];
    }

    public function test_treatment_list_opens_a_read_only_detail_page(): void
    {
        $patientRut = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $this->post(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'nombre' => 'Plan de solo lectura',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Revisar el detalle del plan.',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'Mantener control según indicación.']],
        ])->assertRedirect(route('treatments.index'));

        $index = $this->get(route('treatments.index'))
            ->assertOk()
            ->assertSee('>Ver</a>', false)
            ->assertDontSee('Ver / editar');
        $this->assertSame(1, preg_match('/href="([^"]+)"[^>]*>Ver<\/a>/', $index->getContent(), $match));

        $this->get(html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5))
            ->assertOk()
            ->assertSee('Detalle del plan de tratamiento')
            ->assertSee('Plan de solo lectura')
            ->assertSee('Mantener control según indicación.')
            ->assertDontSee('Editar plan de tratamiento')
            ->assertDontSee('Guardar cambios')
            ->assertDontSee('name="nombre"', false);
    }

    public function test_treatment_plan_reports_inactive_patient_separately_from_invalid_rut(): void
    {
        DB::table('pacientes')->where('rut', '123456785')->update(['activo' => false]);

        $this->postJson(route('treatments.store'), [
            'paciente_rut' => '123456785',
            'nombre' => 'Plan para paciente inactivo',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Prueba de validación',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'No debería guardarse.']],
        ])
            ->assertUnprocessable()
            ->assertJsonPath(
                'errors.paciente_rut.0',
                'El paciente seleccionado ya no está activo. Actualiza su ficha y vuelve a seleccionarlo.'
            );
    }

    public function test_treatment_plan_can_be_linked_as_followup_to_an_active_treatment(): void
    {
        $patient = $this->getJson(route('patients.api.search', ['q' => '123456785']))
            ->assertOk()
            ->json()[0];
        $patientRut = $patient['rut'];
        $basePlanName = 'Plan base para seguimiento';

        $this->postJson(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'nombre' => $basePlanName,
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Plan inicial',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'Indicación inicial.']],
        ])->assertCreated();

        $basePlanId = (int) DB::table('tratamientos')->where('nombre', $basePlanName)->value('tratamiento_id');

        $this->getJson(route('treatments.patient-options', ['paciente_rut' => $patientRut]))
            ->assertOk()
            ->assertJsonPath('tratamientos.0.tratamiento_id', $basePlanId);

        $this->postJson(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'tratamiento_origen_id' => $basePlanId,
            'nombre' => 'Seguimiento del plan base',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Continuar seguimiento del plan inicial',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'Revisar evolución del paciente.']],
        ])->assertCreated();

        $this->assertDatabaseHas('tratamientos', [
            'paciente_rut' => $patientRut,
            'tratamiento_origen_id' => $basePlanId,
            'nombre' => 'Seguimiento del plan base',
        ]);
    }

    public function test_treatment_plan_can_be_created_with_the_current_intake_associated(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $patientRut = '123456785';
        $timestamp = now()->toDateTimeString();
        $intakeId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'numero_ingreso' => 'ING-TEST-TREATMENT-CONTEXT',
            'sede_id' => $siteId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'PRIMERA_CONSULTA',
            'motivo_consulta' => 'Consulta de prueba',
            'estado' => 'EN_CONSULTA',
            'registrado_por_rut' => '12345674',
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        $this->get(route('treatments.create', ['ingreso_id' => $intakeId]))
            ->assertOk()
            ->assertSee('Paciente de la atención')
            ->assertSee('name="paciente_rut" value="'.$patientRut.'"', false)
            ->assertSee('name="ingreso_id" value="'.$intakeId.'"', false);

        $this->postJson(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'ingreso_id' => $intakeId,
            'nombre' => 'Plan asociado a consulta',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Seguimiento del motivo de consulta',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'Mantener seguimiento clínico.']],
        ])->assertCreated();

        $this->assertDatabaseHas('tratamientos', [
            'paciente_rut' => $patientRut,
            'ingreso_id' => $intakeId,
            'nombre' => 'Plan asociado a consulta',
        ]);
    }

    public function test_treatment_options_and_creation_resolve_a_formatted_patient_rut(): void
    {
        $formattedRut = '35.100.003-1';
        DB::table('personas')->insert([
            'rut' => $formattedRut,
            'nombres' => 'Paciente',
            'apellido_paterno' => 'RUT Formateado',
            'apellido_materno' => 'Tratamiento',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        $personaId = DB::table('personas')->where('rut', $formattedRut)->value('persona_id');
        DB::table('pacientes')->insert([
            'rut' => $formattedRut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'activo' => true,
        ]);
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $timestamp = now()->toDateTimeString();
        $intakeId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'numero_ingreso' => 'ING-TEST-FORMATTED-RUT',
            'sede_id' => $siteId,
            'paciente_rut' => $formattedRut,
            'tipo_atencion' => 'PRIMERA_CONSULTA',
            'motivo_consulta' => 'Consulta de prueba',
            'estado' => 'EN_CONSULTA',
            'registrado_por_rut' => '12345674',
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        $this->getJson(route('treatments.patient-options', ['paciente_rut' => '351000031']))
            ->assertOk()
            ->assertJsonPath('episodios.0.ingreso_id', $intakeId);

        $this->postJson(route('treatments.store'), [
            'paciente_rut' => '351000031',
            'nombre' => 'Plan para RUT heredado',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Verificar que el RUT heredado se resuelva correctamente.',
            'fecha_inicio' => now()->toDateString(),
            'indicaciones' => [['indicacion' => 'Mantener seguimiento.']],
        ])->assertCreated();

        $this->assertDatabaseHas('tratamientos', [
            'paciente_rut' => $formattedRut,
            'nombre' => 'Plan para RUT heredado',
        ]);
    }

    private function supplyReceiptMetadata(bool $linkedToRequest = false): array
    {
        $metadata = [
            'revision_tecnica' => [
                'producto_presentacion' => 1,
                'etiqueta' => 1,
                'lote_vencimiento' => 1,
                'cantidad' => 1,
                'integridad_envase' => 1,
                'embalaje' => 1,
                'documentacion' => 1,
                'transporte' => 1,
                'cadena_frio' => 1,
            ],
        ];
        if ($linkedToRequest) {
            return $metadata;
        }

        return array_merge($metadata, [
            'justificacion_sin_solicitud' => 'Recepción extraordinaria autorizada para pruebas.',
            'autoriza_sin_solicitud' => '1',
            'documentos' => [UploadedFile::fake()->create('respaldo.pdf', 12, 'application/pdf')],
        ]);
    }

    private function receiveViaInventoryService(array $data): void
    {
        app(InventoryOperationService::class)->receive($data, (string) Auth::id());
    }

    private function recipeStoreUrl(string $patientRut): string
    {
        $publicId = DB::table('pacientes')->where('rut', $patientRut)->value('public_id');

        return app(RecordAccessService::class)->signedRoute(
            'recipes.store',
            'pacientes',
            $publicId,
            ['patientPublicId' => $publicId]
        );
    }

    public function test_dashboard_prioritizes_operational_access_without_metric_cards(): void
    {
        $patientRut = (string) DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $product = DB::table('productos')->where('nombre', 'Amoxicilina 500 mg')->firstOrFail();
        $lot = DB::table('lotes')->where('producto_id', $product->producto_id)->firstOrFail();
        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => (int) session('active_sede_id'),
            'paciente_rut' => $patientRut,
            'usuario_rut' => (string) Auth::id(),
            'estado' => 'CONFIRMADA',
            'fecha_hora' => now(),
        ]);
        DB::table('entrega_detalle')->insert([
            'public_id' => (string) Str::uuid(),
            'entrega_id' => $deliveryId,
            'lote_id' => $lot->lote_id,
            'cantidad' => 1,
            'producto_nombre_snapshot' => $product->nombre,
            'unidad_base_codigo_snapshot' => 'comprimido',
            'cantidad_indicada_snapshot' => 1,
            'duracion_dias_snapshot' => 1,
            'numero_lote_snapshot' => $lot->numero_lote,
            'fecha_vencimiento_lote_snapshot' => $lot->fecha_vencimiento,
            'dosis' => '1 comprimido',
            'horario' => 'Cada 24 horas',
            'indicaciones' => 'Prueba de panel operacional.',
        ]);
        DB::table('ordenes_entrega')->insert([
            'public_id' => (string) Str::uuid(),
            'entrega_id' => $deliveryId,
            'numero_orden' => 'ORD-DASHBOARD-DELIVERY',
            'plantilla' => 'COMPROBANTE_FARMACIA_V1',
        ]);

        $response = $this->get(route('dashboard'));
        $response
            ->assertOk()
            ->assertSee('Panel de Control')
            ->assertSee('Saltar al contenido principal')
            ->assertSee('icono.jpg?v=', false)
            ->assertSee('id="main-content"', false)
            ->assertSee('aria-current="page"', false)
            ->assertDontSee('id="global-search"', false)
            ->assertSee('id="sidebar-toggle"', false)
            ->assertSee('class="sidebar-logo-icon"', false)
            ->assertSee('CESFAM · Tu salud nos importa')
            ->assertSee('id="sidebar-module-search"', false)
            ->assertSee('placeholder="Filtrar módulo clínico..."', false)
            ->assertSee('data-sidebar-module-search', false)
            ->assertSee('Abrir alertas')
            ->assertSee('Administración CESFAM Farmacia')
            ->assertSee('Cerrar sesión')
            ->assertDontSee('Pacientes activos')
            ->assertDontSee('Productos sin stock')
            ->assertSee('<header class="topbar">', false)
            ->assertSee('Tu jornada de hoy')
            ->assertDontSee('Accesos rápidos')
            ->assertDontSee('class="quick-action-link"', false)
            ->assertSee('Recetas')
            ->assertSee('Dispensación')
            ->assertSee('Registrar dispensación')
            ->assertSee('Filtrar módulo clínico...')
            ->assertSee('Mapa operativo')
            ->assertSee('href="'.route('dispensations.index').'"', false)
            ->assertSee('href="'.route('patients.index').'"', false)
            ->assertSee('href="'.route('inventory.index').'"', false)
            ->assertSee('href="'.route('alerts.map').'"', false)
            ->assertSee('Existencias por categoría')
            ->assertSee('Productos más dispensados')
            ->assertSee('Salud del inventario')
            ->assertSee('Próximos vencimientos')
            ->assertSee('RETIRO')
            ->assertSee('Atenciones hoy')
            ->assertSee('Recetas pendientes')
            ->assertSee('Stock crítico')
            ->assertSee('Lotes por vencer')
            ->assertSee('Hoy (por hora)')
            ->assertSee('onchange="this.form.submit()"', false)
            ->assertDontSee('>Ver</button>', false)
            ->assertSee('COMPROBANTE')
            ->assertSee('Amoxicilina 500 mg');

        self::assertTrue(
            strpos($response->getContent(), 'Últimas entregas de hoy')
                < strpos($response->getContent(), 'Actividad de dispensación')
        );
        self::assertSame(1, preg_match('/<header class="topbar">(.*?)<\/header>/s', $response->getContent(), $topbar));
        self::assertStringNotContainsString('global-search', $topbar[1]);
        self::assertStringNotContainsString('Buscar paciente, medicamento', $topbar[1]);

        $hourlyResponse = $this->get(route('dashboard', ['periodo_actividad' => 'hoy']));
        $hourlyResponse
            ->assertOk()
            ->assertSee('>00:00<', false)
            ->assertSee('>21:00<', false)
            ->assertDontSee('00:00-04:00', false)
            ->assertDontSee('20:00-24:00', false);
    }

    public function test_dashboard_handles_delivery_receipts_without_a_public_id(): void
    {
        $patientRut = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => (int) session('active_sede_id'),
            'paciente_rut' => $patientRut,
            'usuario_rut' => Auth::id(),
            'receta_id' => null,
            'estado' => 'CONFIRMADA',
            'fecha_hora' => now(),
        ]);

        DB::table('ordenes_entrega')->insert([
            'entrega_id' => $deliveryId,
            'public_id' => null,
            'numero_orden' => 'ORD-SIN-UUID-001',
            'fecha_generacion' => now(),
            'plantilla' => 'standard',
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Comprobante no disponible')
            ->assertDontSee('data-print-order-url=""', false);
    }

    public function test_dashboard_hourly_chart_reports_deliveries_in_their_actual_hour(): void
    {
        $patientRut = DB::table('pacientes')->value('rut');
        DB::table('entregas')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => (int) session('active_sede_id'),
            'paciente_rut' => $patientRut,
            'ficha_id' => DB::table('fichas_pacientes')->where('paciente_rut', $patientRut)->value('ficha_id'),
            'usuario_rut' => '12345674',
            'fecha_hora' => now()->startOfDay()->addHours(21)->addMinutes(3),
            'estado' => 'CONFIRMADA',
        ]);

        $this->get(route('dashboard', ['periodo_actividad' => 'hoy']))
            ->assertOk()
            ->assertSee('>21:00<', false)
            ->assertSee('<title>21:00: 1 atenciones</title>', false);
    }

    public function test_dashboard_lists_each_expiring_lot_once_and_excludes_inactive_products(): void
    {
        $siteId = (int) session('active_sede_id');
        $locations = DB::table('ubicaciones')->where('sede_id', $siteId)->limit(2)->pluck('ubicacion_id');
        $products = DB::table('productos')->where('activo', true)->limit(2)->pluck('producto_id');
        $baseline = $this->getJson('/api/v1/dashboard')->assertOk()->json('data.expiringLotCount');

        foreach (['DASH-EXPIRING', 'DASH-INACTIVE'] as $index => $number) {
            $lotId = DB::table('lotes')->insertGetId([
                'producto_id' => $products[$index],
                'numero_lote' => $number,
                'fecha_vencimiento' => now()->toDateString(),
                'estado' => 'ACTIVO',
            ]);
            foreach ($locations as $location) {
                DB::table('inventario')->insert(['lote_id' => $lotId, 'ubicacion_id' => $location, 'cantidad' => 1]);
            }
        }
        DB::table('productos')->where('producto_id', $products[1])->update(['activo' => false]);

        $data = $this->getJson('/api/v1/dashboard')->assertOk()->json('data');
        $this->assertSame($baseline + 1, $data['expiringLotCount']);
        $lots = array_column($data['expiring'], 'numero_lote');
        $this->assertSame(1, count(array_keys($lots, 'DASH-EXPIRING')));
        $this->assertNotContains('DASH-INACTIVE', $lots);
    }

    public function test_base_schema_rollback_preserves_an_imported_schema_without_ownership_marker(): void
    {
        $this->assertDatabaseHas('farmacia_migration_ownership', [
            'migration' => '2026_09_08_000000_prepare_farmacia_schema',
        ]);

        Schema::dropIfExists('farmacia_migration_ownership');

        $migration = require database_path('migrations/2026_09_08_000000_prepare_farmacia_schema.php');
        $migration->down();

        $this->assertTrue(Schema::hasTable('pacientes'));
        $this->assertTrue(Schema::hasTable('usuarios'));
    }

    public function test_unused_product_and_prescription_columns_are_removed_from_schema(): void
    {
        $this->assertFalse(Schema::hasColumn('productos', 'cantidad_envases_secundarios'));
        $this->assertFalse(Schema::hasColumn('productos', 'tipo_envase_secundario'));
        $this->assertFalse(Schema::hasColumn('receta_detalle', 'tomas_diarias'));
        $this->assertFalse(Schema::hasColumn('preparacion_unidosis_detalle', 'dosis'));
    }

    public function test_role_checks_reflect_pivot_updates_and_role_relationship_is_inverse(): void
    {
        $user = Usuario::query()->findOrFail('12345674');

        $this->assertTrue($user->hasAnyRole(['admin_sistema']));
        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $user->getKey())->update(['rol_id' => $pharmacistRoleId]);
        request()->attributes->remove('authorization.'.hash(
            'sha256',
            (string) $user->getAuthIdentifier()."\0roles:admin_sistema"
        ));

        $this->assertFalse($user->hasAnyRole(['admin_sistema']));
        $this->assertTrue($user->hasAnyRole(['Químico Farmacéutico']));
        $this->assertFalse($user->hasAnyRole([]));
        $this->assertTrue(
            Rol::query()
                ->where('nombre', 'Químico Farmacéutico')
                ->firstOrFail()
                ->usuarios()
                ->where('usuarios.rut', $user->getKey())
                ->exists()
        );
    }

    public function test_dashboard_dispensing_chart_can_select_a_time_period(): void
    {
        $response = $this->get(route('dashboard', ['periodo_actividad' => '3m']));
        $response
            ->assertOk()
            ->assertSee('name="periodo_actividad"', false)
            ->assertSee('<option value="3m" selected>Últimos 3 meses</option>', false)
            ->assertSee('Atenciones confirmadas durante últimos 3 meses')
            ->assertSee('atenciones en el período');
        self::assertMatchesRegularExpression('/<path class="chart-area-fill" d="M[^"]+Z" \/>/', $response->getContent());

        $this->get(route('dashboard', ['periodo_actividad' => 'invalid']))
            ->assertSessionHasErrors('periodo_actividad');
    }

    public function test_patients_can_be_filtered_by_status_and_current_program(): void
    {
        $siteId = (int) session('active_sede_id');
        $programId = DB::table('programas_salud')->insertGetId([
            'sede_id' => $siteId,
            'nombre' => 'Programa filtro cardiovascular',
            'descripcion' => 'Programa para probar filtros de pacientes',
            'activo' => true,
        ]);
        DB::table('programas_salud')->insert([
            'sede_id' => $siteId,
            'nombre' => 'Programa filtro inactivo',
            'descripcion' => 'Programa inactivo que no debe aparecer en el selector',
            'activo' => false,
        ]);
        $patientWithProgram = Rut::limpiarRut('12.345.678-5');
        DB::table('paciente_programa')->insert([
            'paciente_rut' => $patientWithProgram,
            'programa_id' => $programId,
            'fecha_inicio' => now()->subDay()->toDateString(),
            'fecha_termino' => now()->addMonth()->toDateString(),
            'activo' => true,
        ]);
        DB::table('pacientes')->where('rut', Rut::limpiarRut('15.876.543-8'))->update(['activo' => false]);

        $this->get(route('patients.index', [
            'programa_id' => $programId,
            'estado' => 'activo',
            'programa_estado' => 'con_programa',
        ]))
            ->assertOk()
            ->assertSee('name="programa_id"', false)
            ->assertSee('<option value="'.$programId.'" selected>Programa filtro cardiovascular</option>', false)
            ->assertDontSee('Programa filtro inactivo')
            ->assertSee('name="estado"', false)
            ->assertSee('name="programa_estado"', false)
            ->assertDontSee('id="nuevo-paciente"', false)
            ->assertSee('María González López')
            ->assertDontSee('Juan Pérez Morales');

        $this->get(route('patients.index', ['estado' => 'inactivo']))
            ->assertOk()
            ->assertSee('Juan Pérez Morales')
            ->assertDontSee('María González López');

        $this->get(route('patients.index', ['programa_estado' => 'sin_programa']))
            ->assertOk()
            ->assertSee('Juan Pérez Morales')
            ->assertDontSee('María González López');
    }

    public function test_patient_picker_searches_by_prefix_from_six_digits_and_by_exact_valid_rut(): void
    {
        DB::enableQueryLog();
        try {
            foreach (['12', '1.234', '12.345', '12.345.678-9'] as $partial) {
                $this->getJson(route('patients.api.search', ['q' => $partial]))
                    ->assertOk()->assertExactJson([]);
            }
            $this->assertStringNotContainsString('from pacientes', str_replace(
                ['"', '`'], '', strtolower(implode("\n", array_column(DB::getQueryLog(), 'query')))
            ));
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        foreach (['123456793' => true, '123456807' => false] as $rut => $active) {
            $personaId = DB::table('personas')->insertGetId([
                'rut' => (string) $rut, 'nombres' => 'Prueba', 'apellido_paterno' => 'Prefijo',
                'apellido_materno' => 'Paciente', 'fecha_nacimiento' => '1990-01-01',
            ], 'persona_id');
            DB::table('pacientes')->insert(['rut' => (string) $rut, 'persona_id' => $personaId, 'activo' => $active]);
        }
        foreach (['123.456', '123456', '1.234.567'] as $prefix) {
            $this->getJson(route('patients.api.search', ['q' => $prefix]))
                ->assertOk()->assertJsonCount(2)
                ->assertJsonPath('0.rut', '123456785')->assertJsonPath('1.rut', '123456793');
        }
        $this->getJson(route('patients.api.search', ['q' => '234567']))->assertOk()->assertExactJson([]);
        foreach (['12.345.678', '12.345.678-5', '123456785'] as $rut) {
            $this->getJson(route('patients.api.search', ['q' => $rut]))
                ->assertOk()->assertJsonCount(1)->assertJsonPath('0.rut', '123456785');
        }
    }

    public function test_dispensation_patient_search_returns_only_matching_active_patients(): void
    {
        $inactivePatientRut = Rut::limpiarRut('15.876.543-8');
        DB::table('pacientes')->where('rut', $inactivePatientRut)->update(['activo' => false]);

        $this->getJson(route('patients.api.search', ['q' => 'María González']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment([
                'rut' => Rut::limpiarRut('12.345.678-5'),
                'nombre_completo' => 'María González López',
            ])
            ->assertJsonMissing(['rut' => $inactivePatientRut]);

        $this->getJson(route('api.v1.patients.search', ['q' => 'María González']))
            ->assertOk()
            ->assertJsonFragment([
                'rut' => Rut::limpiarRut('12.345.678-5'),
                'nombre_completo' => 'María González López',
            ]);

        $this->getJson(route('patients.api.search', ['q' => 'a']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');

        $this->getJson(route('patients.api.search', ['q' => '--']))
            ->assertOk()
            ->assertExactJson([]);

        foreach (range(1, 12) as $index) {
            $rut = '91'.str_pad((string) $index, 7, '0', STR_PAD_LEFT);
            DB::table('personas')->insert([
                'rut' => $rut,
                'nombres' => 'Paciente',
                'apellido_paterno' => 'Carga',
                'apellido_materno' => 'Volumen',
                'fecha_nacimiento' => '1990-01-01',
                'telefono' => null,
            ]);
            $personaId = DB::table('personas')->where('rut', $rut)->value('persona_id');
            DB::table('pacientes')->insert([
                'rut' => $rut,
                'persona_id' => $personaId,
                'activo' => true,
            ]);
        }

        $this->getJson(route('patients.api.search', ['q' => 'Carga Volumen']))
            ->assertOk()
            ->assertJsonCount(10);

        $response = $this->get(route('dispensations.index', ['paciente_rut' => Rut::limpiarRut('12.345.678-5')]))
            ->assertOk()
            ->assertSee('id="patient-search"', false)
            ->assertSee('name="paciente_rut"', false)
            ->assertDontSee('data-dispensation-store-url=', false);

        $this->assertMatchesRegularExpression('/<input(?=[^>]*\\bid="patient-search")(?=[^>]*\\bvalue="")/s', $response->getContent());
    }

    public function test_versioned_person_lookup_prefills_existing_records_and_rejects_invalid_ruts(): void
    {
        $this->getJson(route('api.v1.people.lookup', ['rut' => '12.345.678-5']))
            ->assertOk()
            ->assertJsonPath('records.pacientes.nombre', 'María')
            ->assertJsonPath('records.pacientes.apellidoPaterno', 'González');

        $this->getJson(route('api.v1.people.lookup', ['rut' => 'invalid']))
            ->assertUnprocessable();
    }

    public function test_versioned_patient_search_returns_only_matching_active_patients(): void
    {
        $inactivePatientRut = Rut::limpiarRut('15.876.543-8');
        DB::table('pacientes')->where('rut', $inactivePatientRut)->update(['activo' => false]);

        $this->getJson(route('api.v1.patients.search', ['q' => 'María González']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment([
                'rut' => Rut::limpiarRut('12.345.678-5'),
                'nombre_completo' => 'María González López',
            ])
            ->assertJsonMissing(['rut' => $inactivePatientRut]);

        $this->getJson(route('api.v1.patients.search', ['q' => 'a']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('q');
    }

    public function test_person_lookup_prefills_existing_records_and_user_registration_rejects_duplicate_ruts(): void
    {
        $this->getJson(route('people.lookup', ['rut' => '12.345.678-5']))
            ->assertOk()
            ->assertJsonPath('records.pacientes.nombre', 'María')
            ->assertJsonPath('records.pacientes.apellidoPaterno', 'González');

        $this->getJson(route('people.lookup', ['rut' => 'invalid']))
            ->assertUnprocessable();

        $this->get(route('users.create'))
            ->assertOk()
            ->assertSee('data-person-lookup', false)
            ->assertSee('data-person-type="usuarios"', false)
            ->assertSee('data-person-rut', false);

        $this->from(route('users.create'))->post(route('users.store'), [
            'rut' => '1.234.567-4',
            'nombre' => 'Usuario',
            'apellidoPaterno' => 'Duplicado',
            'apellidoMaterno' => 'Prueba',
            'password' => 'UnaClaveSegura!2026',
            'rol_id' => DB::table('roles')->value('rol_id'),
        ])->assertRedirect(route('users.create'))
            ->assertSessionHasErrors('rut');
    }

    public function test_health_personnel_can_be_registered_by_administrators_and_pharmacists_and_consulted_by_technicians(): void
    {
        $this->get(route('professionals.create'))
            ->assertOk()
            ->assertDontSee('Registro profesional')
            ->assertDontSee('registro_profesional')
            ->assertSee('<select class="form-control" id="tipo-profesional" name="tipo_profesional" required>', false)
            ->assertSee('value="Médico General"', false)
            ->assertSee('value="Médico Cirujano"', false)
            ->assertSee('value="Técnico en Enfermería (TENS)"', false);

        $professional = [
            'rut' => '10.000.013-K',
            'nombre' => 'Valentina',
            'apellidoPaterno' => 'Rojas',
            'apellidoMaterno' => 'Méndez',
            'fecha_nacimiento' => '1990-01-01',
            'tipo_profesional' => 'Enfermera',
        ];
        $site = DB::table('sedes')->where('nombre', 'Sede Principal')->first(['sede_id', 'public_id']);
        $sedeId = (int) $site->sede_id;
        $sitePublicId = $site->public_id;
        $this->post(route('professionals.store'), $professional + ['sede_public_id' => $sitePublicId])
            ->assertRedirect(route('professionals.index'));
        $this->assertDatabaseHas('personal_salud', [
            'rut' => '10000013K',
            'tipo_profesional' => 'Enfermera',
        ]);
        $this->assertDatabaseHas('personas', [
            'rut' => '10000013K',
            'nombres' => 'Valentina',
            'apellido_paterno' => 'Rojas',
            'apellido_materno' => 'Méndez',
        ]);
        $this->assertFalse(Schema::hasColumn('personal_salud', 'registro_profesional'));

        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => '12345674', 'rol_id' => $pharmacistRoleId]);
        DB::table('usuarios')->where('rut', '12345674')->update(['sede_id' => $sedeId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
        $this->post(route('professionals.store'), array_merge($professional, [
            'rut' => '11.111.111-1',
        ]))->assertRedirect(route('professionals.index'));
        $this->assertDatabaseHas('personal_salud', ['rut' => '111111111', 'tipo_profesional' => 'Enfermera']);

        $professionalRut = '10000013K';
        $professionalPublicId = (string) DB::table('personal_salud')
            ->where('rut', $professionalRut)
            ->value('public_id');
        $this->get($this->signedRecordUrl(
            'professionals.edit',
            'personal',
            'professionalPublicId',
            $professionalPublicId
        ))
            ->assertOk()
            ->assertSee('Editar personal de salud')
            ->assertDontSee('Registro profesional')
            ->assertDontSee('registro_profesional');
        $this->put($this->signedRecordUrl(
            'professionals.update',
            'personal',
            'professionalPublicId',
            $professionalPublicId
        ), [
            'nombre' => 'Valentina Editada',
            'apellidoPaterno' => 'Rojas',
            'apellidoMaterno' => 'Méndez',
            'fecha_nacimiento' => '1990-01-01',
            'tipo_profesional' => 'Enfermera',
            'activo' => '1',
        ])->assertRedirect(route('professionals.index'));
        $this->assertDatabaseHas('personas', ['rut' => $professionalRut, 'nombres' => 'Valentina Editada']);
        $this->assertDatabaseHas('personal_salud', ['rut' => $professionalRut, 'activo' => true]);
        $this->patch($this->signedRecordUrl(
            'professionals.toggle',
            'personal',
            'professionalPublicId',
            $professionalPublicId
        ))->assertRedirect(route('professionals.index'));
        $this->assertDatabaseHas('personal_salud', ['rut' => $professionalRut, 'activo' => false]);

        $technicianRoleId = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => '12345674', 'rol_id' => $technicianRoleId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
        $this->get(route('module-hubs.show', 'personal'))
            ->assertRedirect(route('professionals.index'));
        $this->get(route('dashboard'))
            ->assertSee('Personal')
            ->assertDontSee('Registrar personal');
        $this->get(route('professionals.index'))
            ->assertOk()
            ->assertSee('Valentina Editada Rojas Méndez')
            ->assertDontSee('REG-2001')
            ->assertDontSee('id="nuevo-personal"', false)
            ->assertDontSee('Registrar personal');
        $this->getFollowingPaginationRedirects(route('professionals.index', ['tipo_profesional' => 'Enfermera', 'buscar' => 'Valentina']))
            ->assertOk()
            ->assertSee('Valentina Editada Rojas Méndez')
            ->assertDontSee('Camila Fuentes Soto');
        $this->post(route('professionals.store'), array_merge($professional, ['rut' => '11.111.111-1']))
            ->assertForbidden();
        $this->get(route('professionals.index', ['estado' => 'inactivo']))
            ->assertOk();
        $this->get($this->signedRecordUrl(
            'professionals.edit',
            'personal',
            'professionalPublicId',
            $professionalPublicId
        ))->assertForbidden();
        $this->patch($this->signedRecordUrl(
            'professionals.toggle',
            'personal',
            'professionalPublicId',
            $professionalPublicId
        ))->assertForbidden();
        $this->assertDatabaseHas('personal_salud', ['rut' => '111111111', 'tipo_profesional' => 'Enfermera']);
    }

    public function test_site_administrator_cannot_choose_staff_site_and_uses_their_current_site(): void
    {
        $administratorRut = '12345674';
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $sitePublicId = DB::table('sedes')->where('sede_id', $siteId)->value('public_id');
        $administratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        DB::table('usuarios')->where('rut', $administratorRut)->update(['sede_id' => $siteId]);
        DB::table('usuario_rol')->where('usuario_rut', $administratorRut)->delete();
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $administratorRut,
            'rol_id' => $administratorRoleId,
        ]);
        $administrator = Usuario::query()->findOrFail($administratorRut);
        $this->actingAs($administrator);
        $this->assertTrue($administrator->isSiteAdmin());

        $this->get(route('professionals.create'))
            ->assertOk()
            ->assertDontSee('sede-personal-create')
            ->assertDontSee('Sede de asignación');

        $professional = [
            'rut' => '11.111.111-1',
            'nombre' => 'Profesional',
            'apellidoPaterno' => 'Sede',
            'apellidoMaterno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-01',
            'tipo_profesional' => 'Enfermera',
        ];
        $this->post(route('professionals.store'), $professional + ['sede_public_id' => $sitePublicId])
            ->assertSessionHasErrors('sede_public_id');
        $this->post(route('professionals.store'), $professional)
            ->assertRedirect(route('professionals.index'));
        $this->assertDatabaseHas('personal_salud', [
            'rut' => '111111111',
            'sede_id' => $siteId,
        ]);

        $gerenciaRoleId = (int) DB::table('roles')
            ->whereNull('sede_id')
            ->where('slug', 'gerencia')
            ->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $administratorRut)->delete();
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $administratorRut,
            'rol_id' => $gerenciaRoleId,
        ]);
        $auditor = Usuario::query()->findOrFail($administratorRut);
        $this->actingAs($auditor)->withSession([
            'auditor_site_id' => $siteId,
            'auditor_role_id' => $administratorRoleId,
        ]);
        $this->assertTrue($auditor->isSiteAdmin());
        $this->get(route('professionals.create'))
            ->assertOk()
            ->assertDontSee('sede-personal-create')
            ->assertDontSee('Sede de asignación');

        $auditedProfessional = $professional;
        $auditedProfessional['rut'] = '10.000.013-K';
        $this->post(route('professionals.store'), $auditedProfessional + ['sede_public_id' => $sitePublicId])
            ->assertSessionHasErrors('sede_public_id');
        $this->post(route('professionals.store'), $auditedProfessional)
            ->assertRedirect(route('professionals.index'));
        $this->assertDatabaseHas('personal_salud', [
            'rut' => '10000013K',
            'sede_id' => $siteId,
        ]);
    }

    public function test_primary_module_pages_render_their_database_data(): void
    {
        $this->get(route('patients.index'))
            ->assertOk()
            ->assertSee('Gestión de Pacientes')
            ->assertSee('action="'.route('patients.pagination.search').'"', false)
            ->assertSee('href="'.route('patients.create').'"', false)
            ->assertDontSee('id="nuevo-paciente"', false);
        $this->get(route('patients.create'))
            ->assertOk()
            ->assertSee('id="nuevo-paciente"', false)
            ->assertSee('Guardar paciente')
            ->assertDontSee('id="pacientes-registrados"', false);
        $this->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('Inventario y Existencias')
            ->assertSee('1.380')
            ->assertDontSee('1.380,00');
        $this->get(route('inventory.catalog'))->assertOk()->assertSee('Productos del catálogo');
        $this->get(route('carts.index'))->assertOk()->assertSee('Carro de Paro y Unidosis');
        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('Dispensaciones')
            ->assertSee('Confirmar dispensación')
            ->assertDontSee('id="entregas-recientes"', false);
        $this->get(route('dispensations.deliveries'))
            ->assertOk()
            ->assertSee('Consultar entregas recientes')
            ->assertSee('Fecha específica')
            ->assertSee('Paciente, RUT, producto, responsable u orden')
            ->assertDontSee('Nueva Dispensación');
        $this->get(route('programs.index'))->assertOk()->assertSee('Programas de Salud');
        $this->get(route('recipes.index'))->assertOk()->assertSee('Recetas Médicas');
        $this->get(route('supplies.index'))->assertOk()->assertSee('Remesas');
        $this->get(route('authorized-people.index'))
            ->assertOk()
            ->assertSee('Personas Autorizadas')
            ->assertSee(route('authorized-people.create'), false);
        $this->get(route('alerts.index'))->assertRedirect(route('alerts.map'));
        $this->get(route('alerts.map'))->assertOk()->assertSee('Alertas');
        $this->get(route('modules.show', 'administracion'))->assertOk()->assertSee('Administración');
        $this->get(route('reports.deliveries'))->assertOk()->assertDontSee('id="movimientos-inventario"', false);
        $this->get(route('reports.movements'))->assertOk()->assertSee('id="movimientos-inventario"', false);
        $this->get(route('controlled-ledger.index'))->assertForbidden();
    }

    public function test_module_operations_have_independent_get_screens(): void
    {
        $screens = [
            ['patients.index', [], 'id="pacientes-registrados"'],
            ['patients.create', [], 'id="nuevo-paciente"'],
            ['professionals.index', [], 'id="personal-registrado"'],
            ['professionals.create', [], 'id="nuevo-personal"'],
            ['recipes.index', [], 'id="recetas-registradas"'],
            ['recipes.create', [], 'id="nueva-receta"'],
            ['programs.index', [], 'id="programas-disponibles"'],
            ['programs.affiliations.index', [], 'id="afiliaciones-recientes"'],
            ['authorized-people.index', [], 'id="personas-autorizadas"'],
            ['authorized-people.create', [], 'id="nueva-persona-autorizada"'],
            ['supplies.index', [], 'id="remesas-recibidas"'],
            ['supplies.requests.index', [], 'id="solicitudes-reposicion"'],
            ['supplies.requests.create', [], 'id="solicitud-reposicion"'],
            ['supplies.receive.form', [], 'id="recepcion-remesa"'],
            ['inventory.index', [], 'id="existencias-inventario"'],
            ['locations.index', [], 'Ubicaciones registradas'],
            ['locations.create', [], 'Nueva ubicación'],
            ['inventory.catalog', [], 'id="catalogo-productos"'],
            ['categories.index', [], 'id="categorias"'],
            ['categories.create', [], 'Agregar categoría'],
            ['products.create', [], 'id="producto"'],
            ['inventory.transfer.form', [], 'id="traspaso"'],
            ['inventory.adjust.form', [], 'id="ajuste"'],
            ['carts.index', [], 'id="existencias-carros"'],
            ['carts.usage.index', [], 'id="uso-paro"'],
            ['carts.paro.create', [], 'id="registrar-uso-paro"'],
            ['treatments.create', [], 'id="formulario-plan-tratamiento"'],
            ['carts.unidosis.create', [], 'id="preparacion-unidosis"'],
            ['carts.unidosis.index', [], 'id="preparaciones-unidosis"'],
            ['dispensations.index', [], 'id="registrar-entrega"'],
            ['dispensations.deliveries', [], 'id="entregas-recientes"'],
            ['reports.deliveries', [], 'id="entregas-dispensaciones"'],
            ['reports.stock', [], 'id="stock-por-categoria"'],
            ['reports.movements', [], 'id="movimientos-inventario"'],
            ['users.index', [], 'id="usuarios-registrados"'],
            ['users.create', [], 'id="crear-usuario"'],
        ];

        foreach ($screens as [$routeName, $parameters, $content]) {
            $response = $this->get(route($routeName, $parameters));
            $this->assertSame(200, $response->status(), "Expected {$routeName} to render its screen.");
            $response->assertSee($content, false);
            $parentRoute = match ($routeName) {
                'patients.create' => 'patients.index',
                'authorized-people.create' => 'authorized-people.index',
                'professionals.create' => 'professionals.index',
                'users.create' => 'users.index',
                'supplies.requests.create' => 'supplies.requests.index',
                'supplies.receive.form' => 'supplies.index',
                'recipes.create' => 'recipes.index',
                'categories.create' => 'categories.index',
                'inventory.transfer.form' => 'inventory.transfers.index',
                default => null,
            };
            if ($parentRoute !== null) {
                $response->assertSee(
                    'class="nav-item active" href="'.route($parentRoute).'" aria-current="location"',
                    false
                );
            }
        }
        $this->get(route('carts.treatments.create'))->assertRedirect(route('treatments.create'));
        $this->get('/reportes')->assertNotFound();
        $this->getJson('/api/v1/reports')->assertNotFound();

        $this->get(route('dispensations.index'))
            ->assertSee('data-add-row="dispensation-details"', false)
            ->assertDontSee('data-add-row="dispensation-details" hidden', false)
            ->assertSee('dispensation-prescription-row', false)
            ->assertSee('dispensation-field-delivery', false)
            ->assertSee('dispensation-transcription-status', false)
            ->assertSee('data-dispensation-prescription-heading', false)
            ->assertSee('data-prescription-fefo', false);

        $this->get(route('recipes.create'))
            ->assertSee('Cantidad administrada en cada toma; la frecuencia indica el intervalo entre dosis.');

        $this->get(route('supplies.receive.form'))
            ->assertSee('Unidades por envase')
            ->assertSee('name="detalles[0][fecha_fabricacion]"', false)
            ->assertSee('name="detalles[0][unidades_por_envase]"', false)
            ->assertDontSee('Presentación de adquisición')
            ->assertDontSee('Unidades base adicionales')
            ->assertDontSee('Total recibido:')
            ->assertSee('Cantidad rechazada')
            ->assertSee('Motivo de rechazo');
        $this->get(route('inventory.receive.form'))
            ->assertRedirect(route('supplies.receive.form'));
        $this->get(route('products.create'))
            ->assertSee('Unidad base de inventario y dispensación')
            ->assertSee('Presentaciones comerciales')
            ->assertSee('Agregar nombre comercial')
            ->assertSee('Tipo de Empaquetado *')
            ->assertDontSee('Envases secundarios (opcional)')
            ->assertDontSee('Tipo de envase secundario (opcional)');
        $this->get(route('patients.index'))->assertDontSee('id="nuevo-paciente"', false);
        $this->get(route('patients.create'))->assertDontSee('id="pacientes-registrados"', false);
        $this->get(route('inventory.index'))->assertDontSee('id="catalogo-productos"', false);
        $this->get(route('supplies.requests.index'))->assertDontSee('id="remesas-recibidas"', false);
    }

    public function test_barcode_scanner_indicator_is_available_on_dispensation_and_shipment_receipt_forms(): void
    {
        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('aria-label="Lector de código de barras"', false)
            ->assertSee('data-scanner-state="inactive"', false)
            ->assertDontSee('data-scanner-test-button', false);

        $this->get(route('supplies.receive.form'))
            ->assertOk()
            ->assertSee('aria-label="Lector de código de barras"', false)
            ->assertSee('name="detalles[0][ubicacion_id]"', false)
            ->assertSee('Vitrina Farmacia')
            ->assertSee('Bodega Central')
            ->assertSee('data-scanner-state="inactive"', false)
            ->assertDontSee('data-scanner-test-button', false);
        $this->get(route('dispensations.deliveries'))->assertDontSee('id="registrar-entrega"', false);

        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        DB::table('usuario_rol')->where('usuario_rut', auth()->id())->update([
            'rol_id' => DB::table('roles')
                ->where('sede_id', $sedeId)
                ->where('nombre', 'Químico Farmacéutico')
                ->value('rol_id'),
        ]);
        DB::table('usuarios')->where('rut', auth()->id())->update(['sede_id' => $sedeId]);
        $this->actingAs(Usuario::query()->findOrFail((string) auth()->id()));
        foreach ([
            ['controlled-ledger.index', 'id="movimientos-controlados"'],
            ['controlled-ledger.create', 'id="nuevo-movimiento-controlado"'],
            ['controlled-ledger.reconcile.form', 'id="conciliar-controlados"'],
        ] as [$routeName, $content]) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertSee($content, false);
        }
    }

    public function test_mobile_navigation_has_accessible_menu_controls(): void
    {
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('aria-controls="sidebar"', false)
            ->assertSee('aria-expanded="false"', false)
            ->assertSee('aria-label="Mostrar navegación"', false)
            ->assertSee('placeholder="Filtrar módulo clínico..."', false)
            ->assertSee('data-sidebar-search-empty', false)
            ->assertSee('class="sidebar-backdrop"', false)
            ->assertDontSee('Gestión Farmacéutica Prototipo');
    }

    public function test_sidebar_highlights_only_the_group_for_the_current_page(): void
    {
        $this->get(route('patients.index'))
            ->assertOk()
            ->assertSee('class="nav-group " role="group" aria-labelledby="nav-group-main-title"', false)
            ->assertSee('class="nav-group nav-group-active" role="group" aria-labelledby="nav-group-atencion-pacientes-title"', false)
            ->assertSee('aria-current="false" data-navigation-route="dashboard" data-search-text="inicio panel de control"', false);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('class="nav-group nav-group-active" role="group" aria-labelledby="nav-group-main-title"', false)
            ->assertSee('aria-current="page" data-navigation-route="dashboard" data-search-text="inicio panel de control"', false)
            ->assertSee('>Personas autorizadas</span>', false)
            ->assertDontSee('>Pacientes inscritos</span>', false)
            ->assertDontSee('>Afiliar paciente</span>', false)
            ->assertDontSee('>Crear programa</span>', false)
            ->assertSee('>Abastecimiento y ajustes</span>', false)
            ->assertSee('>Existencias e inventario</span>', false)
            ->assertSee('>Medicamentos e insumos</span>', false)
            ->assertSee('>Dispensación</span>', false)
            ->assertSee('>Historial de dispensaciones</span>', false)
            ->assertSee('>Reportes de farmacia e inventario</span>', false)
            ->assertDontSee('Exportar movimientos')
            ->assertSee('>Administración del sistema</span>', false)
            ->assertDontSee('>Alertas operativas</span>', false);

        $this->get(route('alerts.map'))
            ->assertOk()
            ->assertSee('class="nav-group nav-group-active" role="group" aria-labelledby="nav-group-main-title"', false)
            ->assertSee('aria-current="page" data-navigation-route="alerts.map" data-search-text="Principal Alertas operativas Mapa operativo', false);

        $this->get(route('alerts.history'))
            ->assertOk()
            ->assertSee('class="nav-group " role="group" aria-labelledby="nav-group-main-title"', false)
            ->assertSee('class="nav-group nav-group-active" role="group" aria-labelledby="nav-group-reportes-title"', false)
            ->assertSee('class="nav-item active" href="'.route('alerts.history').'" aria-current="page"', false);
    }

    public function test_sidebar_follows_the_requested_menu_order_and_nests_authorized_people_under_patients(): void
    {
        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder([
                route('dashboard'),
                route('alerts.map'),
                route('patients.index'),
                route('patients.queue.index'),
                route('patients.consultations.queue'),
                route('patients.followups.index'),
                route('patients.intakes.start'),
                route('programs.index'),
                route('authorized-people.index'),
                route('recipes.index'),
                route('treatments.index'),
                route('dispensations.index'),
                route('dispensations.deliveries'),
                route('carts.index'),
                route('carts.usage.index'),
                route('carts.paro.create'),
                route('carts.unidosis.create'),
                route('carts.unidosis.index'),
                route('carts.treatments.create'),
                route('inventory.index'),
                route('inventory.catalog'),
                route('inventory.adjustments.index'),
                route('supplies.requests.index'),
                route('supplies.index'),
                route('controlled-ledger.index'),
                route('professionals.index'),
                route('users.index'),
                route('reports.deliveries'),
                route('alerts.history'),
            ])
            ->assertDontSee(route('authorized-people.create'), false)
            ->assertDontSee(route('supplies.requests.create'), false)
            ->assertDontSee(route('recipes.create'), false)
            ->assertSee('>Recetas</span>', false)
            ->assertSee(route('alerts.history'), false)
            ->assertSee('>Personas Autorizadas</span>', false)
            ->assertSee('<i class="fa-solid fa-user" aria-hidden="true"></i><span>Personas Autorizadas</span>', false)
            ->assertSee('<i class="fa-solid fa-user" aria-hidden="true"></i><span>Paciente</span>', false)
            ->assertSee('<i class="fa-solid fa-kit-medical nav-icon-danger" aria-hidden="true"></i><span>Registrar uso de Carro de Paro</span>', false)
            ->assertSee('>Atención de pacientes</span>', false)
            ->assertSee('>Farmacia y abastecimiento</span>', false)
            ->assertSee('>Administración del sistema</span>', false)
            ->assertSee('>Ingreso</span>', false)
            ->assertDontSee('>Registrar paciente</span>', false)
            ->assertDontSee('>Alertas operativas</span>', false);
    }

    public function test_sidebar_does_not_repeat_routes_between_menu_groups(): void
    {
        $navigation = app(ModuleNavigation::class)
            ->navigationFor(auth()->user());

        $routes = collect($navigation['principal_items'])
            ->pluck('route')
            ->merge(collect($navigation['groups'])->flatMap(static function (array $group): array {
                return collect($group['items'])->pluck('route')
                    ->merge(collect($group['subsections'])->flatMap(
                        static fn (array $subsection) => collect($subsection['items'])->pluck('route')
                    ))
                    ->all();
            }));

        $this->assertCount($routes->unique()->count(), $routes);
    }

    public function test_site_administrator_can_open_intakes_and_complete_consultations(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('programs.enroll.create'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('programs.enroll'));

        $adminRut = '12345674';
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteAdminRoleId = (int) DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('slug', 'admin-sede-'.$sedeId)
            ->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $adminRut, 'rol_id' => $siteAdminRoleId]);
        DB::table('usuarios')->where('rut', $adminRut)->update(['sede_id' => $sedeId]);
        $siteAdmin = Usuario::query()->findOrFail($adminRut);

        $this->actingAs($siteAdmin)
            ->get(route('patients.intakes.start'))
            ->assertOk()
            ->assertSee('Formulario de Ingreso')
            ->assertSee('data-patient-intake-form', false)
            ->assertSee('data-intake-form-sections  hidden', false)
            ->assertSee('A. Identificación del paciente')
            ->assertSee('B. Motivo de ingreso')
            ->assertSee('C. Antecedentes de salud')
            ->assertSee('placeholder="DD/MM"', false)
            ->assertSee('el año se completa automáticamente')
            ->assertSee('name="motivo_consulta"', false);
        $patients = $this->getJson(route('patients.api.search', ['q' => 'María']))
            ->assertOk()
            ->json();
        $this->assertIsString($patients[0]['intake_url']);
        $this->assertIsString($patients[0]['intake_prefill_url']);
        $prefill = $this->getJson($patients[0]['intake_prefill_url'])
            ->assertOk()
            ->assertJsonStructure([
                'patient' => ['rut', 'public_id', 'nombre_completo', 'fecha_nacimiento', 'edad', 'sexo_registral', 'direccion', 'comuna', 'telefono', 'prevision'],
                'store_url',
                'background_questions',
            ])
            ->json();
        $this->assertSame($patients[0]['public_id'], $prefill['patient']['public_id']);
        $this->assertIsString($prefill['store_url']);
        $this->get($patients[0]['intake_url'])
            ->assertOk()
            ->assertSee('Ficha existente · solo lectura')
            ->assertSee('patient-locked-fields', false)
            ->assertSee('name="motivo_consulta"', false);

        $timestamp = now()->toDateTimeString();
        $intakePublicId = (string) Str::uuid();
        $intakeId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => $intakePublicId,
            'numero_ingreso' => 'ING-TEST-ADMIN-001',
            'sede_id' => $sedeId,
            'paciente_rut' => '123456785',
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Motivo de prueba',
            'estado' => 'LISTO_MEDICO',
            'registrado_por_rut' => $adminRut,
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        DB::table('evaluaciones_iniciales')->insert([
            'ingreso_id' => $intakeId,
            'prioridad_atencion' => 'HABITUAL',
            'resultado_evaluacion' => 'Evaluación de prueba',
            'registrado_por_rut' => $adminRut,
            'fecha_hora_evaluacion' => $timestamp,
        ]);
        $patientPublicId = (string) DB::table('pacientes')->where('rut', '123456785')->value('public_id');
        $fichaPublicId = (string) DB::table('fichas_pacientes')->where('paciente_rut', '123456785')->value('public_id');
        $fileUrl = app(RecordAccessService::class)->signedRoute(
            'patients.file',
            'fichas',
            $fichaPublicId,
            ['fichaPublicId' => $fichaPublicId],
            request()
        );
        $this->get($fileUrl)
            ->assertOk()
            ->assertSee('Ingresos')
            ->assertSee('Fecha de ingreso')
            ->assertSee('Ver ingreso')
            ->assertSee('data-open-intake-document', false)
            ->assertDontSee('Historial de episodios y consultas')
            ->assertDontSee('Actualizar estado')
            ->assertDontSee('Motivo de prueba');

        $documentUrl = app(RecordAccessService::class)->signedRoute(
            'patients.intakes.document',
            'ingresos_pacientes',
            $intakePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $intakePublicId],
            request()
        );
        $this->get($documentUrl)
            ->assertOk()
            ->assertSee('Ingreso de paciente')
            ->assertSee('Motivo de prueba')
            ->assertSee('Evaluaciones y reevaluaciones')
            ->assertSee('Evaluación de prueba')
            ->assertSee('Imprimir / Guardar PDF');

        $this->get(route('patients.consultations.queue'))
            ->assertOk()
            ->assertSee('María González López')
            ->assertSee('Tomar atención');

        $selectUrl = app(RecordAccessService::class)->signedRoute(
            'patients.consultations.select',
            'ingresos_pacientes',
            $intakePublicId,
            ['intakePublicId' => $intakePublicId],
            request()
        );
        $this->post($selectUrl)->assertRedirect(route('patients.consultations.queue'));
        $this->get(route('patients.consultations.queue'))
            ->assertOk()
            ->assertSee('Asignados a mí')
            ->assertSee('Iniciar consulta');
        $consultationId = DB::table('consultas_medicas')->where('ingreso_id', $intakeId)->value('consulta_id');
        $consultationPublicId = DB::table('consultas_medicas')->where('consulta_id', $consultationId)->value('public_id');
        $this->assertDatabaseHas('consultas_medicas', [
            'consulta_id' => $consultationId,
            'estado' => 'ASIGNADA',
            'fecha_hora_inicio' => null,
        ]);
        $startUrl = app(RecordAccessService::class)->signedRoute(
            'patients.consultations.start',
            'ingresos_pacientes',
            $intakePublicId,
            ['intakePublicId' => $intakePublicId],
            request()
        );
        $startResponse = $this->post($startUrl)->assertRedirect();
        $episodeResponse = $this->get($startResponse->headers->get('Location'))->assertRedirect();
        $productIds = DB::table('productos')
            ->whereIn('numero_serie', ['MED-001', 'MED-002'])
            ->pluck('producto_id', 'numero_serie');
        $programId = DB::table('programas_salud')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
            'nombre' => 'Programa contextual de prueba',
            'fecha_inicio' => now()->subDay()->toDateString(),
            'fecha_termino' => now()->addYear()->toDateString(),
            'activo' => true,
        ]);
        foreach ([$productIds['MED-001'], $productIds['MED-002']] as $productId) {
            DB::table('programa_productos')->insert([
                'programa_id' => $programId,
                'producto_id' => $productId,
                'cantidad_maxima' => 30,
            ]);
        }
        $consultationResponse = $this->get($episodeResponse->headers->get('Location'))
            ->assertOk()
            ->assertSee('Administración de sede')
            ->assertSee('data-consultation-outcome', false)
            ->assertSee('data-consultation-followup-date', false)
            ->assertSee('hidden', false)
            ->assertSee('disabled', false)
            ->assertSee('name="fecha_seguimiento"', false)
            ->assertSee('data-referral-toggle', false)
            ->assertSee('data-referral-value="DERIVACION"', false)
            ->assertSee('data-referral-site-group', false)
            ->assertSee('data-referral-site-select', false)
            ->assertSee('Registrar receta de esta atención')
            ->assertSee('href="'.route('treatments.create', ['ingreso_id' => $intakeId]).'"', false)
            ->assertSee('data-open-treatment-plan', false)
            ->assertSee('name="diagnostico"', false)
            ->assertSee('consultation-patient-grid', false)
            ->assertSee('consultation-form', false)
            ->assertSee('consultation-record-card', false)
            ->assertSee('consultation-outcome-card', false)
            ->assertSee('consultation-actions', false);
        $consultationResponse->assertSee('data-program-enrollment', false)
            ->assertSee('Afiliar a un programa de salud')
            ->assertSee('Paciente e ingreso asociados a esta consulta');
        $enrollmentUrl = app(RecordAccessService::class)->signedRoute(
            'patients.consultations.programs.enroll',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            request()
        );
        $enrollmentData = [
            'programa_public_id' => DB::table('programas_salud')->where('programa_id', $programId)->value('public_id'),
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addDays(30)->toDateString(),
            'detalles' => [
                [
                    'producto_id' => $productIds['MED-001'],
                    'periodo_inicio' => now()->toDateString(),
                    'periodo_termino' => now()->addDays(30)->toDateString(),
                    'cantidad_autorizada' => 20,
                ],
                [
                    'producto_id' => $productIds['MED-002'],
                    'periodo_inicio' => now()->toDateString(),
                    'periodo_termino' => now()->addDays(30)->toDateString(),
                    'cantidad_autorizada' => 25,
                ],
            ],
        ];
        $invalidPeriodData = $enrollmentData;
        $invalidPeriodData['detalles'][0]['periodo_termino'] = now()->addDays(40)->toDateString();
        $this->from($episodeResponse->headers->get('Location'))
            ->post($enrollmentUrl, $invalidPeriodData)
            ->assertRedirect($episodeResponse->headers->get('Location'))
            ->assertSessionHasErrors('detalles.0.periodo_termino');
        $duplicateProductData = $enrollmentData;
        $duplicateProductData['detalles'][1]['producto_id'] = $productIds['MED-001'];
        $this->from($episodeResponse->headers->get('Location'))
            ->post($enrollmentUrl, $duplicateProductData)
            ->assertRedirect($episodeResponse->headers->get('Location'))
            ->assertSessionHasErrors('detalles.1.producto_id');
        $this->from($episodeResponse->headers->get('Location'))
            ->post($enrollmentUrl, array_replace_recursive($enrollmentData, [
                'detalles' => [['cantidad_autorizada' => 31]],
            ]))
            ->assertRedirect($episodeResponse->headers->get('Location'))
            ->assertSessionHasErrors('detalles.0.cantidad_autorizada');
        $this->assertDatabaseCount('paciente_programa', 0);

        $this->post($enrollmentUrl, $enrollmentData)->assertRedirect();
        $enrollmentId = (int) DB::table('paciente_programa')
            ->where('paciente_rut', '123456785')
            ->where('programa_id', $programId)
            ->value('paciente_programa_id');
        $this->assertSame(2, DB::table('cuotas_paciente')->where('paciente_programa_id', $enrollmentId)->count());
        $this->assertDatabaseHas('cuotas_paciente', [
            'paciente_programa_id' => $enrollmentId,
            'producto_id' => $productIds['MED-001'],
            'cantidad_autorizada' => 20,
        ]);
        $this->from($episodeResponse->headers->get('Location'))
            ->post($enrollmentUrl, $enrollmentData)
            ->assertRedirect($episodeResponse->headers->get('Location'))
            ->assertSessionHasErrors('programa_id');
        $this->get(route('treatments.create', ['ingreso_id' => $intakeId]))
            ->assertOk()
            ->assertSee('data-treatment-plan-form', false)
            ->assertSee('value="'.$intakeId.'"', false);
        $prescriptionUrl = app(RecordAccessService::class)->signedRoute(
            'recipes.consultation.create',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            request()
        );
        $this->get($prescriptionUrl)
            ->assertOk()
            ->assertDontSee('Profesional emisor')
            ->assertDontSee('name="profesional_rut"', false);

        $storeUrl = app(RecordAccessService::class)->signedRoute(
            'patients.consultations.store',
            'ingresos_pacientes',
            $intakePublicId,
            [
                'patientPublicId' => $patientPublicId,
                'intakePublicId' => $intakePublicId,
                'consultationPublicId' => $consultationPublicId,
            ],
            request()
        );
        $this->post($storeUrl, [
            'accion' => 'FINALIZAR',
            'diagnostico' => 'Evaluación de prueba',
            'plan' => 'Plan de prueba',
            'resultado' => 'ALTA',
        ])->assertRedirect(route('patients.consultations.queue'));
        $this->assertDatabaseHas('consultas_medicas', [
            'consulta_id' => $consultationId,
            'profesional_rut' => null,
            'usuario_rut' => $adminRut,
            'estado' => 'FINALIZADA',
        ]);
        $this->assertDatabaseHas('ingresos_pacientes', [
            'ingreso_id' => $intakeId,
            'sede_id' => $sedeId,
            'estado' => 'ATENDIDO',
        ]);

        $documentUrl = app(RecordAccessService::class)->signedRoute(
            'patients.intakes.document',
            'ingresos_pacientes',
            $intakePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $intakePublicId],
            request()
        );
        $this->get($documentUrl)
            ->assertOk()
            ->assertSee('Sin profesional asociado')
            ->assertSee('Plan de prueba');
    }

    public function test_intake_rut_lookup_finds_existing_patients_with_formatted_ruts(): void
    {
        $patientPublicId = (string) Str::uuid();
        DB::table('personas')->insert([
            'rut' => '36.001.500-9',
            'nombres' => 'Paciente',
            'apellido_paterno' => 'Con RUT',
            'apellido_materno' => 'Formateado',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        $personaId = DB::table('personas')->where('rut', '36.001.500-9')->value('persona_id');
        DB::table('pacientes')->insert([
            'rut' => '36.001.500-9',
            'persona_id' => $personaId,
            'public_id' => $patientPublicId,
            'activo' => true,
        ]);

        $this->getJson(route('patients.intakes.lookup-rut', ['rut' => '360015009']))
            ->assertOk()
            ->assertJsonPath('status', 'found')
            ->assertJsonPath('prefill_url', fn (string $url): bool => str_contains($url, $patientPublicId));
    }

    public function test_person_lookup_finds_existing_professional_with_formatted_rut(): void
    {
        $formattedRut = '35.100.003-1';
        DB::table('personas')->insert([
            'rut' => $formattedRut,
            'nombres' => 'Profesional',
            'apellido_paterno' => 'RUT Guardado',
            'apellido_materno' => 'Formateado',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        $personaId = DB::table('personas')->where('rut', $formattedRut)->value('persona_id');
        DB::table('personal_salud')->insert([
            'rut' => $formattedRut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'tipo_profesional' => 'Técnico Farmacéutico',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => DB::table('sedes')->where('nombre', 'CESFAM Nueva Imperial')->value('sede_id'),
        ]);

        $adminRut = '12345674';
        $adminRoleId = DB::table('usuario_rol')->where('usuario_rut', $adminRut)->value('rol_id');
        $managementRoleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->update(['rol_id' => $managementRoleId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));

        $this->getJson(route('people.lookup', [
            'rut' => '351000031',
            'tipo' => 'personal_salud',
        ]))
            ->assertOk()
            ->assertJsonPath('records.personal_salud.rut', $formattedRut)
            ->assertJsonPath('records.personal_salud.nombre', 'Profesional');

        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->update(['rol_id' => $adminRoleId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));

        $this->from(route('professionals.create'))
            ->post(route('professionals.store'), [
                'rut' => '351000031',
                'nombre' => 'Duplicado',
                'apellidoPaterno' => 'No guardar',
                'apellidoMaterno' => 'Prueba',
                'tipo_profesional' => 'Técnico Farmacéutico',
            ])
            ->assertSessionHasErrors('rut');
    }

    public function test_patient_and_professional_tables_match_ruts_with_or_without_separators(): void
    {
        $formattedRut = '36.001.500-9';
        DB::table('personas')->insert([
            'rut' => $formattedRut,
            'nombres' => 'Paciente',
            'apellido_paterno' => 'RUT Formateado',
            'apellido_materno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => null,
        ]);
        $personaId = DB::table('personas')->where('rut', $formattedRut)->value('persona_id');
        DB::table('pacientes')->insert([
            'rut' => $formattedRut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'activo' => true,
        ]);
        DB::table('personal_salud')->insert([
            'rut' => $formattedRut,
            'persona_id' => $personaId,
            'public_id' => (string) Str::uuid(),
            'tipo_profesional' => 'Técnico Farmacéutico',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);

        foreach ([$formattedRut, '360015009'] as $search) {
            $this->getFollowingPaginationRedirects(route('patients.index', ['buscar' => $search]))
                ->assertOk()
                ->assertViewHas('patients', fn ($patients): bool => $patients->getCollection()
                    ->contains(fn ($patient): bool => $patient->rut === $formattedRut));

            $this->getFollowingPaginationRedirects(route('professionals.index', ['buscar' => $search]))
                ->assertOk()
                ->assertViewHas('professionals', fn ($professionals): bool => $professionals->getCollection()
                    ->contains(fn ($professional): bool => $professional->rut === $formattedRut));
        }
    }

    public function test_registering_an_intake_does_not_update_patient_demographics(): void
    {
        $adminRut = '12345674';
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteAdminRoleId = (int) DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('slug', 'admin-sede-'.$sedeId)
            ->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $adminRut, 'rol_id' => $siteAdminRoleId]);
        DB::table('usuarios')->where('rut', $adminRut)->update(['sede_id' => $sedeId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));
        $patient = DB::table('pacientes')
            ->join('personas', 'personas.rut', '=', 'pacientes.rut')
            ->where('pacientes.rut', '123456785')
            ->first([
                'pacientes.rut',
                'pacientes.public_id',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'pacientes.sexo_registral',
                'pacientes.direccion',
                'pacientes.comuna',
                'personas.telefono',
                'pacientes.prevision',
            ]);
        $this->assertNotNull($patient);
        $patientSearch = $this->getJson(route('patients.api.search', ['q' => $patient->rut]))
            ->assertOk()
            ->json();
        $prefillUrl = collect($patientSearch)->firstWhere('public_id', $patient->public_id)['intake_prefill_url'];
        $prefillResponse = $this->getJson($prefillUrl);
        $this->assertSame(200, $prefillResponse->status(), $prefillResponse->getContent());
        $prefill = $prefillResponse->json();

        $this->post($prefill['store_url'], [
            'patient_public_id' => $patient->public_id,
            'intake_patient_selection' => $patient->rut,
            'tipo_atencion' => 'PRIMERA_CONSULTA',
            'motivo_consulta' => 'Control de datos demográficos',
            'sintomas_principales' => 'Síntomas de prueba',
            'inicio_sintomas' => '29/11',
            'acompanante' => '0',
            'enfermedades_cronicas_presentes' => '0',
            'alergias_presentes' => '0',
            'medicamentos_habituales_presentes' => '0',
            'antecedentes_quirurgicos_presentes' => '0',
            'discapacidad_dependencia_presente' => '0',
            'medicamentos_ges_presentes' => '0',
            'programas_salud_presentes' => '0',
        ])->assertRedirect(route('patients.queue.index'))
            ->assertSessionHasNoErrors();

        $patientAfter = DB::table('pacientes')
            ->join('personas', 'personas.rut', '=', 'pacientes.rut')
            ->where('pacientes.rut', $patient->rut)
            ->first([
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
                'personas.fecha_nacimiento',
                'pacientes.sexo_registral',
                'pacientes.direccion',
                'pacientes.comuna',
                'personas.telefono',
                'pacientes.prevision',
            ]);
        $this->assertSame(
            [
                $patient->nombre,
                $patient->apellidoPaterno,
                $patient->apellidoMaterno,
                $patient->fecha_nacimiento,
                $patient->sexo_registral,
                $patient->direccion,
                $patient->comuna,
                $patient->telefono,
                $patient->prevision,
            ],
            [
                $patientAfter->nombre,
                $patientAfter->apellidoPaterno,
                $patientAfter->apellidoMaterno,
                $patientAfter->fecha_nacimiento,
                $patientAfter->sexo_registral,
                $patientAfter->direccion,
                $patientAfter->comuna,
                $patientAfter->telefono,
                $patientAfter->prevision,
            ]
        );
        $this->assertDatabaseHas('ingresos_pacientes', [
            'paciente_rut' => $patient->rut,
            'motivo_consulta' => 'Control de datos demográficos',
            'inicio_sintomas' => now()->format('Y').'-11-29',
        ]);
    }

    public function test_due_follow_up_registers_a_new_linked_control_episode(): void
    {
        $adminRut = '12345674';
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $patientRut = '123456785';
        $now = now();
        $intakePublicId = (string) Str::uuid();
        $intakeId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => $intakePublicId,
            'numero_ingreso' => 'ING-TEST-FOLLOWUP-001',
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Consulta de origen',
            'estado' => 'EN_SEGUIMIENTO',
            'registrado_por_rut' => $adminRut,
            'fecha_hora_ingreso' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $consultationPublicId = (string) Str::uuid();
        $consultationId = DB::table('consultas_medicas')->insertGetId([
            'public_id' => $consultationPublicId,
            'ingreso_id' => $intakeId,
            'usuario_rut' => $adminRut,
            'estado' => 'FINALIZADA',
            'diagnostico' => 'Diagnóstico previo',
            'plan' => 'Plan de seguimiento',
            'resultado' => 'SEGUIMIENTO',
            'fecha_seguimiento' => now()->subDay()->toDateString(),
            'fecha_hora_inicio' => $now->subDays(3),
            'finalizada_at' => $now->subDays(2),
            'created_at' => $now->subDays(3),
            'updated_at' => $now->subDays(2),
        ]);
        $this->get(route('patients.followups.index'))
            ->assertOk()
            ->assertSee('María González López')
            ->assertSee('Diagnóstico previo');

        $patientPublicId = (string) DB::table('pacientes')->where('rut', $patientRut)->value('public_id');
        $recordAccess = app(RecordAccessService::class);
        $createUrl = $recordAccess->signedRoute(
            'patients.followups.create',
            'ingresos_pacientes',
            $intakePublicId,
            ['intakePublicId' => $intakePublicId, 'consultationPublicId' => $consultationPublicId],
            request()
        );

        $this->get($createUrl)
            ->assertOk()
            ->assertSee('Registrar episodio de control')
            ->assertSee('Plan de seguimiento');

        $storeUrl = $recordAccess->signedRoute(
            'patients.followups.store',
            'ingresos_pacientes',
            $intakePublicId,
            ['intakePublicId' => $intakePublicId, 'consultationPublicId' => $consultationPublicId],
            request()
        );
        $this->post($storeUrl, [
            'motivo_consulta' => 'Control de evolución',
            'sintomas_principales' => 'Sin cambios',
            'acompanante' => false,
        ])->assertRedirect(route('patients.queue.index'));

        $this->assertDatabaseHas('ingresos_pacientes', [
            'consulta_origen_id' => $consultationId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'CONTROL',
            'motivo_consulta' => 'Control de evolución',
            'estado' => 'REGISTRADO',
        ]);
        $this->assertDatabaseHas('consultas_medicas', [
            'consulta_id' => $consultationId,
            'estado' => 'FINALIZADA',
            'resultado' => 'SEGUIMIENTO',
        ]);
        $this->get(route('patients.followups.index'))
            ->assertOk()
            ->assertDontSee('Diagnóstico previo');
        $this->assertSame($patientPublicId, DB::table('pacientes')->where('rut', $patientRut)->value('public_id'));
        $newEpisodePublicId = (string) DB::table('ingresos_pacientes')
            ->where('consulta_origen_id', $consultationId)
            ->value('public_id');
        $documentUrl = $recordAccess->signedRoute(
            'patients.intakes.document',
            'ingresos_pacientes',
            $newEpisodePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $newEpisodePublicId],
            request()
        );
        $this->get($documentUrl)
            ->assertOk()
            ->assertSee('Seguimiento de origen')
            ->assertSee('ING-TEST-FOLLOWUP-001')
            ->assertSee('Plan anterior');
    }

    public function test_unclassified_intakes_are_identified_and_not_sorted_to_the_end(): void
    {
        $adminRut = '12345674';
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $patientRut = '123456785';
        $timestamp = now()->toDateTimeString();
        $unclassifiedId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'numero_ingreso' => 'ING-TEST-UNCLASSIFIED',
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Episodio sin clasificación',
            'estado' => 'REGISTRADO',
            'registrado_por_rut' => $adminRut,
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $classifiedId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'numero_ingreso' => 'ING-TEST-CLASSIFIED',
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Episodio clasificado',
            'estado' => 'REGISTRADO',
            'registrado_por_rut' => $adminRut,
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $pendingClassificationId = DB::table('ingresos_pacientes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'numero_ingreso' => 'ING-TEST-PENDING-CLASSIFICATION',
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Clasificación pendiente',
            'estado' => 'EN_EVALUACION',
            'registrado_por_rut' => $adminRut,
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        DB::table('evaluaciones_iniciales')->insert([
            'ingreso_id' => $classifiedId,
            'prioridad_atencion' => 'INMEDIATA',
            'registrado_por_rut' => $adminRut,
        ]);
        DB::table('evaluaciones_iniciales')->insert([
            'ingreso_id' => $pendingClassificationId,
            'prioridad_atencion' => 'HABITUAL',
            'registrado_por_rut' => $adminRut,
        ]);

        $content = $this->get(route('patients.queue.index'))
            ->assertOk()
            ->assertSee('Sin clasificar')
            ->assertDontSee('ING-TEST-PENDING-CLASSIFICATION')
            ->getContent();

        $this->assertLessThan(
            strpos($content, 'ING-TEST-CLASSIFIED'),
            strpos($content, 'ING-TEST-UNCLASSIFIED')
        );
        $this->assertDatabaseHas('ingresos_pacientes', ['ingreso_id' => $unclassifiedId]);
    }

    public function test_pending_classification_stays_in_initial_evaluation_until_resolved(): void
    {
        $adminRut = '12345674';
        $patientRut = '123456785';
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $timestamp = now();
        $intakePublicId = (string) Str::uuid();
        DB::table('ingresos_pacientes')->insert([
            'public_id' => $intakePublicId,
            'numero_ingreso' => 'ING-TEST-CLASSIFICATION',
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'tipo_atencion' => 'ESPONTANEA',
            'motivo_consulta' => 'Pendiente de clasificación',
            'estado' => 'EN_EVALUACION',
            'atendido_por_rut' => $adminRut,
            'inicio_atencion_en' => $timestamp,
            'registrado_por_rut' => $adminRut,
            'fecha_hora_ingreso' => $timestamp,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);
        $patientPublicId = (string) DB::table('pacientes')->where('rut', $patientRut)->value('public_id');
        $this->get(route('patients.queue.index'))->assertOk();
        $storeUrl = app(RecordAccessService::class)->signedRoute(
            'patients.assessments.store',
            'ingresos_pacientes',
            $intakePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $intakePublicId],
            request()
        );
        $createUrl = app(RecordAccessService::class)->signedRoute(
            'patients.assessments.create',
            'ingresos_pacientes',
            $intakePublicId,
            ['patientPublicId' => $patientPublicId, 'intakePublicId' => $intakePublicId],
            request()
        );
        $this->get($createUrl)
            ->assertOk()
            ->assertSee('assessment-patient-grid', false)
            ->assertSee('assessment-priority-card', false)
            ->assertSee('assessment-destination-card', false)
            ->assertSee('assessment-actions', false);

        $this->post($storeUrl, [
            'resultado_evaluacion' => 'Intento incompleto',
            'derivacion_externa' => false,
            'accion_evaluacion' => 'GUARDAR_AVANCE',
        ])->assertRedirect(route('patients.queue.index'));

        $this->post($storeUrl, [
            'resultado_evaluacion' => '',
            'derivacion_externa' => false,
            'accion_evaluacion' => 'FINALIZAR',
        ])->assertSessionHasErrors([
            'resultado_evaluacion',
            'prioridad_atencion',
        ]);

        $this->post($storeUrl, [
            'resultado_evaluacion' => 'Priorización heredada',
            'prioridad_atencion' => 'PENDIENTE',
            'derivacion_externa' => false,
            'accion_evaluacion' => 'FINALIZAR',
            'estado_conciencia' => 'CONSCIENTE',
            'estado_movilidad' => 'SIN_AYUDA',
            'estado_respiratorio' => 'SIN_DIFICULTAD_APARENTE',
            'estado_general' => 'SIN_ALTERACIONES_EVIDENTES',
            'dolor' => '0',
            'sangrado' => '0',
        ])->assertSessionHasErrors('prioridad_atencion');

        $this->post($storeUrl, [
            'resultado_evaluacion' => 'Dolor sin intensidad',
            'prioridad_atencion' => 'HABITUAL',
            'derivacion_externa' => false,
            'accion_evaluacion' => 'FINALIZAR',
            'estado_conciencia' => 'CONSCIENTE',
            'estado_movilidad' => 'SIN_AYUDA',
            'estado_respiratorio' => 'SIN_DIFICULTAD_APARENTE',
            'estado_general' => 'SIN_ALTERACIONES_EVIDENTES',
            'dolor' => '1',
            'sangrado' => '0',
        ])->assertSessionHasErrors('intensidad_dolor');

        $this->post($storeUrl, [
            'resultado_evaluacion' => 'Clasificación todavía pendiente',
            'derivacion_externa' => false,
            'accion_evaluacion' => 'GUARDAR_AVANCE',
            'estado_conciencia' => 'CONSCIENTE',
            'estado_movilidad' => 'SIN_AYUDA',
            'estado_respiratorio' => 'SIN_DIFICULTAD_APARENTE',
            'estado_general' => 'SIN_ALTERACIONES_EVIDENTES',
            'dolor' => '0',
            'sangrado' => '0',
        ])->assertRedirect(route('patients.queue.index'))
            ->assertSessionHas('status', 'Avance guardado. El episodio continúa en evaluación.');
        $this->assertDatabaseHas('ingresos_pacientes', [
            'public_id' => $intakePublicId,
            'estado' => 'EN_EVALUACION',
            'atendido_por_rut' => $adminRut,
        ]);
        $this->get(route('patients.queue.index'))
            ->assertOk()
            ->assertDontSee('Continuar evaluación')
            ->assertDontSee('Iniciar evaluación')
            ->assertDontSee('Evaluaciones en curso');
        $this->get(route('patients.consultations.queue'))
            ->assertOk()
            ->assertDontSee('ING-TEST-CLASSIFICATION');

        $this->post($storeUrl, [
            'resultado_evaluacion' => 'Clasificación completada',
            'prioridad_atencion' => 'HABITUAL',
            'derivacion_externa' => false,
            'accion_evaluacion' => 'FINALIZAR',
            'estado_conciencia' => 'CONSCIENTE',
            'estado_movilidad' => 'SIN_AYUDA',
            'estado_respiratorio' => 'SIN_DIFICULTAD_APARENTE',
            'estado_general' => 'SIN_ALTERACIONES_EVIDENTES',
            'dolor' => '0',
            'sangrado' => '0',
        ])->assertRedirect(route('patients.queue.index'));
        $this->assertDatabaseHas('ingresos_pacientes', [
            'public_id' => $intakePublicId,
            'estado' => 'LISTO_MEDICO',
            'atendido_por_rut' => null,
        ]);
        $this->get(route('patients.consultations.queue'))
            ->assertOk()
            ->assertSee('ING-TEST-CLASSIFICATION')
            ->assertSee('Tomar atención');
    }

    public function test_partial_clinical_queue_pagination_returns_only_the_requested_list(): void
    {
        $this->get(route('patients.queue.waiting.page', ['page' => 2]), [
            'X-Pagination-Listing' => 'patients.queue.index.pendientes_page',
            'Accept' => 'text/html',
        ])
            ->assertOk()
            ->assertSee('data-record-list="patients.queue.index.pendientes_page"', false)
            ->assertDontSee('Evaluaciones en curso');

        $this->get(route('patients.consultations.assigned.page', ['page' => 2]), [
            'X-Pagination-Listing' => 'patients.consultations.queue.asignados_page',
            'Accept' => 'text/html',
        ])
            ->assertOk()
            ->assertSee('data-record-list="patients.consultations.queue.asignados_page"', false)
            ->assertDontSee('Disponibles para atención')
            ->assertDontSee('En consulta');
    }

    public function test_admin_role_display_names_preserve_their_permission_slugs(): void
    {
        $this->assertDatabaseHas('roles', ['slug' => 'gerencia', 'nombre' => 'Gerencia']);
        $this->assertDatabaseHas('roles', ['slug' => 'admin_sede', 'nombre' => 'Administrador']);
        $this->assertTrue(auth()->user()->isSystemAdmin());
    }

    public function test_demo_seeder_adds_example_data_and_is_idempotent(): void
    {
        $this->seed(DemoDataSeeder::class);
        $this->seed(DemoDataSeeder::class);

        $this->assertSame(5, DB::table('productos')->where('numero_serie', 'like', 'DEMO-%')->count());
        $this->assertSame(5, DB::table('pacientes')
            ->join('personas', 'personas.rut', '=', 'pacientes.rut')
            ->whereIn('personas.nombres', ['Elena', 'Roberto', 'Patricia', 'Óscar', 'Inés'])
            ->count());
        $this->assertSame(2, DB::table('remesas')->where('codigo_remesa', 'like', 'DEMO-REM-%')->count());
        $this->assertSame(5, DB::table('movimientos_inventario')->where('referencia_tipo', 'DEMO_DATA')->count());
        $this->assertSame(4, DB::table('solicitudes_reposicion')
            ->join('solicitud_reposicion_detalle', 'solicitud_reposicion_detalle.solicitud_id', '=', 'solicitudes_reposicion.solicitud_id')
            ->whereIn('solicitud_reposicion_detalle.producto_id', DB::table('productos')->where('numero_serie', 'like', 'DEMO-%')->select('producto_id'))
            ->count());
    }

    public function test_module_operations_move_to_the_role_aware_sidebar(): void
    {
        $defaultRoutes = [
            'pacientes' => 'patients.index',
            'personal' => 'professionals.index',
            'recetas' => 'recipes.index',
            'programas' => 'programs.index',
            'personas-autorizadas' => 'authorized-people.index',
            'remesas' => 'supplies.index',
            'inventario' => 'inventory.index',
            'carros' => 'carts.index',
            'dispensaciones' => 'dispensations.index',
            'reportes' => 'reports.deliveries',
            'administracion' => 'users.index',
            'alertas' => 'alerts.map',
        ];
        foreach ($defaultRoutes as $module => $routeName) {
            $this->get(route('module-hubs.show', $module))
                ->assertRedirect(route($routeName));
        }

        $this->get(route('module-hubs.show', 'libro-digital'))
            ->assertRedirect(route('controlled-ledger.index'));
        $this->get(route('alerts.index'))->assertRedirect(route('alerts.map'));
        $this->get(route('alerts.map'))
            ->assertOk()
            ->assertSee('Mapa operativo')
            ->assertSee(route('alerts.history'), false)
            ->assertDontSee('Mapa crítico')
            ->assertDontSee('alert-history-card', false)
            ->assertDontSee('Volver a Alertas');

        $this->get(route('dashboard'))
            ->assertSee(route('categories.index'), false)
            ->assertDontSee(route('categories.create'), false)
            ->assertSee(route('locations.index'), false)
            ->assertSee(route('inventory.transfers.index'), false)
            ->assertDontSee(route('inventory.transfer.form'), false)
            ->assertDontSee(route('supplies.receive.form'), false)
            ->assertDontSee(route('professionals.create'), false)
            ->assertDontSee('Registrar personal', false)
            ->assertDontSee('Registrar recepción de remesa', false)
            ->assertDontSee('Crear categoría', false)
            ->assertDontSee('Registrar traspaso', false)
            ->assertSee('>Personal</span>', false)
            ->assertSee('<i class="fa-solid fa-user-doctor" aria-hidden="true"></i><span>Personal</span>', false)
            ->assertSee('>Usuarios</span>', false)
            ->assertSee('<i class="fa-solid fa-user" aria-hidden="true"></i><span>Usuarios</span>', false)
            ->assertSee('>Remesas</span>', false)
            ->assertSee('>Existencias</span>', false)
            ->assertSee('<i class="fa-solid fa-boxes-stacked" aria-hidden="true"></i><span>Existencias</span>', false)
            ->assertSee('>Categorías</span>', false)
            ->assertSee('>Ubicaciones</span>', false)
            ->assertDontSee('href="'.route('sedes.index').'"', false)
            ->assertSee(route('reports.kardex'), false)
            ->assertSee(route('alerts.history'), false);

        $this->get(route('professionals.index'))
            ->assertSee(route('professionals.create'), false)
            ->assertSee('Registrar personal', false);
        $this->get(route('users.index'))
            ->assertSee('Crear cuenta', false);
        $this->get(route('recipes.index'))
            ->assertSee(route('recipes.create'), false)
            ->assertSee('Registrar receta', false);
        $this->get(route('supplies.index'))
            ->assertSee(route('supplies.receive.form'), false)
            ->assertSee('Registrar recepción', false);
        $this->get(route('supplies.requests.index'))
            ->assertSee(route('supplies.requests.create'), false)
            ->assertSee('Solicitar reposición', false);
        $this->get(route('categories.index'))
            ->assertSee(route('categories.create'), false)
            ->assertSee('Nueva categoría', false);
        $this->get(route('inventory.transfers.index'))
            ->assertSee(route('inventory.transfer.form'), false)
            ->assertSee('Nuevo traspaso', false);

        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        $technicianRoleId = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        $adminRoleId = DB::table('roles')->where('nombre', 'Administrador')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $pharmacistRoleId]);
        $this->get(route('dashboard'))
            ->assertSee(route('categories.index'), false)
            ->assertDontSee(route('categories.create'), false)
            ->assertSee(route('locations.index'), false)
            ->assertDontSee(route('products.create'), false)
            ->assertSee(route('alerts.history'), false);
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $technicianRoleId]);
        $this->get(route('dashboard'))
            ->assertDontSee(route('categories.create'), false)
            ->assertDontSee(route('locations.index'), false)
            ->assertDontSee(route('inventory.transfer.form'), false)
            ->assertDontSee(route('alerts.history'), false)
            ->assertSee(route('inventory.adjustments.index'), false)
            ->assertDontSee(route('supplies.requests.create'), false)
            ->assertDontSee(route('supplies.receive.form'), false);
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $adminRoleId]);
        $this->get(route('dashboard'))
            ->assertSee('Personal', false)
            ->assertDontSee('Crear cuenta', false);
    }

    // Verifica permisos de recepción, ajustes y traspasos según el rol.
    public function test_inventory_and_supply_operations_follow_role_permissions(): void
    {
        $userRut = auth()->id();
        $technicianRoleId = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');

        DB::table('usuarios')->where('rut', $userRut)->update([
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
        $this->actingAs(Usuario::where('rut', $userRut)->firstOrFail());
        DB::table('usuario_rol')->where('usuario_rut', $userRut)->update(['rol_id' => $technicianRoleId]);

        $this->get(route('supplies.requests.create'))->assertOk();
        $this->get(route('supplies.receive.form'))->assertOk();
        $this->get(route('supplies.requests.products.search', ['q' => 'pa']))->assertOk();
        $this->get(route('inventory.adjust.form'))->assertOk();
        $this->get(route('inventory.adjustments.index'))->assertOk();
        $sampleProductId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $this->getJson(route('inventory.adjust.options', ['producto_id' => $sampleProductId]))
            ->assertOk()
            ->assertJsonStructure(['lotes']);
        $this->patch(route('inventory.adjustments.resolve', 1), ['decision' => 'APROBAR'])->assertForbidden();
        $this->get(route('inventory.transfer.form'))->assertForbidden();
        $this->getJson(route('inventory.transfer.options', ['producto_id' => $sampleProductId]))->assertForbidden();
        $this->from(route('inventory.adjust.form'))->post(route('inventory.adjust'), [])
            ->assertRedirect(route('inventory.adjust.form'))
            ->assertSessionHasErrors('lote_id');
        $this->from(route('inventory.index'))->post(route('inventory.transfer'), [])->assertForbidden();
        $this->from(route('inventory.index'))->post(route('inventory.receive'), [])
            ->assertRedirect(route('supplies.receive.form'))
            ->assertSessionHas('info');
        $this->from(route('supplies.requests.create'))->post(route('supplies.requests.store'), [])
            ->assertRedirect(route('supplies.requests.create'))
            ->assertSessionHasErrors('detalles');
        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [])
            ->assertRedirect(route('supplies.receive.form'))
            ->assertSessionHasErrors('codigo_remesa');
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'ACCESO_DENEGADO',
            'entidad' => 'traspasos_inventario',
            'resultado' => 'RECHAZADO',
        ]);

        DB::table('usuario_rol')->where('usuario_rut', $userRut)->update(['rol_id' => $pharmacistRoleId]);
        $this->get(route('inventory.adjust.form'))->assertOk();
        $this->get(route('inventory.adjustments.index'))->assertOk();
        $this->get(route('inventory.transfer.form'))->assertOk();
        $this->getJson(route('inventory.transfer.options', ['producto_id' => $sampleProductId]))
            ->assertOk()
            ->assertJsonStructure(['lotes']);
        $this->from(route('inventory.adjust.form'))->post(route('inventory.adjust'), [])
            ->assertRedirect(route('inventory.adjust.form'))
            ->assertSessionHasErrors('lote_id');
        $this->from(route('inventory.transfer.form'))->post(route('inventory.transfer'), [])
            ->assertRedirect(route('inventory.transfer.form'))
            ->assertSessionHasErrors('lote_id');
        $this->get(route('carts.paro.create'))
            ->assertOk()
            ->assertSee('id="registrar-uso-paro"', false)
            ->assertSee('Registrar uso del Carro de Paro')
            ->assertDontSee('id="existencias-carros"', false);
    }

    public function test_program_creation_and_authorized_person_registration_follow_role_permissions(): void
    {
        $adminRut = '12345674';
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $adminRoleId = DB::table('roles')->where('sede_id', $sedeId)->where('slug', 'admin-sede-'.$sedeId)->value('rol_id');
        $pharmacistRoleId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('nombre', 'Químico Farmacéutico')
            ->value('rol_id');
        $technicianRoleId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');

        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->update(['rol_id' => $technicianRoleId]);
        DB::table('usuarios')->where('rut', $adminRut)->update(['sede_id' => $sedeId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));
        $this->get(route('module-hubs.show', 'programas'))
            ->assertRedirect(route('programs.index'));
        $this->get(route('dashboard'))
            ->assertDontSee(route('programs.create'), false);
        $this->get(route('programs.index'))
            ->assertOk()
            ->assertDontSee('id="crear-programa"', false);
        $this->post(route('programs.store'), ['nombre' => 'Programa no permitido'])
            ->assertForbidden();

        $this->get(route('module-hubs.show', 'personas-autorizadas'))
            ->assertRedirect(route('authorized-people.index'));
        $this->get(route('dashboard'))
            ->assertDontSee(route('authorized-people.create'), false);
        $this->get(route('authorized-people.index'))
            ->assertOk()
            ->assertSee('Personas Autorizadas')
            ->assertSee(route('authorized-people.create'), false);
        $this->get(route('authorized-people.create'))
            ->assertOk()
            ->assertSee('id="nueva-persona-autorizada"', false);
        $this->post(route('authorized-people.store'), [
            'paciente_rut' => '123456785',
            'rut' => '10.555.555-5',
            'nombre' => 'Representante',
            'apellidoPaterno' => 'Técnico',
            'apellidoMaterno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-01',
            'vinculo' => 'Cuidador',
        ])->assertRedirect(route('authorized-people.index'));
        $this->assertDatabaseHas('personas_autorizadas', [
            'rut' => '105555555',
            'paciente_rut' => '123456785',
        ]);
        $this->assertDatabaseHas('personas', ['rut' => '105555555', 'nombres' => 'Representante']);

        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->update(['rol_id' => $pharmacistRoleId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));
        $this->get(route('module-hubs.show', 'programas'))
            ->assertRedirect(route('programs.index'));
        $this->get(route('dashboard'))
            ->assertDontSee(route('programs.create'), false);
        $this->get(route('programs.index'))->assertOk()->assertDontSee('Crear programa');
        $this->get(route('programs.create'))->assertForbidden();
        $this->post(route('programs.store'), ['nombre' => 'Programa farmacéutico'])
            ->assertForbidden();

        $gerenciaRoleId = (int) DB::table('roles')->whereNull('sede_id')->where('slug', 'gerencia')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->update(['rol_id' => $gerenciaRoleId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $programData = [
            'sede_id' => $sedeId,
            'nombre' => 'Programa farmacéutico',
            'descripcion' => 'Catálogo configurado por Gerencia.',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addYear()->toDateString(),
            'productos' => [['producto_id' => $productId, 'cantidad_maxima' => 30]],
        ];
        $this->get(route('programs.index'))->assertOk()->assertSee(route('programs.create'), false);
        $this->get(route('programs.create'))
            ->assertOk()
            ->assertSee('id="crear-programa"', false)
            ->assertSee('Productos del programa');
        $this->post(route('programs.store'), $programData)
            ->assertRedirect(route('programs.index'));
        $this->assertDatabaseHas('programas_salud', ['nombre' => 'Programa farmacéutico']);
        $programId = DB::table('programas_salud')->where('nombre', 'Programa farmacéutico')->value('programa_id');
        $programPublicId = (string) DB::table('programas_salud')->where('programa_id', $programId)->value('public_id');
        $this->get($this->signedRecordUrl(
            'programs.edit',
            'programas',
            'programPublicId',
            $programPublicId
        ))
            ->assertOk()
            ->assertSee('Editar programa')
            ->assertSee('value="Programa farmacéutico"', false);
        $this->put($this->signedRecordUrl(
            'programs.update',
            'programas',
            'programPublicId',
            $programPublicId
        ), [
            'nombre' => 'Programa farmacéutico editado',
            'descripcion' => 'Descripción actualizada',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addYear()->toDateString(),
            'productos' => [['producto_id' => $productId, 'cantidad_maxima' => 25]],
        ])->assertRedirect(route('programs.index'));
        $this->assertDatabaseHas('programas_salud', ['programa_id' => $programId, 'nombre' => 'Programa farmacéutico editado']);
        $this->patch($this->signedRecordUrl(
            'programs.toggle',
            'programas',
            'programPublicId',
            $programPublicId
        ))->assertRedirect(route('programs.index'));
        $this->assertDatabaseHas('programas_salud', ['programa_id' => $programId, 'activo' => false]);
        $this->get(route('authorized-people.create'))
            ->assertForbidden()
            ->assertSee('No fue posible mostrar el contenido solicitado.')
            ->assertSee('icono.jpg?v=', false);

        DB::table('usuario_rol')->where('usuario_rut', $adminRut)->update(['rol_id' => $adminRoleId]);
        $this->actingAs(Usuario::query()->findOrFail($adminRut));
    }

    public function test_unknown_urls_render_the_custom_not_found_page(): void
    {
        $this->get('/efwefe')
            ->assertNotFound()
            ->assertSee('Página no encontrada')
            ->assertSee('icono.jpg?v=', false);
    }

    public function test_forms_expose_rut_validation_and_usb_barcode_scanner(): void
    {
        $this->get(route('patients.create'))
            ->assertOk()
            ->assertSee('data-rut-input', false)
            ->assertSee('data-rut-error', false);

        $unidosisProductId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $unidosisLocationId = DB::table('carros')->where('tipo_carro', 'UNIDOSIS')->value('ubicacion_id');
        DB::table('tratamientos')->insert([
            'paciente_rut' => '123456785',
            'descripcion' => 'Tratamiento para revisar el formulario',
            'fecha_inicio' => now()->toDateString(),
            'activo' => true,
        ]);
        $unidosisLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $unidosisProductId,
            'numero_lote' => 'FORM-UNIDOSIS-01',
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $unidosisLotId,
            'ubicacion_id' => $unidosisLocationId,
            'cantidad' => 1,
        ]);

        $this->get(route('carts.unidosis.create'))
            ->assertOk()
            ->assertSee('No hay recetas elegibles para Unidosis')
            ->assertDontSee('data-unidosis-form', false);

        $dispensationForm = $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('data-product-select', false)
            ->assertSee('data-product-search-input', false)
            ->assertSee('<dialog', false)
            ->assertSee('name="autorizador_rut"', false)
            ->assertSee('name="autorizador_password"', false)
            ->assertSee('data-prescription-verification', false)
            ->assertSee('name="confirmacion_receta"', false)
            ->assertSee('data-toggle-authorized-person', false)
            ->assertSee('name="nueva_persona_autorizada[rut]"', false)
            ->assertSee('name="nueva_persona_autorizada[vinculo]"', false)
            ->assertSee('name="observacion"', false)
            ->assertSee('data-prescription-fefo', false)
            ->assertSee('data-product-image-trigger', false)
            ->assertSee('data-dispensation-product-image-dialog', false)
            ->assertDontSee('data-product-availability', false)
            ->assertSee('data-barcode-url', false)
            ->assertDontSee('data-barcode-input', false)
            ->assertDontSee('Leer código')
            ->assertSee('data-dispensation-details', false)
            ->assertSee('Medicamentos prescritos')
            ->assertSee('Verificación de la receta presentada')
            ->assertSee('data-recipe-medicine-rows', false)
            ->assertSee('Fármaco prescrito')
            ->assertSee('Indicaciones médicas')
            ->assertSee('cotejé la información registrada con la receta presentada')
            ->assertSee('Selecciona un paciente para cargar sus recetas vigentes.')
            ->assertSee('Buscar medicamento por nombre')
            ->assertSee('data-name="cantidad"', false)
            ->assertSee('data-name="unidades_por_toma"', false)
            ->assertSee('Dosis por toma')
            ->assertDontSee('tomas_diarias')
            ->assertSee('data-name="duracion_dias"', false)
            ->assertSee('data-name="frecuencia"', false)
            ->assertSee('data-name="cantidad_indicada"', false)
            ->assertSee('data-toggle-sos-treatment', false)
            ->assertDontSee('data-name="es_sos"', false)
            ->assertSee('data-name="indicaciones"', false);
        $dispensationForm->assertDontSee('Selecciona del catálogo completo');
        $this->get(route('dispensations.deliveries'))
            ->assertOk()
            ->assertDontSee('data-controlled-auth', false);
    }

    public function test_dispensation_product_search_returns_name_and_vitrine_stock_without_loading_the_catalog(): void
    {
        $response = $this->getJson(route('dispensations.products.search', ['q' => 'Losartán']));
        $response->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.nombre', 'Losartán 50 mg')
            ->assertJsonPath('0.stock_disponible', 300)
            ->assertJsonStructure([['unidad_base_codigo']]);

        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertDontSee('Amoxicilina 500 mg')
            ->assertSee('data-product-search-input', false);
    }

    public function test_dispensation_form_renders_image_url_for_preselected_products(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        DB::table('productos')->where('producto_id', $productId)->update([
            'imagen_producto' => 'products/preselected-dispensation.jpg',
        ]);

        $this->withSession(['_old_input' => ['detalles' => [['producto_id' => $productId]]]])
            ->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('data-image-url="'.Storage::disk('public')->url('products/preselected-dispensation.jpg').'"', false);
    }

    public function test_seeded_administrator_can_sign_in(): void
    {
        auth()->logout();

        $this->post(route('login.store'), [
            'rut' => ' 1.234.567-4 ',
            'password' => self::ADMIN_TEST_PASSWORD,
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticated();
    }

    public function test_api_authenticates_with_the_existing_session_and_serves_dashboard_json(): void
    {
        auth()->logout();

        $this->get('/api/v1/csrf-cookie')
            ->assertNoContent()
            ->assertCookie('XSRF-TOKEN');

        $this->getJson('/api/v1/user')->assertUnauthorized();

        $this->postJson('/api/v1/login', [
            'rut' => '1.234.567-4',
            'password' => self::ADMIN_TEST_PASSWORD,
        ])->assertOk()
            ->assertJsonPath('data.rut', '12345674')
            ->assertJsonPath('data.nombre', 'Administración CESFAM Farmacia')
            ->assertJsonPath('data.roles.0', 'admin_sistema');

        $this->getJson('/api/v1/dashboard')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'stockCount',
                    'deliveries',
                    'dispensationActivity',
                    'selectedActivityPeriod',
                    'stockByCategory',
                    'mostDispensed',
                ],
            ]);

        $this->postJson('/api/v1/logout')
            ->assertOk()
            ->assertJsonPath('data.message', 'Sesión cerrada');

        $this->getJson('/api/v1/user')->assertUnauthorized();
    }

    public function test_web_and_api_login_routes_share_progressive_cooldown_for_invalid_requests(): void
    {
        auth()->logout();
        $credentials = ['rut' => 'invalid', 'password' => 'incorrecta'];

        foreach (range(1, 3) as $attempt) {
            $response = $this->postJson('/api/v1/login', $credentials)->assertUnprocessable();
            if ($attempt < 3) {
                $response->assertJsonMissingPath('retry_after');
            } else {
                $response->assertJsonPath('retry_after', 10);
            }
        }
        $this->postJson('/api/v1/login', $credentials)->assertStatus(423);
        $this->post('/login', $credentials)
            ->assertRedirect(route('login'))
            ->assertSessionHasErrors('rut')
            ->assertSessionHas('login_cooldown_until');
    }

    public function test_production_rejects_debug_and_insecure_session_configuration(): void
    {
        $this->app->detectEnvironment(static fn () => 'production');
        config([
            'app.env' => 'production',
            'app.debug' => true,
            'session.secure' => true,
            'trustedproxy.proxies' => ['10.0.1.10'],
        ]);
        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('Production must reject APP_DEBUG=true.');
        } catch (\LogicException $exception) {
            $this->assertSame('APP_DEBUG must be false in production.', $exception->getMessage());
        }

        config([
            'app.debug' => false,
            'session.secure' => false,
        ]);
        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('Production must reject an insecure session cookie.');
        } catch (\LogicException $exception) {
            $this->assertSame('SESSION_SECURE_COOKIE must be true in production.', $exception->getMessage());
        }

        config([
            'session.secure' => true,
            'trustedproxy.proxies' => [],
        ]);
        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('Production must reject an empty trusted proxy list.');
        } catch (\LogicException $exception) {
            $this->assertSame(
                'Set TRUSTED_PROXIES to the private frontend proxy addresses in production.',
                $exception->getMessage(),
            );
        }

        foreach (['*', '0.0.0.0/0', 'REMOTE_ADDR'] as $unsafeProxy) {
            config(['trustedproxy.proxies' => [$unsafeProxy]]);
            try {
                (new AppServiceProvider($this->app))->boot();
                $this->fail('Production must reject wildcard trusted proxies.');
            } catch (\LogicException $exception) {
                $this->assertSame('TRUSTED_PROXIES must not trust all IP addresses.', $exception->getMessage());
            }
        }
    }

    public function test_administrator_seeder_migrates_legacy_rut_and_preserves_password(): void
    {
        $oldRut = '111111111';
        $newRut = '12345674';
        $adminRoleId = DB::table('roles')->where('nombre', 'Administrador')->value('rol_id');
        $passwordHash = Hash::make('existing-admin-password');

        DB::table('usuario_rol')->where('usuario_rut', $newRut)->delete();
        DB::table('personal_salud')->where('rut', $newRut)->delete();
        DB::table('usuarios')->where('rut', $newRut)->delete();
        $newPersonaId = DB::table('personas')->where('rut', $newRut)->value('persona_id');
        if ($newPersonaId !== null) {
            DB::table('person_contact_claims')->where('persona_id', $newPersonaId)->delete();
        }
        DB::table('personas')->where('rut', $newRut)->delete();
        $legacyPersonaId = DB::table('personas')->insertGetId([
            'rut' => $oldRut,
            'nombres' => 'Administración',
            'apellido_paterno' => 'CESFAM',
            'apellido_materno' => 'Farmacia',
            'fecha_nacimiento' => '1970-01-01',
            'telefono' => null,
        ]);
        DB::table('usuarios')->insert([
            'rut' => $oldRut,
            'persona_id' => $legacyPersonaId,
            'password_hash' => $passwordHash,
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $oldRut, 'rol_id' => $adminRoleId]);

        $this->seed(AdministratorSeeder::class);

        $this->assertDatabaseMissing('usuarios', ['rut' => $oldRut]);
        $this->assertDatabaseHas('usuarios', ['rut' => $newRut, 'password_hash' => $passwordHash]);
        $this->assertDatabaseHas('personas', ['rut' => $newRut, 'nombres' => 'Administración']);
        $this->assertDatabaseMissing('personas', ['rut' => $oldRut]);
        $this->assertDatabaseHas('usuario_rol', ['usuario_rut' => $newRut, 'rol_id' => $adminRoleId]);
    }

    public function test_rut_is_canonicalized_and_validated_with_modulo_11(): void
    {
        $this->assertSame('11111111K', Rut::limpiarRut(' 11111111-k '));
        $this->assertTrue(Rut::validarRut('11.111.111-1'));
        $this->assertTrue(Rut::validarRut('111111111'));
        $this->assertTrue(Rut::validarRut('10000013K'));
        $this->assertTrue(Rut::validarRut('10.000.004-0'));
        $this->assertTrue(Rut::validarRut(' 10000013-k '));
        $this->assertFalse(Rut::validarRut('17.492.355-K'));
        $this->assertFalse(Rut::validarRut('20.143.680-0'));
        $this->assertFalse(Rut::validarRut(' 11111111-k '));
        $this->assertFalse(Rut::validarRut('11.111.111-2'));
        $this->assertFalse(Rut::validarRut('111111111; DROP TABLE usuarios'));
    }

    public function test_quantity_formatting_omits_unnecessary_decimal_zeroes(): void
    {
        $this->assertSame('1.200', NumberFormat::format('1200.00'));
        $this->assertSame('12,5', NumberFormat::format('12.50'));
        $this->assertSame('—', NumberFormat::format(null));
    }

    public function test_invalid_rut_is_rejected_before_registration_and_login(): void
    {
        $this->post(route('patients.store'), [
            'rut' => '11.111.111-2',
            'nombre' => 'Inválido',
            'apellidoPaterno' => 'De Prueba',
            'apellidoMaterno' => 'CESFAM',
        ])->assertSessionHasErrors('rut');
        $this->assertDatabaseMissing('pacientes', ['rut' => '111111112']);

        auth()->logout();
        $this->post(route('login.store'), [
            'rut' => '11.111.111-2',
            'password' => self::ADMIN_TEST_PASSWORD,
        ])->assertSessionHasErrors(['rut' => 'Credenciales inválidas']);
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('notification-toast-error', false)
            ->assertSee('Revisa la información ingresada:')
            ->assertDontSee('class="flash flash-error"', false);
        $this->assertGuest();

        $this->post(route('login.store'), [
            'rut' => '1.234.567-4',
            'password' => 'incorrecta',
        ])->assertSessionHasErrors(['rut' => 'Credenciales inválidas']);
    }

    public function test_administrator_can_create_user_with_schema_name_fields(): void
    {
        $siteId = (int) session('active_sede_id');
        $roleId = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        $pharmacistRoleId = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Químico Farmacéutico')->value('rol_id');

        $this->get(route('users.create'))
            ->assertOk()
            ->assertSee('data-chilean-mobile-phone', false)
            ->assertSee('pattern="[0-9]{8}"', false)
            ->assertSee('>+56 9</span>', false)
            ->assertSee('<option value="'.$roleId.'"', false)
            ->assertSee('Técnico Farmacéutico')
            ->assertSee('<option value="'.$pharmacistRoleId.'"', false)
            ->assertSee('Químico Farmacéutico');

        $createResponse = $this->post(route('users.store'), [
            'rut' => '10.555.555-5',
            'nombre' => 'Técnico',
            'apellidoPaterno' => 'Nuevo',
            'apellidoMaterno' => 'CESFAM',
            'telefono' => '64253187',
            'fecha_nacimiento' => '1990-01-01',
            'password' => 'UnaClaveSegura!2026',
            'rol_id' => $roleId,
        ]);
        $redirectUrl = (string) $createResponse->headers->get('Location');
        $this->assertSame('/usuarios', parse_url($redirectUrl, PHP_URL_PATH));
        $this->get($redirectUrl)->assertOk();

        $userRut = DB::table('usuarios')->where('rut', '105555555')->value('rut');
        $this->assertDatabaseHas('usuarios', [
            'rut' => '105555555',
        ]);
        $this->assertDatabaseHas('personas', [
            'rut' => '105555555',
            'nombres' => 'Técnico',
            'apellido_paterno' => 'Nuevo',
            'apellido_materno' => 'CESFAM',
            'telefono' => '+56 9 64253187',
        ]);
        $this->assertDatabaseHas('usuario_rol', ['usuario_rut' => $userRut, 'rol_id' => $roleId]);
        $this->assertSame($userRut, Usuario::findOrFail($userRut)->getKey());
    }

    public function test_user_creation_explains_required_maternal_surname_and_preserves_submitted_fields(): void
    {
        $roleId = DB::table('roles')
            ->where('sede_id', (int) session('active_sede_id'))
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        do {
            $phoneSuffix = (string) random_int(10000000, 99999999);
        } while (DB::table('person_contact_claims')->where('contact_type', 'telefono')->where('normalized_value', $phoneSuffix)->exists());

        $this->from(route('users.create'))
            ->post(route('users.store'), [
                'rut' => '10.555.555-5',
                'nombre' => 'Técnico',
                'apellidoPaterno' => 'Nuevo',
                'telefono' => '9'.$phoneSuffix,
                'password' => 'UnaClaveSegura!2026',
                'rol_id' => $roleId,
            ])
            ->assertRedirect(route('users.create'))
            ->assertSessionHasErrors(['apellidoMaterno' => 'Completa Apellido materno.'])
            ->assertSessionHas('_old_input.nombre', 'Técnico');

        $this->assertDatabaseMissing('usuarios', ['rut' => '105555555']);

        $this->get(route('users.create'))
            ->assertOk()
            ->assertSee('Apellido materno *')
            ->assertSee('Completa Apellido materno.')
            ->assertSee('value="Técnico"', false);
    }

    public function test_administrator_user_list_can_search_and_filter_by_status_and_role(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $roleId = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Químico Farmacéutico')
            ->value('rol_id');
        $inactiveUserRut = '109999999';
        $this->insertCanonicalIdentity($inactiveUserRut, 'Cuenta', 'Desactivada', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $inactiveUserRut,
            'persona_id' => DB::table('personas')->where('rut', $inactiveUserRut)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => false,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $inactiveUserRut, 'rol_id' => $roleId]);

        $this->get(route('users.index', [
            'buscar' => 'Desactivada',
            'estado' => 'inactivo',
            'rol_id' => $roleId,
        ]))
            ->assertOk()
            ->assertSee('Cuenta Desactivada Prueba')
            ->assertSee('Desactivado');

        $this->get(route('users.index', [
            'buscar' => 'Desactivada',
            'estado' => 'activo',
        ]))
            ->assertOk()
            ->assertDontSee('Cuenta Desactivada Prueba');

        $this->insertCanonicalIdentity('10000130', 'Cuenta', 'RutFormateado', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => '10000130',
            'persona_id' => DB::table('personas')->where('rut', '10000130')->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        $this->get(route('users.index', ['buscar' => '10000130']))
            ->assertOk()
            ->assertSee('Cuenta RutFormateado Prueba');
        $this->get(route('users.index', ['buscar' => '1000013-0']))
            ->assertOk()
            ->assertSee('Cuenta RutFormateado Prueba');
    }

    public function test_user_list_search_uses_compact_filter_layout(): void
    {
        $this->get(route('users.index'))
            ->assertOk()
            ->assertSee('Usuarios')
            ->assertSee('id="buscar-usuario"', false)
            ->assertDontSee('class="form-group form-span"', false);
    }

    public function test_patient_staff_and_user_lists_render_actionable_cards_and_keep_filters(): void
    {
        $siteId = (int) session('active_sede_id');
        $technicianRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        $this->insertCanonicalIdentity('106666665', 'Cuenta', 'Operativa', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => '106666665',
            'persona_id' => DB::table('personas')->where('rut', '106666665')->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => '106666665',
            'rol_id' => $technicianRoleId,
        ]);

        $this->get(route('programs.index'))
            ->assertOk()
            ->assertSee('<div class="person-card-grid">', false)
            ->assertSee('name="buscar_programa"', false)
            ->assertSee('name="estado_programa"', false)
            ->assertSee('Pacientes activos')
            ->assertDontSee('<table class="data-table">', false);

        $this->get(route('programs.affiliations.index'))
            ->assertOk()
            ->assertSee('<div class="person-card-grid">', false)
            ->assertSee('name="buscar_afiliacion"', false)
            ->assertSee('name="programa_id_afiliacion"', false)
            ->assertSee('name="estado_afiliacion"', false)
            ->assertSee('name="desde_afiliacion"', false)
            ->assertSee('name="hasta_afiliacion"', false)
            ->assertDontSee('<table class="data-table">', false);

        $this->get(route('patients.index'))
            ->assertOk()
            ->assertSee('<div class="person-card-grid searchable-cards">', false)
            ->assertSee('name="buscar"', false)
            ->assertSee('name="programa_id"', false)
            ->assertDontSee('class="person-card-status"', false)
            ->assertSee('Ficha de Paciente')
            ->assertSee('Registrar ingreso')
            ->assertDontSee('Dispensar')
            ->assertDontSee('>Editar</a>', false)
            ->assertDontSee('<table class="data-table searchable-table">', false);

        $this->get(route('professionals.index'))
            ->assertOk()
            ->assertSee('<div class="person-card-grid searchable-cards">', false)
            ->assertSee('name="buscar"', false)
            ->assertSee('name="tipo_profesional"', false)
            ->assertSee('Editar')
            ->assertSee('Desactivar')
            ->assertDontSee('<table class="data-table searchable-table">', false);

        $this->get(route('users.index'))
            ->assertOk()
            ->assertSee('<div class="person-card-grid searchable-cards">', false)
            ->assertSee('name="buscar"', false)
            ->assertSee('name="estado"', false)
            ->assertSee('name="rol_id"', false)
            ->assertSee('Editar')
            ->assertDontSee('<table class="data-table searchable-table">', false);
    }

    public function test_authorized_authorized_person_list_can_search_and_filter_by_patient_and_status(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        DB::table('personas')->insert([
            'rut' => '109876543',
            'nombres' => 'Representante',
            'apellido_paterno' => 'Revocado',
            'apellido_materno' => 'Prueba',
        ]);
        $authorizedPersonaId = DB::table('personas')->where('rut', '109876543')->value('persona_id');
        DB::table('personas_autorizadas')->insert([
            'public_id' => (string) Str::uuid(),
            'persona_id' => $authorizedPersonaId,
            'paciente_rut' => $patientId,
            'rut' => '109876543',
            'vinculo' => 'Cuidador',
            'activo' => false,
        ]);

        $this->get(route('patients.index'))
            ->assertOk()
            ->assertSee('Personas autorizadas')
            ->assertSee('Representante Revocado Prueba')
            ->assertSee('RUT 109876543 · Cuidador')
            ->assertSee('Inactivo')
            ->assertDontSee('Ver autorizaciones');

        $this->getFollowingPaginationRedirects(route('authorized-people.index', [
            'buscar' => 'Revocado',
            'paciente_rut' => $patientId,
            'estado' => 'inactivo',
        ]))
            ->assertOk()
            ->assertSee('<div class="person-card-grid searchable-cards">', false)
            ->assertSee('name="buscar"', false)
            ->assertSee('name="paciente_rut"', false)
            ->assertSee('name="estado"', false)
            ->assertSee('Representante Revocado Prueba')
            ->assertSee('Inactivo')
            ->assertSee('Vínculo: Cuidador')
            ->assertSee('Paciente representado')
            ->assertSee('Revocada')
            ->assertDontSee('Editar')
            ->assertDontSee('Activar')
            ->assertDontSee('<table class="data-table">', false);

        $this->get(route('authorized-people.index', ['estado' => 'activo']))
            ->assertOk()
            ->assertDontSee('Representante Revocado Prueba');
    }

    public function test_database_backup_command_refuses_non_mysql_connections(): void
    {
        $defaultConnection = config('database.default');
        config(['database.default' => 'sqlite']);

        try {
            $this->assertSame(1, Artisan::call('farmacia:backup'));
            $this->assertStringContainsString('DB_CONNECTION=mysql', Artisan::output());
        } finally {
            config(['database.default' => $defaultConnection]);
            DB::setDefaultConnection($defaultConnection);
        }
    }

    public function test_seeding_preserves_existing_operational_data_and_credentials(): void
    {
        $lotId = DB::table('lotes')->where('numero_lote', 'L250821')->value('lote_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $adminId = DB::table('usuarios')->where('rut', '12345674')->value('rut');
        $adminRoleIds = DB::table('usuario_rol')
            ->where('usuario_rut', $adminId)
            ->pluck('rol_id')
            ->all();
        $existingHash = Hash::make('Existing-password-2026!');

        DB::table('inventario')->where('lote_id', $lotId)->where('ubicacion_id', $locationId)->update(['cantidad' => 321]);
        DB::table('personas')->where('rut', '123456785')->update(['nombres' => 'Nombre actualizado']);
        DB::table('usuarios')->where('rut', $adminId)->update(['password_hash' => $existingHash, 'activo' => false]);

        $this->seed();

        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'ubicacion_id' => $locationId, 'cantidad' => 321]);
        $this->assertDatabaseHas('personas', ['rut' => '123456785', 'nombres' => 'Nombre actualizado']);
        $this->assertDatabaseHas('usuarios', ['rut' => $adminId, 'password_hash' => $existingHash, 'activo' => false]);
        foreach ($adminRoleIds as $roleId) {
            $this->assertDatabaseHas('usuario_rol', ['usuario_rut' => $adminId, 'rol_id' => $roleId]);
        }
    }

    public function test_patient_can_be_registered_and_duplicate_rut_is_rejected(): void
    {
        do {
            $phoneSuffix = (string) random_int(10000000, 99999999);
        } while (DB::table('person_contact_claims')->where('contact_type', 'telefono')->where('normalized_value', $phoneSuffix)->exists());

        $patient = [
            'rut' => ' 8.123.456-6 ',
            'nombre' => 'Paciente',
            'apellidoPaterno' => 'De Prueba',
            'apellidoMaterno' => 'Apellido',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => '9'.$phoneSuffix,
        ];

        $response = $this->post(route('patients.store'), $patient)->assertRedirect();
        $this->get($response->headers->get('Location'))
            ->assertOk()
            ->assertSee('data-notification-toast', false)
            ->assertSee('Paciente registrado. Desde su ficha puedes ingresar la primera atención al historial.');
        $this->assertDatabaseHas('pacientes', [
            'rut' => '81234566',
        ]);
        $this->assertDatabaseHas('personas', [
            'rut' => '81234566',
            'nombres' => 'Paciente',
            'apellido_paterno' => 'De Prueba',
            'apellido_materno' => 'Apellido',
            'telefono' => '+56 9 '.$phoneSuffix,
        ]);
        $this->assertDatabaseHas('fichas_pacientes', ['paciente_rut' => '81234566']);
        $this->post(route('patients.store'), array_merge($patient, ['telefono' => '912ABC456']))
            ->assertSessionHasErrors('telefono');
        $this->post(route('patients.store'), $patient)->assertSessionHasErrors('rut');
        $this->get(route('patients.index'))
            ->assertOk()
            ->assertSee('notification-toast-error', false)
            ->assertSee('Revisa la información ingresada:')
            ->assertDontSee('class="flash flash-error"', false);
        $this->post(route('patients.store'), array_merge($patient, ['rut' => '8 123456-6']))
            ->assertSessionHasErrors('rut');
    }

    public function test_patient_contacts_can_be_shared_with_user_accounts(): void
    {
        $email = 'contacto-'.Str::uuid().'@example.test';
        $phone = '+56 9 '.random_int(10000000, 99999999);
        DB::table('usuarios')->where('rut', '12345674')->update([
            'email' => $email,
        ]);
        DB::table('personas')->where('rut', '12345674')->update(['telefono' => $phone]);
        app(\App\Services\People\PersonaService::class)->syncContactClaims('12345674');

        $this->post(route('patients.store'), [
            'rut' => '8.123.456-6',
            'nombre' => 'Paciente',
            'apellidoPaterno' => 'Contacto',
            'apellidoMaterno' => 'Duplicado',
            'fecha_nacimiento' => '1990-01-01',
            'email' => strtoupper($email),
            'telefono' => preg_replace('/^\+56 9 /', '9', $phone),
        ])->assertRedirect();

        $this->assertDatabaseHas('pacientes', ['rut' => '81234566']);
        $this->assertDatabaseHas('personas', [
            'rut' => '81234566',
            'telefono' => $phone,
        ]);
    }

    public function test_patient_file_archives_old_records_and_keeps_history_visible(): void
    {
        $patientRut = Rut::limpiarRut('12.345.678-5');
        $fichaId = DB::table('fichas_pacientes')->where('paciente_rut', $patientRut)->value('ficha_id');
        $fichaPublicId = (string) DB::table('fichas_pacientes')->where('ficha_id', $fichaId)->value('public_id');
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $professionalRut = $patientRut;
        $oldPrescriptionId = DB::table('recetas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'ficha_id' => $fichaId,
            'profesional_rut' => $professionalRut,
            'numero_receta' => 'FICHA-RECETA-ANTIGUA',
            'fecha_emision' => now()->subDays(31)->toDateString(),
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'estado' => 'VIGENTE',
            'fecha_registro' => now()->subDays(31),
            'estado_ficha' => 'RECIENTE',
        ]);
        $recentPrescriptionId = DB::table('recetas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'ficha_id' => $fichaId,
            'profesional_rut' => $professionalRut,
            'numero_receta' => 'FICHA-RECETA-RECIENTE',
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addDays(30)->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'estado' => 'VIGENTE',
            'fecha_registro' => now(),
            'estado_ficha' => 'RECIENTE',
        ]);
        $oldDeliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'ficha_id' => $fichaId,
            'usuario_rut' => '12345674',
            'fecha_hora' => now()->subDays(31),
            'estado' => 'CONFIRMADA',
            'estado_ficha' => 'RECIENTE',
        ]);
        $recentDeliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $sedeId,
            'paciente_rut' => $patientRut,
            'ficha_id' => $fichaId,
            'usuario_rut' => '12345674',
            'fecha_hora' => now(),
            'estado' => 'CONFIRMADA',
            'estado_ficha' => 'RECIENTE',
        ]);
        $oldOrderId = DB::table('ordenes_entrega')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'entrega_id' => $oldDeliveryId,
            'numero_orden' => 'FICHA-ORDEN-ANTIGUA',
            'plantilla' => 'RECETA_MEDICA',
        ]);
        $recentOrderId = DB::table('ordenes_entrega')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'entrega_id' => $recentDeliveryId,
            'numero_orden' => 'FICHA-ORDEN-RECIENTE',
            'plantilla' => 'RECETA_MEDICA',
        ]);

        $this->get(route('recipes.index'))->assertOk();
        $this->get($this->signedRecordUrl('patients.file', 'fichas', 'fichaPublicId', $fichaPublicId))
            ->assertOk()
            ->assertSee('FICHA-RECETA-ANTIGUA')
            ->assertSee('FICHA-RECETA-RECIENTE')
            ->assertSee('Dispensaciones registradas')
            ->assertSee('data-print-prescription-url=', false)
            ->assertSee('data-print-order-url=', false)
            ->assertDontSee('target="_blank"', false);

        $this->assertDatabaseHas('recetas', ['receta_id' => $oldPrescriptionId, 'estado_ficha' => 'ARCHIVADA']);
        $this->assertDatabaseHas('recetas', ['receta_id' => $recentPrescriptionId, 'estado_ficha' => 'RECIENTE']);
        $this->assertDatabaseHas('entregas', ['entrega_id' => $oldDeliveryId, 'estado_ficha' => 'ARCHIVADA']);
        $this->assertDatabaseHas('entregas', ['entrega_id' => $recentDeliveryId, 'estado_ficha' => 'RECIENTE']);

        $this->get(route('recipes.index'))
            ->assertOk()
            ->assertDontSee('FICHA-RECETA-ANTIGUA')
            ->assertSee('FICHA-RECETA-RECIENTE');
        $this->get(route('dispensations.deliveries'))
            ->assertOk()
            ->assertDontSee('FICHA-ORDEN-ANTIGUA')
            ->assertSee('FICHA-ORDEN-RECIENTE');
    }

    public function test_product_catalog_rejects_duplicate_codes_and_audits_creation(): void
    {
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $tabletFormId = DB::table('formas_farmaceuticas')->where('nombre', 'Comprimido')->value('forma_farmaceutica_id');
        $solutionFormId = DB::table('formas_farmaceuticas')->where('nombre', 'Solución oral')->value('forma_farmaceutica_id');
        $milligramId = DB::table('unidades_medida')->where('codigo', 'mg')->value('unidad_medida_id');
        $tabletUnitId = DB::table('unidades_medida')->where('codigo', 'comprimido')->value('unidad_medida_id');
        $milliliterId = DB::table('unidades_medida')->where('codigo', 'mL')->value('unidad_medida_id');
        $payload = [
            'codigo_producto' => 'MED-TEST',
            'nombre' => 'Paracetamol 500 mg comprimidos',
            'presentaciones_comerciales' => [
                'ACUPARA',
                'ACUPARA SOLUCIÓN PARA PERFUSIÓN 10 mg/mL',
            ],
            'categoria_id' => $categoryId,
            'es_medicamento' => '1',
            'forma_farmaceutica_id' => $tabletFormId,
            'via_administracion' => 'ORAL',
            'principios_activos' => [[
                'nombre' => 'Paracetamol',
                'concentracion_cantidad' => '500',
                'concentracion_unidad_id' => $milligramId,
                'concentracion_base_cantidad' => '1',
                'concentracion_base_unidad_id' => $tabletUnitId,
            ]],
            'contenido_envase_cantidad' => '16',
            'contenido_envase_unidad_id' => $tabletUnitId,
            'tipo_presentacion' => 'CAJA',
            'bioequivalencia_estado' => 'PENDIENTE',
            'estado_registro_sanitario' => 'PENDIENTE',
            'codigo_barra' => '780000000001',
        ];

        $this->post(route('products.store'), array_merge($payload, [
            'principios_activos' => [],
        ]))->assertSessionHasErrors('principios_activos');
        $incompleteReference = $payload;
        $incompleteReference['principios_activos'][0]['concentracion_base_unidad_id'] = '';
        $this->post(route('products.store'), $incompleteReference)
            ->assertSessionHasErrors('principios_activos.0.concentracion_base_cantidad');
        $controlledWithoutLegalType = $payload;
        $controlledWithoutLegalType['es_controlado'] = '1';
        $this->post(route('products.store'), $controlledWithoutLegalType)
            ->assertSessionHasErrors('tipo_control_legal');
        $invalidFormUnits = $payload;
        $invalidFormUnits['codigo_producto'] = 'MED-TEST-INVALID';
        $invalidFormUnits['forma_farmaceutica_id'] = $solutionFormId;
        $this->post(route('products.store'), $invalidFormUnits)
            ->assertSessionHasErrors('contenido_envase_unidad_id');
        $invalidBaseUnit = $invalidFormUnits;
        $invalidBaseUnit['codigo_producto'] = 'MED-TEST-INVALID-BASE';
        $invalidBaseUnit['contenido_envase_unidad_id'] = $milliliterId;
        $this->post(route('products.store'), $invalidBaseUnit)
            ->assertSessionHasErrors('principios_activos.0.concentracion_base_unidad_id');

        $this->post(route('products.store'), $payload)->assertRedirect(route('inventory.catalog'));

        $this->assertDatabaseHas('productos', [
            'numero_serie' => 'MED-TEST',
            'es_medicamento' => true,
            'tipo_producto' => 'MEDICAMENTO',
            'forma_farmaceutica_id' => $tabletFormId,
            'unidad_base_inventario_id' => $tabletUnitId,
            'contenido_envase_cantidad' => 16,
            'contenido_envase_unidad_id' => $tabletUnitId,
        ]);
        $this->assertDatabaseHas('productos_nombres_comerciales', [
            'producto_id' => DB::table('productos')->where('numero_serie', 'MED-TEST')->value('producto_id'),
            'nombre' => 'ACUPARA',
            'nombre_normalizado' => 'acupara',
        ]);
        $this->assertDatabaseHas('productos_nombres_comerciales', [
            'producto_id' => DB::table('productos')->where('numero_serie', 'MED-TEST')->value('producto_id'),
            'nombre' => 'ACUPARA SOLUCIÓN PARA PERFUSIÓN 10 mg/mL',
        ]);
        $this->getJson(route('inventory.api.index', ['buscar' => 'ACUPARA']))
            ->assertOk()
            ->assertJsonFragment([
                'codigo' => 'MED-TEST',
                'nombre' => 'Paracetamol 500 mg comprimidos',
            ]);
        $this->assertDatabaseHas('productos_codigo_barra', ['codigo_barra' => '780000000001']);
        $tabletProductId = DB::table('productos')->where('numero_serie', 'MED-TEST')->value('producto_id');
        $this->assertDatabaseHas('presentaciones_producto', [
            'producto_id' => $tabletProductId,
            'nombre' => 'Caja',
            'factor_conversion' => 16,
        ]);
        $this->assertDatabaseHas('productos_principios_activos', [
            'producto_id' => $tabletProductId,
            'concentracion_cantidad' => 500,
            'concentracion_unidad_id' => $milligramId,
            'concentracion_base_cantidad' => 1,
            'concentracion_base_unidad_id' => $tabletUnitId,
        ]);
        $tabletProductPublicId = (string) DB::table('productos')
            ->where('producto_id', $tabletProductId)
            ->value('public_id');
        $editUrl = app(RecordAccessService::class)->signedRoute(
            'products.edit',
            'productos',
            $tabletProductPublicId,
            ['productPublicId' => $tabletProductPublicId]
        );
        $this->get($editUrl)
            ->assertOk()
            ->assertSee('name="presentaciones_comerciales[0]"', false)
            ->assertSee('ACUPARA')
            ->assertSee('Información farmacéutica')
            ->assertSee('Presentación del envase')
            ->assertSee('Información regulatoria')
            ->assertSee('una caja con 16 comprimidos equivale a 16 comprimidos')
            ->assertSee('Unidad base de inventario y dispensación')
            ->assertDontSee('Presentaciones comerciales y equivalencias')
            ->assertSee('500');
        $this->assertDatabaseHas('principios_activos', [
            'nombre' => 'Paracetamol',
            'nombre_normalizado' => 'paracetamol',
        ]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'CREACION', 'entidad' => 'productos']);

        $this->post(route('products.store'), array_merge($payload, [
            'codigo_producto' => 'MED-TEST-SOL',
            'nombre' => 'Paracetamol 120 mg/5 mL solución oral',
            'forma_farmaceutica_id' => $solutionFormId,
            'principios_activos' => [[
                'nombre' => 'Paracetamol',
                'concentracion_cantidad' => '120',
                'concentracion_unidad_id' => $milligramId,
                'concentracion_base_cantidad' => '5',
                'concentracion_base_unidad_id' => $milliliterId,
            ]],
            'contenido_envase_cantidad' => '100',
            'contenido_envase_unidad_id' => $milliliterId,
            'tipo_presentacion' => 'FRASCO',
            'codigo_barra' => '',
        ]))->assertRedirect(route('inventory.catalog'));
        $solutionProductId = DB::table('productos')->where('numero_serie', 'MED-TEST-SOL')->value('producto_id');
        $this->assertDatabaseHas('productos', [
            'producto_id' => $solutionProductId,
            'unidad_base_inventario_id' => $milliliterId,
        ]);
        $this->assertDatabaseHas('presentaciones_producto', [
            'producto_id' => $solutionProductId,
            'nombre' => 'Frasco',
            'factor_conversion' => 100,
        ]);
        $this->assertDatabaseHas('productos_principios_activos', [
            'producto_id' => $solutionProductId,
            'concentracion_cantidad' => 120,
            'concentracion_base_cantidad' => 5,
            'concentracion_base_unidad_id' => $milliliterId,
        ]);
        $this->get(route('inventory.catalog'))
            ->assertOk()
            ->assertSee('ESPECIFICACIÓN')
            ->assertSee('PRESENTACIONES COMERCIALES')
            ->assertSee('ACUPARA')
            ->assertSee('Paracetamol 500 mg comprimidos')
            ->assertSee('500 mg / 1 comprimido')
            ->assertSee('120 mg / 5 mL');

        $this->post(route('products.store'), [
            'codigo_producto' => 'MED-TEST',
            'nombre' => 'Código repetido',
            'categoria_id' => $categoryId,
        ])->assertSessionHasErrors('codigo_producto');
    }

    public function test_non_medicine_catalog_product_does_not_require_pharmaceutical_details(): void
    {
        $categoryId = DB::table('categorias_producto')->value('categoria_id');
        $unitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');

        $this->post(route('products.store'), [
            'codigo_producto' => 'INSUMO-TEST',
            'nombre' => 'Material de curación de prueba',
            'categoria_id' => $categoryId,
            'es_medicamento' => '0',
        ])->assertRedirect(route('inventory.catalog'));

        $this->assertDatabaseHas('productos', [
            'numero_serie' => 'INSUMO-TEST',
            'es_medicamento' => false,
            'tipo_producto' => 'INSUMO_CLINICO',
            'es_controlado' => false,
            'bioequivalencia_estado' => 'NO_APLICA',
            'estado_registro_sanitario' => 'NO_APLICA',
        ]);
        $productId = DB::table('productos')->where('numero_serie', 'INSUMO-TEST')->value('producto_id');
        $this->assertDatabaseHas('productos', [
            'producto_id' => $productId,
            'unidad_base_inventario_id' => $unitId,
        ]);
        $this->assertDatabaseHas('presentaciones_producto', [
            'producto_id' => $productId,
            'nombre' => 'Unidad base',
            'factor_conversion' => 1,
        ]);
        $this->assertDatabaseMissing('productos_principios_activos', ['producto_id' => $productId]);
    }

    public function test_catalog_product_image_is_saved_and_shown_in_the_catalog_and_lot_view(): void
    {
        Storage::fake('public');
        $categoryId = DB::table('categorias_producto')->value('categoria_id');

        $this->get(route('products.create'))
            ->assertOk()
            ->assertSee('Imagen del producto')
            ->assertSee('name="imagen"', false)
            ->assertSee('type="file"', false);

        $this->post(route('products.store'), [
            'codigo_producto' => 'INSUMO-IMAGEN-TEST',
            'nombre' => 'Material con imagen',
            'categoria_id' => $categoryId,
            'tipo_producto' => 'INSUMO_CLINICO',
            'imagen' => UploadedFile::fake()->image('material.png', 20, 20),
        ])->assertRedirect(route('inventory.catalog'));

        $product = DB::table('productos')->where('numero_serie', 'INSUMO-IMAGEN-TEST')->first();
        $this->assertNotNull($product);
        $this->assertNotEmpty($product->imagen_producto);
        Storage::disk('public')->assertExists($product->imagen_producto);

        $imageUrl = Storage::disk('public')->url($product->imagen_producto);
        $this->assertSame('/storage/'.$product->imagen_producto, $imageUrl);
        $this->get(route('inventory.catalog'))
            ->assertOk()
            ->assertSee('src="'.$imageUrl.'"', false)
            ->assertSee('alt="Imagen de Material con imagen"', false);

        $stockedProductId = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->orderByDesc('lotes.producto_id')
            ->value('lotes.producto_id');
        DB::table('productos')->where('producto_id', $stockedProductId)
            ->update(['imagen_producto' => $product->imagen_producto]);
        $this->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('VISUALIZACIÓN')
            ->assertSee('src="'.$imageUrl.'"', false)
            ->assertSee('<span class="inventory-image-placeholder">-</span>', false);

        $this->get($this->signedRecordUrl(
            'products.stock',
            'productos',
            'productPublicId',
            (string) $product->public_id
        ))
            ->assertOk()
            ->assertSee('class="product-stock-image"', false)
            ->assertSee('src="'.$imageUrl.'"', false);
    }

    public function test_inventory_locations_can_be_created_edited_and_managed_only_by_administrators_and_pharmacists(): void
    {
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->get(route('locations.index'))
            ->assertOk()
            ->assertSee('Bodega Central')
            ->assertSee('Vitrina Farmacia')
            ->assertSee('Carro de Paro');
        $this->get(route('locations.create'))
            ->assertOk()
            ->assertSee('Agregar ubicación');

        $this->post(route('locations.store'), [
            'nombre' => 'Bodega de Vacunas',
            'tipo' => 'BODEGA',
            'descripcion' => 'Almacenamiento refrigerado',
        ])->assertRedirect(route('locations.index'));
        $locationId = DB::table('ubicaciones')->where('nombre', 'Bodega de Vacunas')->value('ubicacion_id');
        $locationPublicId = (string) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('public_id');
        $this->get($this->signedRecordUrl(
            'locations.edit',
            'catalogo',
            'locationPublicId',
            $locationPublicId
        ))
            ->assertOk()
            ->assertSee('Editar ubicación')
            ->assertSee('Almacenamiento refrigerado');

        $this->put($this->signedRecordUrl(
            'locations.update',
            'catalogo',
            'locationPublicId',
            $locationPublicId
        ), [
            'nombre' => 'Bodega de Vacunas Central',
            'tipo' => 'BODEGA',
            'descripcion' => 'Nueva descripción',
        ])->assertRedirect(route('locations.index'));
        $this->assertDatabaseHas('ubicaciones', [
            'ubicacion_id' => $locationId,
            'nombre' => 'Bodega de Vacunas Central',
            'tipo' => 'BODEGA',
            'descripcion' => 'Nueva descripción',
        ]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'CREACION', 'entidad' => 'ubicaciones']);
        $this->assertDatabaseHas('auditoria', ['accion' => 'ACTUALIZACION', 'entidad' => 'ubicaciones']);

        $this->post(route('locations.store'), [
            'nombre' => 'Carro Unidosis Auxiliar',
            'tipo' => 'CARRO_UNIDOSIS',
        ])->assertRedirect(route('locations.index'));
        $cartLocationId = DB::table('ubicaciones')->where('nombre', 'Carro Unidosis Auxiliar')->value('ubicacion_id');
        $cartLocationPublicId = (string) DB::table('ubicaciones')->where('ubicacion_id', $cartLocationId)->value('public_id');
        $cartLocationEditUrl = $this->signedRecordUrl(
            'locations.edit',
            'catalogo',
            'locationPublicId',
            $cartLocationPublicId
        );
        $this->get($cartLocationEditUrl)->assertSee('disabled', false);
        $this->assertDatabaseHas('carros', [
            'ubicacion_id' => $cartLocationId,
            'tipo_carro' => 'UNIDOSIS',
            'nombre' => 'Carro Unidosis Auxiliar',
        ]);
        $this->from($cartLocationEditUrl)
            ->put($this->signedRecordUrl(
                'locations.update',
                'catalogo',
                'locationPublicId',
                $cartLocationPublicId
            ), [
                'nombre' => 'Carro Unidosis Auxiliar',
                'tipo' => 'BODEGA',
            ])
            ->assertSessionHasErrors('tipo');

        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $pharmacistRoleId]);
        DB::table('usuarios')->where('rut', '12345674')->update(['sede_id' => $sedeId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
        $this->get(route('locations.index'))->assertOk();
        $this->post(route('locations.store'), [
            'nombre' => 'Vitrina de Vacunas',
            'tipo' => 'VITRINA',
        ])->assertRedirect(route('locations.index'));

        $technicianRoleId = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $technicianRoleId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
        $this->get(route('locations.index'))->assertForbidden();
        $this->get(route('locations.create'))->assertForbidden();
        $this->get($this->signedRecordUrl(
            'locations.edit',
            'catalogo',
            'locationPublicId',
            $locationPublicId
        ))->assertForbidden();
        $this->post(route('locations.store'), [
            'nombre' => 'Ubicación no autorizada',
            'tipo' => 'BODEGA',
        ])->assertForbidden();
        $this->put($this->signedRecordUrl(
            'locations.update',
            'catalogo',
            'locationPublicId',
            $locationPublicId
        ), [
            'nombre' => 'Ubicación no autorizada',
            'tipo' => 'BODEGA',
        ])->assertForbidden();
        $this->assertDatabaseMissing('ubicaciones', ['nombre' => 'Ubicación no autorizada']);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'ACCESO_DENEGADO',
            'entidad' => 'ubicaciones',
            'resultado' => 'RECHAZADO',
        ]);
    }

    public function test_administrator_can_create_product_categories(): void
    {
        $this->get(route('categories.index'))
            ->assertOk()
            ->assertSee('Categorías de productos')
            ->assertDontSee('Agregar categoría');
        $this->get(route('categories.create'))
            ->assertOk()
            ->assertSee('Agregar categoría')
            ->assertDontSee('Categorías registradas');

        $this->post(route('categories.store'), [
            'nombre_categoria' => 'Material dental',
            'descripcion_categoria' => 'Insumos odontológicos',
        ])->assertRedirect(route('categories.index'));
        $this->assertDatabaseHas('categorias_producto', [
            'nombre' => 'Material dental',
            'descripcion' => 'Insumos odontológicos',
        ]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'CREACION', 'entidad' => 'categorias_producto']);

        $this->post(route('categories.store'), ['nombre_categoria' => 'Material dental'])
            ->assertSessionHasErrors('nombre_categoria');

        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => '12345674', 'rol_id' => $pharmacistRoleId]);
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $this->get(route('categories.index'))
            ->assertOk()
            ->assertSee('Categorías de productos')
            ->assertDontSee('Agregar categoría')
            ->assertDontSee('Agregar producto al catálogo');
        $this->post(route('categories.store'), ['nombre_categoria' => 'Vacunas'])
            ->assertRedirect(route('categories.index'))
            ->assertSessionHasErrors('sede_id');
        $this->assertDatabaseMissing('categorias_producto', ['nombre' => 'Vacunas']);
    }

    public function test_administrator_can_update_users_products_patients_and_authorized_third_parties(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $patientPublicId = (string) DB::table('pacientes')->where('rut', $patientId)->value('public_id');
        $patientEditUrl = $this->signedRecordUrl(
            'patients.edit',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
        $this->get($patientEditUrl)
            ->assertOk()
            ->assertSee('Editar paciente')
            ->assertSee('id="email"', false)
            ->assertSee('data-chilean-mobile-phone', false)
            ->assertSee('value="12345678"', false)
            ->assertSee('>+56 9</span>', false);
        $patientUpdate = $this->put($this->signedRecordUrl(
            'patients.update',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        ), [
            'rut' => '12.345.678-5',
            'nombre' => 'María Actualizada',
            'apellidoPaterno' => 'González',
            'apellidoMaterno' => 'López',
            'fecha_nacimiento' => '1958-03-12',
            'telefono' => '911111111',
            'activo' => '1',
        ])->assertRedirect();
        $this->get($patientUpdate->headers->get('Location'))->assertOk();
        $this->assertDatabaseHas('personas', ['rut' => $patientId, 'nombres' => 'María Actualizada']);

        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $productPublicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = DB::table('productos')->where('producto_id', $productId)->value('unidad_base_inventario_id');
        $this->get($this->signedRecordUrl(
            'products.edit',
            'productos',
            'productPublicId',
            $productPublicId
        ))->assertOk()->assertSee('Editar producto');
        $productUpdateUrl = fn () => $this->signedRecordUrl(
            'products.update',
            'productos',
            'productPublicId',
            $productPublicId
        );
        $this->put($productUpdateUrl(), [
            'codigo_producto' => 'MED-001-EDITADO',
            'nombre' => 'Paracetamol actualizado',
            'categoria_id' => $categoryId,
            'codigo_barra' => '780000000100',
            'es_medicamento' => '0',
            'unidad_base_inventario_id' => $baseUnitId,
            'presentaciones' => [['nombre' => 'Unidad', 'factor_conversion' => '1']],
            'activo' => '1',
        ])->assertRedirect(route('inventory.catalog'));
        $this->assertDatabaseHas('productos', ['producto_id' => $productId, 'nombre' => 'Paracetamol actualizado']);
        $this->assertDatabaseHas('productos_codigo_barra', ['producto_id' => $productId, 'codigo_barra' => '780000000100', 'activo' => true]);
        $this->put($productUpdateUrl(), [
            'codigo_producto' => 'MED-001-EDITADO',
            'nombre' => 'Paracetamol actualizado',
            'categoria_id' => $categoryId,
            'codigo_barra' => '780000000100',
            'es_medicamento' => '0',
            'unidad_base_inventario_id' => $baseUnitId,
            'presentaciones' => [['nombre' => 'Unidad', 'factor_conversion' => '1']],
            'activo' => '1',
        ])->assertRedirect(route('inventory.catalog'));
        $this->assertSame(1, DB::table('productos_codigo_barra')
            ->where('producto_id', $productId)
            ->where('codigo_barra', '780000000100')
            ->where('activo', true)
            ->count());

        DB::table('personas')->insert([
            'rut' => '133333339',
            'nombres' => 'Representante',
            'apellido_paterno' => 'De Prueba',
            'apellido_materno' => 'Apellido',
        ]);
        $authorizedPersonaId = DB::table('personas')->where('rut', '133333339')->value('persona_id');
        $authorizedPersonId = DB::table('personas_autorizadas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'persona_id' => $authorizedPersonaId,
            'paciente_rut' => $patientId,
            'rut' => '133333339',
            'vinculo' => 'Familiar',
            'activo' => true,
        ]);
        $authorizedPersonPublicId = (string) DB::table('personas_autorizadas')
            ->where('persona_autorizada_id', $authorizedPersonId)
            ->value('public_id');
        $this->get($this->signedRecordUrl(
            'authorized-people.edit',
            'personas_autorizadas',
            'authorizedPersonPublicId',
            $authorizedPersonPublicId
        ))
            ->assertOk()
            ->assertSee('Editar persona autorizada')
            ->assertSee('name="rut" value="133333339" required maxlength="12" readonly', false);
        $authorizedPersonUpdateUrl = $this->signedRecordUrl(
            'authorized-people.update',
            'personas_autorizadas',
            'authorizedPersonPublicId',
            $authorizedPersonPublicId
        );
        $this->from(route('authorized-people.index'))
            ->put($authorizedPersonUpdateUrl, [
                'paciente_rut' => $patientId,
                'rut' => '10.000.013-K',
                'nombre' => 'Representante',
                'apellidoPaterno' => 'De Prueba',
                'apellidoMaterno' => 'Apellido',
                'vinculo' => 'Familiar',
                'activo' => '1',
            ])
            ->assertSessionHasErrors('rut');
        $this->put($this->signedRecordUrl(
            'authorized-people.update',
            'personas_autorizadas',
            'authorizedPersonPublicId',
            $authorizedPersonPublicId
        ), [
            'paciente_rut' => $patientId,
            'rut' => '13.333.333-9',
            'nombre' => 'Representante editado',
            'apellidoPaterno' => 'De Prueba',
            'apellidoMaterno' => 'Apellido',
            'vinculo' => 'Cuidador',
            'activo' => '1',
        ])->assertRedirect(route('authorized-people.index'));
        $this->assertDatabaseHas('personas', ['rut' => '133333339', 'nombres' => 'Representante editado']);
        $this->assertDatabaseHas('personas_autorizadas', [
            'persona_autorizada_id' => $authorizedPersonId,
            'vinculo' => 'Cuidador',
        ]);

        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $technicianId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        $userRut = '105555555';
        $this->insertCanonicalIdentity($userRut, 'Usuario', 'Original', 'Prueba', '1990-01-01');
        DB::table('usuarios')->insert([
            'rut' => $userRut,
            'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'password_hash' => Hash::make('PasswordOriginal!2026'),
            'activo' => true,
            'sede_id' => $sedeId,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $technicianId]);
        $userPublicId = (string) DB::table('usuarios')->where('rut', $userRut)->value('public_id');
        $userEditUrl = $this->signedRecordUrl('users.edit', 'usuarios', 'userPublicId', $userPublicId);
        $userUpdateUrl = fn () => $this->signedRecordUrl('users.update', 'usuarios', 'userPublicId', $userPublicId);
        $this->get($userEditUrl)
            ->assertOk()
            ->assertSee('Editar usuario')
            ->assertSee('Técnico Farmacéutico')
            ->assertSee('Químico Farmacéutico')
            ->assertSee('readonly', false);
        $userUpdateResponse = $this->put($userUpdateUrl(), [
            'rut' => '10.555.555-5',
            'nombre' => 'Usuario',
            'apellidoPaterno' => 'Editado',
            'apellidoMaterno' => 'Prueba',
            'fecha_nacimiento' => '1990-01-01',
            'telefono' => '912345678',
            'rol_id' => $technicianId,
        ])->assertRedirect();
        $this->get($userUpdateResponse->headers->get('Location'))->assertOk();
        $this->assertDatabaseHas('personas', [
            'rut' => $userRut,
            'apellido_paterno' => 'Editado',
            'telefono' => '+56 9 12345678',
        ]);
        $this->assertDatabaseHas('usuarios', ['rut' => $userRut, 'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id')]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'ACTUALIZACION', 'entidad' => 'usuarios']);

        $this->from($userEditUrl)
            ->put($userUpdateUrl(), [
                'rut' => '10.000.013-K',
                'nombre' => 'Usuario',
                'apellidoPaterno' => 'Editado',
                'apellidoMaterno' => 'Prueba',
                'fecha_nacimiento' => '1990-01-01',
                'telefono' => '912345678',
                'rol_id' => $technicianId,
            ])
            ->assertRedirect($userEditUrl)
            ->assertSessionHasErrors('rut');
        $this->assertDatabaseHas('usuarios', ['rut' => $userRut]);
    }

    public function test_non_administrators_cannot_create_or_update_catalog_records(): void
    {
        $technicianRole = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        $userRut = '105555555';
        $this->insertCanonicalIdentity($userRut, 'Técnico', 'Farmacéutico', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $userRut,
            'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
            'password_hash' => Hash::make('PasswordOriginal!2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $technicianRole]);
        $this->actingAs(Usuario::findOrFail($userRut));
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');

        $this->post(route('products.store'), [
            'codigo_producto' => 'DENEGADO',
            'nombre' => 'No debe crearse',
            'categoria_id' => $categoryId,
        ])->assertForbidden();
        $this->post(route('categories.store'), ['nombre_categoria' => 'Categoría denegada'])->assertForbidden();
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $this->get(route('products.edit', $productId))->assertForbidden();
        $this->put(route('products.update', $productId), [])->assertForbidden();
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $this->get(route('patients.edit', $patientId))->assertForbidden();
        $this->post(route('patients.store'), [
            'rut' => '8.123.456-6',
            'nombre' => 'No debe crearse',
            'apellidoPaterno' => 'Prueba',
            'apellidoMaterno' => 'Prueba',
        ])->assertForbidden();
    }

    public function test_barcode_lookup_returns_product_and_earliest_valid_display_lot(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        DB::table('productos')->where('producto_id', $productId)->update([
            'imagen_producto' => 'products/barcode-preview.jpg',
        ]);
        DB::table('productos_codigo_barra')->insert([
            'producto_id' => $productId,
            'codigo_barra' => '7801234567890',
            'activo' => true,
        ]);

        $this->getJson(route('products.barcode.lookup', ['codigo_barra' => '7801234567890']))
            ->assertOk()
            ->assertJsonPath('producto_id', $productId)
            ->assertJsonPath('codigo_producto', 'MED-001')
            ->assertJsonPath('imagen_url', Storage::disk('public')->url('products/barcode-preview.jpg'))
            ->assertJsonPath('lote_fefo.numero_lote', 'L250821');

        $this->getJson(route('products.barcode.lookup', ['codigo_barra' => '0000000000000']))
            ->assertNotFound()
            ->assertJsonPath('message', 'No hay un producto activo asociado a ese código de barras.');
    }

    public function test_global_search_finds_patients_products_and_inventory_by_barcode(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        DB::table('productos_codigo_barra')->insert([
            'producto_id' => $productId,
            'codigo_barra' => '7801234567890',
            'activo' => true,
        ]);

        $this->getJson(route('search', ['q' => 'María González']))
            ->assertOk()
            ->assertJsonFragment(['tipo' => 'Paciente', 'titulo' => 'María González López'])
            ->assertJsonPath('0.url', function (string $url): bool {
                $publicId = DB::table('pacientes')->where('rut', '123456785')->value('public_id');
                parse_str((string) parse_url($url, PHP_URL_QUERY), $parameters);

                return parse_url($url, PHP_URL_PATH) === parse_url(route('dispensations.select-patient', $publicId), PHP_URL_PATH)
                    && filled($parameters['contexto'] ?? null)
                    && filled($parameters['expires'] ?? null)
                    && filled($parameters['signature'] ?? null);
            });

        $this->getJson(route('search', ['q' => '12.345.678-5']))
            ->assertOk()
            ->assertJsonFragment(['tipo' => 'Paciente', 'titulo' => 'María González López']);

        $this->getJson(route('search', ['q' => '7801234567890']))
            ->assertOk()
            ->assertJsonFragment(['tipo' => 'Medicamento / insumo', 'titulo' => 'Paracetamol 500 mg'])
            ->assertJsonPath('0.url', route('inventory.index', ['buscar' => 'MED-001']));

        $this->get(route('inventory.catalog', ['buscar' => '7801234567890']))
            ->assertOk()
            ->assertSee('Paracetamol 500 mg');
    }

    public function test_new_patient_professional_and_program_are_listed_first(): void
    {
        $patientRut = '77888999';
        $siteId = (int) session('active_sede_id');
        $this->insertCanonicalIdentity($patientRut, 'Paciente', 'Reciente', 'Prueba', '1990-01-01');
        DB::table('pacientes')->insert([
            'rut' => $patientRut,
            'persona_id' => DB::table('personas')->where('rut', $patientRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'activo' => true,
        ]);
        app(PatientFileService::class)->ensureForPatient($patientRut);

        $professionalRut = '77888001';
        $this->insertCanonicalIdentity($professionalRut, 'Profesional', 'Reciente', 'Prueba');
        DB::table('personal_salud')->insert([
            'rut' => $professionalRut,
            'persona_id' => DB::table('personas')->where('rut', $professionalRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'tipo_profesional' => 'Otro',
            'creado_at' => now()->addSecond(),
        ]);

        $programId = DB::table('programas_salud')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'nombre' => 'Programa reciente de prueba',
            'descripcion' => 'Creado para verificar el orden de la lista.',
            'activo' => true,
        ]);

        $this->get(route('patients.index'))
            ->assertOk()
            ->assertViewHas('patients', fn ($patients) => $patients->first()?->rut === $patientRut);
        $professionalResponse = $this->get(route('professionals.index'))->assertOk();
        $professionalRows = $professionalResponse->getOriginalContent()->getData()['professionals'];
        $this->assertSame($professionalRut, $professionalRows->first()?->rut);
        $this->get(route('programs.index'))
            ->assertOk()
            ->assertViewHas('programs', fn ($programs) => $programs->first()?->programa_id === $programId);
    }

    public function test_catalog_does_not_repeat_a_product_with_multiple_active_barcodes(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        DB::table('productos_codigo_barra')->insert([
            ['producto_id' => $productId, 'codigo_barra' => '7790000000001', 'activo' => true],
            ['producto_id' => $productId, 'codigo_barra' => '7790000000002', 'activo' => true],
        ]);

        $this->get(route('inventory.catalog'))
            ->assertOk()
            ->assertViewHas('catalogProducts', function ($products) use ($productId): bool {
                return $products->total() === DB::table('productos')->count()
                    && $products->getCollection()->where('producto_id', $productId)->count() === 1;
            });
    }

    public function test_programs_and_affiliations_can_be_searched_and_filtered(): void
    {
        $siteId = (int) session('active_sede_id');
        $inactiveProgramId = DB::table('programas_salud')->insertGetId([
            'sede_id' => $siteId,
            'nombre' => 'Programa filtrado inactivo',
            'descripcion' => 'Programa de prueba',
            'activo' => false,
        ]);
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $activeProgramId = DB::table('programas_salud')->where('activo', true)->value('programa_id');
        DB::table('paciente_programa')->insert([
            'paciente_rut' => $patientId,
            'programa_id' => $activeProgramId,
            'fecha_inicio' => now()->subDay()->toDateString(),
            'fecha_termino' => now()->addMonth()->toDateString(),
            'cobertura' => 'Cobertura filtro específica',
            'activo' => true,
        ]);

        $this->get(route('programs.index', [
            'buscar_programa' => 'filtrado inactivo',
            'estado_programa' => 'inactivo',
        ]))
            ->assertOk()
            ->assertSee('Programa filtrado inactivo');

        $this->getFollowingPaginationRedirects(route('programs.affiliations.index', [
            'buscar_afiliacion' => 'Cobertura filtro',
            'programa_id_afiliacion' => $activeProgramId,
            'estado_afiliacion' => 'VIGENTE',
        ]))
            ->assertOk()
            ->assertSee('Cobertura filtro específica')
            ->assertSee('VIGENTE');
    }

    public function test_inactive_patient_cannot_enter_clinical_and_program_flows(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        DB::table('pacientes')->where('rut', $patientId)->update(['activo' => false]);
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $professionalId = DB::table('personal_salud')->value('rut');

        $this->getFollowingPaginationRedirects(route('patients.index', ['buscar' => $patientId]))
            ->assertOk()
            ->assertSee('Inactivo')
            ->assertDontSee('Dispensar')
            ->assertDontSee(route('dispensations.index', ['paciente_rut' => $patientId]), false);

        $this->post($this->recipeStoreUrl($patientId), [
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalId,
            'numero_receta' => 'INACTIVE-PATIENT-REC',
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [['producto_id' => $productId, 'cantidad_indicada' => 1]],
        ])->assertNotFound();

        $this->from(route('carts.treatments.create'))->post(route('carts.treatments.store'), [
            'paciente_rut' => $patientId,
            'descripcion' => 'Tratamiento de prueba',
            'fecha_inicio' => now()->toDateString(),
        ])->assertRedirect(route('carts.treatments.create'))->assertSessionHasErrors('paciente_rut');

        $this->assertDatabaseCount('recetas', 0);
        $this->assertDatabaseCount('paciente_programa', 0);
        $this->assertDatabaseCount('tratamientos', 0);
    }

    // Impide emitir recetas cuando el perfil del usuario está inactivo.
    public function test_inactive_user_professional_cannot_register_prescriptions(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $professionalId = DB::table('personal_salud')->value('rut');
        $issuerRut = '12345674';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        DB::table('personal_salud')->where('rut', $issuerRut)->update(['activo' => false]);

        $this->get(route('recipes.create'))
            ->assertOk()
            ->assertSee('No se encontró un perfil profesional activo para tu cuenta');

        $this->from(route('recipes.create'))->post($this->recipeStoreUrl($patientId), [
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalId,
            'numero_receta' => 'INACTIVE-PROFESSIONAL-REC',
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 1,
                'unidades_por_toma' => 1,
                'duracion_dias' => 1,
                'frecuencia' => 'Una vez al día',
            ]],
        ])
            ->assertRedirect(route('recipes.create'))
            ->assertSessionHasErrors('profesional_rut');

        $this->assertDatabaseMissing('recetas', ['numero_receta' => 'INACTIVE-PROFESSIONAL-REC']);
    }

    public function test_medico_can_issue_prescriptions_using_own_rut_when_legacy_profile_is_unlinked(): void
    {
        $userRut = (string) auth()->id();
        $sedeId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $medicalRoleId = DB::table('roles')
            ->where('sede_id', $sedeId)
            ->where('slug', 'medico-sede-'.$sedeId)
            ->value('rol_id');
        self::assertNotNull($medicalRoleId);
        DB::table('usuarios')->where('rut', $userRut)->update(['sede_id' => $sedeId]);
        DB::table('usuario_rol')->where('usuario_rut', $userRut)->delete();
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $medicalRoleId]);
        $this->actingAs(Usuario::where('rut', $userRut)->firstOrFail());
        DB::table('personal_salud')->where('rut', $userRut)->update([
            'rut' => $userRut,
            'persona_id' => DB::table('usuarios')->where('rut', $userRut)->value('persona_id'),
            'usuario_rut' => null,
            'tipo_profesional' => 'Médico Cirujano',
        ]);
        $this->assertTrue(auth()->user()->hasPermission('recipes.create'));
        $this->assertTrue(auth()->user()->hasPermission('recipes.view'));

        $patientRut = '123456785';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $this->get(route('recipes.create'))
            ->assertOk()
            ->assertDontSee('No se encontró un perfil profesional activo');

        $this->post($this->recipeStoreUrl($patientRut), [
            'paciente_rut' => $patientRut,
            'profesional_rut' => '123456785',
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 1,
                'unidades_por_toma' => 1,
                'duracion_dias' => 1,
                'frecuencia' => 'Una vez al día',
            ]],
        ])->assertRedirect(route('recipes.index'));

        $this->assertDatabaseHas('recetas', [
            'paciente_rut' => $patientRut,
            'profesional_rut' => $userRut,
            'creado_por_rut' => $userRut,
        ]);
    }

    public function test_prescription_registration_saves_all_medicine_details(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $professionalId = DB::table('personal_salud')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');

        $page = $this->get(route('recipes.create'))
            ->assertOk()
            ->assertSee('data-patient-selected-rut-only="true"', false)
            ->assertSee('placeholder="Buscar por nombre o RUT"', false)
            ->assertSee('Plan de tratamiento asociado')
            ->assertSee('name="tratamiento_id"', false)
            ->assertSee('data-prescription-treatment-select', false)
            ->assertDontSee('name="indicar_tratamiento"', false)
            ->assertDontSee('name="numero_receta"', false)
            ->assertDontSee('Folio de receta')
            ->assertDontSee('name="fecha_emision"', false)
            ->assertSee('Fecha de emisión')
            ->assertDontSee('Automática')
            ->assertDontSee('Profesional emisor')
            ->assertDontSee('name="profesional_rut"', false)
            ->assertSeeInOrder(['Fecha de emisión', 'Fecha de vencimiento *', 'Tipo *'])
            ->assertDontSee('máximo dispensable por mes calendario');

        $this->post($this->recipeStoreUrl($patientId), [
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalId,
            'numero_receta' => 'REC-TEST-001',
            'fecha_emision' => now()->subDays(7)->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 30,
                'dosis' => '1 comprimido',
                'frecuencia' => 'Cada 8 horas',
                'unidades_por_toma' => 1,
                'duracion_dias' => 10,
            ]],
        ])->assertRedirect(route('recipes.index'));

        $prescriptionId = (int) DB::table('recetas')->max('receta_id');
        $folio = (string) DB::table('recetas')->where('receta_id', $prescriptionId)->value('numero_receta');
        $this->assertMatchesRegularExpression('/^REC-'.now()->format('Y').'-[A-F0-9-]{36}$/', $folio);
        $this->assertNotSame('REC-TEST-001', $folio);
        $this->assertDatabaseHas('recetas', [
            'receta_id' => $prescriptionId,
            'profesional_rut' => '12345674',
            'creado_por_rut' => (string) auth()->id(),
            'fecha_emision' => now()->toDateString(),
            'estado' => 'VIGENTE',
            'ficha_id' => DB::table('fichas_pacientes')->where('paciente_rut', $patientId)->value('ficha_id'),
        ]);
        $this->assertDatabaseHas('receta_detalle', ['producto_id' => $productId, 'cantidad_indicada' => 30]);
        $this->assertDatabaseHas('receta_detalle', [
            'producto_id' => $productId,
            'via_administracion' => 'ORAL',
            'unidades_por_toma' => 1,
            'duracion_dias' => 10,
            'es_sos' => false,
        ]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'CREACION', 'entidad' => 'recetas']);
        $prescriptionPublicId = DB::table('recetas')->where('receta_id', $prescriptionId)->value('public_id');
        $prescriptionPage = $this->get(route('recipes.index'))
            ->assertOk()
            ->assertSee('prescription-list-table', false)
            ->assertSee('prescription-list-patient', false)
            ->assertSee('María González López')
            ->assertSee('Ver medicamentos (1)')
            ->assertDontSee('target="_blank"', false);
        $this->assertSame(1, preg_match('/data-print-prescription-url="([^"]+)"/', $prescriptionPage->getContent(), $prescriptionPrintMatch));
        $prescriptionPrintUrl = html_entity_decode($prescriptionPrintMatch[1], ENT_QUOTES | ENT_HTML5);
        $this->assertStringContainsString('vista_previa=1', $prescriptionPrintUrl);
        $this->getFollowingPaginationRedirects(route('recipes.index', ['buscar' => $folio, 'estado' => 'VIGENTE']))
            ->assertOk()
            ->assertSee($folio)
            ->assertSee('name="buscar"', false)
            ->assertSee('<option value="VIGENTE" selected>VIGENTE</option>', false);
        $this->get(route('recipes.index', ['tipo_receta' => 'ESTANDAR']))
            ->assertOk()
            ->assertSee($folio)
            ->assertSee('<option value="ESTANDAR" selected>Estándar</option>', false)
            ->assertDontSee('<option value="RETENIDA" selected>', false);
        $this->get($prescriptionPrintUrl)
            ->assertOk()
            ->assertSee('prescription-preview-page', false)
            ->assertSee('data-page-print', false)
            ->assertSee('Imprimir / Guardar PDF')
            ->assertSee('Receta médica')
            ->assertSee('prescription-print-sheet', false)
            ->assertSee('class="prescription-print-sheet"', false)
            ->assertSee(asset('icono.jpg'), false)
            ->assertSee('María González López')
            ->assertSee($patientId)
            ->assertSee('class="prescription-print-table"', false)
            ->assertSee('data-label="Indicaciones"', false)
            ->assertDontSee('class="table-responsive"', false)
            ->assertSee('Cantidad')
            ->assertSee('Indicaciones')
            ->assertSee('Cada 8 horas')
            ->assertSee('10 días')
            ->assertDontSee('Firma paciente');
    }

    public function test_treatment_plans_are_structured_and_prescriptions_link_optionally(): void
    {
        $patientRut = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $professionalRut = DB::table('personal_salud')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $startDate = now()->toDateString();
        $endDate = now()->addMonth()->toDateString();

        $this->get(route('recipes.create'))
            ->assertOk()
            ->assertSee('Plan de tratamiento asociado')
            ->assertDontSee('máximo dispensable por mes calendario');

        $this->post(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'nombre' => 'Educación para hipertensión',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'objetivo' => 'Seguimiento de condición crónica.',
            'fecha_inicio' => $startDate,
            'indicaciones' => [['indicacion' => 'Recomendaciones de hábitos saludables.']],
        ])->assertRedirect(route('treatments.index'));

        $this->assertDatabaseHas('tratamientos', [
            'paciente_rut' => $patientRut,
            'nombre' => 'Educación para hipertensión',
            'tipo_tratamiento' => 'NO_FARMACOLOGICO',
            'fecha_inicio' => $startDate,
        ]);
        $this->assertDatabaseHas('tratamiento_indicaciones', [
            'tratamiento_id' => DB::table('tratamientos')->where('nombre', 'Educación para hipertensión')->value('tratamiento_id'),
            'indicacion' => 'Recomendaciones de hábitos saludables.',
        ]);
        $this->assertDatabaseCount('recetas', 0);

        $this->post(route('treatments.store'), [
            'paciente_rut' => $patientRut,
            'nombre' => 'Control de hipertensión',
            'tipo_tratamiento' => 'FARMACOLOGICO',
            'objetivo' => 'Mantener control farmacológico.',
            'fecha_inicio' => $startDate,
            'medicamentos' => [[
                'producto_id' => $productId,
                'unidades_por_toma' => 1,
                'via_administracion' => 'ORAL',
                'frecuencia' => 'Cada 24 horas',
            ]],
        ])->assertRedirect(route('treatments.index'));

        $treatmentId = DB::table('tratamientos')->where('nombre', 'Control de hipertensión')->value('tratamiento_id');
        $this->assertDatabaseHas('tratamiento_medicamentos', [
            'tratamiento_id' => $treatmentId,
            'producto_id' => $productId,
            'unidades_por_toma' => 1,
            'frecuencia' => 'Cada 24 horas',
            'horario' => null,
        ]);

        $this->post($this->recipeStoreUrl($patientRut), [
            'paciente_rut' => $patientRut,
            'profesional_rut' => $professionalRut,
            'tratamiento_id' => $treatmentId,
            'numero_receta' => 'REC-LINKED-TREATMENT-001',
            'fecha_emision' => $startDate,
            'fecha_vencimiento' => $endDate,
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 14,
                'unidades_por_toma' => 1,
                'duracion_dias' => 7,
                'frecuencia' => 'Cada 12 horas',
            ]],
        ])->assertRedirect(route('recipes.index'));

        $prescriptionId = (int) DB::table('recetas')->max('receta_id');
        $this->assertDatabaseHas('recetas', [
            'receta_id' => $prescriptionId,
            'tratamiento_id' => $treatmentId,
        ]);
        $this->assertDatabaseHas('receta_detalle', [
            'receta_id' => $prescriptionId,
            'producto_id' => $productId,
            'cantidad_indicada' => 14,
            'producto_nombre_snapshot' => DB::table('productos')->where('producto_id', $productId)->value('nombre'),
        ]);
        $this->assertSame(2, DB::table('tratamientos')->count());
    }

    public function test_prescription_medicine_field_searches_catalog_without_requiring_stock(): void
    {
        $this->get(route('recipes.create'))
            ->assertOk()
            ->assertSee('data-product-search-url="'.route('recipes.products.search').'"', false)
            ->assertSee('id="prescription-product-0"', false)
            ->assertSee('Dosis por toma')
            ->assertDontSee('tomas_diarias')
            ->assertSee('role="combobox"', false)
            ->assertDontSee('data-product-availability', false);

        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $catalogOriginSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede origen catálogo receta',
            'activa' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('productos')->where('producto_id', $productId)->update(['sede_id' => $catalogOriginSiteId]);
        $this->assertNotSame((int) session('active_sede_id'), $catalogOriginSiteId);

        $response = $this->getJson(route('recipes.products.search', ['q' => 'Paracetamol']))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonFragment([
                'producto_id' => $productId,
                'nombre' => 'Paracetamol 500 mg',
                'es_controlado' => false,
                'via_administracion' => 'ORAL',
                'unidad_base_codigo' => 'unidad',
            ]);

        $this->assertArrayNotHasKey('stock_disponible', $response->json()[0]);
    }

    public function test_recipes_do_not_offer_sos_and_keep_duration_and_frequency_required(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $professionalId = DB::table('personal_salud')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $this->get(route('recipes.create'))
            ->assertOk()
            ->assertDontSee('Tratamiento SOS')
            ->assertDontSee('La cantidad prescrita será el máximo autorizado.')
            ->assertDontSee('data-sos-treatment', false);
        $basePayload = [
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalId,
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 10,
                'unidades_por_toma' => 1,
            ]],
        ];

        $this->from(route('recipes.index'))->post($this->recipeStoreUrl($patientId), $basePayload + [
            'numero_receta' => 'REC-SOS-MISSING-001',
        ])->assertRedirect(route('recipes.index'))
            ->assertSessionHasErrors('detalles.0.duracion_dias');
        $this->assertDatabaseCount('recetas', 0);

        $this->from(route('recipes.index'))->post($this->recipeStoreUrl($patientId), array_merge($basePayload, [
            'numero_receta' => 'REC-SOS-001',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 10,
                'unidades_por_toma' => 1,
                'duracion_dias' => 10,
                'frecuencia' => 'Cada 8 horas',
                'es_sos' => true,
            ]],
        ]))->assertRedirect(route('recipes.index'))
            ->assertSessionHasErrors('detalles.0.es_sos');

        $this->post($this->recipeStoreUrl($patientId), array_merge($basePayload, [
            'numero_receta' => 'REC-NO-SOS-001',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 10,
                'unidades_por_toma' => 1,
                'duracion_dias' => 10,
                'frecuencia' => 'Cada 8 horas',
            ]],
        ]))->assertRedirect(route('recipes.index'));

        $this->assertDatabaseHas('receta_detalle', [
            'producto_id' => $productId,
            'cantidad_indicada' => 10,
            'frecuencia' => 'Cada 8 horas',
            'duracion_dias' => 10,
            'es_sos' => false,
        ]);
        $prescriptionId = (int) DB::table('recetas')->max('receta_id');
        $prescriptionPublicId = DB::table('recetas')->where('receta_id', $prescriptionId)->value('public_id');
        $printUrl = $this->signedRecordUrl('recipes.print', 'recetas', 'prescriptionPublicId', $prescriptionPublicId);
        $this->get($printUrl)
            ->assertOk()
            ->assertSee('10 días')
            ->assertDontSee('SOS · máximo prescrito');
    }

    public function test_prescription_print_lists_all_dispensed_products_for_the_selected_order(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $professionalId = DB::table('personal_salud')->value('rut');
        $products = DB::table('productos')->where('activo', true)->limit(2)->get(['producto_id', 'nombre']);
        $this->assertCount(2, $products);

        $recipeId = DB::table('recetas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalId,
            'numero_receta' => 'REC-PRINT-MULTI-001',
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'estado' => 'VIGENTE',
        ]);

        DB::table('receta_detalle')->insert([
            [
                'receta_id' => $recipeId,
                'producto_id' => $products[0]->producto_id,
                'cantidad_indicada' => 10,
                'dosis' => '1 comprimido',
                'frecuencia' => 'Cada 8 horas',
                'indicaciones' => 'Tomar con agua',
            ],
            [
                'receta_id' => $recipeId,
                'producto_id' => $products[1]->producto_id,
                'cantidad_indicada' => 20,
                'dosis' => '1 tableta',
                'frecuencia' => 'Cada 12 horas',
                'indicaciones' => 'Con alimentos',
            ],
        ]);

        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'usuario_rut' => auth()->id(),
            'estado' => 'CONFIRMADA',
            'observacion' => 'Entrega confirmada',
        ]);

        $firstLotId = DB::table('lotes')->where('producto_id', $products[0]->producto_id)->value('lote_id');
        $secondLotId = DB::table('lotes')->where('producto_id', $products[1]->producto_id)->value('lote_id');

        DB::table('entrega_detalle')->insert([
            [
                'entrega_id' => $deliveryId,
                'lote_id' => $firstLotId,
                'cantidad' => 10,
                'dosis' => '1 comprimido',
                'horario' => 'Cada 8 horas',
                'indicaciones' => 'Tomar con agua',
            ],
            [
                'entrega_id' => $deliveryId,
                'lote_id' => $secondLotId,
                'cantidad' => 20,
                'dosis' => '1 tableta',
                'horario' => 'Cada 12 horas',
                'indicaciones' => 'Con alimentos',
            ],
        ]);

        $prescriptionPublicId = (string) Str::uuid();
        DB::table('recetas')->where('receta_id', $recipeId)->update(['public_id' => $prescriptionPublicId]);
        $this->get($this->signedRecordUrl('recipes.print', 'recetas', 'prescriptionPublicId', $prescriptionPublicId))
            ->assertOk()
            ->assertSee($products[0]->nombre)
            ->assertSee($products[1]->nombre)
            ->assertSee('Cada 8 horas')
            ->assertSee('Cada 12 horas');
    }

    public function test_recent_delivery_list_includes_patient_and_responsible_names(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $userRut = DB::table('usuarios')->where('rut', '12345674')->value('rut');
        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => (int) session('active_sede_id'),
            'paciente_rut' => $patientId,
            'usuario_rut' => $userRut,
            'receta_id' => null,
            'estado' => 'CONFIRMADA',
            'estado_ficha' => 'RECIENTE',
            'fecha_hora' => now(),
        ]);

        $orderId = DB::table('ordenes_entrega')->insertGetId([
            'entrega_id' => $deliveryId,
            'public_id' => (string) Str::uuid(),
            'numero_orden' => 'ORD-RECENT-001',
            'fecha_generacion' => now(),
            'plantilla' => 'standard',
        ]);

        $deliveryPage = $this->get(route('dispensations.deliveries'))
            ->assertOk()
            ->assertSee('dispensation-delivery-table', false)
            ->assertSee('delivery-history-patient', false)
            ->assertSee('María González López')
            ->assertSee('Administración CESFAM Farmacia')
            ->assertSee('ORD-RECENT-001')
            ->assertSee('Imprimir comprobante')
            ->assertSee('data-print-order-url=', false)
            ->assertDontSee('href="'.route('delivery-orders.receipt', DB::table('ordenes_entrega')->where('orden_entrega_id', $orderId)->value('public_id')).'"', false)
            ->assertSee('<th scope="col">Responsable</th>', false);

        $orderPublicId = DB::table('ordenes_entrega')->where('orden_entrega_id', $orderId)->value('public_id');
        $this->assertSame(1, preg_match('/data-print-order-url="([^"]+)"/', $deliveryPage->getContent(), $receiptMatch));
        $receiptUrl = html_entity_decode($receiptMatch[1], ENT_QUOTES | ENT_HTML5);
        $this->get($receiptUrl)
            ->assertOk()
            ->assertSee('delivery-order-print-sheet', false)
            ->assertSee('data-page-print', false)
            ->assertSee('ORD-RECENT-001')
            ->assertSee('Comprobante imprimible', false);
    }

    public function test_authorized_person_authorization_is_registered_and_can_be_revoked(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');

        $this->post(route('authorized-people.store'), [
            'paciente_rut' => $patientId,
            'rut' => '13.333.333-9',
            'nombre' => 'Representante',
            'apellidoPaterno' => 'De Prueba',
            'apellidoMaterno' => 'Apellido',
            'vinculo' => 'Familiar',
        ])->assertRedirect(route('authorized-people.index'));

        $authorizedPersonId = DB::table('personas_autorizadas')->where('rut', '133333339')->value('persona_autorizada_id');
        $authorizedPersonPublicId = (string) DB::table('personas_autorizadas')
            ->where('persona_autorizada_id', $authorizedPersonId)
            ->value('public_id');
        $this->assertDatabaseHas('personas_autorizadas', [
            'persona_autorizada_id' => $authorizedPersonId,
            'rut' => '133333339',
        ]);
        $this->assertDatabaseHas('personas', [
            'rut' => '133333339',
            'nombres' => 'Representante',
            'apellido_paterno' => 'De Prueba',
            'apellido_materno' => 'Apellido',
        ]);
        $this->patch($this->signedRecordUrl(
            'authorized-people.toggle',
            'personas_autorizadas',
            'authorizedPersonPublicId',
            $authorizedPersonPublicId
        ))->assertRedirect(route('authorized-people.index'));

        $this->assertDatabaseHas('personas_autorizadas', ['persona_autorizada_id' => $authorizedPersonId, 'activo' => false]);
        $this->assertDatabaseHas('auditoria', ['accion' => 'CAMBIO_ESTADO', 'entidad' => 'personas_autorizadas']);
    }

    public function test_shipment_receipt_adds_stock_and_movement_atomically(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $secondProductId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $displayCaseId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');

        $this->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'REM-TEST-001',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $displayCaseId,
                'numero_lote' => 'REM-LOT-TEST',
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 50,
            ], [
                'producto_id' => $secondProductId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => 'REM-LOT-TEST-2',
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 25,
            ]],
        ])->assertRedirect(route('supplies.index'));

        $lotId = DB::table('lotes')->where('numero_lote', 'REM-LOT-TEST')->value('lote_id');
        $secondLotId = DB::table('lotes')->where('numero_lote', 'REM-LOT-TEST-2')->value('lote_id');
        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'ubicacion_id' => $displayCaseId, 'cantidad' => 50]);
        $this->assertDatabaseHas('inventario', ['lote_id' => $secondLotId, 'ubicacion_id' => $warehouseId, 'cantidad' => 25]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'referencia_tipo' => 'REMESA',
            'tipo_movimiento' => 'RECEPCION',
            'lote_id' => $lotId,
            'ubicacion_id' => $displayCaseId,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'referencia_tipo' => 'REMESA',
            'tipo_movimiento' => 'RECEPCION',
            'lote_id' => $secondLotId,
            'ubicacion_id' => $warehouseId,
        ]);
        $this->assertDatabaseHas('remesa_detalle', [
            'numero_lote' => 'REM-LOT-TEST',
            'cantidad' => 50,
            'cantidad_aceptada' => 50,
            'cantidad_rechazada' => 0,
        ]);
        $this->assertSame('ACTIVO', DB::table('lotes')->where('lote_id', $lotId)->value('estado'));
        $this->assertNotNull(DB::table('lotes')->where('lote_id', $lotId)->value('fecha_recepcion'));

        $shipmentPublicId = (string) DB::table('remesas')
            ->where('codigo_remesa', 'REM-TEST-001')
            ->value('public_id');
        $this->get(route('supplies.index'))
            ->assertOk()
            ->assertSee('/remesas/'.$shipmentPublicId.'/detalle?contexto=', false)
            ->assertDontSee('/api/v1/supplies/shipments/'.$shipmentPublicId.'?contexto=', false);

        $recordAccess = app(RecordAccessService::class);
        $detailUrl = $recordAccess->signedRoute(
            'supplies.shipments.show',
            'remesas',
            $shipmentPublicId,
            ['shipmentPublicId' => $shipmentPublicId],
            request()
        );
        $this->get($detailUrl)
            ->assertOk()
            ->assertSee('Detalle de remesa REM-TEST-001')
            ->assertSee('REM-LOT-TEST')
            ->assertSee('50');

        $apiUrl = $recordAccess->signedRoute(
            'api.v1.supplies.shipments.show',
            'remesas',
            $shipmentPublicId,
            ['shipmentPublicId' => $shipmentPublicId],
            request()
        );
        $this->getJson($apiUrl)
            ->assertOk()
            ->assertJsonStructure(['data' => ['remesa' => ['codigo_remesa'], 'detalles' => [['producto']]]]);
    }

    public function test_shipment_receipt_reports_cleanup_failure_after_storage_failure_and_rolls_back(): void
    {
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $filesystem = \Mockery::mock(Factory::class);
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $filesystem->shouldReceive('disk')->with('local')->twice()->andReturn($disk);
        $disk->shouldReceive('putFileAs')->twice()->andReturn(
            'recepcion-documentos/partial-upload.pdf',
            false
        );
        app()->instance(Factory::class, $filesystem);

        $cleanupDisk = \Mockery::mock(FilesystemAdapter::class);
        $cleanupDisk->shouldReceive('delete')
            ->once()
            ->with(['recepcion-documentos/partial-upload.pdf'])
            ->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->once()->andReturn($cleanupDisk);
        Log::shouldReceive('critical')
            ->once()
            ->with('Receipt rollback could not remove all partially uploaded documents.', [
                'paths' => ['recepcion-documentos/partial-upload.pdf'],
            ]);

        $tablesBefore = collect([
            'remesas',
            'remesa_detalle',
            'lotes',
            'inventario',
            'movimientos_inventario',
            'documentos_remesa',
            'auditoria',
        ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()]);

        $this->withoutExceptionHandling();
        try {
            $this->post(route('supplies.receive'), [
                ...$this->supplyReceiptMetadata(),
                'codigo_remesa' => 'REM-STORAGE-FAILURE-001',
                'origen' => 'Recepción sintética',
                'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
                'documentos' => [
                    UploadedFile::fake()->create('respaldo-uno.pdf', 12, 'application/pdf'),
                    UploadedFile::fake()->create('respaldo-dos.pdf', 12, 'application/pdf'),
                ],
                'detalles' => [[
                    'producto_id' => $productId,
                    'ubicacion_id' => $locationId,
                    'numero_lote' => 'REM-STORAGE-FAILURE-LOT',
                    'fecha_vencimiento' => now()->addYear()->toDateString(),
                    'cantidad' => 5,
                ]],
            ]);
            $this->fail('A failed document write must abort the receipt.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'La recepción fue revertida, pero no se pudieron eliminar los documentos parciales; se requiere recuperación operativa.',
                $exception->getMessage()
            );
            $this->assertSame(
                'No se pudo guardar un documento adjunto de la recepción.',
                $exception->getPrevious()?->getMessage()
            );
        }

        foreach ($tablesBefore as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "Unexpected partial write in {$table}.");
        }
        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REM-STORAGE-FAILURE-001']);
        $this->assertDatabaseMissing('lotes', ['numero_lote' => 'REM-STORAGE-FAILURE-LOT']);
    }

    public function test_shipment_receipt_cleans_up_partial_files_after_storage_failure_and_rolls_back(): void
    {
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $filesystem = \Mockery::mock(Factory::class);
        $disk = \Mockery::mock(FilesystemAdapter::class);
        $filesystem->shouldReceive('disk')->with('local')->twice()->andReturn($disk);
        $disk->shouldReceive('putFileAs')->twice()->andReturn(
            'recepcion-documentos/partial-upload.pdf',
            false
        );
        app()->instance(Factory::class, $filesystem);

        $cleanupDisk = \Mockery::mock(FilesystemAdapter::class);
        $cleanupDisk->shouldReceive('delete')
            ->once()
            ->with(['recepcion-documentos/partial-upload.pdf'])
            ->andReturn(true);
        Storage::shouldReceive('disk')->with('local')->once()->andReturn($cleanupDisk);
        Log::shouldReceive('critical')->never();

        $tablesBefore = collect([
            'remesas',
            'remesa_detalle',
            'lotes',
            'inventario',
            'movimientos_inventario',
            'documentos_remesa',
            'auditoria',
        ])->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()]);

        $this->withoutExceptionHandling();
        try {
            $this->post(route('supplies.receive'), [
                ...$this->supplyReceiptMetadata(),
                'codigo_remesa' => 'REM-STORAGE-CLEANUP-001',
                'origen' => 'Recepción sintética',
                'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
                'documentos' => [
                    UploadedFile::fake()->create('respaldo-uno.pdf', 12, 'application/pdf'),
                    UploadedFile::fake()->create('respaldo-dos.pdf', 12, 'application/pdf'),
                ],
                'detalles' => [[
                    'producto_id' => $productId,
                    'ubicacion_id' => $locationId,
                    'numero_lote' => 'REM-STORAGE-CLEANUP-LOT',
                    'fecha_vencimiento' => now()->addYear()->toDateString(),
                    'cantidad' => 5,
                ]],
            ]);
            $this->fail('A failed document write must abort the receipt.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'No se pudo guardar un documento adjunto de la recepción.',
                $exception->getMessage()
            );
            $this->assertNull($exception->getPrevious());
        }

        foreach ($tablesBefore as $table => $count) {
            $this->assertSame($count, DB::table($table)->count(), "Unexpected partial write in {$table}.");
        }
        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REM-STORAGE-CLEANUP-001']);
        $this->assertDatabaseMissing('lotes', ['numero_lote' => 'REM-STORAGE-CLEANUP-LOT']);
    }

    public function test_shipment_receipt_rejects_dates_with_years_longer_than_four_digits(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $dateError = 'Ingresa una fecha válida con día y mes de dos dígitos y año de cuatro dígitos.';

        $this->from(route('supplies.index'))->post(route('supplies.receive'), [
            'codigo_remesa' => 'REM-INVALID-YEAR-001',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $locationId,
                'numero_lote' => 'INVALID-YEAR-LOT',
                'fecha_vencimiento' => '2000000-11-21',
                'cantidad' => 1,
            ]],
        ])->assertRedirect(route('supplies.index'))
            ->assertSessionHasErrors(['detalles.0.fecha_vencimiento' => $dateError]);

        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REM-INVALID-YEAR-001']);
    }

    public function test_shipment_quality_control_stocks_only_accepted_quantity_and_requires_rejection_reason(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $oldQuantity = (float) DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('ubicacion_id', $warehouseId)
            ->sum('inventario.cantidad');

        $this->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'REM-QUALITY-001',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => 'REM-QUALITY-LOT',
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 12,
                'cantidad_rechazada' => 4,
                'motivo_rechazo' => 'Envases dañados',
            ]],
        ])->assertRedirect(route('supplies.index'));

        $lotId = DB::table('lotes')->where('numero_lote', 'REM-QUALITY-LOT')->value('lote_id');
        $this->assertDatabaseHas('remesa_detalle', [
            'numero_lote' => 'REM-QUALITY-LOT',
            'cantidad' => 12,
            'cantidad_aceptada' => 8,
            'cantidad_rechazada' => 4,
            'motivo_rechazo' => 'Envases dañados',
        ]);
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 8,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'tipo_movimiento' => 'RECEPCION',
            'cantidad' => 8,
        ]);

        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'REM-QUALITY-002',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => 'REM-QUALITY-LOT-2',
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 3,
                'cantidad_rechazada' => 1,
            ]],
        ])->assertSessionHasErrors('detalles.0.motivo_rechazo');

        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REM-QUALITY-002']);
        $this->assertSame(
            $oldQuantity + 8,
            (float) DB::table('inventario')
                ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                ->where('lotes.producto_id', $productId)
                ->where('ubicacion_id', $warehouseId)
                ->sum('inventario.cantidad')
        );
    }

    public function test_quarantined_receipt_quantity_is_segregated_until_it_is_released_or_rejected(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $this->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'REM-QUARANTINE-001',
            'origen' => 'Proveedor de prueba',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => 'REM-QUARANTINE-LOT',
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 10,
                'cantidad_cuarentena' => 3,
                'motivo_cuarentena' => 'Inspección de integridad pendiente.',
            ]],
        ])->assertRedirect(route('supplies.index'));

        $shipment = DB::table('remesas')->where('codigo_remesa', 'REM-QUARANTINE-001')->first();
        $detail = DB::table('remesa_detalle')->where('remesa_id', $shipment->remesa_id)->first();
        $lotId = DB::table('lotes')->where('numero_lote', 'REM-QUARANTINE-LOT')->value('lote_id');
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 7,
        ]);
        $this->assertDatabaseHas('remesas', [
            'remesa_id' => $shipment->remesa_id,
            'estado_recepcion' => 'EN_CUARENTENA',
        ]);
        $this->assertDatabaseHas('remesa_detalle', [
            'remesa_detalle_id' => $detail->remesa_detalle_id,
            'cantidad_aceptada' => 7,
            'cantidad_cuarentena' => 3,
        ]);

        foreach ([
            ['decision' => 'LIBERAR_CUARENTENA', 'cantidad' => 2, 'motivo' => 'Inspección técnica conforme.'],
            ['decision' => 'RECHAZAR_CUARENTENA', 'cantidad' => 1, 'motivo' => 'Envase comprometido.'],
        ] as $resolution) {
            $resolutionUrl = app(RecordAccessService::class)->signedRoute(
                'supplies.shipments.resolve',
                'remesas',
                $shipment->public_id,
                ['shipmentPublicId' => $shipment->public_id, 'detailId' => $detail->remesa_detalle_id],
                request()
            );
            $this->post($resolutionUrl, $resolution)->assertRedirect(route('supplies.index'));
        }

        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 9,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'tipo_movimiento' => 'RECEPCION',
            'cantidad' => 2,
            'referencia_tipo' => 'REMESA',
            'referencia_id' => $shipment->remesa_id,
        ]);
        $this->assertDatabaseHas('remesa_detalle', [
            'remesa_detalle_id' => $detail->remesa_detalle_id,
            'cantidad_aceptada' => 9,
            'cantidad_rechazada' => 1,
            'cantidad_cuarentena' => 0,
        ]);
        $this->assertDatabaseHas('remesas', [
            'remesa_id' => $shipment->remesa_id,
            'estado_recepcion' => 'FINALIZADA',
        ]);
        $this->assertSame(
            4,
            DB::table('resoluciones_recepcion')
                ->join('remesa_detalle', 'remesa_detalle.remesa_detalle_id', '=', 'resoluciones_recepcion.remesa_detalle_id')
                ->where('remesa_detalle.remesa_id', $shipment->remesa_id)
                ->count()
        );
    }

    public function test_receipt_resolutions_are_bound_to_the_detail_parent_and_active_site(): void
    {
        $siteAId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteBId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede de recepción no autorizada',
            'activa' => true,
        ]);
        $siteBLocationId = DB::table('ubicaciones')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteBId,
            'nombre' => 'Bodega de recepción remota',
            'tipo' => 'BODEGA',
        ]);

        $local = $this->createReceiptResolutionFixture('T2A-LOCAL', $siteAId);
        $otherLocal = $this->createReceiptResolutionFixture('T2A-OTHER-LOCAL', $siteAId);
        $remote = $this->createReceiptResolutionFixture('T2A-REMOTE', $siteBId, $siteBLocationId);
        $this->get(route('supplies.index'))->assertOk();

        $makeUrl = fn (object $shipment, object $detail): string => app(RecordAccessService::class)->signedRoute(
            'supplies.shipments.resolve',
            'remesas',
            $shipment->public_id,
            [
                'shipmentPublicId' => $shipment->public_id,
                'detailId' => $detail->remesa_detalle_id,
            ],
            request()
        );
        $resolution = [
            'decision' => 'RECHAZAR_CUARENTENA',
            'cantidad' => 1,
            'motivo' => 'Rechazo de prueba con trazabilidad.',
        ];

        $this->post($makeUrl($local['shipment'], $local['detail']), $resolution)
            ->assertRedirect(route('supplies.index'));

        $this->assertSame(1, DB::table('resoluciones_recepcion')
            ->join('remesa_detalle', 'remesa_detalle.remesa_detalle_id', '=', 'resoluciones_recepcion.remesa_detalle_id')
            ->where('remesa_detalle.remesa_id', $local['shipment']->remesa_id)
            ->where('resoluciones_recepcion.remesa_detalle_id', $local['detail']->remesa_detalle_id)
            ->count());

        $resolutionsBeforeRejectedRequests = DB::table('resoluciones_recepcion')->count();
        $movementsBeforeRejectedRequests = DB::table('movimientos_inventario')->count();

        $this->post($makeUrl($local['shipment'], $otherLocal['detail']), $resolution)->assertNotFound();
        $this->post($makeUrl($local['shipment'], (object) ['remesa_detalle_id' => 99999999]), $resolution)
            ->assertNotFound();
        $this->post($makeUrl($remote['shipment'], $remote['detail']), $resolution)->assertNotFound();

        $this->assertSame($resolutionsBeforeRejectedRequests, DB::table('resoluciones_recepcion')->count());
        $this->assertSame($movementsBeforeRejectedRequests, DB::table('movimientos_inventario')->count());

        try {
            DB::table('remesa_detalle')
                ->where('remesa_detalle_id', $local['detail']->remesa_detalle_id)
                ->update(['remesa_id' => $otherLocal['shipment']->remesa_id]);
            $this->fail('A resolved detail must not be reassigned to another shipment.');
        } catch (QueryException) {
            $this->assertSame(
                $local['shipment']->remesa_id,
                DB::table('remesa_detalle')
                    ->where('remesa_detalle_id', $local['detail']->remesa_detalle_id)
                    ->value('remesa_id')
            );
        }

        $userRut = (string) Auth::id();
        DB::table('usuario_rol')->where('usuario_rut', $userRut)->delete();
        app('auth')->forgetGuards();
        $this->actingAs(Usuario::query()->findOrFail($userRut));

        $this->post($makeUrl($otherLocal['shipment'], $otherLocal['detail']), $resolution)->assertForbidden();
        $this->assertSame($resolutionsBeforeRejectedRequests, DB::table('resoluciones_recepcion')->count());
        $this->assertSame($movementsBeforeRejectedRequests, DB::table('movimientos_inventario')->count());
    }

    public function test_shipment_receipt_requires_a_registered_location_for_each_product(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');

        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [
            'codigo_remesa' => 'REM-INVALID-LOCATION',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => 999999,
                'numero_lote' => 'REM-INVALID-LOCATION-LOT',
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad' => 10,
            ]],
        ])->assertRedirect(route('supplies.receive.form'))
            ->assertSessionHasErrors('detalles.0.ubicacion_id');

        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REM-INVALID-LOCATION']);
    }

    public function test_linked_shipment_supports_partial_receipts_and_rejects_over_receipt(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $otherProductId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $this->post(route('supplies.requests.store'), [
            'motivo' => 'Reposición para la sede.',
            'detalles' => [['producto_id' => $productId, 'cantidad_solicitada' => 100]],
        ])->assertRedirect(route('supplies.requests.index'));
        $requestId = DB::table('solicitudes_reposicion')->value('solicitud_id');
        $requesterData = (array) DB::table('usuarios')->where('rut', auth()->id())->first();
        $requesterRut = '99999999';
        $requesterData['rut'] = $requesterRut;
        $requesterIdentity = (array) DB::table('personas')->where('rut', auth()->id())->first();
        $requesterIdentity['rut'] = $requesterRut;
        unset($requesterIdentity['persona_id']);
        DB::table('personas')->insert($requesterIdentity);
        $requesterData['persona_id'] = DB::table('personas')->where('rut', $requesterRut)->value('persona_id');
        if (Schema::hasColumn('usuarios', 'public_id')) {
            $requesterData['public_id'] = (string) Str::uuid();
        }
        DB::table('usuarios')->insert($requesterData);
        DB::table('solicitudes_reposicion')->where('solicitud_id', $requestId)->update(['usuario_rut' => $requesterRut]);
        $requestPublicId = (string) DB::table('solicitudes_reposicion')
            ->where('solicitud_id', $requestId)
            ->value('public_id');
        $this->post(
            $this->signedRecordUrl('supplies.requests.resolve', 'reposiciones', 'requestPublicId', $requestPublicId),
            ['decision' => 'AUTORIZAR']
        )
            ->assertRedirect(route('supplies.requests.index'));
        $expiry = now()->addYear()->toDateString();
        $details = [
            ['producto_id' => $productId, 'ubicacion_id' => $warehouseId, 'numero_lote' => 'REQUEST-LOT-A', 'fecha_vencimiento' => $expiry, 'cantidad' => 40],
            ['producto_id' => $otherProductId, 'ubicacion_id' => $warehouseId, 'numero_lote' => 'REQUEST-LOT-B', 'fecha_vencimiento' => $expiry, 'cantidad' => 60],
        ];

        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [
            'codigo_remesa' => 'REQUEST-MISMATCH',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'solicitud_id' => $requestId,
            'detalles' => $details,
            ...$this->supplyReceiptMetadata(true),
        ])->assertRedirect(route('supplies.receive.form'))->assertSessionHasErrors('detalles');
        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REQUEST-MISMATCH']);

        $details = [[
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => 'REQUEST-LOT-PARTIAL',
            'fecha_vencimiento' => $expiry,
            'cantidad_envases' => 20,
            'unidades_por_envase' => 2,
        ]];
        $this->post(route('supplies.receive'), [
            'codigo_remesa' => 'REQUEST-PARTIAL',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'solicitud_id' => $requestId,
            'detalles' => $details,
            ...$this->supplyReceiptMetadata(true),
        ])->assertRedirect(route('supplies.index'));
        $this->assertDatabaseHas('solicitudes_reposicion', ['solicitud_id' => $requestId, 'estado' => 'PARCIALMENTE_ATENDIDA']);
        $this->assertDatabaseHas('remesa_detalle', [
            'numero_lote' => 'REQUEST-LOT-PARTIAL',
            'cantidad' => 40,
            'cantidad_aceptada' => 40,
            'cantidad_envases' => 20,
            'factor_conversion' => 2,
        ]);
        $lotId = DB::table('lotes')->where('numero_lote', 'REQUEST-LOT-PARTIAL')->value('lote_id');
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 40,
        ]);
        $this->assertDatabaseCount('remesa_detalle', 1);

        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [
            'codigo_remesa' => 'REQUEST-OVER-RECEIPT',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'solicitud_id' => $requestId,
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => 'REQUEST-LOT-OVER',
                'fecha_vencimiento' => $expiry,
                'cantidad' => 61,
            ]],
            ...$this->supplyReceiptMetadata(true),
        ])->assertRedirect(route('supplies.index'));
        $this->assertDatabaseHas('solicitudes_reposicion', ['solicitud_id' => $requestId, 'estado' => 'ATENDIDA']);
        $this->assertDatabaseHas('remesa_detalle', [
            'numero_lote' => 'REQUEST-LOT-OVER',
            'cantidad' => 61,
            'cantidad_aceptada' => 60,
            'cantidad_excedente' => 1,
        ]);
        $finalLotId = DB::table('lotes')->where('numero_lote', 'REQUEST-LOT-OVER')->value('lote_id');
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $finalLotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 60,
        ]);
        $shipmentPublicId = DB::table('remesas')->where('codigo_remesa', 'REQUEST-OVER-RECEIPT')->value('public_id');
        $detailId = DB::table('remesa_detalle')->where('remesa_id', DB::table('remesas')->where('public_id', $shipmentPublicId)->value('remesa_id'))->value('remesa_detalle_id');
        $shipmentDetailUrl = app(RecordAccessService::class)->signedRoute(
            'supplies.shipments.show',
            'remesas',
            $shipmentPublicId,
            ['shipmentPublicId' => $shipmentPublicId],
            request()
        );
        $this->get($shipmentDetailUrl)->assertOk();
        $resolutionUrl = app(RecordAccessService::class)->signedRoute(
            'supplies.shipments.resolve',
            'remesas',
            $shipmentPublicId,
            ['shipmentPublicId' => $shipmentPublicId, 'detailId' => $detailId],
            request()
        );
        $this->post($resolutionUrl, [
            'decision' => 'AUTORIZAR_EXCEDENTE',
            'cantidad' => 1,
            'motivo' => 'Excedente aprobado por autorización extraordinaria.',
        ])->assertRedirect(route('supplies.index'));
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $finalLotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 61,
        ]);

        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [
            'codigo_remesa' => 'REQUEST-SECOND-RECEIPT',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'solicitud_id' => $requestId,
            'detalles' => $details,
            ...$this->supplyReceiptMetadata(true),
        ])->assertRedirect(route('supplies.receive.form'))->assertSessionHasErrors('solicitud_id');
        $this->assertDatabaseMissing('remesas', ['codigo_remesa' => 'REQUEST-SECOND-RECEIPT']);
    }

    public function test_shipments_and_reorder_requests_can_be_searched_and_filtered(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $requestId = DB::table('solicitudes_reposicion')->insertGetId([
            'estado' => 'ATENDIDA',
            'usuario_rut' => auth()->id(),
            'fecha_solicitud' => now()->subDay(),
            'sede_id' => session('active_sede_id'),
        ]);
        DB::table('solicitud_reposicion_detalle')->insert([
            'solicitud_id' => $requestId,
            'producto_id' => $productId,
            'cantidad_solicitada' => 12,
        ]);
        DB::table('remesas')->insert([
            'codigo_remesa' => 'REM-FILTRO-01',
            'origen' => 'Proveedor de prueba',
            'fecha_recepcion' => now()->subDay(),
            'solicitud_id' => $requestId,
            'usuario_rut' => auth()->id(),
            'sede_id' => session('active_sede_id'),
            'estado_recepcion' => 'FINALIZADA',
        ]);

        $this->getFollowingPaginationRedirects(route('supplies.index', [
            'buscar_remesa' => 'REM-FILTRO-01',
            'estado_solicitud' => 'FINALIZADA',
        ]))
            ->assertOk()
            ->assertSee('supply-shipment-list-table', false)
            ->assertSee('name="buscar_remesa"', false)
            ->assertSee('name="estado_solicitud"', false)
            ->assertSee('REM-FILTRO-01')
            ->assertSee('Proveedor de prueba')
            ->assertSee('FINALIZADA');

        $this->getFollowingPaginationRedirects(route('supplies.requests.index', [
            'buscar_solicitud' => 'Paracetamol',
            'estado_solicitud_lista' => 'ATENDIDA',
        ]))
            ->assertOk()
            ->assertSee('supply-request-list-table', false)
            ->assertSee('name="buscar_solicitud"', false)
            ->assertSee('name="estado_solicitud_lista"', false)
            ->assertSee('#'.$requestId)
            ->assertSee('SOLICITUD')
            ->assertSee('12');
    }

    public function test_legacy_inventory_receipt_form_redirects_to_traceable_shipment_workflow(): void
    {
        $lotNumber = 'LEGACY-RECEIPT-'.uniqid();

        $this->post(route('inventory.receive'), [
            'producto_id' => DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id'),
            'ubicacion_id' => DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id'),
            'numero_lote' => $lotNumber,
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'cantidad' => 4,
            'origen' => 'Recepción heredada',
            'documento_recepcion' => 'LEGACY-RECEIPT',
        ])->assertRedirect(route('supplies.receive.form'))
            ->assertSessionHas('info');

        $this->assertDatabaseMissing('lotes', ['numero_lote' => $lotNumber]);
    }

    public function test_inventory_receipt_adds_to_existing_product_lot_and_location(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lot = DB::table('lotes')->where('producto_id', $productId)->where('numero_lote', 'L250821')->first();
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $inventoryId = DB::table('inventario')->where('lote_id', $lot->lote_id)->where('ubicacion_id', $warehouseId)->value('inventario_id');
        $oldQuantity = DB::table('inventario')->where('inventario_id', $inventoryId)->value('cantidad');
        $oldMinimum = DB::table('stock_minimos_ubicacion')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $warehouseId)
            ->value('stock_minimo');
        $movementCount = DB::table('movimientos_inventario')->where('lote_id', $lot->lote_id)->count();

        $this->receiveViaInventoryService([
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => 'L250821',
            'fecha_vencimiento' => $lot->fecha_vencimiento,
            'cantidad' => 25,
            'origen' => 'Reposición de prueba',
            'documento_recepcion' => 'FAC-REC-001',
        ]);

        $this->assertDatabaseHas('inventario', [
            'inventario_id' => $inventoryId,
            'cantidad' => (float) $oldQuantity + 25,
        ]);
        $this->assertDatabaseHas('stock_minimos_ubicacion', [
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'stock_minimo' => $oldMinimum,
        ]);
        $this->assertSame($movementCount + 1, DB::table('movimientos_inventario')->where('lote_id', $lot->lote_id)->count());
    }

    public function test_reception_archives_empty_inventory_rows_to_kardex_for_both_receipt_flows(): void
    {
        $initialOutputBufferLevel = ob_get_level();
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lot = DB::table('lotes')->where('producto_id', $productId)->where('numero_lote', 'L250821')->first();
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $inventory = DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $warehouseId)
            ->first();
        $previousLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'KARDEX-PREVIOUS-EMPTY-DIRECT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        $previousInventoryId = DB::table('inventario')->insertGetId([
            'lote_id' => $previousLotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 0,
        ]);

        DB::table('inventario')->where('inventario_id', $inventory->inventario_id)->update(['cantidad' => 0]);
        $this->assertDatabaseHas('inventario', ['inventario_id' => $inventory->inventario_id, 'cantidad' => 0]);
        $this->assertDatabaseMissing('kardex_inventario', ['inventario_id_origen' => $inventory->inventario_id]);

        $this->receiveViaInventoryService([
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => $lot->numero_lote,
            'fecha_vencimiento' => $lot->fecha_vencimiento,
            'cantidad' => 5,
            'origen' => 'Recepción de prueba',
            'documento_recepcion' => 'KARDEX-DIRECT-001',
        ]);

        $this->assertDatabaseMissing('inventario', ['inventario_id' => $inventory->inventario_id]);
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lot->lote_id,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 5,
        ]);
        $this->assertDatabaseHas('kardex_inventario', [
            'inventario_id_origen' => $inventory->inventario_id,
            'motivo' => 'REINGRESO_MISMO_LOTE',
            'documento_recepcion' => 'KARDEX-DIRECT-001',
        ]);
        $this->assertDatabaseMissing('inventario', ['inventario_id' => $previousInventoryId]);
        $this->assertDatabaseHas('kardex_inventario', [
            'inventario_id_origen' => $previousInventoryId,
            'motivo' => 'RECEPCION_OTRO_LOTE',
            'referencia_tipo' => 'RECEPCION',
            'documento_recepcion' => 'KARDEX-DIRECT-001',
        ]);

        $reenteredInventory = DB::table('inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $warehouseId)
            ->first();
        DB::table('inventario')->where('inventario_id', $reenteredInventory->inventario_id)->update(['cantidad' => 0]);
        $shipmentPreviousLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'KARDEX-PREVIOUS-EMPTY-SHIPMENT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        $shipmentPreviousInventoryId = DB::table('inventario')->insertGetId([
            'lote_id' => $shipmentPreviousLotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 0,
        ]);
        $this->assertDatabaseHas('inventario', ['inventario_id' => $reenteredInventory->inventario_id, 'cantidad' => 0]);
        $this->assertDatabaseMissing('kardex_inventario', ['inventario_id_origen' => $reenteredInventory->inventario_id]);

        $this->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'KARDEX-SHIPMENT-001',
            'origen' => 'CENABAST',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => $lot->numero_lote,
                'fecha_vencimiento' => $lot->fecha_vencimiento,
                'cantidad' => 7,
            ]],
        ])->assertRedirect(route('supplies.index'));

        $this->assertDatabaseMissing('inventario', ['inventario_id' => $reenteredInventory->inventario_id]);
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lot->lote_id,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 7,
        ]);
        $this->assertDatabaseHas('kardex_inventario', [
            'inventario_id_origen' => $reenteredInventory->inventario_id,
            'referencia_tipo' => 'REMESA',
            'documento_recepcion' => 'KARDEX-SHIPMENT-001',
        ]);
        $this->assertDatabaseMissing('inventario', ['inventario_id' => $shipmentPreviousInventoryId]);
        $this->assertDatabaseHas('kardex_inventario', [
            'inventario_id_origen' => $shipmentPreviousInventoryId,
            'motivo' => 'RECEPCION_OTRO_LOTE',
            'referencia_tipo' => 'REMESA',
            'documento_recepcion' => 'KARDEX-SHIPMENT-001',
        ]);

        $directMovementId = DB::table('movimientos_inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $warehouseId)
            ->where('referencia_tipo', 'RECEPCION')
            ->value('movimiento_id');
        $this->assertNotNull($directMovementId);
        DB::table('movimientos_inventario')
            ->where('movimiento_id', $directMovementId)
            ->update(['unidad_base_codigo' => 'UNIDAD-INCOMPATIBLE']);
        $shipmentMovementId = DB::table('movimientos_inventario')
            ->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $warehouseId)
            ->where('referencia_tipo', 'REMESA')
            ->value('movimiento_id');
        $this->assertNotNull($shipmentMovementId);
        DB::table('movimientos_inventario')
            ->where('movimiento_id', $shipmentMovementId)
            ->update(['referencia_id' => null]);
        DB::table('inventario')->where('lote_id', $lot->lote_id)
            ->where('ubicacion_id', $warehouseId)
            ->delete();

        $warehouseSiteId = DB::table('ubicaciones')->where('ubicacion_id', $warehouseId)->value('sede_id');
        $kardexPage = $this->get(route('reports.kardex', [
            'buscar_producto' => 'MED-001',
            'buscar_lote' => $lot->numero_lote,
            'sede_id' => $warehouseSiteId,
            'ubicacion_id' => $warehouseId,
        ]));
        $kardexPage->assertOk()
            ->assertSee('Kardex de movimientos de inventario')
            ->assertSeeInOrder([
                'class="form-grid report-filter-form report-kardex-filters"',
                'for="buscar-kardex"',
                'for="buscar-producto-kardex"',
                'for="buscar-lote-kardex"',
                'for="tipo-kardex"',
                'for="sede-kardex"',
                'for="ubicacion-kardex"',
                'for="desde"',
                'for="hasta"',
            ], false)
            ->assertSee('Descargar Excel')
            ->assertDontSee('Imprimir / PDF')
            ->assertSee('No existe un saldo inicial histórico verificable')
            ->assertSee('Diagnóstico de conciliación')
            ->assertSee('No determinable')
            ->assertSee('Neto no comparable')
            ->assertSee('unidad(es) registrada(s)')
            ->assertSee('Registros técnicos de filas de inventario archivadas')
            ->assertSee('KARDEX-DIRECT-001')
            ->assertSee('KARDEX-SHIPMENT-001')
            ->assertSee($lot->numero_lote)
            ->assertViewHas('kardexEntries', fn ($entries) => $entries->getCollection()->contains(
                fn ($entry) => $entry->referencia_tipo === 'REMESA'
                    && $entry->direccion === 'ENTRADA'
                    && (float) $entry->cantidad === 7.0
                    && is_string($entry->producto_stock_url)
            ))
            ->assertViewHas('reconciliationRows', fn ($rows) => $rows->getCollection()->contains(
                fn ($row) => $row->numero_lote === $lot->numero_lote
                    && (float) $row->existencia_actual === 0.0
                    && $row->movimiento_neto === null
                    && (int) $row->movimientos_sin_referencia === 1
                    && (int) $row->unidades_registradas === 2
                    && $row->unidad_movimientos_codigo === null
                    && $row->diagnostico_trazabilidad === 'INCONSISTENCIA_DE_UNIDADES'
                    && $row->estado_conciliacion === 'HISTORIAL_INSUFICIENTE'
            ));
        $this->assertSame(1, preg_match(
            '/href="([^"]+#lotes-producto)"[^>]*>Ver producto y lotes/',
            $kardexPage->getContent(),
            $productLink
        ));
        $this->get(html_entity_decode(
            substr($productLink[1], 0, -strlen('#lotes-producto')),
            ENT_QUOTES | ENT_HTML5
        ))->assertOk()->assertSee($lot->numero_lote);
        $this->assertSame($initialOutputBufferLevel, ob_get_level(), 'The signed product link must close its output buffers.');

        $export = $this->get(route('reports.export', [
            'tipo' => 'kardex',
            'buscar_kardex' => 'KARDEX-SHIPMENT-001',
            'desde' => today()->toDateString(),
            'hasta' => today()->toDateString(),
        ]));
        $export->assertDownload('reporte-kardex-movimientos.xlsx');
        $exportContent = $export->streamedContent();
        $content = $this->textFromXlsx($exportContent);
        $this->assertStringContainsString('KARDEX-SHIPMENT-001', $content);
        $this->assertStringNotContainsString('KARDEX-DIRECT-001', $content);
    }

    public function test_inventory_reconciliation_matches_synthetic_movements_without_assuming_opening_balance(): void
    {
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $baseUnitCode = DB::table('productos')
            ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.producto_id', $productId)
            ->value('unidades_medida.codigo');
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'SYNTH-RECON-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 7,
        ]);

        foreach ([
            ['AJUSTE_ENTRADA', 10],
            ['AJUSTE_SALIDA', 3],
        ] as [$movementType, $quantity]) {
            DB::table('movimientos_inventario')->insert([
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'tipo_movimiento' => $movementType,
                'sede_id' => $siteId,
                'cantidad' => $quantity,
                ...InventoryQuantitySnapshot::forBaseQuantity($productId, (float) $quantity),
                'usuario_rut' => Auth::id(),
                'referencia_tipo' => 'AJUSTE_MANUAL',
                'referencia_id' => null,
                'observacion' => 'Synthetic reconciliation fixture.',
            ]);
        }

        $rows = app(ReportQueryService::class)
            ->inventoryReconciliation(['buscar_lote' => 'SYNTH-RECON-LOT'])
            ->get();

        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame(7.0, (float) $row->existencia_actual);
        $this->assertSame(7.0, (float) $row->movimiento_neto);
        $this->assertSame(2, (int) $row->movimientos_registrados);
        $this->assertSame(0, (int) $row->movimientos_sin_referencia);
        $this->assertSame($baseUnitCode, $row->unidad_movimientos_codigo);
        $this->assertNull($row->existencia_esperada);
        $this->assertNull($row->diferencia);
        $this->assertSame('HISTORIAL_INSUFICIENTE', $row->estado_conciliacion);
        $this->assertSame('SIN_SALDO_INICIAL_VERIFICABLE', $row->diagnostico_trazabilidad);
    }

    public function test_direct_inventory_receipt_records_only_accepted_quantity(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');

        $this->receiveViaInventoryService([
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => 'DIRECT-QUALITY-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'cantidad' => 10,
            'cantidad_rechazada' => 4,
            'motivo_rechazo' => 'Envases deteriorados',
            'origen' => 'Recepción directa',
            'documento_recepcion' => 'ACTA-REC-001',
        ]);

        $lotId = DB::table('lotes')->where('numero_lote', 'DIRECT-QUALITY-LOT')->value('lote_id');
        $movementId = DB::table('movimientos_inventario')
            ->where('lote_id', $lotId)
            ->where('tipo_movimiento', 'RECEPCION')
            ->value('movimiento_id');
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 6,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'tipo_movimiento' => 'RECEPCION',
            'cantidad' => 6,
            'referencia_id' => null,
        ]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'RECEPCION',
            'entidad' => 'movimientos_inventario',
            'registro_id' => $movementId,
        ]);

        $this->from(route('inventory.index'))->post(route('inventory.receive'), [
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => 'DIRECT-QUALITY-LOT-2',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'cantidad' => 2,
            'cantidad_rechazada' => 1,
            'origen' => 'Recepción directa',
            'documento_recepcion' => 'ACTA-REC-002',
        ])->assertRedirect(route('supplies.receive.form'))->assertSessionHas('info');

        $this->assertDatabaseMissing('lotes', ['numero_lote' => 'DIRECT-QUALITY-LOT-2']);
    }

    public function test_direct_inventory_receipt_converts_packages_and_keeps_conversion_snapshot(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $presentationId = DB::table('presentaciones_producto')->insertGetId([
            'producto_id' => $productId,
            'nombre' => 'Caja de 10 unidades',
            'factor_conversion' => 10,
            'activo' => true,
        ]);

        $this->receiveViaInventoryService([
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => 'DIRECT-CONVERSION-LOT',
            'fecha_fabricacion' => now()->subMonths(3)->toDateString(),
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'presentacion_id' => $presentationId,
            'cantidad_envases' => 2,
            'unidades_sueltas' => 3,
            'cantidad_rechazada' => 4,
            'motivo_rechazo' => 'Cuatro unidades dañadas',
            'origen' => 'Recepción directa',
            'documento_recepcion' => 'ACTA-REC-003',
        ]);

        $lotId = DB::table('lotes')->where('numero_lote', 'DIRECT-CONVERSION-LOT')->value('lote_id');
        $this->assertDatabaseHas('lotes', [
            'lote_id' => $lotId,
            'fecha_fabricacion' => now()->subMonths(3)->toDateString(),
        ]);
        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'cantidad' => 19]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'cantidad' => 19,
            'cantidad_original' => 2,
            'cantidad_envases' => 2,
            'unidades_sueltas' => 3,
            'factor_conversion' => 10,
            'presentacion_nombre' => 'Caja de 10 unidades',
        ]);

        DB::table('presentaciones_producto')->where('presentacion_id', $presentationId)
            ->update(['factor_conversion' => 20]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'factor_conversion' => 10,
            'cantidad' => 19,
        ]);
    }

    public function test_shipment_receipt_converts_packages_before_quality_control(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');

        $this->get(route('supplies.receive.form'))
            ->assertOk()
            ->assertSee('name="detalles[0][fecha_fabricacion]"', false)
            ->assertSee('name="detalles[0][ubicacion_id]"', false);
        $this->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'REM-CONVERSION-001',
            'origen' => 'Proveedor de prueba',
            'fecha_recepcion' => now()->format('Y-m-d\TH:i'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => $warehouseId,
                'numero_lote' => 'REM-CONVERSION-LOT',
                'fecha_fabricacion' => now()->subMonths(3)->toDateString(),
                'fecha_vencimiento' => now()->addYear()->toDateString(),
                'cantidad_envases' => 2,
                'unidades_por_envase' => 16,
                'cantidad_rechazada' => 3,
                'motivo_rechazo' => 'Tres unidades dañadas',
            ]],
        ])->assertRedirect(route('supplies.index'));

        $lotId = DB::table('lotes')->where('numero_lote', 'REM-CONVERSION-LOT')->value('lote_id');
        $this->assertDatabaseHas('lotes', [
            'lote_id' => $lotId,
            'fecha_fabricacion' => now()->subMonths(3)->toDateString(),
        ]);
        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'cantidad' => 29]);
        $this->assertDatabaseHas('remesa_detalle', [
            'numero_lote' => 'REM-CONVERSION-LOT',
            'fecha_fabricacion' => now()->subMonths(3)->toDateString(),
            'cantidad' => 32,
            'cantidad_aceptada' => 29,
            'cantidad_rechazada' => 3,
            'cantidad_envases' => 2,
            'unidades_sueltas' => 0,
            'factor_conversion' => 16,
            'presentacion_nombre' => 'Envase de 16 unidad',
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'cantidad' => 29,
            'factor_conversion' => 16,
            'cantidad_original' => 2,
        ]);
    }

    public function test_inventory_groups_products_and_shows_distinct_lots_in_fefo_order(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');

        $this->receiveViaInventoryService([
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseId,
            'numero_lote' => 'AMOX-LOT-NUEVO',
            'fecha_vencimiento' => now()->addMonths(6)->toDateString(),
            'cantidad' => 30,
            'origen' => 'Reposición con nuevo vencimiento',
            'documento_recepcion' => 'FAC-REC-002',
        ]);
        DB::table('lotes')->where('producto_id', $productId)->where('numero_lote', 'AMOX-LOT-NUEVO')->update([
            'fecha_fabricacion' => '2024-12-11',
            'fecha_recepcion' => '2026-07-22 20:00:00',
        ]);

        $this->get(route('inventory.index'))
            ->assertOk()
            ->assertSee('Existencias por medicamento / insumo')
            ->assertSee('Amoxicilina 500 mg')
            ->assertSee('450');

        $productPublicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');
        $response = $this->get($this->signedRecordUrl('products.stock', 'productos', 'productPublicId', $productPublicId));
        $response->assertOk()
            ->assertSee('product-stock-navigation', false)
            ->assertSee('href="'.route('inventory.index').'"', false)
            ->assertSee('Volver al inventario')
            ->assertSee('product-stock-summary', false)
            ->assertSee('Stock disponible')
            ->assertSee('Stock registrado')
            ->assertSee('Lotes registrados')
            ->assertSee('Lotes y existencias por ubicación')
            ->assertSee('data-label="Fabricación"', false)
            ->assertSee('data-label="Recepción"', false)
            ->assertSee('11/12/2024')
            ->assertSee('22/07/2026 20:00')
            ->assertDontSee('Fechas del lote')
            ->assertDontSee('>Vigente</span>', false)
            ->assertDontSee('Consultar lotes')
            ->assertSee('Stock agrupado por ubicación')
            ->assertSee('450')
            ->assertSee('AMOX-LOT-NUEVO')
            ->assertSee('L260201')
            ->assertSee('Carro de Paro')
            ->assertSee('Carro Unidosis')
            ->assertSee('Stock vencido')
            ->assertSee('Stock bloqueado')
            ->assertSee(now()->addMonths(18)->format('d/m/Y'));
        $this->assertLessThan(
            strpos($response->getContent(), 'Stock agrupado por ubicación'),
            strpos($response->getContent(), 'Lotes y existencias por ubicación'),
            'The FEFO lot table should appear before the location summary.'
        );

        $inventoryResponse = $this->getJson(route('inventory.api.index'))
            ->assertOk()
            ->assertJsonPath('per_page', 20)
            ->assertJsonPath('current_page', 1)
            ->assertJsonFragment([
                'medicamento_id' => $productId,
                'codigo' => 'MED-002',
                'nombre' => 'Amoxicilina 500 mg',
                'stock_total' => 450.0,
                'stock_bodega' => 430.0,
                'stock_vitrina' => 20.0,
                'cantidad_lotes' => 2,
            ]);
        self::assertLessThanOrEqual(20, count($inventoryResponse->json('data')));

        $lotResponse = $this->getJson($this->signedRecordUrl(
            'api.v1.inventory.lots',
            'productos',
            'productPublicId',
            (string) DB::table('productos')->where('producto_id', $productId)->value('public_id')
        ))
            ->assertOk()
            ->assertJsonPath('medicamento.medicamento_id', $productId)
            ->assertJsonPath('medicamento.nombre', 'Amoxicilina 500 mg')
            ->assertJsonPath('stock_total', 450)
            ->assertJsonPath('stock_fisico', 450)
            ->assertJsonCount(3, 'lotes')
            ->assertJsonFragment([
                'numero_lote' => 'AMOX-LOT-NUEVO',
                'ubicacion' => 'Bodega Central',
                'cantidad' => 30.0,
                'estado_lote' => 'ACTIVO',
            ]);
        $lotResponse->assertJsonFragment([
            'numero_lote' => 'L260201',
            'ubicacion' => 'Bodega Central',
            'cantidad' => 400.0,
        ])->assertJsonFragment([
            'numero_lote' => 'L260201',
            'ubicacion' => 'Vitrina Farmacia',
            'cantidad' => 20.0,
        ]);
        $this->assertDatabaseHas('lotes', [
            'producto_id' => $productId,
            'numero_lote' => 'AMOX-LOT-NUEVO',
            'estado' => 'ACTIVO',
        ]);
        $this->assertDatabaseHas('lotes', ['producto_id' => $productId, 'numero_lote' => 'L260201']);
        $this->assertSame(1, DB::table('productos')->where('numero_serie', 'MED-002')->count());
        $this->assertSame(2, DB::table('lotes')->where('producto_id', $productId)->count());

        $this->assertLessThan(
            strpos($response->getContent(), 'L260201'),
            strpos($response->getContent(), 'AMOX-LOT-NUEVO'),
            'The earlier-expiring lot should appear first in FEFO order.'
        );
    }

    public function test_receiving_same_lot_with_a_different_expiry_explains_new_lot_entry(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $this->from(route('supplies.receive.form'))->post(route('supplies.receive'), [
            ...$this->supplyReceiptMetadata(),
            'codigo_remesa' => 'REM-DIFFERENT-EXPIRY',
            'origen' => 'Reposición',
            'fecha_recepcion' => now()->format('Y-m-d H:i:s'),
            'detalles' => [[
                'producto_id' => $productId,
                'ubicacion_id' => DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id'),
                'numero_lote' => 'L260201',
                'fecha_vencimiento' => now()->addMonths(12)->toDateString(),
                'cantidad' => 10,
            ]],
        ])->assertRedirect(route('supplies.receive.form'))
            ->assertSessionHasErrors('detalles');
    }

    public function test_stock_limits_are_configured_per_product_and_location_outside_receiving(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $productPublicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');
        $locationId = DB::table('ubicaciones')->where('nombre', 'Carro de Paro')->value('ubicacion_id');
        $stockUrl = $this->signedProductUrl('products.stock', (int) $productId);
        $limitsUrl = $this->signedProductUrl('products.stock-limits.update', (int) $productId);

        $this->put($limitsUrl, [
            'ubicacion_id' => $locationId,
            'stock_minimo' => 12,
            'stock_maximo' => 40,
        ])->assertRedirectContains('/productos/'.$productPublicId.'/existencias')
            ->assertRedirectContains('#stock-ubicacion-'.$locationId);

        $this->assertDatabaseHas('stock_minimos_ubicacion', [
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'stock_minimo' => 12,
            'stock_maximo' => 40,
        ]);
        $this->get($stockUrl)
            ->assertOk()
            ->assertSee('Carro de Paro')
            ->assertSee('name="stock_minimo" type="number" min="0" step="0.01" value="12"', false)
            ->assertSee('placeholder="Sin límite" value="40"', false)
            ->assertSee('Faltante al mínimo');

        $this->from($stockUrl)
            ->put($limitsUrl, [
                'ubicacion_id' => $locationId,
                'stock_minimo' => '41.50',
                'stock_maximo' => '40.00',
            ])
            ->assertRedirectContains('/productos/'.$productPublicId.'/existencias')
            ->assertRedirectContains('#stock-ubicacion-'.$locationId)
            ->assertSessionHasErrors('stock_maximo');

        $this->get($stockUrl)
            ->assertOk()
            ->assertSee('value="41.5"', false)
            ->assertSee('placeholder="Sin límite" value="40"', false)
            ->assertSee('Ingresa un máximo de al menos 41,5');

        $this->assertDatabaseHas('stock_minimos_ubicacion', [
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'stock_minimo' => 12,
            'stock_maximo' => 40,
        ]);
    }

    public function test_product_stock_separates_expiry_from_lot_availability_and_lists_empty_locations(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $stockUrl = $this->signedProductUrl('products.stock', (int) $productId);
        $cartLocationId = DB::table('ubicaciones')->where('nombre', 'Carro de Paro')->value('ubicacion_id');
        $unitLocationId = DB::table('ubicaciones')->where('nombre', 'Carro Unidosis')->value('ubicacion_id');
        $inactiveLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'BLOCKED-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'INACTIVO',
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $inactiveLotId,
            'ubicacion_id' => $cartLocationId,
            'cantidad' => 7,
        ]);
        $expiredLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'EXPIRED-UNIT-LOT',
            'fecha_vencimiento' => now()->subDay()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $expiredLotId,
            'ubicacion_id' => $unitLocationId,
            'cantidad' => 3,
        ]);

        $this->get($stockUrl)
            ->assertOk()
            ->assertSee('Carro de Paro')
            ->assertSee('Carro Unidosis')
            ->assertSee('Lote inactivo')
            ->assertSee('EXPIRED-UNIT-LOT')
            ->assertSee('Vencido')
            ->assertSee('No disponible');

        $this->getJson($this->signedProductUrl('products.api.lots', (int) $productId))
            ->assertOk()
            ->assertJsonPath('stock_bloqueado', 7)
            ->assertJsonPath('stock_vencido', 3)
            ->assertJsonFragment([
                'numero_lote' => 'BLOCKED-LOT',
                'estado_disponibilidad' => 'BLOQUEADO',
            ])
            ->assertJsonFragment([
                'numero_lote' => 'EXPIRED-UNIT-LOT',
                'condicion_vencimiento' => 'VENCIDO',
                'estado_disponibilidad' => 'NO_DISPONIBLE',
            ]);
    }

    public function test_product_stock_lots_are_paginated_and_summary_covers_all_lots(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        foreach (range(1, 25) as $index) {
            $lotId = DB::table('lotes')->insertGetId([
                'producto_id' => $productId,
                'numero_lote' => 'PAGE-STOCK-'.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'fecha_vencimiento' => now()->addYears(5)->toDateString(),
            ]);
            DB::table('inventario')->insert([
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'cantidad' => 0,
            ]);
        }

        $firstPage = $this->get($this->signedProductUrl('products.stock', (int) $productId))->assertOk();
        $this->assertSame(1, preg_match('/href="([^"]+#lotes-producto)">Siguiente<\/a>/', $firstPage->getContent(), $nextLink));

        $this->get(html_entity_decode($nextLink[1], ENT_QUOTES | ENT_HTML5))
            ->assertOk()
            ->assertSee('27 registros')
            ->assertSee('PAGE-STOCK-25')
            ->assertSee('Página 2 de 2')
            ->assertSee('420');
    }

    public function test_shared_catalog_product_stock_is_projected_to_another_site_location(): void
    {
        $product = DB::table('productos')->where('numero_serie', 'MED-003')->first(['producto_id', 'sede_id']);
        $this->assertNotNull($product);
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede inventario compartido',
            'activa' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $locationId = DB::table('ubicaciones')->insertGetId([
            'sede_id' => $otherSiteId,
            'nombre' => 'Vitrina multisede de prueba',
            'tipo' => 'VITRINA',
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $product->producto_id,
            'numero_lote' => 'SHARED-SITE-STOCK',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 7,
        ]);
        DB::table('stock_minimos_ubicacion')->insert([
            'producto_id' => $product->producto_id,
            'ubicacion_id' => $locationId,
            'stock_minimo' => 10,
        ]);

        $this->assertNotSame((int) $product->sede_id, $otherSiteId);
        $this->withSession(['active_sede_id' => (int) $product->sede_id]);
        $barcode = 'SHARED-'.str_replace('-', '', (string) Str::uuid());
        DB::table('productos_codigo_barra')->insert([
            'producto_id' => $product->producto_id,
            'codigo_barra' => $barcode,
            'activo' => true,
        ]);
        $this->assertDatabaseHas('vw_stock_producto_ubicacion', [
            'producto_id' => $product->producto_id,
            'sede_id' => $otherSiteId,
            'ubicacion_id' => $locationId,
            'stock_disponible' => 7,
            'stock_minimo' => 10,
        ]);
        $this->getJson(route('dispensations.products.search', ['q' => 'Losartán']))
            ->assertOk()
            ->assertJsonPath('0.stock_disponible', 300);

        $inventory = app(InventoryStockService::class);
        $originSiteStock = $inventory->productStock((int) $product->producto_id);
        $this->assertNotNull($originSiteStock);
        $this->assertFalse($originSiteStock['stockByLocation']->contains('ubicacion_id', $locationId));

        $this->withSession(['active_sede_id' => $otherSiteId]);
        $this->getJson(route('products.barcode.lookup', ['codigo_barra' => $barcode]))
            ->assertOk()
            ->assertJsonPath('producto_id', (int) $product->producto_id)
            ->assertJsonPath('lote_fefo.numero_lote', 'SHARED-SITE-STOCK')
            ->assertJsonPath('lote_fefo.cantidad_disponible', 7);
        $this->getJson(route('search', ['q' => 'SHARED-SITE-STOCK']))
            ->assertOk()
            ->assertJsonFragment(['tipo' => 'Lote', 'titulo' => 'SHARED-SITE-STOCK · Losartán 50 mg']);

        $otherSiteSearch = $this->getJson(route('dispensations.products.search', ['q' => 'Losartán']))
            ->assertOk()
            ->json();
        $otherSiteProduct = collect($otherSiteSearch)->firstWhere('producto_id', (int) $product->producto_id);
        $this->assertNotNull($otherSiteProduct);
        $this->assertSame(7.0, (float) $otherSiteProduct['stock_disponible']);
        $supplyProducts = $this->getJson(route('supplies.requests.products.search', ['q' => 'Losartán']))
            ->assertOk()
            ->json();
        $supplyProduct = collect($supplyProducts)->firstWhere('producto_id', (int) $product->producto_id);
        $this->assertNotNull($supplyProduct);
        $this->assertSame(7.0, (float) $supplyProduct['stock_actual']);
        $this->assertSame(10.0, (float) $supplyProduct['stock_minimo']);
        $this->assertCount(1, $supplyProduct['ubicaciones']);
        $this->assertSame('Vitrina multisede de prueba', $supplyProduct['ubicaciones'][0]['nombre']);
        $receiptForm = $this->getJson(route('supplies.receive.form'))
            ->assertOk()
            ->json();
        $receiptProduct = collect($receiptForm['productos'])->firstWhere('producto_id', (int) $product->producto_id);
        $this->assertNotNull($receiptProduct);
        $receiptLocation = collect($receiptForm['ubicaciones'])->firstWhere('ubicacion_id', $locationId);
        $this->assertNotNull($receiptLocation);
        $this->assertSame('Vitrina multisede de prueba', $receiptLocation['nombre']);

        $catalog = app(ProductCatalogService::class)->catalogPage('MED-003');
        $this->assertTrue($catalog->getCollection()->contains(
            fn ($catalogProduct) => (int) $catalogProduct->producto_id === (int) $product->producto_id
        ));
        $otherSiteStock = $inventory->productStock((int) $product->producto_id);
        $this->assertNotNull($otherSiteStock);
        $this->assertSame(7.0, $otherSiteStock['availableQuantity']);
        app(StockAlertService::class)->checkForReplenishment(
            (int) $product->producto_id,
            (string) Auth::id(),
            $locationId
        );
        $automaticRequest = DB::table('solicitudes_reposicion')
            ->join('solicitud_reposicion_detalle', 'solicitud_reposicion_detalle.solicitud_id', '=', 'solicitudes_reposicion.solicitud_id')
            ->where('solicitudes_reposicion.sede_id', $otherSiteId)
            ->where('solicitud_reposicion_detalle.producto_id', $product->producto_id)
            ->first([
                'solicitudes_reposicion.estado',
                'solicitud_reposicion_detalle.cantidad_solicitada',
                'solicitud_reposicion_detalle.stock_actual',
                'solicitud_reposicion_detalle.stock_minimo',
                'solicitud_reposicion_detalle.ubicacion_destino_id',
            ]);
        $this->assertNotNull($automaticRequest);
        $this->assertSame('SOLICITADA', $automaticRequest->estado);
        $this->assertSame(3.0, (float) $automaticRequest->cantidad_solicitada);
        $this->assertSame(7.0, (float) $automaticRequest->stock_actual);
        $this->assertSame(10.0, (float) $automaticRequest->stock_minimo);
        $this->assertSame($locationId, (int) $automaticRequest->ubicacion_destino_id);
        $this->getJson(route('dispensations.products.search', ['q' => 'Losartán']))
            ->assertOk()
            ->assertJsonPath('0.stock_disponible', 7);
        $this->assertTrue($otherSiteStock['stockByLocation']->contains(
            fn ($location) => (int) $location->ubicacion_id === $locationId
                && (float) $location->stock_disponible === 7.0
        ));
        $this->assertFalse($otherSiteStock['stockByLocation']->contains(
            fn ($location) => (int) $location->ubicacion_id === (int) DB::table('ubicaciones')
                ->where('sede_id', $product->sede_id)
                ->value('ubicacion_id')
        ));

        $this->withSession(['active_sede_id' => (int) $product->sede_id]);
        $originSiteAfterSwitch = $inventory->productStock((int) $product->producto_id);
        $this->assertNotNull($originSiteAfterSwitch);
        $this->assertSame($originSiteStock['availableQuantity'], $originSiteAfterSwitch['availableQuantity']);
        $this->getJson(route('dispensations.products.search', ['q' => 'Losartán']))
            ->assertOk()
            ->assertJsonPath('0.stock_disponible', 300);
        $this->getJson(route('products.barcode.lookup', ['codigo_barra' => $barcode]))
            ->assertOk()
            ->assertJsonPath('producto_id', (int) $product->producto_id)
            ->assertJsonPath('lote_fefo.numero_lote', 'L260102');
        $this->getJson(route('search', ['q' => 'SHARED-SITE-STOCK']))
            ->assertOk()
            ->assertExactJson([]);
        $this->withSession(['active_sede_id' => null])
            ->getJson(route('dispensations.products.search', ['q' => 'Losartán']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sede_id');
        $this->getJson(route('dispensations.index'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sede_id');
        $this->assertFalse($originSiteAfterSwitch['stockByLocation']->contains('ubicacion_id', $locationId));
    }

    public function test_catalog_product_category_and_barcode_identities_are_unique_across_sites(): void
    {
        $product = DB::table('productos')->where('numero_serie', 'MED-002')->first([
            'producto_id',
            'numero_serie',
            'categoria_id',
            'sede_id',
        ]);
        $this->assertNotNull($product);
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede catálogo institucional',
            'activa' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $assertDuplicateRejected = function (callable $insert, string $identity): void {
            try {
                $insert();
            } catch (QueryException) {
                return;
            }

            $this->fail("La identidad institucional duplicada fue aceptada: {$identity}.");
        };

        $assertDuplicateRejected(
            fn () => DB::table('productos')->insert([
                'sede_id' => $otherSiteId,
                'public_id' => (string) Str::uuid(),
                'numero_serie' => $product->numero_serie,
                'nombre' => 'Duplicado institucional',
                'categoria_id' => $product->categoria_id,
                'activo' => true,
            ]),
            'codigo de producto'
        );
        $assertDuplicateRejected(
            fn () => DB::table('categorias_producto')->insert([
                'sede_id' => $otherSiteId,
                'public_id' => (string) Str::uuid(),
                'nombre' => DB::table('categorias_producto')->where('categoria_id', $product->categoria_id)->value('nombre'),
                'descripcion' => 'Categoría duplicada para prueba.',
            ]),
            'categoría'
        );

        $barcode = 'CATALOG-'.str_replace('-', '', (string) Str::uuid());
        DB::table('productos_codigo_barra')->insert([
            'sede_id' => $product->sede_id,
            'producto_id' => $product->producto_id,
            'codigo_barra' => $barcode,
            'activo' => true,
        ]);
        $assertDuplicateRejected(
            fn () => DB::table('productos_codigo_barra')->insert([
                'sede_id' => $otherSiteId,
                'producto_id' => $product->producto_id,
                'codigo_barra' => $barcode,
                'activo' => true,
            ]),
            'código de barras'
        );
    }

    public function test_inventory_adjustment_lines_are_grouped_and_authorized_atomically(): void
    {
        $this->get(route('inventory.adjust.form'))
            ->assertOk()
            ->assertSee('data-add-row="adjustment-details"', false)
            ->assertSee('id="adjustment-detail-template"', false)
            ->assertSee('Buscar medicamento')
            ->assertSee('data-adjustment-lot', false)
            ->assertSee('existencia');

        $inventories = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->whereDate('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->where('inventario.cantidad', '>', 0)
            ->orderBy('productos.producto_id')
            ->get([
                'productos.producto_id',
                'inventario.lote_id',
                'inventario.ubicacion_id',
                'inventario.cantidad',
            ])
            ->unique('producto_id')
            ->take(2)
            ->values();
        $this->assertCount(2, $inventories);

        $makeDetails = fn (string $firstType, float $secondQuantity) => [
            [
                'producto_id' => $inventories[0]->producto_id,
                'lote_id' => $inventories[0]->lote_id,
                'ubicacion_id' => $inventories[0]->ubicacion_id,
                'tipo_ajuste' => $firstType,
                'cantidad' => 2,
                'motivo' => 'Diferencia de inventario línea 1',
            ],
            [
                'producto_id' => $inventories[1]->producto_id,
                'lote_id' => $inventories[1]->lote_id,
                'ubicacion_id' => $inventories[1]->ubicacion_id,
                'tipo_ajuste' => 'SALIDA',
                'cantidad' => $secondQuantity,
                'motivo' => 'Diferencia de inventario línea 2',
            ],
        ];

        $invalidDetails = $makeDetails('ENTRADA', 1);
        $invalidDetails[0]['producto_id'] = $inventories[1]->producto_id;
        $this->from(route('inventory.adjust.form'))
            ->post(route('inventory.adjust'), ['detalles' => $invalidDetails])
            ->assertRedirect(route('inventory.adjust.form'))
            ->assertSessionHasErrors('detalles.0.lote_id');
        $this->assertSame(0, DB::table('solicitudes_ajuste_grupos')->count());

        $initialStock = $inventories->map(fn ($inventory) => (float) $inventory->cantidad);
        $this->post(route('inventory.adjust'), ['detalles' => $makeDetails('ENTRADA', 1)])
            ->assertRedirect(route('inventory.adjustments.index'));
        $groupId = (int) DB::table('solicitudes_ajuste_grupos')->latest('grupo_ajuste_id')->value('grupo_ajuste_id');
        $requestIds = DB::table('solicitudes_ajuste_inventario')
            ->where('grupo_ajuste_id', $groupId)
            ->orderBy('solicitud_ajuste_id')
            ->pluck('solicitud_ajuste_id');
        $this->assertCount(2, $requestIds);
        $this->assertSame('PENDIENTE', DB::table('solicitudes_ajuste_grupos')
            ->where('grupo_ajuste_id', $groupId)
            ->value('estado'));
        $this->assertSame(2, DB::table('solicitudes_ajuste_inventario')
            ->where('grupo_ajuste_id', $groupId)
            ->count());
        foreach ($inventories as $index => $inventory) {
            $this->assertSame($initialStock[$index], (float) DB::table('inventario')
                ->where('lote_id', $inventory->lote_id)
                ->where('ubicacion_id', $inventory->ubicacion_id)
                ->value('cantidad'));
        }
        $this->get(route('inventory.adjustments.index'))
            ->assertOk()
            ->assertSee('Diferencia de inventario línea 1')
            ->assertSee('Diferencia de inventario línea 2')
            ->assertSee('Ver solicitud')
            ->assertSee('Autorizar o rechazar afecta todas las líneas');
        $groupPublicId = (string) DB::table('solicitudes_ajuste_grupos')
            ->where('grupo_ajuste_id', $groupId)
            ->value('public_id');
        $groupUrl = $this->signedRecordUrl('inventory.adjustments.show', 'ajustes', 'adjustmentGroupPublicId', $groupPublicId);
        $this->get($groupUrl)
            ->assertOk()
            ->assertSee('Solicitante:')
            ->assertSee('Fecha de solicitud:')
            ->assertSee('Medicamentos solicitados')
            ->assertSee('Diferencia de inventario línea 1')
            ->assertSee('Diferencia de inventario línea 2');

        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $pharmacistRut = '104333333';
        DB::table('personas')->insert([
            'rut' => $pharmacistRut,
            'nombres' => 'QF',
            'apellido_paterno' => 'Autorizador',
            'apellido_materno' => 'Grupo',
            'fecha_nacimiento' => '1985-01-01',
            'telefono' => '900000003',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $pharmacistRut,
            'persona_id' => DB::table('personas')->where('rut', $pharmacistRut)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $pharmacistRut,
            'rol_id' => DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Químico Farmacéutico')->value('rol_id'),
        ]);

        $this->actingAs(Usuario::where('rut', $pharmacistRut)->firstOrFail())
            ->get($this->signedRecordUrl('inventory.adjustments.show', 'ajustes', 'adjustmentGroupPublicId', $groupPublicId))
            ->assertOk()
            ->assertSee('Aprobar solicitud')
            ->assertSee('Rechazar solicitud')
            ->assertSee('data-open-adjustment-confirmation="APROBAR"', false)
            ->assertSee('data-open-adjustment-confirmation="RECHAZAR"', false)
            ->assertSee('data-adjustment-confirmation', false)
            ->assertSee('data-adjustment-confirm-button', false)
            ->assertSee('Cerrar ventana')
            ->assertSee('Medicamentos')
            ->assertSee('Diferencia de inventario línea 1')
            ->assertSee('Motivo del rechazo')
            ->assertSee('data-adjustment-rejection-reason hidden', false)
            ->assertDontSee('name="motivo_resolucion" rows="3" maxlength="1000" required', false);
        $this->actingAs(Usuario::where('rut', $pharmacistRut)->firstOrFail());
        $firstRequestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $requestIds[0])
            ->value('public_id');
        $firstResolveUrl = $this->signedRecordUrl('inventory.adjustments.resolve', 'ajustes', 'adjustmentPublicId', $firstRequestPublicId);
        $this->patch($firstResolveUrl, ['decision' => 'APROBAR'])
            ->assertRedirect(route('inventory.adjustments.index'));
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $groupId,
            'estado' => 'APROBADA',
        ]);
        $this->assertSame(2, DB::table('solicitudes_ajuste_inventario')
            ->where('grupo_ajuste_id', $groupId)
            ->count());
        $this->assertSame(2, DB::table('movimientos_inventario')
            ->whereIn('referencia_id', $requestIds)
            ->where('referencia_tipo', 'SOLICITUD_AJUSTE')
            ->count());
        $this->assertSame($initialStock[0] + 2, (float) DB::table('inventario')
            ->where('lote_id', $inventories[0]->lote_id)
            ->where('ubicacion_id', $inventories[0]->ubicacion_id)
            ->value('cantidad'));
        $this->assertSame($initialStock[1] - 1, (float) DB::table('inventario')
            ->where('lote_id', $inventories[1]->lote_id)
            ->where('ubicacion_id', $inventories[1]->ubicacion_id)
            ->value('cantidad'));

        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $movementCount = DB::table('movimientos_inventario')->count();
        $firstInventoryBefore = (float) DB::table('inventario')
            ->where('lote_id', $inventories[0]->lote_id)
            ->where('ubicacion_id', $inventories[0]->ubicacion_id)
            ->value('cantidad');
        $this->post(route('inventory.adjust'), [
            'detalles' => $makeDetails('ENTRADA', (float) $inventories[1]->cantidad + 1),
        ])->assertRedirect(route('inventory.adjustments.index'));
        $secondGroupId = (int) DB::table('solicitudes_ajuste_grupos')->latest('grupo_ajuste_id')->value('grupo_ajuste_id');
        $secondRequestId = (int) DB::table('solicitudes_ajuste_inventario')
            ->where('grupo_ajuste_id', $secondGroupId)
            ->orderBy('solicitud_ajuste_id')
            ->value('solicitud_ajuste_id');
        $secondGroupPublicId = (string) DB::table('solicitudes_ajuste_grupos')
            ->where('grupo_ajuste_id', $secondGroupId)
            ->value('public_id');
        $secondRequestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $secondRequestId)
            ->value('public_id');
        $this->actingAs(Usuario::where('rut', $pharmacistRut)->firstOrFail());
        $secondGroupUrl = $this->signedRecordUrl('inventory.adjustments.show', 'ajustes', 'adjustmentGroupPublicId', $secondGroupPublicId);
        $secondResolveUrl = $this->signedRecordUrl('inventory.adjustments.resolve', 'ajustes', 'adjustmentPublicId', $secondRequestPublicId);
        $this->from(route('inventory.adjustments.index'))
            ->patch($secondResolveUrl, ['decision' => 'APROBAR'])
            ->assertRedirect(route('inventory.adjustments.index'))
            ->assertSessionHasErrors('cantidad');
        $this->assertSame($movementCount, DB::table('movimientos_inventario')->count());
        $this->assertSame($firstInventoryBefore, (float) DB::table('inventario')
            ->where('lote_id', $inventories[0]->lote_id)
            ->where('ubicacion_id', $inventories[0]->ubicacion_id)
            ->value('cantidad'));
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $secondGroupId,
            'estado' => 'PENDIENTE',
        ]);
        $this->from($secondGroupUrl)
            ->patch($secondResolveUrl, ['decision' => 'RECHAZAR'])
            ->assertRedirect($secondGroupUrl)
            ->assertSessionHasErrors('motivo_resolucion');
        $this->get($secondGroupUrl)
            ->assertOk()
            ->assertSee('data-open-on-load="true"', false)
            ->assertSee('data-initial-decision="RECHAZAR"', false)
            ->assertSee('name="motivo_resolucion"', false);
        $this->patch($secondResolveUrl, [
            'decision' => 'RECHAZAR',
            'motivo_resolucion' => 'Revisión física requerida',
        ])->assertRedirect(route('inventory.adjustments.index'));
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $secondGroupId,
            'estado' => 'RECHAZADA',
        ]);
        $this->assertSame(2, DB::table('solicitudes_ajuste_inventario')
            ->where('grupo_ajuste_id', $secondGroupId)
            ->count());
        $this->assertSame($movementCount, DB::table('movimientos_inventario')->count());
    }

    public function test_inventory_adjustments_are_transactional_audited_and_cannot_create_negative_stock(): void
    {
        $inventory = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('inventario.cantidad', '>', 10)
            ->where('lotes.estado', 'ACTIVO')
            ->whereDate('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->first([
                'inventario.inventario_id',
                'inventario.lote_id',
                'inventario.ubicacion_id',
                'inventario.cantidad',
            ]);
        $this->assertNotNull($inventory);
        $baseUnitCode = DB::table('lotes')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('lotes.lote_id', $inventory->lote_id)
            ->value('unidades_medida.codigo');
        $this->assertNotEmpty($baseUnitCode);
        $movementCount = DB::table('movimientos_inventario')->count();
        $siteId = (int) DB::table('ubicaciones')
            ->where('ubicacion_id', $inventory->ubicacion_id)
            ->value('sede_id');
        $pharmacistRut = '104444444';
        DB::table('personas')->insert([
            'rut' => $pharmacistRut,
            'nombres' => 'QF',
            'apellido_paterno' => 'Autorizador',
            'apellido_materno' => 'Prueba',
            'fecha_nacimiento' => '1985-01-01',
            'telefono' => '900000004',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $pharmacistRut,
            'persona_id' => DB::table('personas')->where('rut', $pharmacistRut)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $pharmacistRut,
            'rol_id' => DB::table('roles')
                ->where('sede_id', $siteId)
                ->where('nombre', 'Químico Farmacéutico')
                ->value('rol_id'),
        ]);

        $this->post(route('inventory.adjust'), [
            'lote_id' => $inventory->lote_id,
            'ubicacion_id' => $inventory->ubicacion_id,
            'tipo_ajuste' => 'SALIDA',
            'cantidad' => 5,
            'motivo' => 'Diferencia de conteo físico',
        ])->assertRedirect(route('inventory.adjustments.index'));
        $firstRequestId = (int) DB::table('solicitudes_ajuste_inventario')->latest('solicitud_ajuste_id')->value('solicitud_ajuste_id');
        $firstRequestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $firstRequestId)
            ->value('public_id');
        $this->assertDatabaseHas('inventario', [
            'inventario_id' => $inventory->inventario_id,
            'cantidad' => (float) $inventory->cantidad,
        ]);
        $firstGroupId = (int) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $firstRequestId)
            ->value('grupo_ajuste_id');
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $firstGroupId,
            'estado' => 'PENDIENTE',
            'usuario_solicita_rut' => auth()->id(),
        ]);
        $this->actingAs(Usuario::where('rut', $pharmacistRut)->firstOrFail())
            ->patch($this->signedRecordUrl(
                'inventory.adjustments.resolve',
                'ajustes',
                'adjustmentPublicId',
                $firstRequestPublicId
            ), ['decision' => 'APROBAR'])
            ->assertRedirect(route('inventory.adjustments.index'));
        $this->assertDatabaseHas('inventario', [
            'inventario_id' => $inventory->inventario_id,
            'cantidad' => (float) $inventory->cantidad - 5,
        ]);
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $inventory->lote_id,
            'ubicacion_id' => $inventory->ubicacion_id,
            'tipo_movimiento' => 'AJUSTE_SALIDA',
            'cantidad' => 5,
            'observacion' => 'Diferencia de conteo físico',
            'referencia_tipo' => 'SOLICITUD_AJUSTE',
            'referencia_id' => $firstRequestId,
            'cantidad_original' => 5,
            'unidad_ingresada' => $baseUnitCode,
            'factor_conversion' => 1,
            'cantidad_envases' => 0,
            'unidades_sueltas' => 5,
            'presentacion_nombre' => 'Unidad base',
            'unidad_base_codigo' => $baseUnitCode,
        ]);
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $firstGroupId,
            'estado' => 'APROBADA',
            'usuario_autoriza_rut' => $pharmacistRut,
        ]);

        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $this->post(route('inventory.adjust'), [
            'lote_id' => $inventory->lote_id,
            'ubicacion_id' => $inventory->ubicacion_id,
            'tipo_ajuste' => 'ENTRADA',
            'cantidad' => 3,
            'motivo' => 'Corrección de registro',
        ])->assertRedirect(route('inventory.adjustments.index'));
        $secondRequestId = (int) DB::table('solicitudes_ajuste_inventario')->latest('solicitud_ajuste_id')->value('solicitud_ajuste_id');
        $secondRequestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $secondRequestId)
            ->value('public_id');
        $this->actingAs(Usuario::where('rut', $pharmacistRut)->firstOrFail())
            ->patch($this->signedRecordUrl(
                'inventory.adjustments.resolve',
                'ajustes',
                'adjustmentPublicId',
                $secondRequestPublicId
            ), ['decision' => 'APROBAR'])
            ->assertRedirect(route('inventory.adjustments.index'));
        $this->assertDatabaseHas('inventario', [
            'inventario_id' => $inventory->inventario_id,
            'cantidad' => (float) $inventory->cantidad - 2,
        ]);

        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail())
            ->post(route('inventory.adjust'), [
                'lote_id' => $inventory->lote_id,
                'ubicacion_id' => $inventory->ubicacion_id,
                'tipo_ajuste' => 'SALIDA',
                'cantidad' => (float) $inventory->cantidad,
                'motivo' => 'Intento de salida superior al saldo',
            ])
            ->assertRedirect(route('inventory.adjustments.index'));
        $thirdRequestId = (int) DB::table('solicitudes_ajuste_inventario')->latest('solicitud_ajuste_id')->value('solicitud_ajuste_id');
        $thirdRequestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $thirdRequestId)
            ->value('public_id');
        $this->actingAs(Usuario::where('rut', $pharmacistRut)->firstOrFail())
            ->from(route('inventory.adjustments.index'))
            ->patch($this->signedRecordUrl(
                'inventory.adjustments.resolve',
                'ajustes',
                'adjustmentPublicId',
                $thirdRequestPublicId
            ), ['decision' => 'APROBAR'])
            ->assertSessionHasErrors('cantidad');

        $this->assertSame($movementCount + 2, DB::table('movimientos_inventario')->count());
        $this->assertSame(2, DB::table('auditoria')->where('accion', 'AJUSTE_INVENTARIO')->count());
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => DB::table('solicitudes_ajuste_inventario')
                ->where('solicitud_ajuste_id', $thirdRequestId)
                ->value('grupo_ajuste_id'),
            'estado' => 'PENDIENTE',
        ]);
    }

    public function test_pharmacist_cannot_authorize_their_own_inventory_adjustment_request(): void
    {
        $inventory = DB::table('inventario')
            ->where('cantidad', '>', 0)
            ->first(['inventario_id', 'lote_id', 'ubicacion_id', 'cantidad']);
        $this->assertNotNull($inventory);
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $pharmacistRoleId = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        $pharmacistRuts = ['104555555', '104666666'];
        foreach ($pharmacistRuts as $index => $rut) {
            DB::table('personas')->insert([
                'rut' => $rut,
                'nombres' => 'QF '.$index,
                'apellido_paterno' => 'Solicitud',
                'apellido_materno' => 'Prueba',
                'fecha_nacimiento' => '1985-01-01',
                'telefono' => '90000000'.($index + 5),
            ]);
            DB::table('usuarios')->insert([
                'rut' => $rut,
                'persona_id' => DB::table('personas')->where('rut', $rut)->value('persona_id'),
                'sede_id' => $siteId,
                'password_hash' => Hash::make('UnaClaveSegura!2026'),
                'activo' => true,
            ]);
            DB::table('usuario_rol')->insert(['usuario_rut' => $rut, 'rol_id' => $pharmacistRoleId]);
        }

        $this->actingAs(Usuario::where('rut', $pharmacistRuts[0])->firstOrFail())
            ->post(route('inventory.adjust'), [
                'lote_id' => $inventory->lote_id,
                'ubicacion_id' => $inventory->ubicacion_id,
                'tipo_ajuste' => 'ENTRADA',
                'cantidad' => 1,
                'motivo' => 'Corrección de conteo',
            ])
            ->assertRedirect(route('inventory.adjustments.index'));
        $requestId = (int) DB::table('solicitudes_ajuste_inventario')->latest('solicitud_ajuste_id')->value('solicitud_ajuste_id');
        $groupId = (int) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $requestId)
            ->value('grupo_ajuste_id');
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $groupId,
            'solicitante_es_qf' => true,
        ]);

        $firstRequestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $requestId)
            ->value('public_id');
        $this->actingAs(Usuario::where('rut', $pharmacistRuts[0])->firstOrFail());
        $firstResolveUrl = $this->signedRecordUrl('inventory.adjustments.resolve', 'ajustes', 'adjustmentPublicId', $firstRequestPublicId);
        $this->from(route('inventory.adjustments.index'))
            ->patch($firstResolveUrl, ['decision' => 'APROBAR'])
            ->assertSessionHasErrors('decision');
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $groupId,
            'estado' => 'PENDIENTE',
        ]);

        $this->actingAs(Usuario::where('rut', $pharmacistRuts[1])->firstOrFail());
        $secondResolveUrl = $this->signedRecordUrl('inventory.adjustments.resolve', 'ajustes', 'adjustmentPublicId', $firstRequestPublicId);
        $this->patch($secondResolveUrl, ['decision' => 'APROBAR'])
            ->assertRedirect(route('inventory.adjustments.index'));
        $this->assertDatabaseHas('solicitudes_ajuste_grupos', [
            'grupo_ajuste_id' => $groupId,
            'estado' => 'APROBADA',
            'usuario_autoriza_rut' => $pharmacistRuts[1],
        ]);
    }

    public function test_inventory_json_endpoints_require_an_authenticated_session(): void
    {
        auth()->logout();

        $this->getJson('/api/inventario')->assertUnauthorized();
        $this->getJson('/api/medicamentos/1/lotes')->assertUnauthorized();
    }

    public function test_inventory_list_api_paginates_products_and_preserves_search(): void
    {
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $categoryId = DB::table('categorias_producto')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        foreach (range(1, 30) as $index) {
            DB::table('productos')->insert([
                'sede_id' => $sedeId,
                'numero_serie' => 'PAGE-'.$index,
                'nombre' => 'Producto paginado '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'categoria_id' => $categoryId,
                'unidad_base_inventario_id' => $baseUnitId,
                'activo' => true,
            ]);
        }

        $this->getJson(route('inventory.api.index', ['page' => 2]))
            ->assertOk()
            ->assertJsonPath('per_page', 20)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('last_page', 2);

        $this->getJson(route('inventory.api.index', ['buscar' => 'Producto paginado 01']))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.codigo', 'PAGE-1');

        $this->getJson(route('inventory.api.index', [
            'buscar' => 'Producto',
            'buscar_global' => 'paginado 01',
        ]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.codigo', 'PAGE-1');
    }

    public function test_inventory_page_uses_navigable_previous_and_next_links(): void
    {
        $sedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $categoryId = DB::table('categorias_producto')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        foreach (range(1, 30) as $index) {
            DB::table('productos')->insert([
                'sede_id' => $sedeId,
                'numero_serie' => 'HTML-PAGE-'.$index,
                'nombre' => 'Producto navegación '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'categoria_id' => $categoryId,
                'unidad_base_inventario_id' => $baseUnitId,
                'activo' => true,
            ]);
        }

        $firstPage = $this->get(route('inventory.index'))->assertOk()->getContent();
        $this->assertStringContainsString('Página 1 de 2', $firstPage);
        $this->assertStringContainsString('href="'.route('inventory.index.page', ['page' => 2]).'"', $firstPage);

        $secondPage =         $this->getFollowingPaginationRedirects(route('inventory.index', ['page' => 2]))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('Página 2 de 2', $secondPage);
        $this->assertStringContainsString('href="'.route('inventory.index').'"', $secondPage);
    }

    public function test_inventory_list_shows_the_soonest_active_lot_with_stock(): void
    {
        $categoryId = DB::table('categorias_producto')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $locationId = DB::table('ubicaciones')->value('ubicacion_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'EXPIRY-INFO',
            'nombre' => 'Producto vencimiento cercano',
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'activo' => true,
        ]);
        $soonestExpiry = today()->addDays(45)->toDateString();
        $laterExpiry = today()->addDays(60)->toDateString();

        foreach ([
            ['numero_lote' => 'EXPIRY-LATER', 'fecha_vencimiento' => $laterExpiry, 'estado' => 'ACTIVO'],
            ['numero_lote' => 'EXPIRY-SOONEST', 'fecha_vencimiento' => $soonestExpiry, 'estado' => 'ACTIVO'],
            ['numero_lote' => 'EXPIRY-INACTIVE', 'fecha_vencimiento' => today()->addDay()->toDateString(), 'estado' => 'INACTIVO'],
        ] as $lot) {
            $lotId = DB::table('lotes')->insertGetId([
                'producto_id' => $productId,
                ...$lot,
            ]);
            DB::table('inventario')->insert([
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'cantidad' => 5,
            ]);
        }

        $this->getJson(route('inventory.api.index', ['buscar' => 'EXPIRY-INFO']))
            ->assertOk()
            ->assertJsonPath('data.0.proximo_lote', 'EXPIRY-SOONEST')
            ->assertJsonPath('data.0.proximo_vencimiento', $soonestExpiry);

        $this->get(route('inventory.index', ['buscar' => 'EXPIRY-INFO']))
            ->assertOk()
            ->assertSee('LOTE CON VENCIMIENTO MÁS PRÓXIMO')
            ->assertSee('EXPIRY-SOONEST')
            ->assertSee(today()->addDays(45)->format('d/m/Y'));
    }

    public function test_expired_lot_remains_visible_but_is_not_counted_as_available_stock(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $expiredLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'EXPIRED-LOT',
            'fecha_vencimiento' => now()->subDay()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $expiredLotId,
            'ubicacion_id' => $warehouseId,
            'cantidad' => 12,
        ]);

        $this->getJson(route('inventory.api.index'))
            ->assertOk()
            ->assertJsonFragment([
                'codigo' => 'MED-001',
                'stock_total' => 1380.0,
                'stock_fisico' => 1392.0,
                'stock_bodega' => 1200.0,
                'estado' => 'DISPONIBLE',
            ]);

        $this->getJson($this->signedProductUrl('products.api.lots', (int) $productId))
            ->assertOk()
            ->assertJsonFragment([
                'lote_id' => $expiredLotId,
                'numero_lote' => 'EXPIRED-LOT',
                'cantidad' => 12.0,
                'estado' => 'VENCIDO',
            ]);
    }

    public function test_critical_stock_aggregates_eligible_lots_per_location(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $displayLocationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $warehouseLocationId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $this->setProductLocationStock($productId, $displayLocationId, 60, [
            ['AGG-19', 19, now()->addYear()->toDateString(), 'ACTIVO'],
            ['AGG-40', 40, now()->addYear()->toDateString(), 'ACTIVO'],
            ['AGG-EXPIRED', 100, now()->subDay()->toDateString(), 'ACTIVO'],
            ['AGG-INACTIVE', 100, now()->addYear()->toDateString(), 'INACTIVO'],
        ]);
        $this->setProductLocationStock($productId, $warehouseLocationId, 49, [
            ['AGG-WAREHOUSE', 50, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);

        $service = app(StockAlertService::class);
        $critical = $service->refreshConfiguredStockAlerts();
        $displayStock = $service->stockByLocationForProduct($productId)->firstWhere('ubicacion_id', $displayLocationId);

        $this->assertSame(59.0, (float) $displayStock->stock_disponible);
        $this->assertSame(60.0, (float) $displayStock->stock_minimo);
        $this->assertTrue($critical->contains(
            fn ($snapshot) => (int) $snapshot->producto_id === $productId
                && (int) $snapshot->ubicacion_id === $displayLocationId
        ));
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $displayLocationId,
            'lote_id' => null,
            'nivel_actual' => 59,
            'resuelta_at' => null,
        ]);
        $this->assertDatabaseMissing('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $warehouseLocationId,
            'resuelta_at' => null,
        ]);
        $this->get(route('alerts.map'))
            ->assertOk()
            ->assertSee('Amoxicilina 500 mg')
            ->assertSee('Vitrina Farmacia')
            ->assertDontSee('AGG-19');
    }

    public function test_critical_stock_uses_an_inclusive_configured_minimum_and_zero_stock(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $service = app(StockAlertService::class);

        $this->setProductLocationStock($productId, $locationId, 58, [
            ['ABOVE-MINIMUM', 59, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $service->refreshConfiguredStockAlerts();
        $this->assertDatabaseMissing('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'resuelta_at' => null,
        ]);

        $this->setProductLocationStock($productId, $locationId, 59, [
            ['EQUAL-MINIMUM', 59, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $service->refreshConfiguredStockAlerts();
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'nivel_actual' => 59,
            'resuelta_at' => null,
        ]);

        $this->setProductLocationStock($productId, $locationId, 59, [
            ['BELOW-MINIMUM', 58, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $service->refreshConfiguredStockAlerts();
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'nivel_actual' => 58,
            'resuelta_at' => null,
        ]);

        $this->setProductLocationStock($productId, $locationId, 1, []);
        $snapshots = $service->refreshConfiguredStockAlerts();
        $zeroStock = $service->stockByLocationForProduct($productId)->firstWhere('ubicacion_id', $locationId);

        $this->assertSame(0.0, (float) $zeroStock->stock_disponible);
        $this->assertTrue($snapshots->contains(
            fn ($snapshot) => (int) $snapshot->producto_id === $productId
                && (int) $snapshot->ubicacion_id === $locationId
                && (float) $snapshot->stock_disponible === 0.0
        ));
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'SIN_EXISTENCIAS',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'nivel_actual' => 0,
            'resuelta_at' => null,
        ]);
    }

    public function test_expiry_alert_remains_per_lot_even_when_aggregated_stock_is_sufficient(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $lotIds = $this->setProductLocationStock($productId, $locationId, 5, [
            ['EXPIRY-NEAR', 2, now()->addDays(15)->toDateString(), 'ACTIVO'],
            ['EXPIRY-OTHER', 8, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);

        app(StockAlertService::class)->check($lotIds[0], $locationId);

        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'VENCIMIENTO',
            'producto_id' => $productId,
            'lote_id' => $lotIds[0],
            'ubicacion_id' => $locationId,
            'resuelta_at' => null,
        ]);
        $this->assertDatabaseMissing('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'resuelta_at' => null,
        ]);
    }

    public function test_expired_lot_is_removed_only_after_the_assigned_user_requests_and_qf_approves_the_withdrawal(): void
    {
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $technicianRoleId = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        DB::table('usuarios')->where('rut', Auth::id())->update(['sede_id' => $siteId]);
        DB::table('usuario_rol')->where('usuario_rut', Auth::id())->update(['rol_id' => $technicianRoleId]);
        $this->actingAs(Usuario::where('rut', Auth::id())->firstOrFail());

        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $productPublicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');
        $lotNumber = 'EXPIRED-WITHDRAWAL';
        $lotPublicId = (string) Str::uuid();
        $lotId = DB::table('lotes')->insertGetId([
            'public_id' => $lotPublicId,
            'producto_id' => $productId,
            'numero_lote' => $lotNumber,
            'fecha_vencimiento' => now()->subDay()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 6,
        ]);
        $alertPublicId = (string) Str::uuid();
        $alertId = DB::table('alertas')->insertGetId([
            'sede_id' => $siteId,
            'public_id' => $alertPublicId,
            'tipo_alerta' => 'VENCIDO',
            'prioridad' => 'CRITICA',
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'responsable_rut' => Auth::id(),
            'estado' => 'ACTIVA',
            'nivel_actual' => 6,
            'mensaje' => 'Lote vencido para prueba de retiro.',
            'atendida' => false,
        ]);

        app(StockAlertService::class)->refreshExpiringAlerts();

        $this->assertSame(6.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertNull(DB::table('alertas')->where('alerta_id', $alertId)->value('resuelta_at'));
        $this->post($this->signedRecordUrl('alerts.replenish', 'alertas', 'alertPublicId', $alertPublicId))
            ->assertUnprocessable();
        $this->patch($this->signedRecordUrl('alerts.assign', 'alertas', 'alertPublicId', $alertPublicId), [
            'responsable_rut' => Auth::id(),
        ])->assertForbidden();
        $this->patch($this->signedRecordUrl('alerts.acknowledge', 'alertas', 'alertPublicId', $alertPublicId))
            ->assertForbidden();
        $this->post($this->signedRecordUrl('alerts.follow', 'alertas', 'alertPublicId', $alertPublicId), [
            'observacion' => 'Seguimiento no permitido',
        ])->assertForbidden();

        $reason = "Retiro de medicamento vencido: lote {$lotNumber} (alerta #{$alertId}).";

        $this->get($this->signedRecordUrl('alerts.show', 'alertas', 'alertPublicId', $alertPublicId))
            ->assertOk()
            ->assertSee('Solicitar retiro por vencimiento')
            ->assertSee('El retiro se registra mediante una solicitud de salida')
            ->assertSee('Realizar solicitud')
            ->assertSee('href="'.route('inventory.adjust.form').'"', false)
            ->assertSee('Consultar lote en Inventario')
            ->assertSee('/productos/'.$productPublicId.'/existencias', false)
            ->assertSee('Volver al mapa operativo')
            ->assertDontSee('Asignar responsable')
            ->assertDontSee('Asignar / reasignar')
            ->assertDontSee('Reconocer')
            ->assertDontSee('Registrar seguimiento');
        $withdrawalResponse = $this->get($this->signedRecordUrl(
            'alerts.expiry-withdrawal',
            'alertas',
            'alertPublicId',
            $alertPublicId
        ))->assertRedirectContains(route('inventory.adjust.form', [], false));
        $this->get((string) $withdrawalResponse->headers->get('Location'))
            ->assertOk()
            ->assertSee('value="SALIDA" selected', false)
            ->assertSee('value="6', false)
            ->assertSee($reason);
        $this->get(route('inventory.adjust.form'))->assertOk();

        $this->post(route('inventory.adjust'), [
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_ajuste' => 'SALIDA',
            'cantidad' => 6,
            'motivo' => $reason,
        ])->assertRedirect(route('inventory.adjustments.index'));

        $requestId = (int) DB::table('solicitudes_ajuste_inventario')
            ->orderByDesc('solicitud_ajuste_id')
            ->value('solicitud_ajuste_id');
        $this->assertDatabaseHas('solicitudes_ajuste_inventario', [
            'solicitud_ajuste_id' => $requestId,
            'tipo_ajuste' => 'SALIDA',
        ]);
        $this->assertSame('PENDIENTE', DB::table('solicitudes_ajuste_grupos')
            ->where('grupo_ajuste_id', DB::table('solicitudes_ajuste_inventario')
                ->where('solicitud_ajuste_id', $requestId)
                ->value('grupo_ajuste_id'))
            ->value('estado'));
        $this->assertSame(6.0, (float) DB::table('inventario')->where('lote_id', $lotId)->value('cantidad'));

        $qfRut = '104777777';
        $this->insertCanonicalIdentity($qfRut, 'QF', 'Retiro', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $qfRut,
            'persona_id' => DB::table('personas')->where('rut', $qfRut)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $qfRut,
            'rol_id' => DB::table('roles')
                ->where('sede_id', $siteId)
                ->where('nombre', 'Químico Farmacéutico')
                ->value('rol_id'),
        ]);

        $requestPublicId = (string) DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $requestId)
            ->value('public_id');
        $this->actingAs(Usuario::where('rut', $qfRut)->firstOrFail())
            ->patch($this->signedRecordUrl(
                'inventory.adjustments.resolve',
                'ajustes',
                'adjustmentPublicId',
                $requestPublicId
            ), ['decision' => 'APROBAR'])
            ->assertRedirect(route('inventory.adjustments.index'));

        $this->assertSame(0.0, (float) DB::table('inventario')->where('lote_id', $lotId)->value('cantidad'));
        $this->assertNotNull(DB::table('alertas')->where('alerta_id', $alertId)->value('resuelta_at'));
    }

    public function test_critical_alerts_are_deduplicated_resolved_and_reopened_with_history(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $service = app(StockAlertService::class);
        $lotIds = $this->setProductLocationStock($productId, $locationId, 10, [
            ['ALERT-LOW', 5, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $legacyAlertId = DB::table('alertas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'lote_id' => $lotIds[0],
            'ubicacion_id' => $locationId,
            'nivel_actual' => 5,
            'mensaje' => 'Alerta anterior asociada a un lote',
            'atendida' => false,
        ]);

        $service->refreshConfiguredStockAlerts();
        $service->refreshConfiguredStockAlerts();
        $this->assertDatabaseHas('alertas', [
            'alerta_id' => $legacyAlertId,
            'producto_id' => $productId,
            'lote_id' => null,
            'ubicacion_id' => $locationId,
            'resuelta_at' => null,
        ]);
        $this->assertSame(1, DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->whereNull('resuelta_at')
            ->count());
        $alertId = DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->whereNull('resuelta_at')
            ->value('alerta_id');
        $attendedAt = now()->subMinute();
        DB::table('alertas')->where('alerta_id', $alertId)->update([
            'atendida' => true,
            'atendida_por_rut' => auth()->id(),
            'atendida_at' => $attendedAt,
        ]);

        $this->setProductLocationStock($productId, $locationId, 10, [
            ['ALERT-RECOVERED', 15, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $service->refreshConfiguredStockAlerts();
        $this->assertSame(0, DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->whereNull('resuelta_at')
            ->count());
        $this->assertDatabaseHas('alertas', [
            'alerta_id' => $alertId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'atendida' => true,
            'atendida_por_rut' => auth()->id(),
        ]);
        $this->assertSame(
            $attendedAt->toDateTimeString(),
            DB::table('alertas')->where('alerta_id', $alertId)->value('atendida_at')
        );
        $this->assertNotNull(DB::table('alertas')->where('alerta_id', $alertId)->value('resuelta_at'));

        $this->setProductLocationStock($productId, $locationId, 10, [
            ['ALERT-RETURNED', 4, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $service->refreshConfiguredStockAlerts();
        $this->assertSame(1, DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->whereNull('resuelta_at')
            ->count());
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'atendida' => false,
            'resuelta_at' => null,
        ]);
        $this->assertSame(2, DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->where('producto_id', $productId)
            ->where('ubicacion_id', $locationId)
            ->count());
    }

    public function test_stock_alert_notifies_user_and_redirects_to_manual_replenishment_flow(): void
    {
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $productId = DB::table('productos')->insertGetId([
            'sede_id' => $siteId,
            'numero_serie' => 'MED-ALERTA-REPO',
            'nombre' => 'Medicamento para alerta de reposición',
            'descripcion' => 'Producto de prueba del flujo de alertas.',
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'activo' => true,
        ]);
        DB::table('stock_minimos_ubicacion')->insert([
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'stock_minimo' => 30,
        ]);
        $alertPublicId = (string) Str::uuid();
        $alertId = DB::table('alertas')->insertGetId([
            'public_id' => $alertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'nivel_actual' => 0,
            'mensaje' => 'Stock crítico para prueba de reposición',
            'atendida' => false,
        ]);
        $otherLocationId = DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('ubicacion_id', '!=', $locationId)
            ->value('ubicacion_id');
        $this->assertNotNull($otherLocationId);
        $otherLocationRequestId = DB::table('solicitudes_reposicion')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'estado' => 'SOLICITADA',
            'origen_solicitud' => 'MANUAL',
            'usuario_rut' => Auth::id(),
            'sede_id' => $siteId,
            'prioridad' => 'NORMAL',
            'motivo' => 'Solicitud abierta en otra ubicación.',
        ]);
        DB::table('solicitud_reposicion_detalle')->insert([
            'solicitud_id' => $otherLocationRequestId,
            'producto_id' => $productId,
            'cantidad_solicitada' => 1,
            'cantidad_aprobada' => 0,
            'stock_actual' => 0,
            'stock_minimo' => 0,
            'ubicacion_destino_id' => $otherLocationId,
        ]);

        $requestCountBefore = DB::table('solicitudes_reposicion')->count();

        $this->from(route('alerts.map'))
            ->post($this->signedRecordUrl('alerts.replenish', 'alertas', 'alertPublicId', $alertPublicId))
            ->assertRedirect(route('supplies.requests.index', [
                'buscar_solicitud' => 'Medicamento para alerta de reposición',
            ]));

        $this->assertSame($requestCountBefore, DB::table('solicitudes_reposicion')->count());
        $this->assertDatabaseMissing('solicitud_reposicion_detalle', [
            'producto_id' => $productId,
            'ubicacion_destino_id' => $locationId,
        ]);
        $this->assertDatabaseHas('alertas', [
            'alerta_id' => $alertId,
            'atendida' => false,
            'atendida_por_rut' => null,
        ]);
    }

    public function test_replenishment_request_is_saved_with_its_product_lines(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');

        $this->get(route('supplies.requests.create'))
            ->assertOk()
            ->assertSee('data-product-search-input', false)
            ->assertSee('name="detalles[0][producto_id]"', false)
            ->assertSee('data-name="producto_id"', false)
            ->assertSee('Buscar por nombre o código')
            ->assertSee('Registra la cantidad en la unidad base del producto')
            ->assertSee('data-product-search-url="'.route('supplies.requests.products.search').'"', false);

        $this->post(route('supplies.requests.store'), [
            'motivo' => 'Reposición por bajo stock.',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_solicitada' => 100,
            ]],
        ])->assertRedirect(route('supplies.requests.index'));

        $requestId = DB::table('solicitudes_reposicion')->value('solicitud_id');
        $this->assertDatabaseHas('solicitudes_reposicion', [
            'solicitud_id' => $requestId,
            'estado' => 'SOLICITADA',
            'origen_solicitud' => 'MANUAL',
        ]);
        $this->assertDatabaseHas('solicitud_reposicion_detalle', [
            'solicitud_id' => $requestId,
            'producto_id' => $productId,
            'cantidad_solicitada' => 100,
        ]);
        $this->get(route('supplies.requests.index'))
            ->assertOk()
            ->assertSee('Manual');
    }

    public function test_replenishment_form_restores_product_lines_after_validation_fails(): void
    {
        $form = route('supplies.requests.create');
        $products = DB::table('productos')->where('activo', true)->orderBy('producto_id')->limit(2)->get(['producto_id', 'nombre']);
        $locationId = DB::table('ubicaciones')->where('sede_id', session('active_sede_id'))->value('ubicacion_id');

        $details = [
            0 => ['producto_id' => $products[0]->producto_id, 'cantidad_solicitada' => 7, 'cantidad_objetivo' => 15, 'ubicacion_destino_id' => $locationId],
            3 => ['producto_id' => $products[1]->producto_id, 'cantidad_solicitada' => 0, 'vida_util_minima_dias' => 60],
        ];

        $this->from($form)->post(route('supplies.requests.store'), ['motivo' => 'Reposición de prueba', 'detalles' => $details])
            ->assertRedirect($form)
            ->assertSessionHasErrors('detalles.3.cantidad_solicitada');
        $this->assertDatabaseMissing('solicitudes_reposicion', ['motivo' => 'Reposición de prueba']);

        $this->get($form)->assertOk()
            ->assertSee('data-next-index="4"', false)
            ->assertSee('value="'.e($products[0]->nombre).'"', false)
            ->assertSee('value="'.e($products[1]->nombre).'"', false)
            ->assertSee('name="detalles[3][cantidad_solicitada]"', false)
            ->assertSee('name="detalles[3][vida_util_minima_dias]"', false)
            ->assertSee('value="60"', false)
            ->assertSee('Enviar para autorización');

        $details[3]['cantidad_solicitada'] = 3;
        $this->post(route('supplies.requests.store'), ['motivo' => 'Reposición de prueba', 'detalles' => $details])
            ->assertRedirect(route('supplies.requests.index'));
        $this->assertDatabaseHas('solicitudes_reposicion', ['motivo' => 'Reposición de prueba', 'estado' => 'SOLICITADA']);
    }

    public function test_replenishment_product_search_shows_stock_by_location(): void
    {
        $this->getJson(route('supplies.requests.products.search', ['q' => 'Paracetamol']))
            ->assertOk()
            ->assertJsonPath('0.nombre', 'Paracetamol 500 mg')
            ->assertJsonPath('0.ubicaciones.0.nombre', 'Bodega Central')
            ->assertJsonPath('0.ubicaciones.0.cantidad', 1200)
            ->assertJsonPath('0.ubicaciones.1.nombre', 'Vitrina Farmacia')
            ->assertJsonPath('0.ubicaciones.1.cantidad', 180);
    }

    public function test_replenishment_request_explains_duplicate_products(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $requestCount = DB::table('solicitudes_reposicion')->count();

        $this->from(route('supplies.requests.create'))
            ->post(route('supplies.requests.store'), [
                'motivo' => 'Prueba de productos repetidos.',
                'detalles' => [
                    ['producto_id' => $productId, 'cantidad_solicitada' => 100],
                    ['producto_id' => $productId, 'cantidad_solicitada' => 50],
                ],
            ])
            ->assertRedirect(route('supplies.requests.create'))
            ->assertSessionHasErrors([
                'detalles' => 'Cada producto debe aparecer una sola vez por solicitud. Elimina la línea repetida y suma su cantidad en una sola línea.',
            ]);

        $this->assertSame($requestCount, DB::table('solicitudes_reposicion')->count());
    }

    public function test_inventory_alert_can_be_acknowledged(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $lotId = DB::table('lotes')->where('producto_id', $productId)->value('lote_id');
        $alertPublicId = (string) Str::uuid();
        $alertId = DB::table('alertas')->insertGetId([
            'public_id' => $alertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'mensaje' => 'Prueba de atención',
            'atendida' => false,
        ]);

        $this->patch($this->signedRecordUrl('alerts.acknowledge', 'alertas', 'alertPublicId', $alertPublicId))
            ->assertRedirectContains('/alertas/'.$alertPublicId);

        $this->assertDatabaseHas('alertas', [
            'alerta_id' => $alertId,
            'reconocida_por_rut' => auth()->id(),
        ]);
        $auditCount = DB::table('auditoria')->where('accion', 'RECONOCIMIENTO_ALERTA')->where('registro_id', $alertId)->count();
        $this->patch($this->signedRecordUrl('alerts.acknowledge', 'alertas', 'alertPublicId', $alertPublicId))
            ->assertRedirectContains('/alertas/'.$alertPublicId);
        $this->assertSame(
            $auditCount,
            DB::table('auditoria')->where('accion', 'RECONOCIMIENTO_ALERTA')->where('registro_id', $alertId)->count()
        );
    }

    // Verifica que el mapa solo muestre alertas activas y que el historial incluya sus acciones.
    public function test_alert_map_separates_active_alerts_from_action_history(): void
    {
        $product = DB::table('productos')->where('numero_serie', 'MED-002')->firstOrFail();
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $expiryProductId = DB::table('productos')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'numero_serie' => 'ALERT-EXPIRY-TEST',
            'nombre' => 'Producto vencimiento',
            'categoria_id' => DB::table('categorias_producto')->where('sede_id', $siteId)->value('categoria_id'),
            'unidad_base_inventario_id' => DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id'),
            'activo' => true,
        ]);
        $expiryLotId = DB::table('lotes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'producto_id' => $expiryProductId,
            'numero_lote' => 'ALERT-EXPIRY-LOT',
            'fecha_vencimiento' => today()->addDays(2)->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $expiryLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);
        $activeAlertPublicId = (string) Str::uuid();
        $activeAlertId = DB::table('alertas')->insertGetId([
            'public_id' => $activeAlertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'producto_id' => $product->producto_id,
            'ubicacion_id' => $locationId,
            'mensaje' => 'Alerta activa de prueba',
            'fecha_generacion' => now(),
            'atendida' => false,
        ]);
        DB::table('alertas')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'mensaje' => 'Alerta resuelta que no debe estar en el mapa',
            'fecha_generacion' => now(),
            'atendida' => true,
            'resuelta_at' => now(),
            'estado' => 'RESUELTA',
        ]);
        DB::table('historial_alertas')->insert([
            'alerta_id' => $activeAlertId,
            'usuario_rut' => Auth::id(),
            'tipo_evento' => 'SEGUIMIENTO',
            'estado_anterior' => 'ACTIVA',
            'estado_nuevo' => 'EN_SEGUIMIENTO',
            'descripcion' => 'Seguimiento de prueba con responsable y hora.',
            'created_at' => now(),
        ]);
        app(StockAlertService::class)->refreshExpiringAlerts();

        $this->get(route('alerts.map'))
            ->assertOk()
            ->assertSee('Mapa operativo')
            ->assertSee('Producto vencimiento')
            ->assertSee('VENCIMIENTO · Lote ALERT-EXPIRY-LOT')
            ->assertSee('Ingresar')
            ->assertSee('Alerta activa de prueba')
            ->assertSee('<h3>'.$product->nombre.'</h3>', false)
            ->assertSee(DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('nombre'))
            ->assertSee('/alertas/'.$activeAlertPublicId, false)
            ->assertDontSee('Producto sin identificación')
            ->assertDontSee('Sin ubicación')
            ->assertDontSee('Alerta resuelta que no debe estar en el mapa')
            ->assertDontSee('alert-section-grid', false)
            ->assertDontSee('Seguimiento de prueba con responsable y hora.')
            ->assertSee('href="'.route('alerts.history').'"', false);

        $this->get($this->signedRecordUrl('alerts.show', 'alertas', 'alertPublicId', $activeAlertPublicId))
            ->assertOk()
            ->assertSee($product->nombre)
            ->assertSee('Asignar / reasignar')
            ->assertSee('Reconocer')
            ->assertSee('Registrar seguimiento')
            ->assertSee('Volver al mapa operativo');

        $this->get(route('alerts.history'))
            ->assertOk()
            ->assertSee('Seguimiento de prueba con responsable y hora.')
            ->assertSee('FECHA Y HORA')
            ->assertDontSee('alert-section-grid', false)
            ->assertDontSee('Alerta activa de prueba');
    }

    public function test_technicians_only_see_their_assigned_alerts(): void
    {
        $technicianRut = auth()->id();
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $technicianRoleId = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        $otherUserRut = DB::table('usuarios')->where('rut', '!=', $technicianRut)->value('rut');
        DB::table('usuarios')->where('rut', $technicianRut)->update(['sede_id' => $siteId]);
        DB::table('usuario_rol')->where('usuario_rut', $technicianRut)->update(['rol_id' => $technicianRoleId]);
        $this->actingAs(Usuario::where('rut', $technicianRut)->firstOrFail());

        $assignedAlertPublicId = (string) Str::uuid();
        $assignedAlertId = DB::table('alertas')->insertGetId([
            'public_id' => $assignedAlertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'responsable_rut' => $technicianRut,
            'mensaje' => 'Alerta asignada solo al técnico',
            'fecha_generacion' => now(),
            'atendida' => false,
        ]);
        $otherAlertPublicId = (string) Str::uuid();
        $otherAlertId = DB::table('alertas')->insertGetId([
            'public_id' => $otherAlertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'responsable_rut' => $otherUserRut,
            'mensaje' => 'Alerta asignada a otra persona',
            'fecha_generacion' => now(),
            'atendida' => false,
        ]);

        $this->get(route('alerts.index'))
            ->assertRedirect(route('alerts.map'));
        $this->get(route('alerts.map'))
            ->assertOk()
            ->assertSee('Mis alertas asignadas')
            ->assertSee('Alerta asignada solo al técnico')
            ->assertDontSee('Historial de Alertas')
            ->assertDontSee('Alerta asignada a otra persona');
        $this->get(route('alerts.history'))
            ->assertForbidden();
        $this->get($this->signedRecordUrl('alerts.show', 'alertas', 'alertPublicId', $assignedAlertPublicId))
            ->assertOk();
        $this->get($this->signedRecordUrl('alerts.show', 'alertas', 'alertPublicId', $otherAlertPublicId))
            ->assertForbidden();
    }

    // Verifica que el historial distinga al ejecutor, al responsable designado y al actual.
    public function test_alert_history_identifies_who_assigned_the_responsible_person(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $responsibleRut = '188888883';
        $this->insertCanonicalIdentity($responsibleRut, 'Responsable', 'Alerta', 'Prueba');
        DB::table('usuarios')->insert([
            'rut' => $responsibleRut,
            'persona_id' => DB::table('personas')->where('rut', $responsibleRut)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('Alert-responsible-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $responsibleRut,
            'rol_id' => DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Técnico Farmacéutico')->value('rol_id'),
        ]);
        $responsible = DB::table('usuarios')
            ->join('personas', 'personas.persona_id', '=', 'usuarios.persona_id')
            ->where('usuarios.rut', $responsibleRut)
            ->first([
                'usuarios.rut',
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
            ]);
        $alertPublicId = (string) Str::uuid();
        $alertId = DB::table('alertas')->insertGetId([
            'public_id' => $alertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'mensaje' => 'Alerta para validar reasignación en el historial.',
            'fecha_generacion' => now(),
            'atendida' => false,
        ]);

        $this->patch($this->signedRecordUrl('alerts.assign', 'alertas', 'alertPublicId', $alertPublicId), [
            'responsable_rut' => $responsible->rut,
        ])->assertRedirectContains('/alertas/'.$alertPublicId);

        $historyEvent = DB::table('historial_alertas')->where('alerta_id', $alertId)->first();
        $this->assertSame((string) Auth::id(), $historyEvent->usuario_rut);
        $this->assertNull($historyEvent->responsable_anterior_rut);
        $this->assertSame($responsible->rut, $historyEvent->responsable_nuevo_rut);
        $this->assertDatabaseHas('notificaciones', [
            'usuario_rut' => $responsible->rut,
            'tipo' => 'ALERTA_ASIGNADA',
            'titulo' => 'Alerta asignada',
            'accion_url' => route('alerts.show', $alertPublicId, false),
        ]);

        $actor = DB::table('usuarios')
            ->join('personas', 'personas.persona_id', '=', 'usuarios.persona_id')
            ->where('usuarios.rut', Auth::id())
            ->first([
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
            ]);
        $actorName = trim(implode(' ', array_filter([$actor->nombre, $actor->apellidoPaterno, $actor->apellidoMaterno])));
        $responsibleName = trim(implode(' ', array_filter([$responsible->nombre, $responsible->apellidoPaterno, $responsible->apellidoMaterno])));

        $this->get(route('alerts.history'))
            ->assertOk()
            ->assertSee('Asignación / reasignación')
            ->assertSee('Responsable anterior')
            ->assertSee('Designado a')
            ->assertSee('RESPONSABLE ACTUAL')
            ->assertSee($actorName)
            ->assertSee($responsibleName);
    }

    public function test_notification_menu_counts_notifications_and_scopes_read_actions_to_the_recipient(): void
    {
        $otherUserRut = '98765431';
        $this->insertCanonicalIdentity($otherUserRut, 'Usuario', 'Sin', 'Acceso');
        DB::table('usuarios')->insert([
            'rut' => $otherUserRut,
            'persona_id' => DB::table('personas')->where('rut', $otherUserRut)->value('persona_id'),
            'password_hash' => Hash::make('PruebaSegura123!'),
            'activo' => true,
        ]);

        $notificationPublicId = (string) Str::uuid();
        $notificationId = DB::table('notificaciones')->insertGetId([
            'public_id' => $notificationPublicId,
            'usuario_rut' => Auth::id(),
            'tipo' => 'ALERTA_ASIGNADA',
            'titulo' => 'Alerta asignada',
            'mensaje' => 'Se te asignó el seguimiento de una alerta.',
            'accion_texto' => 'Revisar alerta',
            'accion_url' => route('alerts.index', [], false),
            'created_at' => now(),
        ]);
        $otherNotificationPublicId = (string) Str::uuid();
        $otherNotificationId = DB::table('notificaciones')->insertGetId([
            'public_id' => $otherNotificationPublicId,
            'usuario_rut' => $otherUserRut,
            'tipo' => 'ALERTA_ASIGNADA',
            'titulo' => 'Notificación privada',
            'mensaje' => 'Solo visible para su destinatario.',
            'accion_texto' => 'Revisar alerta',
            'accion_url' => route('alerts.index', [], false),
            'created_at' => now(),
        ]);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Todas <span>1</span>', false)
            ->assertSee('No leídas <span>1</span>', false)
            ->assertSee('notification-badge" aria-hidden="true">1', false)
            ->assertSee('Alerta asignada');

        $this->get($this->signedRecordUrl('notifications.open', 'notificaciones', 'notificationPublicId', $notificationPublicId))
            ->assertRedirect(route('alerts.index', [], false));
        $this->assertNotNull(DB::table('notificaciones')->where('notificacion_id', $notificationId)->value('leida_at'));

        $this->get($this->signedRecordUrl('notifications.open', 'notificaciones', 'notificationPublicId', $otherNotificationPublicId))->assertForbidden();
        $this->assertNull(DB::table('notificaciones')->where('notificacion_id', $otherNotificationId)->value('leida_at'));

        $unreadId = DB::table('notificaciones')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'usuario_rut' => Auth::id(),
            'tipo' => 'ALERTA_RESUELTA',
            'titulo' => 'Alerta resuelta',
            'mensaje' => 'La alerta se cerró automáticamente.',
            'accion_texto' => 'Consultar alerta',
            'accion_url' => route('alerts.index', [], false),
            'created_at' => now(),
        ]);

        $this->post(route('notifications.read-all'))->assertRedirect();
        $this->assertNotNull(DB::table('notificaciones')->where('notificacion_id', $unreadId)->value('leida_at'));
        $this->assertNull(DB::table('notificaciones')->where('notificacion_id', $otherNotificationId)->value('leida_at'));
    }

    public function test_replenishment_request_notifies_the_responsible_for_the_critical_alert(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        DB::table('alertas')->insert([
            'sede_id' => $siteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'responsable_rut' => Auth::id(),
            'estado' => 'ACTIVA',
            'nivel_actual' => 0,
            'mensaje' => 'Stock crítico para notificación.',
            'atendida' => false,
        ]);
        $otherSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede alertas aisladas',
            'activa' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $otherLocationId = DB::table('ubicaciones')->insertGetId([
            'sede_id' => $otherSiteId,
            'nombre' => 'Bodega alertas aisladas',
            'tipo' => 'BODEGA',
        ]);
        $otherUserRut = '999999998';
        $this->insertCanonicalIdentity($otherUserRut, 'Usuario', 'Otra', 'Sede');
        DB::table('usuarios')->insert([
            'rut' => $otherUserRut,
            'persona_id' => DB::table('personas')->where('rut', $otherUserRut)->value('persona_id'),
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        DB::table('alertas')->insert([
            'sede_id' => $otherSiteId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'ubicacion_id' => $otherLocationId,
            'responsable_rut' => $otherUserRut,
            'estado' => 'ACTIVA',
            'nivel_actual' => 0,
            'mensaje' => 'Alerta de otra sede que no debe recibir detalles de esta solicitud.',
            'atendida' => false,
        ]);
        $otherSiteNotificationCount = DB::table('notificaciones')
            ->where('usuario_rut', $otherUserRut)
            ->where('tipo', 'REPOSICION_PENDIENTE')
            ->count();

        $this->post(route('supplies.requests.store'), [
            'motivo' => 'Reposición para notificación.',
            'detalles' => [['producto_id' => $productId, 'cantidad_solicitada' => 300]],
        ])->assertRedirect(route('supplies.requests.index'));

        $requestId = (int) DB::table('solicitudes_reposicion')->orderByDesc('solicitud_id')->value('solicitud_id');
        $requestCode = 'RE-'.now()->format('Y').'-'.str_pad((string) $requestId, 3, '0', STR_PAD_LEFT);
        $notification = DB::table('notificaciones')
            ->where('usuario_rut', Auth::id())
            ->where('tipo', 'REPOSICION_PENDIENTE')
            ->first();

        $this->assertNotNull($notification);
        $this->assertStringContainsString($requestCode, $notification->mensaje);
        $this->assertStringContainsString('300 unidades', $notification->mensaje);
        $this->assertSame(
            route('supplies.requests.index', ['buscar_solicitud' => (string) $requestId], false),
            $notification->accion_url
        );
        $this->assertSame(
            $otherSiteNotificationCount,
            DB::table('notificaciones')
                ->where('usuario_rut', $otherUserRut)
                ->where('tipo', 'REPOSICION_PENDIENTE')
                ->count()
        );
    }

    public function test_resolving_an_expiry_alert_notifies_its_assigned_responsible(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $lotId = DB::table('lotes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'producto_id' => $productId,
            'numero_lote' => 'NOTIFICATION-EXPIRY',
            'fecha_vencimiento' => now()->addDays(60)->toDateString(),
        ]);
        $alertPublicId = (string) Str::uuid();
        $alertId = DB::table('alertas')->insertGetId([
            'public_id' => $alertPublicId,
            'sede_id' => $siteId,
            'tipo_alerta' => 'VENCIMIENTO',
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'responsable_rut' => Auth::id(),
            'estado' => 'ACTIVA',
            'mensaje' => 'Alerta de vencimiento para prueba.',
            'atendida' => false,
        ]);

        app(StockAlertService::class)->refreshExpiringAlerts();

        $this->assertNotNull(DB::table('alertas')->where('alerta_id', $alertId)->value('resuelta_at'));
        $this->assertDatabaseHas('notificaciones', [
            'usuario_rut' => Auth::id(),
            'tipo' => 'ALERTA_RESUELTA',
            'titulo' => 'Alerta resuelta',
            'accion_url' => '/alertas/'.$alertPublicId,
        ]);
    }

    public function test_alert_list_filters_and_paginates_beyond_the_old_result_cap(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        foreach (array_chunk(range(1, 210), 100) as $batch) {
            DB::table('alertas')->insert(array_map(fn ($index) => [
                'public_id' => (string) Str::uuid(),
                'sede_id' => $siteId,
                'tipo_alerta' => 'DESCUADRE_CONTROLADO',
                'mensaje' => 'alert-page-'.str_pad((string) $index, 3, '0', STR_PAD_LEFT),
                'atendida' => false,
            ], $batch));
        }

        $this->getFollowingPaginationRedirects(route('alerts.map', [
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'estado' => 'pendientes',
            'page' => 11,
        ]))
            ->assertOk()
            ->assertSee('210 alertas')
            ->assertSee('alert-page-001')
            ->assertDontSee('alert-page-210')
            ->assertSee('aria-label="Paginación de registros"', false)
            ->assertSee('Página 11 de 11');
    }

    public function test_alert_map_can_filter_by_product_or_lot_priority_type_location_and_alert_date(): void
    {
        $product = DB::table('productos')->where('numero_serie', 'MED-002')->first();
        $lot = DB::table('lotes')->where('producto_id', $product->producto_id)->first();
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $siteId = (int) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        $otherLocationId = DB::table('ubicaciones')->where('ubicacion_id', '<>', $locationId)->value('ubicacion_id');
        $alertDate = now()->subDay()->toDateString();
        $marker = 'alert-filter-target-'.uniqid();

        DB::table('alertas')->insert([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'producto_id' => $product->producto_id,
            'lote_id' => $lot->lote_id,
            'ubicacion_id' => $locationId,
            'mensaje' => $marker,
            'fecha_generacion' => $alertDate.' 12:00:00',
            'atendida' => false,
        ]);

        $filters = [
            'prioridad' => 'CONCILIACION',
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'ubicacion_id' => $locationId,
            'fecha_desde' => $alertDate,
            'fecha_hasta' => $alertDate,
        ];

        $this->get(route('alerts.map', ['buscar_alerta' => $product->nombre, ...$filters]))
            ->assertOk()
            ->assertSee($marker);
        $this->get(route('alerts.map', ['buscar_alerta' => $lot->numero_lote, ...$filters]))
            ->assertOk()
            ->assertSee($marker);

        foreach ([
            ['buscar_alerta' => 'no-matching-product-or-lot'],
            ['prioridad' => 'CRITICA'],
            ['tipo_alerta' => 'VENCIMIENTO'],
            ['ubicacion_id' => $otherLocationId],
            ['fecha_desde' => now()->addDay()->toDateString(), 'fecha_hasta' => now()->addDay()->toDateString()],
        ] as $overrides) {
            $this->get(route('alerts.map', array_merge($filters, $overrides)))
                ->assertOk()
                ->assertDontSee($marker);
        }

        $this->get(route('alerts.map'))
            ->assertSee('name="buscar_alerta"', false)
            ->assertSee('name="prioridad"', false)
            ->assertSee('name="tipo_alerta"', false)
            ->assertSee('name="ubicacion_id"', false)
            ->assertSee('name="fecha_desde"', false)
            ->assertSee('name="fecha_hasta"', false);
    }

    public function test_administrator_can_export_inventory_report_as_excel(): void
    {
        $this->get(route('reports.export'))->assertDownload('reporte-movimientos-inventario.xlsx');
    }

    public function test_report_titles_and_descriptions_match_the_report_contents(): void
    {
        foreach ([
            'reports.deliveries' => ['Entregas y dispensaciones confirmadas', 'paciente, producto, lote, cantidad, fecha y responsable'],
            'reports.stock' => ['Resumen de existencias por categoría', 'productos con y sin existencias agrupados por categoría'],
            'reports.movements' => ['Historial de movimientos de inventario', 'Recepciones, salidas, traspasos y ajustes registrados'],
            'reports.kardex' => ['Kardex de movimientos de inventario', 'saldo inicial verificable'],
            'reports.controlled' => ['Libro de movimientos de medicamentos controlados', 'cantidades, responsables, autorizaciones y firmas'],
        ] as $route => [$title, $description]) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee($title)
                ->assertSee($description);
        }

        foreach ([
            'reports.deliveries' => ['Buscar entrega', 'Sede', 'Desde', 'Hasta'],
            'reports.stock' => ['Buscar categoría', 'Estado del producto', 'Disponibilidad'],
            'reports.movements' => ['Buscar movimiento', 'Tipo de movimiento', 'Desde', 'Hasta'],
            'reports.kardex' => ['Referencia o detalle', 'Producto', 'Lote', 'Tipo de movimiento'],
            'reports.controlled' => ['Buscar producto', 'Buscar lote', 'Desde', 'Hasta'],
        ] as $route => $filters) {
            $this->get(route($route))
                ->assertOk()
                ->assertSee('class="form-grid report-filter-form', false)
                ->assertSeeInOrder($filters);
        }

        $this->get(route('alerts.history'))
            ->assertOk()
            ->assertSee('class="form-grid report-filter-form', false)
            ->assertSeeInOrder([
                'Buscar en el historial',
                'Fecha',
                'Producto',
                'Lote',
                'Realizada por',
                'Tipo de alerta',
                'Tipo de acción',
            ]);
    }

    public function test_report_exports_cover_deliveries_stock_controlled_movements_and_expiring_lots(): void
    {
        $pharmacistRoleId = DB::table('roles')->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', '12345674')->update(['rol_id' => $pharmacistRoleId]);
        $this->actingAs(Usuario::query()->findOrFail('12345674'));

        foreach ([
            'entregas' => [
                'reporte-entregas-dispensaciones.xlsx',
                ['Fecha y hora', 'Folio de entrega', 'Paciente', 'Producto', 'Código de producto', 'Lote', 'Cantidad', 'Unidad', 'Responsable'],
            ],
            'existencias' => [
                'reporte-existencias-por-lote.xlsx',
                ['Producto', 'Código de producto', 'Categoría', 'Lote', 'Fecha de vencimiento', 'Estado del lote', 'Ubicación', 'Cantidad disponible', 'Unidad', 'Stock mínimo'],
            ],
            'controlados' => [
                'reporte-medicamentos-controlados.xlsx',
                ['Fecha y hora', 'Producto', 'Código de producto', 'Lote', 'Tipo de movimiento', 'Cantidad', 'Unidad', 'Responsable', 'Autoriza', 'Acta firmada', 'Observación'],
            ],
            'vencimientos' => [
                'reporte-lotes-vencidos-y-proximos.xlsx',
                ['Estado del lote', 'Producto', 'Código de producto', 'Lote', 'Fecha de vencimiento', 'Ubicación', 'Cantidad disponible', 'Unidad'],
            ],
        ] as $type => [$filename, $headers]) {
            $response = $this->get(route('reports.export', ['tipo' => $type]));
            $response->assertDownload($filename);
            $content = $response->streamedContent();
            $rows = $this->readXlsxRows($content);
            $this->assertSame($headers, $rows[0]);
            $this->assertInstitutionalSpreadsheetStyle($content);
        }

        $this->get(route('reports.controlled'))
            ->assertOk()
            ->assertSee('Descargar Excel')
            ->assertDontSee('Imprimir / PDF')
            ->assertSee('for="buscar-producto-controlado"', false)
            ->assertSee('for="buscar-lote-controlado"', false);
        $this->get(route('reports.movements'))
            ->assertOk()
            ->assertSee('Descargar Excel')
            ->assertDontSee('Imprimir / PDF');
    }

    public function test_delivery_report_date_range_includes_the_entire_end_date(): void
    {
        $date = now()->addDays(2)->toDateString();
        $nextDate = now()->addDays(3)->toDateString();
        $patientRut = DB::table('pacientes')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = DB::table('lotes')->where('producto_id', $productId)->value('lote_id');

        foreach ([$date.' 23:59:59', $nextDate.' 00:00:00'] as $deliveryDate) {
            $deliveryId = DB::table('entregas')->insertGetId([
                'sede_id' => session('active_sede_id'),
                'paciente_rut' => $patientRut,
                'usuario_rut' => auth()->id(),
                'fecha_hora' => $deliveryDate,
                'estado' => 'CONFIRMADA',
            ],
            );
            DB::table('entrega_detalle')->insert([
                'entrega_id' => $deliveryId,
                'lote_id' => $lotId,
                'cantidad' => 1,
            ]);
        }

        $this->getJson('/api/v1/reports/deliveries?desde='.$date.'&hasta='.$date)
            ->assertOk()
            ->assertJsonPath('data.deliveries.total', 1);
    }

    public function test_delivery_report_defaults_to_all_records_and_orders_search_before_dates(): void
    {
        $patientRut = DB::table('pacientes')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = DB::table('lotes')->where('producto_id', $productId)->value('lote_id');
        $deliveryIds = [];

        foreach ([now()->subYears(2), now()->addYears(2)] as $date) {
            $deliveryId = DB::table('entregas')->insertGetId([
                'sede_id' => session('active_sede_id'),
                'paciente_rut' => $patientRut,
                'usuario_rut' => auth()->id(),
                'fecha_hora' => $date,
                'estado' => 'CONFIRMADA',
            ]);
            DB::table('entrega_detalle')->insert([
                'entrega_id' => $deliveryId,
                'lote_id' => $lotId,
                'cantidad' => 1,
            ]);
            $deliveryIds[] = $deliveryId;
        }

        $this->get(route('reports.deliveries'))
            ->assertOk()
            ->assertDontSee('Filtrar período')
            ->assertDontSee('Imprimir / PDF')
            ->assertSee('Descargar Excel')
            ->assertSeeInOrder([
                'id="entregas-dispensaciones"',
                'for="buscar-entrega"',
                'for="sede-entrega"',
                'for="desde"',
                'for="hasta"',
            ], false)
            ->assertSee('2 líneas confirmadas')
            ->assertViewHas('deliveries', fn ($deliveries) => $deliveries->total() === 2
                && $deliveries->getCollection()->pluck('entrega_id')->all() === $deliveryIds);
    }

    public function test_delivery_excel_export_applies_search_and_date_filters(): void
    {
        $patients = DB::table('pacientes')->orderBy('rut')->limit(3)->get(['rut']);
        $this->assertCount(3, $patients);
        foreach ([
            [$patients[0]->rut, 'Excel Incluido'],
            [$patients[1]->rut, 'Excel Excluido por producto'],
            [$patients[2]->rut, 'Excel Excluido por fecha'],
        ] as [$patientRut, $name]) {
            DB::table('personas')->where('rut', $patientRut)->update([
                'nombres' => $name,
                'apellido_paterno' => 'Paciente',
                'apellido_materno' => 'Filtro',
            ]);
        }

        $productIds = DB::table('productos')
            ->whereIn('numero_serie', ['MED-001', 'MED-002'])
            ->pluck('producto_id', 'numero_serie');
        $lotIds = DB::table('lotes')
            ->whereIn('producto_id', $productIds->values())
            ->pluck('lote_id', 'producto_id');
        $date = now()->subDays(5)->toDateString();
        $outsideDate = now()->subDays(6)->toDateString();
        $deliveries = [
            [$patients[0]->rut, $productIds['MED-001'], $date],
            [$patients[1]->rut, $productIds['MED-002'], $date],
            [$patients[2]->rut, $productIds['MED-001'], $outsideDate],
        ];

        foreach ($deliveries as [$patientRut, $productId, $deliveryDate]) {
            $deliveryId = DB::table('entregas')->insertGetId([
                'sede_id' => session('active_sede_id'),
                'paciente_rut' => $patientRut,
                'usuario_rut' => auth()->id(),
                'fecha_hora' => $deliveryDate.' 12:00:00',
                'estado' => 'CONFIRMADA',
            ]);
            DB::table('entrega_detalle')->insert([
                'entrega_id' => $deliveryId,
                'lote_id' => $lotIds[$productId],
                'cantidad' => 1,
            ]);
        }

        $excel = $this->get(route('reports.export', [
            'tipo' => 'entregas',
            'desde' => $date,
            'hasta' => $date,
            'buscar_entrega' => 'Paracetamol',
        ]))
            ->assertDownload('reporte-entregas-dispensaciones.xlsx')
            ->streamedContent();

        $workbookText = $this->textFromXlsx($excel);
        $this->assertStringContainsString('Excel Incluido', $workbookText);
        $this->assertStringNotContainsString('Excel Excluido por producto', $workbookText);
        $this->assertStringNotContainsString('Excel Excluido por fecha', $workbookText);
    }

    public function test_report_category_stock_can_be_searched_and_filtered_by_availability(): void
    {
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $categoryWithStockId = DB::table('categorias_producto')->insertGetId([
            'nombre' => 'Categoría filtro disponible',
            'descripcion' => 'Prueba con existencias',
        ]);
        $categoryWithoutStockId = DB::table('categorias_producto')->insertGetId([
            'nombre' => 'Categoría filtro agotada',
            'descripcion' => 'Prueba sin existencias',
        ]);
        $productWithStockId = DB::table('productos')->insertGetId([
            'numero_serie' => 'FILTER-STOCK-001',
            'nombre' => 'Producto filtro disponible',
            'categoria_id' => $categoryWithStockId,
            'unidad_base_inventario_id' => $baseUnitId,
            'activo' => true,
        ]);
        DB::table('productos')->insert([
            'numero_serie' => 'FILTER-STOCK-002',
            'nombre' => 'Producto filtro agotado',
            'categoria_id' => $categoryWithoutStockId,
            'unidad_base_inventario_id' => $baseUnitId,
            'activo' => true,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productWithStockId,
            'numero_lote' => 'FILTER-STOCK-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id'),
            'cantidad' => 7,
        ]);

        $this->get(route('reports.stock', [
            'buscar_categoria' => 'filtro disponible',
            'disponibilidad' => 'con_existencias',
        ]))
            ->assertOk()
            ->assertSee('Categoría filtro disponible')
            ->assertSee('1')
            ->assertDontSee('Categoría filtro agotada');

        $this->get(route('reports.stock', [
            'buscar_categoria' => 'filtro agotada',
            'disponibilidad' => 'sin_existencias',
        ]))
            ->assertOk()
            ->assertSee('Categoría filtro agotada')
            ->assertSee('Sin existencias');
    }

    public function test_report_category_stock_can_filter_active_and_inactive_products(): void
    {
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $categoryId = DB::table('categorias_producto')->insertGetId([
            'nombre' => 'Categoría producto inactivo',
        ]);
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'INACTIVE-CATEGORY-001',
            'nombre' => 'Producto categoría inactivo',
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'activo' => false,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'INACTIVE-CATEGORY-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id'),
            'cantidad' => 9,
        ]);

        $this->get(route('reports.stock', [
            'buscar_categoria' => 'producto inactivo',
            'estado_producto' => 'inactivo',
            'disponibilidad' => 'con_existencias',
        ]))
            ->assertOk()
            ->assertSee('Categoría producto inactivo')
            ->assertSee('1');

        $this->get(route('reports.stock', [
            'buscar_categoria' => 'producto inactivo',
            'estado_producto' => 'activo',
            'disponibilidad' => 'con_existencias',
        ]))
            ->assertOk()
            ->assertDontSee('Categoría producto inactivo');
    }

    public function test_report_movements_can_be_searched_and_filtered_by_type(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = DB::table('lotes')->where('producto_id', $productId)->value('lote_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        foreach (['SALIDA', 'RECEPCION'] as $type) {
            DB::table('movimientos_inventario')->insert([
                'sede_id' => session('active_sede_id'),
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'tipo_movimiento' => $type,
                'cantidad' => 1,
                'usuario_rut' => auth()->id(),
                'fecha_hora' => now()->toDateTimeString(),
                'observacion' => 'Movimiento filtro especializado',
            ]);
        }

        $this->getFollowingPaginationRedirects(route('reports.movements', [
            'buscar_movimiento' => 'filtro especializado',
            'tipo_movimiento' => 'SALIDA',
            'desde' => today()->toDateString(),
            'hasta' => today()->toDateString(),
        ]))
            ->assertOk()
            ->assertDontSee('Filtrar período')
            ->assertSeeInOrder([
                'id="movimientos-inventario"',
                'for="buscar-movimiento"',
                'for="tipo-movimiento"',
                'for="desde"',
                'for="hasta"',
            ], false)
            ->assertSee('Paracetamol 500 mg')
            ->assertSee('SALIDA')
            ->assertViewHas('movements', fn ($movements) => $movements->total() === 1
                && $movements->getCollection()->every(fn ($movement) => $movement->tipo_movimiento === 'SALIDA'));
    }

    public function test_low_stock_automatically_creates_one_replenishment_request_for_the_deficit(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $lotIds = DB::table('lotes')->where('producto_id', $productId)->pluck('lote_id');
        $inventoryId = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('lotes.estado', 'ACTIVO')
            ->whereDate('lotes.fecha_vencimiento', '>=', now()->toDateString())
            ->orderBy('inventario_id')
            ->value('inventario_id');

        DB::table('inventario')->whereIn('lote_id', $lotIds)->update([
            'cantidad' => 0,
        ]);
        DB::table('inventario')->where('inventario_id', $inventoryId)->update([
            'cantidad' => 3,
        ]);
        DB::table('stock_minimos_ubicacion')->where('producto_id', $productId)->update(['stock_minimo' => 0]);
        $locationId = DB::table('inventario')->where('inventario_id', $inventoryId)->value('ubicacion_id');
        DB::table('stock_minimos_ubicacion')->updateOrInsert(
            ['producto_id' => $productId, 'ubicacion_id' => $locationId],
            ['stock_minimo' => 10]
        );
        $siteId = DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('sede_id');
        DB::table('alertas')->insert([
            'tipo_alerta' => 'STOCK_CRITICO',
            'sede_id' => $siteId,
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'responsable_rut' => Auth::id(),
            'estado' => 'ACTIVA',
            'nivel_actual' => 3,
            'mensaje' => 'Stock crítico para reposición automática.',
            'atendida' => false,
        ]);

        $alerts = app(StockAlertService::class);
        $alerts->checkForReplenishment($productId, (string) Auth::id(), (int) $locationId);
        $alerts->checkForReplenishment($productId, (string) Auth::id(), (int) $locationId);

        $this->assertDatabaseCount('solicitudes_reposicion', 1);
        $requestId = (int) DB::table('solicitudes_reposicion')->value('solicitud_id');
        $this->assertDatabaseHas('solicitudes_reposicion', [
            'solicitud_id' => $requestId,
            'estado' => 'SOLICITADA',
            'origen_solicitud' => 'AUTOMATICA',
            'sede_id' => $siteId,
        ]);
        $this->assertDatabaseHas('solicitud_reposicion_detalle', [
            'solicitud_id' => $requestId,
            'producto_id' => $productId,
            'cantidad_solicitada' => 7,
            'ubicacion_destino_id' => $locationId,
            'stock_actual' => 3,
            'stock_minimo' => 10,
        ]);
        $this->assertDatabaseHas('historial_solicitudes', [
            'tipo_solicitud' => 'REPOSICION',
            'solicitud_id' => $requestId,
            'estado_nuevo' => 'SOLICITADA',
        ]);
        $this->get(route('supplies.requests.index'))
            ->assertOk()
            ->assertSee('Automática');
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'REPOSICION_AUTOMATICA',
            'resultado' => 'EXITOSO',
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'usuario_rut' => Auth::id(),
            'tipo' => 'REPOSICION_PENDIENTE',
            'titulo' => 'Reposición pendiente',
        ]);
    }

    public function test_dispensing_triggers_replenishment_when_available_stock_falls_below_minimum(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $patientPublicId = DB::table('pacientes')->where('rut', $patientId)->value('public_id');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $recipeId = $this->createPrescription($patientId, $productId, 1);
        $lotIds = DB::table('lotes')->where('producto_id', $productId)->pluck('lote_id');
        DB::table('inventario')->whereIn('lote_id', $lotIds)->update([
            'cantidad' => 0,
        ]);
        DB::table('stock_minimos_ubicacion')->where('producto_id', $productId)->update(['stock_minimo' => 0]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'AUTO-REPLENISHMENT',
            'fecha_vencimiento' => now()->addMonths(6)->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 1,
        ]);
        $otherLocationId = DB::table('ubicaciones')
            ->where('ubicacion_id', '!=', $locationId)
            ->value('ubicacion_id');
        $this->assertNotNull($otherLocationId);
        $otherLocationLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'AUTO-REPLENISHMENT-OTHER-LOCATION',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $otherLocationLotId,
            'ubicacion_id' => $otherLocationId,
            'cantidad' => 20,
        ]);
        DB::table('stock_minimos_ubicacion')->updateOrInsert(
            ['producto_id' => $productId, 'ubicacion_id' => $locationId],
            ['stock_minimo' => 5]
        );

        $this->post($this->signedRecordUrl('dispensations.store', 'pacientes', 'patientPublicId', $patientPublicId), [
            'paciente_rut' => $patientId,
            'producto_id' => $productId,
            'receta_id' => $recipeId,
            'cantidad' => 1,
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id');

        $this->assertDatabaseHas('inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 0,
        ]);
        $this->assertDatabaseMissing('kardex_inventario', ['lote_id' => $lotId]);
        $this->assertDatabaseHas('alertas', [
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'tipo_alerta' => 'SIN_EXISTENCIAS',
            'estado' => 'ACTIVA',
        ]);

        $requestId = DB::table('solicitudes_reposicion')->value('solicitud_id');
        $this->assertDatabaseHas('solicitud_reposicion_detalle', [
            'solicitud_id' => $requestId,
            'producto_id' => $productId,
            'cantidad_solicitada' => 5,
        ]);

        $this->receiveViaInventoryService([
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'numero_lote' => 'AUTO-REPLENISHMENT-NEW-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'cantidad' => 4,
            'origen' => 'Recepción de reposición',
            'documento_recepcion' => 'AUTO-REPLENISHMENT-RECEIPT',
        ]);

        $this->assertDatabaseMissing('inventario', ['lote_id' => $lotId]);
        $this->assertDatabaseHas('kardex_inventario', [
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'motivo' => 'RECEPCION_OTRO_LOTE',
            'referencia_tipo' => 'RECEPCION',
            'documento_recepcion' => 'AUTO-REPLENISHMENT-RECEIPT',
        ]);
    }

    public function test_dispensing_archives_exhausted_lot_when_other_lots_at_location_keep_stock_sufficient(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $recipeId = $this->createPrescription($patientId, $productId, 1);
        [$depletedLotId, $availableLotId] = $this->setProductLocationStock($productId, $locationId, 5, [
            ['AUTO-ARCHIVE-EMPTY', 1, now()->addMonths(3)->toDateString(), 'ACTIVO'],
            ['AUTO-ARCHIVE-AVAILABLE', 10, now()->addMonths(6)->toDateString(), 'ACTIVO'],
        ]);
        $replenishmentCount = DB::table('solicitudes_reposicion')->count();
        $notificationCount = DB::table('notificaciones')->count();

        $response = $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'producto_id' => $productId,
            'receta_id' => $recipeId,
            'cantidad' => 1,
        ]);

        $response->assertSessionHas('delivery_order_id');
        $this->assertDatabaseMissing('inventario', ['lote_id' => $depletedLotId]);
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $availableLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 10,
        ]);
        $deliveryId = DB::table('entregas')->value('entrega_id');
        $this->assertDatabaseHas('kardex_inventario', [
            'lote_id' => $depletedLotId,
            'ubicacion_id' => $locationId,
            'cantidad_final' => 0,
            'motivo' => 'DISPENSACION_LOTE_AGOTADO',
            'referencia_tipo' => 'ENTREGA',
            'referencia_id' => $deliveryId,
        ]);
        $this->assertSame($replenishmentCount, DB::table('solicitudes_reposicion')->count());
        $this->assertSame($notificationCount, DB::table('notificaciones')->count());
        $this->assertSame(
            0,
            DB::table('alertas')
                ->where('producto_id', $productId)
                ->where('ubicacion_id', $locationId)
                ->whereIn('tipo_alerta', ['SIN_EXISTENCIAS', 'STOCK_CRITICO', 'STOCK_BAJO'])
                ->whereNull('resuelta_at')
                ->count()
        );
    }

    public function test_dispensing_archives_empty_lot_and_requests_replenishment_when_location_stock_is_critical(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $patientPublicId = DB::table('pacientes')->where('rut', $patientId)->value('public_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = (int) DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $recipeId = $this->createPrescription((int) $patientId, $productId, 1);
        [$depletedLotId, $remainingLotId] = $this->setProductLocationStock($productId, $locationId, 5, [
            ['AUTO-KEEP-EMPTY', 1, now()->addMonths(3)->toDateString(), 'ACTIVO'],
            ['AUTO-KEEP-INSUFFICIENT', 2, now()->addMonths(6)->toDateString(), 'ACTIVO'],
        ]);
        $replenishmentCount = DB::table('solicitudes_reposicion')->count();

        $response = $this->post($this->signedRecordUrl('dispensations.store', 'pacientes', 'patientPublicId', $patientPublicId), [
            'paciente_rut' => $patientId,
            'producto_id' => $productId,
            'receta_id' => $recipeId,
            'cantidad' => 1,
        ]);

        $response->assertSessionHas('delivery_order_id');
        $this->assertDatabaseMissing('inventario', ['lote_id' => $depletedLotId]);
        $this->assertDatabaseHas('inventario', [
            'lote_id' => $remainingLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 2,
        ]);
        $this->assertDatabaseHas('kardex_inventario', [
            'lote_id' => $depletedLotId,
            'ubicacion_id' => $locationId,
            'motivo' => 'DISPENSACION_LOTE_AGOTADO',
        ]);
        $this->assertDatabaseHas('alertas', [
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'tipo_alerta' => 'STOCK_CRITICO',
            'estado' => 'ACTIVA',
        ]);
        $this->assertDatabaseHas('solicitud_reposicion_detalle', ['producto_id' => $productId]);
        $this->assertGreaterThan($replenishmentCount, DB::table('solicitudes_reposicion')->count());
    }

    public function test_site_administrator_can_view_register_and_reconcile_controlled_movements(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $administratorRut = (string) auth()->id();
        $administratorRoleId = (int) DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('slug', 'admin-sede-'.$siteId)
            ->value('rol_id');
        DB::table('usuarios')->where('rut', $administratorRut)->update(['sede_id' => $siteId]);
        DB::table('usuario_rol')->where('usuario_rut', $administratorRut)->delete();
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $administratorRut,
            'rol_id' => $administratorRoleId,
        ]);
        $administrator = Usuario::query()->findOrFail($administratorRut);
        $this->actingAs($administrator);

        $this->assertTrue($administrator->isSiteAdmin());
        $this->assertTrue($administrator->hasPermission('controlled-ledger.view'));
        $this->assertTrue($administrator->hasPermission('controlled-ledger.create'));
        $this->assertTrue($administrator->hasPermission('controlled-ledger.reconcile'));
        foreach ([
            ['controlled-ledger.index', 'id="movimientos-controlados"'],
            ['controlled-ledger.create', 'id="nuevo-movimiento-controlado"'],
            ['controlled-ledger.reconcile.form', 'id="conciliar-controlados"'],
        ] as [$routeName, $content]) {
            $this->get(route($routeName))
                ->assertOk()
                ->assertSee($content, false)
                ->assertSee('Acceso autorizado por sede');
        }

        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'CTRL-ADMIN-TEST',
            'nombre' => 'Medicamento controlado para administrador de sede',
            'sede_id' => $siteId,
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'tipo_producto' => 'MEDICAMENTO',
            'tipo_control_legal' => 'OTRO',
            'activo' => true,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'CTRL-ADMIN-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        $locationId = (int) DB::table('ubicaciones')
            ->where('sede_id', $siteId)
            ->where('tipo', 'BODEGA')
            ->value('ubicacion_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);

        $this->post(route('controlled-ledger.store'), [
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_movimiento' => 'INGRESO',
            'cantidad' => 1,
            'observacion' => 'Ingreso de prueba autorizado por administrador de sede',
            'password' => self::ADMIN_TEST_PASSWORD,
        ])->assertRedirect(route('controlled-ledger.index'))
            ->assertSessionHas('status', 'Movimiento controlado registrado con confirmación de identidad del usuario autorizado.');

        $this->post(route('controlled-ledger.reconcile'), [
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad_contada' => 6,
            'observacion' => 'Conciliación de prueba autorizada por administrador de sede',
            'password' => self::ADMIN_TEST_PASSWORD,
        ])->assertRedirect(route('controlled-ledger.reconcile.form'))
            ->assertSessionHas('status', 'El conteo físico coincide con el inventario del sistema.');
    }

    public function test_quimico_farmaceutico_can_register_signed_controlled_movement(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'CTRL-TEST',
            'nombre' => 'Medicamento controlado prueba',
            'sede_id' => $siteId,
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'tipo_producto' => 'MEDICAMENTO',
            'tipo_control_legal' => 'OTRO',
            'activo' => true,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'CTRL-LOT-01',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        $locationId = DB::table('ubicaciones')->where('sede_id', $siteId)->where('tipo', 'BODEGA')->value('ubicacion_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);
        $pharmacistId = '102222222';
        DB::table('personas')->insert([
            'rut' => $pharmacistId,
            'nombres' => 'Químico',
            'apellido_paterno' => 'De Prueba',
            'apellido_materno' => 'Farmacéutico',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $pharmacistId,
            'persona_id' => DB::table('personas')->where('rut', $pharmacistId)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => bcrypt('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        $roleId = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->insert(['usuario_rut' => $pharmacistId, 'rol_id' => $roleId]);

        $this->actingAs(Usuario::findOrFail($pharmacistId))
            ->post(route('controlled-ledger.store'), [
                'producto_id' => $productId,
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'tipo_movimiento' => 'SALIDA',
                'cantidad' => 2,
                'observacion' => 'Entrega controlada de prueba',
                'password' => 'UnaClaveSegura!2026',
            ])->assertRedirect(route('controlled-ledger.index'));

        $controlledMovement = DB::table('movimientos_controlados')
            ->join('lotes', 'lotes.lote_id', '=', 'movimientos_controlados.lote_id')
            ->where('movimientos_controlados.lote_id', $lotId)
            ->where('movimientos_controlados.tipo_movimiento', 'SALIDA')
            ->first(['movimientos_controlados.*', 'lotes.producto_id as producto_id']);
        $this->assertNotNull($controlledMovement);
        $this->assertSame($productId, (int) $controlledMovement->producto_id);
        $this->assertSame(2.0, (float) $controlledMovement->cantidad);
        $this->assertTrue((bool) $controlledMovement->firmado);
        $this->assertSame($pharmacistId, $controlledMovement->usuario_autoriza_rut);
        $this->assertSame(1, DB::table('movimientos_controlados')->where('lote_id', $lotId)->count());
        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'cantidad' => 3]);
        $this->assertSame(1, DB::table('movimientos_inventario')
            ->where('lote_id', $lotId)
            ->where('referencia_tipo', 'MOVIMIENTO_CONTROLADO')
            ->count());
        $this->assertDatabaseHas('movimientos_inventario', [
            'lote_id' => $lotId,
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 2,
            'referencia_tipo' => 'MOVIMIENTO_CONTROLADO',
            'referencia_id' => $controlledMovement->movimiento_controlado_id,
        ]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'MOVIMIENTO_CONTROLADO',
            'entidad' => 'movimientos_controlados',
            'registro_id' => $controlledMovement->movimiento_controlado_id,
            'resultado' => 'FIRMADO',
        ]);
    }

    public function test_controlled_medicine_dispensing_requires_qf_identity_and_password_and_tracks_both_users(): void
    {
        $activeSedeId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $otherSedeId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede de origen del catálogo',
            'activa' => true,
        ]);
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'CTRL-DISPENSE-TEST', 'nombre' => 'Controlado dispensación prueba',
            'sede_id' => $otherSedeId,
            'categoria_id' => $categoryId, 'unidad_base_inventario_id' => $baseUnitId,
            'tipo_producto' => 'MEDICAMENTO', 'tipo_control_legal' => 'OTRO', 'activo' => true,
        ]);
        $locationId = DB::table('ubicaciones')->where('sede_id', $activeSedeId)->where('tipo', 'VITRINA')->value('ubicacion_id');
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId, 'numero_lote' => 'CTRL-DISP-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        DB::table('inventario')->insert(['lote_id' => $lotId, 'ubicacion_id' => $locationId, 'cantidad' => 5]);
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $recipeId = $this->createPrescription($patientId, $productId, 2);
        DB::table('receta_detalle')->where('receta_id', $recipeId)->update(['dosis' => '1 comprimido', 'frecuencia' => '12', 'indicaciones' => 'Uso indicado']);
        $submission = [
            'paciente_rut' => $patientId, 'receta_id' => $recipeId,
            'detalles' => [[
                'producto_id' => $productId, 'cantidad' => 2, 'dosis' => '1 comprimido',
                'frecuencia' => '12', 'indicaciones' => 'Uso indicado',
            ]],
        ];
        $patientPublicId = (string) DB::table('pacientes')->where('rut', $patientId)->value('public_id');
        $dispensationUrl = $this->signedRecordUrl('dispensations.store', 'pacientes', 'patientPublicId', $patientPublicId);

        $this->post($dispensationUrl, $submission)->assertSessionHasErrors('autorizacion_qf');

        $pharmacistId = '103333334';
        DB::table('personas')->insert([
            'rut' => $pharmacistId,
            'nombres' => 'QF',
            'apellido_paterno' => 'Dispensa',
            'apellido_materno' => 'Prueba',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $pharmacistId, 'sede_id' => $otherSedeId,
            'persona_id' => DB::table('personas')->where('rut', $pharmacistId)->value('persona_id'),
            'password_hash' => Hash::make('ClaveQF-2026'), 'activo' => true,
        ]);
        $localPharmacistRoleId = (int) DB::table('roles')
            ->where('sede_id', $activeSedeId)
            ->where('nombre', 'Químico Farmacéutico')
            ->value('rol_id');
        $otherSitePharmacistRoleId = (int) DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $otherSedeId,
            'nombre' => 'Químico Farmacéutico',
            'descripcion' => 'Autorización farmacéutica de otra sede',
            'slug' => 'quimico-farmaceutico-sede-'.$otherSedeId,
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $pharmacistId,
            'rol_id' => $otherSitePharmacistRoleId,
        ]);
        $technicianId = '104444444';
        DB::table('personas')->insert([
            'rut' => $technicianId,
            'nombres' => 'Técnico',
            'apellido_paterno' => 'Dispensa',
            'apellido_materno' => 'Prueba',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        $technicianPersonaId = DB::table('personas')->where('rut', $technicianId)->value('persona_id');
        DB::table('usuarios')->insert([
            'rut' => $technicianId, 'persona_id' => $technicianPersonaId, 'sede_id' => $activeSedeId,
            'password_hash' => Hash::make('ClaveTecnico-2026'), 'activo' => true,
        ]);
        $localTechnicianRoleId = (int) DB::table('roles')
            ->where('sede_id', $activeSedeId)
            ->where('nombre', 'Técnico Farmacéutico')
            ->value('rol_id');
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $technicianId,
            'rol_id' => $localTechnicianRoleId,
        ]);
        $this->actingAs(Usuario::findOrFail($technicianId));
        $operatorDispensationUrl = $this->signedRecordUrl(
            'dispensations.store',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
        $this->post($operatorDispensationUrl, $submission + [
            'autorizador_rut' => $technicianId,
            'autorizador_password' => 'ClaveTecnico-2026',
        ])
            ->assertSessionHasErrors('autorizacion_qf');
        $this->post($operatorDispensationUrl, $submission + [
            'autorizador_rut' => $pharmacistId,
            'autorizador_password' => 'ClaveQF-2026',
        ])
            ->assertSessionHasErrors('autorizacion_qf');
        $this->assertDatabaseMissing('entregas', ['receta_id' => $recipeId]);

        $localPharmacistId = '111111111';
        DB::table('personas')->insert([
            'rut' => $localPharmacistId,
            'nombres' => 'QF',
            'apellido_paterno' => 'Sede',
            'apellido_materno' => 'Activa',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $localPharmacistId, 'sede_id' => $activeSedeId,
            'persona_id' => DB::table('personas')->where('rut', $localPharmacistId)->value('persona_id'),
            'password_hash' => Hash::make('ClaveQF-Local-2026'), 'activo' => true,
        ]);
        DB::table('usuario_rol')->insert([
            'usuario_rut' => $localPharmacistId,
            'rol_id' => $localPharmacistRoleId,
        ]);
        $this->post($operatorDispensationUrl, $submission + [
            'autorizador_rut' => $localPharmacistId,
            'autorizador_password' => 'incorrecta',
        ])
            ->assertSessionHasErrors('autorizacion_qf');
        $this->assertArrayNotHasKey('autorizador_rut', session()->getOldInput());
        $this->assertArrayNotHasKey('autorizador_password', session()->getOldInput());
        $this->assertDatabaseMissing('entregas', ['receta_id' => $recipeId]);

        $this->post($operatorDispensationUrl, $submission + [
            'autorizador_rut' => $localPharmacistId,
            'autorizador_password' => 'ClaveQF-Local-2026',
        ])
            ->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id')
            ->assertSessionHas('delivery_order_public_id');

        $this->assertDatabaseHas('entregas', ['receta_id' => $recipeId, 'usuario_rut' => $technicianId]);
        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'cantidad' => 3]);
        $this->assertDatabaseHas('movimientos_controlados', [
            'lote_id' => $lotId, 'tipo_movimiento' => 'SALIDA',
            'cantidad' => 2, 'referencia_tipo' => 'ENTREGA', 'firmado' => true,
            'usuario_responsable_rut' => $technicianId,
            'usuario_autoriza_rut' => $localPharmacistId,
        ]);
        $this->assertSame(1, DB::table('movimientos_controlados')
            ->join('lotes', 'lotes.lote_id', '=', 'movimientos_controlados.lote_id')
            ->where('movimientos_controlados.lote_id', $lotId)
            ->where('lotes.producto_id', $productId)
            ->count());
        $this->assertDatabaseHas('auditoria', [
            'usuario_rut' => $technicianId,
            'accion' => 'FIRMA_CONTROLADO_VALIDADA',
            'resultado' => 'EXITOSO',
        ]);
    }

    public function test_web_dispensation_requires_confirmation_that_the_physical_recipe_matches(): void
    {
        $patientRut = '123456785';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $recipeId = $this->createPrescription((int) $patientRut, $productId, 1);

        $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientRut), [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'transcripcion_manual' => 1,
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad' => 1,
                'unidades_por_toma' => 1,
                'cantidad_indicada' => 1,
                'frecuencia' => '24',
            ]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHasErrors('confirmacion_receta');

        $this->assertDatabaseCount('entregas', 0);
    }

    public function test_new_authorized_person_is_saved_with_the_confirmed_dispensation(): void
    {
        config(['labels.width_mm' => 80, 'labels.height_mm' => 50]);

        $patientRut = '123456785';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $this->setProductLocationStock($productId, $locationId, 0, [
            ['NEW-AUTHORIZED-PERSON', 2, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $recipeId = $this->createPrescription((int) $patientRut, $productId, 2);
        $this->getJson($this->signedPatientUrl('dispensations.patient-options', $patientRut))
            ->assertOk()
            ->assertJsonStructure([
                'recetas' => [[
                    'receta_id',
                    'numero_receta',
                    'profesional_rut',
                    'fecha_emision',
                    'fecha_vencimiento',
                    'profesional',
                    'observacion',
                    'detalles' => [[
                        'producto',
                        'unidad_base_codigo',
                        'dosis',
                        'unidades_por_toma',
                        'frecuencia',
                        'duracion_dias',
                        'cantidad_indicada',
                        'indicaciones',
                        'es_sos',
                    ]],
                ]],
                'personas_autorizadas',
            ])
            ->assertJsonFragment([
                'receta_id' => $recipeId,
                'fecha_emision' => now()->toDateString(),
                'fecha_vencimiento' => now()->addMonth()->toDateString(),
            ]);

        $submission = [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'nueva_persona_autorizada' => [
                'rut' => '10.333.333-4',
                'nombre' => 'Ana',
                'apellidoPaterno' => 'Ejemplo',
                'apellidoMaterno' => 'Prueba',
                'fecha_nacimiento' => '1990-01-01',
                'vinculo' => 'Hija',
            ],
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad' => 1,
            ]],
        ];
        $invalidSubmission = $submission;
        $invalidSubmission['detalles'][0]['cantidad'] = 3;
        $this->postJson($this->signedPatientUrl('api.v1.dispensations.store', $patientRut), $invalidSubmission)
            ->assertUnprocessable();
        $this->assertDatabaseMissing('personas_autorizadas', [
            'paciente_rut' => $patientRut,
            'rut' => '103333334',
        ]);

        $this->postJson($this->signedPatientUrl('api.v1.dispensations.store', $patientRut), $submission)
            ->assertCreated()
            ->assertJsonPath('data.message', 'Entrega confirmada; el stock y la trazabilidad fueron actualizados.');

        $authorizedPersonId = DB::table('personas_autorizadas')
            ->where('paciente_rut', $patientRut)
            ->where('rut', '103333334')
            ->value('persona_autorizada_id');
        $this->assertNotNull($authorizedPersonId);
        $this->assertDatabaseHas('entregas', [
            'receta_id' => $recipeId,
            'persona_autorizada_id' => $authorizedPersonId,
        ]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'CREACION',
            'entidad' => 'personas_autorizadas',
            'registro_id' => $authorizedPersonId,
            'resultado' => 'EXITOSO',
        ]);

        $deliveryId = DB::table('entregas')->where('receta_id', $recipeId)->value('entrega_id');
        $orderId = DB::table('ordenes_entrega')->where('entrega_id', $deliveryId)->value('orden_entrega_id');
        $this->assertDatabaseHas('entregas', [
            'entrega_id' => $deliveryId,
            'paciente_nombre_snapshot' => 'María González López',
            'persona_autorizada_nombre_snapshot' => 'Ana Ejemplo Prueba',
            'persona_autorizada_rut_snapshot' => '103333334',
        ]);
        DB::table('personas')->where('rut', '103333334')
            ->update(['nombres' => 'Nombre Modificado']);

        $this->get($this->signedDeliveryOrderUrl('delivery-orders.labels', $orderId))
            ->assertOk()
            ->assertSee('Retira: Ana Ejemplo Prueba (RUT 103333334)')
            ->assertDontSee('Nombre Modificado');
    }

    public function test_dispensation_retries_are_idempotent_but_a_new_key_allows_a_valid_partial_delivery(): void
    {
        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('name="idempotency_key" value="', false);

        $patientRut = '123456785';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $this->setProductLocationStock($productId, $locationId, 0, [
            ['IDEMPOTENT-DISPENSATION', 10, now()->addYear()->toDateString(), 'ACTIVO'],
        ]);
        $recipeId = $this->createPrescription((int) $patientRut, $productId, 5);
        $submission = [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'idempotency_key' => (string) Str::uuid(),
            'detalles' => [['producto_id' => $productId, 'cantidad' => 2]],
        ];
        $url = $this->signedPatientUrl('api.v1.dispensations.store', $patientRut);

        $firstResponse = $this->postJson($url, $submission)->assertCreated();
        $firstDeliveryId = $firstResponse->json('data.entrega_id');
        $this->assertIsInt($firstDeliveryId);
        $this->postJson($url, $submission)
            ->assertOk()
            ->assertJsonPath('data.entrega_id', $firstDeliveryId)
            ->assertJsonPath('data.idempotent_replay', true);
        $this->assertDatabaseCount('entregas', 1);
        $this->assertDatabaseCount('entrega_detalle', 1);
        $this->assertDatabaseHas('inventario', ['lote_id' => DB::table('lotes')->where('numero_lote', 'IDEMPOTENT-DISPENSATION')->value('lote_id'), 'cantidad' => 8]);
        $this->assertSame(
            1,
            DB::table('movimientos_inventario')
                ->where('referencia_tipo', 'ENTREGA')
                ->where('referencia_id', $firstDeliveryId)
                ->count()
        );

        $changedPayload = $submission;
        $changedPayload['detalles'][0]['cantidad'] = 3;
        $this->postJson($url, $changedPayload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('idempotency_key');
        $this->assertDatabaseCount('entregas', 1);

        $newPartialDelivery = $submission;
        $newPartialKey = (string) Str::uuid();
        unset($newPartialDelivery['idempotency_key']);
        $newPartialDelivery['detalles'][0]['cantidad'] = 1;
        $this->postJson($url, $newPartialDelivery, ['Idempotency-Key' => $newPartialKey])->assertCreated();
        $this->assertDatabaseCount('entregas', 2);
        $this->assertDatabaseCount('entrega_detalle', 2);
        $this->assertDatabaseHas('inventario', [
            'lote_id' => DB::table('lotes')->where('numero_lote', 'IDEMPOTENT-DISPENSATION')->value('lote_id'),
            'cantidad' => 7,
        ]);
    }

    public function test_quimico_farmaceutico_reconciles_controlled_stock_and_resolves_discrepancy(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $productId = DB::table('productos')->insertGetId([
            'numero_serie' => 'CTRL-COUNT-TEST',
            'nombre' => 'Controlado para conteo',
            'sede_id' => $siteId,
            'categoria_id' => $categoryId,
            'unidad_base_inventario_id' => $baseUnitId,
            'tipo_producto' => 'MEDICAMENTO',
            'tipo_control_legal' => 'OTRO',
            'activo' => true,
        ]);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'CTRL-COUNT-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        $locationId = DB::table('ubicaciones')->where('sede_id', $siteId)->where('tipo', 'BODEGA')->value('ubicacion_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);

        $pharmacistId = '104444444';
        DB::table('personas')->insert([
            'rut' => $pharmacistId,
            'nombres' => 'QF',
            'apellido_paterno' => 'De Conciliación',
            'apellido_materno' => 'Farmacéutico',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $pharmacistId,
            'persona_id' => DB::table('personas')->where('rut', $pharmacistId)->value('persona_id'),
            'sede_id' => $siteId,
            'password_hash' => Hash::make('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        $roleId = DB::table('roles')->where('sede_id', $siteId)->where('nombre', 'Químico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->insert(['usuario_rut' => $pharmacistId, 'rol_id' => $roleId]);
        $this->actingAs(Usuario::findOrFail($pharmacistId));
        $this->get(route('controlled-ledger.reconcile.form'))
            ->assertOk()
            ->assertSee('Conciliar stock físico de controlados');

        $payload = [
            'producto_id' => $productId,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad_contada' => 3,
            'observacion' => 'Conteo mensual documentado',
            'password' => 'UnaClaveSegura!2026',
        ];
        $this->post(route('controlled-ledger.reconcile'), $payload)
            ->assertRedirect(route('controlled-ledger.reconcile.form'))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'nivel_actual' => 3,
            'atendida' => false,
        ]);
        $this->assertDatabaseHas('inventario', ['lote_id' => $lotId, 'cantidad' => 5]);

        $payload['cantidad_contada'] = 5;
        $this->post(route('controlled-ledger.reconcile'), $payload)
            ->assertRedirect(route('controlled-ledger.reconcile.form'))
            ->assertSessionHas('status');
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'DESCUADRE_CONTROLADO',
            'lote_id' => $lotId,
            'atendida' => true,
            'atendida_por_rut' => $pharmacistId,
        ]);
        $this->assertDatabaseCount('alertas', 1);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'CONTEO_CONTROLADO',
            'resultado' => 'DESCUADRE_DETECTADO',
        ]);
    }

    public function test_cart_stock_and_emergency_use_can_be_searched_and_filtered(): void
    {
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = DB::table('lotes')->where('producto_id', $productId)->value('lote_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'CARRO_PARO')->value('ubicacion_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);
        DB::table('movimientos_inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'tipo_movimiento' => 'SALIDA',
            'cantidad' => 2,
            'usuario_rut' => auth()->id(),
            'referencia_tipo' => 'CARRO_PARO',
            'observacion' => 'Motivo filtro carro',
        ]);

        $this->get(route('carts.index', [
            'buscar_stock' => 'MED-001',
            'tipo_carro' => 'PARO',
        ]))
            ->assertOk()
            ->assertSee('L250821')
            ->assertSee('Consultar existencias en carros');

        $inactiveProductId = DB::table('productos')->insertGetId([
            'numero_serie' => 'INACTIVE-CART-001',
            'nombre' => 'Producto inactivo carro',
            'categoria_id' => DB::table('categorias_producto')->value('categoria_id'),
            'unidad_base_inventario_id' => DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id'),
            'activo' => false,
        ]);
        $inactiveLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $inactiveProductId,
            'numero_lote' => 'INACTIVE-CART-LOT',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $inactiveLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 3,
        ]);

        $this->get(route('carts.index', [
            'buscar_stock' => 'INACTIVE-CART-001',
            'estado_producto' => 'inactivo',
        ]))
            ->assertOk()
            ->assertSee('Producto inactivo carro')
            ->assertSee('Inactivo');

        $this->get(route('carts.index', ['buscar_stock' => 'INACTIVE-CART-001']))
            ->assertOk()
            ->assertDontSee('Producto inactivo carro');

        $this->getFollowingPaginationRedirects(route('carts.usage.index', ['buscar_uso' => 'Motivo filtro carro']))
            ->assertOk()
            ->assertSee('Motivo filtro carro')
            ->assertSee('Consultar uso del Carro de Paro');
    }

    public function test_cart_paro_use_links_audit_to_movement_and_rolls_back_insufficient_stock(): void
    {
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'CART-PARO-TRACE-001',
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        $locationId = (int) DB::table('carros')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'carros.ubicacion_id')
            ->where('carros.sede_id', $siteId)
            ->where('carros.tipo_carro', 'PARO')
            ->value('ubicaciones.ubicacion_id');
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);

        $this->post(route('carts.paro.dispense'), [
            'lote_id' => $lotId,
            'cantidad' => 2,
            'observacion' => 'Uso de prueba de trazabilidad',
        ])->assertRedirect(route('carts.usage.index'))->assertSessionHas('status');

        $movement = DB::table('movimientos_inventario')
            ->where('lote_id', $lotId)
            ->where('tipo_movimiento', 'SALIDA')
            ->first();
        $this->assertNotNull($movement);
        $baseUnitCode = DB::table('productos')
            ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.producto_id', $productId)
            ->value('unidades_medida.codigo');
        $this->assertNotEmpty($baseUnitCode);
        $this->assertSame(3.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame('CARRO_PARO', $movement->referencia_tipo);
        $this->assertNull($movement->referencia_id);
        $this->assertSame(2.0, (float) $movement->cantidad);
        $this->assertDatabaseHas('movimientos_inventario', [
            'movimiento_id' => $movement->movimiento_id,
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad_original' => 2,
            'unidad_ingresada' => $baseUnitCode,
            'factor_conversion' => 1,
            'cantidad_envases' => 0,
            'unidades_sueltas' => 2,
            'presentacion_nombre' => 'Unidad base',
            'unidad_base_codigo' => $baseUnitCode,
        ]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'SALIDA_CARRO_PARO',
            'entidad' => 'movimientos_inventario',
            'registro_id' => $movement->movimiento_id,
            'resultado' => 'EXITOSO',
        ]);

        $this->post(route('carts.paro.dispense'), [
            'lote_id' => $lotId,
            'cantidad' => 4,
            'observacion' => 'Intento superior al saldo',
        ])->assertSessionHasErrors('cantidad');

        $this->assertSame(3.0, (float) DB::table('inventario')
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->value('cantidad'));
        $this->assertSame(1, DB::table('movimientos_inventario')->where('lote_id', $lotId)->count());
        $this->assertSame(1, DB::table('auditoria')
            ->where('accion', 'SALIDA_CARRO_PARO')
            ->where('entidad', 'movimientos_inventario')
            ->where('registro_id', $movement->movimiento_id)
            ->count());
    }

    // Verifica que las fechas del formulario filtren las preparaciones Unidosis.
    public function test_unidosis_preparations_can_be_filtered_by_date_range(): void
    {
        $patientRut = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $cartId = DB::table('carros')->where('tipo_carro', 'UNIDOSIS')->value('carro_id');
        $treatmentId = DB::table('tratamientos')->insertGetId([
            'paciente_rut' => $patientRut,
            'descripcion' => 'Tratamiento para filtro de fechas',
            'fecha_inicio' => now()->subDays(10)->toDateString(),
            'activo' => true,
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);

        foreach ([
            now()->subDay()->toDateString() => 'Preparación anterior',
            now()->toDateString() => 'Preparación actual',
        ] as $date => $label) {
            DB::table('preparaciones_unidosis')->insert([
                'tratamiento_id' => $treatmentId,
                'carro_id' => $cartId,
                'fecha_preparacion' => $date,
                'periodo' => $label,
                'usuario_prepara_rut' => auth()->id(),
                'estado' => 'PREPARANDO',
                'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
            ]);
        }

        $this->get(route('carts.unidosis.index', [
            'preparacion_desde' => now()->toDateString(),
            'preparacion_hasta' => now()->toDateString(),
        ]))
            ->assertOk()
            ->assertSee('Preparación actual')
            ->assertDontSee('Preparación anterior');
    }

    public function test_unidosis_preparation_allocates_fefo_stock_and_generates_labels(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $catalogOriginSiteId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede de origen del catálogo Unidosis',
            'activa' => true,
        ]);
        DB::table('productos')->where('producto_id', $productId)->update(['sede_id' => $catalogOriginSiteId]);
        $locationId = DB::table('ubicaciones')->where('tipo', 'CARRO_UNIDOSIS')->value('ubicacion_id');
        $cartId = DB::table('carros')->where('tipo_carro', 'UNIDOSIS')->value('carro_id');
        $professionalId = DB::table('personal_salud')->value('rut');
        $this->post(route('treatments.store'), [
            'paciente_rut' => $patientId,
            'nombre' => 'Plan Unidosis de prueba',
            'tipo_tratamiento' => 'FARMACOLOGICO',
            'objetivo' => 'Preparación según receta vigente.',
            'fecha_inicio' => now()->toDateString(),
            'medicamentos' => [[
                'producto_id' => $productId,
                'unidades_por_toma' => 1,
                'via_administracion' => 'ORAL',
                'frecuencia' => 'Cada 24 horas',
                'horario' => '08:00',
            ]],
        ])->assertRedirect(route('treatments.index'));
        $treatmentId = DB::table('tratamientos')->where('nombre', 'Plan Unidosis de prueba')->value('tratamiento_id');

        $this->post($this->recipeStoreUrl($patientId), [
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalId,
            'tratamiento_id' => $treatmentId,
            'numero_receta' => 'REC-UNI-TEST-001',
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonths(3)->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 3,
                'unidades_por_toma' => 1,
                'duracion_dias' => 3,
                'frecuencia' => 'Cada 24 horas',
                'horario' => '08:00',
            ]],
        ])->assertRedirect(route('recipes.index'));
        $recipeId = (int) DB::table('recetas')->max('receta_id');
        $recipeFolio = (string) DB::table('recetas')->where('receta_id', $recipeId)->value('numero_receta');
        $recipeDetailId = DB::table('receta_detalle')->where('receta_id', $recipeId)->value('receta_detalle_id');

        $this->get(route('carts.unidosis.create'))
            ->assertOk()
            ->assertSee('no tienen stock disponible en el Carro Unidosis');

        $firstLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'UNI-FEFO-01',
            'fecha_vencimiento' => now()->addMonths(2)->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $firstLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 1,
        ]);
        DB::table('inventario')->insert([
            'lote_id' => DB::table('lotes')->where('producto_id', $productId)->where('numero_lote', 'L250821')->value('lote_id'),
            'ubicacion_id' => $locationId,
            'cantidad' => 4,
        ]);

        $formResponse = $this->get(route('carts.unidosis.create'))
            ->assertOk()
            ->assertSee($recipeFolio)
            ->assertSee('Paracetamol')
            ->assertDontSee('data-product-search-url', false);
        $this->assertSame(1, preg_match('/data-details="([^"]+)"/', $formResponse->getContent(), $detailsMatch));
        [$formDetail] = json_decode(html_entity_decode($detailsMatch[1], ENT_QUOTES, 'UTF-8'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame((int) $recipeDetailId, (int) $formDetail['receta_detalle_id']);
        $this->assertArrayHasKey('cantidad_restante', $formDetail);
        $this->assertArrayNotHasKey('producto_id', $formDetail);
        $this->assertArrayNotHasKey('receta_id', $formDetail);

        $this->post(route('carts.unidosis.prepare'), [
            'tratamiento_id' => $treatmentId,
            'receta_id' => $recipeId,
            'fecha_preparacion' => now()->toDateString(),
            'periodo' => 'MANANA',
            'detalles' => [[
                'incluir' => '1',
                'receta_detalle_id' => $recipeDetailId,
                'cantidad' => 2,
            ]],
        ])->assertRedirect(route('carts.unidosis.index'));

        $preparationId = DB::table('preparaciones_unidosis')->value('preparacion_id');
        $this->assertDatabaseHas('preparacion_unidosis_detalle', ['preparacion_id' => $preparationId, 'lote_id' => $firstLotId, 'cantidad' => 1]);
        $this->assertDatabaseHas('rotulos_unidosis', ['identificador' => 'UNI-'.$preparationId.'-1']);
        $preparationPage = $this->get(route('carts.unidosis.index'))->assertOk()->assertDontSee('Confirmar QF');
        $this->assertSame(1, preg_match('/data-print-unidosis-url="([^"]+)"/', $preparationPage->getContent(), $printUrlMatch));
        $printUrl = html_entity_decode($printUrlMatch[1], ENT_QUOTES | ENT_HTML5);
        $this->get($printUrl)
            ->assertOk()
            ->assertSee('Etiquetas de preparación Unidosis')
            ->assertSee('PACIENTE')
            ->assertSee('RUT: 12.345.678-5')
            ->assertSee('Paracetamol')
            ->assertSee('MEDICAMENTO PREPARADO')
            ->assertSee('dispensed-label-sheet')
            ->assertSee('dispensed-label')
            ->assertSee('UNI-'.$preparationId.'-1')
            ->assertSee('print-unidosis');
        $labelContent = DB::table('rotulos_unidosis')
            ->where('preparacion_detalle_id', DB::table('preparacion_unidosis_detalle')->where('preparacion_id', $preparationId)->value('preparacion_detalle_id'))
            ->value('contenido_generado');
        $this->assertStringContainsString('Dosis:', $labelContent);
        $this->assertStringContainsString('Horario: 08:00', $labelContent);
        $this->assertDatabaseHas('inventario', ['lote_id' => $firstLotId, 'cantidad' => 0]);

        $patientPublicId = DB::table('pacientes')->where('rut', $patientId)->value('public_id');
        $dispensationUrl = $this->signedRecordUrl(
            'dispensations.store',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
        $this->from(route('dispensations.index'))->post($dispensationUrl, [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $productId, 'cantidad' => 2]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHasErrors('detalles.0.cantidad');
        $this->assertDatabaseCount('entregas', 0);

        $this->from(route('carts.unidosis.create'))->post(route('carts.unidosis.prepare'), [
            'tratamiento_id' => $treatmentId,
            'receta_id' => $recipeId,
            'fecha_preparacion' => now()->toDateString(),
            'periodo' => 'TARDE',
            'detalles' => [[
                'incluir' => '1',
                'receta_detalle_id' => $recipeDetailId,
                'cantidad' => 2,
            ]],
        ])->assertRedirect(route('carts.unidosis.create'))
            ->assertSessionHasErrors('detalles.0.cantidad');

        $pharmacistId = '103333333';
        $siteId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $this->insertCanonicalIdentity($pharmacistId, 'Química', 'Confirmadora', 'Farmacéutica');
        DB::table('usuarios')->insert([
            'rut' => $pharmacistId,
            'persona_id' => DB::table('personas')->where('rut', $pharmacistId)->value('persona_id'),
            'password_hash' => bcrypt('UnaClaveSegura!2026'),
            'activo' => true,
            'sede_id' => $siteId,
        ]);
        $roleId = DB::table('roles')
            ->where('sede_id', $siteId)
            ->where('nombre', 'Químico Farmacéutico')
            ->value('rol_id');
        DB::table('usuario_rol')->insert(['usuario_rut' => $pharmacistId, 'rol_id' => $roleId]);
        $this->actingAs(Usuario::findOrFail($pharmacistId));
        $confirmationPage = $this->get(route('carts.unidosis.index'))->assertOk()->assertSee('Confirmar QF');
        $this->assertSame(1, preg_match('/<form action="([^"]+)"[^>]+class="table-action"/', $confirmationPage->getContent(), $confirmationMatch));
        $confirmationUrl = html_entity_decode($confirmationMatch[1], ENT_QUOTES, 'UTF-8');
        $this->patch($confirmationUrl)
            ->assertRedirect(route('carts.unidosis.index'));
        $this->assertDatabaseHas('preparaciones_unidosis', [
            'preparacion_id' => $preparationId,
            'estado' => 'CONFIRMADA',
            'usuario_confirma_rut' => $pharmacistId,
        ]);
        $this->get(route('carts.unidosis.index'))->assertOk()->assertDontSee('Confirmar QF');
    }

    public function test_dispensing_consumes_stock_by_expiry_order_and_writes_audit(): void
    {
        config(['labels.width_mm' => 80, 'labels.height_mm' => 50]);

        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $recipeId = $this->createPrescription($patientId, $productId, 3);
        DB::table('receta_detalle')->where('receta_id', $recipeId)->update([
            'dosis' => '1 comprimido',
            'frecuencia' => '8',
            'indicaciones' => 'Tomar con agua',
        ]);
        $nearLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'FEFO-TEST',
            'fecha_vencimiento' => now()->addMonths(3)->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $nearLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 2,
        ]);
        $this->getJson($this->signedProductUrl('products.api.fefo', (int) $productId))
            ->assertOk()
            ->assertJsonPath('lotes.0.numero_lote', 'FEFO-TEST')
            ->assertJsonPath('lotes.0.cantidad_disponible', 2);
        DB::table('stock_minimos_ubicacion')->updateOrInsert(
            ['producto_id' => $productId, 'ubicacion_id' => $locationId],
            ['stock_minimo' => 180]
        );

        $dispensationResponse = $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'producto_id' => $productId,
            'receta_id' => $recipeId,
            'cantidad' => 3,
            'dosis' => '1 comprimido',
            'frecuencia' => '8',
            'indicaciones' => 'Tomar con agua',
        ]);
        $dispensationResponse->assertSessionHas('delivery_order_id');

        $this->assertDatabaseMissing('inventario', ['lote_id' => $nearLotId]);
        $this->assertDatabaseHas('kardex_inventario', [
            'lote_id' => $nearLotId,
            'ubicacion_id' => $locationId,
            'motivo' => 'DISPENSACION_LOTE_AGOTADO',
            'referencia_tipo' => 'ENTREGA',
        ]);
        $this->assertDatabaseHas('entrega_detalle', ['lote_id' => $nearLotId, 'cantidad' => 2]);
        $deliveryId = DB::table('entregas')->value('entrega_id');
        $this->assertDatabaseHas('entregas', [
            'entrega_id' => $deliveryId,
            'ficha_id' => DB::table('fichas_pacientes')->where('paciente_rut', $patientId)->value('ficha_id'),
        ]);
        $orderId = DB::table('ordenes_entrega')->where('entrega_id', $deliveryId)->value('orden_entrega_id');
        $this->assertNotNull($orderId);
        $dispensationResponse->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id', $orderId);
        $detailId = DB::table('entrega_detalle')->where('entrega_id', $deliveryId)->value('entrega_detalle_id');
        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('data-dispensation-result-dialog', false)
            ->assertSee('data-open-on-load="true"', false)
            ->assertSee('>Receta Médica</h2>', false)
            ->assertSee('src="'.asset('icono.jpg').'"', false)
            ->assertDontSee('<th>PDF</th>', false)
            ->assertSee('FEFO-TEST')
            ->assertSee('<th>Etiqueta</th>', false)
            ->assertSee('data-print-label-url="', false)
            ->assertSee('Imprimir etiqueta')
            ->assertSee('Imprimir etiquetas')
            ->assertSee('Imprimir Orden');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.receipt', $orderId))
            ->assertOk()
            ->assertSee('print-delivery-order')
            ->assertSee('<h1>Receta Médica</h1>', false)
            ->assertSee('src="'.asset('icono.jpg').'"', false)
            ->assertSee('Paracetamol 500 mg')
            ->assertSee('FEFO-TEST')
            ->assertSee('Tomar con agua');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.show', $orderId))
            ->assertOk()
            ->assertSee('Detalle de dispensación')
            ->assertSee('Paracetamol 500 mg')
            ->assertSee('FEFO-TEST')
            ->assertSee('Retira</span><strong>Paciente</strong>', false)
            ->assertSee('Dispensado por')
            ->assertDontSee('Responsable')
            ->assertSee('data-print-label-url', false)
            ->assertSee('Imprimir etiquetas')
            ->assertSee('Imprimir');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.label', $orderId, $detailId))
            ->assertOk()
            ->assertSee('print-delivery-label')
            ->assertSee('Etiquetas farmacéuticas')
            ->assertSee('Imprimir etiquetas')
            ->assertSee('@page', false)
            ->assertSee('80.00mm 50.00mm', false)
            ->assertSee('Paracetamol 500 mg')
            ->assertSee('LOTE FEFO-TEST')
            ->assertSee('Entregado:')
            ->assertSee('Vence lote:')
            ->assertSee('RUT:')
            ->assertSee('Dosis:')
            ->assertSee('Frecuencia:')
            ->assertSee('Cada 8 horas')
            ->assertSee('Indicaciones:');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.labels', $orderId))
            ->assertOk()
            ->assertSee('Vista previa')
            ->assertSee('1 copia por etiqueta');
        $this->assertDatabaseHas('auditoria', ['accion' => 'DISPENSACION', 'resultado' => 'EXITOSO']);
        $this->assertDatabaseHas('alertas', [
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $productId,
            'lote_id' => null,
            'ubicacion_id' => $locationId,
            'nivel_actual' => 179,
            'resuelta_at' => null,
        ]);
    }

    public function test_label_reprints_use_snapshots_group_by_product_and_lot_and_do_not_change_stock(): void
    {
        $patientRut = '123456785';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lot = DB::table('lotes')->where('producto_id', $productId)->first();
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $deliveryId = DB::table('entregas')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteId,
            'paciente_rut' => $patientRut,
            'usuario_rut' => auth()->id(),
            'estado' => 'CONFIRMADA',
            'fecha_hora' => now(),
            'paciente_nombre_snapshot' => 'Paciente Histórico',
        ]);
        $orderId = DB::table('ordenes_entrega')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'entrega_id' => $deliveryId,
            'numero_orden' => 'ORD-LABEL-SNAPSHOT',
            'plantilla' => 'COMPROBANTE_FARMACIA_V1',
        ]);
        $orderUrl = $this->signedDeliveryOrderUrl('delivery-orders.labels', $orderId);

        foreach ([2, 3] as $quantity) {
            DB::table('entrega_detalle')->insert([
                'entrega_id' => $deliveryId,
                'lote_id' => $lot->lote_id,
                'cantidad' => $quantity,
                'dosis' => '1 comprimido',
                'horario' => '24',
                'indicaciones' => 'Tomar en la mañana con agua.',
                'producto_nombre_snapshot' => 'Medicamento Histórico 50 mg',
                'unidad_base_codigo_snapshot' => 'comp.',
                'numero_lote_snapshot' => 'LOTE-HISTORICO',
                'fecha_vencimiento_lote_snapshot' => $lot->fecha_vencimiento,
            ]);
        }

        DB::table('personas')->where('rut', $patientRut)->update(['nombres' => 'Paciente Actualizado']);
        DB::table('productos')->where('producto_id', $productId)->update(['nombre' => 'Medicamento Actualizado']);
        $inventoryBefore = DB::table('inventario')->sum('cantidad');
        $deliveryCountBefore = DB::table('entregas')->count();
        $detailCountBefore = DB::table('entrega_detalle')->count();

        config(['labels.width_mm' => null, 'labels.height_mm' => null]);
        $this->get($orderUrl)
            ->assertOk()
            ->assertSee('Configura LABEL_WIDTH_MM y LABEL_HEIGHT_MM')
            ->assertDontSee('Imprimir etiquetas');
        $this->assertDatabaseMissing('auditoria', [
            'entidad' => 'ordenes_entrega',
            'registro_id' => $orderId,
            'accion' => 'SOLICITUD_ETIQUETAS',
        ]);

        config(['labels.width_mm' => 72.5, 'labels.height_mm' => 38]);
        $response = $this->get($orderUrl)
            ->assertOk()
            ->assertSee('72.50mm 38.00mm', false)
            ->assertSee('Paciente Histórico')
            ->assertDontSee('Paciente Actualizado')
            ->assertSee('Medicamento Histórico 50 mg')
            ->assertDontSee('Medicamento Actualizado')
            ->assertSee('LOTE LOTE-HISTORICO')
            ->assertSee('5 comp.')
            ->assertSee('Retira: Titular')
            ->assertSee('Cada 24 horas')
            ->assertSee('Tomar en la mañana con agua.');

        $this->assertSame(1, substr_count($response->getContent(), '<article class="dispensed-label">'));
        $this->assertSame($inventoryBefore, DB::table('inventario')->sum('cantidad'));
        $this->assertSame($deliveryCountBefore, DB::table('entregas')->count());
        $this->assertSame($detailCountBefore, DB::table('entrega_detalle')->count());
        $this->assertDatabaseHas('auditoria', [
            'entidad' => 'ordenes_entrega',
            'registro_id' => $orderId,
            'accion' => 'SOLICITUD_ETIQUETAS',
            'resultado' => 'EXITOSO',
        ]);

        $this->get($orderUrl)->assertOk();
        $this->assertDatabaseHas('auditoria', [
            'entidad' => 'ordenes_entrega',
            'registro_id' => $orderId,
            'accion' => 'REIMPRESION_ETIQUETAS',
            'resultado' => 'EXITOSO',
        ]);

        $otherProductId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        try {
            DB::table('lotes')->where('lote_id', $lot->lote_id)->update(['producto_id' => $otherProductId]);
            $this->fail('El motor debe impedir reasignar un lote que ya tiene dispensaciones.');
        } catch (\Illuminate\Database\QueryException) {
            $this->get($orderUrl)->assertOk();
        }

        DB::table('entregas')->where('entrega_id', $deliveryId)->update(['estado' => 'PENDIENTE']);
        $this->get($orderUrl)->assertNotFound();
    }

    public function test_dispensing_registers_multiple_prescription_medicines_in_one_delivery(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $firstProductId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $secondProductId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $recipeId = $this->createPrescription($patientId, $firstProductId, 4);
        DB::table('receta_detalle')->where('receta_id', $recipeId)->where('producto_id', $firstProductId)->update([
            'dosis' => '1 comprimido',
            'unidades_por_toma' => 1,
            'duracion_dias' => 2,
            'es_sos' => false,
            'frecuencia' => '8',
            'indicaciones' => 'Con agua',
        ]);
        DB::table('receta_detalle')->insert([
            'receta_id' => $recipeId,
            'producto_id' => $secondProductId,
            'cantidad_indicada' => 3,
            'dosis' => '1 cápsula',
            'unidades_por_toma' => 1,
            'duracion_dias' => 2,
            'es_sos' => false,
            'frecuencia' => '12',
            'indicaciones' => 'Tomar después de comer',
        ]);

        foreach ([[$firstProductId, 'MULTI-001'], [$secondProductId, 'MULTI-002']] as [$productId, $lotNumber]) {
            $lotId = DB::table('lotes')->insertGetId([
                'producto_id' => $productId,
                'numero_lote' => $lotNumber,
                'fecha_vencimiento' => now()->addYear()->toDateString(),
            ]);
            DB::table('inventario')->insert([
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'cantidad' => 10,
            ]);
        }

        $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'transcripcion_manual' => 1,
            'confirmacion_receta' => 1,
            'observacion' => 'Receta física cotejada',
            'detalles' => [
                [
                    'producto_id' => $firstProductId,
                    'cantidad' => 4,
                    'unidades_por_toma' => 1,
                    'duracion_dias' => 2,
                    'cantidad_indicada' => 4,
                    'es_sos' => 0,
                    'frecuencia' => '8',
                    'indicaciones' => 'Con agua',
                ],
                [
                    'producto_id' => $secondProductId,
                    'cantidad' => 3,
                    'unidades_por_toma' => 1,
                    'duracion_dias' => 2,
                    'cantidad_indicada' => 3,
                    'es_sos' => 0,
                    'frecuencia' => '12',
                    'indicaciones' => 'Tomar después de comer',
                ],
            ],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id');

        $deliveryId = DB::table('entregas')->where('receta_id', $recipeId)->value('entrega_id');
        $this->assertDatabaseHas('entregas', [
            'entrega_id' => $deliveryId,
            'observacion' => 'Receta física cotejada',
        ]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'DISPENSACION',
            'registro_id' => $deliveryId,
            'resultado' => 'EXITOSO',
        ]);
        $detailsByProduct = DB::table('entrega_detalle')
            ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->where('entrega_detalle.entrega_id', $deliveryId);
        $this->assertSame(2, (clone $detailsByProduct)->distinct()->count('lotes.producto_id'));
        $this->assertSame(1, (clone $detailsByProduct)->where('lotes.producto_id', $firstProductId)
            ->where('entrega_detalle.cantidad', 4)->where('entrega_detalle.horario', '8')
            ->where('entrega_detalle.indicaciones', 'Con agua')->count());
        $this->assertSame(1, (clone $detailsByProduct)->where('lotes.producto_id', $secondProductId)
            ->where('entrega_detalle.cantidad', 3)->where('entrega_detalle.horario', '12')
            ->where('entrega_detalle.dosis', '1 cápsula')
            ->where('entrega_detalle.indicaciones', 'Tomar después de comer')->count());
        $this->assertDatabaseHas('recetas', ['receta_id' => $recipeId, 'estado' => 'UTILIZADA']);

        $orderId = DB::table('ordenes_entrega')->where('entrega_id', $deliveryId)->value('orden_entrega_id');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.show', $orderId))
            ->assertOk()
            ->assertSee('Cada 8 horas')
            ->assertSee('Cada 12 horas')
            ->assertSee('Imprimir');
    }

    public function test_dispensing_validates_every_entered_field_against_the_prescription_before_creating_delivery(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $prescribedProductId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $otherProductId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $recipeId = $this->createPrescription($patientId, $prescribedProductId, 5);
        DB::table('receta_detalle')->where('receta_id', $recipeId)->update([
            'dosis' => '1 comprimido',
            'unidades_por_toma' => 1,
            'duracion_dias' => 5,
            'es_sos' => false,
            'frecuencia' => 'Cada 8 horas',
            'indicaciones' => 'Tomar con agua',
        ]);

        $validDetail = [
            'producto_id' => $prescribedProductId,
            'cantidad' => 5,
            'unidades_por_toma' => 1,
            'duracion_dias' => 5,
            'frecuencia' => 'Cada 8 horas',
            'cantidad_indicada' => 5,
            'es_sos' => 0,
            'indicaciones' => 'Tomar con agua',
        ];
        $invalidDetails = [
            ['producto_id' => $otherProductId] + array_diff_key($validDetail, ['producto_id' => true]),
            ['cantidad' => 6] + array_diff_key($validDetail, ['cantidad' => true]),
            ['unidades_por_toma' => 2] + array_diff_key($validDetail, ['unidades_por_toma' => true]),
            ['duracion_dias' => 6] + array_diff_key($validDetail, ['duracion_dias' => true]),
            ['frecuencia' => 'Cada 12 horas'] + array_diff_key($validDetail, ['frecuencia' => true]),
            ['cantidad_indicada' => 6] + array_diff_key($validDetail, ['cantidad_indicada' => true]),
            ['indicaciones' => 'Tomar sin agua'] + array_diff_key($validDetail, ['indicaciones' => true]),
        ];
        $errorFields = [
            'producto_id',
            'cantidad',
            'unidades_por_toma',
            'duracion_dias',
            'frecuencia',
            'cantidad_indicada',
            'indicaciones',
        ];

        foreach ($invalidDetails as $index => $detail) {
            $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientId), [
                'paciente_rut' => $patientId,
                'receta_id' => $recipeId,
                'transcripcion_manual' => 1,
                'confirmacion_receta' => 1,
                'detalles' => [$detail],
            ])->assertRedirect(route('dispensations.index'))
                ->assertSessionHasErrors('detalles.0.'.$errorFields[$index]);
        }

        $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'transcripcion_manual' => 1,
            'confirmacion_receta' => 1,
            'detalles' => [[
                'producto_id' => $prescribedProductId,
                'cantidad' => 5,
            ]],
        ])->assertSessionHasErrors([
            'detalles.0.unidades_por_toma',
            'detalles.0.cantidad_indicada',
        ]);

        $this->assertDatabaseCount('entregas', 0);
        $this->assertDatabaseCount('movimientos_inventario', 0);
    }

    public function test_recent_deliveries_can_be_searched_and_filtered_by_exact_date(): void
    {
        $patients = DB::table('pacientes')->orderBy('rut')->limit(2)->get();
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $lotId = DB::table('lotes')->where('producto_id', $productId)->value('lote_id');
        $firstDeliveryDate = now()->subDay()->setTime(10, 30);
        $secondDeliveryDate = now()->setTime(11, 30);

        foreach ([
            [$patients[0]->rut, $firstDeliveryDate->toDateTimeString(), 'ORD-SEARCH-1001'],
            [$patients[1]->rut, $secondDeliveryDate->toDateTimeString(), 'ORD-SEARCH-1002'],
        ] as [$patientId, $date, $orderNumber]) {
            $deliveryId = DB::table('entregas')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'sede_id' => (int) session('active_sede_id'),
                'paciente_rut' => $patientId,
                'usuario_rut' => auth()->id(),
                'fecha_hora' => $date,
                'estado' => 'CONFIRMADA',
                'estado_ficha' => 'RECIENTE',
            ]);
            DB::table('entrega_detalle')->insert([
                'entrega_id' => $deliveryId,
                'lote_id' => $lotId,
                'cantidad' => 2,
            ]);
            DB::table('ordenes_entrega')->insert([
                'entrega_id' => $deliveryId,
                'public_id' => (string) Str::uuid(),
                'numero_orden' => $orderNumber,
                'plantilla' => 'COMPROBANTE_FARMACIA_V1',
            ]);
        }

        $this->getFollowingPaginationRedirects(route('dispensations.deliveries', [
            'buscar' => 'Juan',
            'fecha' => $secondDeliveryDate->toDateString(),
        ]))
            ->assertOk()
            ->assertSee('Juan Pérez Morales')
            ->assertSee('Paciente')
            ->assertSee('ORD-SEARCH-1002')
            ->assertDontSee('ORD-SEARCH-1001');
    }

    public function test_dispensing_allows_partial_deliveries_and_keeps_the_prescription_open_until_complete(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $firstProductId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $secondProductId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $recipeId = $this->createPrescription($patientId, $firstProductId, 2);
        DB::table('receta_detalle')->insert([
            'receta_id' => $recipeId,
            'producto_id' => $secondProductId,
            'cantidad_indicada' => 1,
        ]);
        $todayLotId = DB::table('lotes')->insertGetId([
            'producto_id' => $firstProductId,
            'numero_lote' => 'EXPIRES-TODAY',
            'fecha_vencimiento' => now()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $todayLotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 1,
        ]);

        $stockBefore = DB::table('inventario')->whereIn('lote_id', DB::table('lotes')->whereIn('producto_id', [$firstProductId, $secondProductId])->select('lote_id'))
            ->where('ubicacion_id', $locationId)->sum('cantidad');

        $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $firstProductId, 'cantidad' => 3]],
        ])->assertSessionHasErrors('detalles.0.cantidad');
        $this->assertDatabaseCount('entregas', 0);
        $this->assertSame((float) $stockBefore, (float) DB::table('inventario')
            ->whereIn('lote_id', DB::table('lotes')->whereIn('producto_id', [$firstProductId, $secondProductId])->select('lote_id'))
            ->where('ubicacion_id', $locationId)->sum('cantidad'));

        $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $firstProductId, 'cantidad' => 1]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id');
        $this->assertDatabaseHas('entrega_detalle', ['lote_id' => $todayLotId, 'cantidad' => 1]);
        $this->assertDatabaseHas('recetas', ['receta_id' => $recipeId, 'estado' => 'VIGENTE']);
        $firstDeliveryId = DB::table('entregas')->where('receta_id', $recipeId)->value('entrega_id');
        $firstOrderId = DB::table('ordenes_entrega')->where('entrega_id', $firstDeliveryId)->value('orden_entrega_id');
        $unitCode = DB::table('productos')
            ->join('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.producto_id', $firstProductId)
            ->value('unidades_medida.codigo');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.show', $firstOrderId))
            ->assertOk()
            ->assertSee('CANTIDAD PRESCRITA')
            ->assertSee('SALDO PENDIENTE')
            ->assertSee('1 '.$unitCode);

        $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'detalles' => [
                ['producto_id' => $firstProductId, 'cantidad' => 1],
                ['producto_id' => $secondProductId, 'cantidad' => 1],
            ],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id');
        $this->assertDatabaseHas('recetas', ['receta_id' => $recipeId, 'estado' => 'UTILIZADA']);
    }

    public function test_prescription_quantity_has_no_monthly_cap_but_cannot_be_exceeded(): void
    {
        $patientRut = '123456785';
        $patientId = (int) $patientRut;
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $issuedAt = now();
        $expiresAt = $issuedAt->copy()->addMonths(6);
        $prescribedQuantity = 60;
        $recipeId = $this->createPrescription($patientId, $productId, $prescribedQuantity);
        DB::table('recetas')->where('receta_id', $recipeId)->update([
            'fecha_vencimiento' => $expiresAt->toDateString(),
        ]);
        $treatmentId = DB::table('tratamientos')->insertGetId([
            'paciente_rut' => $patientRut,
            'descripcion' => 'Control de hipertensión — tratamiento prolongado de prueba',
            'nombre' => 'Control de hipertensión',
            'tipo_tratamiento' => 'FARMACOLOGICO',
            'objetivo' => 'Seguimiento farmacológico.',
            'fecha_inicio' => $issuedAt->toDateString(),
            'fecha_termino' => $expiresAt->toDateString(),
            'activo' => true,
            'estado' => 'ACTIVO',
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
        DB::table('recetas')->where('receta_id', $recipeId)->update(['tratamiento_id' => $treatmentId]);
        $this->setProductLocationStock($productId, $locationId, 0, [
            ['LONG-TERM-NO-MONTHLY-CAP', $prescribedQuantity, $expiresAt->toDateString(), 'ACTIVO'],
        ]);
        $patientPublicId = DB::table('pacientes')->where('rut', $patientRut)->value('public_id');
        $storeUrl = $this->signedRecordUrl('dispensations.store', 'pacientes', 'patientPublicId', $patientPublicId);

        $this->post($storeUrl, [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $productId, 'cantidad' => 45]],
        ])->assertRedirect(route('dispensations.index'));

        $optionsUrl = $this->signedRecordUrl(
            'api.v1.dispensations.patient-options',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
        $options = $this->getJson($optionsUrl)
            ->assertOk()
            ->assertJsonPath('recetas.0.detalles.0.cantidad_pendiente', 15);
        $this->assertArrayNotHasKey('es_tratamiento_prolongado', $options->json('recetas.0.detalles.0'));

        $this->from(route('dispensations.index'))->post($storeUrl, [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $productId, 'cantidad' => 16]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHasErrors('detalles.0.cantidad');
        $this->assertSame(1, DB::table('entregas')->where('receta_id', $recipeId)->count());

        $this->post($storeUrl, [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $productId, 'cantidad' => 15]],
        ])->assertRedirect(route('dispensations.index'));
        $this->assertSame(2, DB::table('entregas')->where('receta_id', $recipeId)->count());
        $this->assertSame($prescribedQuantity, (int) DB::table('entrega_detalle')
            ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
            ->where('entregas.receta_id', $recipeId)
            ->where('entregas.estado', 'CONFIRMADA')
            ->sum('entrega_detalle.cantidad'));
    }

    public function test_dispensing_options_show_only_prescriptions_from_the_active_site_without_clinical_history(): void
    {
        $siteAId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $siteBId = DB::table('sedes')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'nombre' => 'Sede remota para opciones',
            'activa' => true,
        ]);
        $patientRut = '123456785';
        $patientPublicId = (string) DB::table('pacientes')->where('rut', $patientRut)->value('public_id');
        $productId = (int) DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        DB::table('productos')->where('producto_id', $productId)->update([
            'imagen_producto' => 'products/dispensation-preview.jpg',
        ]);
        $localRecipeId = $this->createPrescription((int) $patientRut, $productId, 20);
        $remoteProfessionalRut = '199876543';
        $remotePersonaId = DB::table('personas')->insertGetId([
            'rut' => $remoteProfessionalRut,
            'nombres' => 'Profesional',
            'apellido_paterno' => 'Sede',
            'apellido_materno' => 'Remota',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        DB::table('personal_salud')->insert([
            'rut' => $remoteProfessionalRut,
            'persona_id' => $remotePersonaId,
            'sede_id' => $siteBId,
            'creado_at' => now(),
            'tipo_profesional' => 'Químico Farmacéutico',
            'activo' => true,
        ]);
        $remoteRecipeId = $this->createPrescription(
            (int) $patientRut,
            $productId,
            20,
            $siteBId,
            $remoteProfessionalRut
        );
        $localRecipeNumber = (string) DB::table('recetas')->where('receta_id', $localRecipeId)->value('numero_receta');
        $remoteRecipeNumber = (string) DB::table('recetas')->where('receta_id', $remoteRecipeId)->value('numero_receta');

        $roleId = DB::table('roles')->insertGetId([
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'nombre' => 'Operación de dispensación local',
            'descripcion' => 'Acceso operativo sin consulta de antecedentes clínicos',
            'slug' => 'operacion-dispensacion-local',
            'permissions_initialized' => true,
            'activo' => true,
        ]);
        foreach (['patients.view', 'dispensations.view', 'dispensations.create'] as $permission) {
            DB::table('permission_role')->insert([
                'rol_id' => $roleId,
                'permission_id' => DB::table('permissions')->where('slug', $permission)->value('permission_id'),
            ]);
        }
        $userRut = '144444440';
        DB::table('personas')->insert([
            'rut' => $userRut,
            'nombres' => 'Operador',
            'apellido_paterno' => 'Farmacia',
            'apellido_materno' => 'Local',
            'fecha_nacimiento' => '1985-01-01',
        ]);
        DB::table('usuarios')->insert([
            'rut' => $userRut,
            'persona_id' => DB::table('personas')->where('rut', $userRut)->value('persona_id'),
            'public_id' => (string) Str::uuid(),
            'sede_id' => $siteAId,
            'password_hash' => Hash::make('Local-dispensation-options-secret-2026'),
            'activo' => true,
        ]);
        DB::table('usuario_rol')->insert(['usuario_rut' => $userRut, 'rol_id' => $roleId]);

        $this->actingAs(Usuario::query()->findOrFail($userRut));
        $optionsUrl = $this->signedRecordUrl(
            'api.v1.dispensations.patient-options',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
        $optionsResponse = $this->getJson($optionsUrl)
            ->assertOk()
            ->assertJsonCount(1, 'recetas')
            ->assertJsonPath('recetas.0.numero_receta', $localRecipeNumber)
            ->assertJsonPath(
                'recetas.0.detalles.0.imagen_url',
                Storage::disk('public')->url('products/dispensation-preview.jpg')
            )
            ->assertJsonMissing(['numero_receta' => $remoteRecipeNumber])
            ->assertJsonMissingPath('antecedentes_clinicos');
        $this->getJson($optionsResponse->json('recetas.0.detalles.0.fefo_url'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['lotes']);
        $productSearchResponse = $this->getJson(route('dispensations.products.search', ['q' => 'Paracetamol']))
            ->assertOk()
            ->assertJsonPath('0.imagen_url', Storage::disk('public')->url('products/dispensation-preview.jpg'));
        $this->getJson($productSearchResponse->json('0.fefo_url'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonStructure(['lotes']);

        $crossSiteStoreUrl = $this->signedRecordUrl(
            'api.v1.dispensations.store',
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
        $this->postJson($crossSiteStoreUrl, [
            'paciente_rut' => $patientRut,
            'receta_id' => $remoteRecipeId,
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad' => 1,
            ]],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['receta_id']);
        $this->assertDatabaseMissing('entregas', [
            'paciente_rut' => $patientRut,
            'receta_id' => $remoteRecipeId,
        ]);
    }

    public function test_expired_prescriptions_are_hidden_and_cannot_be_dispensed(): void
    {
        $patientRut = '123456785';
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $recipeId = $this->createPrescription((int) $patientRut, $productId, 2);
        DB::table('recetas')->where('receta_id', $recipeId)->update([
            'fecha_emision' => now()->subDays(2)->toDateString(),
            'fecha_vencimiento' => now()->subDay()->toDateString(),
        ]);

        $this->getJson($this->signedPatientUrl('dispensations.patient-options', $patientRut))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonMissing(['receta_id' => $recipeId]);

        $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientRut), [
            'paciente_rut' => $patientRut,
            'receta_id' => $recipeId,
            'detalles' => [['producto_id' => $productId, 'cantidad' => 1]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHasErrors('receta_id');

        $this->assertDatabaseCount('entregas', 0);
    }

    public function test_dispensation_store_link_remains_valid_while_the_form_is_completed(): void
    {
        $patientPublicId = (string) DB::table('pacientes')
            ->where('rut', '123456785')
            ->value('public_id');
        $storeUrl = $this->signedRecordUrl(
            'dispensations.store',
            'pacientes',
            'patientPublicId',
            $patientPublicId,
            [],
            60
        );

        $this->travel(11)->minutes();
        $this->from(route('dispensations.index'))
            ->post($storeUrl, [])
            ->assertRedirect(route('dispensations.index'))
            ->assertSessionHasErrors('paciente_rut');
    }

    public function test_dispensing_shortage_rolls_back_stock_and_delivery_records(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $stockBefore = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id'))
            ->sum('inventario.cantidad');
        $requestedQuantity = (int) $stockBefore + 40;
        $recipeId = $this->createPrescription($patientId, $productId, $requestedQuantity);

        $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'receta_id' => $recipeId,
            'transcripcion_manual' => 1,
            'confirmacion_receta' => 1,
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad' => $requestedQuantity,
                'unidades_por_toma' => 1,
                'duracion_dias' => 1,
                'frecuencia' => '24',
                'cantidad_indicada' => $requestedQuantity,
                'es_sos' => 0,
            ]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHasErrors([
                'detalles.0.cantidad' => 'Sin stock FEFO suficiente en esta sede para completar la dispensación.',
            ]);

        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('notification-toast-error', false)
            ->assertSee('data-notification-persistent="true"', false)
            ->assertSee('Sin stock FEFO suficiente en esta sede para completar la dispensación.')
            ->assertDontSee('Stock insuficiente: faltan')
            ->assertDontSee('Stock insuficiente en vitrina: hay')
            ->assertDontSee('Pendiente según la receta:')
            ->assertDontSee('La transcripción coincide con la receta seleccionada.')
            ->assertDontSee('class="flash flash-error"', false);

        $this->assertDatabaseCount('entregas', 0);
        $stockAfter = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->where('lotes.producto_id', $productId)
            ->where('inventario.ubicacion_id', DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id'))
            ->sum('inventario.cantidad');
        $this->assertEquals($stockBefore, $stockAfter);
    }

    public function test_dispensing_requires_a_valid_prescription(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');

        $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'producto_id' => $productId,
            'cantidad' => 1,
        ])->assertRedirect(route('dispensations.index'))->assertSessionHasErrors('receta_id');

        $this->assertDatabaseCount('entregas', 0);
    }

    public function test_sos_dispensing_can_be_recorded_without_a_prescription(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');
        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('data-toggle-sos-treatment', false)
            ->assertSee('id="receta_id" name="receta_id" data-selected-recipe="" required disabled', false)
            ->assertSee('id="persona_autorizada_id" name="persona_autorizada_id" disabled', false)
            ->assertSee('data-toggle-authorized-person aria-controls="new-authorized-person" aria-expanded="false" disabled', false);
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $productId,
            'numero_lote' => 'SOS-'.uniqid(),
            'fecha_vencimiento' => now()->addYear()->toDateString(),
        ]);
        DB::table('inventario')->insert([
            'lote_id' => $lotId,
            'ubicacion_id' => $locationId,
            'cantidad' => 5,
        ]);

        $this->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'tratamiento_sos' => 1,
            'transcripcion_manual' => 1,
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad' => 2,
            ]],
        ])->assertRedirect(route('dispensations.index'))
            ->assertSessionHas('delivery_order_id');

        $delivery = DB::table('entregas')->first();
        $this->assertNotNull($delivery);
        $this->assertNull($delivery->receta_id);
        $this->assertTrue((bool) $delivery->es_sos);
        $this->assertSame(1, DB::table('entrega_detalle')
            ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->where('entrega_detalle.entrega_id', $delivery->entrega_id)
            ->where('lotes.producto_id', $productId)
            ->where('entrega_detalle.cantidad', 2)
            ->whereNull('entrega_detalle.dosis')
            ->where('entrega_detalle.horario', 'SOS')
            ->where('entrega_detalle.indicaciones', 'Tratamiento SOS')
            ->whereNull('entrega_detalle.cantidad_indicada_snapshot')
            ->whereNull('entrega_detalle.duracion_dias_snapshot')
            ->count());

        $orderId = DB::table('ordenes_entrega')->where('entrega_id', $delivery->entrega_id)->value('orden_entrega_id');
        $this->get(route('dispensations.index'))
            ->assertOk()
            ->assertSee('<strong>SOS</strong>', false)
            ->assertSee('Dispensación de emergencia SOS');
        $this->get($this->signedDeliveryOrderUrl('delivery-orders.receipt', $orderId))
            ->assertOk()
            ->assertSee('Tratamiento SOS')
            ->assertSee('Dispensación de tratamiento SOS')
            ->assertSee('Paracetamol 500 mg');
    }

    public function test_dispensing_is_blocked_when_the_patient_has_no_quota_left(): void
    {
        $patientId = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $recipeId = $this->createPrescription($patientId, $productId, 1);
        $programId = DB::table('programas_salud')->value('programa_id');
        $enrollmentId = DB::table('paciente_programa')->insertGetId([
            'paciente_rut' => $patientId,
            'programa_id' => $programId,
            'fecha_inicio' => now()->subMonth()->toDateString(),
            'fecha_termino' => now()->addMonth()->toDateString(),
            'cobertura' => 'Tratamiento mensual',
            'activo' => true,
        ]);
        DB::table('cuotas_paciente')->insert([
            'paciente_programa_id' => $enrollmentId,
            'producto_id' => $productId,
            'periodo_inicio' => now()->startOfMonth()->toDateString(),
            'periodo_termino' => now()->endOfMonth()->toDateString(),
            'cantidad_autorizada' => 2,
            'cantidad_utilizada' => 2,
        ]);

        $this->from(route('dispensations.index'))->post($this->signedPatientUrl('dispensations.store', $patientId), [
            'paciente_rut' => $patientId,
            'producto_id' => $productId,
            'receta_id' => $recipeId,
            'cantidad' => 1,
        ])->assertRedirect(route('dispensations.index'))->assertSessionHasErrors('detalles.0.cantidad');

        $this->assertDatabaseCount('entregas', 0);
    }

    public function test_transfer_rejects_more_stock_than_available(): void
    {
        $lotId = DB::table('lotes')->where('numero_lote', 'L250821')->value('lote_id');
        $warehouseId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');
        $displayId = DB::table('ubicaciones')->where('tipo', 'VITRINA')->value('ubicacion_id');

        $this->from(route('inventory.index'))->post(route('inventory.transfer'), [
            'lote_id' => $lotId,
            'origen_id' => $warehouseId,
            'destino_id' => $displayId,
            'cantidad' => 5000,
        ])->assertRedirect(route('inventory.index'))->assertSessionHasErrors('cantidad');
    }

    // Impide que el servicio registre un traspaso entre una ubicación y sí misma.
    public function test_inventory_operation_forms_load_lots_for_the_selected_product_only(): void
    {
        $inventory = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->where('inventario.cantidad', '>', 0)
            ->orderBy('productos.producto_id')
            ->first([
                'productos.producto_id',
                'productos.nombre',
                'lotes.lote_id',
                'lotes.public_id as lote_public_id',
                'lotes.numero_lote',
                'ubicaciones.ubicacion_id',
                'ubicaciones.public_id as ubicacion_public_id',
            ]);
        $this->assertNotNull($inventory);

        $this->get(route('inventory.transfer.form'))
            ->assertOk()
            ->assertSee('data-options-url="'.route('inventory.transfer.options').'"', false)
            ->assertDontSee($inventory->numero_lote);
        $this->get(route('inventory.transfer.form', [
            'lote_public_id' => $inventory->lote_public_id,
            'ubicacion_public_id' => $inventory->ubicacion_public_id,
        ]))
            ->assertOk()
            ->assertSee('value="'.$inventory->producto_id.'"', false)
            ->assertSee('data-selected-lot="'.$inventory->lote_id.'"', false)
            ->assertSee('value="'.$inventory->ubicacion_id.'"', false);
        $this->getJson(route('inventory.transfer.options', ['producto_id' => $inventory->producto_id]))
            ->assertOk()
            ->assertJsonFragment(['lote_id' => $inventory->lote_id, 'numero_lote' => $inventory->numero_lote]);

        $this->get(route('inventory.adjust.form'))
            ->assertOk()
            ->assertSee('data-options-url="'.route('inventory.adjust.options').'"', false)
            ->assertDontSee($inventory->numero_lote);
        $this->getJson(route('inventory.adjust.options', ['producto_id' => $inventory->producto_id]))
            ->assertOk()
            ->assertJsonFragment(['lote_id' => $inventory->lote_id, 'numero_lote' => $inventory->numero_lote]);

        $this->getJson(route('api.v1.inventory.options'))
            ->assertOk()
            ->assertJsonCount(0, 'productos')
            ->assertJsonCount(0, 'lotes');
        $this->getJson(route('api.v1.inventory.options', ['producto_id' => $inventory->producto_id]))
            ->assertOk()
            ->assertJsonCount(1, 'productos')
            ->assertJsonFragment(['lote_id' => $inventory->lote_id, 'numero_lote' => $inventory->numero_lote]);
    }

    public function test_multi_line_transfer_rolls_back_every_line_when_one_line_fails(): void
    {
        $source = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->where('inventario.cantidad', '>', 0)
            ->orderBy('inventario.inventario_id')
            ->first([
                'inventario.lote_id',
                'inventario.ubicacion_id as origen_id',
                'inventario.cantidad',
                'lotes.producto_id',
            ]);
        $this->assertNotNull($source);
        $destinationId = DB::table('ubicaciones')->where('ubicacion_id', '!=', $source->origen_id)->value('ubicacion_id');
        $initialSourceStock = (float) $source->cantidad;
        $initialDestinationStock = (float) (DB::table('inventario')
            ->where('lote_id', $source->lote_id)
            ->where('ubicacion_id', $destinationId)
            ->value('cantidad') ?? 0);
        $initialTransferCount = DB::table('traspasos_inventario')->count();

        try {
            app(InventoryOperationService::class)->transfer([
                'detalles' => [
                    [
                        'producto_id' => $source->producto_id,
                        'lote_id' => $source->lote_id,
                        'origen_id' => $source->origen_id,
                        'destino_id' => $destinationId,
                        'cantidad' => 1,
                    ],
                    [
                        'producto_id' => $source->producto_id,
                        'lote_id' => $source->lote_id,
                        'origen_id' => $source->origen_id,
                        'destino_id' => $destinationId,
                        'cantidad' => $initialSourceStock,
                    ],
                ],
            ], (string) Auth::id());
            $this->fail('Se esperaba que la segunda línea fuera rechazada por stock insuficiente.');
        } catch (ValidationException) {
            // La segunda línea falla y debe revertir el movimiento de la primera.
        }

        $this->assertSame($initialSourceStock, (float) DB::table('inventario')
            ->where('lote_id', $source->lote_id)
            ->where('ubicacion_id', $source->origen_id)
            ->value('cantidad'));
        $this->assertSame($initialDestinationStock, (float) (DB::table('inventario')
            ->where('lote_id', $source->lote_id)
            ->where('ubicacion_id', $destinationId)
            ->value('cantidad') ?? 0));
        $this->assertSame($initialTransferCount, DB::table('traspasos_inventario')->count());
    }

    public function test_inventory_operation_service_rejects_self_transfers(): void
    {
        $lotId = DB::table('lotes')->where('numero_lote', 'L250821')->value('lote_id');
        $locationId = DB::table('ubicaciones')->where('tipo', 'BODEGA')->value('ubicacion_id');

        $this->expectException(ValidationException::class);
        app(InventoryOperationService::class)->transfer([
            'lote_id' => $lotId,
            'origen_id' => $locationId,
            'destino_id' => $locationId,
            'cantidad' => 1,
            'observacion' => 'No debe registrarse',
        ], (string) Auth::id());
    }

    public function test_technician_is_denied_administration_and_the_attempt_is_audited(): void
    {
        $technicianId = '101111111';
        $this->insertCanonicalIdentity($technicianId, 'Técnico', 'De Prueba', 'Técnico');
        DB::table('usuarios')->insert([
            'rut' => $technicianId,
            'persona_id' => DB::table('personas')->where('rut', $technicianId)->value('persona_id'),
            'password_hash' => bcrypt('UnaClaveSegura!2026'),
            'activo' => true,
        ]);
        $roleId = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->insert(['usuario_rut' => $technicianId, 'rol_id' => $roleId]);

        $this->actingAs(Usuario::findOrFail($technicianId))
            ->get(route('modules.show', 'administracion'))
            ->assertForbidden()
            ->assertSee('No fue posible mostrar el contenido solicitado.');

        $this->assertDatabaseHas('auditoria', [
            'usuario_rut' => $technicianId,
            'accion' => 'ACCESO_DENEGADO',
            'resultado' => 'RECHAZADO',
        ]);
    }

    private function insertCanonicalIdentity(
        string $rut,
        string $nombres,
        string $apellidoPaterno,
        string $apellidoMaterno,
        ?string $fechaNacimiento = null
    ): void {
        DB::table('personas')->insert([
            'rut' => $rut,
            'nombres' => $nombres,
            'apellido_paterno' => $apellidoPaterno,
            'apellido_materno' => $apellidoMaterno,
            'fecha_nacimiento' => $fechaNacimiento,
        ]);
    }

    private function createPrescription(
        int $patientId,
        int $productId,
        int $quantity,
        ?int $siteId = null,
        ?string $professionalRut = null
    ): int
    {
        $prescriptionId = DB::table('recetas')->insertGetId([
            'paciente_rut' => $patientId,
            'profesional_rut' => $professionalRut ?? DB::table('personal_salud')->value('rut'),
            'numero_receta' => 'REC-DELIVERY-'.uniqid(),
            'fecha_emision' => now()->toDateString(),
            'fecha_vencimiento' => now()->addMonth()->toDateString(),
            'tipo_receta' => 'ESTANDAR',
            'estado' => 'VIGENTE',
            'sede_id' => $siteId ?? DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
        DB::table('receta_detalle')->insert([
            'receta_id' => $prescriptionId,
            'producto_id' => $productId,
            'cantidad_indicada' => $quantity,
        ]);

        return $prescriptionId;
    }

    /**
     * @param  array<int, array{0: string, 1: int, 2: string, 3: string}>  $lots
     * @return array<int, int>
     */
    private function setProductLocationStock(int $productId, int $locationId, int $minimum, array $lots): array
    {
        $existingLotIds = DB::table('lotes')->where('producto_id', $productId)->pluck('lote_id');
        DB::table('inventario')
            ->where('ubicacion_id', $locationId)
            ->whereIn('lote_id', $existingLotIds)
            ->update(['cantidad' => 0]);
        DB::table('stock_minimos_ubicacion')->updateOrInsert(
            ['producto_id' => $productId, 'ubicacion_id' => $locationId],
            ['stock_minimo' => $minimum]
        );

        $createdLotIds = [];
        foreach ($lots as [$lotNumber, $quantity, $expiry, $status]) {
            $lotId = DB::table('lotes')->insertGetId([
                'producto_id' => $productId,
                'numero_lote' => $lotNumber,
                'fecha_vencimiento' => $expiry,
                'estado' => $status,
            ]);
            $createdLotIds[] = $lotId;
            if ($quantity > 0) {
                DB::table('inventario')->insert([
                    'lote_id' => $lotId,
                    'ubicacion_id' => $locationId,
                    'cantidad' => $quantity,
                ]);
            }
        }

        return $createdLotIds;
    }

    private function signedRecordUrl(
        string $routeName,
        string $section,
        string $parameter,
        string $publicId,
        array $additionalParameters = [],
        ?int $expiresAfterMinutes = null
    ): string {
        $request = request();
        $request->setUserResolver(static fn () => auth()->user());
        $request->setLaravelSession(app('session.store'));

        return app(RecordAccessService::class)->signedRoute(
            $routeName,
            $section,
            $publicId,
            [$parameter => $publicId] + $additionalParameters,
            $request,
            $expiresAfterMinutes
        );
    }

    private function signedProductUrl(string $routeName, int $productId, array $query = []): string
    {
        $productPublicId = (string) DB::table('productos')
            ->where('producto_id', $productId)
            ->value('public_id');

        return $this->signedRecordUrl(
            $routeName,
            'productos',
            'productPublicId',
            $productPublicId,
            $query
        );
    }

    private function signedPatientUrl(string $routeName, string|int $patientRut): string
    {
        $patientPublicId = (string) DB::table('pacientes')
            ->where('rut', $patientRut)
            ->value('public_id');

        return $this->signedRecordUrl(
            $routeName,
            'pacientes',
            'patientPublicId',
            $patientPublicId
        );
    }

    private function signedDeliveryOrderUrl(string $routeName, int $orderId, ?int $detailId = null): string
    {
        $orderPublicId = (string) DB::table('ordenes_entrega')
            ->where('orden_entrega_id', $orderId)
            ->value('public_id');
        $parameters = [];
        if ($detailId !== null) {
            $parameters['detailPublicId'] = (string) DB::table('entrega_detalle')
                ->where('entrega_detalle_id', $detailId)
                ->value('public_id');
        }

        return $this->signedRecordUrl(
            $routeName,
            'entregas',
            'orderPublicId',
            $orderPublicId,
            $parameters
        );
    }

    public function test_alert_history_filters_and_excel_export_use_the_same_results_and_columns(): void
    {
        $product = DB::table('productos')->where('numero_serie', 'MED-002')->firstOrFail();
        $sedeId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $lotId = DB::table('lotes')->insertGetId([
            'producto_id' => $product->producto_id,
            'numero_lote' => 'ALERT-HISTORY-EXCEL-LOT',
            'fecha_vencimiento' => today()->addYear()->toDateString(),
            'estado' => 'ACTIVO',
        ]);
        $targetDate = today()->subDays(2)->setTime(10, 15, 0);
        $targetAlertId = DB::table('alertas')->insertGetId([
            'tipo_alerta' => 'STOCK_CRITICO',
            'producto_id' => $product->producto_id,
            'lote_id' => $lotId,
            'responsable_rut' => Auth::id(),
            'sede_id' => $sedeId,
            'mensaje' => 'Alerta del historial filtrado.',
            'fecha_generacion' => $targetDate,
            'atendida' => false,
        ]);
        DB::table('historial_alertas')->insert([
            'alerta_id' => $targetAlertId,
            'usuario_rut' => Auth::id(),
            'tipo_evento' => 'SEGUIMIENTO',
            'estado_anterior' => 'ACTIVA',
            'estado_nuevo' => 'EN_SEGUIMIENTO',
            'responsable_anterior_rut' => Auth::id(),
            'responsable_nuevo_rut' => Auth::id(),
            'descripcion' => '=HYPERLINK("https://example.invalid")',
            'created_at' => $targetDate,
        ]);

        $otherAlertId = DB::table('alertas')->insertGetId([
            'tipo_alerta' => 'STOCK_BAJO',
            'sede_id' => $sedeId,
            'mensaje' => 'Alerta fuera del filtro.',
            'fecha_generacion' => now(),
            'atendida' => false,
        ]);
        DB::table('historial_alertas')->insert([
            'alerta_id' => $otherAlertId,
            'usuario_rut' => Auth::id(),
            'tipo_evento' => 'SEGUIMIENTO',
            'descripcion' => 'Otro evento que no debe exportarse.',
            'created_at' => now(),
        ]);

        $filters = [
            'fecha' => $targetDate->toDateString(),
            'producto_id' => $product->producto_id,
            'lote_id' => $lotId,
            'realizada_por' => Auth::id(),
        ];

        $this->getFollowingPaginationRedirects(route('alerts.history', $filters))
            ->assertOk()
            ->assertSee('Producto')
            ->assertSee('Lote')
            ->assertSee('Realizada por')
            ->assertSee('ALERT-HISTORY-EXCEL-LOT')
            ->assertSee('HYPERLINK')
            ->assertDontSee('Otro evento que no debe exportarse.');

        $export = $this->get(route('alerts.history.export', $filters))
            ->assertDownload('historial-alertas.xlsx');
        $content = $export->streamedContent();
        $rows = $this->readXlsxRows($content);
        $this->assertSame([
            'Fecha y hora',
            'Tipo de alerta',
            'Producto',
            'Lote',
            'Acción',
            'Realizada por',
            'Responsable anterior',
            'Responsable asignado',
            'Responsable actual',
            'Detalle del evento',
        ], $rows[0]);

        $workbookText = $this->textFromXlsx($content);
        $this->assertStringContainsString('ALERT-HISTORY-EXCEL-LOT', $workbookText);
        $this->assertStringContainsString("'=HYPERLINK", $workbookText);
        $this->assertStringNotContainsString('Otro evento que no debe exportarse.', $workbookText);
        $this->assertStringNotContainsString((string) Auth::id(), $workbookText);
    }

    private function readXlsxRows(string $content): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cefam-test-xlsx-');
        if ($path === false || file_put_contents($path, $content) === false) {
            throw new \RuntimeException('No fue posible preparar el archivo Excel de prueba.');
        }

        $reader = new Reader;
        $rows = [];

        try {
            $reader->open($path);
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
                break;
            }
        } finally {
            $reader->close();
            if (is_file($path) && ! unlink($path)) {
                throw new \RuntimeException('No fue posible limpiar el archivo Excel de prueba.');
            }
        }

        return $rows;
    }

    private function textFromXlsx(string $content): string
    {
        return implode(' ', array_merge(...$this->readXlsxRows($content)));
    }

    private function assertInstitutionalSpreadsheetStyle(string $content): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cefam-style-xlsx-');
        if ($path === false) {
            throw new \RuntimeException('No fue posible preparar el archivo Excel de estilos.');
        }

        $archive = new \ZipArchive;
        $archiveOpened = false;

        try {
            if (file_put_contents($path, $content) === false || $archive->open($path) !== true) {
                throw new \RuntimeException('No fue posible abrir el archivo Excel de estilos.');
            }
            $archiveOpened = true;
            $worksheet = $archive->getFromName('xl/worksheets/sheet1.xml');
            $styles = $archive->getFromName('xl/styles.xml');

            $this->assertIsString($worksheet);
            $this->assertIsString($styles);
            $this->assertStringContainsString('autoFilter', $worksheet);
            $this->assertStringContainsString('ySplit="1"', $worksheet);
            $this->assertStringContainsString('<b/>', $styles);
            $this->assertStringContainsString('FF0B5578', $styles);
            $this->assertStringContainsString('FFFFFFFF', $styles);
        } finally {
            if ($archiveOpened) {
                $archive->close();
            }
            if (is_file($path) && ! unlink($path)) {
                throw new \RuntimeException('No fue posible limpiar el archivo Excel de estilos.');
            }
        }
    }
}
