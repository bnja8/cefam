<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class InstitutionalInventoryController extends Controller
{
    public function __invoke(Request $request, SedeContext $sedeContext): View
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('inventory.view_consolidated'), 403);

        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:100'],
            'categoria_id' => ['nullable', 'integer', 'exists:categorias_producto,categoria_id'],
            'psicotropico' => ['nullable', Rule::in(['si', 'no'])],
        ]);
        $sites = DB::table('sedes')
            ->where('activa', true)
            ->orderBy('nombre')
            ->get(['sede_id', 'nombre']);
        $siteIds = $sites->pluck('sede_id');
        $categories = DB::table('categorias_producto')
            ->orderBy('nombre')
            ->get(['categoria_id', 'nombre']);
        $products = DB::table('productos')
            ->join('categorias_producto', 'categorias_producto.categoria_id', '=', 'productos.categoria_id')
            ->leftJoin('unidades_medida as base_unit', 'base_unit.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->when($filters['buscar'] ?? null, fn ($query, $term) => $query->where(function ($query) use ($term): void {
                $query->where('productos.nombre', 'like', '%'.$term.'%')
                    ->orWhere('productos.numero_serie', 'like', '%'.$term.'%');
            }))
            ->when($filters['categoria_id'] ?? null, fn ($query, $categoryId) => $query->where('productos.categoria_id', $categoryId))
            ->when(($filters['psicotropico'] ?? null) === 'si', fn ($query) => $query->where('productos.tipo_control_legal', 'PSICOTROPICO'))
            ->when(($filters['psicotropico'] ?? null) === 'no', fn ($query) => $query->where(function ($query): void {
                $query->whereNull('productos.tipo_control_legal')
                    ->orWhere('productos.tipo_control_legal', '!=', 'PSICOTROPICO');
            }))
            ->selectRaw('MIN(productos.producto_id) as producto_id')
            ->addSelect([
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'base_unit.codigo as unidad_base',
                'productos.categoria_id',
                'categorias_producto.nombre as categoria',
                'productos.tipo_control_legal',
            ])
            ->groupBy(
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'base_unit.codigo',
                'productos.categoria_id',
                'categorias_producto.nombre',
                'productos.tipo_control_legal'
            )
            ->orderBy('productos.nombre')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('productos_page'), ['*'], 'productos_page')
            ->withQueryString();

        $today = today()->toDateString();
        $stockRows = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('productos.activo', true)
            ->whereIn('ubicaciones.sede_id', $siteIds)
            ->groupBy(
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'productos.categoria_id',
                'productos.tipo_control_legal'
            )
            ->select([
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'productos.categoria_id',
                'productos.tipo_control_legal',
            ])
            ->selectRaw('COALESCE(SUM(inventario.cantidad), 0) as cantidad_total')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN lotes.fecha_vencimiento >= ? AND lotes.estado = ? AND inventario.cantidad > 0 THEN inventario.cantidad ELSE 0 END), 0) as cantidad_disponible',
                [$today, 'ACTIVO']
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN lotes.fecha_vencimiento < ? AND inventario.cantidad > 0 THEN inventario.cantidad ELSE 0 END), 0) as cantidad_vencida',
                [$today]
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN lotes.fecha_vencimiento >= ? AND lotes.estado <> 'ACTIVO' AND inventario.cantidad > 0 THEN inventario.cantidad ELSE 0 END), 0) as cantidad_bloqueada",
                [$today]
            )
            ->selectRaw(
                'MIN(CASE WHEN lotes.fecha_vencimiento >= ? AND lotes.estado = ? AND inventario.cantidad > 0 THEN lotes.fecha_vencimiento END) as proximo_vencimiento',
                [$today, 'ACTIVO']
            )
            ->selectRaw('COUNT(DISTINCT CASE WHEN inventario.inventario_id IS NOT NULL THEN lotes.lote_id END) as cantidad_lotes')
            ->get()
            ->keyBy(fn (object $row): string => $this->productKey($row));

        $products->getCollection()->transform(function (object $product) use ($stockRows): object {
            $stock = $stockRows->get($this->productKey($product));
            $product->cantidad_total = (float) ($stock->cantidad_total ?? 0);
            $product->cantidad_disponible = (float) ($stock->cantidad_disponible ?? 0);
            $product->cantidad_vencida = (float) ($stock->cantidad_vencida ?? 0);
            $product->cantidad_bloqueada = (float) ($stock->cantidad_bloqueada ?? 0);
            $product->proximo_vencimiento = $stock->proximo_vencimiento ?? null;
            $product->cantidad_lotes = (int) ($stock->cantidad_lotes ?? 0);

            return $product;
        });

        $alerts = DB::table('alertas')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'alertas.ubicacion_id')
            ->whereIn('ubicaciones.sede_id', $siteIds)
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->whereNull('resuelta_at')
            ->where('atendida', false)
            ->count();
        $expiringLots = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->whereIn('ubicaciones.sede_id', $siteIds)
            ->where('inventario.cantidad', '>', 0)
            ->where('lotes.estado', 'ACTIVO')
            ->whereBetween('lotes.fecha_vencimiento', [today()->toDateString(), today()->addDays(30)->toDateString()])
            ->distinct()
            ->count('lotes.lote_id');
        $quarantinedProducts = DB::table('remesa_detalle')
            ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id')
            ->whereIn('remesas.sede_id', $siteIds)
            ->where('remesa_detalle.cantidad_cuarentena', '>', 0)
            ->distinct()
            ->count('remesa_detalle.producto_id');

        return view('inventory.institutional', [
            'sites' => $sites,
            'products' => $products,
            'filters' => $filters,
            'categories' => $categories,
            'criticalProducts' => $alerts,
            'expiringLots' => $expiringLots,
            'quarantinedProducts' => $quarantinedProducts,
        ]);
    }

    public function productSites(Request $request, int $productId): View
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('inventory.view_consolidated'), 403);

        $product = DB::table('productos')
            ->leftJoin('unidades_medida as base_unit', 'base_unit.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.producto_id', $productId)
            ->where('productos.activo', true)
            ->first([
                'productos.producto_id',
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'productos.categoria_id',
                'productos.tipo_control_legal',
                'productos.activo',
                'base_unit.codigo as unidad_base',
            ]);
        abort_unless($product?->activo, 404);

        $stockBySite = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->join('sedes', 'sedes.sede_id', '=', 'ubicaciones.sede_id')
            ->where('productos.activo', true)
            ->where('sedes.activa', true)
            ->where('productos.nombre', $product->nombre)
            ->where('productos.numero_serie', $product->numero_serie)
            ->where('productos.unidad_base_inventario_id', $product->unidad_base_inventario_id)
            ->where('productos.categoria_id', $product->categoria_id)
            ->where('productos.tipo_control_legal', $product->tipo_control_legal)
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->where('inventario.cantidad', '>', 0)
            ->groupBy('sedes.sede_id', 'sedes.nombre')
            ->orderBy('sedes.nombre')
            ->get([
                'sedes.sede_id',
                'sedes.nombre',
                DB::raw('SUM(inventario.cantidad) as cantidad'),
            ]);

        return view('inventory.institutional-product-sites', [
            'product' => $product,
            'stockBySite' => $stockBySite,
        ]);
    }

    private function productKey(object $product): string
    {
        return implode('|', [
            (string) $product->nombre,
            (string) ($product->numero_serie ?? ''),
            (string) ($product->unidad_base_inventario_id ?? ''),
            (string) ($product->categoria_id ?? ''),
            (string) ($product->tipo_control_legal ?? ''),
        ]);
    }
}
