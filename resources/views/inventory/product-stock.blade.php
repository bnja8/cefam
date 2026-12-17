{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@use('App\Support\Formatting\NumberFormat')
@use('Illuminate\Support\Carbon')

@section('title', 'Existencias por lote')

@section('content')
    @php
        $unit = $product->unidad_base_codigo;
        $quantityUnit = $unit === 'unidad' ? 'unid.' : $unit;
        $expiredQuantity = $stockByLocation->sum('stock_vencido');
        $blockedQuantity = $stockByLocation->sum('stock_bloqueado');
        $criticalLocationCount = $stockByLocation->where('es_stock_critico', true)->count();
    @endphp

    <div class="product-stock-page">
        <nav class="product-stock-navigation" aria-label="Navegación de inventario">
            <a href="{{ route('inventory.index') }}"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Volver al inventario</a>
        </nav>

        <header class="product-stock-masthead">
            <div class="product-stock-identity">
                @if ($product->imagen_producto)
                    <img class="product-stock-image" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($product->imagen_producto) }}" alt="Imagen de {{ $product->nombre }}">
                @endif
                <div>
                    <h1>{{ $product->nombre }}</h1>
                    <dl class="product-stock-context">
                        <div><dt>Código interno</dt><dd>{{ $product->codigo_producto }}</dd></div>
                        <div><dt>Categoría</dt><dd>{{ $product->categoria }}</dd></div>
                        <div><dt>Unidad base</dt><dd>{{ $unit ?? 'Sin registrar' }}</dd></div>
                    </dl>
                </div>
            </div>
            @if ($canManageCatalog)
                <a class="product-stock-edit" href="{{ $editUrl }}"><i class="fa-solid fa-pen" aria-hidden="true"></i> Editar producto</a>
            @endif
        </header>

        @if (! $hasStockSite)
            <p class="product-stock-message">Selecciona una sede de trabajo para consultar sus existencias.</p>
        @endif

        <section aria-labelledby="product-stock-summary-title">
            <div class="product-stock-section-title">
                <h2 id="product-stock-summary-title">Resumen de existencias</h2>
                @if ($criticalLocationCount > 0)
                    <a class="product-stock-alert" href="#stock-por-ubicacion"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> {{ $criticalLocationCount }} {{ $criticalLocationCount === 1 ? 'ubicación con stock crítico' : 'ubicaciones con stock crítico' }}</a>
                @endif
            </div>
            <dl class="product-stock-summary">
                <div class="product-stock-summary-available">
                    <dt>Stock disponible</dt>
                    <dd><strong>{{ NumberFormat::format($availableQuantity) }}</strong> <span>{{ $quantityUnit }}</span></dd>
                    <dd class="product-stock-summary-note">Stock registrado: {{ NumberFormat::format($totalQuantity) }} {{ $quantityUnit }}</dd>
                </div>
                <div>
                    <dt>Lotes registrados</dt>
                    <dd><strong>{{ NumberFormat::format($lotCount) }}</strong></dd>
                    <dd class="product-stock-summary-note">Lotes distintos en la sede</dd>
                </div>
                <div class="product-stock-summary-expired">
                    <dt>Stock vencido</dt>
                    <dd><strong>{{ NumberFormat::format($expiredQuantity) }}</strong> <span>{{ $quantityUnit }}</span></dd>
                    <dd class="product-stock-summary-note">Fuera de vigencia</dd>
                </div>
                <div>
                    <dt>Stock bloqueado</dt>
                    <dd><strong>{{ NumberFormat::format($blockedQuantity) }}</strong> <span>{{ $quantityUnit }}</span></dd>
                    <dd class="product-stock-summary-note">Vigentes con lote o producto inactivo</dd>
                </div>
            </dl>
        </section>

        <section class="product-stock-section" id="lotes-producto" aria-labelledby="product-lots-title">
            <header class="product-stock-section-header">
                <div>
                    <h2 id="product-lots-title">Lotes y existencias por ubicación</h2>
                    <p>Orden FEFO: los lotes sin vencer se muestran por fecha de vencimiento. Los vencidos quedan al final.</p>
                </div>
                <span class="product-stock-record-count">{{ NumberFormat::format($lots->total()) }} {{ $lots->total() === 1 ? 'registro' : 'registros' }}</span>
            </header>

            @if ($lots->isEmpty())
                <p class="product-stock-message">{{ $lots->total() ? 'Esta página no contiene registros.' : 'Este producto no tiene lotes registrados en la sede de trabajo.' }}</p>
            @else
                <table class="product-stock-table" role="table" aria-labelledby="product-lots-title">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">Lote y ubicación</th>
                            <th scope="col" role="columnheader">Fabricación</th>
                            <th scope="col" role="columnheader">Vencimiento</th>
                            <th scope="col" role="columnheader">Recepción</th>
                            <th scope="col" role="columnheader" class="product-stock-number">Cantidad registrada</th>
                            <th scope="col" role="columnheader">Disponibilidad</th>
                            <th scope="col" role="columnheader">Acción</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($lots as $lot)
                            @php
                                $manufacturedAt = $lot['fecha_fabricacion'] ? Carbon::parse($lot['fecha_fabricacion']) : null;
                                $receivedAt = $lot['fecha_recepcion'] ? Carbon::parse($lot['fecha_recepcion']) : null;
                                [$expiryLabel, $expiryClass] = match ($lot['condicion_vencimiento']) {
                                    'VENCIDO' => ['Vencido', 'badge-danger'],
                                    'PROXIMO_A_VENCER' => ['Próximo a vencer', 'badge-warning'],
                                    default => [null, null],
                                };
                                [$availabilityLabel, $availabilityClass] = match ($lot['estado_disponibilidad']) {
                                    'PRODUCTO_INACTIVO' => ['Producto inactivo', 'badge-danger'],
                                    'BLOQUEADO' => ['Lote inactivo', 'badge-danger'],
                                    'NO_DISPONIBLE' => ['No disponible', 'badge-warning'],
                                    'SIN_STOCK' => ['Sin stock', 'badge-info'],
                                    default => ['Disponible', 'badge-success'],
                                };
                            @endphp
                            <tr role="row">
                                <th scope="row" role="rowheader" class="product-stock-row-name">
                                    <strong>{{ $lot['numero_lote'] }}</strong>
                                    <small>{{ $lot['ubicacion'] ?? 'Sin ubicación registrada' }}</small>
                                </th>
                                <td role="cell" data-label="Fabricación">
                                    @if ($manufacturedAt)
                                        <time datetime="{{ $manufacturedAt->toDateString() }}">{{ $manufacturedAt->format('d/m/Y') }}</time>
                                    @else
                                        Sin registrar
                                    @endif
                                </td>
                                <td role="cell" data-label="Vencimiento">
                                    <time datetime="{{ $lot['fecha_vencimiento'] }}">{{ Carbon::parse($lot['fecha_vencimiento'])->format('d/m/Y') }}</time>
                                    @if ($expiryLabel)
                                        <span class="badge {{ $expiryClass }}">{{ $expiryLabel }}</span>
                                    @endif
                                </td>
                                <td role="cell" data-label="Recepción">
                                    @if ($receivedAt)
                                        <time datetime="{{ $receivedAt->toIso8601String() }}">{{ $receivedAt->format('d/m/Y H:i') }}</time>
                                    @else
                                        Sin registrar
                                    @endif
                                </td>
                                <td role="cell" data-label="Cantidad registrada" class="product-stock-number">
                                    <strong>{{ NumberFormat::format($lot['cantidad']) }}</strong> <span>{{ $quantityUnit }}</span>
                                </td>
                                <td role="cell" data-label="Disponibilidad"><span class="badge {{ $availabilityClass }}">{{ $availabilityLabel }}</span></td>
                                <td role="cell" data-label="Acción" class="product-stock-row-actions">
                                    @if ($canTransferStock && $lot['ubicacion_id'] && $lot['estado_disponibilidad'] === 'DISPONIBLE')
                                        <a href="{{ route('inventory.transfer.form', ['lote_public_id' => $lot['lote_public_id'], 'ubicacion_public_id' => $lot['ubicacion_public_id']]) }}">Abrir traspaso <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
                                    @else
                                        <span aria-label="Sin acciones disponibles">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif

            @if ($lots->hasPages())
                <x-record-pagination :paginator="$lots" />
            @endif
        </section>

        <section class="product-stock-section" id="stock-por-ubicacion" aria-labelledby="product-locations-title">
            <header class="product-stock-section-header">
                <div>
                    <h2 id="product-locations-title">Stock agrupado por ubicación</h2>
                    <p>Incluye ubicaciones sin existencias. El faltante indica cuánto se necesita para alcanzar el mínimo.</p>
                </div>
            </header>
            @if ($stockByLocation->isEmpty())
                <p class="product-stock-message">No hay ubicaciones de almacenamiento para mostrar.</p>
            @else
                <table class="product-stock-table product-stock-location-table" role="table" aria-labelledby="product-locations-title">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">Ubicación</th>
                            <th scope="col" role="columnheader">Existencias</th>
                            <th scope="col" role="columnheader">No disponible</th>
                            <th scope="col" role="columnheader">Umbrales de stock</th>
                            <th scope="col" role="columnheader">Estado y gestión</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($stockByLocation as $stock)
                            @php
                                $showLimitErrors = $errors->any() && (string) old('ubicacion_id') === (string) $stock->ubicacion_id;
                                $maximumError = $showLimitErrors ? $errors->first('stock_maximo') : '';
                            @endphp
                            <tr role="row" id="stock-ubicacion-{{ $stock->ubicacion_id }}">
                                <th scope="row" role="rowheader" class="product-stock-row-name"><strong>{{ $stock->ubicacion }}</strong></th>
                                <td role="cell" data-label="Existencias">
                                    <strong>{{ NumberFormat::format($stock->stock_disponible) }} {{ $quantityUnit }}</strong>
                                    <small>Disponibles · {{ NumberFormat::format($stock->stock_fisico) }} registradas</small>
                                </td>
                                <td role="cell" data-label="No disponible">
                                    <span>Vencido <strong>{{ NumberFormat::format($stock->stock_vencido) }}</strong></span>
                                    <small>Bloqueado <strong>{{ NumberFormat::format($stock->stock_bloqueado) }}</strong></small>
                                </td>
                                <td role="cell" data-label="Umbrales de stock">
                                    <span>Mínimo <strong>{{ $stock->stock_minimo === null ? 'Sin configurar' : NumberFormat::format($stock->stock_minimo) }}</strong></span>
                                    <small>Máximo {{ $stock->stock_maximo === null ? 'sin límite' : NumberFormat::format($stock->stock_maximo) }}</small>
                                    @if ($stock->faltante_minimo > 0)
                                        <small class="product-stock-shortage">Faltante al mínimo: {{ NumberFormat::format($stock->faltante_minimo) }} {{ $quantityUnit }}</small>
                                    @endif
                                </td>
                                <td role="cell" data-label="Estado y gestión">
                                    @if ($stock->sobre_maximo)
                                        <span class="badge badge-warning">Sobre máximo</span>
                                    @elseif ($stock->stock_minimo === null)
                                        <span class="badge badge-info">Sin mínimo configurado</span>
                                    @elseif ($stock->es_stock_critico)
                                        <span class="badge badge-danger">Stock crítico</span>
                                    @else
                                        <span class="badge badge-success">Dentro de rango</span>
                                    @endif
                                    @if ($canManageStockLimits)
                                        <details class="product-stock-details" @if ($showLimitErrors) open @endif>
                                            <summary>Editar límites</summary>
                                            <form action="{{ $stockLimitsUrl }}" method="post" class="product-stock-limit-form">
                                                @csrf
                                                @method('PUT')
                                                <input type="hidden" name="ubicacion_id" value="{{ $stock->ubicacion_id }}">
                                                <div class="form-group">
                                                    <label for="stock-minimo-{{ $stock->ubicacion_id }}">Mínimo</label>
                                                    <input class="form-control" id="stock-minimo-{{ $stock->ubicacion_id }}" name="stock_minimo" type="number" min="0" step="0.01" value="{{ NumberFormat::forInput($showLimitErrors ? old('stock_minimo') : ($stock->stock_minimo ?? 0)) }}" required>
                                                </div>
                                                <div class="form-group">
                                                    <label for="stock-maximo-{{ $stock->ubicacion_id }}">Máximo</label>
                                                    <input class="form-control" id="stock-maximo-{{ $stock->ubicacion_id }}" name="stock_maximo" type="number" min="0.01" step="0.01" placeholder="Sin límite" value="{{ NumberFormat::forInput($showLimitErrors ? old('stock_maximo') : $stock->stock_maximo) }}" @if ($maximumError) aria-invalid="true" aria-describedby="stock-maximo-error-{{ $stock->ubicacion_id }}" @endif>
                                                    @if ($maximumError)
                                                        <small class="field-error" id="stock-maximo-error-{{ $stock->ubicacion_id }}">{{ $maximumError }}</small>
                                                    @endif
                                                </div>
                                                <button class="btn btn-outline btn-small" type="submit">Guardar límites</button>
                                            </form>
                                        </details>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    </div>
@endsection
