<?php

namespace App\Services\Inventory;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\Sedes\SedeContext;

class InventoryOperationOptionsService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function transferLotsForProduct(int $productId): Collection
    {
        return $this->sedeContext->scope(DB::table('productos'), 'productos.sede_id')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->whereColumn('ubicaciones.sede_id', 'productos.sede_id')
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
        $lots = $this->sedeContext->scope(DB::table('productos'), 'productos.sede_id')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoinSub(
                DB::table('inventario')
                    ->join('ubicaciones as stock_locations', 'stock_locations.ubicacion_id', '=', 'inventario.ubicacion_id')
                    ->join('lotes as stock_lots', 'stock_lots.lote_id', '=', 'inventario.lote_id')
                    ->join('productos as stock_products', 'stock_products.producto_id', '=', 'stock_lots.producto_id')
                    ->whereColumn('stock_locations.sede_id', 'stock_products.sede_id')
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

        $stocksByLot = $this->sedeContext->scope(DB::table('productos'), 'productos.sede_id')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->whereColumn('ubicaciones.sede_id', 'productos.sede_id')
            ->whereIn('lotes.lote_id', $lots->pluck('lote_id'))
            ->get([
                'lotes.lote_id',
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
