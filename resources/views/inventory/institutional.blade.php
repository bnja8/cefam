{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Existencias consolidadas" description="Consulta de existencias por producto, consolidadas entre sedes activas. La gestión operativa permanece en cada sede.">
        <x-slot:actions><span class="muted">{{ $sites->count() }} sedes activas · Solo consulta</span></x-slot:actions>
    </x-page-header>

    <section class="dashboard-metrics-grid" aria-label="Alertas de inventario institucional">
        <article class="dashboard-metric-card dashboard-metric-red"><div><span class="dashboard-metric-label">Alertas de stock crítico</span><strong class="dashboard-metric-value">{{ number_format($criticalProducts) }}</strong></div><span class="dashboard-metric-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span></article>
        <article class="dashboard-metric-card dashboard-metric-amber"><div><span class="dashboard-metric-label">Lotes próximos a vencer</span><strong class="dashboard-metric-value">{{ number_format($expiringLots) }}</strong></div><span class="dashboard-metric-icon"><i class="fa-solid fa-hourglass-half" aria-hidden="true"></i></span></article>
        <article class="dashboard-metric-card dashboard-metric-violet"><div><span class="dashboard-metric-label">Productos en cuarentena</span><strong class="dashboard-metric-value">{{ number_format($quarantinedProducts) }}</strong></div><span class="dashboard-metric-icon"><i class="fa-solid fa-box" aria-hidden="true"></i></span></article>
    </section>

    <div class="inventory-principle">
        <span class="inventory-principle-icon" aria-hidden="true"><i class="fa-solid fa-layer-group"></i></span>
        <div>
            <strong>Totales consolidados, trazabilidad por sede</strong>
            <p>Las cantidades disponibles, vencidas y bloqueadas se resumen por producto. Usa «Ver sedes» para consultar dónde se encuentran las existencias disponibles.</p>
        </div>
    </div>

    <section class="card inventory-card" id="existencias-institucionales">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-boxes-stacked text-primary" aria-hidden="true"></i> Existencias por medicamento / insumo</h2>
            <span class="badge badge-info">Sedes activas</span>
        </div>
        <div class="card-body">
            <form method="get" action="{{ route('inventory.institutional') }}" class="filters-form" data-live-search>
                <div class="form-group">
                    <label for="buscar">Buscar producto o código</label>
                    <input id="buscar" class="form-control" name="buscar" value="{{ $filters['buscar'] ?? '' }}" maxlength="100" placeholder="Nombre o código interno">
                </div>
                <div class="form-group">
                    <label for="categoria_id">Categoría</label>
                    <select id="categoria_id" class="form-control" name="categoria_id">
                        <option value="">Todas las categorías</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->categoria_id }}" @selected((string) ($filters['categoria_id'] ?? '') === (string) $category->categoria_id)>{{ $category->nombre }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="psicotropico">Psicotrópico</label>
                    <select id="psicotropico" class="form-control" name="psicotropico">
                        <option value="">Todos</option>
                        <option value="si" @selected(($filters['psicotropico'] ?? '') === 'si')>Sí</option>
                        <option value="no" @selected(($filters['psicotropico'] ?? '') === 'no')>No</option>
                    </select>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i> Buscar</button>
                    <a class="btn btn-outline" href="{{ route('inventory.institutional') }}">Limpiar</a>
                </div>
            </form>
        </div>
        <div class="card-body muted" data-live-search-count>
            @if ($products->total() > 0)
                Mostrando {{ $products->firstItem() }}–{{ $products->lastItem() }} de {{ $products->total() }} productos
            @else
                0 productos
            @endif
        </div>
        <div class="table-responsive">
            <table class="data-table inventory-table">
                <thead><tr><th>PRODUCTO</th><th>CÓDIGO INTERNO</th><th>CATEGORÍA</th><th>CONTROL PSICOTRÓPICO</th><th>STOCK REGISTRADO</th><th>DISPONIBLE</th><th>VENCIDO</th><th>BLOQUEADO</th><th>PRÓXIMO VENCIMIENTO</th><th>LOTES</th><th>ACCIÓN</th></tr></thead>
                <tbody>
                    @forelse ($products as $product)
                        <tr>
                            <td><strong>{{ $product->nombre }}</strong><small class="table-subtitle">Unidad base: {{ $product->unidad_base ?: 'No definida' }}</small></td>
                            <td><span class="inventory-product-code">{{ $product->numero_serie ?: '—' }}</span></td>
                            <td>{{ $product->categoria }}</td>
                            <td><span class="badge {{ $product->tipo_control_legal === 'PSICOTROPICO' ? 'badge-warning' : 'badge-info' }}">{{ $product->tipo_control_legal === 'PSICOTROPICO' ? 'Sí' : 'No' }}</span></td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($product->cantidad_total) }}</td>
                            <td><strong>{{ \App\Support\Formatting\NumberFormat::format($product->cantidad_disponible) }}</strong></td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($product->cantidad_vencida) }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($product->cantidad_bloqueada) }}</td>
                            <td>{{ $product->proximo_vencimiento ? \Illuminate\Support\Carbon::parse($product->proximo_vencimiento)->format('d/m/Y') : '—' }}</td>
                            <td><span class="inventory-count-pill">{{ $product->cantidad_lotes }}</span></td>
                            <td><a class="btn btn-outline btn-small" href="{{ route('inventory.institutional.product-sites', $product->producto_id) }}">Ver sedes</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="11" class="empty-state">No hay productos que coincidan con los filtros seleccionados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($products->hasPages())<x-record-pagination :paginator="$products" />@endif
    </section>
@endsection
