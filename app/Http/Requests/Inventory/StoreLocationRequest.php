<?php
// Propósito: Valida y normaliza los datos recibidos antes de ejecutar la operación solicitada.

namespace App\Http\Requests\Inventory;

use App\Support\Inventory\InventoryLocationTypes;
use Illuminate\Validation\Rule;
use App\Services\Sedes\SedeContext;

class StoreLocationRequest extends LocationRequest
{
    // Define los campos permitidos para registrar una ubicación.
    public function rules(): array
    {
        return [
            'nombre' => ['required', 'string', 'max:100', Rule::unique('ubicaciones', 'nombre')->where('sede_id', app(SedeContext::class)->writeSedeId())],
            'tipo' => ['required', Rule::in(array_keys(InventoryLocationTypes::OPTIONS))],
            'descripcion' => ['nullable', 'string', 'max:255'],
        ];
    }
}
