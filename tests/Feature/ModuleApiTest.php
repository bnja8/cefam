<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ModuleApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'Module-api-test-secret-2026']);
        $this->seed();
        $testAdministratorRoleId = DB::table('roles')->insertGetId([
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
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
        $this->withSession([
            'active_sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
    }

    public function test_inventory_and_supply_json_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/inventory')->assertUnauthorized();
        $this->getJson('/api/v1/supplies/shipments')->assertUnauthorized();
    }

    public function test_inventory_transfer_options_remain_role_restricted(): void
    {
        $user = Usuario::where('rut', '12345674')->firstOrFail();
        $this->actingAs($user);
        $technicianRoleId = DB::table('roles')->where('nombre', 'Técnico Farmacéutico')->value('rol_id');
        DB::table('usuario_rol')->where('usuario_rut', $user->getAuthIdentifier())->update(['rol_id' => $technicianRoleId]);

        $this->getJson('/api/v1/inventory/options')
            ->assertOk()
            ->assertJsonPath('puede_traspasar', false)
            ->assertJsonCount(0, 'traspasos');
    }

    public function test_inventory_list_and_product_detail_are_json(): void
    {
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $productPublicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');
        $productDetailUrl = $this->signedRecordUrl(
            'api.v1.inventory.show',
            'productos',
            $productPublicId,
            'productPublicId'
        );

        $this->getJson('/api/v1/inventory?buscar=Paracetamol')
            ->assertOk()
            ->assertJsonStructure(['data', 'current_page', 'last_page'])
            ->assertJsonPath('data.0.medicamento_id', (int) $productId);

        $this->getJson($productDetailUrl)
            ->assertOk()
            ->assertJsonStructure(['data' => ['producto', 'lotes', 'stock_por_ubicacion', 'stock_disponible']])
            ->assertJsonPath('data.producto.producto_id', $productId);
    }

    public function test_prescription_can_link_an_existing_treatment_for_the_same_patient_atomically(): void
    {
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $patientRut = DB::table('pacientes')->where('rut', '123456785')->value('rut');
        $patientPublicId = (string) DB::table('pacientes')->where('rut', $patientRut)->value('public_id');
        $prescriptionStoreUrl = $this->signedRecordUrl(
            'api.v1.prescriptions.store',
            'pacientes',
            $patientPublicId,
            'patientPublicId'
        );
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        $professionalRut = '12345674';
        DB::table('personal_salud')->insert([
            'rut' => $professionalRut,
            'persona_id' => DB::table('personas')->where('rut', $professionalRut)->value('persona_id'),
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'tipo_profesional' => 'Médico Cirujano',
            'creado_at' => now(),
            'activo' => true,
            'sede_id' => $siteId,
            'usuario_rut' => $professionalRut,
        ]);
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $treatmentId = DB::table('tratamientos')->insertGetId([
            'paciente_rut' => $patientRut,
            'descripcion' => 'Tratamiento para receta API',
            'nombre' => 'Plan de prueba API',
            'tipo_tratamiento' => 'FARMACOLOGICO',
            'objetivo' => 'Seguimiento farmacológico de prueba.',
            'fecha_inicio' => now()->toDateString(),
            'fecha_termino' => now()->addMonth()->toDateString(),
            'activo' => true,
            'estado' => 'ACTIVO',
            'sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
        $startDate = now()->toDateString();
        $endDate = now()->addMonth()->toDateString();

        $response = $this->postJson($prescriptionStoreUrl, [
            'paciente_rut' => $patientRut,
            'profesional_rut' => $professionalRut,
            'numero_receta' => 'REC-TREATMENT-API-001',
            'fecha_emision' => $startDate,
            'fecha_vencimiento' => $endDate,
            'tipo_receta' => 'ESTANDAR',
            'tratamiento_id' => $treatmentId,
            'detalles' => [[
                'producto_id' => $productId,
                'cantidad_indicada' => 14,
                'unidades_por_toma' => 1,
                'duracion_dias' => 7,
                'frecuencia' => 'Cada 12 horas',
            ]],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.message', 'Receta registrada y vinculada al plan seleccionado.')
            ->assertJsonPath('data.tratamiento_id', $treatmentId);
        $this->assertDatabaseHas('recetas', [
            'receta_id' => $response->json('data.receta_id'),
            'paciente_rut' => $patientRut,
            'tratamiento_id' => $treatmentId,
        ]);
    }

    public function test_inventory_catalog_product_edit_categories_and_locations_use_json(): void
    {
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $productId = DB::table('productos')->where('numero_serie', 'MED-001')->value('producto_id');
        $productPublicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');
        $catalogProductUrl = $this->signedRecordUrl(
            'api.v1.inventory.catalog.show',
            'productos',
            $productPublicId,
            'productPublicId'
        );

        $this->getJson('/api/v1/inventory/catalog')
            ->assertOk()
            ->assertJsonStructure(['data' => ['data']]);
        $this->getJson('/api/v1/inventory/catalog/options')
            ->assertOk()
            ->assertJsonStructure(['data' => ['categorias', 'dosageForms', 'measurementUnits']]);
        $this->getJson($catalogProductUrl)
            ->assertOk()
            ->assertJsonStructure(['data' => ['product', 'categories', 'ingredients', 'presentations']]);
        $catalogCategoryId = DB::table('categorias_producto')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $this->postJson('/api/v1/inventory/catalog', [
            'codigo_producto' => 'API-CATALOG-ITEM',
            'nombre' => 'Insumo de catálogo API',
            'categoria_id' => $catalogCategoryId,
            'tipo_producto' => 'INSUMO_CLINICO',
            'unidad_base_inventario_id' => $baseUnitId,
            'presentaciones' => [],
        ])->assertCreated()
            ->assertJsonStructure(['message', 'producto_id']);
        $this->assertDatabaseHas('productos', ['numero_serie' => 'API-CATALOG-ITEM']);

        $categoryResponse = $this->postJson('/api/v1/inventory/categories', [
            'nombre_categoria' => 'Categoría API',
            'descripcion_categoria' => 'Prueba de catálogo',
        ])->assertCreated();
        $categoryId = $categoryResponse->json('categoria_id');
        $categoryPublicId = (string) DB::table('categorias_producto')->where('categoria_id', $categoryId)->value('public_id');
        $categoryShowUrl = $this->signedRecordUrl(
            'api.v1.inventory.categories.show',
            'catalogo',
            $categoryPublicId,
            'categoryPublicId'
        );
        $categoryUpdateUrl = $this->signedRecordUrl(
            'api.v1.inventory.categories.update',
            'catalogo',
            $categoryPublicId,
            'categoryPublicId'
        );
        $this->getJson('/api/v1/inventory/categories')->assertOk()->assertJsonStructure(['data' => ['data']]);
        $this->getJson($categoryShowUrl)
            ->assertOk()
            ->assertJsonPath('data.nombre', 'Categoría API');
        $this->putJson($categoryUpdateUrl, [
            'nombre_categoria' => 'Categoría API editada',
            'descripcion_categoria' => 'Actualizada',
        ])->assertOk();

        $locationResponse = $this->postJson('/api/v1/inventory/locations', [
            'nombre' => 'Ubicación API',
            'tipo' => 'BODEGA',
            'descripcion' => 'Prueba de ubicaciones',
        ])->assertCreated();
        $locationId = $locationResponse->json('ubicacion_id');
        $locationPublicId = (string) DB::table('ubicaciones')->where('ubicacion_id', $locationId)->value('public_id');
        $locationShowUrl = $this->signedRecordUrl(
            'api.v1.inventory.locations.show',
            'catalogo',
            $locationPublicId,
            'locationPublicId'
        );
        $locationUpdateUrl = $this->signedRecordUrl(
            'api.v1.inventory.locations.update',
            'catalogo',
            $locationPublicId,
            'locationPublicId'
        );
        $this->getJson('/api/v1/inventory/locations')->assertOk()->assertJsonStructure(['data' => ['data'], 'types']);
        $this->getJson($locationShowUrl)
            ->assertOk()
            ->assertJsonPath('data.typeLocked', false);
        $this->putJson($locationUpdateUrl, [
            'nombre' => 'Ubicación API editada',
            'tipo' => 'BODEGA',
            'descripcion' => 'Actualizada',
        ])->assertOk();
    }

    public function test_supply_list_and_request_operation_return_json(): void
    {
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $this->withSession([
            'active_sede_id' => DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id'),
        ]);
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');

        $this->getJson('/api/v1/supplies/shipments')->assertOk()->assertJsonStructure(['data' => ['data']]);
        $this->getJson('/api/v1/supplies/requests')->assertOk()->assertJsonStructure(['data' => ['data']]);

        $response = $this->postJson('/api/v1/supplies/requests', [
            'motivo' => 'Reposición de prueba.',
            'detalles' => [['producto_id' => $productId, 'cantidad_solicitada' => 6]],
        ])->assertCreated()
            ->assertJsonStructure(['message', 'solicitud_id', 'public_id', 'detail_url']);
        $requestId = $response->json('solicitud_id');

        $this->getJson($response->json('detail_url'))
            ->assertOk()
            ->assertJsonStructure(['data' => ['solicitud', 'detalles']])
            ->assertJsonPath('data.detalles.0.producto_id', $productId);

        $this->assertDatabaseHas('solicitud_reposicion_detalle', [
            'producto_id' => $productId,
            'cantidad_solicitada' => 6,
        ]);
    }

    public function test_inventory_adjustment_operation_uses_server_validation_and_returns_json(): void
    {
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $inventory = DB::table('inventario')->first();

        $this->postJson('/api/v1/inventory/adjustments', [
            'lote_id' => $inventory->lote_id,
            'ubicacion_id' => $inventory->ubicacion_id,
            'tipo_ajuste' => 'ENTRADA',
            'cantidad' => 2,
            'motivo' => 'Conteo de prueba',
        ])->assertCreated()
            ->assertJsonStructure(['message', 'solicitud_ajuste_id']);

        $this->postJson('/api/v1/inventory/adjustments', [
            'lote_id' => $inventory->lote_id,
            'ubicacion_id' => $inventory->ubicacion_id,
            'tipo_ajuste' => 'INVALIDO',
            'cantidad' => 0,
            'motivo' => '',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['tipo_ajuste', 'cantidad', 'motivo']);
    }

    public function test_legacy_inventory_receipt_api_is_disabled_to_prevent_untracked_stock_ingress(): void
    {
        $this->actingAs(Usuario::where('rut', '12345674')->firstOrFail());
        $productId = DB::table('productos')->where('numero_serie', 'MED-002')->value('producto_id');
        $locationId = DB::table('ubicaciones')->value('ubicacion_id');
        $lotNumber = 'API-RECEIPT-'.uniqid();

        $this->postJson('/api/v1/inventory/receipts', [
            'producto_id' => $productId,
            'ubicacion_id' => $locationId,
            'numero_lote' => $lotNumber,
            'fecha_fabricacion' => now()->subMonth()->toDateString(),
            'fecha_vencimiento' => now()->addYear()->toDateString(),
            'cantidad' => 4,
            'origen' => 'Proveedor de prueba',
            'documento_recepcion' => 'API-TEST',
        ])->assertStatus(410)
            ->assertJsonPath('recepcion_url', route('api.v1.supplies.shipments.store'));

        $this->assertDatabaseMissing('lotes', ['numero_lote' => $lotNumber]);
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
