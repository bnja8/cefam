<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Dashboard\DashboardInventoryService;
use App\Services\Dashboard\DispensationActivityService;
use App\Services\Dashboard\InstitutionalDashboardService;
use App\Services\Dashboard\RoleDashboardService;
use App\Services\Dashboard\SiteDashboardService;
use App\Services\Modules\ModuleNavigation;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\View\Presenters\DashboardChartPresenter;
use App\View\Presenters\DeliveryPrintLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        DashboardChartPresenter $chartPresenter,
        RecordAccessService $recordAccess,
        DispensationActivityService $activity,
        DashboardInventoryService $inventory,
        InstitutionalDashboardService $institutional,
        RoleDashboardService $roleDashboard,
        SiteDashboardService $siteDashboard,
        SedeContext $sedeContext,
        ModuleNavigation $navigation,
        DeliveryPrintLinks $printLinks,
    ): JsonResponse|RedirectResponse|View {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);
        $sedeId = $sedeContext->currentSedeId($user);
        $permissions = array_fill_keys($user->effectivePermissions(), true);

        if (! isset($permissions['dashboard.view'])) {
            return redirect()->to($navigation->defaultLandingUrlFor($user));
        }

        $isInstitutional = $user->isGerencia() && $sedeId === null;
        $isSiteAdministrator = $user->isSiteAdmin();
        $isJson = $request->expectsJson() || $request->routeIs('api.*');
        $todayDate = now()->startOfDay();

        if ($isInstitutional && ! $isJson) {
            $filters = $request->validate(['periodo_red' => ['sometimes', 'integer', Rule::in([7, 30])]]);
            $overview = $institutional->overview($todayDate, (int) ($filters['periodo_red'] ?? 7));
            $canViewSites = isset($permissions['sites.view']);
            $networkLinks = $canViewSites ? $overview['sites']->getCollection()->merge($overview['prioritySites'])
                ->unique('public_id')
                ->filter(fn ($site) => Str::isUuid($site->public_id))
                ->mapWithKeys(fn ($site) => [$site->public_id => $recordAccess->signedRoute(
                    'sedes.show', 'sedes', $site->public_id, ['sitePublicId' => $site->public_id], $request
                )]) : collect();

            return view('dashboard.institutional', $overview + [
                'networkLinks' => $networkLinks,
                'canViewReports' => isset($permissions['reports.view']),
            ]);
        }

        $isAdministrativeDashboard = $isSiteAdministrator || $isInstitutional;
        $dashboardScopeLabel = $isInstitutional
            ? 'Todas las sedes'
            : ($sedeId === null ? null : (string) DB::table('sedes')->where('sede_id', $sedeId)->value('nombre'));
        $canViewRecipes = isset($permissions['recipes.view']);
        $canViewPatients = isset($permissions['patients.view']);
        $canViewInventory = isset($permissions['inventory.view']);
        $canViewConsolidatedInventory = isset($permissions['inventory.view_consolidated']);
        $canViewProductRecords = isset($permissions['inventory.products.view']);
        $canViewAlerts = isset($permissions['alerts.view']);
        $canViewDispensations = isset($permissions['dispensations.view']);
        $canCreateDispensations = isset($permissions['dispensations.create']);
        $canPrintDispensations = isset($permissions['dispensations.print']);
        $canViewReports = isset($permissions['reports.view']);
        $dashboardCanViewRecipes = $canViewRecipes || $isAdministrativeDashboard;
        $dashboardCanViewInventory = $canViewInventory || $isAdministrativeDashboard;
        $dashboardCanViewAlerts = $canViewAlerts || $isAdministrativeDashboard;
        $dashboardCanViewDispensations = $canViewDispensations || $isAdministrativeDashboard;

        $filters = $request->validate([
            'periodo_actividad' => ['sometimes', 'string', Rule::in(array_keys(DispensationActivityService::PERIODS))],
        ]);
        $selectedActivityPeriod = $filters['periodo_actividad'] ?? '7d';
        $today = $todayDate->toDateString();
        $yesterday = $todayDate->copy()->subDay()->toDateString();
        $tomorrow = $todayDate->copy()->addDay()->toDateString();
        $dispensationActivity = $dashboardCanViewDispensations
            ? $activity->series($user, $selectedActivityPeriod, $todayDate)
            : collect();

        $deliveries = $canViewDispensations && ! $isInstitutional ? $sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
            ->join('pacientes', 'pacientes.rut', '=', 'entregas.paciente_rut')
            ->join('usuarios', 'usuarios.rut', '=', 'entregas.usuario_rut')
            ->leftJoin('entrega_detalle', 'entrega_detalle.entrega_id', '=', 'entregas.entrega_id')
            ->leftJoin('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->leftJoin('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('ordenes_entrega', 'ordenes_entrega.entrega_id', '=', 'entregas.entrega_id')
            ->where('entregas.fecha_hora', '>=', $today)
            ->where('entregas.fecha_hora', '<', $tomorrow)
            ->where('entregas.estado', 'CONFIRMADA')
            ->orderByDesc('entregas.fecha_hora')
            ->limit(8)
            ->get([
                'entregas.fecha_hora',
                'entregas.entrega_id',
                'entregas.persona_autorizada_id',
                'ordenes_entrega.orden_entrega_id',
                'ordenes_entrega.public_id as order_public_id',
                PersonName::expression('pacientes', 'paciente'),
                'pacientes.rut as paciente_rut',
                'productos.nombre as producto',
                'entrega_detalle.cantidad',
                PersonName::expression('usuarios', 'responsable'),
            ]) : collect();

        $todayDeliveryCount = $dashboardCanViewDispensations ? (int) $sedeContext->scope(DB::table('entregas'))
            ->where('estado', 'CONFIRMADA')
            ->where('fecha_hora', '>=', $today)
            ->where('fecha_hora', '<', $tomorrow)
            ->count() : 0;
        $yesterdayDeliveryCount = $dashboardCanViewDispensations ? (int) $sedeContext->scope(DB::table('entregas'))
            ->where('estado', 'CONFIRMADA')
            ->where('fecha_hora', '>=', $yesterday)
            ->where('fecha_hora', '<', $today)
            ->count() : 0;
        $pendingPrescriptions = $dashboardCanViewRecipes ? (int) $sedeContext->scope(DB::table('recetas'))
            ->where('estado', 'VIGENTE')
            ->where('fecha_vencimiento', '>=', $today)
            ->count() : 0;

        $lowStock = $dashboardCanViewAlerts ? $sedeContext->scope(DB::table('alertas'), 'alertas.sede_id')
            ->join('productos', 'productos.producto_id', '=', 'alertas.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'alertas.ubicacion_id')
            ->leftJoin('stock_minimos_ubicacion', function ($join) {
                $join->on('stock_minimos_ubicacion.producto_id', '=', 'alertas.producto_id')
                    ->on('stock_minimos_ubicacion.ubicacion_id', '=', 'alertas.ubicacion_id');
            })
            ->where('alertas.tipo_alerta', 'STOCK_CRITICO')
            ->whereNull('alertas.resuelta_at')
            ->where('alertas.atendida', false)
            ->select([
                'alertas.public_id',
                'alertas.alerta_id',
                'alertas.producto_id',
                'productos.nombre as producto',
                'ubicaciones.nombre as ubicacion',
                'alertas.nivel_actual as stock_disponible',
                'stock_minimos_ubicacion.stock_minimo',
            ])
            ->orderBy('alertas.alerta_id')
            ->limit(5)
            ->get() : collect();
        $lowStock->each(function (object $alert) use ($recordAccess, $request, $canViewAlerts): void {
            if (! $canViewAlerts || ! is_string($alert->public_id) || $alert->public_id === '') {
                $alert->show_url = null;

                return;
            }

            $alert->show_url = $recordAccess->signedRoute(
                'alerts.show', 'alertas', (string) $alert->public_id,
                ['alertPublicId' => $alert->public_id], $request
            );
        });

        $inventorySummary = $inventory->summary($user, $todayDate, $dashboardCanViewInventory);
        $inventorySummary['expiring']->each(function (object $product) use ($recordAccess, $request, $canViewProductRecords): void {
            if (! $canViewProductRecords || ! is_string($product->public_id) || $product->public_id === '') {
                $product->stock_url = null;

                return;
            }
            $product->stock_url = $recordAccess->signedRoute(
                'products.stock', 'productos', (string) $product->public_id,
                ['productPublicId' => $product->public_id], $request
            );
        });

        $lowStockCount = $dashboardCanViewAlerts ? (int) $sedeContext->scope(DB::table('alertas'))
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->whereNull('resuelta_at')
            ->where('atendida', false)
            ->distinct()
            ->count('producto_id') : 0;

        $dashboardData = [
            'canViewRecipes' => $canViewRecipes,
            'canViewPatients' => $canViewPatients,
            'canViewInventory' => $canViewInventory,
            'canViewConsolidatedInventory' => $canViewConsolidatedInventory,
            'canViewProductRecords' => $canViewProductRecords,
            'canViewAlerts' => $canViewAlerts,
            'canViewDispensations' => $canViewDispensations,
            'canCreateDispensations' => $canCreateDispensations,
            'canPrintDispensations' => $canPrintDispensations,
            'canViewReports' => $canViewReports,
            'dashboardCanViewRecipes' => $dashboardCanViewRecipes,
            'dashboardCanViewInventory' => $dashboardCanViewInventory,
            'dashboardCanViewAlerts' => $dashboardCanViewAlerts,
            'dashboardCanViewDispensations' => $dashboardCanViewDispensations,
            'dashboardScopeLabel' => $dashboardScopeLabel,
            ...$inventorySummary,
            'deliveries' => $deliveries,
            'todayDeliveryCount' => $todayDeliveryCount,
            'yesterdayDeliveryCount' => $yesterdayDeliveryCount,
            'pendingPrescriptions' => $pendingPrescriptions,
            'lowStockCount' => $lowStockCount,
            'deliveryOrder' => null,
            'dispensationActivity' => $dispensationActivity,
            'selectedActivityPeriod' => $selectedActivityPeriod,
            'activityPeriodLabel' => DispensationActivityService::PERIODS[$selectedActivityPeriod]['label'],
            'lowStock' => $lowStock,
            'mostDispensed' => $dashboardCanViewDispensations ? $sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
                ->join('entrega_detalle', 'entrega_detalle.entrega_id', '=', 'entregas.entrega_id')
                ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
                ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->where('entregas.estado', 'CONFIRMADA')
                ->where('entregas.fecha_hora', '>=', $todayDate->copy()->subDays(29)->toDateTimeString())
                ->where('entregas.fecha_hora', '<', $tomorrow)
                ->groupBy('productos.producto_id', 'productos.nombre')
                ->orderByDesc(DB::raw('SUM(entrega_detalle.cantidad)'))
                ->limit(5)
                ->get([
                    'productos.nombre',
                    DB::raw('SUM(entrega_detalle.cantidad) as cantidad'),
                ]) : collect(),
        ];

        if ($isJson) {
            return response()->json(['data' => $dashboardData]);
        }

        $receiptLinks = $canPrintDispensations ? $deliveries->unique('order_public_id')
            ->filter(fn ($delivery) => $delivery->orden_entrega_id && is_string($delivery->order_public_id) && $delivery->order_public_id !== '')
            ->mapWithKeys(fn ($delivery) => [$delivery->order_public_id => $printLinks->receipt($delivery->order_public_id, $request)]) : collect();
        $workTasks = $roleDashboard->tasks($user, $permissions, $lowStockCount);

        return view('dashboard.index', array_merge(
            $dashboardData,
            [
                'siteOverview' => $isSiteAdministrator && $sedeId !== null ? $siteDashboard->overview($sedeId, $permissions) : null,
                'receiptLinks' => $receiptLinks,
                'workTasks' => $workTasks,
            ],
            $chartPresenter->present(
                $dashboardData['dispensationActivity'],
                $dashboardData['stockByCategory'],
                $dashboardData['mostDispensed'],
                $dashboardData['stockCount']
            )
        ));
    }
}
