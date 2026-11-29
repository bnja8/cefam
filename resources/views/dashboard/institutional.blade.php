@extends('layouts.app')
@section('content')
    <x-page-header
        :title="$isInstitutional ? 'Panel gerencial' : 'Panel de sede'"
        :description="$isInstitutional ? 'Resumen institucional de Farmacia Asistencial.' : 'Resumen operativo de tu establecimiento.'"
    />

    <section class="card">
        <div class="card-header">
            <h2 class="card-title">{{ $isInstitutional ? 'Vista de red' : 'Sede de trabajo' }}</h2>
            <span class="muted">{{ $scopeLabel }} · {{ $periodLabel }}</span>
        </div>
        <div class="dashboard-metrics-grid">
            <article class="dashboard-metric-card dashboard-metric-blue">
                <div><span class="dashboard-metric-label">{{ $isInstitutional ? 'Sedes operativas' : 'Establecimiento' }}</span><strong class="dashboard-metric-value">{{ $sites->count() }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-hospital" aria-hidden="true"></i></span>
            </article>
            <article class="dashboard-metric-card dashboard-metric-violet">
                <div><span class="dashboard-metric-label">Usuarios activos</span><strong class="dashboard-metric-value">{{ number_format($totalUsers) }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-users" aria-hidden="true"></i></span>
            </article>
            <article class="dashboard-metric-card dashboard-metric-red">
                <div><span class="dashboard-metric-label">Alertas pendientes</span><strong class="dashboard-metric-value">{{ number_format($totalAlerts) }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
            </article>
            <article class="dashboard-metric-card dashboard-metric-blue">
                <div><span class="dashboard-metric-label">Dispensaciones del período</span><strong class="dashboard-metric-value">{{ number_format($totalDispensations) }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-prescription-bottle-medical" aria-hidden="true"></i></span>
            </article>
            <article class="dashboard-metric-card dashboard-metric-amber">
                <div><span class="dashboard-metric-label">Productos con stock crítico</span><strong class="dashboard-metric-value">{{ number_format($criticalProducts) }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-box-open" aria-hidden="true"></i></span>
            </article>
            <article class="dashboard-metric-card dashboard-metric-violet">
                <div><span class="dashboard-metric-label">Lotes próximos a vencer</span><strong class="dashboard-metric-value">{{ number_format($expiringLots) }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span>
            </article>
            <article class="dashboard-metric-card dashboard-metric-amber">
                <div><span class="dashboard-metric-label">Solicitudes de reposición pendientes</span><strong class="dashboard-metric-value">{{ number_format($pendingRequests) }}</strong></div>
                <span class="dashboard-metric-icon"><i class="fa-solid fa-truck-ramp-box" aria-hidden="true"></i></span>
            </article>
            @if ($isInstitutional)
                <article class="dashboard-metric-card dashboard-metric-red">
                    <div><span class="dashboard-metric-label">Recetas pendientes de validación</span><strong class="dashboard-metric-value">{{ number_format($pendingPrescriptionValidations) }}</strong></div>
                    <span class="dashboard-metric-icon"><i class="fa-solid fa-file-prescription" aria-hidden="true"></i></span>
                </article>
            @endif
        </div>
    </section>

    @if ($isInstitutional)
        <p class="muted">El inventario consolidado es de consulta; las existencias siguen perteneciendo a cada sede y no pueden dispensarse desde este panel.</p>
    @endif
@endsection
