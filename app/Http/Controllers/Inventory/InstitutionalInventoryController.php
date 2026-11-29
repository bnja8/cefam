<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InstitutionalInventoryController extends Controller
{
    public function __invoke(Request $request, SedeContext $sedeContext): View
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('inventory.view_consolidated'), 403);

        $filters = $request->validate([
            'buscar' => ['nullable', 'string', 'max:120'],
        ]);
        $sites = DB::table('sedes')
            ->where('activa', true)
            ->orderBy('nombre')
            ->get(['sede_id', 'nombre']);
        $products = DB::table('productos')
            ->leftJoin('unidades_medida as base_unit', 'base_unit.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->when($filters['buscar'] ?? null, fn ($query, $term) => $query->where('productos.nombre', 'like', '%'.$term.'%'))
            ->selectRaw('MIN(productos.producto_id) as producto_id')
            ->addSelect([
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'base_unit.codigo as unidad_base',
            ])
            ->groupBy('productos.nombre', 'productos.numero_serie', 'productos.unidad_base_inventario_id', 'base_unit.codigo')
            ->orderBy('productos.nombre')
            ->paginate(40, ['*'], 'productos_page')
            ->withQueryString();

        $siteIds = $sites->pluck('sede_id');
        $stockRows = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('productos.activo', true)
            ->whereIn('ubicaciones.sede_id', $siteIds)
            ->whereColumn('ubicaciones.sede_id', 'productos.sede_id')
            ->where('lotes.estado', 'ACTIVO')
            ->where('lotes.fecha_vencimiento', '>=', today()->toDateString())
            ->where('inventario.cantidad', '>', 0)
            ->groupBy('productos.nombre', 'productos.numero_serie', 'productos.unidad_base_inventario_id', 'ubicaciones.sede_id')
            ->get([
                'productos.nombre',
                'productos.numero_serie',
                'productos.unidad_base_inventario_id',
                'ubicaciones.sede_id',
                DB::raw('SUM(inventario.cantidad) as cantidad'),
            ])
            ->groupBy(fn (object $row): string => $this->productKey($row));

        $products->getCollection()->transform(function (object $product) use ($stockRows, $sites): object {
            $bySite = $stockRows->get($this->productKey($product), collect())->keyBy('sede_id');
            $product->stock_by_site = $sites->mapWithKeys(static fn (object $site): array => [
                $site->sede_id => (float) ($bySite->get($site->sede_id)->cantidad ?? 0),
            ]);
            $product->network_total = $product->stock_by_site->sum();

            return $product;
        });

        $alerts = DB::table('alertas')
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
                'base_unit.codigo as unidad_base',
            ]);
        abort_unless($product, 404);

        $stockBySite = DB::table('inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->join('sedes', 'sedes.sede_id', '=', 'ubicaciones.sede_id')
            ->where('productos.activo', true)
            ->where('sedes.activa', true)
            ->whereColumn('ubicaciones.sede_id', 'productos.sede_id')
            ->where('productos.nombre', $product->nombre)
            ->where('productos.numero_serie', $product->numero_serie)
            ->where('productos.unidad_base_inventario_id', $product->unidad_base_inventario_id)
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
        ]);
    }
}
