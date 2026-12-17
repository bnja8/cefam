<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountSessionCurrent
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user instanceof Usuario) {
            return $next($request);
        }

        $session = $request->hasSession() ? $request->session() : null;
        $sessionVersion = $session?->get('auth_session_version');
        $sessionIsCurrent = $session === null
            || (is_numeric($sessionVersion)
                && (int) $sessionVersion === (int) $user->auth_session_version);

        if ($user->activo && $user->bloqueada_at === null && $sessionIsCurrent) {
            return $next($request);
        }

        $reason = ! $user->activo
            ? 'cuenta_desactivada_administrativamente'
            : ($user->bloqueada_at !== null ? 'cuenta_bloqueada' : 'sesion_revocada');
        $this->audit->record('SESION_INVALIDADA', 'usuarios', null, 'RECHAZADO', [
            'motivo' => $reason,
            'ruta' => $request->route()?->getName(),
        ]);

        Auth::logout();
        if ($session !== null) {
            $session->invalidate();
            $session->regenerateToken();
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'La sesión ya no es válida. Inicia sesión nuevamente.'], 401);
        }

        return redirect()->route('login')->withErrors([
            'rut' => 'La sesión ya no es válida. Inicia sesión nuevamente.',
        ]);
    }
}
