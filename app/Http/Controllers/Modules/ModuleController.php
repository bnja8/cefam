<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Modules;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Modules\ModuleQueryService;
use App\Services\Modules\ModuleUserManagementService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeManagementLinkService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ModuleController extends Controller
{
    private const MODULES = [
        'recetas' => ['Recetas médicas', 'Consulta de prescripciones y su vigencia.'],
        'programas' => ['Programas de Salud', 'Cobertura y programas activos de la red asistencial.'],
        'remesas' => ['Remesas', 'Recepciones y remesas de abastecimiento registradas.'],
        'personas-autorizadas' => ['Personas Autorizadas', 'Personas autorizadas a retirar medicamentos por pacientes.'],
        'reportes' => ['Reportes de farmacia e inventario', 'Entregas, existencias por categoría, movimientos, lotes agotados y medicamentos controlados.'],
        'administracion' => ['Administración', 'Usuarios y roles del sistema.'],
        'libro-digital' => ['Libro digital', 'Movimientos de medicamentos controlados.'],
        'alertas' => ['Alertas', 'Supervisión de stock crítico y situaciones operativas.'],
    ];

    public function show(
        string $module,
        Request $request,
        AuditLogger $audit,
        ModuleQueryService $moduleQuery,
        RecordAccessService $recordAccess,
        SedeManagementLinkService $siteLinks,
        ModuleUserManagementService $userManagement
    ): View|JsonResponse {
        abort_unless(isset(self::MODULES[$module]), 404);

        $user = Auth::user();
        $requiredPermission = match ($module) {
            'administracion' => 'users.view',
            'reportes' => 'reports.view',
            default => null,
        };
        if ($requiredPermission !== null
            && (! $user instanceof Usuario || ! $user->hasPermission($requiredPermission))) {
            $audit->record('ACCESO_DENEGADO', $module, null, 'RECHAZADO');
            abort(403);
        }

        $screen = $request->route('screen', 'list');
        $canManageUsers = $module === 'administracion'
            && $user instanceof Usuario
            && $user->hasPermission('users.manage');
        $managementSedeId = $module === 'administracion'
            ? $userManagement->userManagementSiteId($request, $siteLinks)
            : null;
        $managementSedePublicId = $siteLinks->publicIdFor($managementSedeId);
        $usersIndexUrl = $request->routeIs('modules.show')
            ? route('modules.show', array_filter([
                'module' => $module,
                'sede' => $managementSedePublicId,
            ]))
            : $siteLinks->signedRoute('users.index', 'usuarios', $managementSedeId, $request);
        $usersCreateUrl = $siteLinks->signedRoute('users.create', 'usuarios', $managementSedeId, $request);
        $personLookupUrl = $module === 'administracion'
            && $screen === 'create-user'
            && $managementSedeId !== null
            && $user instanceof Usuario
                ? $siteLinks->signedRoute('people.lookup', 'roles', $managementSedeId, $request)
                : route('people.lookup');
        // Issue a signed POST destination only on the account form; list pages do not need another live session context.
        $usersStoreUrl = $screen === 'create-user'
            ? $siteLinks->signedRoute('users.store', 'usuarios', $managementSedeId, $request)
            : null;

        if ($module === 'administracion' && $screen === 'create-user') {
            $this->authorizeAdministrator($audit, 'usuarios');
            $canChooseSede = $user instanceof Usuario && $user->isSystemAdmin();
            $systemAdminSites = $canChooseSede
                ? DB::table('sedes')->where('activa', true)->orderBy('nombre')->get(['sede_id', 'nombre'])
                : collect();
            $personLookupSiteUrls = $systemAdminSites
                ->mapWithKeys(fn ($sede) => [
                    (string) $sede->sede_id => $siteLinks->signedRoute(
                        'people.lookup',
                        'roles',
                        (int) $sede->sede_id,
                        $request
                    ),
                ])
                ->all();

            if ($request->expectsJson()) {
                return response()->json(['data' => [], 'options' => [
                    'roles' => $userManagement->availableRoles(null, $managementSedeId),
                    'personal' => $userManagement->availablePersonal(null, $managementSedeId),
                    'sedes' => $systemAdminSites,
                    'activeSedeId' => $managementSedeId,
                    'personLookupSiteUrls' => $personLookupSiteUrls,
                ]]);
            }

            return view('modules.show', [
                'canManageUsers' => $canManageUsers,
                'canChooseSede' => $canChooseSede,
                'title' => self::MODULES[$module][0],
                'description' => self::MODULES[$module][1],
                'module' => $module,
                'screen' => $screen,
                'roles' => $userManagement->availableRoles(null, $managementSedeId),
                'personal' => $userManagement->availablePersonal(null, $managementSedeId),
                'sedes' => $systemAdminSites,
                'activeSedeId' => $managementSedeId,
                'managementSedeId' => $managementSedeId,
                'managementSedePublicId' => $managementSedePublicId,
                'usersIndexUrl' => $usersIndexUrl,
                'usersCreateUrl' => $usersCreateUrl,
                'usersStoreUrl' => $usersStoreUrl,
                'personLookupUrl' => $personLookupUrl,
                'personLookupSiteUrls' => $personLookupSiteUrls,
            ]);
        }

        $filters = $module === 'administracion'
            ? $request->validate([
                'buscar' => ['nullable', 'string', 'max:100'],
                'estado' => ['nullable', Rule::in(['activo', 'inactivo'])],
                'rol_id' => ['nullable', 'integer', 'exists:roles,rol_id'],
            ])
            : [];
        $filters += ['buscar' => null, 'estado' => null, 'rol_id' => null];

        $rows = $moduleQuery->rows($module, $filters, $managementSedeId);
        if ($canManageUsers && $rows instanceof LengthAwarePaginator) {
            $routePrefix = $request->routeIs('api.v1.*') ? 'api.v1.' : '';
            $rows->getCollection()->each(function ($row) use ($request, $recordAccess, $routePrefix, $managementSedePublicId): void {
                if (! is_string($row->public_id) || $row->public_id === '') {
                    return;
                }

                $recordParameters = ['userPublicId' => $row->public_id];
                if ($managementSedePublicId !== null) {
                    $recordParameters['sede'] = $managementSedePublicId;
                }
                $row->edit_url = $recordAccess->signedRoute(
                    $routePrefix.'users.edit', 'usuarios', $row->public_id,
                    $recordParameters, $request
                );
                $row->update_url = $recordAccess->signedRoute(
                    $routePrefix.'users.update', 'usuarios', $row->public_id,
                    $recordParameters, $request
                );
                $row->toggle_url = $recordAccess->signedRoute(
                    $routePrefix.'users.toggle', 'usuarios', $row->public_id,
                    $recordParameters, $request
                );
            });
        }

        if ($request->expectsJson()) {
            $isPaginated = $rows instanceof LengthAwarePaginator;

            return response()->json([
                'data' => $isPaginated ? $rows->items() : $rows,
                'meta' => $isPaginated ? [
                    'current_page' => $rows->currentPage(),
                    'last_page' => $rows->lastPage(),
                    'per_page' => $rows->perPage(),
                    'total' => $rows->total(),
                ] : null,
                'options' => ['roles' => $userManagement->availableRoles(null, $managementSedeId)],
            ]);
        }

        return view('modules.show', [
            'canManageUsers' => $canManageUsers,
            'currentUserRut' => $user?->rut,
            'title' => self::MODULES[$module][0],
            'description' => self::MODULES[$module][1],
            'rows' => $rows,
            'module' => $module,
            'screen' => 'list',
            'filters' => $filters,
            'roles' => $module === 'administracion' ? $userManagement->availableRoles(null, $managementSedeId) : collect(),
            'managementSedeId' => $managementSedeId,
            'managementSedePublicId' => $managementSedePublicId,
            'usersIndexUrl' => $usersIndexUrl,
            'usersCreateUrl' => $usersCreateUrl,
            'usersStoreUrl' => $usersStoreUrl,
        ]);
    }
}
