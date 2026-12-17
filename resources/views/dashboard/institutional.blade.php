{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')

@section('title', 'Panel de Gerencia')

@section('content')
<div class="management-dashboard management-dashboard-network">
    <section aria-labelledby="network-summary-title" class="management-section">
        <div class="management-section-header">
            <div>
                <h2 id="network-summary-title">Resumen de la red</h2>
                <p>Datos al {{ $snapshotDate->format('d/m/Y') }}</p>
            </div>
            <form class="management-period" method="get" action="{{ route('dashboard') }}">
                <label for="network-period">Período de dispensación</label>
                <select id="network-period" name="periodo_red" class="form-control">
                    <option value="7" @selected($days === 7)>Últimos 7 días</option>
                    <option value="30" @selected($days === 30)>Últimos 30 días</option>
                </select>
                <button class="btn btn-outline" type="submit">Aplicar</button>
            </form>
        </div>
        <dl class="management-kpis">
            @foreach ([
                ['Sedes activas', $activeSites, 'Establecimientos de la red', 'fa-building', 'blue'],
                ['Dispensaciones', $confirmedDeliveries, 'Confirmadas en '.$days.' días', 'fa-prescription-bottle-medical', 'teal'],
                ['Alertas de stock crítico', $openCriticalAlerts, 'Abiertas y sin atender', 'fa-triangle-exclamation', 'red'],
                ['Solicitudes de reposición', $pendingReplenishments, 'Pendientes de autorización', 'fa-truck-ramp-box', 'amber'],
            ] as [$label, $value, $note, $icon, $tone])
                <div class="management-kpi management-kpi-{{ $tone }}">
                    <dt>{{ $label }}</dt>
                    <dd><strong>{{ number_format($value, 0, ',', '.') }}</strong><span>{{ $note }}</span><i class="fa-solid {{ $icon }}" aria-hidden="true"></i></dd>
                </div>
            @endforeach
        </dl>
    </section>

    <div class="management-network-grid">
    <section class="management-panel management-network-comparison" aria-labelledby="site-comparison-title">
        <div class="management-section-header management-panel-header">
            <div>
                <h2 id="site-comparison-title">Comparación por establecimientos</h2>
                <p>Primero aparecen las sedes con más alertas críticas y reposiciones pendientes.</p>
            </div>
            @if ($canViewReports)
                <a class="text-link" href="{{ route('reports.deliveries') }}">Reporte de entregas <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
            @endif
        </div>
        @if ($sites->isEmpty())
            <p class="management-empty">No hay sedes activas para comparar.</p>
        @else
            <div class="management-table-scroll" role="region" tabindex="0" aria-labelledby="site-comparison-title">
                <table class="management-table">
                    <thead>
                        <tr>
                            <th scope="col">Establecimiento</th>
                            <th scope="col">Dispensaciones · {{ $days }} días</th>
                            <th scope="col">Alertas críticas</th>
                            <th scope="col">Reposiciones por autorizar</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sites as $site)
                            <tr>
                                <th scope="row">
                                    @if ($networkLinks->has($site->public_id))
                                        <a href="{{ $networkLinks->get($site->public_id) }}">{{ $site->nombre }}</a>
                                    @else
                                        {{ $site->nombre }}
                                    @endif
                                </th>
                                <td>
                                    <div class="management-activity">
                                        <span class="management-activity-track" aria-hidden="true"><span style="width: {{ round($site->deliveries_count * 100 / $maxSiteDeliveries, 2) }}%"></span></span>
                                        <strong>{{ number_format($site->deliveries_count, 0, ',', '.') }}</strong>
                                    </div>
                                </td>
                                <td><span @class(['management-count', 'management-count-critical' => $site->critical_count > 0])>{{ number_format($site->critical_count, 0, ',', '.') }}</span></td>
                                <td><span @class(['management-count', 'management-count-pending' => $site->replenishment_count > 0])>{{ number_format($site->replenishment_count, 0, ',', '.') }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($sites->hasPages())
                <x-record-pagination :paginator="$sites" />
            @endif
        @endif
    </section>
    <section class="management-panel management-network-priorities" aria-labelledby="network-priorities-title">
        <div class="management-panel-header">
            <h2 id="network-priorities-title">Prioridades de la red</h2>
            @if ($sitesWithPendingWork > $prioritySites->count())
                <p>Las {{ $prioritySites->count() }} sedes con más pendientes.</p>
            @endif
        </div>
        @if ($prioritySites->isEmpty())
            <p class="management-empty"><i class="fa-solid fa-circle-check" aria-hidden="true"></i> Sin alertas críticas ni solicitudes pendientes en las sedes activas.</p>
        @else
            <ul class="management-network-priority-list">
                @foreach ($prioritySites as $site)
                    <li>
                        @if ($networkLinks->has($site->public_id))
                            <a href="{{ $networkLinks->get($site->public_id) }}">{{ $site->nombre }} <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
                        @else
                            <strong>{{ $site->nombre }}</strong>
                        @endif
                        <div class="management-priority-labels">
                            @if ($site->critical_count > 0)
                                <span>{{ number_format($site->critical_count, 0, ',', '.') }} {{ (int) $site->critical_count === 1 ? 'alerta de stock crítico' : 'alertas de stock crítico' }}</span>
                            @endif
                            @if ($site->replenishment_count > 0)
                                <span>{{ number_format($site->replenishment_count, 0, ',', '.') }} {{ (int) $site->replenishment_count === 1 ? 'reposición por autorizar' : 'reposiciones por autorizar' }}</span>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
    </div>
</div>
@endsection
