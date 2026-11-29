<?php

namespace App\Services\Alerts;

use App\Services\Audit\AuditLogger;
use App\Services\Notifications\UserNotificationService;
use App\Services\Sedes\SedeContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

class StockReplenishmentService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly UserNotificationService $notifications,
        private readonly SedeContext $sedeContext
    ) {}

    public function checkForReplenishment(int $productId, string $userRut, ?int $locationId = null): void
    {
        if ($userRut === '') {
            throw new LogicException('La reposición automática requiere el RUT de un usuario.');
        }

        $sedeId = $this->sedeContext->writeSedeId();
        DB::transaction(function () use ($productId, $userRut, $locationId, $sedeId) {
            $product = DB::table('productos')
                ->where('producto_id', $productId)
                ->where('sede_id', $sedeId)
                ->where('activo', true)
                ->lockForUpdate()
                ->first(['producto_id', 'nombre']);

            if (! $product) {
                return;
            }

            $hasOpenRequest = DB::table('solicitudes_reposicion')
                ->where('sede_id', $sedeId)
                ->join('solicitud_reposicion_detalle', 'solicitud_reposicion_detalle.solicitud_id', '=', 'solicitudes_reposicion.solicitud_id')
                ->where('solicitud_reposicion_detalle.producto_id', $productId)
                ->whereIn('solicitudes_reposicion.estado', ['PENDIENTE', 'SOLICITADA', 'RECIBIDA_PARCIAL'])
                ->exists();

            if ($hasOpenRequest) {
                return;
            }

            $minimums = DB::table('stock_minimos_ubicacion')->where('producto_id', $productId);
            if ($locationId !== null) {
                $minimums->where('ubicacion_id', $locationId);
            }
            $targetStock = (float) $minimums->sum('stock_minimo');
            if ($targetStock <= 0) {
                return;
            }

            $availableStockQuery = DB::table('inventario')
                ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                ->where('lotes.producto_id', $productId)
                ->where('lotes.estado', 'ACTIVO')
                ->whereDate('lotes.fecha_vencimiento', '>=', now()->toDateString());
            if ($locationId !== null) {
                $availableStockQuery->where('inventario.ubicacion_id', $locationId);
            }
            $availableStock = (float) $availableStockQuery->sum('inventario.cantidad');
            $quantityToOrder = round($targetStock - $availableStock, 2);

            if ($quantityToOrder <= 0) {
                return;
            }

            $requestId = DB::table('solicitudes_reposicion')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'estado' => 'PENDIENTE',
                'usuario_rut' => $userRut,
                'sede_id' => $sedeId,
            ]);
            DB::table('solicitud_reposicion_detalle')->insert([
                'solicitud_id' => $requestId,
                'producto_id' => $productId,
                'cantidad_solicitada' => $quantityToOrder,
            ]);

            $this->audit->record('REPOSICION_AUTOMATICA', 'solicitudes_reposicion', $requestId, 'EXITOSO', [
                'producto_id' => $productId,
                'producto' => $product->nombre,
                'stock_minimo_objetivo' => $targetStock,
                'stock_disponible' => $availableStock,
                'cantidad_solicitada' => $quantityToOrder,
            ]);
            $this->notifications->replenishmentRequested($requestId, [$productId]);
        });
    }
}
