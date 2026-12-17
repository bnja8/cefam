<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\InventorySearchRequest;
use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Inventory\InventoryStockService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\Pagination\PaginationLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class InventoryController extends Controller
{
    public function index(
        InventorySearchRequest $request,
        InventoryStockService $inventory,
        StockAlertService $alerts,
        RecordAccessService $recordAccess
    ): View {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);

        $filters = $request->validated();
        $canManageCatalog = $user->hasPermission('inventory.products.manage');
        $canViewProductCatalog = $user->hasPermission('inventory.products.view');
        $canManageCategories = $user->hasPermission('inventory.catalog.manage');
        $canViewCategories = $user->hasPermission('inventory.catalog.view');
        $productStock = $inventory->products(
            $filters['buscar'] ?? null,
            $filters['buscar_global'] ?? null,
            isset($filters['categoria_id']) ? (int) $filters['categoria_id'] : null,
            $filters['psicotropico'] ?? null
        )
            ->withQueryString();
        $productStock->getCollection()->each(function (object $product) use ($recordAccess, $request): void {
            if (! is_string($product->public_id) || $product->public_id === '') {
                $product->stock_url = null;

                return;
            }

            $product->stock_url = $recordAccess->signedRoute(
                'products.stock', 'productos', (string) $product->public_id,
                ['productPublicId' => $product->public_id], $request
            );
        });
        $stockSummary = $inventory->productSummary();
        $lowStockCount = $user->hasPermission('alerts.view')
            ? $alerts->lowStockLocationCount()
            : 0;
        $locations = $canViewCategories ? $inventory->locations() : collect();

        return view('inventory.index', [
            'screen' => 'stock',
            'productStock' => $productStock,
            'stockSummary' => $stockSummary,
            'filters' => $filters,
            'canViewProductCatalog' => $canViewProductCatalog,
            'canManageCatalog' => $canManageCatalog,
            'canViewCategories' => $canViewCategories,
            'canManageCategories' => $canManageCategories,
            'canRequestAdjustments' => $user->hasPermission('inventory.adjust.request'),
            'canTransferStock' => $user->hasPermission('inventory.transfer'),
            'locations' => $locations,
            'categories' => $inventory->categories(),
            'lowStockCount' => $lowStockCount,
        ]);
    }

    public function apiIndex(
        InventorySearchRequest $request,
        InventoryStockService $inventory,
        RecordAccessService $recordAccess,
        PaginationLinks $paginationLinks
    ): JsonResponse {
        $filters = $request->validated();
        $products = $inventory->products(
            $filters['buscar'] ?? null,
            $filters['buscar_global'] ?? null,
            isset($filters['categoria_id']) ? (int) $filters['categoria_id'] : null,
            $filters['psicotropico'] ?? null
        )
            ->withQueryString()
            ->through(function ($product) use ($request, $recordAccess): array {
                $publicId = (string) $product->public_id;
                $recordUrls = $publicId === '' ? [
                    'url' => null,
                    'lots_url' => null,
                    'fefo_url' => null,
                    'stock_url' => null,
                ] : [
                    'url' => $recordAccess->signedRoute('api.v1.inventory.show', 'productos', $publicId, ['productPublicId' => $publicId], $request),
                    'lots_url' => $recordAccess->signedRoute('api.v1.inventory.lots', 'productos', $publicId, ['productPublicId' => $publicId], $request),
                    'fefo_url' => $recordAccess->signedRoute('api.v1.inventory.fefo', 'productos', $publicId, ['productPublicId' => $publicId], $request),
                    'stock_url' => $recordAccess->signedRoute('products.stock', 'productos', $publicId, ['productPublicId' => $publicId], $request),
                ];

                return [
                    'medicamento_id' => (int) $product->producto_id,
                    'public_id' => $publicId,
                    'codigo' => $product->codigo_producto,
                    'nombre' => $product->producto,
                    'imagen_url' => $product->imagen_producto
                        ? Storage::disk('public')->url($product->imagen_producto)
                        : null,
                    'stock_total' => (float) $product->cantidad_disponible,
                    'stock_fisico' => (float) $product->cantidad_total,
                    'stock_vencido' => (float) $product->cantidad_vencida,
                    'stock_bloqueado' => (float) $product->cantidad_bloqueada,
                    'stock_bodega' => (float) $product->stock_bodega,
                    'stock_vitrina' => (float) $product->stock_vitrina,
                    'unidad_base' => $product->unidad_base_codigo,
                    'cantidad_lotes' => (int) $product->cantidad_lotes,
                    'es_psicotropico' => $product->tipo_control_legal === 'PSICOTROPICO',
                    'proximo_lote' => $product->proximo_lote,
                    'proximo_vencimiento' => $product->proximo_vencimiento,
                    'estado' => ! $product->activo
                        ? 'PRODUCTO_INACTIVO'
                        : ((float) $product->cantidad_disponible > 0 ? 'DISPONIBLE' : 'SIN_STOCK'),
                    'url' => $recordUrls['url'],
                    'lotes_url' => $recordUrls['lots_url'],
                    'fefo_url' => $recordUrls['fefo_url'],
                    'existencias_url' => $recordUrls['stock_url'],
                ];
            });

        $payload = $products->toArray();
        $payload['links'] = [
            'first' => $paginationLinks->url($products, 1),
            'last' => $paginationLinks->url($products, $products->lastPage()),
            'prev' => $products->onFirstPage() ? null : $paginationLinks->url($products, $products->currentPage() - 1),
            'next' => $products->hasMorePages() ? $paginationLinks->url($products, $products->currentPage() + 1) : null,
            'current' => $paginationLinks->url($products, $products->currentPage()),
        ];
        $payload['pagination_html'] = view('components.record-pagination', [
            'paginator' => $products,
            'driver' => 'inventory-api',
        ])->render();

        return response()->json($payload);
    }

    public function apiProductLots(string $productPublicId, InventoryStockService $inventory): JsonResponse
    {
        $productId = $this->productId($productPublicId);
        $data = $inventory->apiProductLots($productId);
        abort_unless($data, 404);

        return response()->json($data);
    }

    public function apiFefoLots(string $productPublicId, InventoryStockService $inventory): JsonResponse
    {
        app(SedeContext::class)->writeSedeId();
        $productId = DB::table('productos')->where('public_id', $productPublicId)
            ->where('activo', true)
            ->value('producto_id');
        abort_unless($productId, 404);
        $data = $inventory->fefoLots($productId);
        abort_unless($data, 404);

        return response()->json($data)->header('Cache-Control', 'no-store, private');
    }

    public function apiProductDetail(string $productPublicId, InventoryStockService $inventory): JsonResponse
    {
        $productId = $this->productId($productPublicId);
        $data = $inventory->productStock($productId);
        abort_unless($data, 404);

        return response()->json([
            'data' => [
                'producto' => $data['product'],
                'presentaciones' => $data['presentations'],
                'lotes' => $data['lots'],
                'stock_por_ubicacion' => $data['stockByLocation'],
                'stock_total' => $data['totalQuantity'],
                'stock_disponible' => $data['availableQuantity'],
                'cantidad_lotes' => $data['lotCount'],
            ],
        ]);
    }

    public function productStock(
        string $productPublicId,
        InventoryStockService $inventory,
        RecordAccessService $recordAccess,
        SedeContext $sedeContext,
    ): View {
        $productId = $this->productId($productPublicId);
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        $data = $inventory->productStock($productId);
        abort_unless($data, 404);
        $sedeId = $sedeContext->currentSedeId($user);
        $lots = $data['lots'];
        return view('inventory.product-stock', [
            ...$data,
            'hasStockSite' => $sedeId !== null,
            'canTransferStock' => $user->hasRoutePermissions('inventory.transfer.form'),
            'canManageCatalog' => $user->hasPermission('inventory.products.manage'),
            'canManageStockLimits' => $user->hasPermission('inventory.limits.manage'),
            'stockLimitsUrl' => $recordAccess->signedRoute('products.stock-limits.update', 'productos', $productPublicId, ['productPublicId' => $productPublicId]),
            'editUrl' => $recordAccess->signedRoute('products.edit', 'productos', $productPublicId, ['productPublicId' => $productPublicId]),
        ]);
    }

    private function productId(string $publicId): int
    {
        $id = DB::table('productos')->where('public_id', $publicId)->value('producto_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
