<?php
// Propósito: Valida y normaliza los datos recibidos antes de ejecutar la operación solicitada.

namespace App\Http\Requests\Account;

use App\Models\Usuario;
use Illuminate\Foundation\Http\FormRequest;

class UpdatePasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof Usuario;
    }

    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:256', 'current_password'],
            'password' => ['required', 'string', 'min:12', 'max:256', 'different:current_password'],
            'password_confirmation' => ['required', 'string', 'max:256', 'same:password'],
        ];
    }

    public function messages(): array
    {
        return [
            'current_password.required' => 'Ingresa tu contraseña actual.',
            'current_password.current_password' => 'La contraseña actual no coincide.',
            'password.required' => 'Ingresa una contraseña nueva.',
            'password.min' => 'La contraseña nueva debe tener al menos 12 caracteres.',
            'password.different' => 'La contraseña nueva debe ser distinta de la actual.',
            'password_confirmation.required' => 'Confirma la contraseña nueva.',
            'password_confirmation.same' => 'La confirmación no coincide con la contraseña nueva.',
        ];
    }

    public function attributes(): array
    {
        return [
            'current_password' => 'contraseña actual',
            'password' => 'contraseña nueva',
            'password_confirmation' => 'confirmación de contraseña',
        ];
    }
}
