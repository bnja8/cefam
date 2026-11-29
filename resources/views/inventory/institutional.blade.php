@extends('layouts.app')
@section('content')
    <x-page-header title="Inventario de la red" description="Consulta de existencias disponibles por producto y sede, expresadas en unidad base.">
        <x-slot:actions><span class="muted">Solo consulta · Las existencias permanecen asignadas a su sede.</span></x-slot:actions>
    </x-page-header>

    <section class="dashboard-metrics-grid" aria-label="Alertas de inventario institucional">
        <article class="dashboard-metric-card dashboard-metric-red"><div><span class="dashboard-metric-label">Alertas de stock crítico</span><strong class="dashboard-metric-value">{{ number_format($criticalProducts) }}</strong></div><span class="dashboard-metric-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span></article>
        <article class="dashboard-metric-card dashboard-metric-amber"><div><span class="dashboard-metric-label">Lotes próximos a vencer</span><strong class="dashboard-metric-value">{{ number_format($expiringLots) }}</strong></div><span class="dashboard-metric-icon"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span></article>
        <article class="dashboard-metric-card dashboard-metric-violet"><div><span class="dashboard-metric-label">Productos en cuarentena</span><strong class="dashboard-metric-value">{{ number_format($quarantinedProducts) }}</strong></div><span class="dashboard-metric-icon"><i class="fa-solid fa-box" aria-hidden="true"></i></span></article>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-title">Existencias de la red</h2><span class="muted">{{ $sites->count() }} sedes activas</span></div>
        <div class="card-body">
            <form method="get" action="{{ route('inventory.institutional') }}" class="filters-form">
                <div class="form-group"><label for="buscar">Buscar producto</label><input id="buscar" class="form-control" name="buscar" value="{{ $filters['buscar'] ?? '' }}" maxlength="120" placeholder="Nombre del producto"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Buscar</button></div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Producto</th><th>Código</th><th>Unidad base</th><th>Total de red</th><th>Acciones</th></tr></thead>
                <tbody>
                    @forelse ($products as $product)
                        <tr>
                            <td><strong>{{ $product->nombre }}</strong></td>
                            <td>{{ $product->numero_serie }}</td>
                            <td>{{ $product->unidad_base ?: 'Unidad no definida' }}</td>
                            <td><strong>{{ number_format($product->network_total, 2) }}</strong></td>
                            <td><a class="btn btn-outline btn-small" href="{{ route('inventory.institutional.product-sites', $product->producto_id) }}">Sedes</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-state">No hay productos que coincidan con la búsqueda.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($products->hasPages())<div class="card-body">{{ $products->links() }}</div>@endif
    </section>
@endsection
