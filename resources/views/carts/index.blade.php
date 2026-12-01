@extends('layouts.app')
@section('content')
    <x-page-header :title="$screen === 'stock' ? 'Existencias en carros' : ($screen === 'usage' ? 'Uso del Carro de Paro' : ($screen === 'paro-create' ? 'Registrar uso de emergencia' : ($screen === 'unidosis-create' ? 'Preparar Unidosis' : 'Preparaciones Unidosis')))" description="Existencias críticas, uso de emergencia y preparación trazable de dosis unitarias">
        <x-slot:actions>
            @if ($screen === 'stock')
                <a class="btn btn-outline" href="{{ route('carts.usage.index') }}">Historial de uso</a>
                <a class="btn btn-primary" href="{{ route('carts.paro.create') }}">Registrar salida</a>
            @elseif ($screen === 'preparations')
                <a class="btn btn-primary" href="{{ route('carts.unidosis.create') }}">Preparar Unidosis</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($screen === 'stock')
    <section class="card" id="existencias-carros">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-truck-medical text-danger"></i> Consultar existencias en carros</h2><span class="muted">{{ number_format($stock->total(), 0, ',', '.') }} lotes</span></div>
        <div class="card-body">
            <form action="{{ route('carts.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group"><label for="buscar-stock-carro">Buscar producto, lote o carro</label><input class="form-control" id="buscar-stock-carro" name="buscar_stock" value="{{ $stockFilters['buscar_stock'] ?? '' }}" placeholder="Nombre, código, lote o carro"></div>
                <div class="form-group"><label for="tipo-carro-filtro">Tipo de carro</label><select class="form-control" id="tipo-carro-filtro" name="tipo_carro"><option value="">Todos</option><option value="PARO" @selected(($stockFilters['tipo_carro'] ?? null) === 'PARO')>Carro de Paro</option><option value="UNIDOSIS" @selected(($stockFilters['tipo_carro'] ?? null) === 'UNIDOSIS')>Carro Unidosis</option></select></div>
                <div class="form-group"><label for="estado-producto-carro">Estado del producto</label><select class="form-control" id="estado-producto-carro" name="estado_producto"><option value="activo" @selected(($stockFilters['estado_producto'] ?? 'activo') === 'activo')>Activos</option><option value="inactivo" @selected(($stockFilters['estado_producto'] ?? 'activo') === 'inactivo')>Inactivos</option><option value="todos" @selected(($stockFilters['estado_producto'] ?? 'activo') === 'todos')>Todos</option></select></div>
                <div class="form-group"><label for="vence-desde-carro">Vencimiento desde</label><input class="form-control" id="vence-desde-carro" name="vence_desde" type="date" value="{{ $stockFilters['vence_desde'] ?? '' }}"></div>
                <div class="form-group"><label for="vence-hasta-carro">Vencimiento hasta</label><input class="form-control" id="vence-hasta-carro" name="vence_hasta" type="date" value="{{ $stockFilters['vence_hasta'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('carts.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>CARRO</th><th>MEDICAMENTO / INSUMO</th><th>ESTADO PRODUCTO</th><th>LOTE</th><th>VENCIMIENTO</th><th>DISPONIBLE</th></tr></thead>
            <tbody>
            @forelse ($stock as $item)
                <tr>
                    <td><span class="badge {{ $item->tipo_carro === 'PARO' ? 'badge-danger' : 'badge-info' }}">{{ $item->carro }}</span></td><td>{{ $item->producto }}</td><td><span class="badge {{ $item->producto_activo ? 'badge-success' : 'badge-danger' }}">{{ $item->producto_activo ? 'Activo' : 'Inactivo' }}</span></td><td>{{ $item->numero_lote }}</td>
                    <td>{{ \Illuminate\Support\Carbon::parse($item->fecha_vencimiento)->format('d/m/Y') }}</td><td><strong>{{ \App\Support\Formatting\NumberFormat::format($item->cantidad) }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="6" class="empty-state">No se encontraron existencias con los filtros seleccionados.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <x-record-pagination :paginator="$stock" />
    </section>
    @endif

    @if (in_array($screen, ['paro-create', 'usage'], true))
    <div class="dashboard-grid dashboard-grid--full">
        @if ($screen === 'paro-create')
        <section class="card" id="registrar-uso-paro">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-kit-medical text-danger"></i> Registrar uso del Carro de Paro</h2></div>
            <div class="card-body">
                @if ($paroLots->isEmpty())
                    <div class="notice notice-warning"><i class="fa-solid fa-circle-exclamation"></i><span>No hay lotes disponibles para uso. Repón el carro mediante un traspaso desde Inventario.</span></div>
                @else
                    <form action="{{ route('carts.paro.dispense') }}" method="post" class="stack-form">
                        @csrf
                        <div class="form-group"><label for="paro-lot">Insumo / lote *</label><select class="form-control" id="paro-lot" name="lote_id" required><option value="">Selecciona insumo</option>@foreach ($paroLots as $lot)<option value="{{ $lot->lote_id }}">{{ $lot->producto }} · {{ $lot->numero_lote }} · Disponible {{ \App\Support\Formatting\NumberFormat::format($lot->cantidad) }}</option>@endforeach</select></div>
                        <div class="form-group"><label for="paro-quantity">Cantidad utilizada *</label><input class="form-control" id="paro-quantity" name="cantidad" type="number" min="0.01" step="0.01" required></div>
                        <div class="form-group"><label for="paro-observation">Motivo / referencia clínica *</label><textarea class="form-control" id="paro-observation" name="observacion" rows="2" maxlength="1000" required></textarea></div>
                        <button class="btn btn-primary" type="submit"><i class="fa-solid fa-arrow-right-from-bracket"></i> Registrar salida de emergencia</button>
                    </form>
                @endif
            </div>
        </section>
        @endif
        @if ($screen === 'usage')
        <section class="card" id="uso-paro">
                <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clock-rotate-left text-danger"></i> Consultar uso del Carro de Paro</h2><span class="muted">{{ number_format($paroUsage->total(), 0, ',', '.') }} registros</span></div>
                <div class="card-body">
                    <form action="{{ route('carts.usage.index') }}" method="get" class="form-grid" data-live-search>
                        <div class="form-group"><label for="buscar-uso-paro">Buscar uso</label><input class="form-control" id="buscar-uso-paro" name="buscar_uso" value="{{ $usageFilters['buscar_uso'] ?? '' }}" placeholder="Producto, lote, responsable o motivo"></div>
                        <div class="form-group"><label for="uso-desde">Desde</label><input class="form-control" id="uso-desde" name="uso_desde" type="date" value="{{ $usageFilters['uso_desde'] ?? '' }}"></div>
                        <div class="form-group"><label for="uso-hasta">Hasta</label><input class="form-control" id="uso-hasta" name="uso_hasta" type="date" value="{{ $usageFilters['uso_hasta'] ?? '' }}"></div>
                        <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('carts.usage.index') }}">Limpiar</a></div>
                    </form>
                </div>
                <div class="table-responsive"><table class="data-table">
                    <thead><tr><th>FECHA / HORA</th><th>CARRO</th><th>PRODUCTO</th><th>CÓDIGO</th><th>LOTE</th><th>CANTIDAD</th><th>RESPONSABLE</th><th>MOTIVO</th></tr></thead>
                    <tbody>
                    @forelse ($paroUsage as $usage)
                        <tr><td>{{ \Illuminate\Support\Carbon::parse($usage->fecha_hora)->format('d/m/Y H:i') }}</td><td>{{ $usage->carro }}</td><td>{{ $usage->producto }}</td><td>{{ $usage->codigo }}</td><td>{{ $usage->numero_lote }}</td><td>{{ \App\Support\Formatting\NumberFormat::format($usage->cantidad) }}</td><td>{{ $usage->responsable }}</td><td>{{ $usage->observacion }}</td></tr>
                    @empty
                        <tr><td colspan="8" class="empty-state">No se encontraron usos del Carro de Paro con estos filtros.</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
                <x-record-pagination :paginator="$paroUsage" />
        </section>
        @endif
    </div>
    @endif

    @if ($screen === 'unidosis-create')
    <section class="card" id="preparacion-unidosis">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-pills text-primary"></i> Preparar Carro Unidosis</h2></div>
        <div class="card-body">
            @if (! $unidosisCart)
                <div class="notice notice-info"><i class="fa-solid fa-circle-info"></i><span>Configura un Carro Unidosis para preparar dosis.</span></div>
            @elseif ($unidosisRecipes->isEmpty())
                @if ($hasUnidosisPrescriptionBalance)
                    <div class="notice notice-warning"><i class="fa-solid fa-circle-exclamation"></i><span>Hay recetas vigentes vinculadas a planes activos y con saldo, pero los medicamentos indicados no tienen stock disponible en el Carro Unidosis. Repón esos medicamentos desde Inventario.</span></div>
                @else
                    <div class="notice notice-info"><i class="fa-solid fa-circle-info"></i><span>No hay recetas elegibles para Unidosis. Verifica que la receta esté vigente y asociada a un plan activo del paciente, y que tenga saldo en medicamentos activos no controlados.</span></div>
                @endif
            @else
                <form action="{{ route('carts.unidosis.prepare') }}" method="post" class="stack-form" data-unidosis-form>
                    @csrf
                    <div class="form-grid">
                        <div class="form-group form-span">
                            <label for="unidosis-receta">Plan y receta vigente *</label>
                            <select class="form-control" id="unidosis-receta" name="receta_id" required data-unidosis-prescription-select>
                                <option value="">Selecciona una receta vinculada a un plan</option>
                                @foreach ($unidosisRecipes as $recipe)
                                    <option
                                        value="{{ $recipe->receta_id }}"
                                        data-treatment-id="{{ $recipe->tratamiento_id }}"
                                        data-details="{{ json_encode($recipe->detalles, JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_HEX_TAG) }}"
                                    >{{ $recipe->paciente }} · {{ $recipe->tratamiento }} · {{ $recipe->numero_receta }}</option>
                                @endforeach
                            </select>
                            <input type="hidden" name="tratamiento_id" data-unidosis-treatment-id>
                        </div>
                        <div class="form-group">
                            <label for="unidosis-date">Fecha de preparación *</label>
                            <div class="unidosis-date-entry" data-four-digit-date-entry>
                                <input class="form-control" id="unidosis-date" type="text" inputmode="numeric" autocomplete="off" placeholder="dd-mm-aaaa" maxlength="10" pattern="[0-9]{2}-[0-9]{2}-[0-9]{4}" aria-describedby="unidosis-date-help" data-four-digit-date-display required>
                                <input type="date" class="unidosis-date-picker" min="{{ now()->toDateString() }}" max="9999-12-31" aria-hidden="true" tabindex="-1" data-four-digit-date-picker>
                                <input type="hidden" name="fecha_preparacion" value="{{ old('fecha_preparacion') }}" data-four-digit-date-value>
                                <button class="btn btn-outline unidosis-date-picker-button" type="button" aria-label="Elegir fecha de preparación" data-open-four-digit-date-picker><i class="fa-regular fa-calendar" aria-hidden="true"></i></button>
                            </div>
                            <small id="unidosis-date-help">Escribe día, mes y año (4 dígitos), o selecciona la fecha en el calendario.</small>
                            @error('fecha_preparacion')<small class="field-error" role="alert">{{ $message }}</small>@enderror
                        </div>
                        <div class="form-group"><label for="unidosis-period">Período *</label><select class="form-control" id="unidosis-period" name="periodo" required><option value="MANANA">Mañana</option><option value="TARDE">Tarde</option><option value="NOCHE">Noche</option><option value="24_HORAS">24 horas</option></select></div>
                    </div>
                    <div class="detail-heading"><h3>Medicamentos indicados en la receta</h3></div>
                    <div class="detail-rows" data-unidosis-medicine-list aria-live="polite">
                        <p class="muted" data-unidosis-selection-hint>Selecciona una receta para consultar sus indicaciones y saldo.</p>
                    </div>
                    <template id="unidosis-prescribed-medicine-template">
                        <article class="detail-row unidosis-prescribed-medicine">
                            <label class="unidosis-prescribed-select"><input type="checkbox" data-unidosis-include> Incluir</label>
                            <div class="unidosis-prescribed-description">
                                <strong data-unidosis-product></strong>
                                <small data-unidosis-instructions></small>
                                <small data-unidosis-regimen></small>
                                <small data-unidosis-balance></small>
                            </div>
                            <input type="hidden" data-unidosis-detail-id>
                            <div class="form-group">
                                <label data-unidosis-quantity-label></label>
                                <input class="form-control" type="number" min="0.01" step="0.01" data-unidosis-quantity disabled>
                            </div>
                        </article>
                    </template>
                    <div class="notice notice-info"><i class="fa-solid fa-calendar-check"></i><span>Solo se pueden preparar medicamentos de recetas vigentes vinculadas a un plan. La cantidad se limita al saldo de la receta; el stock se distribuye por FEFO.</span></div>
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-box-open"></i> Crear preparación</button>
                </form>
            @endif
        </div>
    </section>
    @endif

    @if ($screen === 'preparations')
    <section class="card" id="preparaciones-unidosis">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clipboard-check text-primary"></i> Preparaciones y rótulos unidosis</h2><span class="muted">{{ number_format($preparations->total(), 0, ',', '.') }} registros</span></div>
        <div class="card-body">
            <form action="{{ route('carts.unidosis.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group"><label for="buscar-preparacion">Buscar preparación</label><input class="form-control" id="buscar-preparacion" name="buscar_preparacion" value="{{ $preparationFilters['buscar_preparacion'] ?? '' }}" placeholder="Paciente, tratamiento, carro o preparador"></div>
                <div class="form-group"><label for="estado-preparacion">Estado</label><select class="form-control" id="estado-preparacion" name="estado_preparacion"><option value="">Todos</option>@foreach (['PREPARANDO', 'CONFIRMADA', 'ANULADA'] as $state)<option value="{{ $state }}" @selected(($preparationFilters['estado_preparacion'] ?? null) === $state)>{{ $state }}</option>@endforeach</select></div>
                <div class="form-group"><label for="preparacion-desde">Desde</label><input class="form-control" id="preparacion-desde" name="preparacion_desde" type="date" value="{{ $preparationFilters['preparacion_desde'] ?? '' }}"></div>
                <div class="form-group"><label for="preparacion-hasta">Hasta</label><input class="form-control" id="preparacion-hasta" name="preparacion_hasta" type="date" value="{{ $preparationFilters['preparacion_hasta'] ?? '' }}"></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('carts.unidosis.index') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive"><table class="data-table">
            <thead><tr><th>FECHA / PERÍODO</th><th>PACIENTE</th><th>PLAN</th><th>RECETA</th><th>CARRO</th><th>PREPARA / CONFIRMA</th><th>ESTADO</th><th>RÓTULOS</th></tr></thead>
            <tbody>
            @forelse ($preparations as $preparation)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($preparation->fecha_preparacion)->format('d/m/Y') }}<small class="table-subtitle">{{ $preparation->periodo }}</small></td>
                    <td>{{ $preparation->paciente }}</td><td>{{ $preparation->tratamiento }}</td><td>{{ $preparation->numero_receta ?: 'Histórica' }}</td><td>{{ $preparation->carro }}</td>
                    <td>{{ $preparation->preparador }}<small class="table-subtitle">Confirma: {{ $preparation->confirmador ?? 'Pendiente' }}</small></td>
                    <td>
                        <span class="badge {{ $preparation->estado === 'CONFIRMADA' ? 'badge-success' : 'badge-warning' }}">{{ $preparation->estado }}</span>
                        @if ($preparation->estado === 'PREPARANDO' && $isPharmacist)
                            @if (is_string($preparation->public_id) && $preparation->public_id !== '')
                                <form action="{{ app(\App\Services\Records\RecordAccessService::class)->signedRoute('carts.unidosis.confirm', 'unidosis', $preparation->public_id, ['preparationPublicId' => $preparation->public_id]) }}" method="post" class="table-action">@csrf @method('patch')<button class="btn btn-outline btn-small" type="submit">Confirmar QF</button></form>
                            @else
                                <small class="table-subtitle">Confirmación no disponible para este registro.</small>
                            @endif
                        @endif
                    </td>
                    <td>
                        @if (is_string($preparation->print_url))
                            <button class="btn btn-outline btn-small" type="button" data-print-unidosis-url="{{ $preparation->print_url }}"><i class="fa-solid fa-print"></i> Imprimir</button>
                        @else
                            <span class="table-subtitle">Impresión no disponible</span>
                        @endif
                    </td>
                </tr>
                @foreach ($preparation->labels as $label)
                    <tr class="label-row"><td colspan="8"><div class="unit-label"><strong>{{ $label->identificador }}</strong><span>{{ $label->contenido_generado }}</span></div></td></tr>
                @endforeach
            @empty
                <tr><td colspan="8" class="empty-state">No hay preparaciones de unidosis registradas.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        <x-record-pagination :paginator="$preparations" />
    </section>
    @endif
@endsection
