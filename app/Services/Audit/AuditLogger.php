<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Audit;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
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
        $user = Auth::user();
        $resolvedActorRut = $actorRut ?? $user?->getAuthIdentifier();
        if ($user instanceof Usuario) {
            $sedeContext = app(SedeContext::class);
            if ($sedeContext->isAuditingSite($user)) {
                $activeRole = $sedeContext->currentAuditorRole($user);
                $details = array_merge($details, [
                    'modo_operacion' => 'auditoria_sede',
                    'sede_operativa_id' => $sedeContext->currentSedeId($user),
                    'rol_operativo_id' => $activeRole?->rol_id,
                    'rol_operativo' => $activeRole?->slug,
                ]);
            }
        }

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
