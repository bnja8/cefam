{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="'Detalle de remesa '.$shipment->codigo_remesa" description="Productos recibidos, lotes y resultado del control de recepción">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('supplies.index') }}">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Volver a remesas
            </a>
        </x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-truck text-primary" aria-hidden="true"></i> Datos de recepción</h2>
            <span class="badge {{ $shipment->estado_recepcion === 'RECHAZADA' ? 'badge-danger' : (in_array($shipment->estado_recepcion, ['EN_CUARENTENA', 'ACEPTADA_CON_OBSERVACIONES'], true) ? 'badge-warning' : 'badge-success') }}">
                {{ $shipment->estado_recepcion }}
            </span>
        </div>
        <div class="card-body">
            <div class="supply-shipment-summary-grid">
                <div><span class="muted">Origen</span><strong>{{ $shipment->origen }}</strong></div>
                <div><span class="muted">Fecha de recepción</span><strong>{{ \Illuminate\Support\Carbon::parse($shipment->fecha_recepcion)->format('d/m/Y H:i') }}</strong></div>
                <div><span class="muted">Solicitud asociada</span><strong>{{ $shipment->solicitud_id ? '#'.$shipment->solicitud_id : '—' }}</strong></div>
                <div><span class="muted">Responsable</span><strong>{{ $shipment->responsable }}</strong></div>
                <div><span class="muted">Orden de compra</span><strong>{{ $shipment->orden_compra ?: '—' }}</strong></div>
                <div><span class="muted">Factura / guía</span><strong>{{ $shipment->documento_factura_guia ?: '—' }}</strong></div>
                <div><span class="muted">Observaciones</span><strong>{{ $shipment->observaciones ?: '—' }}</strong></div>
                <div><span class="muted">Justificación sin solicitud</span><strong>{{ $shipment->justificacion_sin_solicitud ?: '—' }}</strong></div>
            </div>
            @if ($documents->isNotEmpty())
                <h3>Documentos adjuntos</h3>
                <ul>
                    @foreach ($documents as $document)
                        <li><a href="{{ route('supplies.shipments.documents.show', ['shipmentPublicId' => request()->route('shipmentPublicId'), 'documentId' => $document->documento_remesa_id, 'contexto' => request()->query('contexto')]) }}">{{ $document->nombre_original }}</a> · {{ number_format($document->bytes / 1024, 1, ',', '.') }} KB</li>
                    @endforeach
                </ul>
            @endif
            @php
                $technicalReview = json_decode($shipment->revision_tecnica ?? '[]', true) ?: [];
            @endphp
            @if ($technicalReview !== [])
                <h3>Revisión técnica</h3>
                <div class="form-grid">
                    @foreach ($technicalReview as $key => $passed)
                        <div><span class="muted">{{ str_replace('_', ' ', ucfirst($key)) }}</span><strong>{{ $passed ? 'Conforme' : 'No conforme / no aplica' }}</strong></div>
                    @endforeach
                </div>
            @endif
        </div>
    </section>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-boxes-stacked text-primary" aria-hidden="true"></i> Productos recibidos</h2>
            <span class="badge badge-info">{{ $details->count() }} líneas</span>
        </div>
        <div class="card-body supply-received-list">
            @forelse ($details as $detail)
                @php
                    $reviewState = $detail->resultado_revision ?: 'ACEPTADO';
                    $reviewBadgeClass = match ($reviewState) {
                        'RECHAZADO' => 'badge-danger',
                        'ACEPTADO' => 'badge-success',
                        default => 'badge-warning',
                    };
                @endphp
                <article class="supply-received-card">
                    <header class="supply-received-card-header">
                        <div class="supply-received-product-title">
                            <span class="muted">Producto recibido</span>
                            <h3>{{ $detail->producto }}</h3>
                        </div>
                        <span class="badge {{ $reviewBadgeClass }}">{{ str_replace('_', ' ', $reviewState) }}</span>
                    </header>

                    <div class="supply-received-identifiers">
                        <div><span>Lote</span><strong>{{ $detail->numero_lote }}</strong></div>
                        <div><span>Ubicación de destino</span><strong>{{ $detail->ubicacion_destino ?: '—' }}</strong></div>
                        <div><span>Vencimiento</span><strong>{{ \Illuminate\Support\Carbon::parse($detail->fecha_vencimiento)->format('d/m/Y') }}</strong></div>
                    </div>

                    <div class="supply-received-quantity-grid">
                        <div class="supply-received-quantity supply-received-quantity-primary">
                            <span>Recibido físicamente</span>
                            <strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad) }} {{ $detail->unidad_base_codigo }}</strong>
                            <small>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_envases) }} envases × {{ \App\Support\Formatting\NumberFormat::format($detail->factor_conversion) }} {{ $detail->presentacion_nombre }} + {{ \App\Support\Formatting\NumberFormat::format($detail->unidades_sueltas) }} unidades sueltas</small>
                        </div>
                        <div class="supply-received-quantity"><span>Aceptado</span><strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_aceptada) }} {{ $detail->unidad_base_codigo }}</strong></div>
                        <div class="supply-received-quantity"><span>Rechazado</span><strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_rechazada) }} {{ $detail->unidad_base_codigo }}</strong></div>
                        <div class="supply-received-quantity"><span>En cuarentena</span><strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_cuarentena) }} {{ $detail->unidad_base_codigo }}</strong></div>
                        @if ((float) $detail->cantidad_excedente > 0)
                            <div class="supply-received-quantity"><span>Excedente pendiente</span><strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_excedente) }} {{ $detail->unidad_base_codigo }}</strong></div>
                        @endif
                    </div>

                    @if ($detail->cantidad_solicitada !== null)
                        <div class="supply-received-request-context">
                            <div><span>Solicitado</span><strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_solicitada) }} {{ $detail->unidad_base_codigo }}</strong></div>
                            <div><span>Aprobado</span><strong>{{ $detail->cantidad_aprobada !== null ? \App\Support\Formatting\NumberFormat::format($detail->cantidad_aprobada).' '.$detail->unidad_base_codigo : '—' }}</strong></div>
                            <div><span>Aceptado antes</span><strong>{{ $detail->cantidad_aceptada_previamente !== null ? \App\Support\Formatting\NumberFormat::format($detail->cantidad_aceptada_previamente).' '.$detail->unidad_base_codigo : '—' }}</strong></div>
                            <div><span>Saldo pendiente</span><strong>{{ $detail->saldo_pendiente_actual !== null ? \App\Support\Formatting\NumberFormat::format($detail->saldo_pendiente_actual).' '.$detail->unidad_base_codigo : '—' }}</strong></div>
                        </div>
                    @endif

                    @if ((float) $detail->cantidad_rechazada > 0 || (float) $detail->cantidad_cuarentena > 0 || $detail->tipo_incidencia)
                        <div class="supply-received-issues">
                            @if ((float) $detail->cantidad_rechazada > 0 && $detail->motivo_rechazo)
                                <div><span>Motivo de rechazo</span><strong>{{ $detail->motivo_rechazo }}</strong></div>
                            @endif
                            @if ((float) $detail->cantidad_cuarentena > 0 && $detail->motivo_cuarentena)
                                <div><span>Motivo de cuarentena</span><strong>{{ $detail->motivo_cuarentena }}</strong></div>
                            @endif
                            @if ($detail->tipo_incidencia)
                                <div><span>Incidencia y resolución</span><strong>{{ str_replace('_', ' ', $detail->tipo_incidencia) }}{{ $detail->incidencia_resolucion ? ': '.$detail->incidencia_resolucion : '' }}</strong></div>
                            @endif
                        </div>
                    @endif

                    <details class="supply-received-more">
                        <summary>Ver datos del lote y documentos</summary>
                        <div class="supply-received-more-grid">
                            <div><span>Fecha de fabricación</span><strong>{{ $detail->fecha_fabricacion ? \Illuminate\Support\Carbon::parse($detail->fecha_fabricacion)->format('d/m/Y') : '—' }}</strong></div>
                            <div><span>Despachado según documento</span><strong>{{ $detail->cantidad_despachada_documento !== null ? \App\Support\Formatting\NumberFormat::format($detail->cantidad_despachada_documento).' '.$detail->unidad_base_codigo : '—' }}</strong></div>
                            <div><span>Presentación recibida</span><strong>{{ $detail->presentacion_nombre ?: 'Unidad base' }} · factor {{ \App\Support\Formatting\NumberFormat::format($detail->factor_conversion) }}</strong></div>
                        </div>
                    </details>

                    @if ($canResolveQuality && ((float) $detail->cantidad_cuarentena > 0 || (float) $detail->cantidad_excedente > 0))
                        <div class="supply-received-resolution">
                            <h4>Resolver observación de calidad</h4>
                            <form action="{{ route('supplies.shipments.resolve', ['shipmentPublicId' => request()->route('shipmentPublicId'), 'detailId' => $detail->remesa_detalle_id, 'contexto' => request()->query('contexto')]) }}" method="post" class="form-grid">
                                @csrf
                                <div class="form-group"><label>Decisión</label><select class="form-control" name="decision" required>
                                    @if ((float) $detail->cantidad_cuarentena > 0)
                                        <option value="LIBERAR_CUARENTENA">Liberar cuarentena</option>
                                        <option value="RECHAZAR_CUARENTENA">Rechazar cuarentena</option>
                                    @endif
                                    @if ((float) $detail->cantidad_excedente > 0)
                                        <option value="AUTORIZAR_EXCEDENTE">Autorizar excedente</option>
                                        <option value="DEVOLVER_EXCEDENTE">Devolver excedente</option>
                                    @endif
                                </select></div>
                                <div class="form-group"><label>Cantidad</label><input class="form-control" name="cantidad" type="number" min="0.01" step="0.01" max="{{ max((float) $detail->cantidad_cuarentena, (float) $detail->cantidad_excedente) }}" required></div>
                                <div class="form-group"><label>Motivo de resolución</label><input class="form-control" name="motivo" maxlength="1000" required></div>
                                <div class="form-actions"><button class="btn btn-primary" type="submit">Registrar decisión</button></div>
                            </form>
                        </div>
                    @endif
                </article>
            @empty
                <div class="empty-panel" role="status"><span class="empty-icon"><i class="fa-regular fa-folder-open" aria-hidden="true"></i></span><h2>Sin productos recibidos</h2><p>Esta remesa todavía no tiene productos asociados.</p></div>
            @endforelse
        </div>
    </section>
@endsection
