<?php
// Propósito: Valida y normaliza los datos recibidos antes de ejecutar la operación solicitada.

namespace App\Http\Requests\Inventory;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InventorySearchRequest extends FormRequest
{
    // Permite consultar inventario a los usuarios autenticados de la ruta.
    public function authorize(): bool
    {
        return true;
    }

    // Valida filtros de búsqueda y paginación del inventario.
    public function rules(): array
    {
        return [
            'buscar' => ['nullable', 'string', 'max:100'],
            'buscar_global' => ['nullable', 'string', 'max:100'],
            'categoria_id' => ['nullable', 'integer', 'exists:categorias_producto,categoria_id'],
            'psicotropico' => ['nullable', Rule::in(['si', 'no'])],
            'page' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
