<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\SaveProductRequest;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\Catalog\ProductCatalogService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ProductController extends Controller
{
    public function index(Request $request, AuditLogger $audit, ProductCatalogService $catalog, RecordAccessService $recordAccess): View|JsonResponse
    {
        $this->authorizePermission('inventory.products.view', $audit, 'productos');
        $user = Auth::user();
        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'tipo' => ['nullable', 'in:MEDICAMENTO,INSUMO_CLINICO,DISPOSITIVO_MEDICO'],
            'categoria_id' => ['nullable', 'integer', 'min:1'],
            'controlado' => ['nullable', 'in:si,no'],
        ]);
        $products = $catalog->catalogPage($filters['buscar'] ?? null, $filters)->withQueryString();
        $routePrefix = $request->routeIs('api.*') || $request->expectsJson() ? 'api.v1.' : '';
        $products->getCollection()->each(function (object $product) use ($recordAccess, $request, $routePrefix, $user): void {
            if (! is_string($product->public_id) || $product->public_id === '') {
                $product->edit_url = null;

                return;
            }
            if ($user instanceof Usuario && $user->hasPermission('inventory.products.manage')) {
                $routeName = $routePrefix === '' ? 'products.edit' : 'api.v1.inventory.catalog.show';
                $product->edit_url = $recordAccess->signedRoute(
                    $routeName,
                    'productos',
                    (string) $product->public_id,
                    ['productPublicId' => $product->public_id],
                    $request
                );
            }
        });

        if ($request->expectsJson()) {
            return response()->json(['data' => $products]);
        }

        return view('inventory.index', [
            'screen' => 'catalog',
            'catalogProducts' => $products,
            'filters' => $filters,
            'categories' => app(SedeContext::class)->scope(DB::table('categorias_producto'))
                ->orderBy('nombre')->get(['categoria_id', 'nombre']),
            'canViewCatalog' => $user instanceof Usuario && $user->hasPermission('inventory.products.view'),
            'canManageCatalog' => $user instanceof Usuario && $user->hasPermission('inventory.products.manage'),
            'canManageCategories' => $user instanceof Usuario
                && $user->hasPermission('inventory.catalog.manage'),
        ]);
    }

    public function create(Request $request, AuditLogger $audit, ProductCatalogService $catalog): View|JsonResponse
    {
        $this->authorizePermission('inventory.products.manage', $audit, 'productos');
        $user = Auth::user();
        $options = [
            'categorias' => app(SedeContext::class)->scope(DB::table('categorias_producto'))->orderBy('nombre')->get(['categoria_id', 'nombre']),
            'presentaciones' => [],
            'commercialPresentations' => [],
            ...$catalog->formOptions(),
        ];

        if ($request->expectsJson()) {
            return response()->json(['data' => $options]);
        }

        return view('inventory.index', [
            'screen' => 'product-create',
            'categories' => $options['categorias'],
            'presentations' => $options['presentaciones'],
            'canManageCatalog' => $user instanceof Usuario && $user->hasPermission('inventory.products.manage'),
            'canManageCategories' => $user instanceof Usuario
                && $user->hasPermission('inventory.catalog.manage'),
            ...[
                'dosageForms' => $options['dosageForms'],
                'measurementUnits' => $options['measurementUnits'],
            ],
        ]);
    }

    // Registra un producto con sus relaciones de catálogo.
    public function store(SaveProductRequest $request, ProductCatalogService $catalog, RecordAccessService $recordAccess): RedirectResponse|JsonResponse
    {
        $productId = $catalog->create($request->validated(), $request->boolean('es_controlado'));
        $publicId = (string) DB::table('productos')->where('producto_id', $productId)->value('public_id');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Producto agregado al catálogo.',
                'producto_id' => $productId,
                'public_id' => $publicId,
                'edit_url' => $recordAccess->signedRoute(
                    $request->routeIs('api.*') ? 'api.v1.inventory.catalog.show' : 'products.edit',
                    'productos',
                    $publicId,
                    ['productPublicId' => $publicId],
                    $request
                ),
            ], 201);
        }

        return redirect()->route('inventory.catalog')->with('status', 'Producto agregado al catálogo.');
    }

    public function edit(Request $request, string $productPublicId, AuditLogger $audit, ProductCatalogService $catalog, RecordAccessService $recordAccess): View|JsonResponse
    {
        $productId = $this->productId($productPublicId);
        $this->authorizePermission('inventory.products.manage', $audit, 'productos', $productId);
        $data = $catalog->editData($productId);
        $updateRoute = $request->routeIs('api.*') || $request->expectsJson() ? 'api.v1.inventory.catalog.update' : 'products.update';
        $data['updateUrl'] = $recordAccess->signedRoute(
            $updateRoute,
            'productos',
            $productPublicId,
            ['productPublicId' => $productPublicId],
            $request
        );

        if ($request->expectsJson()) {
            return response()->json(['data' => $data]);
        }

        return view('inventory.product-edit', $data);
    }

    // Actualiza el producto y mantiene sus relaciones consistentes.
    public function update(
        SaveProductRequest $request,
        string $productPublicId,
        ProductCatalogService $catalog
    ): RedirectResponse|JsonResponse {
        $productId = $this->productId($productPublicId);
        $catalog->update(
            $productId,
            $request->validated(),
            $request->boolean('es_controlado'),
            $request->boolean('activo')
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Datos del producto actualizados.', 'producto_id' => $productId]);
        }

        return redirect()->route('inventory.catalog')->with('status', 'Datos del producto actualizados.');
    }

    private function productId(string $publicId): int
    {
        $id = app(SedeContext::class)->scope(DB::table('productos'), 'productos.sede_id')
            ->where('public_id', $publicId)->value('producto_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
