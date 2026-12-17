<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateSiteScopeContext
{
    public function __construct(private readonly ValidateRecordContext $recordContext) {}

    public function handle(
        Request $request,
        Closure $next,
        string $section,
        string $ability = 'view',
        string ...$mutableQueryParameters
    ): Response {
        if ($request->query->has('sede_id')) {
            abort(404);
        }

        if (! $request->query->has('sede')) {
            return $next($request);
        }

        // Search filters and pagination may change after rendering; the signed sede UUID and its user session context remain protected.
        return $this->recordContext->handle(
            $request,
            $next,
            $section,
            'sede',
            $ability,
            ...$mutableQueryParameters
        );
    }
}
