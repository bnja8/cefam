<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Supplies;

use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryKardexService;
use App\Services\Sedes\SedeContext;
use App\Services\Supplies\ReceiptResolutionWriter;
use App\Support\Inventory\InventoryQuantitySnapshot;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplyReceiptResolutionAction
{
    public function resolve(
        Request $request,
        string $shipmentPublicId,
        int $detailId,
        AuditLogger $audit,
        StockAlertService $alerts,
        InventoryKardexService $kardex,
        ReceiptResolutionWriter $resolutionWriter
    ): RedirectResponse|JsonResponse {
        $this->authorize($audit);
        $data = $request->validate([
            'decision' => ['required', Rule::in([
                'LIBERAR_CUARENTENA',
                'RECHAZAR_CUARENTENA',
                'AUTORIZAR_EXCEDENTE',
                'DEVOLVER_EXCEDENTE',
            ])],
            'cantidad' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'motivo' => ['required', 'string', 'max:1000'],
        ]);
        $sedeId = app(SedeContext::class)->writeSedeId();

        DB::transaction(function () use ($data, $shipmentPublicId, $detailId, $sedeId, $audit, $alerts, $kardex, $resolutionWriter): void {
            $shipment = DB::table('remesas')
                ->where('public_id', $shipmentPublicId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['remesa_id', 'solicitud_id', 'codigo_remesa']);
            if (! $shipment) {
                abort(404);
            }

            $detail = DB::table('remesa_detalle')
                ->where('remesa_id', $shipment->remesa_id)
                ->where('remesa_detalle_id', $detailId)
                ->lockForUpdate()
                ->first();
            if (! $detail) {
                abort(404);
            }

            $isQuarantineDecision = in_array($data['decision'], ['LIBERAR_CUARENTENA', 'RECHAZAR_CUARENTENA'], true);
            $available = (float) ($isQuarantineDecision ? $detail->cantidad_cuarentena : $detail->cantidad_excedente);
            $quantity = (float) $data['cantidad'];
            if ($quantity > $available) {
                throw ValidationException::withMessages([
                    'cantidad' => 'La cantidad supera el saldo pendiente de resolución.',
                ]);
            }

            $lot = DB::table('lotes')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->where('lotes.lote_id', $detail->lote_id)
                ->lockForUpdate()
                ->first([
                    'lotes.lote_id',
                    'lotes.producto_id',
                    'lotes.estado',
                    'lotes.fecha_vencimiento',
                    'productos.activo as producto_activo',
                ]);
            $locationId = (int) $detail->ubicacion_destino_id;
            $movementId = null;
            $releaseDecision = in_array($data['decision'], ['LIBERAR_CUARENTENA', 'AUTORIZAR_EXCEDENTE'], true);

            if ($releaseDecision) {
                if (! $lot || ! $lot->producto_activo || $lot->estado !== 'ACTIVO'
                    || $lot->fecha_vencimiento < today()->toDateString()) {
                    throw ValidationException::withMessages([
                        'decision' => 'No se puede liberar a existencias un producto inactivo, un lote inactivo o un lote vencido.',
                    ]);
                }
                if (! DB::table('ubicaciones')->where('ubicacion_id', $locationId)->where('sede_id', $sedeId)->exists()) {
                    abort(404);
                }

                $inventory = DB::table('inventario')
                    ->where('lote_id', $lot->lote_id)
                    ->where('ubicacion_id', $locationId)
                    ->lockForUpdate()
                    ->first(['inventario_id', 'cantidad']);
                if ($inventory && (float) $inventory->cantidad <= 0) {
                    $kardex->archiveEmptyInventory(
                        (int) $inventory->inventario_id,
                        (string) Auth::id(),
                        'REMESA',
                        (int) $shipment->remesa_id,
                        $shipment->codigo_remesa
                    );
                    $inventory = null;
                }
                if ($inventory) {
                    DB::table('inventario')->where('inventario_id', $inventory->inventario_id)->increment('cantidad', $quantity);
                } else {
                    DB::table('inventario')->insert([
                        'lote_id' => $lot->lote_id,
                        'ubicacion_id' => $locationId,
                        'cantidad' => $quantity,
                    ]);
                }
                $movementId = DB::table('movimientos_inventario')->insertGetId([
                    'lote_id' => $lot->lote_id,
                    'ubicacion_id' => $locationId,
                    'tipo_movimiento' => 'RECEPCION',
                    'sede_id' => $sedeId,
                    'cantidad' => $quantity,
                    ...InventoryQuantitySnapshot::forBaseQuantity((int) $lot->producto_id, $quantity),
                    'usuario_rut' => Auth::id(),
                    'referencia_tipo' => 'REMESA',
                    'referencia_id' => $shipment->remesa_id,
                    'observacion' => 'Liberación de recepción '.$shipment->codigo_remesa.': '.trim($data['motivo']),
                ]);
                $alerts->check($lot->lote_id, $locationId);
            }

            $column = match ($data['decision']) {
                'LIBERAR_CUARENTENA', 'RECHAZAR_CUARENTENA' => 'cantidad_cuarentena',
                'AUTORIZAR_EXCEDENTE', 'DEVOLVER_EXCEDENTE' => 'cantidad_excedente',
            };
            DB::table('remesa_detalle')->where('remesa_detalle_id', $detailId)->decrement($column, $quantity);
            if ($releaseDecision) {
                DB::table('remesa_detalle')->where('remesa_detalle_id', $detailId)->increment('cantidad_aceptada', $quantity);
            } else {
                DB::table('remesa_detalle')->where('remesa_detalle_id', $detailId)->increment('cantidad_rechazada', $quantity);
            }

            $resolutionWriter->insertForDetail($detail, [
                'decision' => $data['decision'],
                'cantidad' => $quantity,
                'motivo' => trim($data['motivo']),
                'usuario_rut' => Auth::id(),
                'movimiento_id' => $movementId,
            ]);

            $remaining = DB::table('remesa_detalle')
                ->where('remesa_id', $shipment->remesa_id)
                ->selectRaw('SUM(cantidad_cuarentena) as cuarentena, SUM(cantidad_excedente) as excedente')
                ->first();
            $receiptState = (float) $remaining->cuarentena > 0
                ? 'EN_CUARENTENA'
                : ((float) $remaining->excedente > 0 ? 'ACEPTADA_CON_OBSERVACIONES' : 'FINALIZADA');
            DB::table('remesas')->where('remesa_id', $shipment->remesa_id)->update([
                'estado_recepcion' => $receiptState,
            ]);

            if ($shipment->solicitud_id) {
                $request = DB::table('solicitudes_reposicion')
                    ->where('solicitud_id', $shipment->solicitud_id)
                    ->where('sede_id', $sedeId)
                    ->lockForUpdate()
                    ->first();
                if ($request && $request->estado === 'PARCIALMENTE_ATENDIDA') {
                    $approvedLines = DB::table('solicitud_reposicion_detalle')
                        ->where('solicitud_id', $shipment->solicitud_id)
                        ->get(['producto_id', 'cantidad_aprobada']);
                    $allFulfilled = $approvedLines->every(function ($line) use ($shipment): bool {
                        $accepted = (float) DB::table('remesa_detalle')
                            ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id')
                            ->where('remesas.solicitud_id', $shipment->solicitud_id)
                            ->where('remesa_detalle.producto_id', $line->producto_id)
                            ->sum('remesa_detalle.cantidad_aceptada');

                        return round($accepted, 2) >= round((float) $line->cantidad_aprobada, 2);
                    });
                    if ($allFulfilled) {
                        DB::table('solicitudes_reposicion')->where('solicitud_id', $shipment->solicitud_id)->update([
                            'estado' => 'ATENDIDA',
                        ]);
                    }
                }
            }

            $audit->record('RESOLUCION_RECEPCION', 'remesa_detalle', $detailId, $data['decision'], [
                'remesa_id' => $shipment->remesa_id,
                'cantidad' => $quantity,
                'motivo' => trim($data['motivo']),
                'movimiento_id' => $movementId,
            ]);
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Incidencia de recepción resuelta.']);
        }

        return redirect()->route('supplies.index')->with('status', 'Incidencia de recepción resuelta.');
    }

    private function authorize(AuditLogger $audit): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission('supplies.quality.resolve')) {
            $audit->record('ACCESO_DENEGADO', 'resoluciones_recepcion', null, 'RECHAZADO');
            abort(403);
        }
    }
}
