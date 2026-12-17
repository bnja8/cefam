<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Alerts;

use App\Services\Notifications\UserNotificationService;
use App\Services\Sedes\SedeContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StockExpiryAlertService
{
    public function __construct(
        private readonly UserNotificationService $notifications,
        private readonly SedeContext $sedeContext
    ) {}

    public function refreshExpiringAlerts(): void
    {
        $lastAlertDay = now()->addDays(30)->toDateString();
        $activeSedeId = $this->sedeContext->currentSedeId();

        DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->when($activeSedeId !== null, fn ($query) => $query->where('ubicaciones.sede_id', $activeSedeId))
            ->where('inventario.cantidad', '>', 0)
            ->where('lotes.fecha_vencimiento', '<=', $lastAlertDay)
            ->orderBy('inventario.inventario_id')
            ->select([
                'inventario.inventario_id as inventory_row_id',
                'lotes.lote_id',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'lotes.producto_id',
                'ubicaciones.sede_id',
                'productos.nombre as producto',
                'inventario.cantidad',
                'inventario.ubicacion_id',
                'ubicaciones.nombre as ubicacion',
            ])
            ->chunkById(250, function ($lots): void {
                foreach ($lots as $lot) {
                    DB::transaction(fn () => $this->syncExpiryAlert($lot->lote_id, $lot->ubicacion_id, $lot));
                }
            }, 'inventario.inventario_id', 'inventory_row_id');

        $this->sedeContext->scopeProcess(DB::table('alertas'))
            ->whereIn('tipo_alerta', ['VENCIMIENTO', 'VENCIDO'])
            ->whereNull('resuelta_at')
            ->whereNotExists(function ($query) use ($lastAlertDay): void {
                $query->selectRaw('1')
                    ->from('inventario')
                    ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                    ->whereColumn('inventario.lote_id', 'alertas.lote_id')
                    ->whereColumn('inventario.ubicacion_id', 'alertas.ubicacion_id')
                    ->where('inventario.cantidad', '>', 0)
                    ->where('lotes.fecha_vencimiento', '<=', $lastAlertDay);
            })
            ->orderBy('alerta_id')
            ->select('alerta_id')
            ->chunkById(250, function ($resolvedAlerts): void {
                foreach ($resolvedAlerts as $alert) {
                    DB::transaction(function () use ($alert): void {
                        $updated = DB::table('alertas')
                            ->where('alerta_id', $alert->alerta_id)
                            ->whereNull('resuelta_at')
                            ->update([
                                'estado' => 'RESUELTA',
                                'resuelta_at' => now(),
                                'ultima_evaluacion_en' => now(),
                            ]);
                        if ($updated > 0) {
                            $this->recordResolutionHistory((int) $alert->alerta_id);
                        }
                    });
                }
            }, 'alerta_id', 'alerta_id');
    }

    public function syncExpiryAlert(int $lotId, int $locationId, object $lot): void
    {
        DB::table('lotes')
            ->where('lote_id', $lotId)
            ->lockForUpdate()
            ->first(['lote_id']);

        $alerts = $this->sedeContext->scopeProcess(DB::table('alertas'))
            ->whereIn('tipo_alerta', ['VENCIMIENTO', 'VENCIDO'])
            ->where('lote_id', $lotId)
            ->where('ubicacion_id', $locationId)
            ->whereNull('resuelta_at')
            ->orderByDesc('alerta_id')
            ->lockForUpdate()
            ->get();
        $daysToExpiry = now()->startOfDay()->diffInDays($lot->fecha_vencimiento, false);
        $quantity = (float) ($lot->cantidad ?? 0);

        if ($quantity <= 0 || $daysToExpiry > 30) {
            foreach ($alerts as $alert) {
                DB::table('alertas')->where('alerta_id', $alert->alerta_id)->update([
                    'estado' => 'RESUELTA',
                    'resuelta_at' => now(),
                    'ultima_evaluacion_en' => now(),
                ]);
                $this->recordResolutionHistory((int) $alert->alerta_id);
            }

            return;
        }
        $desiredType = $daysToExpiry < 0 ? 'VENCIDO' : 'VENCIMIENTO';
        $priority = $daysToExpiry < 0 ? 'CRITICA' : ($daysToExpiry <= 7 ? 'ALTA' : 'MEDIA');
        $message = $daysToExpiry < 0
            ? "El lote {$lot->numero_lote} de {$lot->producto} venció el {$lot->fecha_vencimiento} y debe retirarse de {$lot->ubicacion}."
            : "El lote {$lot->numero_lote} de {$lot->producto} en {$lot->ubicacion} vence el {$lot->fecha_vencimiento}.";
        $same = $alerts->where('tipo_alerta', $desiredType);
        $current = $same->first();

        if (! $current) {
            $alertId = DB::table('alertas')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'sede_id' => $lot->sede_id,
                'tipo_alerta' => $desiredType,
                'prioridad' => $priority,
                'producto_id' => $lot->producto_id,
                'lote_id' => $lotId,
                'ubicacion_id' => $locationId,
                'estado' => 'ACTIVA',
                'clave_deduplicacion' => 'EXPIRY:'.$lotId.':'.$locationId.':'.$desiredType,
                'nivel_actual' => $quantity,
                'mensaje' => $message,
                'atendida' => false,
                'detectada_en' => now(),
                'ultima_evaluacion_en' => now(),
            ]);
            $this->recordAlertHistory($alertId, 'GENERACION', null, 'ACTIVA', $message);

            return;
        }

        DB::table('alertas')->where('alerta_id', $current->alerta_id)->update([
            'producto_id' => $lot->producto_id,
            'prioridad' => $priority,
            'nivel_actual' => $quantity,
            'mensaje' => $message,
            'ultima_evaluacion_en' => now(),
        ]);
        $otherIds = $alerts->where('tipo_alerta', '!=', $desiredType)->pluck('alerta_id');
        if ($otherIds->isNotEmpty()) {
            foreach ($otherIds as $alertId) {
                DB::table('alertas')->where('alerta_id', $alertId)->update([
                    'estado' => 'RESUELTA',
                    'resuelta_at' => now(),
                    'ultima_evaluacion_en' => now(),
                ]);
                $this->recordResolutionHistory((int) $alertId);
            }
        }
    }

    private function recordResolutionHistory(int $alertId): void
    {
        $this->recordAlertHistory($alertId, 'RESOLUCION', 'ACTIVA', 'RESUELTA', 'Sistema verificó que desapareció la condición detectada.');
        $this->notifications->alertResolved($alertId);
    }

    private function recordAlertHistory(int $alertId, string $event, ?string $previousState, ?string $newState, string $description): void
    {
        DB::table('historial_alertas')->insert([
            'alerta_id' => $alertId,
            'usuario_rut' => null,
            'tipo_evento' => $event,
            'estado_anterior' => $previousState,
            'estado_nuevo' => $newState,
            'descripcion' => $description,
            'created_at' => now(),
        ]);
    }
}
