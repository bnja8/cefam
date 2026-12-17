{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@php
    $isTemplate = $index === null;
    $rowMessages = $isTemplate ? collect() : collect($errors->get('detalles.'.$index.'.*'))->flatten();
@endphp
<div class="detail-row request-row supply-detail-row">
    <x-product-search
        :id="'shipment-request-product-'.($index ?? 'template')"
        :name="$isTemplate ? null : 'detalles['.$index.'][producto_id]'"
        :field-key="$isTemplate ? 'producto_id' : null"
        :product="$selectedProducts->get($detail['producto_id'] ?? '')"
        search-label="Producto *"
        search-placeholder="Buscar por nombre o código"
        search-help="Registra la cantidad en la unidad base del producto."
        :search-url="route('supplies.requests.products.search')"
        :show-availability="false"
        field-class="supply-request-product"
    />
    @foreach ([
        ['cantidad_solicitada', 'Cantidad solicitada *', 'quantity', '0.01', '0.01', null, true],
        ['cantidad_objetivo', 'Stock objetivo', 'target', '0', '0.01', null, false],
        ['vida_util_minima_dias', 'Vida útil mínima en días', 'minimum-life', '0', '1', '3650', false],
    ] as [$field, $label, $column, $minimum, $step, $maximum, $required])
        <div class="form-group supply-request-{{ $column }}">
            <label>{{ $label }}
                <input class="form-control" type="number" min="{{ $minimum }}" step="{{ $step }}"
                    @if ($isTemplate) data-name="{{ $field }}" @else name="detalles[{{ $index }}][{{ $field }}]" @endif
                    @if ($maximum !== null) max="{{ $maximum }}" @endif
                    @if ($required) required @endif
                    value="{{ $detail[$field] ?? '' }}">
            </label>
        </div>
    @endforeach
    <div class="form-group supply-request-location">
        <label>Ubicación de destino
            <select class="form-control" @if ($isTemplate) data-name="ubicacion_destino_id" @else name="detalles[{{ $index }}][ubicacion_destino_id]" @endif>
                <option value="">Sin destino fijo</option>
                @foreach ($locations as $location)
                    <option value="{{ $location->ubicacion_id }}" @selected((string) ($detail['ubicacion_destino_id'] ?? '') === (string) $location->ubicacion_id)>{{ $location->nombre }}</option>
                @endforeach
            </select>
        </label>
    </div>
    <button class="icon-btn detail-remove" type="button" aria-label="Eliminar producto" @disabled(! $isTemplate && $requestDetails->count() === 1)><i class="fa-solid fa-trash" aria-hidden="true"></i></button>
    @if ($rowMessages->isNotEmpty())
        <ul class="supply-request-line-errors">
            @foreach ($rowMessages as $message)
                <li>{{ $message }}</li>
            @endforeach
        </ul>
    @endif
</div>
