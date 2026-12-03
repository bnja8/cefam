<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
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

    public function sendLink(Request $request, AccountRecoveryService $recovery): RedirectResponse
    {
        $data = $request->validate(['rut' => ['required', 'string', 'max:32']]);
        $rut = Rut::limpiarRut($data['rut']);
        if (Rut::validarRut($rut)) {
            $recovery->sendForLockedAccount($rut);
        }

        return redirect()->route('account-recovery.request')
            ->with('status', 'Si la cuenta está bloqueada y tiene un correo confirmado, recibirás instrucciones para recuperar el acceso.');
    }

    public function show(string $token, AccountRecoveryService $recovery): View
    {
        abort_unless($recovery->hasValidToken($token), 404);

        return view('auth.reset-account-password', ['token' => $token]);
    }

    public function reset(
        Request $request,
        string $token,
        AccountRecoveryService $recovery,
        LoginAttemptCooldown $loginCooldown,
        AuditLogger $audit
    ): RedirectResponse {
        abort_unless($recovery->hasValidToken($token), 404);
        $data = $request->validate([
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed'],
        ], [
            'password.min' => 'La contraseña debe tener al menos 12 caracteres.',
        ]);
        $rut = $recovery->resetPassword($token, $data['password'], $audit);
        if ($rut === null) {
            return redirect()->route('account-recovery.request')
                ->with('status', 'El enlace ya no es válido. Solicita una nueva recuperación desde el inicio de sesión.');
        }
        $loginCooldown->clearForRut($rut);

        return redirect()->route('login')->with('status', 'Contraseña actualizada. Ya puedes iniciar sesión.');
    }
}
