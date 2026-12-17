<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Records;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class RecordAccessService
{
    private const SECTIONS = [
        'pacientes', 'fichas', 'recetas', 'entregas', 'personal',
        'remesas', 'reposiciones', 'unidosis', 'productos', 'usuarios',
        'programas', 'personas_autorizadas', 'alertas', 'notificaciones', 'ingresos_pacientes',
        'catalogo', 'ajustes', 'roles', 'tratamientos', 'sedes', 'edificios', 'boxes',
    ];

    public function createContext(
        Request $request,
        string $section,
        string $publicId,
        ?int $expiresAfterMinutes = null
    ): array
    {
        abort_unless(
            $request->user()
            && in_array($section, self::SECTIONS, true)
            && $publicId !== '',
            403
        );

        $minutes = max(1, $expiresAfterMinutes ?? (int) config('record_access.link_ttl_minutes', 10));
        $expires = now()->addMinutes($minutes);
        $contextId = Str::random(64);

        $request->session()->put("registro_contextos.{$contextId}", [
            'seccion' => $section,
            'registro_id' => $publicId,
            'usuario_id' => (string) $request->user()->getAuthIdentifier(),
            'expira' => $expires->timestamp,
        ]);

        $this->cleanupExpired($request->session());

        return [
            'contexto' => $contextId,
            'expira' => $expires->timestamp,
        ];
    }

    public function signedUrl(
        string $routeName,
        array $parameters,
        Request $request,
        string $section,
        string $publicId
    ): string {
        $context = $this->createContext($request, $section, $publicId);
        $parameters['contexto'] = $context['contexto'];

        return URL::temporarySignedRoute(
            $routeName,
            now()->createFromTimestamp($context['expira']),
            $parameters
        );
    }

    public function signedRoute(
        string $routeName,
        string $section,
        string $publicId,
        array $parameters = [],
        ?Request $request = null,
        ?int $expiresAfterMinutes = null
    ): string {
        $request ??= request();
        $context = $this->createContext($request, $section, $publicId, $expiresAfterMinutes);
        $parameters['contexto'] = $context['contexto'];

        return URL::temporarySignedRoute(
            $routeName,
            now()->createFromTimestamp($context['expira']),
            $parameters
        );
    }

    public function cleanupExpired(Session $session): void
    {
        $contexts = $session->get('registro_contextos', []);
        if (! is_array($contexts)) {
            $session->put('registro_contextos', []);

            return;
        }

        foreach ($contexts as $contextId => $context) {
            if (! is_array($context)
                || ! isset($context['expira'])
                || (int) $context['expira'] < now()->timestamp) {
                unset($contexts[$contextId]);
            }
        }
        $session->put('registro_contextos', $contexts);
    }
}
