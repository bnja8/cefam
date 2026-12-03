<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Authentication\AccountRecoveryService;
use App\Services\Authentication\LoginAttemptCooldown;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\UserNotificationService;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;

class AuthController extends Controller
{
    private const MAXIMUM_FAILED_ATTEMPTS = 3;

    public function create(): View
    {
        return view('auth.login');
    }

    // Verifica las credenciales y registra los intentos dentro de una transacción que bloquea la fila de la cuenta.
    public function store(
        Request $request,
        AuditLogger $audit,
        UserNotificationService $notifications,
        LoginAttemptCooldown $loginCooldown,
        AccountRecoveryService $accountRecovery
    ): JsonResponse|RedirectResponse {
        $cooldownRemaining = $loginCooldown->remainingFor($request);
        if ($cooldownRemaining > 0) {
            return $this->loginCooldownResponse($request, $cooldownRemaining);
        }

        $rut = $request->input('rut');
        $password = $request->input('password');
        if (! is_string($rut) || ! is_string($password) || strlen($rut) > 32 || strlen($password) > 256) {
            $this->recordUnmatchedAttempt($request, $audit, null);

            return $this->invalidCredentials($request, $loginCooldown);
        }

        $canonicalRut = Rut::limpiarRut($rut);
        if (! Rut::validarRut($canonicalRut)) {
            $this->recordUnmatchedAttempt($request, $audit, $canonicalRut);

            return $this->invalidCredentials($request, $loginCooldown);
        }

        $result = DB::transaction(function () use ($canonicalRut, $password, $audit): array {
            // Lock the account row while checking and incrementing so simultaneous requests cannot bypass the three-attempt limit.
            $user = Usuario::query()->where('rut', $canonicalRut)->lockForUpdate()->first();

            if (! $user instanceof Usuario) {
                $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                    'rut_intentado' => $canonicalRut,
                    'motivo' => 'cuenta_no_encontrada',
                ]);

                return ['user' => null, 'locked' => false];
            }

            if (! $user->activo) {
                $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                    'rut_intentado' => $canonicalRut,
                    'motivo' => $user->bloqueada_at ? 'cuenta_bloqueada' : 'cuenta_desactivada',
                ]);

                return ['user' => null, 'locked' => false];
            }

            if (Hash::check($password, $user->getAuthPassword())) {
                DB::table('usuarios')->where('rut', $canonicalRut)->update([
                    'intentos_fallidos' => 0,
                    'bloqueada_at' => null,
                ]);
                $audit->record('INICIO_SESION', 'autenticacion', null, 'EXITOSO', [], $canonicalRut);

                return ['user' => $user, 'locked' => false];
            }

            $failedAttempts = min(self::MAXIMUM_FAILED_ATTEMPTS, (int) $user->intentos_fallidos + 1);
            $isNowLocked = $failedAttempts >= self::MAXIMUM_FAILED_ATTEMPTS;
            DB::table('usuarios')->where('rut', $canonicalRut)->update([
                'intentos_fallidos' => $failedAttempts,
                'activo' => ! $isNowLocked,
                'bloqueada_at' => $isNowLocked ? now() : null,
            ]);
            $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                'rut_intentado' => $canonicalRut,
                'intentos_fallidos' => $failedAttempts,
                'limite' => self::MAXIMUM_FAILED_ATTEMPTS,
            ]);

            if ($isNowLocked) {
                $audit->record('CUENTA_BLOQUEADA', 'usuarios', null, 'EXITOSO', [
                    'rut' => $canonicalRut,
                    'motivo' => 'tres_intentos_fallidos',
                ]);
            }

            return ['user' => null, 'locked' => $isNowLocked];
        });

        if ($result['locked']) {
            $this->notifyGerencia($canonicalRut, $notifications);
            $accountRecovery->sendForLockedAccount($canonicalRut);
        }

        if ($result['user'] instanceof Usuario) {
            $loginCooldown->clearForRut($canonicalRut);
            Auth::login($result['user']);
            $request->session()->regenerate();

            return ($request->expectsJson() || $request->routeIs('api.*'))
                ? $this->authenticatedUserResponse($request)
                : redirect()->intended(route('dashboard'));
        }

        return $this->invalidCredentials($request, $loginCooldown);
    }

    private function recordUnmatchedAttempt(Request $request, AuditLogger $audit, ?string $canonicalRut): void
    {
        $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', array_filter([
            'rut_intentado' => $canonicalRut,
            'motivo' => 'formato_invalido',
        ], static fn (mixed $value): bool => $value !== null));
    }

    private function notifyGerencia(string $rut, UserNotificationService $notifications): void
    {
        if (! Route::has('institutional-account-security.index')) {
            return;
        }

        $managerRuts = DB::table('usuario_rol')
            ->join('roles', 'roles.rol_id', '=', 'usuario_rol.rol_id')
            ->join('usuarios', 'usuarios.rut', '=', 'usuario_rol.usuario_rut')
            ->where('usuarios.activo', true)
            ->where(function ($query): void {
                $query->where('roles.slug', 'gerencia')->orWhere('roles.nombre', 'Gerencia');
            })
            ->distinct()
            ->pluck('usuario_rol.usuario_rut');

        $accountName = DB::table('usuarios')->where('rut', $rut)->value('nombre');
        foreach ($managerRuts as $managerRut) {
            $notifications->create(
                (string) $managerRut,
                'CUENTA_BLOQUEADA',
                'Cuenta desactivada por intentos fallidos',
                'La cuenta '.($accountName ? $accountName.' ('.$rut.')' : $rut).' fue desactivada después de tres intentos de acceso incorrectos.',
                'Revisar seguridad de cuentas',
                route('institutional-account-security.index', [], false)
            );
        }
    }

    private function invalidCredentials(Request $request, LoginAttemptCooldown $loginCooldown): JsonResponse|RedirectResponse
    {
        $cooldownSeconds = $loginCooldown->registerFailedAttempt($request);

        if (! $request->expectsJson() && ! $request->routeIs('api.*')) {
            $response = redirect()->route('login')
                ->withErrors(['rut' => 'Credenciales inválidas'])
                ->withInput($request->only('rut'));

            if ($cooldownSeconds > 0) {
                $response->with('login_cooldown_until', now()->addSeconds($cooldownSeconds)->timestamp);
            } else {
                $request->session()->forget('login_cooldown_until');
            }

            return $response;
        }

        $response = [
            'message' => 'Credenciales inválidas',
            'errors' => ['rut' => ['Credenciales inválidas']],
        ];
        if ($cooldownSeconds > 0) {
            $response['retry_after'] = $cooldownSeconds;
        }

        return response()->json($response, 422);
    }

    // Web requests return to the login form with its countdown; API clients receive the same wait as structured data.
    private function loginCooldownResponse(Request $request, int $remaining): JsonResponse|RedirectResponse
    {
        if (! $request->expectsJson() && ! $request->routeIs('api.*')) {
            return redirect()->route('login')
                ->withErrors(['rut' => 'Espera antes de volver a intentar iniciar sesión.'])
                ->with('login_cooldown_until', now()->addSeconds($remaining)->timestamp)
                ->withInput($request->only('rut'));
        }

        return response()->json([
            'message' => 'Espera antes de volver a intentar iniciar sesión.',
            'retry_after' => $remaining,
        ], 423);
    }

    public function user(Request $request): JsonResponse
    {
        return $this->authenticatedUserResponse($request);
    }

    public function destroy(Request $request): JsonResponse|RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return ($request->expectsJson() || $request->routeIs('api.*'))
            ? response()->json(['data' => ['message' => 'Sesión cerrada']])
            : redirect()->route('login')->with('status', 'Sesión cerrada.');
    }

    private function authenticatedUserResponse(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);

        return response()->json([
            'data' => [
                'rut' => $user->rut,
                'nombre' => $user->nombre_completo,
                'roles' => $user->roles()->orderBy('roles.rol_id')->pluck('nombre')->all(),
            ],
        ]);
    }
}
