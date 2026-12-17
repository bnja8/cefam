<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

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

        $accounts = DB::table('usuarios as u')
            ->join('personas as p', 'p.persona_id', '=', 'u.persona_id')
            ->leftJoin('sedes as s', 's.sede_id', '=', 'u.sede_id')
            ->whereNotNull('u.bloqueada_at')
            ->orderByDesc('u.bloqueada_at')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
                'u.rut',
                'u.public_id',
                'p.nombres',
                'p.apellido_paterno',
                'p.apellido_materno',
                'u.sede_id',
                's.nombre as sede_nombre',
                'u.activo',
                'u.intentos_fallidos',
                'u.bloqueada_at',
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
            $account = DB::table('usuarios')
                ->where('public_id', $userPublicId)
                ->lockForUpdate()
                ->first(['rut', 'activo', 'bloqueada_at']);
            if (! $account || $account->bloqueada_at === null) {
                return null;
            }

            DB::table('usuarios')->where('rut', $account->rut)->update([
                'activo' => true,
                'intentos_fallidos' => 0,
                'bloqueada_at' => null,
                'auth_session_version' => DB::raw('auth_session_version + 1'),
            ]);

            return $account;
        });
        abort_unless($account, 404);

        $loginCooldown->clearForRut((string) $account->rut);
        $audit->record('REACTIVACION_CUENTA', 'usuarios', null, 'EXITOSO', [
            'rut' => $account->rut,
            'origen' => 'seguridad_institucional',
        ]);

        return redirect()->route('institutional-account-security.index')
            ->with('status', 'La cuenta bloqueada fue reactivada por Gerencia.');
    }

    public function updatePassword(
        string $userPublicId,
        Request $request,
        AuditLogger $audit
    ): RedirectResponse {
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->hasPermission('users.security.manage'), 403);

        $data = $request->validate([
            'password' => ['required', 'string', 'min:12', 'max:256', 'confirmed'],
        ], [
            'password.min' => 'La nueva contraseña debe tener al menos 12 caracteres.',
            'password.confirmed' => 'La confirmación no coincide con la nueva contraseña.',
        ]);

        $account = DB::transaction(function () use ($userPublicId, $data): ?object {
            $account = DB::table('usuarios')
                ->where('public_id', $userPublicId)
                ->lockForUpdate()
                ->first(['rut']);
            if (! $account) {
                return null;
            }

            DB::table('usuarios')->where('rut', $account->rut)->update([
                'password_hash' => Hash::make($data['password']),
                'auth_session_version' => DB::raw('auth_session_version + 1'),
            ]);

            return $account;
        });
        abort_unless($account, 404);

        $audit->record('RESTABLECIMIENTO_CONTRASENA', 'usuarios', null, 'EXITOSO', [
            'rut' => $account->rut,
            'origen' => 'seguridad_institucional',
        ]);

        return redirect()->route('institutional-account-security.index')
            ->with('status', 'La contraseña fue restablecida. El estado administrativo de la cuenta no fue modificado.');
    }
}
