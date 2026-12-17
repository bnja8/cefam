<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Inventory;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\Sedes\SedeContext;

class InventoryOperationOptionsService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function transferLotsForProduct(int $productId): Collection
    {
        $sedeId = $this->sedeContext->currentSedeId();
        if ($sedeId === null) return collect();

        return DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('ubicaciones.sede_id', $sedeId)
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.producto_id', $productId)
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('inventario.cantidad', '>', 0)
            ->where('lotes.fecha_vencimiento', '>=', now()->toDateString())
            ->orderBy('lotes.fecha_vencimiento')
            ->get([
                'lotes.lote_id',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'ubicaciones.ubicacion_id',
                'ubicaciones.nombre as ubicacion',
                'inventario.cantidad',
                'base_units.codigo as unidad_base_codigo',
            ]);
    }

    public function adjustmentLotsForProduct(int $productId): Collection
    {
        $sedeId = $this->sedeContext->currentSedeId();
        if ($sedeId === null) return collect();

        $lots = DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoinSub(
                DB::table('inventario')
                    ->join('ubicaciones as stock_locations', 'stock_locations.ubicacion_id', '=', 'inventario.ubicacion_id')
                    ->where('stock_locations.sede_id', $sedeId)
                    ->select('inventario.lote_id')
                    ->selectRaw('SUM(inventario.cantidad) as existencia_total')
                    ->groupBy('inventario.lote_id'),
                'stock_lote',
                'stock_lote.lote_id',
                '=',
                'lotes.lote_id'
            )
            ->where('productos.producto_id', $productId)
            ->where('productos.activo', true)
            ->orderBy('lotes.fecha_vencimiento')
            ->get([
                'lotes.lote_id',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'lotes.estado as estado_lote',
                'base_units.codigo as unidad_base_codigo',
                DB::raw('COALESCE(stock_lote.existencia_total, 0) as existencia_total'),
            ]);

        $stocksByLot = DB::table('inventario')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->where('ubicaciones.sede_id', $sedeId)
            ->whereIn('inventario.lote_id', $lots->pluck('lote_id'))
            ->get([
                'inventario.lote_id',
                'inventario.ubicacion_id',
                'inventario.cantidad',
                'ubicaciones.nombre as ubicacion',
            ])
            ->groupBy('lote_id');

        return $lots->map(function (object $lot) use ($stocksByLot): array {
            $stockRows = $stocksByLot->get($lot->lote_id, collect());

            return [
                ... (array) $lot,
                'existencia_por_ubicacion' => $stockRows->mapWithKeys(
                    fn (object $stock): array => [(string) $stock->ubicacion_id => (float) $stock->cantidad]
                )->all(),
                'ubicaciones' => $stockRows->map(fn (object $stock): array => [
                    'ubicacion_id' => (int) $stock->ubicacion_id,
                    'nombre' => $stock->ubicacion,
                    'cantidad' => (float) $stock->cantidad,
                ])->values()->all(),
            ];
        });
    }
}
