<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use App\Support\Pagination\PaginationFragment;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ReturnPaginationFragment
{
    public function __construct(private readonly PaginationFragment $fragments) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $listingId = $request->header('X-Pagination-Listing');

        if ($listingId === null || $request->routeIs('login', 'temporary-password.form')
            || ! preg_match('/^[a-zA-Z0-9._-]{1,100}$/', $listingId)
            || $response->getStatusCode() < 200 || $response->getStatusCode() >= 300
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return $response;
        }

        $fragment = $this->fragments->extract($response->getContent(), $listingId);
        if ($fragment === null) {
            return response('No se encontró el listado solicitado.', 404)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return response($fragment)
            ->header('Content-Type', 'text/html; charset=UTF-8')
            ->header('Cache-Control', 'private, no-store');
    }
}
