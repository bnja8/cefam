<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Inventory;

use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Sedes\SedeContext;
use App\Support\Inventory\InventoryQuantitySnapshot;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryTransferService
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly StockAlertService $alerts,
        private readonly SedeContext $sedeContext
    ) {}

    public function transfer(array $data, string $userRut): void
    {
        if (isset($data['detalles'])) {
            $details = array_values($data['detalles']);
            if ($details === [] || count($details) > 30) {
                throw ValidationException::withMessages([
                    'detalles' => 'El traspaso debe contener entre 1 y 30 líneas.',
                ]);
            }
            if (collect($details)->contains(fn ($detail) => ! is_array($detail))) {
                throw ValidationException::withMessages([
                    'detalles' => 'Cada línea del traspaso debe ser válida.',
                ]);
            }
            usort($details, fn (array $left, array $right): int => [(int) ($left['lote_id'] ?? 0), (int) ($left['origen_id'] ?? 0), (int) ($left['destino_id'] ?? 0)]
                <=>
                [(int) ($right['lote_id'] ?? 0), (int) ($right['origen_id'] ?? 0), (int) ($right['destino_id'] ?? 0)]
            );

            DB::transaction(function () use ($details, $userRut): void {
                foreach ($details as $detail) {
                    $this->transfer([
                        'lote_id' => $detail['lote_id'],
                        'producto_id' => $detail['producto_id'] ?? null,
                        'origen_id' => $detail['origen_id'],
                        'destino_id' => $detail['destino_id'],
                        'cantidad' => $detail['cantidad'],
                        'observacion' => $detail['observacion'] ?? null,
                    ], $userRut);
                }
            }, 3);

            return;
        }

        $quantity = $this->positiveQuantity($data['cantidad'] ?? null);
        if ((int) ($data['origen_id'] ?? 0) === (int) ($data['destino_id'] ?? 0)) {
            throw ValidationException::withMessages([
                'destino_id' => 'La ubicación de destino debe ser distinta de la ubicación de origen.',
            ]);
        }

        $sedeId = $this->sedeContext->writeSedeId();
        DB::transaction(function () use ($data, $quantity, $userRut, $sedeId): void {
            $locationCount = DB::table('ubicaciones')
                ->whereIn('ubicacion_id', [$data['origen_id'], $data['destino_id']])
                ->where('sede_id', $sedeId)
                ->distinct()
                ->count('ubicacion_id');
            if ($locationCount !== 2) {
                throw new ModelNotFoundException('No se encontró una de las ubicaciones del traspaso.');
            }

            $lot = DB::table('lotes')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->where('lotes.lote_id', $data['lote_id'])
                ->where('productos.activo', true)
                ->where('lotes.estado', 'ACTIVO')
                ->where('lotes.fecha_vencimiento', '>=', now()->toDateString())
                ->lockForUpdate()
                ->first(['lotes.lote_id', 'lotes.producto_id']);
            $source = $lot
                ? DB::table('inventario')->where('lote_id', $lot->lote_id)
                    ->where('ubicacion_id', $data['origen_id'])
                    ->lockForUpdate()
                    ->first(['inventario_id', 'lote_id', 'cantidad'])
                : null;

            if (! $source || (float) $source->cantidad < $quantity) {
                throw ValidationException::withMessages(['cantidad' => 'La ubicación de origen no tiene stock suficiente.']);
            }
            if (isset($data['producto_id']) && (int) $data['producto_id'] !== (int) $lot->producto_id) {
                throw ValidationException::withMessages(['lote_id' => 'El lote seleccionado no corresponde al medicamento.']);
            }

            $destination = DB::table('inventario')->where('lote_id', $data['lote_id'])
                ->where('ubicacion_id', $data['destino_id'])->lockForUpdate()->first();
            if ($destination) {
                DB::table('inventario')->where('inventario_id', $destination->inventario_id)->increment('cantidad', $quantity);
            } else {
                $destinationId = DB::table('inventario')->insertGetId([
                    'lote_id' => $data['lote_id'],
                    'ubicacion_id' => $data['destino_id'],
                    'cantidad' => $quantity,
                ]);
                $destination = (object) ['inventario_id' => $destinationId];
            }

            DB::table('inventario')->where('inventario_id', $source->inventario_id)->decrement('cantidad', $quantity);
            $transferId = DB::table('traspasos_inventario')->insertGetId([
                'origen_id' => $data['origen_id'],
                'destino_id' => $data['destino_id'],
                'usuario_rut' => $userRut,
                'sede_id' => $sedeId,
                'observacion' => $data['observacion'] ?? null,
            ]);
            DB::table('traspaso_detalle')->insert([
                'traspaso_id' => $transferId,
                'lote_id' => $data['lote_id'],
                'cantidad' => $quantity,
            ]);
            DB::table('historial_solicitudes')->insert([
                'tipo_solicitud' => 'TRASPASO_INVENTARIO',
                'solicitud_id' => $transferId,
                'estado_anterior' => null,
                'estado_nuevo' => 'REALIZADO',
                'usuario_rut' => $userRut,
                'motivo' => ($data['observacion'] ?? null) ?: 'Traspaso de existencias realizado.',
                'fecha_hora' => now(),
            ]);
            foreach ([
                [$data['origen_id'], 'TRASPASO_SALIDA'],
                [$data['destino_id'], 'TRASPASO_ENTRADA'],
            ] as [$locationId, $movementType]) {
                DB::table('movimientos_inventario')->insert([
                    'lote_id' => $data['lote_id'],
                    'ubicacion_id' => $locationId,
                    'tipo_movimiento' => $movementType,
                    'sede_id' => $sedeId,
                    'cantidad' => $quantity,
                    ...InventoryQuantitySnapshot::forBaseQuantity((int) $lot->producto_id, $quantity),
                    'usuario_rut' => $userRut,
                    'referencia_tipo' => 'TRASPASO',
                    'referencia_id' => $transferId,
                    'observacion' => $data['observacion'] ?? null,
                ]);
            }
            $this->alerts->check($data['lote_id'], $data['origen_id']);
            $this->alerts->check($data['lote_id'], $data['destino_id']);
            $this->audit->record('TRASPASO', 'inventario', $transferId, 'EXITOSO', $data);
        }, 3);
    }

    // Guarda los límites de stock configurados para un producto y ubicación.

    public function updateStockLimits(int $productId, array $data): void
    {
        $minimum = $this->nonNegativeQuantity($data['stock_minimo'] ?? null, 'stock_minimo');
        $maximum = isset($data['stock_maximo'])
            ? $this->nonNegativeQuantity($data['stock_maximo'], 'stock_maximo')
            : null;
        $locationId = $data['ubicacion_id'] ?? null;
        if (! is_numeric($locationId) || (int) $locationId <= 0) {
            throw ValidationException::withMessages([
                'ubicacion_id' => 'Selecciona una ubicación válida.',
            ]);
        }
        if ($maximum !== null && $maximum < $minimum) {
            throw ValidationException::withMessages([
                'stock_maximo' => 'El stock máximo no puede ser menor que el mínimo.',
            ]);
        }

        $sedeId = $this->sedeContext->writeSedeId();
        DB::transaction(function () use ($locationId, $productId, $minimum, $maximum, $sedeId): void {
            $product = DB::table('productos')->where('producto_id', $productId)
                ->lockForUpdate()->first(['producto_id']);
            if (! $product) {
                throw new ModelNotFoundException('No se encontró el producto solicitado.');
            }

            $location = DB::table('ubicaciones')->where('ubicacion_id', $locationId)->where('sede_id', $sedeId)
                ->lockForUpdate()->first(['ubicacion_id']);
            if (! $location) {
                throw new ModelNotFoundException('No se encontró la ubicación solicitada.');
            }

            DB::table('stock_minimos_ubicacion')->updateOrInsert(
                ['producto_id' => $productId, 'ubicacion_id' => $locationId],
                [
                    'stock_minimo' => $minimum,
                    'stock_maximo' => $maximum,
                ]
            );
            $this->audit->record('CONFIGURACION_STOCK', 'stock_minimos_ubicacion', $productId, 'EXITOSO', [
                'ubicacion_id' => $locationId,
                'stock_minimo' => $minimum,
                'stock_maximo' => $maximum,
            ]);
        });

        $this->alerts->refreshProductLocation($productId, (int) $locationId);
    }

    // Valida cantidades positivas usadas en ajustes y traspasos.

    private function positiveQuantity(mixed $quantity, string $field = 'cantidad'): float
    {
        $quantity = $this->nonNegativeQuantity($quantity, $field);
        if ($quantity <= 0) {
            throw ValidationException::withMessages([
                $field => 'La cantidad debe ser mayor que cero.',
            ]);
        }

        return $quantity;
    }

    // Valida cantidades finitas que no pueden ser negativas.

    private function nonNegativeQuantity(mixed $quantity, string $field): float
    {
        if (! is_numeric($quantity) || ! is_finite((float) $quantity) || (float) $quantity < 0) {
            throw ValidationException::withMessages([
                $field => 'La cantidad debe ser un número igual o mayor que cero.',
            ]);
        }

        return (float) $quantity;
    }
}
