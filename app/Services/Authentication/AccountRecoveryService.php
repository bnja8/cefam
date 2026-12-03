<?php

namespace App\Services\Authentication;

use App\Mail\SystemMessage;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AccountRecoveryService
{
    public function sendForLockedAccount(string $rut): bool
    {
        $user = DB::table('usuarios')
            ->where('rut', $rut)
            ->where('activo', false)
            ->whereNotNull('bloqueada_at')
            ->whereNotNull('email')
            ->whereNotNull('email_verified_at')
            ->first(['email']);
        if (! $user) {
            return false;
        }

        $token = Str::random(64);
        DB::table('password_recovery_tokens')->updateOrInsert(
            ['usuario_rut' => $rut],
            [
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHour(),
                'created_at' => now(),
            ]
        );

        Mail::to($user->email)->queue(new SystemMessage(
            'Recupera el acceso a tu cuenta',
            'Tu cuenta se bloqueó después de varios intentos fallidos. Usa este enlace dentro de una hora para crear una contraseña nueva. No compartas el enlace.',
            'Crear una contraseña nueva',
            route('account-recovery.show', ['token' => $token])
        ));

        return true;
    }

    public function hasValidToken(string $token): bool
    {
        return DB::table('password_recovery_tokens')
            ->join('usuarios', 'usuarios.rut', '=', 'password_recovery_tokens.usuario_rut')
            ->where('password_recovery_tokens.token_hash', hash('sha256', $token))
            ->where('password_recovery_tokens.expires_at', '>', now())
            ->where('usuarios.activo', false)
            ->whereNotNull('usuarios.bloqueada_at')
            ->exists();
    }

    public function resetPassword(string $token, string $password, AuditLogger $audit): ?string
    {
        return DB::transaction(function () use ($token, $password, $audit): ?string {
            $recovery = DB::table('password_recovery_tokens')
                ->where('token_hash', hash('sha256', $token))
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            if (! $recovery) {
                return null;
            }

            $user = DB::table('usuarios')
                ->where('rut', $recovery->usuario_rut)
                ->lockForUpdate()
                ->first(['rut', 'activo', 'bloqueada_at']);
            if (! $user || (bool) $user->activo || $user->bloqueada_at === null) {
                DB::table('password_recovery_tokens')->where('usuario_rut', $recovery->usuario_rut)->delete();

                return null;
            }

            DB::table('usuarios')->where('rut', $user->rut)->update([
                'password_hash' => Hash::make($password),
                'activo' => true,
                'intentos_fallidos' => 0,
                'bloqueada_at' => null,
            ]);
            DB::table('password_recovery_tokens')->where('usuario_rut', $user->rut)->delete();
            $audit->record('RESTABLECIMIENTO_CONTRASENA', 'usuarios', null, 'EXITOSO', [
                'via' => 'enlace_de_recuperacion',
            ], (string) $user->rut);

            return (string) $user->rut;
        });
    }
}
