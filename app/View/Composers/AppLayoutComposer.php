<?php
// Propósito: Prepara datos o enlaces derivados para las vistas de Laravel.

namespace App\View\Composers;

use App\Models\Usuario;
use App\Services\Modules\ModuleNavigation;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class AppLayoutComposer
{
    public function __construct(
        private readonly ModuleNavigation $navigation,
        private readonly SedeContext $sedeContext,
        private readonly Request $request,
    ) {}

    public function compose(View $view): void
    {
        $user = Auth::user();
        if ($this->request->header('X-Partial-Navigation') === 'true') {
            $view->with([
                'isGerencia' => $user instanceof Usuario
                    && $user->isGerencia()
                    && ! $this->sedeContext->isAuditingSite($user),
            ]);

            return;
        }

        $userRoles = $user instanceof Usuario
            ? $user->roles()->orderBy('roles.rol_id')->pluck('nombre')
            : collect();
        $isSiteAuditor = $user instanceof Usuario
            && $this->sedeContext->isAuditingSite($user);
        $userName = $user instanceof Usuario ? $user->nombre_completo : '';
        $userAvatar = collect(preg_split('/\s+/', trim($userName), -1, PREG_SPLIT_NO_EMPTY))
            ->map(static fn (string $part): string => mb_substr($part, 0, 1))
            ->take(2)
            ->join('');
        $permissions = $user instanceof Usuario ? $user->effectivePermissions() : [];
        $navigation = $user instanceof Usuario ? $this->navigation->navigationFor($user, $permissions) : [];

        $view->with([
            'userRoles' => $userRoles,
            'userName' => $userName,
            'userAvatar' => $userAvatar,
            'isGerencia' => $user instanceof Usuario && $user->isGerencia() && ! $isSiteAuditor,
            'isSiteAuditor' => $isSiteAuditor,
            'isSiteAdministrator' => ($user instanceof Usuario && $user->isSiteAdmin()) || $isSiteAuditor,
            'canViewDashboard' => in_array('dashboard.view', $permissions, true),
            'moduleNavigation' => $navigation,
            'activeNavigationRoute' => $this->navigation->activeRouteFor($navigation, $this->request->route()?->getName()),
        ]);
    }
}
