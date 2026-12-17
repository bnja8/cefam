{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@props([
    'id',
    'name' => 'paciente_rut',
    'label' => 'Paciente',
    'selectedPatient' => null,
    'selectedRutOnly' => false,
    'required' => false,
    'valueId' => null,
    'optionsUrl' => null,
    'storeUrl' => null,
    'prescriptionStoreUrl' => null,
    'selectUrlField' => null,
    'placeholder' => 'Buscar por nombre o RUT',
    'helpText' => 'Escribe al menos dos letras del nombre o los primeros seis dígitos del RUT y selecciona un resultado.',
])

@php
    $valueId ??= $id.'-value';
    $helpId = $id.'-help';
    $resultsId = $id.'-results';
    $selectedRut = old($name, $selectedPatient->rut ?? '');
    $selectedLabel = $selectedPatient
        ? ($selectedRutOnly ? $selectedPatient->rut : $selectedPatient->nombre_completo.' · '.$selectedPatient->rut)
        : old($name, '');
@endphp

<div {{ $attributes->merge(['class' => 'form-group patient-picker']) }}>
    <label for="{{ $id }}">{{ $label }}@if ($required) *@endif</label>
    <div class="patient-picker-control">
        <input
            class="form-control"
            id="{{ $id }}"
            type="search"
            role="combobox"
            aria-autocomplete="list"
            aria-expanded="false"
            aria-controls="{{ $resultsId }}"
            aria-describedby="{{ $helpId }}"
            autocomplete="off"
            placeholder="{{ $placeholder }}"
            value="{{ $selectedLabel }}"
            data-patient-search-url="{{ route('patients.api.search') }}"
            data-patient-value-target="{{ $valueId }}"
            data-patient-selected-rut-only="{{ $selectedRutOnly ? 'true' : 'false' }}"
            data-rut-search-input
            @if ($selectUrlField) data-patient-select-url-field="{{ $selectUrlField }}" @endif
            @if ($required) required @endif
        >
        <input
            id="{{ $valueId }}"
            name="{{ $name }}"
            type="hidden"
            value="{{ $selectedRut }}"
            @if ($optionsUrl) data-dispensation-options-url="{{ $optionsUrl }}" @endif
            @if ($storeUrl) data-dispensation-store-url="{{ $storeUrl }}" @endif
            @if ($prescriptionStoreUrl) data-prescription-store-url="{{ $prescriptionStoreUrl }}" @endif
        >
        <div class="search-results patient-search-results" id="{{ $resultsId }}" role="listbox" aria-label="Pacientes encontrados" hidden></div>
    </div>
    <small id="{{ $helpId }}" aria-live="polite">{{ $helpText }}</small>
</div>
