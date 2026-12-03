@extends('layouts.app')
@section('content')
    <x-page-header :title="$screen === 'stock' ? 'Inventario y Existencias' : ($screen === 'catalog' ? 'Catálogo de productos' : ($screen === 'categories' ? 'Categorías de productos' : ($screen === 'category-create' ? 'Nueva categoría' : ($screen === 'product-create' ? 'Agregar producto' : ($screen === 'transfers' ? 'Historial de traspasos' : ($screen === 'transfer' ? 'Traspasar existencias' : ($screen === 'adjustments' ? 'Solicitudes de ajustes' : 'Solicitar ajuste')))))))" description="Control de existencias con trazabilidad por lote, ubicación y vencimiento">
        <x-slot:actions>
            @if ($screen === 'stock')
                @if ($canViewCategories)<a class="btn btn-outline" href="{{ route('categories.index') }}"><i class="fa-solid fa-tags"></i> Categorías</a>@endif
                @if ($canViewCategories)<a class="btn btn-outline" href="{{ route('locations.index') }}"><i class="fa-solid fa-location-dot"></i> Ubicaciones</a>@endif
                @if ($canViewProductCatalog)<a class="btn btn-outline" href="{{ route('inventory.catalog') }}"><i class="fa-solid fa-capsules"></i> Catálogo</a>@endif
                @if ($canTransferStock)<a class="btn btn-outline" href="{{ route('inventory.transfers.index') }}"><i class="fa-solid fa-right-left"></i> Traspasos</a>@endif
                @if ($canRequestAdjustments)<a class="btn btn-outline" href="{{ route('inventory.adjustments.index') }}"><i class="fa-solid fa-scale-balanced"></i> Solicitudes de ajuste</a>@endif
            @elseif ($screen === 'transfers')
                <a class="btn btn-primary" href="{{ route('inventory.transfer.form') }}"><i class="fa-solid fa-plus"></i> Nuevo traspaso</a>
            @elseif ($screen === 'transfer')
                <a class="btn btn-outline" href="{{ route('inventory.transfers.index') }}"><i class="fa-solid fa-list"></i> Ver historial</a>
            @elseif ($screen === 'adjustments')
                <a class="btn btn-primary" href="{{ route('inventory.adjust.form') }}"><i class="fa-solid fa-plus"></i> Nueva solicitud</a>
            @elseif ($screen === 'adjust')
                <a class="btn btn-outline" href="{{ route('inventory.adjustments.index') }}"><i class="fa-solid fa-list"></i> Ver solicitudes</a>
            @elseif ($screen === 'categories' && $canManageCategories)
                <a class="btn btn-primary" href="{{ route('categories.create') }}"><i class="fa-solid fa-tags"></i> Nueva categoría</a>
            @elseif ($screen === 'catalog' && $canManageCatalog)
                <a class="btn btn-primary" href="{{ route('products.create') }}"><i class="fa-solid fa-capsules"></i> Nuevo producto</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($screen === 'stock')
    <div class="inventory-principle">
        <span class="inventory-principle-icon" aria-hidden="true"><i class="fa-solid fa-layer-group"></i></span>
        <div>
            <strong>Un producto, varios lotes</strong>
            <p>Cada lote conserva su vencimiento y sus cantidades por ubicación. Las existencias se muestran agrupadas por producto y los lotes se gestionan con prioridad FEFO.</p>
        </div>
    </div>

    <section class="card inventory-card" id="existencias-inventario">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-boxes-stacked text-primary"></i> Existencias por medicamento / insumo</h2><span class="badge badge-info">Lotes ordenados por FEFO</span></div>
        <div class="inventory-toolbar">
            <label class="inventory-search" for="inventory-search">
                <i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i>
                <input class="form-control" id="inventory-search" type="search" value="{{ $filters['buscar'] ?? '' }}" placeholder="Buscar producto o código..." autocomplete="off">
            </label>
            <div class="inventory-toolbar-filters">
                <label class="inventory-filter" for="inventory-category-filter">
                    <span>Categoría</span>
                    <select class="form-control" id="inventory-category-filter" aria-label="Filtrar existencias por categoría">
                        <option value="">Todas las categorías</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->categoria_id }}" @selected((string) ($filters['categoria_id'] ?? '') === (string) $category->categoria_id)>{{ $category->nombre }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="inventory-filter" for="inventory-psychotropic-filter">
                    <span>Psicotrópico</span>
                    <select class="form-control" id="inventory-psychotropic-filter" aria-label="Filtrar existencias por control psicotrópico">
                        <option value="" @selected(empty($filters['psicotropico']))>Todos</option>
                        <option value="si" @selected(($filters['psicotropico'] ?? '') === 'si')>Sí</option>
                        <option value="no" @selected(($filters['psicotropico'] ?? '') === 'no')>No</option>
                    </select>
                </label>
            </div>
            <span class="inventory-result-count muted" data-inventory-count>
                @if ($productStock->total() > 0)
                    Mostrando {{ $productStock->firstItem() }}–{{ $productStock->lastItem() }} de {{ $productStock->total() }} productos
                @else
                    0 productos
                @endif
            </span>
        </div>
        <p class="muted inventory-status" data-inventory-status role="status" aria-live="polite"></p>
        <div class="table-responsive">
            <table class="data-table searchable-table inventory-table" data-inventory-api="{{ route('inventory.api.index') }}" data-inventory-page-url="{{ route('inventory.index') }}">
                <thead><tr><th>PRODUCTO</th><th>VISUALIZACIÓN</th><th>CÓDIGO INTERNO</th><th>CONTROL PSICOTRÓPICO</th><th>STOCK REGISTRADO</th><th>DISPONIBLE</th><th>VENCIDO</th><th>BLOQUEADO</th><th>LOTE CON VENCIMIENTO MÁS PRÓXIMO</th><th>LOTES</th><th>ESTADO</th><th>ACCIÓN</th></tr></thead>
                <tbody id="inventory-product-rows">
                @forelse ($productStock as $item)
                    <tr>
                        <td>@if (is_string($item->stock_url))<a class="text-link" href="{{ $item->stock_url }}">@endif<strong>{{ $item->producto }}</strong>@if (is_string($item->stock_url))</a>@endif<small class="table-subtitle">{{ $item->cantidad_lotes }} {{ $item->cantidad_lotes === 1 ? 'lote' : 'lotes' }} · Stock en {{ $item->unidad_base_codigo ?? 'unidad sin definir' }}</small></td>
                        <td class="inventory-image-cell">@if ($item->imagen_producto)<img class="inventory-product-image" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($item->imagen_producto) }}" alt="Imagen de {{ $item->producto }}">@else<span class="inventory-image-placeholder">-</span>@endif</td>
                        <td><span class="inventory-product-code">{{ $item->codigo_producto }}</span></td>
                        <td><span class="badge {{ $item->tipo_control_legal === 'PSICOTROPICO' ? 'badge-warning' : 'badge-info' }}">{{ $item->tipo_control_legal === 'PSICOTROPICO' ? 'Sí' : 'No' }}</span></td>
                        <td>{{ \App\Support\Formatting\NumberFormat::format($item->cantidad_total) }}</td>
                        <td><strong>{{ \App\Support\Formatting\NumberFormat::format($item->cantidad_disponible) }}</strong></td>
                        <td>{{ \App\Support\Formatting\NumberFormat::format($item->cantidad_vencida) }}</td>
                        <td>{{ \App\Support\Formatting\NumberFormat::format($item->cantidad_bloqueada) }}</td>
                        <td>
                            @if ($item->proximo_lote)
                                <strong>{{ $item->proximo_lote }}</strong>
                                <small class="table-subtitle">{{ \Illuminate\Support\Carbon::parse($item->proximo_vencimiento)->format('d/m/Y') }}</small>
                            @else
                                <span class="muted">—</span>
                            @endif
                        </td>
                        <td><span class="inventory-count-pill">{{ $item->cantidad_lotes }}</span></td>
                        <td><span class="badge {{ ! $item->activo ? 'badge-danger' : ((float) $item->cantidad_disponible > 0 ? 'badge-success' : 'badge-warning') }}">{{ ! $item->activo ? 'Producto inactivo' : ((float) $item->cantidad_disponible > 0 ? 'Disponible' : 'Sin stock vigente') }}</span></td>
                        <td>@if (is_string($item->stock_url))<a class="btn btn-outline btn-small" href="{{ $item->stock_url }}">Ver lotes</a>@else<span class="person-card-unavailable">Detalle no disponible</span>@endif</td>
                    </tr>
                @empty
                    <tr><td colspan="12" class="empty-state">Todavía no hay productos en el inventario. Registra una recepción para comenzar.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <div class="pagination-wrap inventory-pagination" data-inventory-pagination data-current-page="{{ $productStock->currentPage() }}" data-last-page="{{ $productStock->lastPage() }}">
            <a class="btn btn-outline btn-small {{ $productStock->onFirstPage() ? 'pagination-disabled' : '' }}" href="{{ $productStock->url(max(1, $productStock->currentPage() - 1)) }}" data-inventory-previous aria-disabled="{{ $productStock->onFirstPage() ? 'true' : 'false' }}" @if ($productStock->onFirstPage()) tabindex="-1" @endif>Anterior</a>
            <span class="muted" data-inventory-page-label>Página {{ $productStock->currentPage() }} de {{ $productStock->lastPage() }}</span>
            <a class="btn btn-outline btn-small {{ $productStock->hasMorePages() ? '' : 'pagination-disabled' }}" href="{{ $productStock->url(min($productStock->lastPage(), $productStock->currentPage() + 1)) }}" data-inventory-next aria-disabled="{{ $productStock->hasMorePages() ? 'false' : 'true' }}" @unless ($productStock->hasMorePages()) tabindex="-1" @endunless>Siguiente</a>
        </div>
    </section>
    @endif

    @if ($screen === 'catalog' && $canViewCatalog)
    <section class="card inventory-card" id="catalogo-productos">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-capsules text-primary"></i> Productos del catálogo</h2><span class="muted">{{ $catalogProducts->total() }} productos</span></div>
        <div class="card-body">
            <form action="{{ route('inventory.catalog') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group form-span">
                    <label for="buscar-catalogo">Buscar producto del catálogo</label>
                    <input class="form-control" id="buscar-catalogo" name="buscar" value="{{ $filters['buscar'] ?? '' }}" placeholder="Nombre, código, categoría, tipo de control o código de barras" maxlength="100">
                </div>
                <div class="form-group">
                    <label for="tipo-catalogo">Tipo de producto</label>
                    <select class="form-control" id="tipo-catalogo" name="tipo">
                        <option value="">Todos los tipos</option>
                        <option value="MEDICAMENTO" @selected(($filters['tipo'] ?? '') === 'MEDICAMENTO')>Medicamento</option>
                        <option value="INSUMO_CLINICO" @selected(($filters['tipo'] ?? '') === 'INSUMO_CLINICO')>Insumo clínico</option>
                        <option value="DISPOSITIVO_MEDICO" @selected(($filters['tipo'] ?? '') === 'DISPOSITIVO_MEDICO')>Dispositivo médico</option>
                    </select>
                </div>
                <div class="form-group">
                    <label for="categoria-catalogo">Categoría</label>
                    <select class="form-control" id="categoria-catalogo" name="categoria_id">
                        <option value="">Todas las categorías</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->categoria_id }}" @selected((string) ($filters['categoria_id'] ?? '') === (string) $category->categoria_id)>{{ $category->nombre }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group">
                    <label for="controlado-catalogo">Controlado</label>
                    <select class="form-control" id="controlado-catalogo" name="controlado">
                        <option value="" @selected(empty($filters['controlado']))>Todos</option>
                        <option value="si" @selected(($filters['controlado'] ?? '') === 'si')>Sí</option>
                        <option value="no" @selected(($filters['controlado'] ?? '') === 'no')>No</option>
                    </select>
                </div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('inventory.catalog') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="data-table searchable-table">
                <thead><tr><th>CÓDIGO</th><th>IMAGEN</th><th>PRODUCTO</th><th>PRESENTACIONES COMERCIALES</th><th>TIPO</th><th>ESPECIFICACIÓN</th><th>CATEGORÍA</th><th>CÓDIGO DE BARRAS</th><th>CONTROLADO</th><th>ESTADO</th>@if ($canManageCatalog)<th>ACCIÓN</th>@endif</tr></thead>
                <tbody>
                    @forelse ($catalogProducts as $product)
                        <tr>
                            <td>{{ $product->numero_serie }}</td><td>@if ($product->imagen_producto)<img class="catalog-product-image" src="{{ \Illuminate\Support\Facades\Storage::disk('public')->url($product->imagen_producto) }}" alt="Imagen de {{ $product->nombre }}">@else<span class="catalog-image-placeholder">-</span>@endif</td><td><strong>{{ $product->nombre }}</strong></td>
                            <td>{{ $product->presentaciones_comerciales === [] ? '—' : implode(', ', $product->presentaciones_comerciales) }}</td>
                            <td>{{ ['MEDICAMENTO' => 'Medicamento', 'INSUMO_CLINICO' => 'Insumo clínico', 'DISPOSITIVO_MEDICO' => 'Dispositivo médico'][$product->tipo_producto] ?? 'Sin clasificar' }}</td>
                            <td>
                                @if ($product->es_medicamento)
                                    <strong>{{ $product->principios_activos ?: 'Principio activo pendiente' }}</strong>
                                    <small>{{ $product->forma_farmaceutica ?? 'Forma sin definir' }} · {{ $product->contenido_envase_cantidad !== null ? rtrim(rtrim(number_format((float) $product->contenido_envase_cantidad, 3, '.', ''), '0'), '.') : 'Contenido sin definir' }} {{ $product->unidad_contenido ?? '' }} · {{ $product->tipo_presentacion ?? 'Presentación sin definir' }}</small>
                                @else
                                    {{ $product->tipo_producto === 'DISPOSITIVO_MEDICO' ? 'Dispositivo médico' : 'Insumo clínico' }}
                                @endif
                                <small>Stock en: {{ $product->unidad_base_inventario ?? 'Sin definir' }}@if ($product->presentaciones_resumen) · Envases: {{ $product->presentaciones_resumen }}@endif</small>
                            </td>
                            <td>{{ $product->categoria }}</td>
                            <td>{{ $product->codigo_barra ?? '—' }}</td><td>{{ $product->es_controlado ? 'Sí' : 'No' }}</td>
                            <td><span class="badge {{ $product->activo ? 'badge-success' : 'badge-danger' }}">{{ $product->activo ? 'Activo' : 'Inactivo' }}</span></td>
                            @if ($canManageCatalog)<td>@if (is_string($product->edit_url))<a class="btn btn-outline btn-small" href="{{ $product->edit_url }}">Editar</a>@else<span class="person-card-unavailable">Edición no disponible</span>@endif</td>@endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canManageCatalog ? 11 : 10 }}" class="empty-state">No hay productos en el catálogo.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-record-pagination :paginator="$catalogProducts" />
    </section>
    @endif

    @if ($screen === 'categories' || ($screen === 'category-create' && $canManageCategories))
    <div class="dashboard-grid dashboard-grid--full">
        @if ($screen === 'categories' || $canManageCategories)
        <section class="card" id="categorias">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-tags text-primary"></i> Categorías de productos</h2>@if ($screen === 'categories')<span class="muted">{{ number_format($categories->total(), 0, ',', '.') }} resultados</span>@endif</div>
            <div class="card-body">
                @if ($screen === 'category-create')
                <form action="{{ route('categories.store') }}" method="post" class="stack-form">
                    @csrf
                    <div class="form-group"><label for="nombre_categoria">Nombre de categoría *</label><input class="form-control" id="nombre_categoria" name="nombre_categoria" value="{{ old('nombre_categoria') }}" required maxlength="100"></div>
                    <div class="form-group"><label for="descripcion_categoria">Descripción</label><textarea class="form-control" id="descripcion_categoria" name="descripcion_categoria" rows="2" maxlength="255">{{ old('descripcion_categoria') }}</textarea></div>
                    @error('nombre_categoria')<small class="field-error">{{ $message }}</small>@enderror
                    @error('descripcion_categoria')<small class="field-error">{{ $message }}</small>@enderror
                    <button class="btn btn-outline" type="submit"><i class="fa-solid fa-plus"></i> Agregar categoría</button>
                </form>
                @endif
                @if ($screen === 'categories')
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>Categoría disponible</th>@if ($canManageCategories)<th>ACCIÓN</th>@endif</tr></thead>
                        <tbody>
                            @foreach ($categories as $category)
                                <tr>
                                    <td>{{ $category->nombre }}</td>
                                    @if ($canManageCategories)<td class="table-actions-column">@if (is_string($category->edit_url))<a class="btn btn-outline btn-small" href="{{ $category->edit_url }}">Editar</a>@else<span class="person-card-unavailable">Edición no disponible</span>@endif</td>@endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-record-pagination :paginator="$categories" />
                @endif
            </div>
        </section>
        @endif
    </div>
    @endif

    @if ($screen === 'product-create' && $canManageCatalog)
    <div class="dashboard-grid dashboard-grid--full">
        <section class="card" id="producto">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-capsules text-primary"></i> Agregar producto al catálogo</h2></div>
            <div class="card-body">
                <form action="{{ route('products.store') }}" method="post" enctype="multipart/form-data" class="form-grid" data-product-catalog-form>
                    @csrf
                    @include('inventory.partials.product-form-fields', ['ingredients' => []])
                    <div class="form-actions"><button class="btn btn-outline" type="submit"><i class="fa-solid fa-plus"></i> Guardar producto</button></div>
                </form>
            </div>
        </section>
    </div>
    @endif

    @if ($screen === 'transfers')
        <section class="card" id="traspasos-registrados">
            <div class="card-header">
                <h2 class="card-title"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Historial de traspasos realizados</h2>
                <span class="badge badge-info">{{ number_format($transferHistory->total(), 0, ',', '.') }} traspasos</span>
            </div>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>FECHA</th><th>PRODUCTO / LOTE</th><th>DESDE</th><th>HACIA</th><th>CANTIDAD</th><th>RESPONSABLE</th><th>OBSERVACIÓN</th></tr></thead>
                    <tbody>
                        @forelse ($transferHistory as $transfer)
                            <tr>
                                <td>{{ \Illuminate\Support\Carbon::parse($transfer->fecha_hora)->format('d/m/Y H:i') }}</td>
                                <td><strong>{{ $transfer->producto }}</strong><small class="table-subtitle">Lote {{ $transfer->numero_lote }}</small></td>
                                <td>{{ $transfer->origen }}</td>
                                <td>{{ $transfer->destino }}</td>
                                <td>{{ \App\Support\Formatting\NumberFormat::format($transfer->cantidad) }}</td>
                                <td>{{ $transfer->responsable }}</td>
                                <td>{{ $transfer->observacion ?: '—' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="empty-state">No hay traspasos registrados.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <x-record-pagination :paginator="$transferHistory" />
        </section>
    @endif

    @if ($screen === 'transfer')
        <section class="card" id="traspaso">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-right-left text-primary"></i> Traspaso entre ubicaciones</h2></div>
            <div class="card-body">
                <form action="{{ route('inventory.transfer') }}" method="post" class="stack-form">
                    @csrf
                    <div class="detail-heading"><h3>Medicamentos a trasladar</h3><button class="btn btn-outline btn-small" type="button" data-add-row="transfer-details"><i class="fa-solid fa-plus"></i> Agregar medicamento</button></div>
                    <x-barcode-scanner-test />
                    <div id="transfer-details" class="detail-rows" data-next-index="1" data-max-rows="30">
                        <div class="detail-row inventory-adjustment-detail-row" data-transfer-row>
                            <x-product-search id="transfer-product-0" name="detalles[0][producto_id]" barcode-url="{{ route('products.barcode.lookup') }}" search-url="{{ route('recipes.products.search') }}" search-label="Producto *" search-help="Escribe el nombre y selecciona un medicamento." :show-availability="false" :show-scanner-status="true" />
                            <div class="form-group"><label>Lote *</label><select class="form-control" name="detalles[0][lote_id]" data-transfer-lot data-options-url="{{ route('inventory.transfer.options') }}" required><option value="">Selecciona un producto primero</option></select></div>
                            <div class="form-group"><label>Desde *</label><select class="form-control" name="detalles[0][origen_id]" data-transfer-origin required><option value="">Ubicación de origen</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                            <div class="form-group"><label>Hacia *</label><select class="form-control" name="detalles[0][destino_id]" required><option value="">Ubicación de destino</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                            <div class="form-group"><label>Cantidad *</label><input class="form-control" name="detalles[0][cantidad]" type="number" min="0.01" step="0.01" required></div>
                            <div class="form-group"><label>Observación</label><input class="form-control" name="detalles[0][observacion]" maxlength="1000"></div>
                            <button class="icon-btn detail-remove" type="button" aria-label="Eliminar medicamento" disabled><i class="fa-solid fa-trash"></i></button>
                        </div>
                    </div>
                    <template id="transfer-detail-template">
                        <div class="detail-row inventory-adjustment-detail-row" data-transfer-row>
                            <x-product-search id="transfer-product-template" field-key="producto_id" barcode-url="{{ route('products.barcode.lookup') }}" search-url="{{ route('recipes.products.search') }}" search-label="Producto *" search-help="Escribe el nombre y selecciona un medicamento." :show-availability="false" :show-scanner-status="true" />
                            <div class="form-group"><label>Lote *</label><select class="form-control" data-name="lote_id" data-transfer-lot data-options-url="{{ route('inventory.transfer.options') }}" required><option value="">Selecciona un producto primero</option></select></div>
                            <div class="form-group"><label>Desde *</label><select class="form-control" data-name="origen_id" data-transfer-origin required><option value="">Ubicación de origen</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                            <div class="form-group"><label>Hacia *</label><select class="form-control" data-name="destino_id" required><option value="">Ubicación de destino</option>@foreach ($locations as $location)<option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>@endforeach</select></div>
                            <div class="form-group"><label>Cantidad *</label><input class="form-control" data-name="cantidad" type="number" min="0.01" step="0.01" required></div>
                            <div class="form-group"><label>Observación</label><input class="form-control" data-name="observacion" maxlength="1000"></div>
                            <button class="icon-btn detail-remove" type="button" aria-label="Eliminar medicamento"><i class="fa-solid fa-trash"></i></button>
                        </div>
                    </template>
                    <button class="btn btn-outline" type="submit"><i class="fa-solid fa-right-left"></i> Registrar traspasos</button>
                </form>
            </div>
        </section>
    @endif

    @if ($screen === 'adjustments')
        <section class="card" id="solicitudes-ajuste">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clipboard-list text-primary"></i> Seguimiento y autorización</h2><span class="badge badge-info">{{ $adjustmentRequests->total() }} solicitudes</span></div>
            <div class="card-body">
                @if ($canAuthorizeAdjustments)
                    <div class="notice notice-info"><i class="fa-solid fa-user-shield"></i><span>Las solicitudes de un QF deben ser autorizadas por otro QF. Autorizar o rechazar afecta todas las líneas de la solicitud; la autorización aplica cada ajuste al stock y queda vinculada a su movimiento.</span></div>
                @else
                    <div class="notice notice-info"><i class="fa-solid fa-clock"></i><span>Las solicitudes quedan pendientes y no modifican existencias hasta que un Químico Farmacéutico las autorice.</span></div>
                @endif
                <form action="{{ route('inventory.adjustments.index') }}" method="get" class="form-grid">
                    <div class="form-group">
                        <label for="tipo-ajuste">Tipo de producto</label>
                        <select class="form-control" id="tipo-ajuste" name="tipo">
                            <option value="">Todos los tipos</option>
                            <option value="MEDICAMENTO" @selected(($adjustmentFilters['tipo'] ?? '') === 'MEDICAMENTO')>Medicamento</option>
                            <option value="INSUMO_CLINICO" @selected(($adjustmentFilters['tipo'] ?? '') === 'INSUMO_CLINICO')>Insumo clínico</option>
                            <option value="DISPOSITIVO_MEDICO" @selected(($adjustmentFilters['tipo'] ?? '') === 'DISPOSITIVO_MEDICO')>Dispositivo médico</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="categoria-ajuste">Categoría</label>
                        <select class="form-control" id="categoria-ajuste" name="categoria_id">
                            <option value="">Todas las categorías</option>
                            @foreach ($adjustmentCategories as $category)
                                <option value="{{ $category->categoria_id }}" @selected((string) ($adjustmentFilters['categoria_id'] ?? '') === (string) $category->categoria_id)>{{ $category->nombre }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="controlado-ajuste">Controlado</label>
                        <select class="form-control" id="controlado-ajuste" name="controlado">
                            <option value="" @selected(empty($adjustmentFilters['controlado']))>Todos</option>
                            <option value="si" @selected(($adjustmentFilters['controlado'] ?? '') === 'si')>Sí</option>
                            <option value="no" @selected(($adjustmentFilters['controlado'] ?? '') === 'no')>No</option>
                        </select>
                    </div>
                    <div class="form-actions">
                        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Filtrar</button>
                        <a class="btn btn-outline" href="{{ route('inventory.adjustments.index') }}">Limpiar</a>
                    </div>
                </form>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead><tr><th>FECHA</th><th>PRODUCTO / LOTE</th><th>UBICACIÓN</th><th>AJUSTE</th><th>SOLICITANTE</th><th>ESTADO / RESOLUCIÓN</th><th>ACCIÓN</th></tr></thead>
                        <tbody>
                            @forelse ($adjustmentRequests as $adjustmentRequest)
                                <tr>
                                    <td>{{ \Illuminate\Support\Carbon::parse($adjustmentRequest->fecha_solicitud)->format('d/m/Y H:i') }}</td>
                                    <td>
                                        @foreach ($adjustmentRequest->detalles as $detail)
                                            <div class="adjustment-request-item">
                                                <strong>{{ $detail->producto }}</strong>
                                                <small class="table-subtitle">Lote {{ $detail->numero_lote }} · {{ $detail->motivo }}</small>
                                                @if ($detail->movimiento_id)<small class="table-subtitle">Movimiento #{{ $detail->movimiento_id }}</small>@endif
                                            </div>
                                        @endforeach
                                    </td>
                                    <td>
                                        @foreach ($adjustmentRequest->detalles as $detail)
                                            <div class="adjustment-request-item">{{ $detail->ubicacion }}</div>
                                        @endforeach
                                    </td>
                                    <td>
                                        @foreach ($adjustmentRequest->detalles as $detail)
                                            <div class="adjustment-request-item">{{ $detail->tipo_ajuste === 'ENTRADA' ? 'Entrada' : 'Salida' }} · {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad) }}</div>
                                        @endforeach
                                    </td>
                                    <td>{{ $adjustmentRequest->solicitante }}</td>
                                    <td>
                                        <span class="badge {{ $adjustmentRequest->estado === 'APROBADA' ? 'badge-success' : ($adjustmentRequest->estado === 'RECHAZADA' ? 'badge-danger' : 'badge-warning') }}">{{ ucfirst(strtolower($adjustmentRequest->estado)) }}</span>
                                        @if ($adjustmentRequest->estado !== 'PENDIENTE')
                                            <small class="table-subtitle">{{ $adjustmentRequest->autorizador }}@if ($adjustmentRequest->motivo_resolucion) · {{ $adjustmentRequest->motivo_resolucion }}@endif</small>
                                        @endif
                                    </td>
                                    <td class="table-actions-column">
                                        @if (is_string($adjustmentRequest->show_url))
                                            <a class="btn btn-outline btn-small" href="{{ $adjustmentRequest->show_url }}">
                                                <i class="fa-solid fa-eye"></i> Ver solicitud
                                            </a>
                                        @else
                                            <span class="person-card-unavailable">Detalle no disponible</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="empty-state">No hay solicitudes de ajuste registradas.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <x-record-pagination :paginator="$adjustmentRequests" />
            </div>
        </section>
    @endif

    @if ($screen === 'adjust')
        <section class="card" id="ajuste">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-scale-balanced text-primary"></i> Solicitar ajuste de existencias</h2></div>
            <div class="card-body">
                <div class="notice notice-info"><i class="fa-solid fa-circle-info"></i><span>La solicitud no cambia el stock hasta su autorización por un QF. Si la solicita un QF, debe autorizarla otro QF. Toda decisión queda registrada; una salida no puede dejar stock negativo.</span></div>
                <form action="{{ route('inventory.adjust') }}" method="post" class="stack-form">
                    @csrf
                    <div class="detail-heading">
                        <h3>Productos del ajuste</h3>
                        <button class="btn btn-outline btn-small" type="button" data-add-row="adjustment-details"><i class="fa-solid fa-plus"></i> Agregar medicamento</button>
                    </div>
                    @error('detalles')<small class="field-error">{{ $message }}</small>@enderror
                    <x-barcode-scanner-test />
                    <div id="adjustment-details" class="detail-rows" data-adjustment-details data-max-rows="30" data-next-index="{{ ($adjustmentDetails->keys()->max() ?? -1) + 1 }}">
                        @foreach ($adjustmentDetails as $index => $detail)
                            <div class="detail-row inventory-adjustment-detail-row" data-adjustment-row>
                                <div class="adjustment-field-product">
                                    <x-product-search
                                        id="adjustment-product-{{ $index }}"
                                        name="detalles[{{ $index }}][producto_id]"
                                        field-class="adjustment-product-picker"
                                        barcode-url="{{ route('products.barcode.lookup') }}"
                                        search-url="{{ route('recipes.products.search') }}"
                                        search-label="Buscar medicamento *"
                                        search-placeholder="Buscar por nombre"
                                        search-help="Escribe el nombre del medicamento y selecciona un resultado."
                                        :product="$detail['product']"
                                        :show-availability="false"
                                        :show-scanner-status="true"
                                    />
                                    @error("detalles.$index.producto_id")<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <div class="form-group adjustment-field-lot">
                                    <label for="adjustment-lot-{{ $index }}" data-adjustment-label="lot">Lote *</label>
                                    <select class="form-control" id="adjustment-lot-{{ $index }}" name="detalles[{{ $index }}][lote_id]" data-adjustment-field="lot" data-adjustment-lot data-options-url="{{ route('inventory.adjust.options') }}" data-selected-lot="{{ $detail['lote_id'] ?? '' }}" required>
                                        <option value="">Selecciona un producto primero</option>
                                    </select>
                                    @error("detalles.$index.lote_id")<small class="field-error">{{ $message }}</small>@enderror
                                    <small data-adjustment-lot-stock aria-live="polite"></small>
                                </div>
                                <div class="form-group adjustment-field-quantity">
                                    <label for="adjustment-quantity-{{ $index }}" data-adjustment-label="quantity">Cantidad *</label>
                                    <input class="form-control" id="adjustment-quantity-{{ $index }}" name="detalles[{{ $index }}][cantidad]" data-adjustment-field="quantity" type="number" min="0.01" step="0.01" value="{{ $detail['cantidad'] ?? '' }}" required>
                                    @error("detalles.$index.cantidad")<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <div class="form-group adjustment-field-location">
                                    <label for="adjustment-location-{{ $index }}" data-adjustment-label="location">Ubicación *</label>
                                    <select class="form-control" id="adjustment-location-{{ $index }}" name="detalles[{{ $index }}][ubicacion_id]" data-adjustment-field="location" data-adjustment-location required>
                                        <option value="">Selecciona ubicación</option>
                                        @foreach ($locations as $location)
                                            <option value="{{ $location->ubicacion_id }}" @selected((string) ($detail['ubicacion_id'] ?? '') === (string) $location->ubicacion_id)>{{ $location->nombre }}</option>
                                        @endforeach
                                    </select>
                                    @error("detalles.$index.ubicacion_id")<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <div class="form-group adjustment-field-type">
                                    <label for="adjustment-type-{{ $index }}" data-adjustment-label="type">Tipo de ajuste *</label>
                                    <select class="form-control" id="adjustment-type-{{ $index }}" name="detalles[{{ $index }}][tipo_ajuste]" data-adjustment-field="type" required>
                                        <option value="">Selecciona</option>
                                        <option value="ENTRADA" @selected(($detail['tipo_ajuste'] ?? '') === 'ENTRADA')>Entrada por corrección</option>
                                        <option value="SALIDA" @selected(($detail['tipo_ajuste'] ?? '') === 'SALIDA')>Salida por diferencia o merma</option>
                                    </select>
                                    @error("detalles.$index.tipo_ajuste")<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <div class="form-group adjustment-field-reason">
                                    <label for="adjustment-reason-{{ $index }}" data-adjustment-label="reason">Motivo *</label>
                                    <textarea class="form-control" id="adjustment-reason-{{ $index }}" name="detalles[{{ $index }}][motivo]" data-adjustment-field="reason" rows="2" maxlength="1000" required placeholder="Conteo físico, deterioro, pérdida...">{{ $detail['motivo'] ?? '' }}</textarea>
                                    @error("detalles.$index.motivo")<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <button class="icon-btn detail-remove adjustment-field-remove" type="button" aria-label="Eliminar medicamento" @disabled($index === 0)><i class="fa-solid fa-trash"></i></button>
                            </div>
                        @endforeach
                    </div>
                    <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-paper-plane"></i> Enviar solicitud</button></div>
                </form>
            </div>
        </section>
        <template id="adjustment-detail-template">
            <div class="detail-row inventory-adjustment-detail-row" data-adjustment-row>
                <div class="adjustment-field-product">
                    <x-product-search
                        id="adjustment-product-template"
                        field-key="producto_id"
                        field-class="adjustment-product-picker"
                        barcode-url="{{ route('products.barcode.lookup') }}"
                        search-url="{{ route('recipes.products.search') }}"
                        search-label="Buscar medicamento *"
                        search-placeholder="Buscar por nombre"
                        search-help="Escribe el nombre del medicamento y selecciona un resultado."
                        :show-availability="false"
                        :show-scanner-status="true"
                    />
                </div>
                <div class="form-group adjustment-field-lot">
                    <label data-adjustment-label="lot">Lote *</label>
                    <select class="form-control" data-name="lote_id" data-adjustment-field="lot" data-adjustment-lot data-options-url="{{ route('inventory.adjust.options') }}" required>
                        <option value="">Selecciona un producto primero</option>
                    </select>
                    <small data-adjustment-lot-stock aria-live="polite"></small>
                </div>
                <div class="form-group adjustment-field-quantity">
                    <label data-adjustment-label="quantity">Cantidad *</label>
                    <input class="form-control" data-name="cantidad" data-adjustment-field="quantity" type="number" min="0.01" step="0.01" required>
                </div>
                <div class="form-group adjustment-field-location">
                    <label data-adjustment-label="location">Ubicación *</label>
                    <select class="form-control" data-name="ubicacion_id" data-adjustment-field="location" data-adjustment-location required>
                        <option value="">Selecciona ubicación</option>
                        @foreach ($locations as $location)
                            <option value="{{ $location->ubicacion_id }}">{{ $location->nombre }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-group adjustment-field-type">
                    <label data-adjustment-label="type">Tipo de ajuste *</label>
                    <select class="form-control" data-name="tipo_ajuste" data-adjustment-field="type" required>
                        <option value="">Selecciona</option>
                        <option value="ENTRADA">Entrada por corrección</option>
                        <option value="SALIDA">Salida por diferencia o merma</option>
                    </select>
                </div>
                <div class="form-group adjustment-field-reason">
                    <label data-adjustment-label="reason">Motivo *</label>
                    <textarea class="form-control" data-name="motivo" data-adjustment-field="reason" rows="2" maxlength="1000" required placeholder="Conteo físico, deterioro, pérdida..."></textarea>
                </div>
                <button class="icon-btn detail-remove adjustment-field-remove" type="button" aria-label="Eliminar medicamento"><i class="fa-solid fa-trash"></i></button>
            </div>
        </template>
    @endif
@endsection
