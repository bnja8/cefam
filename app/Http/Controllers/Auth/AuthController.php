<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Mail\SystemMessage;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Authentication\LoginAttemptCooldown;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(
        Request $request,
        AuditLogger $audit,
        LoginAttemptCooldown $loginCooldown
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
            $user = Usuario::query()->where('rut', $canonicalRut)->first();

            if (! $user instanceof Usuario) {
                $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                    'rut_intentado' => $canonicalRut,
                    'motivo' => 'cuenta_no_encontrada',
                ]);

                return ['user' => null, 'password_change_required' => false];
            }

            if (! $user->activo || $user->bloqueada_at !== null) {
                $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                    'rut_intentado' => $canonicalRut,
                    'motivo' => $user->bloqueada_at !== null
                        ? 'cuenta_bloqueada'
                        : 'cuenta_desactivada_administrativamente',
                ]);

                return ['user' => null, 'password_change_required' => false];
            }

            if (Hash::check($password, $user->getAuthPassword())) {
                $passwordChangeRequired = (bool) $user->password_change_required;
                if ($passwordChangeRequired
                    && ($user->temporary_password_expires_at === null || ! $user->temporary_password_expires_at->isFuture())) {
                    $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                        'rut_intentado' => $canonicalRut,
                        'motivo' => 'contrasena_temporal_vencida',
                    ]);

                    return ['user' => null, 'password_change_required' => false];
                }
                $audit->record('INICIO_SESION', 'autenticacion', null, 'EXITOSO', [], $canonicalRut);

                return ['user' => $user, 'password_change_required' => $passwordChangeRequired];
            }

            $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', [
                'rut_intentado' => $canonicalRut,
                'motivo' => 'contrasena_incorrecta',
            ]);

            return ['user' => null, 'password_change_required' => false];
        });

        if ($result['user'] instanceof Usuario) {
            $loginCooldown->clearForRut($canonicalRut);
            Auth::login($result['user']);
            $request->session()->regenerate();
            $request->session()->put('auth_session_version', (int) $result['user']->auth_session_version);
            $this->notifySuccessfulLogin($result['user'], $request);

            if ($result['password_change_required']) {
                return ($request->expectsJson() || $request->routeIs('api.*'))
                    ? response()->json([
                        'message' => 'Debes cambiar tu contraseña temporal para continuar.',
                        'password_change_required' => true,
                    ], 423)
                    : redirect()->route('temporary-password.form');
            }

            return ($request->expectsJson() || $request->routeIs('api.*'))
                ? $this->authenticatedUserResponse($request)
                : redirect()->intended(route('dashboard'));
        }

        return $this->invalidCredentials($request, $loginCooldown);
    }

    private function notifySuccessfulLogin(Usuario $user, Request $request): void
    {
        if (! $user->email || ! $user->email_verified_at) {
            return;
        }

        $device = mb_substr((string) $request->userAgent(), 0, 500);
        $ip = $request->ip() ?? 'No disponible';
        $message = 'Se inició sesión en tu cuenta el '.now()->format('d/m/Y H:i:s').".\n"
            .'Dispositivo/navegador: '.($device !== '' ? $device : 'No identificado')."\n"
            .'Dirección IP: '.$ip.".\n"
            .'Si no reconoces este acceso, solicita una contraseña temporal desde la página de inicio de sesión.';

        Mail::to($user->email)->queue(new SystemMessage('Nuevo inicio de sesión en tu cuenta', $message));
    }

    private function recordUnmatchedAttempt(Request $request, AuditLogger $audit, ?string $canonicalRut): void
    {
        $audit->record('INICIO_SESION_FALLIDO', 'autenticacion', null, 'RECHAZADO', array_filter([
            'rut_intentado' => $canonicalRut,
            'motivo' => 'formato_invalido',
        ], static fn (mixed $value): bool => $value !== null));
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
