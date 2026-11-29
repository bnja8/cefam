<?php

namespace App\Services\Audit;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class AuditLogger
{
    public function record(
        string $action,
        string $entity,
        ?int $recordId,
        string $result,
        array $details = [],
        ?string $actorRut = null
    ): void {
        $userAgent = request()->userAgent();
        // Auth::id() can expose an obsolete session identifier after an account was removed; resolve the user first so an audit event can never violate auditoria's nullable user foreign key.
        $resolvedActorRut = $actorRut ?? Auth::user()?->getAuthIdentifier();

        DB::table('auditoria')->insert([
            'usuario_rut' => $resolvedActorRut,
            'accion' => $action,
            'entidad' => $entity,
            'registro_id' => $recordId,
            'resultado' => $result,
            'detalle' => json_encode($details, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'ip_origen' => request()->ip(),
            'navegador' => is_string($userAgent) ? mb_substr($userAgent, 0, 500) : null,
            'fecha_hora' => now(),
        ]);
    }
}
