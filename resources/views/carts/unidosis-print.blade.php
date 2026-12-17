{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    @if ($printSettings['configured'])
        <style>
            @page {
                size: {{ number_format($printSettings['width_mm'], 2, '.', '') }}mm {{ number_format($printSettings['height_mm'], 2, '.', '') }}mm;
                margin: 0;
            }

            body.print-delivery-label .dispensed-label-sheet {
                --label-width: {{ number_format($printSettings['width_mm'], 2, '.', '') }}mm;
                --label-height: {{ number_format($printSettings['height_mm'], 2, '.', '') }}mm;
                --label-margin: {{ number_format($printSettings['margin_mm'], 2, '.', '') }}mm;
                --label-font-family: {{ $printSettings['font_family'] }};
                --label-minimum-font-size: {{ number_format($printSettings['minimum_font_size_pt'], 2, '.', '') }}pt;
            }
        </style>
    @else
        <style>
            @media print {
                body.print-delivery-label .dispensed-label-sheet { display: none !important; }
                body.print-delivery-label .label-config-warning { display: block !important; }
            }
        </style>
    @endif

    <x-page-header title="Etiquetas de preparación Unidosis" description="Una etiqueta por medicamento y lote preparado">
        <x-slot:actions>
            @if ($printSettings['configured'])
                <button class="btn btn-primary label-page-action" type="button" data-page-print>
                    <i class="fa-solid fa-print" aria-hidden="true"></i> Imprimir etiquetas
                </button>
            @endif
            <button class="btn btn-outline label-page-action" type="button" data-window-close>Cerrar</button>
        </x-slot:actions>
    </x-page-header>

    @unless ($printSettings['configured'])
        <div class="notice notice-warning label-config-warning" role="status">
            <i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i>
            <span>Configura LABEL_WIDTH_MM y LABEL_HEIGHT_MM con las dimensiones reales del rollo antes de imprimir.</span>
        </div>
    @else
        @if ($printSettings['provisional'])
            <div class="notice notice-warning label-preview-warning">
                <i class="fa-solid fa-ruler-combined" aria-hidden="true"></i>
                <span>Medida provisional para vista previa: {{ number_format($printSettings['width_mm'], 2, ',', '.') }} × {{ number_format($printSettings['height_mm'], 2, ',', '.') }} mm. Reemplázala en LABEL_WIDTH_MM y LABEL_HEIGHT_MM cuando conozcas el área real.</span>
            </div>
        @endif
        <p class="label-page-instructions" data-label-print-ready="true">
            {{ $printSettings['provisional'] ? 'Vista previa provisional' : 'Vista previa' }} ·
            {{ number_format($printSettings['width_mm'], 2, ',', '.') }} × {{ number_format($printSettings['height_mm'], 2, ',', '.') }} mm ·
            {{ $labels->count() }} etiqueta(s) · 1 copia por etiqueta.
        </p>
    @endunless

    <section class="dispensed-label-sheet" aria-label="Vista previa de etiquetas Unidosis">
        @foreach ($labels as $label)
            <article class="dispensed-label">
                <header class="dispensed-label-header">
                    <div class="dispensed-label-brand">
                        <strong>{{ mb_strtoupper($preparation->sede) }} · FARMACIA ASISTENCIAL</strong>
                        <small>UNI-{{ $preparation->preparacion_id }} · {{ \Illuminate\Support\Carbon::parse($preparation->fecha_preparacion)->format('d/m/Y') }}</small>
                    </div>
                    <span class="dispensed-label-lot">LOTE {{ $label->numero_lote }}</span>
                </header>
                <section class="dispensed-label-patient">
                    <span>PACIENTE</span>
                    <strong>{{ $preparation->paciente }}</strong>
                    <small>RUT: {{ \App\Support\People\Rut::formatearRut($preparation->paciente_rut) }}</small>
                </section>
                <section class="dispensed-label-medication">
                    <span>MEDICAMENTO PREPARADO</span>
                    <h2>{{ $label->medicamento }}</h2>
                    <div class="dispensed-label-facts">
                        <div><strong>Cantidad:</strong> {{ \App\Support\Formatting\NumberFormat::format($label->cantidad) }} {{ $label->unidad_base_codigo ?: 'unid.' }}</div>
                        <div><strong>Horario:</strong> {{ $label->horario ?: 'Según indicación' }}</div>
                        <div><strong>Tratamiento:</strong> {{ $preparation->tratamiento ?: 'No disponible' }}</div>
                        <div><strong>Vence lote:</strong> {{ \Illuminate\Support\Carbon::parse($label->fecha_vencimiento)->format('d/m/Y') }}</div>
                    </div>
                </section>
                <p class="dispensed-label-instructions">
                    <strong>Período:</strong> {{ $preparation->periodo }} ·
                    Preparado por {{ $preparation->preparador }}
                </p>
                <footer class="dispensed-label-footer">
                    <span>Identificador: <strong>{{ $label->identificador }}</strong></span>
                    <strong>Mantener fuera del alcance de los niños</strong>
                </footer>
            </article>
        @endforeach
    </section>
@endsection
