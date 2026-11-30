<?php

namespace App\Services\Authentication;

use App\Support\People\Rut;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class LoginAttemptCooldown
{
    private const DELAYS_SECONDS = [10, 60, 600, 1200, 1800];

    private const FAILED_ATTEMPTS_BEFORE_COOLDOWN = 3;

    private const ATTEMPT_HISTORY_SECONDS = 86400;

    // Separa el nuevo contador de intentos para que el historial anterior no omita los tres intentos iniciales sin espera.
    private const ATTEMPT_COUNTER_SUFFIX = ':attempts:v2';

    public function remainingFor(Request $request): int
    {
        return RateLimiter::availableIn($this->keyForRequest($request).':wait');
    }

    public function registerFailedAttempt(Request $request): int
    {
        $key = $this->keyForRequest($request);
        $attempts = RateLimiter::hit($key.self::ATTEMPT_COUNTER_SUFFIX, self::ATTEMPT_HISTORY_SECONDS);

        // Permite enviar tres intentos sin espera; al rechazar el tercero activa el contador antes del siguiente.
        if ($attempts < self::FAILED_ATTEMPTS_BEFORE_COOLDOWN) {
            return 0;
        }

        $cooldownAttempt = $attempts - self::FAILED_ATTEMPTS_BEFORE_COOLDOWN + 1;
        $delayIndex = min($cooldownAttempt - 1, count(self::DELAYS_SECONDS) - 1);
        $delay = self::DELAYS_SECONDS[$delayIndex];

        RateLimiter::hit($key.':wait', $delay);

        return $delay;
    }

    public function holdFor(Request $request, int $seconds): void
    {
        $key = $this->keyForRequest($request).':wait';
        RateLimiter::clear($key);
        RateLimiter::hit($key, max(1, $seconds));
    }

    public function clearForRut(string $rut): void
    {
        $key = $this->accountKey(Rut::limpiarRut($rut));
        RateLimiter::clear($key.':attempts');
        RateLimiter::clear($key.self::ATTEMPT_COUNTER_SUFFIX);
        RateLimiter::clear($key.':wait');
    }

    private function keyForRequest(Request $request): string
    {
        $rut = $request->input('rut');
        $canonicalRut = is_string($rut) && strlen($rut) <= 32 ? Rut::limpiarRut($rut) : '';

        if ($canonicalRut !== '' && Rut::validarRut($canonicalRut)) {
            return $this->accountKey($canonicalRut);
        }

        // Malformed identifiers share an IP bucket so changing invalid RUT text cannot bypass the wait.
        $source = ($request->ip() ?? 'unknown').'|'.$canonicalRut;

        return 'login-progressive:invalid:'.hash('sha256', $source);
    }

    private function accountKey(string $canonicalRut): string
    {
        // Key by account across devices so changing networks does not reset a known account's cooldown.
        return 'login-progressive:account:'.hash('sha256', $canonicalRut);
    }
}
