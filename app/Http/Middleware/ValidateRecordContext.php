<?php
// Propósito: Protege una etapa del flujo HTTP y valida permisos, sesión, identidad o contexto antes de continuar.

namespace App\Http\Middleware;

use App\Models\RecordAccessRecord;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class ValidateRecordContext
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly RecordAccessService $recordAccess,
    )
    {
    }

    public function handle(
        Request $request,
        Closure $next,
        ?string $section = null,
        ?string $publicIdParameter = null,
        ?string $ability = null,
        string ...$mutableQueryParameters
    ): Response
    {
        $rawContextId = $request->route('contexto') ?? $request->query('contexto', '');
        $contextId = is_string($rawContextId) ? $rawContextId : '';

        if (! $request->user()) {
            $this->reject($request, 'USUARIO_NO_AUTENTICADO', $section, $contextId);
        }

        $this->recordAccess->cleanupExpired($request->session());

        if (! $request->hasValidSignatureWhileIgnoring($mutableQueryParameters)) {
            $this->reject($request, 'FIRMA_INVALIDA', $section, $contextId);
        }

        $context = $contextId !== ''
            ? $request->session()->get("registro_contextos.{$contextId}")
            : null;

        $publicId = $publicIdParameter
            ? (string) ($request->route($publicIdParameter) ?? $request->query($publicIdParameter, ''))
            : (string) ($request->route('public_id') ?? $request->query('public_id', ''));

        $valid = is_array($context)
            && $section !== null
            && ($context['seccion'] ?? null) === $section
            && hash_equals((string) ($context['registro_id'] ?? ''), $publicId)
            && (string) ($context['usuario_id'] ?? '') === (string) $request->user()?->getAuthIdentifier()
            && (int) ($context['expira'] ?? 0) >= now()->timestamp;

        if (! $valid) {
            $this->reject($request, 'CONTEXTO_INVALIDO', $section, $contextId);
        }

        $record = new RecordAccessRecord();
        $record->forceFill([
            'section' => $section,
            'public_id' => $publicId,
        ]);
        $ability ??= in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true)
            ? 'update'
            : 'view';
        if (! in_array($ability, ['view', 'create', 'update'], true)) {
            $this->reject($request, 'OPERACION_INVALIDA', $section, $contextId);
        }
        if (! Gate::allows($ability, $record)) {
            $this->reject($request, 'POLITICA_DENEGADA', $section, $contextId);
        }

        return $next($request);
    }

    private function reject(Request $request, string $reason, ?string $section, string $contextId): never
    {
        $this->audit->record('ACCESO_DENEGADO', $section ?? 'registro', null, 'RECHAZADO', [
            'motivo' => $reason,
            'ruta' => $request->route()?->getName(),
            'contexto_presente' => $contextId !== '',
        ]);
        abort(403);
    }
}
