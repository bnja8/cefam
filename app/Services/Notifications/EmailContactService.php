<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Notifications;

use App\Mail\SystemMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class EmailContactService
{
    public function sendVerification(string $subjectType, string $rut): void
    {
        $subject = $this->subject($subjectType, $rut);
        if (! $subject || ! is_string($subject->email) || $subject->email === '') {
            return;
        }
        if ($subjectType === 'paciente' && $subject->email_consent_at === null) {
            return;
        }
        if ($subject->email_verified_at !== null) {
            return;
        }

        $token = Str::random(64);
        DB::table('email_verification_tokens')->updateOrInsert(
            ['subject_type' => $subjectType, 'subject_rut' => $rut],
            [
                'email' => $subject->email,
                'token_hash' => hash('sha256', $token),
                'expires_at' => now()->addHour(),
                'created_at' => now(),
            ]
        );

        Mail::to($subject->email)->queue(new SystemMessage(
            'Confirma tu correo electrónico',
            'Confirma que esta dirección te pertenece para habilitar las comunicaciones del sistema.',
            'Confirmar correo',
            route('email-verification.show', ['token' => $token])
        ));
    }

    public function hasValidToken(string $token): bool
    {
        return DB::table('email_verification_tokens')
            ->where('token_hash', hash('sha256', $token))
            ->where('expires_at', '>', now())
            ->exists();
    }

    public function verify(string $token): bool
    {
        return DB::transaction(function () use ($token): bool {
            $verification = DB::table('email_verification_tokens')
                ->where('token_hash', hash('sha256', $token))
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();
            if (! $verification) {
                return false;
            }

            $subject = $this->subject((string) $verification->subject_type, (string) $verification->subject_rut, true);
            if (! $subject || $subject->email !== $verification->email) {
                DB::table('email_verification_tokens')
                    ->where('email_verification_token_id', $verification->email_verification_token_id)
                    ->delete();

                return false;
            }

            DB::table($verification->subject_type === 'usuario' ? 'usuarios' : 'pacientes')
                ->where('rut', $verification->subject_rut)
                ->update(['email_verified_at' => now()]);
            DB::table('email_verification_tokens')
                ->where('email_verification_token_id', $verification->email_verification_token_id)
                ->delete();

            return true;
        });
    }

    private function subject(string $type, string $rut, bool $lock = false): ?object
    {
        $table = match ($type) {
            'usuario' => 'usuarios',
            'paciente' => 'pacientes',
            default => null,
        };
        if ($table === null) {
            return null;
        }

        $query = DB::table($table)->where('rut', $rut);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first(['email', 'email_verified_at', ...($type === 'paciente' ? ['email_consent_at'] : [])]);
    }
}
