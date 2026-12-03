<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Authentication\LoginAttemptCooldown;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\View\View;

class InstitutionalAccountSecurityController extends Controller
{
    public function index(Request $request, AuditLogger $audit): View
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('users.security.manage'), 403);

        $audit->record('CONSULTA_USUARIO', 'actividad_usuario', null, 'EXITOSO', [
            'tipo_consulta' => 'CUENTAS_BLOQUEADAS',
        ]);

        $accounts = DB::table('usuarios')
            ->whereNotNull('bloqueada_at')
            ->orderByDesc('bloqueada_at')
            ->paginate(15, [
                'rut', 'public_id', 'nombre', 'apellidoPaterno', 'apellidoMaterno',
                'intentos_fallidos', 'bloqueada_at',
            ], 'cuentas_pagina')
            ->withQueryString();

        return view('audit.account-security', compact('accounts'));
    }

    public function activate(
        string $userPublicId,
        Request $request,
        AuditLogger $audit,
        LoginAttemptCooldown $loginCooldown
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('users.security.manage'), 403);

        $account = DB::transaction(function () use ($userPublicId): ?object {
            $account = DB::table('usuarios')->where('public_id', $userPublicId)->lockForUpdate()->first();
            if (! $account || $account->bloqueada_at === null) {
                return null;
            }

            DB::table('usuarios')->where('rut', $account->rut)->update([
                'activo' => true,
                'intentos_fallidos' => 0,
                'bloqueada_at' => null,
            ]);

            return $account;
        });
        abort_unless($account, 404);

        $loginCooldown->clearForRut((string) $account->rut);
        $audit->record('REACTIVACION_CUENTA', 'usuarios', null, 'EXITOSO', ['rut' => $account->rut]);

        return redirect()->route('institutional-account-security.index')->with(
            'status', 'La cuenta fue reactivada. El usuario ya puede iniciar sesión.'
        );
    }

    public function updatePassword(
        string $userPublicId,
        Request $request,
        AuditLogger $audit
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('users.security.manage'), 403);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:12', 'confirmed'],
        ], [
            'password.min' => 'La nueva contraseña debe tener al menos 12 caracteres.',
            'password.confirmed' => 'La confirmación no coincide con la nueva contraseña.',
        ]);
        $account = DB::table('usuarios')->where('public_id', $userPublicId)->first(['rut']);
        abort_unless($account, 404);

        DB::table('usuarios')->where('rut', $account->rut)->update([
            'password_hash' => Hash::make($data['password']),
        ]);
        $audit->record('RESTABLECIMIENTO_CONTRASENA', 'usuarios', null, 'EXITOSO', ['rut' => $account->rut]);

        return redirect()->route('institutional-account-security.index')->with(
            'status', 'La contraseña fue cambiada. Si la cuenta sigue desactivada, reactívala desde la lista.'
        );
    }
}
