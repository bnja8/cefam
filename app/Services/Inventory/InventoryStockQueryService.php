<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Inventory;

use App\Services\Sedes\SedeContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventoryStockQueryService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function products(
        ?string $term = null,
        ?string $globalTerm = null,
        ?int $categoryId = null,
        ?string $psychotropic = null
    ): LengthAwarePaginator {
        return $this->productStockQuery($term, $globalTerm, $categoryId, $psychotropic)
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'));
    }

    // Resume cuántos productos tienen existencias disponibles.

    public function productSummary(): object
    {
        $sedeId = $this->sedeContext->currentSedeId();
        $query = DB::table('productos')
            ->leftJoin('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->leftJoin('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->leftJoin('ubicaciones as summary_locations', function (JoinClause $join) use ($sedeId): void {
                $join->on('summary_locations.ubicacion_id', '=', 'inventario.ubicacion_id');
                if ($sedeId !== null) {
                    $join->where('summary_locations.sede_id', '=', $sedeId);
                } else {
                    $join->whereRaw('1 = 0');
                }
            });

        return $query
            ->selectRaw(
                "COUNT(DISTINCT CASE WHEN summary_locations.ubicacion_id IS NOT NULL AND productos.activo = 1 AND lotes.estado = 'ACTIVO' AND lotes.fecha_vencimiento >= ? AND inventario.cantidad > 0 THEN productos.producto_id END) as productos_con_existencia",
                [today()->toDateString()]
            )
            ->first();
    }

    // Obtiene las ubicaciones disponibles para las métricas de inventario.

    public function locations(): Collection
    {
        return $this->sedeContext->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre']);
    }

    public function categories(): Collection
    {
        return DB::table('categorias_producto')
            ->orderBy('nombre')
            ->get(['categoria_id', 'nombre']);
    }

    // Obtiene detalle de un producto con existencias y sus lotes paginados.

    private function productStockQuery(
        ?string $term,
        ?string $globalTerm = null,
        ?int $categoryId = null,
        ?string $psychotropic = null
    ): Builder {
        $sedeId = $this->sedeContext->currentSedeId();
        $applySearchTerm = function (Builder $query, string $term): Builder {
            $searchTerm = '%'.trim($term).'%';
            $sedeId = $this->sedeContext->currentSedeId();

            return $query->where(function ($search) use ($searchTerm, $sedeId) {
                $search->where('productos.numero_serie', 'like', $searchTerm)
                    ->orWhere('productos.nombre', 'like', $searchTerm)
                    ->orWhereExists(function ($commercialName) use ($searchTerm) {
                        $commercialName->selectRaw('1')
                            ->from('productos_nombres_comerciales')
                            ->whereColumn('productos_nombres_comerciales.producto_id', 'productos.producto_id')
                            ->where('productos_nombres_comerciales.nombre', 'like', $searchTerm);
                    })
                    ->orWhere('categorias_producto.nombre', 'like', $searchTerm)
                    ->orWhereExists(function ($matchingStock) use ($searchTerm, $sedeId) {
                        $matchingStock->selectRaw('1')
                            ->from('lotes as search_lots')
                            ->leftJoin('inventario as search_inventory', 'search_inventory.lote_id', '=', 'search_lots.lote_id')
                            ->leftJoin('ubicaciones as search_locations', 'search_locations.ubicacion_id', '=', 'search_inventory.ubicacion_id')
                            ->whereColumn('search_lots.producto_id', 'productos.producto_id')
                            ->when($sedeId !== null, fn ($siteQuery) => $siteQuery->where('search_locations.sede_id', $sedeId), fn ($siteQuery) => $siteQuery->whereRaw('1 = 0'))
                            ->where(function ($lotSearch) use ($searchTerm) {
                                $lotSearch->where('search_lots.numero_lote', 'like', $searchTerm)
                                    ->orWhere('search_locations.nombre', 'like', $searchTerm);
                            });
                    })
                    ->orWhereExists(function ($barcode) use ($searchTerm) {
                        $barcode->selectRaw('1')
                            ->from('productos_codigo_barra')
                            ->whereColumn('productos_codigo_barra.producto_id', 'productos.producto_id')
                            ->where('productos_codigo_barra.activo', true)
                            ->where('productos_codigo_barra.codigo_barra', 'like', $searchTerm);
                    });
            });
        };

        $query = DB::table('productos')
            ->join('categorias_producto', 'categorias_producto.categoria_id', '=', 'productos.categoria_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoin('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->leftJoin('inventario', function (JoinClause $join) use ($sedeId): void {
                $join->on('inventario.lote_id', '=', 'lotes.lote_id')
                    ->whereExists(function (Builder $query) use ($sedeId): void {
                        $query->selectRaw('1')
                            ->from('ubicaciones as inventory_site_locations')
                            ->whereColumn('inventory_site_locations.ubicacion_id', 'inventario.ubicacion_id')
                            ->when($sedeId !== null, fn ($siteQuery) => $siteQuery->where('inventory_site_locations.sede_id', $sedeId), fn ($siteQuery) => $siteQuery->whereRaw('1 = 0'));
                    });
            })
            ->leftJoin('ubicaciones', function (JoinClause $join) use ($sedeId): void {
                $join->on('ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                    ->when($sedeId !== null, fn ($siteJoin) => $siteJoin->where('ubicaciones.sede_id', $sedeId), fn ($siteJoin) => $siteJoin->whereRaw('1 = 0'));
            });
        // Products and categories are shared master data; only each product's stock joins are limited to the active site's locations.

        return $query
            ->when($term !== null && trim($term) !== '', fn ($query) => $applySearchTerm($query, $term))
            ->when($globalTerm !== null && trim($globalTerm) !== '', fn ($query) => $applySearchTerm($query, $globalTerm))
            ->when($categoryId !== null, fn ($query) => $query->where('productos.categoria_id', $categoryId))
            ->when($psychotropic === 'si', fn ($query) => $query->where('productos.tipo_control_legal', 'PSICOTROPICO'))
            // "No" includes products without a legal-control type and those controlled as something other than a psychotropic.
            ->when($psychotropic === 'no', fn ($query) => $query->where(function ($query): void {
                $query->whereNull('productos.tipo_control_legal')
                    ->orWhere('productos.tipo_control_legal', '!=', 'PSICOTROPICO');
            }))
            ->select([
                'productos.producto_id',
                'productos.public_id',
                'productos.numero_serie as codigo_producto',
                'productos.nombre as producto',
                'productos.imagen_producto',
                'productos.activo',
                'productos.es_controlado',
                'productos.tipo_control_legal',
                'categorias_producto.nombre as categoria',
                'base_units.codigo as unidad_base_codigo',
            ])
            ->selectSub($this->nearestExpiringLotSubquery('numero_lote'), 'proximo_lote')
            ->selectSub($this->nearestExpiringLotSubquery('fecha_vencimiento'), 'proximo_vencimiento')
            ->selectRaw('COALESCE(SUM(inventario.cantidad), 0) as cantidad_total')
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN productos.activo = 1 AND lotes.estado = 'ACTIVO' AND lotes.fecha_vencimiento >= ? THEN inventario.cantidad ELSE 0 END), 0) as cantidad_disponible",
                [today()->toDateString()]
            )
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN lotes.fecha_vencimiento < ? THEN inventario.cantidad ELSE 0 END), 0) as cantidad_vencida',
                [today()->toDateString()]
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN lotes.fecha_vencimiento >= ? AND (productos.activo = 0 OR lotes.estado <> 'ACTIVO') THEN inventario.cantidad ELSE 0 END), 0) as cantidad_bloqueada",
                [today()->toDateString()]
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN productos.activo = 1 AND ubicaciones.tipo = 'BODEGA' AND lotes.estado = 'ACTIVO' AND lotes.fecha_vencimiento >= ? THEN inventario.cantidad ELSE 0 END), 0) as stock_bodega",
                [today()->toDateString()]
            )
            ->selectRaw(
                "COALESCE(SUM(CASE WHEN productos.activo = 1 AND ubicaciones.tipo = 'VITRINA' AND lotes.estado = 'ACTIVO' AND lotes.fecha_vencimiento >= ? THEN inventario.cantidad ELSE 0 END), 0) as stock_vitrina",
                [today()->toDateString()]
            )
            ->selectRaw('COUNT(DISTINCT CASE WHEN inventario.inventario_id IS NOT NULL THEN lotes.lote_id END) as cantidad_lotes')
            ->groupBy('productos.producto_id', 'productos.public_id', 'productos.numero_serie', 'productos.nombre', 'productos.activo', 'productos.es_controlado', 'productos.tipo_control_legal', 'categorias_producto.nombre', 'base_units.codigo')
            ->orderByDesc('productos.producto_id');
    }

    // Encuentra el lote activo con existencias cuyo vencimiento futuro sea más cercano.

    private function nearestExpiringLotSubquery(string $column): Builder
    {
        $today = today()->toDateString();
        $sedeId = $this->sedeContext->currentSedeId();

        return DB::table('lotes as upcoming_lots')
            ->whereColumn('upcoming_lots.producto_id', 'productos.producto_id')
            ->where('upcoming_lots.estado', 'ACTIVO')
            ->where('upcoming_lots.fecha_vencimiento', '>=', $today)
            ->whereExists(function (Builder $query) use ($sedeId) {
                $query->selectRaw('1')
                    ->from('inventario as upcoming_inventory')
                    ->join('ubicaciones as upcoming_locations', 'upcoming_locations.ubicacion_id', '=', 'upcoming_inventory.ubicacion_id')
                    ->whereColumn('upcoming_inventory.lote_id', 'upcoming_lots.lote_id')
                    ->when($sedeId !== null, fn ($siteQuery) => $siteQuery->where('upcoming_locations.sede_id', $sedeId), fn ($siteQuery) => $siteQuery->whereRaw('1 = 0'))
                    ->where('upcoming_inventory.cantidad', '>', 0);
            })
            ->orderBy('upcoming_lots.fecha_vencimiento')
            ->orderBy('upcoming_lots.lote_id')
            ->limit(1)
            ->select("upcoming_lots.{$column}");
    }

    // Calcula existencias por ubicación y alertas de stock.
}
