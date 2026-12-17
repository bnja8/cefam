<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Alerts;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use App\Services\Sedes\SedeContext;

class StockAlertService
{
    public function __construct(
        private readonly StockThresholdAlertService $stockAlerts,
        private readonly StockExpiryAlertService $expiryAlerts,
        private readonly StockReplenishmentService $replenishment,
        private readonly SedeContext $sedeContext
    ) {}

    public function check(int $lotId, int $locationId): void
    {
        $sedeId = $this->sedeContext->writeSedeId();
        DB::transaction(function () use ($lotId, $locationId, $sedeId): void {
            $lot = DB::table('lotes')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->where('lotes.lote_id', $lotId)
                ->where('productos.activo', true)
                ->lockForUpdate()
                ->first([
                    'lotes.producto_id',
                    'productos.nombre as producto',
                    DB::raw($sedeId.' as sede_id'),
                    'lotes.numero_lote',
                    'lotes.fecha_vencimiento',
                ]);
            if (! $lot) {
                throw new ModelNotFoundException('No se encontró el lote solicitado.');
            }

            $location = DB::table('ubicaciones')
                ->where('ubicacion_id', $locationId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['nombre']);
            if (! $location) {
                throw new ModelNotFoundException('No se encontró la ubicación solicitada.');
            }

            $inventory = DB::table('inventario')
                ->where('lote_id', $lotId)
                ->where('ubicacion_id', $locationId)
                ->lockForUpdate()
                ->first(['cantidad']);
            $lot->cantidad = $inventory ? $inventory->cantidad : 0;
            $lot->ubicacion_id = $locationId;
            $lot->ubicacion = $location->nombre;

            $this->stockAlerts->refreshProductLocation($lot->producto_id, $locationId);
            $this->expiryAlerts->syncExpiryAlert($lotId, $locationId, $lot);
        });
    }

    public function refreshConfiguredStockAlerts(): Collection
    {
        return $this->stockAlerts->refreshConfiguredStockAlerts();
    }

    public function refreshProductLocation(int $productId, int $locationId): void
    {
        $this->stockAlerts->refreshProductLocation($productId, $locationId);
    }

    public function lowStockLocationCount(): int
    {
        return (int) $this->sedeContext->scope(DB::table('vw_stock_producto_ubicacion'))
            ->whereColumn('stock_disponible', '<=', 'stock_minimo')
            ->count();
    }

    public function stockByLocationForProduct(int $productId): Collection
    {
        return $this->sedeContext->scope(DB::table('vw_stock_producto_ubicacion'))
            ->where('producto_id', $productId)
            ->orderBy('ubicacion')
            ->get();
    }

    public function refreshExpiringAlerts(): void
    {
        $this->expiryAlerts->refreshExpiringAlerts();
    }

    public function checkForReplenishment(int $productId, string $userRut, int $locationId): void
    {
        $this->replenishment->checkForReplenishment($productId, $userRut, $locationId);
    }
}
