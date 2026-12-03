<?php

namespace App\Services\ControlledLedger;

use App\Models\Usuario;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Sedes\SedeContext;
use App\Support\Inventory\InventoryQuantitySnapshot;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ControlledLedgerMovementService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly StockAlertService $alerts,
        private readonly SedeContext $sedeContext
    ) {}

    public function store(array $data, Usuario $user): int
    {
        if (! in_array($data['tipo_movimiento'] ?? null, ['INGRESO', 'SALIDA'], true)) {
            throw ValidationException::withMessages([
                'tipo_movimiento' => 'El tipo de movimiento no es válido.',
            ]);
        }
        if (! isset($data['cantidad']) || ! is_numeric($data['cantidad']) || (float) $data['cantidad'] <= 0) {
            throw ValidationException::withMessages([
                'cantidad' => 'La cantidad debe ser mayor que cero.',
            ]);
        }

        $sedeId = $this->sedeContext->writeSedeId(user: $user);

        return DB::transaction(function () use ($data, $user, $sedeId): int {
            $lot = DB::table('lotes')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->where('lotes.lote_id', $data['lote_id'])
                ->where('productos.producto_id', $data['producto_id'])
                ->where('productos.es_controlado', true)
                ->where('productos.activo', true)
                ->where('lotes.estado', 'ACTIVO')
                ->whereDate('lotes.fecha_vencimiento', '>=', now()->toDateString())
                ->lockForUpdate()
                ->first(['lotes.lote_id', 'lotes.producto_id']);
            if (! $lot) {
                throw ValidationException::withMessages([
                    'lote_id' => 'El lote no pertenece al medicamento controlado o está vencido o inactivo.',
                ]);
            }

            $location = DB::table('ubicaciones')
                ->where('ubicacion_id', $data['ubicacion_id'])
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first(['nombre']);
            if (! $location) {
                throw ValidationException::withMessages([
                    'ubicacion_id' => 'La ubicación debe pertenecer a la sede activa.',
                ]);
            }

            $inventory = DB::table('inventario')
                ->where('lote_id', $lot->lote_id)
                ->where('ubicacion_id', $data['ubicacion_id'])
                ->lockForUpdate()
                ->first();
            $quantity = (float) $data['cantidad'];
            if ($data['tipo_movimiento'] === 'SALIDA' && (! $inventory || (float) $inventory->cantidad < $quantity)) {
                throw ValidationException::withMessages([
                    'cantidad' => 'No existe stock suficiente en esa ubicación.',
                ]);
            }

            if ($inventory) {
                $data['tipo_movimiento'] === 'INGRESO'
                    ? DB::table('inventario')->where('inventario_id', $inventory->inventario_id)->increment('cantidad', $quantity)
                    : DB::table('inventario')->where('inventario_id', $inventory->inventario_id)->decrement('cantidad', $quantity);
            } else {
                DB::table('inventario')->insert([
                    'lote_id' => $lot->lote_id,
                    'ubicacion_id' => $data['ubicacion_id'],
                    'cantidad' => $quantity,
                ]);
            }

            $movementId = (int) DB::table('movimientos_controlados')->insertGetId([
                'producto_id' => $lot->producto_id,
                'sede_id' => $sedeId,
                'lote_id' => $lot->lote_id,
                'tipo_movimiento' => $data['tipo_movimiento'],
                'cantidad' => $quantity,
                'usuario_responsable_rut' => $user->getAuthIdentifier(),
                'usuario_autoriza_rut' => $user->getAuthIdentifier(),
                'firma_autorizacion' => 'Confirmación de identidad mediante contraseña; sin firma digital certificada.',
                'referencia_tipo' => 'LIBRO_DIGITAL',
                'observacion' => $data['observacion'].' | Ubicación: '.$location->nombre,
                'firmado' => true,
            ]);

            DB::table('movimientos_inventario')->insert([
                'lote_id' => $lot->lote_id,
                'ubicacion_id' => $data['ubicacion_id'],
                'tipo_movimiento' => $data['tipo_movimiento'] === 'INGRESO' ? 'RECEPCION' : 'SALIDA',
                'sede_id' => $sedeId,
                'cantidad' => $quantity,
                ...InventoryQuantitySnapshot::forBaseQuantity((int) $lot->producto_id, $quantity),
                'usuario_rut' => $user->getAuthIdentifier(),
                'referencia_tipo' => 'MOVIMIENTO_CONTROLADO',
                'referencia_id' => $movementId,
                'observacion' => $data['observacion'],
            ]);

            $this->alerts->check((int) $lot->lote_id, (int) $data['ubicacion_id']);
            if ($data['tipo_movimiento'] === 'SALIDA') {
                $this->alerts->checkForReplenishment(
                    (int) $lot->producto_id,
                    (string) $user->getAuthIdentifier(),
                    (int) $data['ubicacion_id']
                );
            }
            $this->audit->record('MOVIMIENTO_CONTROLADO', 'movimientos_controlados', $movementId, 'FIRMADO', [
                'tipo_movimiento' => $data['tipo_movimiento'],
                'cantidad' => $quantity,
                'lote_id' => $lot->lote_id,
            ]);

            return $movementId;
        }, 3);
    }
}
