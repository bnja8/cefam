{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header
        :title="$treatment ? 'Editar plan de tratamiento' : 'Registrar plan de tratamiento'"
        description="Documenta objetivos, componentes farmacológicos o no farmacológicos y seguimiento del paciente."
    >
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('treatments.index') }}">Volver a planes</a>
        </x-slot:actions>
    </x-page-header>

    <section class="card" id="formulario-plan-tratamiento">
        <div class="card-body">
            <form
                action="{{ $updateUrl ?: route('treatments.store') }}"
                method="post"
                class="stack-form"
                data-treatment-plan-form
                data-treatment-fixed-episode="{{ $selectedEpisode ? 'true' : 'false' }}"
                data-patient-options-url="{{ route('treatments.patient-options') }}"
                data-treatment-exclude-id="{{ $treatment->tratamiento_id ?? '' }}"
            >
                @csrf
                @if ($treatment)
                    @method('put')
                @endif
                <h2 class="section-title">Identificación del tratamiento</h2>
                <div class="form-grid">
                    @if ($treatment)
                        <div class="form-group">
                            <label>Paciente</label>
                            <input class="form-control" value="{{ $selectedPatient?->nombre_completo }} · {{ $treatment->paciente_rut }}" disabled>
                            <input id="treatment-patient-rut" type="hidden" name="paciente_rut" value="{{ $treatment->paciente_rut }}">
                        </div>
                    @elseif ($selectedEpisode)
                        <div class="form-group">
                            <label>Paciente de la atención</label>
                            <input class="form-control" value="{{ $selectedPatient->nombre_completo }} · {{ $selectedPatient->rut }}" disabled>
                            <input id="treatment-patient-rut" type="hidden" name="paciente_rut" value="{{ $selectedPatient->rut }}">
                        </div>
                    @else
                        <x-patient-search id="tratamiento-paciente" :selected-patient="$selectedPatient" value-id="treatment-patient-rut" required />
                        @error('paciente_rut')<small class="field-error">{{ $message }}</small>@enderror
                    @endif
                    @if ($selectedEpisode)
                        <div class="form-group">
                            <label for="tratamiento-ingreso">Atención asociada</label>
                            <input class="form-control" id="tratamiento-ingreso" value="{{ $selectedEpisode->numero_ingreso ?: 'ING-'.$selectedEpisode->ingreso_id }} · {{ \Illuminate\Support\Carbon::parse($selectedEpisode->fecha_hora_ingreso)->format('d/m/Y H:i') }}" disabled>
                            <input type="hidden" name="ingreso_id" value="{{ $selectedEpisode->ingreso_id }}">
                            <small>Este plan quedará asociado a la atención actual.</small>
                        </div>
                    @else
                        <div class="form-group">
                            <label for="tratamiento-origen">Tratamiento</label>
                            <select
                                class="form-control"
                                id="tratamiento-origen"
                                name="tratamiento_origen_id"
                                data-treatment-followup-select
                                data-selected-value="{{ old('tratamiento_origen_id', $treatment->tratamiento_origen_id ?? '') }}"
                            >
                                <option value="">Sin tratamiento asignado</option>
                            </select>
                            <small data-treatment-options-status aria-live="polite">Opcional. Puedes crear un plan sin asociarlo a otro tratamiento.</small>
                            @error('tratamiento_origen_id')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        @if ($treatment && $treatment->ingreso_id)
                            <input type="hidden" name="ingreso_id" value="{{ old('ingreso_id', $treatment->ingreso_id) }}">
                        @endif
                    @endif
                    <div class="form-group">
                        <label for="tratamiento-nombre">Nombre del tratamiento *</label>
                        <input class="form-control" id="tratamiento-nombre" name="nombre" value="{{ old('nombre', $treatment->nombre ?? '') }}" maxlength="500" required>
                        @error('nombre')<small class="field-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-group">
                        <label for="tipo-tratamiento">Tipo de tratamiento *</label>
                        <select class="form-control" id="tipo-tratamiento" name="tipo_tratamiento" required data-treatment-type>
                            @foreach (['FARMACOLOGICO' => 'Farmacológico', 'NO_FARMACOLOGICO' => 'No farmacológico', 'MIXTO' => 'Mixto', 'SEGUIMIENTO' => 'Seguimiento o control'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('tipo_tratamiento', $treatment->tipo_tratamiento ?? 'FARMACOLOGICO') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-group form-span">
                        <label for="tratamiento-objetivo">Motivo u objetivo terapéutico *</label>
                        <textarea class="form-control" id="tratamiento-objetivo" name="objetivo" rows="3" maxlength="4000" required>{{ old('objetivo', $treatment->objetivo ?? '') }}</textarea>
                        @error('objetivo')<small class="field-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-group">
                        <label for="tratamiento-inicio">Fecha de inicio *</label>
                        <input class="form-control" id="tratamiento-inicio" name="fecha_inicio" type="date" value="{{ old('fecha_inicio', $treatment->fecha_inicio ?? now()->toDateString()) }}" required>
                    </div>
                    <div class="form-group">
                        <label for="tratamiento-termino">Fecha de término</label>
                        <input class="form-control" id="tratamiento-termino" name="fecha_termino" type="date" value="{{ old('fecha_termino', $treatment->fecha_termino ?? '') }}">
                        <small>Déjala vacía si el plan no tiene una fecha de término definida.</small>
                    </div>
                    @if ($treatment)
                        <div class="form-group">
                            <label for="estado-tratamiento">Estado *</label>
                            <select class="form-control" id="estado-tratamiento" name="estado" required>
                                @foreach (['ACTIVO', 'SUSPENDIDO', 'FINALIZADO', 'CANCELADO'] as $state)
                                    <option value="{{ $state }}" @selected(old('estado', $treatment->estado) === $state)>{{ $state }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endif
                </div>

                <section data-treatment-section="medicamentos" @if (! in_array(old('tipo_tratamiento', $treatment->tipo_tratamiento ?? 'FARMACOLOGICO'), ['FARMACOLOGICO', 'MIXTO'], true)) hidden @endif>
                    <div class="detail-heading">
                        <h3>Componentes farmacológicos</h3>
                        <button class="btn btn-outline btn-small" type="button" data-add-row="treatment-medicine-details"><i class="fa-solid fa-plus"></i> Agregar medicamento</button>
                    </div>
                    @php
                        $medicationRows = collect(old('medicamentos', $medications))->values();
                        if ($medicationRows->isEmpty()) {
                            $medicationRows = collect([[]]);
                        }
                    @endphp
                    <div id="treatment-medicine-details" class="detail-rows" data-row-name="medicamentos" data-max-rows="30" data-next-index="{{ $medicationRows->count() }}">
                        @foreach ($medicationRows as $index => $medication)
                            @php
                                $productId = data_get($medication, 'producto_id');
                                $productName = data_get($medication, 'producto', '');
                                $productOption = $productId ? (object) ['producto_id' => $productId, 'nombre' => $productName] : null;
                            @endphp
                            <div class="detail-row treatment-medicine-row">
                                <x-product-search
                                    id="treatment-medicine-product-{{ $index }}"
                                    name="medicamentos[{{ $index }}][producto_id]"
                                    :product="$productOption"
                                    search-url="{{ route('recipes.products.search') }}"
                                    search-label="Medicamento del catálogo *"
                                    search-help="Selecciona un medicamento activo de la sede."
                                    field-class="treatment-medicine-product"
                                    :show-availability="false"
                                    :show-result-details="true"
                                />
                                <div class="form-group treatment-medicine-dose">
                                    <label>Dosis por administración *</label>
                                    <input class="form-control" name="medicamentos[{{ $index }}][unidades_por_toma]" type="number" min="0.01" step="0.01" value="{{ data_get($medication, 'unidades_por_toma', '') }}" data-treatment-required required>
                                    <small>En unidad base del catálogo.</small>
                                </div>
                                <div class="form-group treatment-medicine-route">
                                    <label>Vía de administración *</label>
                                    <select class="form-control" name="medicamentos[{{ $index }}][via_administracion]" data-treatment-administration-route data-treatment-required required>
                                        <option value="">Selecciona vía</option>
                                        @foreach ($administrationRoutes as $value => $label)
                                            <option value="{{ $value }}" @selected(old('medicamentos.'.$index.'.via_administracion', data_get($medication, 'via_administracion', '')) === $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                    @error('medicamentos.'.$index.'.via_administracion')<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <div class="form-group treatment-medicine-frequency">
                                    <label>Frecuencia *</label>
                                    <input class="form-control" name="medicamentos[{{ $index }}][frecuencia]" maxlength="100" value="{{ data_get($medication, 'frecuencia', '') }}" placeholder="Cada 24 horas" data-treatment-required required>
                                </div>
                                <div class="form-group treatment-medicine-start">
                                    <label>Inicio del componente</label>
                                    <input class="form-control" name="medicamentos[{{ $index }}][fecha_inicio]" type="date" value="{{ data_get($medication, 'fecha_inicio', '') }}">
                                </div>
                                <div class="form-group treatment-medicine-end">
                                    <label>Término del componente</label>
                                    <input class="form-control" name="medicamentos[{{ $index }}][fecha_termino]" type="date" value="{{ data_get($medication, 'fecha_termino', '') }}">
                                </div>
                                <div class="form-group detail-instructions treatment-medicine-instructions">
                                    <label>Indicaciones particulares</label>
                                    <input class="form-control" name="medicamentos[{{ $index }}][indicaciones]" maxlength="1000" value="{{ data_get($medication, 'indicaciones', '') }}">
                                </div>
                                <button class="icon-btn detail-remove" type="button" aria-label="Eliminar medicamento" @disabled($medicationRows->count() === 1)><i class="fa-solid fa-trash"></i></button>
                            </div>
                        @endforeach
                    </div>
                    <p class="muted">El plan documenta un régimen terapéutico; por sí solo no autoriza la dispensación.</p>
                    @error('medicamentos')<small class="field-error">{{ $message }}</small>@enderror
                </section>

                <template id="treatment-medicine-detail-template">
                    <div class="detail-row treatment-medicine-row">
                        <x-product-search
                            id="treatment-medicine-product-template"
                            field-key="producto_id"
                            field-class="treatment-medicine-product"
                            search-url="{{ route('recipes.products.search') }}"
                            search-label="Medicamento del catálogo *"
                            search-help="Selecciona un medicamento activo de la sede."
                            :show-availability="false"
                            :show-result-details="true"
                        />
                        <div class="form-group treatment-medicine-dose"><label>Dosis por administración *</label><input class="form-control" data-name="unidades_por_toma" type="number" min="0.01" step="0.01" data-treatment-required required><small>En unidad base del catálogo.</small></div>
                        <div class="form-group treatment-medicine-route"><label>Vía de administración *</label><select class="form-control" data-name="via_administracion" data-treatment-administration-route data-treatment-required required><option value="">Selecciona vía</option>@foreach ($administrationRoutes as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select></div>
                        <div class="form-group treatment-medicine-frequency"><label>Frecuencia *</label><input class="form-control" data-name="frecuencia" maxlength="100" placeholder="Cada 24 horas" data-treatment-required required></div>
                        <div class="form-group treatment-medicine-start"><label>Inicio del componente</label><input class="form-control" data-name="fecha_inicio" type="date"></div>
                        <div class="form-group treatment-medicine-end"><label>Término del componente</label><input class="form-control" data-name="fecha_termino" type="date"></div>
                        <div class="form-group detail-instructions treatment-medicine-instructions"><label>Indicaciones particulares</label><input class="form-control" data-name="indicaciones" maxlength="1000"></div>
                        <button class="icon-btn detail-remove" type="button" aria-label="Eliminar medicamento"><i class="fa-solid fa-trash"></i></button>
                    </div>
                </template>

                <section data-treatment-section="indicaciones" @if (! in_array(old('tipo_tratamiento', $treatment->tipo_tratamiento ?? 'FARMACOLOGICO'), ['NO_FARMACOLOGICO', 'MIXTO'], true)) hidden @endif>
                    <div class="detail-heading">
                        <h3>Indicaciones no farmacológicas</h3>
                        <button class="btn btn-outline btn-small" type="button" data-add-row="treatment-indication-details"><i class="fa-solid fa-plus"></i> Agregar indicación</button>
                    </div>
                    @php
                        $indicationRows = collect(old('indicaciones', $indications))->values();
                        if ($indicationRows->isEmpty()) {
                            $indicationRows = collect([[]]);
                        }
                    @endphp
                    <div id="treatment-indication-details" class="detail-rows" data-row-name="indicaciones" data-next-index="{{ $indicationRows->count() }}">
                        @foreach ($indicationRows as $index => $indication)
                            <div class="detail-row treatment-indication-row">
                                <div class="form-group form-span"><label>Indicación *</label><textarea class="form-control" name="indicaciones[{{ $index }}][indicacion]" rows="2" maxlength="2000" data-treatment-indication-required>{{ data_get($indication, 'indicacion', '') }}</textarea></div>
                                <button class="icon-btn detail-remove" type="button" aria-label="Eliminar indicación" @disabled($indicationRows->count() === 1)><i class="fa-solid fa-trash"></i></button>
                            </div>
                        @endforeach
                    </div>
                    @error('indicaciones')<small class="field-error">{{ $message }}</small>@enderror
                </section>
                <template id="treatment-indication-detail-template">
                    <div class="detail-row treatment-indication-row">
                        <div class="form-group form-span"><label>Indicación *</label><textarea class="form-control" data-name="indicacion" rows="2" maxlength="2000" data-treatment-indication-required></textarea></div>
                        <button class="icon-btn detail-remove" type="button" aria-label="Eliminar indicación"><i class="fa-solid fa-trash"></i></button>
                    </div>
                </template>

                <section class="card card-subtle">
                    <div class="card-header"><h3 class="card-title">Seguimiento y observaciones</h3></div>
                    <div class="card-body">
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="frecuencia-seguimiento">Frecuencia de seguimiento</label>
                                <input class="form-control" id="frecuencia-seguimiento" name="frecuencia_seguimiento" value="{{ old('frecuencia_seguimiento', $treatment->frecuencia_seguimiento ?? '') }}" maxlength="120" placeholder="Según planificación profesional">
                            </div>
                            <div class="form-group">
                                <label for="proximo-control">Próximo control</label>
                                <input class="form-control" id="proximo-control" name="proximo_control" type="date" value="{{ old('proximo_control', $treatment->proximo_control ?? '') }}">
                            </div>
                            <div class="form-group form-span">
                                <label for="observaciones-tratamiento">Observaciones</label>
                                <textarea class="form-control" id="observaciones-tratamiento" name="observaciones" rows="3" maxlength="4000">{{ old('observaciones', $treatment->observaciones ?? '') }}</textarea>
                            </div>
                        </div>
                    </div>
                </section>

                @if ($treatment && $followups->isNotEmpty())
                    <section class="card card-subtle">
                        <div class="card-header"><h3 class="card-title">Historial de seguimiento</h3></div>
                        <div class="stack-list">
                            @foreach ($followups as $followup)
                                <article class="notice notice-info">
                                    <strong>{{ \Illuminate\Support\Carbon::parse($followup->created_at)->format('d/m/Y H:i') }} · {{ $followup->responsable }}</strong>
                                    @if ($followup->frecuencia)<p>Frecuencia: {{ $followup->frecuencia }}</p>@endif
                                    @if ($followup->proximo_control)<p>Próximo control: {{ \Illuminate\Support\Carbon::parse($followup->proximo_control)->format('d/m/Y') }}</p>@endif
                                    @if ($followup->observaciones)<p>{{ $followup->observaciones }}</p>@endif
                                </article>
                            @endforeach
                        </div>
                    </section>
                @endif

                <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> {{ $treatment ? 'Guardar cambios del plan de tratamiento' : 'Registrar plan de tratamiento' }}</button>
            </form>
        </div>
    </section>
@endsection
