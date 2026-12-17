<?php
// Propósito: Valida y normaliza los datos recibidos antes de ejecutar la operación solicitada.

namespace App\Http\Requests\Inventory;

use App\Support\Inventory\InventoryLocationTypes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Services\Sedes\SedeContext;

class UpdateLocationRequest extends LocationRequest
{
    // Define los campos permitidos para actualizar una ubicación.
    public function rules(): array
    {
        return [
            'nombre' => [
                'required',
                'string',
                'max:100',
                Rule::unique('ubicaciones', 'nombre')->where('sede_id', app(SedeContext::class)->writeSedeId())->ignore($this->locationId(), 'ubicacion_id'),
            ],
            'tipo' => ['required', Rule::in(array_keys(InventoryLocationTypes::OPTIONS))],
            'descripcion' => ['nullable', 'string', 'max:255'],
        ];
    }

    // Autoriza primero y mantiene la respuesta 404 para ubicaciones inexistentes.
    public function authorize(\App\Services\Audit\AuditLogger $audit): bool
    {
        if (! parent::authorize($audit)) {
            return false;
        }

        abort_unless(
            app(SedeContext::class)->scope(DB::table('ubicaciones'))->where('ubicacion_id', $this->locationId())->exists(),
            404
        );

        return true;
    }

    private function locationId(): ?int
    {
        $publicId = $this->route('locationPublicId');
        if (! is_string($publicId) || $publicId === '') {
            return null;
        }
        $id = app(SedeContext::class)->scope(DB::table('ubicaciones'))->where('public_id', $publicId)->value('ubicacion_id');

        return $id === null ? null : (int) $id;
    }
}
