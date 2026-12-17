<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Authentication;

use App\Mail\SystemMessage;
use App\Services\Audit\AuditLogger;
use App\Support\People\PersonName;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AccountRecoveryService
{
    private const TEMPORARY_PASSWORD_TTL_MINUTES = 20;

    // Recupera una cuenta sólo si está activa, desbloqueada y tiene correo verificado.
    // La contraseña temporal se habilita después de confirmar que el correo fue enviado.
    public function sendTemporaryPassword(string $rut): bool
    {
        $key = 'temporary-password:'.hash('sha256', $rut);
        if (RateLimiter::tooManyAttempts($key, 1)) {
            return false;
        }
        RateLimiter::hit($key, 60);

        $user = DB::transaction(function () use ($rut): ?object {
            $user = DB::table('usuarios')
                ->join('personas', 'personas.persona_id', '=', 'usuarios.persona_id')
                ->where('usuarios.rut', $rut)
                ->where('activo', true)
                ->whereNull('bloqueada_at')
                ->whereNotNull('email')
                ->whereNotNull('email_verified_at')
                ->lockForUpdate()
                ->first([
                    'usuarios.rut',
                    'usuarios.email',
                    'personas.nombres',
                    'personas.apellido_paterno',
                    'personas.apellido_materno',
                ]);
            if (! $user) {
                return null;
            }

            $temporaryPassword = Str::random(32);
            return (object) [
                'email' => $user->email,
                'name' => PersonName::format($user),
                'temporary_password' => $temporaryPassword,
            ];
        });
        if (! $user) {
            return false;
        }

        try {
            Mail::to($user->email)->sendNow(new SystemMessage(
                'Contraseña temporal para tu cuenta',
                'Estimado(a) '.$user->name.'.'."\n\n"
                .'Tú u otra persona ha solicitado recuperar la contraseña de acceso a Farmacia Asistencial.'."\n\n"
                .'Tu nueva contraseña temporal es: '.$user->temporary_password."\n\n"
                .'Esta contraseña tiene una vigencia de 20 minutos. Una vez que ingreses al sistema, debes crear una nueva contraseña.'."\n\n"
                .'Si no solicitaste este cambio, contacta inmediatamente a tu establecimiento.'."\n\n"
                .'Saludos,'."\n"
                .'Farmacia Asistencial',
                'Ir al inicio de sesión',
                route('login')
            ));
        } catch (\Throwable $exception) {
            Log::warning('No se pudo enviar la contraseña temporal.', [
                'rut_hash' => hash('sha256', $rut),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            return false;
        }

        $updated = DB::transaction(function () use ($rut, $user): bool {
            $account = DB::table('usuarios')
                ->where('rut', $rut)
                ->where('activo', true)
                ->whereNull('bloqueada_at')
                ->where('email', $user->email)
                ->whereNotNull('email_verified_at')
                ->lockForUpdate()
                ->first(['rut']);
            if (! $account) {
                return false;
            }

            DB::table('usuarios')->where('rut', $rut)->update([
                'password_hash' => Hash::make($user->temporary_password),
                'password_change_required' => true,
                'temporary_password_expires_at' => now()->addMinutes(self::TEMPORARY_PASSWORD_TTL_MINUTES),
                'auth_session_version' => DB::raw('auth_session_version + 1'),
            ]);

            return true;
        });

        return $updated;
    }

    // Cambia la contraseña temporal por una definitiva dentro de su ventana de vigencia.
    // Actualiza la versión de sesión para revocar credenciales y sesiones anteriores.
    public function setNewPassword(string $rut, string $password, AuditLogger $audit): void
    {
        DB::transaction(function () use ($rut, $password, $audit): void {
            $user = DB::table('usuarios')
                ->where('rut', $rut)
                ->lockForUpdate()
                ->first(['rut', 'activo', 'bloqueada_at', 'password_change_required', 'temporary_password_expires_at']);
            abort_unless(
                $user
                    && (bool) $user->activo
                    && $user->bloqueada_at === null
                    && (bool) $user->password_change_required
                    && $user->temporary_password_expires_at !== null
                    && now()->lt($user->temporary_password_expires_at),
                403
            );

            DB::table('usuarios')->where('rut', $user->rut)->update([
                'password_hash' => Hash::make($password),
                'password_change_required' => false,
                'temporary_password_expires_at' => null,
                'auth_session_version' => DB::raw('auth_session_version + 1'),
            ]);
            $audit->record('RESTABLECIMIENTO_CONTRASENA', 'usuarios', null, 'EXITOSO', [
                'via' => 'contrasena_temporal',
            ]);
        });
    }
}
