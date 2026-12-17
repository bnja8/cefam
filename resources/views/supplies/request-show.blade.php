{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="'Solicitud de reposición #'.$supplyRequest->solicitud_id" description="Detalle, autorización, recepciones parciales y saldo pendiente">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('supplies.requests.index') }}">Volver a solicitudes</a>
        </x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title">Datos de solicitud</h2>
            <span class="badge {{ $supplyRequest->estado === 'ATENDIDA' ? 'badge-success' : (in_array($supplyRequest->estado, ['RECHAZADA', 'CANCELADA'], true) ? 'badge-danger' : 'badge-warning') }}">{{ $supplyRequest->estado }}</span>
        </div>
        <div class="card-body">
            <div class="form-grid">
                <div><span class="muted">Sede solicitante</span><strong>{{ $supplyRequest->sede }}</strong></div>
                <div><span class="muted">Servicio o unidad solicitante</span><strong>{{ $supplyRequest->unidad_solicitante ?: '—' }}</strong></div>
                <div><span class="muted">Responsable</span><strong>{{ $supplyRequest->responsable }}</strong></div>
                <div><span class="muted">Origen</span><strong>{{ $supplyRequest->origen_solicitud === 'AUTOMATICA' ? 'Automática · requiere autorización' : 'Manual' }}</strong></div>
                <div><span class="muted">Fecha</span><strong>{{ \Illuminate\Support\Carbon::parse($supplyRequest->fecha_solicitud)->format('d/m/Y H:i') }}</strong></div>
                <div><span class="muted">Fecha requerida</span><strong>{{ $supplyRequest->fecha_requerida ? \Illuminate\Support\Carbon::parse($supplyRequest->fecha_requerida)->format('d/m/Y') : '—' }}</strong></div>
                <div><span class="muted">Prioridad</span><strong>{{ $supplyRequest->prioridad ?: 'NORMAL' }}</strong></div>
                <div><span class="muted">Autorizado por</span><strong>{{ $supplyRequest->autorizado_por ?: '—' }}</strong></div>
                <div><span class="muted">Fecha de autorización</span><strong>{{ $supplyRequest->fecha_autorizacion ? \Illuminate\Support\Carbon::parse($supplyRequest->fecha_autorizacion)->format('d/m/Y H:i') : '—' }}</strong></div>
                <div><span class="muted">Motivo</span><strong>{{ $supplyRequest->motivo }}</strong></div>
                <div><span class="muted">Observaciones</span><strong>{{ $supplyRequest->observaciones ?: '—' }}</strong></div>
                <div><span class="muted">Resolución</span><strong>{{ $supplyRequest->motivo_resolucion ?: '—' }}</strong></div>
            </div>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-title">Productos y cantidades (unidad base)</h2></div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>PRODUCTO</th><th>SOLICITADO</th><th>APROBADO</th><th>EXISTENCIAS ACTUALES</th><th>MÍNIMO DE EXISTENCIAS</th><th>OBJETIVO</th><th>ACEPTADO</th><th>PENDIENTE</th><th>DESTINO</th><th>VIDA ÚTIL MÍNIMA</th></tr></thead>
                <tbody>
                    @forelse ($details as $detail)
                        <tr>
                            <td>{{ $detail->producto }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_solicitada) }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_aprobada) }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($detail->stock_actual) }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($detail->stock_minimo) }}</td>
                            <td>{{ $detail->cantidad_objetivo !== null ? \App\Support\Formatting\NumberFormat::format($detail->cantidad_objetivo) : '—' }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_aceptada) }}</td>
                            <td>{{ \App\Support\Formatting\NumberFormat::format($detail->saldo_pendiente) }}</td>
                            <td>{{ $detail->ubicacion_destino ?: '—' }}</td>
                            <td>{{ $detail->vida_util_minima_dias !== null ? $detail->vida_util_minima_dias.' días' : 'No especificada' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="10" class="empty-state">La solicitud no tiene productos registrados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card">
        <div class="card-header"><h2 class="card-title">Historial de decisiones</h2></div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>FECHA Y HORA</th><th>ESTADO ANTERIOR</th><th>ESTADO NUEVO</th><th>RESPONSABLE</th><th>MOTIVO</th></tr></thead>
                <tbody>
                    @forelse ($history as $event)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($event->fecha_hora)->format('d/m/Y H:i') }}</td>
                            <td>{{ $event->estado_anterior ?: '—' }}</td>
                            <td>{{ $event->estado_nuevo }}</td>
                            <td>{{ $event->usuario_rut }}</td>
                            <td>{{ $event->motivo ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-state">No hay decisiones registradas.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
@endsection
