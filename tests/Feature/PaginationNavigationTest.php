<?php
// Propósito: Verifica una conducta funcional o estructural y protege una regla frente a regresiones.

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\Pagination\PaginationLinks;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PaginationNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.administrator_initial_password' => 'pagination-tests-admin-secret-2026']);
        $this->seed();
        $roleId = DB::table('usuario_rol')->where('usuario_rut', '12345674')->value('rol_id');
        $permissionIds = DB::table('permissions')
            ->whereIn('slug', [
                'inventory.view',
                'inventory.products.view',
                'patients.view',
                'reports.view',
                'users.view',
            ])
            ->pluck('permission_id');
        DB::table('permission_role')->insertOrIgnore(
            $permissionIds->map(static fn (int $permissionId): array => [
                    'rol_id' => $roleId,
                    'permission_id' => $permissionId,
                ])->all()
        );
        $this->actingAs(Usuario::query()->findOrFail('12345674'));
    }

    public function test_legacy_catalog_page_urls_redirect_to_the_friendly_route_and_keep_allowed_filters(): void
    {
        $this->get('/inventario/catalogo?catalog_page=3&buscar=paracetamol&tipo=MEDICAMENTO&interno=1')
            ->assertRedirect(route('inventory.catalog.page', [
                'page' => 3,
                'buscar' => 'paracetamol',
                'tipo' => 'MEDICAMENTO',
            ]));
    }

    public function test_page_one_is_normalized_to_the_base_route(): void
    {
        $this->get('/inventario/catalogo/pagina/1?catalog_page=1&buscar=paracetamol')
            ->assertRedirect(route('inventory.catalog', ['buscar' => 'paracetamol']));
    }

    public function test_institutional_dashboard_uses_the_base_path_for_its_first_page(): void
    {
        $this->get('/?pagina_sedes=1&periodo_red=30')
            ->assertRedirect(route('dashboard', ['periodo_red' => 30]));
    }

    public function test_friendly_page_urls_remove_legacy_page_query_parameters(): void
    {
        $this->get('/inventario/catalogo/pagina/3?page=3&buscar=paracetamol')
            ->assertRedirect(route('inventory.catalog.page', [
                'page' => 3,
                'buscar' => 'paracetamol',
            ]));
    }

    public function test_friendly_route_supplies_the_page_number_to_database_pagination(): void
    {
        $this->get('/inventario/catalogo/pagina/2?buscar=paracetamol')
            ->assertOk()
            ->assertViewHas('catalogProducts', static fn ($paginator): bool => $paginator->currentPage() === 2)
            ->assertViewHas('filters', static fn (array $filters): bool => $filters['buscar'] === 'paracetamol');
    }

    public function test_database_pagination_uses_the_fixed_page_size(): void
    {
        $this->get('/inventario/catalogo')
            ->assertOk()
            ->assertViewHas('catalogProducts', static fn ($paginator): bool => $paginator->perPage() === 20)
            ->assertDontSee('data-pagination-size', false);
    }

    public function test_old_page_size_query_is_removed_from_friendly_urls(): void
    {
        $this->get('/inventario/catalogo?catalog_per_page=50')
            ->assertRedirect(route('inventory.catalog'));
        $this->get('/inventario/catalogo/pagina/2?catalog_per_page=50')
            ->assertRedirect(route('inventory.catalog.page', ['page' => 2]));
        $this->get('/inventario/pagina/2?per_page=10')
            ->assertRedirect(route('inventory.index.page', ['page' => 2]));
        $this->get('/inventario?per_page=10')
            ->assertRedirect(route('inventory.index'));
    }

    public function test_inventory_api_returns_friendly_links_and_a_shared_pagination_fragment(): void
    {
        $categoryId = DB::table('categorias_producto')->value('categoria_id');
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        $siteId = (int) DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');

        foreach (range(1, 11) as $index) {
            DB::table('productos')->insert([
                'sede_id' => $siteId,
                'numero_serie' => 'PAGINATION-API-'.$index,
                'nombre' => 'Paginación API '.str_pad((string) $index, 2, '0', STR_PAD_LEFT),
                'categoria_id' => $categoryId,
                'unidad_base_inventario_id' => $baseUnitId,
                'activo' => true,
            ]);
        }

        $response = $this->getJson(route('inventory.api.index', [
            'buscar' => 'PAGINATION-API',
            'page' => 2,
        ]))->assertOk()
            ->assertJsonPath('per_page', 20)
            ->assertJsonPath('current_page', 2)
            ->assertJsonPath('total', 11)
            ->assertJsonPath('links.current', route('inventory.index.page', [
                'page' => 2,
                'buscar' => 'PAGINATION-API',
            ]))
            ->assertJsonPath('links.first', route('inventory.index', [
                'buscar' => 'PAGINATION-API',
            ]));

        $this->assertStringContainsString('data-pagination-listing="inventory.index.page"', $response->json('pagination_html'));
        $this->assertStringContainsString('data-pagination-driver="inventory-api"', $response->json('pagination_html'));
    }

    public function test_inventory_api_removes_an_old_page_size_query(): void
    {
        $this->getJson(route('inventory.api.index', ['per_page' => 10, 'buscar' => 'PAGINATION-API']))
            ->assertRedirect(route('inventory.api.index', ['buscar' => 'PAGINATION-API']));
    }

    public function test_administration_module_uses_the_friendly_pagination_route(): void
    {
        $this->get(route('modules.show.page', [
            'module' => 'administracion',
            'page' => 2,
            'estado' => 'activo',
        ]))
            ->assertOk()
            ->assertViewHas('rows', static fn ($rows): bool => $rows->currentPage() === 2)
            ->assertViewHas('filters', static fn (array $filters): bool => $filters['estado'] === 'activo');
    }

    public function test_administration_search_context_keeps_personal_search_out_of_the_url(): void
    {
        $response = $this->get(route('modules.show', [
            'module' => 'administracion',
            'buscar' => 'RutPersonalNoDebeSerVisible',
        ]))->assertRedirect();
        $location = $response->headers->get('Location');

        $this->assertIsString($location);
        $this->assertStringContainsString('search_context=', $location);
        $this->assertStringNotContainsString('buscar=', $location);
        $this->assertStringNotContainsString('RutPersonalNoDebeSerVisible', $location);
        $this->get($location)->assertOk();
    }

    public function test_sensitive_clinical_search_terms_are_replaced_with_a_session_context(): void
    {
        $response = $this->get('/pacientes?buscar=PacientePrivadoDePrueba');

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertIsString($location);
        $this->assertStringContainsString('search_context=', $location);
        $this->assertStringNotContainsString('buscar=', $location);
        $this->assertStringNotContainsString('PacientePrivadoDePrueba', $location);

        $this->get($location)->assertOk();
    }

    public function test_partial_pagination_request_returns_only_the_requested_listing_container(): void
    {
        $this->get('/inventario/catalogo/pagina/2', [
            'X-Pagination-Listing' => 'inventory.catalog.catalog_page',
            'Accept' => 'text/html',
        ])
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertSee('data-record-list="inventory.catalog.catalog_page"', false)
            ->assertDontSee('<!DOCTYPE html>', false);
    }

    public function test_partial_kardex_pagination_skips_other_list_queries_and_returns_only_its_container(): void
    {
        $queries = [];
        DB::listen(static function (QueryExecuted $query) use (&$queries): void {
            $queries[] = $query->sql;
        });

        $this->get(route('reports.kardex.archived.page', ['page' => 2]), [
            'X-Pagination-Listing' => 'reports.kardex.archived_page',
            'Accept' => 'text/html',
        ])
            ->assertOk()
            ->assertSee('data-record-list="reports.kardex.archived_page"', false)
            ->assertDontSee('data-pagination-listing="reports.kardex.page"', false)
            ->assertDontSee('data-pagination-listing="reports.kardex.reconciliation_page"', false);

        $this->assertFalse(collect($queries)->contains(
            static fn (string $sql): bool => str_contains(strtolower($sql), 'movimientos_inventario')
        ));
    }

    public function test_pagination_links_use_named_routes_and_only_allowed_filters(): void
    {
        $request = Request::create('/inventario/catalogo/pagina/2?buscar=Paracetamol&interno=1');
        $route = new RoutingRoute('GET', 'inventario/catalogo/pagina/{page}', static fn () => null);
        $route->name('inventory.catalog.page');
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);
        $originalRequest = $this->app['request'];
        $this->app->instance('request', $request);
        $paginator = new LengthAwarePaginator(
            range(11, 20),
            30,
            10,
            2,
            ['path' => $request->url(), 'pageName' => 'catalog_page'],
        );

        try {
            $this->assertSame(
                route('inventory.catalog.page', ['page' => 3, 'buscar' => 'Paracetamol']),
                app(PaginationLinks::class)->url($paginator, 3),
            );
        } finally {
            $this->app->instance('request', $originalRequest);
        }
    }

    public function test_invalid_friendly_page_numbers_are_not_accepted(): void
    {
        $this->get('/inventario/catalogo/pagina/0')->assertNotFound();
        $this->get('/inventario/catalogo/pagina/1000001')->assertNotFound();
    }

    public function test_query_pagination_rejects_multiple_page_parameter_names(): void
    {
        $this->get('/inventario/catalogo?page=2&catalog_page=3')->assertBadRequest();
    }
}
