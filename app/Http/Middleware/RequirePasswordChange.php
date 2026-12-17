<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use App\Models\Usuario;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class RequirePasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof Usuario || ! $user->password_change_required) {
            return $next($request);
        }

        $expiresAt = $user->temporary_password_expires_at;
        if ($expiresAt === null || ! $expiresAt->isFuture()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => 'La contraseña temporal venció. Solicita otra para continuar.'], 401)
                : redirect()->route('login')->withErrors([
                    'rut' => 'La contraseña temporal venció. Solicita otra para continuar.',
                ]);
        }

        if ($request->routeIs('temporary-password.*', 'logout', 'api.logout')) {
            return $next($request);
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return new JsonResponse([
                'message' => 'Debes cambiar tu contraseña temporal para continuar.',
                'password_change_required' => true,
            ], 423);
        }

        return new RedirectResponse(route('temporary-password.form'));
    }
}
