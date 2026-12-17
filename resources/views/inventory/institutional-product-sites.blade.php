{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Existencias por sede" :description="$product->nombre.' · Código '.$product->numero_serie">
        <x-slot:actions><a class="btn btn-outline" href="{{ route('inventory.institutional') }}">Volver al inventario de la red</a></x-slot:actions>
    </x-page-header>
    <section class="card">
        <div class="card-header"><h2 class="card-title">{{ $product->nombre }}</h2><span class="muted">{{ $product->unidad_base ?: 'Unidad base no definida' }}</span></div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Sede</th><th>Existencia disponible</th></tr></thead>
                <tbody>
                    @forelse ($stockBySite as $site)
                        <tr><td>{{ $site->nombre }}</td><td><strong>{{ number_format((float) $site->cantidad, 2) }}</strong></td></tr>
                    @empty
                        <tr><td colspan="2" class="empty-state">No hay existencias disponibles de este producto en las sedes activas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
