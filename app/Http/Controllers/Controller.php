<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\Auth;

abstract class Controller
{
    protected function authorizePermission(
        string $permission,
        AuditLogger $audit,
        string $entity,
        int|string|null $recordId = null
    ): void {
        $user = Auth::user();
        if ($user instanceof Usuario && $user->hasPermission($permission)) {
            return;
        }

        $audit->record(
            'ACCESO_DENEGADO',
            $entity,
            is_int($recordId) ? $recordId : null,
            'RECHAZADO',
            is_string($recordId) ? ['rut' => $recordId] : []
        );
        abort(403);
    }

    protected function authorizeAdministrator(AuditLogger $audit, string $entity, int|string|null $recordId = null): void
    {
        $user = Auth::user();
        $authorized = $user instanceof Usuario
            && ($user->isSystemAdmin()
                || ($entity === 'usuarios'
                    && ($user->isGerencia() || $user->isSiteAdmin())
                    && $user->hasPermission('users.manage')));
        if (! $authorized) {
            $audit->record(
                'ACCESO_DENEGADO',
                $entity,
                is_int($recordId) ? $recordId : null,
                'RECHAZADO',
                is_string($recordId) ? ['rut' => $recordId] : []
            );
            abort(403);
        }
    }
}
