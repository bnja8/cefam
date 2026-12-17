<?php
// Propósito: Valida y normaliza los datos recibidos antes de ejecutar la operación solicitada.

namespace App\Http\Requests\Inventory;

use Illuminate\Support\Facades\DB;

class TransferInventoryRequest extends InventoryRequest
{
    protected const AUTHORIZED_PERMISSION = 'inventory.transfer';

    protected const AUDIT_ENTITY = 'traspasos_inventario';

    // Define los datos permitidos para transferir existencias.
    public function rules(): array
    {
        return [
            'detalles' => ['sometimes', 'array', 'min:1', 'max:30'],
            'detalles.*.producto_id' => ['required_with:detalles', 'integer', 'exists:productos,producto_id'],
            'detalles.*.lote_id' => ['required_with:detalles', 'integer', 'exists:lotes,lote_id'],
            'detalles.*.origen_id' => ['required_with:detalles', 'integer', 'exists:ubicaciones,ubicacion_id'],
            'detalles.*.destino_id' => ['required_with:detalles', 'integer', 'exists:ubicaciones,ubicacion_id', 'different:detalles.*.origen_id'],
            'detalles.*.cantidad' => ['required_with:detalles', 'numeric', 'decimal:0,2', 'gt:0'],
            'detalles.*.observacion' => ['nullable', 'string', 'max:1000'],
            'lote_id' => ['required_without:detalles', 'integer', 'exists:lotes,lote_id'],
            'origen_id' => ['required_without:detalles', 'integer', 'exists:ubicaciones,ubicacion_id', 'different:destino_id'],
            'destino_id' => ['required_without:detalles', 'integer', 'exists:ubicaciones,ubicacion_id'],
            'cantidad' => ['required_without:detalles', 'numeric', 'decimal:0,2', 'gt:0'],
            'observacion' => ['nullable', 'string', 'max:1000'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $details = $this->input('detalles');
            $rows = is_array($details) ? $details : [[
                'lote_id' => $this->input('lote_id'),
                'origen_id' => $this->input('origen_id'),
                'destino_id' => $this->input('destino_id'),
            ]];

            foreach ($rows as $index => $row) {
                if (! is_array($row) || ! is_numeric($row['lote_id'] ?? null) || ! is_numeric($row['origen_id'] ?? null)) {
                    continue;
                }

                if (is_numeric($row['producto_id'] ?? null)
                    && ! DB::table('lotes')
                        ->where('lote_id', (int) $row['lote_id'])
                        ->where('producto_id', (int) $row['producto_id'])
                        ->exists()) {
                    $prefix = is_array($details) ? "detalles.$index.lote_id" : 'lote_id';
                    $validator->errors()->add($prefix, 'El lote seleccionado no corresponde al medicamento.');
                }

                $lotBelongsToLocation = DB::table('inventario')
                    ->where('lote_id', (int) $row['lote_id'])
                    ->where('ubicacion_id', (int) $row['origen_id'])
                    ->where('cantidad', '>', 0)
                    ->exists();
                if (! $lotBelongsToLocation) {
                    $prefix = is_array($details) ? "detalles.$index.origen_id" : 'origen_id';
                    $validator->errors()->add($prefix, 'El lote seleccionado no tiene existencias en la ubicación de origen.');
                }

                if ((int) ($row['origen_id'] ?? 0) === (int) ($row['destino_id'] ?? 0)) {
                    $prefix = is_array($details) ? "detalles.$index.destino_id" : 'destino_id';
                    $validator->errors()->add($prefix, 'La ubicación de destino debe ser distinta de la ubicación de origen.');
                }
            }
        });
    }
}
