<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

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

    public function checkForReplenishment(int $productId, string $userRut, int $locationId): void
    {
        if ($userRut === '') {
            throw new LogicException('La reposición automática requiere el RUT de un usuario.');
        }

        $sedeId = $this->sedeContext->writeSedeId();
        DB::transaction(function () use ($productId, $userRut, $locationId, $sedeId): void {
            $location = DB::table('ubicaciones')
                ->where('ubicacion_id', $locationId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['ubicacion_id']);
            if (! $location) {
                throw new LogicException('La reposición automática requiere una ubicación de la sede operativa.');
            }

            $product = DB::table('productos')
                ->where('producto_id', $productId)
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
                ->whereIn('solicitudes_reposicion.estado', ['SOLICITADA', 'AUTORIZADA', 'PARCIALMENTE_ATENDIDA'])
                ->where(function ($query) use ($locationId): void {
                    $query->whereNull('solicitud_reposicion_detalle.ubicacion_destino_id')
                        ->orWhere('solicitud_reposicion_detalle.ubicacion_destino_id', $locationId);
                })
                ->exists();

            if ($hasOpenRequest) {
                return;
            }

            $stock = DB::table('vw_stock_producto_ubicacion')
                ->where('sede_id', $sedeId)
                ->where('producto_id', $productId)
                ->where('ubicacion_id', $locationId)
                ->first(['stock_disponible', 'stock_minimo']);
            $targetStock = (float) ($stock->stock_minimo ?? 0);
            if ($targetStock <= 0) {
                return;
            }

            $availableStock = (float) $stock->stock_disponible;
            $quantityToOrder = round($targetStock - $availableStock, 2);

            if ($quantityToOrder <= 0) {
                return;
            }

            $requestId = DB::table('solicitudes_reposicion')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'estado' => 'SOLICITADA',
                'origen_solicitud' => 'AUTOMATICA',
                'usuario_rut' => $userRut,
                'sede_id' => $sedeId,
                'prioridad' => 'NORMAL',
                'motivo' => 'Reposición sugerida automáticamente por stock mínimo.',
            ]);
            DB::table('solicitud_reposicion_detalle')->insert([
                'solicitud_id' => $requestId,
                'producto_id' => $productId,
                'cantidad_solicitada' => $quantityToOrder,
                'stock_actual' => $availableStock,
                'stock_minimo' => $targetStock,
                'cantidad_objetivo' => $targetStock,
                'ubicacion_destino_id' => $locationId,
            ]);
            DB::table('historial_solicitudes')->insert([
                'tipo_solicitud' => 'REPOSICION',
                'solicitud_id' => $requestId,
                'estado_anterior' => null,
                'estado_nuevo' => 'SOLICITADA',
                'usuario_rut' => $userRut,
                'motivo' => 'Generada automáticamente; requiere autorización humana.',
                'fecha_hora' => now(),
            ]);

            $this->audit->record('REPOSICION_AUTOMATICA', 'solicitudes_reposicion', $requestId, 'EXITOSO', [
                'producto_id' => $productId,
                'producto' => $product->nombre,
                'origen_solicitud' => 'AUTOMATICA',
                'ubicacion_id' => $locationId,
                'stock_minimo_objetivo' => $targetStock,
                'stock_disponible' => $availableStock,
                'cantidad_solicitada' => $quantityToOrder,
            ]);
            $this->notifications->replenishmentRequested($requestId, [$productId]);
        });
    }
}
