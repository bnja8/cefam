<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Dashboard;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class InstitutionalDashboardService
{
    public function overview(Carbon $today, int $days): array
    {
        $deliveries = DB::table('entregas')
            ->where('estado', 'CONFIRMADA')
            ->where('fecha_hora', '>=', $today->copy()->subDays($days - 1)->toDateString())
            ->where('fecha_hora', '<', $today->copy()->addDay()->toDateString())
            ->selectRaw('sede_id, COUNT(*) as total')
            ->groupBy('sede_id');

        $criticalAlerts = DB::table('alertas')
            ->where('tipo_alerta', 'STOCK_CRITICO')
            ->whereNull('resuelta_at')
            ->where('atendida', false)
            ->selectRaw('sede_id, COUNT(*) as total')
            ->groupBy('sede_id');

        $replenishments = DB::table('solicitudes_reposicion')
            ->where('estado', 'SOLICITADA')
            ->selectRaw('sede_id, COUNT(*) as total')
            ->groupBy('sede_id');

        $siteQuery = DB::table('sedes')
            ->where('sedes.activa', true)
            ->leftJoinSub($deliveries, 'deliveries', 'deliveries.sede_id', '=', 'sedes.sede_id')
            ->leftJoinSub($criticalAlerts, 'critical_alerts', 'critical_alerts.sede_id', '=', 'sedes.sede_id')
            ->leftJoinSub($replenishments, 'replenishments', 'replenishments.sede_id', '=', 'sedes.sede_id')
            ->select('sedes.public_id', 'sedes.nombre')
            ->selectRaw('COALESCE(deliveries.total, 0) as deliveries_count')
            ->selectRaw('COALESCE(critical_alerts.total, 0) as critical_count')
            ->selectRaw('COALESCE(replenishments.total, 0) as replenishment_count')
            ->orderByDesc('critical_count')
            ->orderByDesc('replenishment_count')
            ->orderBy('sedes.nombre')
            ->orderBy('sedes.sede_id');
        $sitePage = (clone $siteQuery)
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('pagina_sedes'), ['*'], 'pagina_sedes')
            ->appends(['periodo_red' => $days]);
        $hasPendingWork = static fn ($query) => $query->where(function ($pendingQuery): void {
            $pendingQuery->where('critical_alerts.total', '>', 0)
                ->orWhere('replenishments.total', '>', 0);
        });
        $prioritySites = $hasPendingWork(clone $siteQuery)->limit(3)->get();
        $sitesWithPendingWork = $hasPendingWork(clone $siteQuery)->reorder()->count('sedes.sede_id');

        return [
            'sites' => $sitePage,
            'prioritySites' => $prioritySites,
            'sitesWithPendingWork' => $sitesWithPendingWork,
            'activeSites' => (int) DB::table('sedes')->where('activa', true)->count(),
            'confirmedDeliveries' => (int) (clone $siteQuery)->reorder()->sum('deliveries.total'),
            'openCriticalAlerts' => (int) (clone $siteQuery)->reorder()->sum('critical_alerts.total'),
            'pendingReplenishments' => (int) (clone $siteQuery)->reorder()->sum('replenishments.total'),
            'maxSiteDeliveries' => max(1, (int) (clone $siteQuery)->reorder()->max('deliveries.total')),
            'days' => $days,
            'snapshotDate' => $today,
        ];
    }
}
