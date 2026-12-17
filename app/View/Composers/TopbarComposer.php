<?php
// Propósito: Prepara datos o enlaces derivados para las vistas de Laravel.

namespace App\View\Composers;

use App\Services\Records\RecordAccessService;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\View\View;

class TopbarComposer
{
    public function __construct(
        private readonly Request $request,
        private readonly RecordAccessService $recordAccess,
        private readonly SedeContext $sedeContext,
    ) {}

    public function compose(View $view): void
    {
        $userRut = Auth::id();
        $notifications = collect();
        $notificationCount = 0;
        $unreadNotificationCount = 0;
        $user = Auth::user();
        $systemAdmin = $user instanceof Usuario && $user->isSystemAdmin();
        $isGerencia = $user instanceof Usuario && $user->isGerencia();
        $isSiteAuditor = $user instanceof Usuario && $this->sedeContext->isAuditingSite($user);
        $activeSedeId = $this->sedeContext->currentSedeId($user instanceof Usuario ? $user : null);
        $activeAuditorRole = $isSiteAuditor ? $this->sedeContext->currentAuditorRole($user) : null;
        $auditorRoleOptions = $isSiteAuditor ? $this->sedeContext->auditorRoleOptions($user) : collect();
        $sedeOptions = $systemAdmin
            ? DB::table('sedes')->where('activa', true)->orderBy('nombre')->get(['sede_id', 'nombre'])
            : collect();
        $currentSedeName = $activeSedeId !== null
            ? DB::table('sedes')->where('sede_id', $activeSedeId)->value('nombre')
            : ($user instanceof Usuario && $user->sede_id ? DB::table('sedes')->where('sede_id', $user->sede_id)->value('nombre') : null);

        if ($userRut !== null) {
            $userNotifications = DB::table('notificaciones')->where('usuario_rut', $userRut);
            $notificationCount = (clone $userNotifications)->count();
            $unreadNotificationCount = (clone $userNotifications)->whereNull('leida_at')->count();
            $notifications = (clone $userNotifications)
                ->orderByDesc('created_at')
                ->orderByDesc('notificacion_id')
                ->limit(10)
                ->get()
                ->map(function (object $notification): object {
                    $notification->icon = match ($notification->tipo) {
                        'REPOSICION_PENDIENTE' => 'fa-truck-ramp-box',
                        'VENCIMIENTO_ASIGNADO' => 'fa-hourglass-half',
                        'ALERTA_RESUELTA' => 'fa-circle-check',
                        'ALERTA_REASIGNADA' => 'fa-user-check',
                        'CUENTA_BLOQUEADA' => 'fa-user-lock',
                        default => 'fa-triangle-exclamation',
                    };
                    $createdAt = Carbon::parse($notification->created_at)->locale('es');
                    $notification->created_at_iso = $createdAt->toIso8601String();
                    $notification->created_at_title = $createdAt->format('d/m/Y H:i');
                    $notification->created_at_relative = $createdAt->diffForHumans();
                    $notification->open_url = is_string($notification->public_id) && $notification->public_id !== ''
                        ? $this->recordAccess->signedRoute(
                            'notifications.open',
                            'notificaciones',
                            $notification->public_id,
                            ['notificationPublicId' => $notification->public_id],
                            $this->request
                        )
                        : null;

                    return $notification;
                });
        }

        $view->with([
            'userNotifications' => $notifications,
            'notificationCount' => $notificationCount,
            'unreadNotificationCount' => $unreadNotificationCount,
            'systemAdmin' => $systemAdmin,
            'isGerencia' => $isGerencia,
            'isSiteAuditor' => $isSiteAuditor,
            'activeSedeId' => $activeSedeId,
            'currentSedeName' => $currentSedeName,
            'sedeOptions' => $sedeOptions,
            'activeAuditorRole' => $activeAuditorRole,
            'auditorRoleOptions' => $auditorRoleOptions,
        ]);
    }
}
