{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <style>
        /* Los informes usan hoja horizontal para que sus columnas no dependan del ancho del teléfono. */
        @page { size: A4 landscape; margin: 10mm; }
    </style>
    <x-page-header :title="$title" :description="$description">
        <x-slot:actions>
            @if ($screen === 'deliveries' && $canExport)
                <button class="btn btn-primary" type="button" data-open-report-export><i class="fa-solid fa-file-excel"></i> Descargar Excel</button>
            @elseif ($screen === 'kardex' && $canExport)
                <button class="btn btn-primary" type="button" data-open-report-export><i class="fa-solid fa-file-excel"></i> Descargar Excel</button>
            @elseif ($screen === 'stock' && $canExport)
                <button class="btn btn-primary" type="button" data-open-report-export><i class="fa-solid fa-file-excel"></i> Descargar Excel</button>
            @elseif ($screen !== 'controlled' && $screen !== 'deliveries' && $screen !== 'movements')
                <button class="btn btn-outline" type="button" data-page-print><i class="fa-solid fa-print"></i> Imprimir / PDF</button>
            @endif
            @if ($screen === 'controlled' && $canExport)
                <button class="btn btn-primary" type="button" data-open-report-export><i class="fa-solid fa-file-excel"></i> Descargar Excel</button>
            @endif
            @if ($screen === 'movements' && $canExport)
                <button class="btn btn-primary" type="button" data-open-report-export><i class="fa-solid fa-file-excel"></i> Descargar Excel</button>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($canExport)
        <dialog class="delivery-order-dialog" data-report-export-dialog aria-labelledby="report-export-title">
            <header class="delivery-order-dialog-header">
                <span class="delivery-order-dialog-icon" aria-hidden="true"><i class="fa-solid fa-file-excel"></i></span>
                <div><h2 id="report-export-title">Exportar reporte Excel</h2><p>{{ $screen === 'stock' ? 'El archivo representa las existencias actuales.' : 'Selecciona producto, lote y período; los campos vacíos no filtran.' }}</p></div>
                <form method="dialog"><button class="delivery-order-dialog-close" type="submit" aria-label="Cerrar ventana"><i class="fa-solid fa-xmark"></i></button></form>
            </header>
            <form action="{{ route('reports.export') }}" method="get" class="delivery-order-dialog-body form-grid report-filter-form" data-no-partial-navigation>
                <input type="hidden" name="tipo" value="{{ $screen === 'deliveries' ? 'entregas' : ($screen === 'kardex' ? 'kardex' : ($screen === 'controlled' ? 'controlados' : ($screen === 'stock' ? 'existencias' : 'movimientos'))) }}">
                @if ($screen === 'kardex')
                    <div class="form-group"><label for="xlsx-producto">Producto</label><input class="form-control" id="xlsx-producto" name="buscar_producto" value="{{ request('buscar_producto') }}" placeholder="Nombre o código"></div>
                    <div class="form-group"><label for="xlsx-lote">Lote</label><input class="form-control" id="xlsx-lote" name="buscar_lote" value="{{ request('buscar_lote') }}" placeholder="Número de lote"></div>
                    <div class="form-group"><label for="xlsx-sede-kardex">Establecimiento</label><select class="form-control" id="xlsx-sede-kardex" name="sede_id"><option value="">Todos los establecimientos disponibles</option>@foreach ($kardexSites as $site)<option value="{{ $site->sede_id }}" @selected((string) request('sede_id') === (string) $site->sede_id)>{{ $site->nombre }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="xlsx-ubicacion-kardex">Ubicación</label><select class="form-control" id="xlsx-ubicacion-kardex" name="ubicacion_id"><option value="">Todas las ubicaciones autorizadas</option>@foreach ($kardexLocations as $location)<option value="{{ $location->ubicacion_id }}" @selected((string) request('ubicacion_id') === (string) $location->ubicacion_id)>{{ $location->nombre }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="xlsx-tipo-kardex">Tipo</label><select class="form-control" id="xlsx-tipo-kardex" name="tipo_movimiento"><option value="">Todos</option>@foreach (['RECEPCION' => 'Recepción', 'SALIDA' => 'Salida', 'TRASPASO_ENTRADA' => 'Traspaso de entrada', 'TRASPASO_SALIDA' => 'Traspaso de salida', 'AJUSTE_ENTRADA' => 'Ajuste de entrada', 'AJUSTE_SALIDA' => 'Ajuste de salida'] as $value => $label)<option value="{{ $value }}" @selected(request('tipo_movimiento') === $value)>{{ $label }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="xlsx-buscar-kardex">Referencia o detalle</label><input class="form-control" id="xlsx-buscar-kardex" name="buscar_kardex" value="{{ request('buscar_kardex') }}" placeholder="Operación, responsable u observación"></div>
                @else
                    <div class="form-group"><label for="xlsx-producto">Producto</label><input class="form-control" id="xlsx-producto" name="buscar_producto" value="{{ request('buscar_producto') }}" placeholder="Nombre o código"></div>
                    <div class="form-group"><label for="xlsx-lote">Lote</label><input class="form-control" id="xlsx-lote" name="buscar_lote" value="{{ request('buscar_lote') }}" placeholder="Número de lote"></div>
                @endif
                @if ($screen === 'deliveries')
                    <div class="form-group"><label for="xlsx-buscar-entrega">Buscar entrega</label><input class="form-control" id="xlsx-buscar-entrega" name="buscar_entrega" value="{{ $deliveryFilters['buscar_entrega'] ?? '' }}" placeholder="Paciente o folio"></div>
                    <div class="form-group"><label for="xlsx-sede">Sede</label><select class="form-control" id="xlsx-sede" name="sede_id"><option value="">Todas las sedes disponibles</option>@foreach ($deliverySites as $site)<option value="{{ $site->sede_id }}" @selected((string) ($deliveryFilters['sede_id'] ?? '') === (string) $site->sede_id)>{{ $site->nombre }}</option>@endforeach</select></div>
                @endif
                @unless ($screen === 'stock')
                    <div class="form-group"><label for="xlsx-desde">Desde</label><input class="form-control" id="xlsx-desde" name="desde" type="date" value="{{ $filters['desde'] ?? '' }}"></div>
                    <div class="form-group"><label for="xlsx-hasta">Hasta</label><input class="form-control" id="xlsx-hasta" name="hasta" type="date" value="{{ $filters['hasta'] ?? '' }}"></div>
                @endunless
                <div class="form-actions"><button class="btn btn-outline" type="button" data-close-report-export>Cerrar</button><button class="btn btn-primary" type="submit"><i class="fa-solid fa-file-excel"></i> Generar Excel</button></div>
            </form>
        </dialog>
    @endif

    @if ($screen === 'controlled' || $screen === 'kardex')
    <section class="card report-filters" id="filtro-reportes">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-filter text-primary"></i> Filtrar período</h2></div>
        <div class="card-body">
            <form action="{{ $screen === 'kardex' ? route('reports.kardex.pagination.search') : request()->url() }}" method="{{ $screen === 'kardex' ? 'post' : 'get' }}" class="form-grid report-filter-form {{ $screen === 'kardex' ? 'report-kardex-filters' : '' }}" data-live-search>
                @if ($screen === 'kardex')@csrf @endif
                @if ($screen === 'kardex')
                    <div class="form-group"><label for="buscar-kardex">Referencia o detalle</label><input class="form-control" id="buscar-kardex" name="buscar_kardex" value="{{ $kardexFilters['buscar_kardex'] ?? '' }}" placeholder="Tipo, referencia, responsable u observación"></div>
                    <div class="form-group"><label for="buscar-producto-kardex">Producto</label><input class="form-control" id="buscar-producto-kardex" name="buscar_producto" value="{{ $kardexFilters['buscar_producto'] ?? '' }}" placeholder="Nombre o código institucional"></div>
                    <div class="form-group"><label for="buscar-lote-kardex">Lote</label><input class="form-control" id="buscar-lote-kardex" name="buscar_lote" value="{{ $kardexFilters['buscar_lote'] ?? '' }}" placeholder="Número de lote"></div>
                    <div class="form-group"><label for="tipo-kardex">Tipo de movimiento</label><select class="form-control" id="tipo-kardex" name="tipo_movimiento"><option value="">Todos</option>@foreach (['RECEPCION' => 'Recepción', 'SALIDA' => 'Salida', 'TRASPASO_ENTRADA' => 'Traspaso de entrada', 'TRASPASO_SALIDA' => 'Traspaso de salida', 'AJUSTE_ENTRADA' => 'Ajuste de entrada', 'AJUSTE_SALIDA' => 'Ajuste de salida'] as $value => $label)<option value="{{ $value }}" @selected(($kardexFilters['tipo_movimiento'] ?? null) === $value)>{{ $label }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="sede-kardex">Establecimiento autorizado</label><select class="form-control" id="sede-kardex" name="sede_id"><option value="">Todos los disponibles</option>@foreach ($kardexSites as $site)<option value="{{ $site->sede_id }}" @selected((string) ($kardexFilters['sede_id'] ?? '') === (string) $site->sede_id)>{{ $site->nombre }}</option>@endforeach</select></div>
                    <div class="form-group"><label for="ubicacion-kardex">Ubicación</label><select class="form-control" id="ubicacion-kardex" name="ubicacion_id"><option value="">Todas las autorizadas</option>@foreach ($kardexLocations as $location)<option value="{{ $location->ubicacion_id }}" @selected((string) ($kardexFilters['ubicacion_id'] ?? '') === (string) $location->ubicacion_id)>{{ $location->nombre }}</option>@endforeach</select></div>
                @endif
                @if ($screen === 'controlled')
                    <div class="form-group"><label for="buscar-producto-controlado">Buscar producto</label><input class="form-control" id="buscar-producto-controlado" name="buscar_producto" value="{{ $controlledFilters['buscar_producto'] ?? '' }}" placeholder="Nombre o código"></div>
                    <div class="form-group"><label for="buscar-lote-controlado">Buscar lote</label><input class="form-control" id="buscar-lote-controlado" name="buscar_lote" value="{{ $controlledFilters['buscar_lote'] ?? '' }}" placeholder="Número de lote"></div>
                @endif
                <div class="form-group"><label for="desde">Desde</label><input class="form-control" id="desde" name="desde" type="date" value="{{ $filters['desde'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta">Hasta</label><input class="form-control" id="hasta" name="hasta" type="date" value="{{ $filters['hasta'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Aplicar filtro</button><a class="btn btn-outline" href="{{ request()->url() }}">Limpiar</a></div>
            </form>
        </div>
    </section>
    @endif

    @if ($screen === 'controlled')
    <section class="card report-table" id="movimientos-controlados">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-shield-halved text-primary"></i> Libro de movimientos de medicamentos controlados</h2><span class="muted">{{ number_format($controlledMovements->total(), 0, ',', '.') }} movimientos · período seleccionado</span></div>
        <div class="table-responsive"><table class="data-table"><thead><tr><th>FECHA / HORA</th><th>PRODUCTO</th><th>LOTE</th><th>MOVIMIENTO</th><th>CANTIDAD / UNIDAD BASE</th><th>RESPONSABLE</th><th>AUTORIZA</th><th>FIRMA</th><th>OBSERVACIÓN</th></tr></thead><tbody>
            @forelse ($controlledMovements as $movement)
                <tr><td>{{ \Illuminate\Support\Carbon::parse($movement->fecha_hora)->format('d/m/Y H:i') }}</td><td>{{ $movement->producto }}</td><td>{{ $movement->numero_lote }}</td><td><span class="badge badge-info">{{ $movement->tipo_movimiento }}</span></td><td>{{ \App\Support\Formatting\NumberFormat::format($movement->cantidad) }} {{ $movement->unidad_base_codigo ?? 'unidad no registrada' }}</td><td>{{ $movement->responsable }}</td><td>{{ $movement->autorizador ?? '—' }}</td><td><span class="badge {{ $movement->firmado ? 'badge-success' : 'badge-warning' }}">{{ $movement->firmado ? 'Firmado' : 'Sin firma' }}</span></td><td>{{ $movement->observacion ?? '—' }}</td></tr>
            @empty<tr><td colspan="9" class="empty-state">No hay movimientos de medicamentos controlados en el período.</td></tr>@endforelse
        </tbody></table></div>
        <x-record-pagination :paginator="$controlledMovements" />
    </section>
    @endif

    @if ($screen === 'kardex' && (! $partialListingId || $partialListingId === 'reports.kardex.page'))
    <section class="card report-table" id="kardex-inventario">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Kardex de movimientos de inventario</h2><span class="muted">{{ number_format($kardexEntries->total(), 0, ',', '.') }} movimientos</span></div>
        <div class="notice notice-info"><i class="fa-solid fa-circle-info"></i><span>Este diario muestra movimientos registrados en operaciones. No existe un saldo inicial histórico verificable para todos los períodos; por eso el saldo esperado y la diferencia no se inventan ni se calculan automáticamente.</span></div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>FECHA / MOVIMIENTO</th><th>ESTABLECIMIENTO / UBICACIÓN</th><th>PRODUCTO / CÓDIGO</th><th>LOTE</th><th>TIPO / DIRECCIÓN</th><th>CANTIDAD / UNIDAD BASE</th><th>REFERENCIA</th><th>RESPONSABLE</th><th>OBSERVACIÓN</th><th>CONTEXTO</th></tr></thead>
            <tbody>
            @forelse ($kardexEntries as $entry)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($entry->fecha_hora)->format('d/m/Y H:i') }}<small>#{{ $entry->movimiento_id }}</small></td>
                    <td>{{ $entry->sede ?? 'Establecimiento no disponible' }}<small>{{ $entry->ubicacion }}</small></td>
                    <td>{{ $entry->producto }}<small>{{ $entry->codigo_producto }}</small></td>
                    <td>{{ $entry->numero_lote }}</td>
                    <td><span class="badge {{ $entry->direccion === 'ENTRADA' ? 'badge-success' : 'badge-info' }}">{{ str_replace('_', ' ', $entry->tipo_movimiento) }}</span><small>{{ $entry->direccion }}</small></td>
                    <td>{{ $entry->direccion === 'ENTRADA' ? '+' : '-' }}{{ \App\Support\Formatting\NumberFormat::format($entry->cantidad) }} {{ $entry->unidad_base_codigo ?? 'unidad no registrada' }}@if ($entry->cantidad_original !== null)<small>Captura: {{ \App\Support\Formatting\NumberFormat::format($entry->cantidad_original) }} {{ $entry->unidad_ingresada ?? 'unidad no registrada' }} · factor {{ \App\Support\Formatting\NumberFormat::format($entry->factor_conversion) }}</small>@endif</td>
                    <td>{{ $entry->referencia_tipo ?? 'Sin referencia registrada' }}@if ($entry->referencia_id) <small>#{{ $entry->referencia_id }}</small>@endif</td>
                    <td>{{ $entry->responsable ?? 'No registrado' }}</td>
                    <td>{{ $entry->observacion ?? '—' }}</td>
                    <td>@if ($entry->producto_stock_url)<a class="btn btn-outline btn-small" href="{{ $entry->producto_stock_url }}#lotes-producto">Ver producto y lotes</a>@else<span class="muted">—</span>@endif</td>
                </tr>
            @empty
                <tr><td colspan="10" class="empty-state">No existen movimientos para los filtros seleccionados.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <x-record-pagination :paginator="$kardexEntries" />
    </section>

    @endif

    @if ($screen === 'kardex' && (! $partialListingId || $partialListingId === 'reports.kardex.reconciliation_page'))
    <section class="card report-table" id="conciliacion-inventario">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-scale-balanced text-primary"></i> Diagnóstico de conciliación</h2><span class="muted">{{ number_format($reconciliationRows->total(), 0, ',', '.') }} saldos locales consultados</span></div>
        <div class="notice notice-warning"><i class="fa-solid fa-triangle-exclamation"></i><span>La existencia actual y el neto de movimientos se muestran como evidencia. Sin saldo inicial verificable no es posible comparar un saldo esperado ni declarar una diferencia cuantificada.</span></div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>PRODUCTO / LOTE</th><th>ESTABLECIMIENTO / UBICACIÓN</th><th>EXISTENCIA ACTUAL</th><th>NETO DE MOVIMIENTOS REGISTRADOS</th><th>EXISTENCIA ESPERADA</th><th>DIFERENCIA</th><th>DIAGNÓSTICO</th></tr></thead>
            <tbody>
            @forelse ($reconciliationRows as $row)
                <tr>
                    <td>{{ $row->producto }}<small>{{ $row->numero_lote }} · {{ $row->codigo_producto }}</small></td>
                    <td>{{ $row->ubicacion }}</td>
                    <td>{{ \App\Support\Formatting\NumberFormat::format($row->existencia_actual) }} {{ $row->unidad_base_codigo ?? 'unidad no registrada' }}</td>
                    <td>
                        @if ($row->movimiento_neto === null && (int) ($row->movimientos_registrados ?? 0) > 0)
                            Neto no comparable<small>Revisar unidad base</small>
                        @else
                            {{ \App\Support\Formatting\NumberFormat::format($row->movimiento_neto ?? 0) }} {{ $row->unidad_base_codigo ?? 'unidad no registrada' }}
                        @endif
                        <small>{{ (int) ($row->movimientos_registrados ?? 0) }} movimientos</small>
                    </td>
                    <td>No determinable</td>
                    <td>No determinable</td>
                    <td>
                        <span class="badge badge-warning">{{ str_replace('_', ' ', $row->estado_conciliacion) }}</span>
                        <small>{{ str_replace('_', ' ', $row->diagnostico_trazabilidad) }}</small>
                        @if ($row->diagnostico_trazabilidad === 'INCONSISTENCIA_DE_UNIDADES')
                            <small>{{ (int) ($row->unidades_registradas ?? 0) }} unidad(es) registrada(s); base actual: {{ $row->unidad_base_codigo ?? 'no disponible' }}</small>
                        @endif
                        @if ((int) ($row->movimientos_sin_referencia ?? 0) > 0)
                            <small>{{ (int) $row->movimientos_sin_referencia }} movimiento(s) sin referencia</small>
                        @endif
                        @if ((int) ($row->movimientos_sin_unidad ?? 0) > 0)
                            <small>{{ (int) $row->movimientos_sin_unidad }} movimiento(s) sin unidad</small>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="7" class="empty-state">No hay saldos locales para los filtros seleccionados.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <x-record-pagination :paginator="$reconciliationRows" />
    </section>

    @endif

    @if ($screen === 'kardex' && (! $partialListingId || $partialListingId === 'reports.kardex.archived_page'))
    <details class="card report-table" id="archivos-inventario-historicos">
        <summary class="card-header"><span class="card-title"><i class="fa-solid fa-box-archive text-primary"></i> Registros técnicos de filas de inventario archivadas</span><span class="muted">{{ number_format($archivedInventory->total(), 0, ',', '.') }} registros · no sustituyen el diario de movimientos</span></summary>
        <div class="notice notice-info"><i class="fa-solid fa-circle-info"></i><span>Se conservan para trazabilidad de filas agotadas que fueron retiradas de la tabla de existencias; no representan por sí solos el historial de entradas y salidas.</span></div>
        <div class="table-responsive"><table class="data-table"><thead><tr><th>FECHA ARCHIVO</th><th>PRODUCTO / CÓDIGO</th><th>LOTE</th><th>UBICACIÓN</th><th>REFERENCIA / DOCUMENTO</th><th>MOTIVO / EXISTENCIA FINAL</th><th>RESPONSABLE</th></tr></thead><tbody>
            @forelse ($archivedInventory as $entry)
                <tr><td>{{ \Illuminate\Support\Carbon::parse($entry->fecha_hora)->format('d/m/Y H:i') }}</td><td>{{ $entry->codigo_producto }} · {{ $entry->producto }}</td><td>{{ $entry->numero_lote }}</td><td>{{ $entry->ubicacion }}</td><td>{{ $entry->referencia_tipo ?? '—' }}@if ($entry->referencia_id) #{{ $entry->referencia_id }}@endif · {{ $entry->documento_recepcion ?? 'sin documento' }}</td><td>{{ str_replace('_', ' ', $entry->motivo) }} · {{ \App\Support\Formatting\NumberFormat::format($entry->cantidad_final) }} {{ $entry->unidad_base_codigo ?? 'unidad no registrada' }}</td><td>{{ $entry->responsable ?? 'No registrado' }}</td></tr>
            @empty
                <tr><td colspan="7" class="empty-state">No hay filas de inventario archivadas para estos filtros.</td></tr>
            @endforelse
        </tbody></table></div>
        <x-record-pagination :paginator="$archivedInventory" />
    </details>
    @endif

    @if ($screen === 'deliveries')
    <section class="card report-table" id="entregas-dispensaciones">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-prescription-bottle-medical text-primary"></i> Entregas y dispensaciones confirmadas</h2>
            <span class="muted">
                {{ number_format($deliveries->total(), 0, ',', '.') }} líneas confirmadas
                @if (($filters['desde'] ?? null) || ($filters['hasta'] ?? null)) en el período seleccionado @endif
                · datos de pacientes
            </span>
        </div>
        <div class="card-body">
            <form action="{{ route('reports.deliveries.pagination.search') }}" method="post" class="form-grid report-filter-form report-delivery-filters" data-live-search>
                @csrf
                <div class="form-group"><label for="buscar-entrega">Buscar entrega</label><input class="form-control" id="buscar-entrega" name="buscar_entrega" value="{{ $deliveryFilters['buscar_entrega'] ?? '' }}" placeholder="Paciente, folio, producto o lote"></div>
                <div class="form-group"><label for="sede-entrega">Sede</label><select class="form-control" id="sede-entrega" name="sede_id"><option value="">Todas las sedes disponibles</option>@foreach ($deliverySites as $site)<option value="{{ $site->sede_id }}" @selected((string) ($deliveryFilters['sede_id'] ?? '') === (string) $site->sede_id)>{{ $site->nombre }}</option>@endforeach</select></div>
                <div class="form-group"><label for="desde">Desde</label><input class="form-control" id="desde" name="desde" type="date" value="{{ $filters['desde'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta">Hasta</label><input class="form-control" id="hasta" name="hasta" type="date" value="{{ $filters['hasta'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Aplicar filtro</button><a class="btn btn-outline" href="{{ request()->url() }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive"><table class="data-table"><thead><tr><th>FECHA / HORA</th><th>FOLIO</th><th>PACIENTE</th><th>PRODUCTO</th><th>CÓDIGO</th><th>LOTE</th><th>CANTIDAD</th><th>RESPONSABLE</th></tr></thead><tbody>
            @forelse ($deliveries as $delivery)
                <tr><td>{{ \Illuminate\Support\Carbon::parse($delivery->fecha_hora)->format('d/m/Y H:i') }}</td><td>{{ $delivery->entrega_id }}</td><td>{{ $delivery->paciente }}</td><td>{{ $delivery->producto }}</td><td>{{ $delivery->codigo_producto }}</td><td>{{ $delivery->numero_lote }}</td><td>{{ \App\Support\Formatting\NumberFormat::format($delivery->cantidad) }} {{ $delivery->unidad_base_codigo ?? 'unidad no registrada' }}</td><td>{{ $delivery->responsable }}</td></tr>
            @empty<tr><td colspan="8" class="empty-state">No hay entregas confirmadas para este período y búsqueda.</td></tr>@endforelse
        </tbody></table></div>
        <x-record-pagination :paginator="$deliveries" />
    </section>
    @endif

    @if ($screen === 'stock')
    <section class="card" id="stock-por-categoria">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-chart-pie text-primary"></i> Resumen de existencias por categoría</h2><span class="muted">{{ number_format($stockByCategory->total(), 0, ',', '.') }} categorías</span></div>
        <div class="card-body">
            <form action="{{ request()->url() }}" method="get" class="form-grid report-filter-form" data-live-search>
                <div class="form-group"><label for="buscar-categoria">Buscar categoría</label><input class="form-control" id="buscar-categoria" name="buscar_categoria" value="{{ $stockFilters['buscar_categoria'] ?? '' }}" placeholder="Nombre de la categoría"></div>
                <div class="form-group"><label for="estado-producto-categoria">Estado del producto</label><select class="form-control" id="estado-producto-categoria" name="estado_producto"><option value="activo" @selected(($stockFilters['estado_producto'] ?? 'activo') === 'activo')>Activos</option><option value="inactivo" @selected(($stockFilters['estado_producto'] ?? 'activo') === 'inactivo')>Inactivos</option><option value="todos" @selected(($stockFilters['estado_producto'] ?? 'activo') === 'todos')>Todos</option></select></div>
                <div class="form-group"><label for="disponibilidad-categoria">Disponibilidad</label><select class="form-control" id="disponibilidad-categoria" name="disponibilidad"><option value="" @selected(($stockFilters['disponibilidad'] ?? null) === null)>Todas</option><option value="con_existencias" @selected(($stockFilters['disponibilidad'] ?? null) === 'con_existencias')>Con existencias</option><option value="sin_existencias" @selected(($stockFilters['disponibilidad'] ?? null) === 'sin_existencias')>Sin existencias</option></select></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ request()->url() }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>CATEGORÍA</th><th>DISPONIBILIDAD</th><th>PRODUCTOS CON EXISTENCIAS</th></tr></thead>
            <tbody>@forelse ($stockByCategory as $category)<tr><td>{{ $category->nombre }}</td><td><span class="badge {{ (int) $category->total > 0 ? 'badge-success' : 'badge-warning' }}">{{ (int) $category->total > 0 ? 'Con existencias' : 'Sin existencias' }}</span></td><td><strong>{{ \App\Support\Formatting\NumberFormat::format($category->total) }}</strong></td>@empty<tr><td colspan="3" class="empty-state">No se encontraron categorías con estos filtros.</td></tr>@endforelse</tbody>
        </table></div>
        <x-record-pagination :paginator="$stockByCategory" />
    </section>
    @endif

    @if ($screen === 'movements')
    <section class="card report-table" id="movimientos-inventario">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Historial de movimientos de inventario</h2><span class="muted">{{ number_format($movements->total(), 0, ',', '.') }} resultados · Excel disponible para el período completo</span></div>
        <div class="card-body">
            <form action="{{ route('reports.movements.pagination.search') }}" method="post" class="form-grid report-filter-form report-movement-filters" data-live-search>
                @csrf
                <div class="form-group"><label for="buscar-movimiento">Buscar movimiento</label><input class="form-control" id="buscar-movimiento" name="buscar_movimiento" value="{{ $movementFilters['buscar_movimiento'] ?? '' }}" placeholder="Producto, código, lote, ubicación o responsable"></div>
                <div class="form-group"><label for="tipo-movimiento">Tipo de movimiento</label><select class="form-control" id="tipo-movimiento" name="tipo_movimiento"><option value="">Todos</option>@foreach (['RECEPCION' => 'Recepción', 'SALIDA' => 'Salida', 'TRASPASO_ENTRADA' => 'Traspaso de entrada', 'TRASPASO_SALIDA' => 'Traspaso de salida', 'AJUSTE_ENTRADA' => 'Ajuste de entrada', 'AJUSTE_SALIDA' => 'Ajuste de salida'] as $value => $label)<option value="{{ $value }}" @selected(($movementFilters['tipo_movimiento'] ?? null) === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="desde">Desde</label><input class="form-control" id="desde" name="desde" type="date" value="{{ $filters['desde'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta">Hasta</label><input class="form-control" id="hasta" name="hasta" type="date" value="{{ $filters['hasta'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ request()->url() }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>FECHA / HORA</th><th>PRODUCTO</th><th>CÓDIGO</th><th>LOTE</th><th>MOVIMIENTO</th><th>CANTIDAD / UNIDAD BASE</th><th>UBICACIÓN</th><th>RESPONSABLE</th><th>OBSERVACIÓN</th></tr></thead>
            <tbody>
            @forelse ($movements as $movement)
                <tr><td>{{ \Illuminate\Support\Carbon::parse($movement->fecha_hora)->format('d/m/Y H:i') }}</td><td>{{ $movement->producto }}</td><td>{{ $movement->codigo_producto }}</td><td>{{ $movement->numero_lote }}</td><td><span class="badge badge-info">{{ str_replace('_', ' ', $movement->tipo_movimiento) }}</span></td><td>{{ \App\Support\Formatting\NumberFormat::format($movement->cantidad) }} {{ $movement->unidad_base_codigo ?? 'unidad no registrada' }}@if ($movement->cantidad_original !== null)<small>Ingresado: {{ \App\Support\Formatting\NumberFormat::format($movement->cantidad_original) }} {{ $movement->unidad_ingresada }} · factor {{ \App\Support\Formatting\NumberFormat::format($movement->factor_conversion) }}</small>@endif</td><td>{{ $movement->ubicacion }}</td><td>{{ $movement->responsable }}</td><td>{{ $movement->observacion ?? '—' }}</td></tr>
            @empty
                <tr><td colspan="9" class="empty-state">No existen movimientos para los filtros seleccionados.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <x-record-pagination :paginator="$movements" />
    </section>
    @endif
@endsection
