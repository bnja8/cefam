<?php


namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Modules\ModuleHubController;
use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\View\Presenters\DashboardChartPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(
        Request $request,
        DashboardChartPresenter $chartPresenter,
        RecordAccessService $recordAccess,
        ModuleHubController $moduleHub
    ): JsonResponse|RedirectResponse|View
    {
        $user = $request->user();
        abort_unless($user instanceof Usuario, 401);
        $sedeContext = app(SedeContext::class);
        $sedeId = $sedeContext->currentSedeId($user);
        $dashboardScopeKey = $sedeId === null ? 'all-'.$user->getAuthIdentifier() : (string) $sedeId;

        if (! $user->hasPermission('dashboard.view')) {
            return redirect()->to($moduleHub->defaultLandingUrlFor($user));
        }

        $isAdministrativeDashboard = $user->isSiteAdmin()
            || ($user->isGerencia() && ! $sedeContext->isAuditingSite($user));
        $dashboardScopeLabel = $user->isGerencia() && $sedeId === null
            ? 'Todas las sedes'
            : ($sedeId === null ? null : (string) DB::table('sedes')->where('sede_id', $sedeId)->value('nombre'));
        $canViewRecipes = $user->hasPermission('recipes.view');
        $canViewPatients = $user->hasPermission('patients.view');
        $canViewInventory = $user->hasPermission('inventory.view');
        $canViewConsolidatedInventory = $user->hasPermission('inventory.view_consolidated');
        $canViewProductRecords = $user->hasPermission('inventory.products.view');
        $canViewAlerts = $user->hasPermission('alerts.view');
        $canViewDispensations = $user->hasPermission('dispensations.view');
        $canCreateDispensations = $user->hasPermission('dispensations.create');
        $canPrintDispensations = $user->hasPermission('dispensations.print');
        $canViewReports = $user->hasPermission('reports.view');
        $dashboardCanViewRecipes = $canViewRecipes || $isAdministrativeDashboard;
        $dashboardCanViewInventory = $canViewInventory || $isAdministrativeDashboard;
        $dashboardCanViewAlerts = $canViewAlerts || $isAdministrativeDashboard;
        $dashboardCanViewDispensations = $canViewDispensations || $isAdministrativeDashboard;

        $activityPeriods = [
            'hoy' => ['label' => 'Hoy (por hora)', 'type' => 'hours', 'count' => 24],
            '7d' => ['label' => 'Últimos 7 días', 'type' => 'days', 'count' => 7],
            '30d' => ['label' => 'Últimos 30 días', 'type' => 'days', 'count' => 30],
            '1m' => ['label' => 'Mes actual', 'type' => 'months', 'count' => 1],
            '3m' => ['label' => 'Últimos 3 meses', 'type' => 'months', 'count' => 3],
            '6m' => ['label' => 'Últimos 6 meses', 'type' => 'months', 'count' => 6],
            '12m' => ['label' => 'Últimos 12 meses', 'type' => 'months', 'count' => 12],
        ];
        $filters = $request->validate([
            'periodo_actividad' => ['sometimes', 'string', Rule::in(array_keys($activityPeriods))],
        ]);
        $selectedActivityPeriod = $filters['periodo_actividad'] ?? '7d';
        $activityPeriod = $activityPeriods[$selectedActivityPeriod];
        $todayDate = now()->startOfDay();
        $today = $todayDate->toDateString();
        $yesterday = $todayDate->copy()->subDay()->toDateString();
        $activityStartDate = $activityPeriod['type'] === 'days'
            ? $todayDate->copy()->subDays($activityPeriod['count'] - 1)
            : $todayDate->copy()->startOfMonth()->subMonths($activityPeriod['count'] - 1);
        $tomorrow = $todayDate->copy()->addDay()->toDateString();
        $dispensationActivity = $dashboardCanViewDispensations ? Cache::remember(
            'dashboard.activity.'.$dashboardScopeKey.'.'.($selectedActivityPeriod === 'hoy' ? 'hoy-v4-'.$today : $selectedActivityPeriod).'.'.$today,
            now()->addMinutes(10),
            function () use ($activityPeriod, $activityStartDate, $todayDate, $today, $tomorrow, $sedeContext): \Illuminate\Support\Collection {
                if ($activityPeriod['type'] === 'hours') {
                    $deliveries = $sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
                        ->where('estado', 'CONFIRMADA')
                        ->where('fecha_hora', '>=', $today)
                        ->where('fecha_hora', '<', $tomorrow)
                        ->get(['fecha_hora']);
                    $deliveriesByHour = $deliveries->countBy(
                        fn ($delivery): int => (int) Carbon::parse($delivery->fecha_hora)->format('G')
                    );

                    return collect(range(0, 23))->map(function (int $hour) use ($deliveriesByHour): array {
                        $label = sprintf('%02d:00', $hour);
                        return [
                            'label' => $label,
                            'date' => $label,
                            'total' => (int) $deliveriesByHour->get($hour, 0),
                        ];
                    });
                }

                $activityByDay = $sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
                    ->where('estado', 'CONFIRMADA')
                    ->where('fecha_hora', '>=', $activityStartDate->toDateString())
                    ->where('fecha_hora', '<', $tomorrow)
                    ->groupByRaw('DATE(fecha_hora)')
                    ->get([
                        DB::raw('DATE(fecha_hora) as dia'),
                        DB::raw('COUNT(*) as total'),
                    ])
                    ->keyBy('dia');

                if ($activityPeriod['type'] === 'days') {
                    return collect(range($activityPeriod['count'] - 1, 0))
                        ->map(function (int $daysAgo) use ($todayDate, $activityByDay, $activityPeriod): array {
                            $date = $todayDate->copy()->subDays($daysAgo);

                            return [
                                'label' => $activityPeriod['count'] === 7 ? $date->translatedFormat('D') : $date->format('d'),
                                'date' => $date->toDateString(),
                                'total' => (int) ($activityByDay->get($date->toDateString())->total ?? 0),
                            ];
                        });
                }

                return collect(range($activityPeriod['count'] - 1, 0))
                    ->map(function (int $monthsAgo) use ($todayDate, $activityByDay): array {
                        $month = $todayDate->copy()->startOfMonth()->subMonths($monthsAgo);
                        $monthKey = $month->format('Y-m');

                        return [
                            'label' => $month->translatedFormat('M'),
                            'date' => $monthKey,
                            'total' => $activityByDay
                                ->filter(fn ($activity) => Carbon::parse($activity->dia)->format('Y-m') === $monthKey)
                                ->sum(fn ($activity) => (int) $activity->total),
                        ];
                    });
            }
        ) : collect();

        $deliveries = $dashboardCanViewDispensations ? $sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
            ->join('pacientes', 'pacientes.rut', '=', 'entregas.paciente_rut')
            ->join('usuarios', 'usuarios.rut', '=', 'entregas.usuario_rut')
            ->leftJoin('entrega_detalle', 'entrega_detalle.entrega_id', '=', 'entregas.entrega_id')
            ->leftJoin('productos', 'productos.producto_id', '=', 'entrega_detalle.producto_id')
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
            ->leftJoin('stock_minimos_ubicacion',  function ($join) {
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
        $lowStock->each(function (object $alert) use ($recordAccess, $request): void {
            if (! is_string($alert->public_id) || $alert->public_id === '') {
                $alert->show_url = null;

                return;
            }

            $alert->show_url = $recordAccess->signedRoute(
                'alerts.show', 'alertas', (string) $alert->public_id,
                ['alertPublicId' => $alert->public_id], $request
            );
        });

        $expiring = $dashboardCanViewInventory ? DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->when($sedeId !== null, fn ($query) => $query->where('ubicaciones.sede_id', $sedeId))
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('inventario.cantidad', '>', 0)
            ->whereBetween('lotes.fecha_vencimiento', [$today, now()->addDays(30)->toDateString()])
            ->orderBy('lotes.fecha_vencimiento')
            ->limit(5)
            ->get(['productos.producto_id', 'productos.public_id', 'productos.nombre as producto', 'lotes.numero_lote', 'lotes.fecha_vencimiento']) : collect();
        $expiring->each(function (object $product) use ($recordAccess, $request, $canViewProductRecords): void {
            if (! $canViewProductRecords || ! is_string($product->public_id) || $product->public_id === '') {
                $product->stock_url = null;

                return;
            }
            $product->stock_url = $recordAccess->signedRoute(
                'products.stock', 'productos', (string) $product->public_id,
                ['productPublicId' => $product->public_id], $request
            );
        });
        $expiringLotCount = $dashboardCanViewInventory ? (int) DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->when($sedeId !== null, fn ($query) => $query->where('ubicaciones.sede_id', $sedeId))
            ->where('lotes.estado', 'ACTIVO')
            ->where('inventario.cantidad', '>', 0)
            ->whereBetween('lotes.fecha_vencimiento', [$today, now()->addDays(30)->toDateString()])
            ->distinct()
            ->count('lotes.lote_id') : 0;

        $lowStockCount = $dashboardCanViewAlerts ? (int) $sedeContext->scope(DB::table('alertas'))
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->whereNull('resuelta_at')
            ->where('atendida', false)
            ->distinct()
            ->count('producto_id') : 0;

        $deliveryOrder = null;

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
            'stockCount' => $dashboardCanViewInventory ? (float) DB::table('productos')
                ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
                ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
                ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                ->when($sedeId !== null, fn ($query) => $query->where('ubicaciones.sede_id', $sedeId))
                ->where('productos.activo', true)
                ->where('lotes.estado', 'ACTIVO')
                ->where('lotes.fecha_vencimiento', '>=', $today)
                ->sum('inventario.cantidad') : 0,
            'deliveries' => $deliveries,
            'todayDeliveryCount' => $todayDeliveryCount,
            'yesterdayDeliveryCount' => $yesterdayDeliveryCount,
            'pendingPrescriptions' => $pendingPrescriptions,
            'lowStockCount' => $lowStockCount,
            'expiringLotCount' => $expiringLotCount,
            'deliveryOrder' => $deliveryOrder,
            'dispensationActivity' => $dispensationActivity,
            'selectedActivityPeriod' => $selectedActivityPeriod,
            'activityPeriodLabel' => $activityPeriod['label'],
            'lowStock' => $lowStock,
            'expiring' => $expiring,
            'stockByCategory' => $dashboardCanViewInventory ? DB::table('productos')
                ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
                ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
                ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                ->when($sedeId !== null, fn ($query) => $query->where('ubicaciones.sede_id', $sedeId))
                ->join('categorias_producto', 'categorias_producto.categoria_id', '=', 'productos.categoria_id')
                ->where('productos.activo', true)
                ->where('lotes.estado', 'ACTIVO')
                ->where('lotes.fecha_vencimiento', '>=', $today)
                ->groupBy('categorias_producto.nombre')
                ->orderBy('categorias_producto.nombre')
                ->get(['categorias_producto.nombre', DB::raw('SUM(inventario.cantidad) as total')]) : collect(),
            'mostDispensed' => $dashboardCanViewDispensations ? $sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
                ->join('entrega_detalle', 'entrega_detalle.entrega_id', '=', 'entregas.entrega_id')
                ->join('productos', 'productos.producto_id', '=', 'entrega_detalle.producto_id')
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

        if ($request->expectsJson() || $request->routeIs('api.*')) {
            return response()->json(['data' => $dashboardData]);
        }

        return view('dashboard.index', array_merge(
            $dashboardData,
            $chartPresenter->present(
                $dashboardData['dispensationActivity'],
                $dashboardData['stockByCategory'],
                $dashboardData['mostDispensed'],
                $dashboardData['stockCount']
            )
        ));
    }
}
