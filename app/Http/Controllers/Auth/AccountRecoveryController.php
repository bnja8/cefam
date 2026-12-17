<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Authentication\AccountRecoveryService;
use App\Services\Authentication\LoginAttemptCooldown;
use App\Support\People\Rut;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountRecoveryController extends Controller
{
    public function requestForm(): View
    {
        return view('auth.request-account-recovery');
    }

    public function sendTemporaryPassword(
        Request $request,
        AccountRecoveryService $recovery,
        LoginAttemptCooldown $loginCooldown
    ): RedirectResponse {
        $data = $request->validate(['rut' => ['required', 'string', 'max:32']]);
        $rut = Rut::limpiarRut($data['rut']);

        if (Rut::validarRut($rut) && $recovery->sendTemporaryPassword($rut)) {
            $loginCooldown->clearForRut($rut);
        }

        return redirect()->route('account-recovery.request')
            ->with('status', 'Si el RUT corresponde a una cuenta activa con correo confirmado, enviaremos una contraseña temporal.');
    }

    public function temporaryPasswordForm(Request $request): View
    {
        abort_unless($request->user() instanceof Usuario, 403);

        return view('auth.change-temporary-password');
    }

    public function updateTemporaryPassword(
        Request $request,
        AccountRecoveryService $recovery,
        AuditLogger $audit
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed'],
        ], [
            'password.min' => 'La contraseña debe tener al menos 12 caracteres.',
        ]);

        $recovery->setNewPassword($user->rut, $data['password'], $audit);
        $user->refresh();
        $request->session()->regenerate();
        $request->session()->put('auth_session_version', (int) $user->auth_session_version);

        return redirect()->route('dashboard')->with('status', 'Contraseña actualizada. Ya puedes continuar.');
    }
}
