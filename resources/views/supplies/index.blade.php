@extends('layouts.app')
@section('content')
    <x-page-header :title="$screen === 'request-create' ? 'Solicitar reposición' : ($screen === 'receive' ? 'Recepcionar remesa' : ($screen === 'requests' ? 'Solicitudes de reposición' : 'Remesas'))" description="Solicitudes de abastecimiento y recepción trazable por sede, lote y unidad base">
        <x-slot:actions>@if ($screen === 'shipments' && $canReceive)<a class="btn btn-primary" href="{{ route('supplies.receive.form') }}"><i class="fa-solid fa-truck-ramp-box"></i> Registrar recepción</a>@elseif ($screen === 'requests' && $canRequest)<a class="btn btn-primary" href="{{ route('supplies.requests.create') }}"><i class="fa-solid fa-file-circle-plus"></i> Solicitar reposición</a>@endif</x-slot:actions>
    </x-page-header>

    @if ($screen === 'shipments' && $needsSedeSelection)
        <div class="notice notice-info" role="status">Selecciona una sede de trabajo en la barra superior para registrar una recepción.</div>
    @endif

    @if ($screen === 'shipments')
    <section class="card" id="remesas-recibidas">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-truck text-primary"></i> Consultar remesas</h2><span class="muted">{{ number_format($shipments->total(), 0, ',', '.') }} resultados</span></div>
        <div class="card-body">
            <form action="{{ route('supplies.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group"><label for="buscar-remesa">Buscar remesa</label><input class="form-control" id="buscar-remesa" name="buscar_remesa" value="{{ $shipmentFilters['buscar_remesa'] ?? '' }}" placeholder="Código, origen, producto o responsable"></div>
                <div class="form-group"><label for="estado-remesa">Estado de recepción</label><select class="form-control" id="estado-remesa" name="estado_solicitud"><option value="">Todos</option><option value="sin_solicitud" @selected(($shipmentFilters['estado_solicitud'] ?? null) === 'sin_solicitud')>Sin solicitud asociada</option>@foreach (['EN_REVISION', 'PARCIALMENTE_ACEPTADA', 'ACEPTADA_CON_OBSERVACIONES', 'EN_CUARENTENA', 'RECHAZADA', 'FINALIZADA'] as $state)<option value="{{ $state }}" @selected(($shipmentFilters['estado_solicitud'] ?? null) === $state)>{{ $state }}</option>@endforeach</select></div>
                <div class="form-group"><label for="desde-remesa">Desde</label><input class="form-control" id="desde-remesa" name="desde_remesa" type="date" value="{{ $shipmentFilters['desde_remesa'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta-remesa">Hasta</label><input class="form-control" id="hasta-remesa" name="hasta_remesa" type="date" value="{{ $shipmentFilters['hasta_remesa'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('supplies.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="data-table supply-shipment-list-table">
                <thead>
                    <tr>
                        <th>REMESA</th>
                        <th>N.º SOLICITUD</th>
                        <th>RECEPCIÓN</th>
                        <th>RESPONSABLE</th>
                        <th>ORIGEN</th>
                        <th>PRODUCTOS RECIBIDOS</th>
                        <th>ESTADO</th>
                        <th>ACCIÓN</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($shipments as $shipment)
                        <tr>
                            <td><strong>{{ $shipment->codigo_remesa }}</strong></td>
                            <td>
                                @if ($shipment->solicitud_id)
                                    <strong>#{{ $shipment->solicitud_id }}</strong>
                                    <small class="table-subtitle">{{ $shipment->estado_solicitud ?: 'Solicitud asociada' }}</small>
                                @else
                                    <span class="muted">Sin solicitud</span>
                                @endif
                            </td>
                            <td>{{ \Illuminate\Support\Carbon::parse($shipment->fecha_recepcion)->format('d/m/Y H:i') }}</td>
                            <td class="supply-shipment-responsible">{{ $shipment->responsable }}</td>
                            <td>{{ $shipment->origen }}</td>
                            <td class="supply-shipment-products">
                                <strong>{{ $shipment->lineas }} {{ $shipment->lineas === 1 ? 'línea' : 'líneas' }}</strong>
                                <small class="table-subtitle">{{ $shipment->productos ?: 'Sin productos registrados' }}</small>
                            </td>
                            <td><span class="badge {{ $shipment->estado_recepcion === 'RECHAZADA' ? 'badge-danger' : (in_array($shipment->estado_recepcion, ['EN_CUARENTENA', 'ACEPTADA_CON_OBSERVACIONES'], true) ? 'badge-warning' : 'badge-success') }}">{{ str_replace('_', ' ', $shipment->estado_recepcion ?? 'FINALIZADA') }}</span></td>
                            <td>
                                @if ($shipment->detail_url)
                                    <a class="btn btn-outline btn-small" href="{{ $shipment->detail_url }}">Ver detalle</a>
                                @else
                                    <span class="person-card-unavailable">Detalle no disponible</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty-state">No se encontraron remesas. Prueba con otros términos de búsqueda o filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body"><x-record-pagination :paginator="$shipments" /></div>
    </section>
    @endif

    @if ($screen === 'requests')
    <section class="card" id="solicitudes-reposicion">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clipboard-list text-primary"></i> Consultar solicitudes</h2><span class="muted">{{ number_format($reorderRequests->total(), 0, ',', '.') }} resultados</span></div>
        <div class="card-body">
            <form action="{{ route('supplies.requests.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group"><label for="buscar-solicitud">Buscar solicitud</label><input class="form-control" id="buscar-solicitud" name="buscar_solicitud" value="{{ $requestFilters['buscar_solicitud'] ?? '' }}" placeholder="Número, producto o responsable"></div>
                <div class="form-group"><label for="estado-solicitud-lista">Estado</label><select class="form-control" id="estado-solicitud-lista" name="estado_solicitud_lista"><option value="">Todos</option>@foreach (['BORRADOR', 'SOLICITADA', 'AUTORIZADA', 'RECHAZADA', 'PARCIALMENTE_ATENDIDA', 'ATENDIDA', 'CANCELADA'] as $state)<option value="{{ $state }}" @selected(($requestFilters['estado_solicitud_lista'] ?? null) === $state)>{{ $state }}</option>@endforeach</select></div>
                <div class="form-group"><label for="tipo-solicitud-lista">Tipo de producto</label><select class="form-control" id="tipo-solicitud-lista" name="tipo"><option value="">Todos los tipos</option><option value="MEDICAMENTO" @selected(($requestFilters['tipo'] ?? '') === 'MEDICAMENTO')>Medicamento</option><option value="INSUMO_CLINICO" @selected(($requestFilters['tipo'] ?? '') === 'INSUMO_CLINICO')>Insumo clínico</option><option value="DISPOSITIVO_MEDICO" @selected(($requestFilters['tipo'] ?? '') === 'DISPOSITIVO_MEDICO')>Dispositivo médico</option></select></div>
                <div class="form-group"><label for="categoria-solicitud-lista">Categoría</label><select class="form-control" id="categoria-solicitud-lista" name="categoria_id"><option value="">Todas las categorías</option>@foreach ($requestCategories as $category)<option value="{{ $category->categoria_id }}" @selected((string) ($requestFilters['categoria_id'] ?? '') === (string) $category->categoria_id)>{{ $category->nombre }}</option>@endforeach</select></div>
                <div class="form-group"><label for="controlado-solicitud-lista">Controlado</label><select class="form-control" id="controlado-solicitud-lista" name="controlado"><option value="">Todos</option><option value="si" @selected(($requestFilters['controlado'] ?? '') === 'si')>Sí</option><option value="no" @selected(($requestFilters['controlado'] ?? '') === 'no')>No</option></select></div>
                <div class="form-group"><label for="desde-solicitud">Desde</label><input class="form-control" id="desde-solicitud" name="desde_solicitud" type="date" value="{{ $requestFilters['desde_solicitud'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta-solicitud">Hasta</label><input class="form-control" id="hasta-solicitud" name="hasta_solicitud" type="date" value="{{ $requestFilters['hasta_solicitud'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Filtrar</button><a class="btn btn-outline" href="{{ route('supplies.requests.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="data-table supply-request-list-table">
                <thead><tr><th>SOLICITUD</th><th>ORIGEN</th><th>PRODUCTOS</th><th>UNIDADES</th><th>RESPONSABLE / UNIDAD</th><th>ESTADO</th><th>ACCIÓN</th></tr></thead>
                <tbody>
                    @forelse ($reorderRequests as $reorderRequest)
                        <tr>
                            <td>
                                <strong>Solicitud #{{ $reorderRequest->solicitud_id }}</strong>
                                <small class="table-subtitle">{{ \Illuminate\Support\Carbon::parse($reorderRequest->fecha_solicitud)->format('d/m/Y H:i') }} · Prioridad {{ $reorderRequest->prioridad ?: 'NORMAL' }}</small>
                            </td>
                            <td><span class="badge">{{ $reorderRequest->origen_solicitud === 'AUTOMATICA' ? 'Automática' : 'Manual' }}</span></td>
                            <td class="supply-request-products-cell">
                                @foreach ($reorderRequest->detalles as $detail)
                                    <div class="supply-request-product-summary">
                                        <strong>{{ $detail->producto }}</strong>
                                        <small>{{ ['MEDICAMENTO' => 'Medicamento', 'INSUMO_CLINICO' => 'Insumo clínico', 'DISPOSITIVO_MEDICO' => 'Dispositivo médico'][$detail->tipo_producto] ?? 'Sin clasificar' }} · {{ $detail->categoria }} · {{ $detail->es_controlado ? 'Controlado' : 'No controlado' }}</small>
                                        <span>
                                            {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_solicitada) }} solicitadas
                                            @if ($reorderRequest->estado !== 'SOLICITADA' && $detail->cantidad_aprobada !== null)
                                                · {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_aprobada) }} aprobadas
                                            @endif
                                        </span>
                                    </div>
                                @endforeach
                            </td>
                            <td><strong>{{ \App\Support\Formatting\NumberFormat::format($reorderRequest->unidades) }}</strong><small class="table-subtitle">{{ $reorderRequest->lineas }} líneas</small></td>
                            <td><strong>{{ $reorderRequest->responsable }}</strong>@if ($reorderRequest->unidad_solicitante)<small class="table-subtitle">{{ $reorderRequest->unidad_solicitante }}</small>@endif</td>
                            <td><span class="badge {{ in_array($reorderRequest->estado, ['RECHAZADA', 'CANCELADA'], true) ? 'badge-danger' : (in_array($reorderRequest->estado, ['ATENDIDA', 'AUTORIZADA'], true) ? 'badge-success' : 'badge-warning') }}">{{ $reorderRequest->estado }}</span></td>
                            <td class="table-actions-column supply-request-actions-column">
                                @if ($reorderRequest->detail_url)
                                    <a class="btn btn-outline btn-small" href="{{ $reorderRequest->detail_url }}"><i class="fa-solid fa-eye"></i> Ver detalle</a>
                                @else
                                    <span class="person-card-unavailable">Detalle no disponible</span>
                                @endif
                                @if (is_string($reorderRequest->resolve_url))
                                    <details class="supply-request-resolution">
                                        <summary class="btn btn-primary btn-small"><i class="fa-solid fa-user-check"></i> Resolver</summary>
                                        <div class="supply-request-resolution-panel">
                                            <form action="{{ $reorderRequest->resolve_url }}" method="post" class="stack-form">
                                                @csrf
                                                <input type="hidden" name="decision" value="AUTORIZAR">
                                                <strong>Unidades a autorizar</strong>
                                                @foreach ($reorderRequest->detalles as $detail)
                                                    <label class="supply-request-approval-line" for="cantidad-aprobada-{{ $reorderRequest->solicitud_id }}-{{ $detail->solicitud_detalle_id }}">
                                                        <span>{{ $detail->producto }}<small>Solicitadas: {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_solicitada) }}</small></span>
                                                        <input class="form-control" id="cantidad-aprobada-{{ $reorderRequest->solicitud_id }}-{{ $detail->solicitud_detalle_id }}" name="cantidades_aprobadas[{{ $detail->solicitud_detalle_id }}]" type="number" min="0" max="{{ $detail->cantidad_solicitada }}" step="0.01" value="{{ $detail->cantidad_solicitada }}" required aria-label="Cantidad aprobada de {{ $detail->producto }}">
                                                    </label>
                                                @endforeach
                                                <button class="btn btn-primary btn-small" type="submit"><i class="fa-solid fa-check"></i> Autorizar cantidades</button>
                                            </form>
                                            <form action="{{ $reorderRequest->resolve_url }}" method="post" class="stack-form">
                                                @csrf
                                                <input type="hidden" name="decision" value="RECHAZAR">
                                                <label for="motivo-rechazo-solicitud-{{ $reorderRequest->solicitud_id }}">Motivo del rechazo *</label>
                                                <textarea class="form-control" id="motivo-rechazo-solicitud-{{ $reorderRequest->solicitud_id }}" name="motivo_resolucion" rows="2" maxlength="2000" required></textarea>
                                                <button class="btn btn-outline btn-small" type="submit"><i class="fa-solid fa-xmark"></i> Rechazar solicitud</button>
                                            </form>
                                        </div>
                                    </details>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty-state">No se encontraron solicitudes. Prueba con otros términos o filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-record-pagination :paginator="$reorderRequests" />
    </section>
    @endif

    @if ($screen === 'request-create')
    <section class="card" id="solicitud-reposicion">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-cart-plus text-primary"></i> Crear solicitud de reposición</h2></div>
        <div class="card-body">
            <form action="{{ route('supplies.requests.store') }}" method="post" class="stack-form">
                @csrf
                <div class="form-grid supply-request-meta-grid">
                    <div class="form-group"><label for="request-unit">Unidad solicitante (servicio o área)</label><input class="form-control" id="request-unit" name="unidad_solicitante" value="{{ old('unidad_solicitante') }}" maxlength="120" placeholder="Ej.: Farmacia, Urgencia o Bodega" aria-describedby="request-unit-help"><small id="request-unit-help">Indica qué servicio necesita el abastecimiento; no es la unidad de medida del producto.</small></div>
                    <div class="form-group"><label for="request-priority">Prioridad</label><select class="form-control" id="request-priority" name="prioridad"><option value="NORMAL">Normal</option>@foreach (['BAJA' => 'Baja', 'ALTA' => 'Alta', 'URGENTE' => 'Urgente'] as $value => $label)<option value="{{ $value }}" @selected(old('prioridad') === $value)>{{ $label }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="request-required-date">Fecha requerida</label><input class="form-control" id="request-required-date" name="fecha_requerida" type="date" min="{{ today()->toDateString() }}" value="{{ old('fecha_requerida') }}"></div>
                    <div class="form-group"><label for="request-reason">Motivo *</label><textarea class="form-control" id="request-reason" name="motivo" maxlength="2000" required>{{ old('motivo') }}</textarea></div>
                    <div class="form-group supply-request-observations"><label for="request-observations">Observaciones</label><textarea class="form-control" id="request-observations" name="observaciones" maxlength="4000">{{ old('observaciones') }}</textarea></div>
                </div>
                <div class="detail-heading"><h3>Productos solicitados</h3><button class="btn btn-outline btn-small" type="button" data-add-row="shipment-request-details"><i class="fa-solid fa-plus"></i> Agregar producto</button></div>
                <div id="shipment-request-details" class="detail-rows" data-distinct-products-list>
                    <div class="detail-row request-row supply-detail-row">
                        <x-product-search
                            id="shipment-request-product-0"
                            name="detalles[0][producto_id]"
                            search-label="Producto *"
                            search-placeholder="Buscar producto por nombre"
                            search-help="La cantidad se expresa en la unidad base indicada para el producto."
                            :search-url="route('supplies.requests.products.search')"
                            field-class="supply-request-product"
                        />
                        <div class="form-group supply-request-quantity"><label>Cantidad solicitada *</label><input class="form-control" name="detalles[0][cantidad_solicitada]" type="number" min="0.01" step="0.01" value="{{ old('detalles.0.cantidad_solicitada') }}" required></div>
                        <div class="form-group supply-request-target"><label>Cantidad objetivo</label><input class="form-control" name="detalles[0][cantidad_objetivo]" type="number" min="0" step="0.01"></div>
                        <div class="form-group supply-request-minimum-life"><label>Vida útil mínima requerida (días, si aplica)</label><input class="form-control" name="detalles[0][vida_util_minima_dias]" type="number" min="0" max="3650"></div>
                        <div class="form-group supply-request-location"><label>Ubicación de destino</label><select class="form-control" name="detalles[0][ubicacion_destino_id]"><option value="">Selecciona ubicación</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                        <button class="icon-btn detail-remove" type="button" aria-label="Eliminar producto" disabled><i class="fa-solid fa-trash"></i></button>
                    </div>
                </div>
                <button class="btn btn-outline" type="submit"><i class="fa-solid fa-paper-plane"></i> Crear solicitud</button>
            </form>
            <template id="shipment-request-detail-template">
                <div class="detail-row request-row supply-detail-row">
                    <x-product-search
                        id="shipment-request-product-template"
                        field-key="producto_id"
                        search-label="Producto *"
                        search-placeholder="Buscar producto por nombre"
                        search-help="La cantidad se expresa en la unidad base indicada para el producto."
                        :search-url="route('supplies.requests.products.search')"
                        :show-availability="false"
                        field-class="supply-request-product"
                    />
                    <div class="form-group supply-request-quantity"><label>Cantidad solicitada *</label><input class="form-control" data-name="cantidad_solicitada" type="number" min="0.01" step="0.01" required></div>
                    <div class="form-group supply-request-target"><label>Cantidad objetivo</label><input class="form-control" data-name="cantidad_objetivo" type="number" min="0" step="0.01"></div>
                    <div class="form-group supply-request-minimum-life"><label>Vida útil mínima requerida (días, si aplica)</label><input class="form-control" data-name="vida_util_minima_dias" type="number" min="0" max="3650"></div>
                    <div class="form-group supply-request-location"><label>Ubicación de destino</label><select class="form-control" data-name="ubicacion_destino_id"><option value="">Selecciona ubicación</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                    <button class="icon-btn detail-remove" type="button" aria-label="Eliminar producto"><i class="fa-solid fa-trash"></i></button>
                </div>
            </template>
        </div>
    </section>
    @endif

    @if ($screen === 'receive')
    <section class="card" id="recepcion-remesa">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-boxes-packing text-primary"></i> Recepcionar remesa</h2></div>
        <div class="card-body">
            @if ($locations->isEmpty() || ! $hasProducts)
                <div class="notice notice-warning"><i class="fa-solid fa-circle-exclamation"></i><span>Registra al menos una ubicación y un producto para poder recibir remesas.</span></div>
            @else
                @php
                    $fechaRecepcion = now()->format('Y-m-d\TH:i');
                @endphp
                <form action="{{ route('supplies.receive') }}" method="post" enctype="multipart/form-data" class="stack-form" data-supply-receipt data-lines-url="/api/v1/supplies/requests/">
                    @csrf
                    <div class="form-grid">
                        <div class="form-group"><label for="codigo-remesa">Documento / código de remesa *</label><input class="form-control" id="codigo-remesa" name="codigo_remesa" value="{{ old('codigo_remesa') }}" maxlength="100" required placeholder="Factura, guía o código de remesa"></div>
                        <div class="form-group"><label for="origen-remesa">Proveedor / origen *</label><input class="form-control" id="origen-remesa" name="origen" value="{{ old('origen') }}" maxlength="150" required placeholder="Proveedor"></div>
                        <div class="form-group"><label for="fecha-remesa">Fecha y hora de recepción *</label><input class="form-control" id="fecha-remesa" type="datetime-local" value="{{ $fechaRecepcion }}" disabled aria-disabled="true"><input type="hidden" name="fecha_recepcion" value="{{ $fechaRecepcion }}"></div>
                        <div class="form-group"><label for="orden-compra">Orden de compra</label><input class="form-control" id="orden-compra" name="orden_compra" maxlength="100"></div>
                        <div class="form-group"><label for="factura-guia">Factura o guía de despacho</label><input class="form-control" id="factura-guia" name="documento_factura_guia" maxlength="150"></div>
                        <div class="form-group"><label for="solicitud-remesa">Solicitud autorizada</label><select class="form-control" id="solicitud-remesa" name="solicitud_id" data-supply-request-select><option value="">Sin solicitud</option>@foreach ($requests as $supplyRequest)<option value="{{ $supplyRequest->solicitud_id }}" @selected((string) request()->query('solicitud_id') === (string) $supplyRequest->solicitud_id)>#{{ $supplyRequest->solicitud_id }} · {{ $supplyRequest->estado }}</option>@endforeach</select></div>
                        <div class="form-group"><label for="observaciones-remesa">Observaciones</label><textarea class="form-control" id="observaciones-remesa" name="observaciones" maxlength="4000"></textarea></div>
                        <div class="form-group"><label for="documentos-remesa">Documentos adjuntos (PDF o imagen)</label><input class="form-control" id="documentos-remesa" name="documentos[]" type="file" accept=".pdf,.jpg,.jpeg,.png" multiple></div>
                    </div>
                    <div class="form-grid" data-unlinked-controls>
                        <div class="form-group"><label for="justificacion-sin-solicitud">Justificación de recepción sin solicitud</label><textarea class="form-control" id="justificacion-sin-solicitud" name="justificacion_sin_solicitud" maxlength="2000"></textarea></div>
                        <label class="form-group"><span>Autorización de recepción extraordinaria</span><span><input type="checkbox" name="autoriza_sin_solicitud" value="1"> Confirmo que esta recepción fue autorizada y cuenta con respaldo documental.</span></label>
                    </div>
                    <div class="notice notice-info"><i class="fa-solid fa-warehouse"></i><span>Las recepciones asociadas cargan sus productos y saldos autorizados. Registra cantidades físicas, documentos de despacho, lotes y destino; el inventario recibe solo cantidades aceptadas y liberadas.</span></div>
                    <div class="detail-heading"><h3>Verificación técnica</h3></div>
                    <div class="form-grid">
                        @foreach (['producto_presentacion' => 'Producto, concentración y presentación', 'etiqueta' => 'Etiqueta', 'lote_vencimiento' => 'Lote y vencimiento', 'cantidad' => 'Cantidad', 'integridad_envase' => 'Integridad del envase', 'embalaje' => 'Estado del embalaje', 'documentacion' => 'Documentación', 'transporte' => 'Condiciones de transporte', 'cadena_frio' => 'Temperatura / cadena de frío (cuando corresponda)'] as $key => $label)
                            <div class="form-group"><label for="review-{{ $key }}">{{ $label }}</label><select class="form-control" id="review-{{ $key }}" name="revision_tecnica[{{ $key }}]" required><option value="1">Conforme</option><option value="0">No conforme / no aplica</option></select></div>
                        @endforeach
                    </div>
                    <div class="detail-heading"><h3>Productos recibidos</h3><button class="btn btn-outline btn-small" type="button" data-add-row="shipment-details" data-manual-add-button><i class="fa-solid fa-plus"></i> Agregar producto</button></div>
                    <p class="muted" data-supply-request-status role="status" aria-live="polite"></p>
                    <x-barcode-scanner-test />
                    <div id="shipment-details" class="detail-rows" data-next-index="1" data-receipt-lines>
                        <div class="detail-row shipment-row supply-detail-row supply-receipt-row" data-shipment-row data-manual-receipt-row>
                            <div class="receipt-main-fields">
                                <x-product-search
                                    id="shipment-product-0"
                                    name="detalles[0][producto_id]"
                                    barcode-url="{{ route('products.barcode.lookup') }}"
                                    :search-url="route('supplies.receive.products.search')"
                                    search-label="Producto *"
                                    search-placeholder="Buscar producto por nombre"
                                    search-help="Escribe el nombre y selecciona un producto."
                                    field-class="receipt-field-product"
                                    :show-availability="false"
                                    :show-scanner-status="true"
                                />
                                <div class="form-group receipt-field-lot"><label>Lote *</label><input class="form-control" name="detalles[0][numero_lote]" maxlength="100" required></div>
                                <div class="form-group receipt-field-manufacture"><label>Fabricación</label><input class="form-control" name="detalles[0][fecha_fabricacion]" type="date" max="{{ now()->toDateString() }}"></div>
                                <div class="form-group receipt-field-expiry"><label>Vencimiento *</label><input class="form-control" name="detalles[0][fecha_vencimiento]" type="date" required></div>
                                <div class="form-group receipt-field-packs"><label>Envases recibidos *</label><input class="form-control" name="detalles[0][cantidad_envases]" type="number" min="1" step="1" value="0" required></div>
                                <div class="form-group receipt-field-units"><label>Unidades por envase *</label><input class="form-control" name="detalles[0][unidades_por_envase]" type="number" min="0.0001" step="0.0001" value="{{ old('detalles.0.unidades_por_envase') }}" required></div>
                                <div class="form-group receipt-field-loose"><label>Unidades sueltas</label><input class="form-control" name="detalles[0][unidades_sueltas]" type="number" min="0" step="0.01" value="0"></div>
                                <div class="form-group receipt-field-location"><label>Ubicación *</label><select class="form-control" name="detalles[0][ubicacion_id]" required><option value="">Selecciona ubicación</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}" @selected(old('detalles.0.ubicacion_id') == $location->ubicacion_id)>{{ $location->nombre }}</option>@endforeach</select></div>
                            </div>
                            <label class="check-label receipt-issue-toggle"><input type="checkbox" data-receipt-issue-toggle><span>Informar diferencias o unidades con problemas</span></label>
                            <div class="receipt-issue-fields" data-receipt-issue-fields hidden>
                                <div class="form-group"><label>Cantidad rechazada</label><input class="form-control" name="detalles[0][cantidad_rechazada]" type="number" min="0" step="0.01" disabled></div>
                                <div class="form-group"><label>Motivo de rechazo</label><input class="form-control" name="detalles[0][motivo_rechazo]" maxlength="500" disabled></div>
                                <div class="form-group"><label>Cantidad en cuarentena</label><input class="form-control" name="detalles[0][cantidad_cuarentena]" type="number" min="0" step="0.01" disabled></div>
                                <div class="form-group"><label>Motivo de cuarentena</label><input class="form-control" name="detalles[0][motivo_cuarentena]" maxlength="500" disabled></div>
                                <div class="form-group"><label>Incidencia</label><select class="form-control" name="detalles[0][tipo_incidencia]" disabled><option value="">Selecciona una incidencia</option>@foreach (['PRODUCTO_EQUIVOCADO' => 'Producto equivocado', 'DANADO' => 'Dañado', 'SOSPECHOSO' => 'Sospechoso', 'VIDA_UTIL_INSUFICIENTE' => 'Vida útil insuficiente', 'OTRA' => 'Otra'] as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                                <div class="form-group"><label>Resolución / detalle de incidencia</label><input class="form-control" name="detalles[0][incidencia_resolucion]" maxlength="2000" disabled></div>
                            </div>
                            <div class="receipt-row-actions"><button class="icon-btn detail-remove" type="button" aria-label="Eliminar producto" disabled><i class="fa-solid fa-trash"></i></button></div>
                        </div>
                    </div>
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-circle-check"></i> Confirmar recepción</button>
                </form>
                <template id="shipment-detail-template">
                    <div class="detail-row shipment-row supply-detail-row supply-receipt-row" data-shipment-row data-manual-receipt-row>
                        <div class="receipt-main-fields">
                            <x-product-search
                                id="shipment-product-template"
                                field-key="producto_id"
                                barcode-url="{{ route('products.barcode.lookup') }}"
                                :search-url="route('supplies.receive.products.search')"
                                search-label="Producto *"
                                search-placeholder="Buscar producto por nombre"
                                search-help="Escribe el nombre y selecciona un producto."
                                field-class="receipt-field-product"
                                :show-availability="false"
                                :show-scanner-status="true"
                            />
                            <div class="form-group receipt-field-lot"><label>Lote *</label><input class="form-control" data-name="numero_lote" maxlength="100" required></div>
                            <div class="form-group receipt-field-manufacture"><label>Fabricación</label><input class="form-control" data-name="fecha_fabricacion" type="date" max="{{ now()->toDateString() }}"></div>
                            <div class="form-group receipt-field-expiry"><label>Vencimiento *</label><input class="form-control" data-name="fecha_vencimiento" type="date" required></div>
                            <div class="form-group receipt-field-packs"><label>Envases recibidos *</label><input class="form-control" data-name="cantidad_envases" type="number" min="1" step="1" value="0" required></div>
                            <div class="form-group receipt-field-units"><label>Unidades por envase *</label><input class="form-control" data-name="unidades_por_envase" type="number" min="0.0001" step="0.0001" required></div>
                            <div class="form-group receipt-field-loose"><label>Unidades sueltas</label><input class="form-control" data-name="unidades_sueltas" type="number" min="0" step="0.01" value="0"></div>
                            <div class="form-group receipt-field-location"><label>Ubicación *</label><select class="form-control" data-name="ubicacion_id" required><option value="">Selecciona ubicación</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                        </div>
                        <label class="check-label receipt-issue-toggle"><input type="checkbox" data-receipt-issue-toggle><span>Informar diferencias o unidades con problemas</span></label>
                        <div class="receipt-issue-fields" data-receipt-issue-fields hidden>
                            <div class="form-group"><label>Cantidad rechazada</label><input class="form-control" data-name="cantidad_rechazada" type="number" min="0" step="0.01" disabled></div>
                            <div class="form-group"><label>Motivo de rechazo</label><input class="form-control" data-name="motivo_rechazo" maxlength="500" disabled></div>
                            <div class="form-group"><label>Cantidad en cuarentena</label><input class="form-control" data-name="cantidad_cuarentena" type="number" min="0" step="0.01" disabled></div>
                            <div class="form-group"><label>Motivo de cuarentena</label><input class="form-control" data-name="motivo_cuarentena" maxlength="500" disabled></div>
                            <div class="form-group"><label>Incidencia</label><select class="form-control" data-name="tipo_incidencia" disabled><option value="">Selecciona una incidencia</option>@foreach (['PRODUCTO_EQUIVOCADO' => 'Producto equivocado', 'DANADO' => 'Dañado', 'SOSPECHOSO' => 'Sospechoso', 'VIDA_UTIL_INSUFICIENTE' => 'Vida útil insuficiente', 'OTRA' => 'Otra'] as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                            <div class="form-group"><label>Resolución / detalle de incidencia</label><input class="form-control" data-name="incidencia_resolucion" maxlength="2000" disabled></div>
                        </div>
                        <div class="receipt-row-actions"><button class="icon-btn detail-remove" type="button" aria-label="Eliminar producto"><i class="fa-solid fa-trash"></i></button></div>
                    </div>
                </template>
            @endif
        </div>
    </section>
    @endif
@endsection
