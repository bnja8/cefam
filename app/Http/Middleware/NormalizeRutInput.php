<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use App\Support\People\Rut;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NormalizeRutInput
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->merge($this->normalize($request->input()));

        return $next($request);
    }

    private function normalize(array $input): array
    {
        foreach ($input as $key => $value) {
            if (is_array($value)) {
                $input[$key] = $this->normalize($value);
                continue;
            }

            if (is_string($value)
                && (strtolower((string) $key) === 'rut' || str_ends_with(strtolower((string) $key), '_rut'))) {
                $input[$key] = Rut::limpiarRut($value);
            }
        }

        return $input;
    }
}
