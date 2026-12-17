{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header
        :title="$treatment->nombre"
        description="Detalle del plan de tratamiento."
    >
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('treatments.index') }}">Volver a planes</a>
        </x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header"><h2 class="card-title">Identificación del tratamiento</h2></div>
        <div class="card-body">
            <dl class="form-grid">
                <div class="form-group"><dt>Paciente</dt><dd>{{ $treatment->paciente }} · {{ $treatment->paciente_rut }}</dd></div>
                <div class="form-group"><dt>Tipo</dt><dd>{{ $treatmentTypes[$treatment->tipo_tratamiento] ?? $treatment->tipo_tratamiento }}</dd></div>
                <div class="form-group"><dt>Estado</dt><dd><span class="badge {{ $treatment->estado === 'ACTIVO' ? 'badge-success' : 'badge-info' }}">{{ $treatment->estado }}</span></dd></div>
                <div class="form-group"><dt>Responsable</dt><dd>{{ $treatment->responsable ?: 'No informado' }}</dd></div>
                <div class="form-group"><dt>Fecha de inicio</dt><dd>{{ \Illuminate\Support\Carbon::parse($treatment->fecha_inicio)->format('d/m/Y') }}</dd></div>
                <div class="form-group"><dt>Fecha de término</dt><dd>{{ $treatment->fecha_termino ? \Illuminate\Support\Carbon::parse($treatment->fecha_termino)->format('d/m/Y') : 'Sin fecha de término' }}</dd></div>
                @if ($originTreatment)
                    <div class="form-group"><dt>Tratamiento asociado</dt><dd>{{ $originTreatment }}</dd></div>
                @endif
                <div class="form-group form-span"><dt>Motivo u objetivo terapéutico</dt><dd>{{ $treatment->objetivo }}</dd></div>
            </dl>
        </div>
    </section>

    @if ($medications->isNotEmpty())
        <section class="card">
            <div class="card-header"><h2 class="card-title">Componentes farmacológicos</h2></div>
            <div class="table-responsive">
                <table class="data-table">
                    <thead><tr><th>MEDICAMENTO</th><th>DOSIS</th><th>VÍA</th><th>FRECUENCIA</th><th>INICIO</th><th>TÉRMINO</th><th>INDICACIONES</th></tr></thead>
                    <tbody>
                        @foreach ($medications as $medication)
                            <tr>
                                <td>{{ $medication->producto }}</td>
                                <td>{{ $medication->unidades_por_toma }} {{ $medication->unidad_base_codigo }}</td>
                                <td>{{ $administrationRoutes[$medication->via_administracion] ?? $medication->via_administracion }}</td>
                                <td>{{ $medication->frecuencia }}</td>
                                <td>{{ $medication->fecha_inicio ? \Illuminate\Support\Carbon::parse($medication->fecha_inicio)->format('d/m/Y') : '—' }}</td>
                                <td>{{ $medication->fecha_termino ? \Illuminate\Support\Carbon::parse($medication->fecha_termino)->format('d/m/Y') : '—' }}</td>
                                <td>{{ $medication->indicaciones ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @if ($indications->isNotEmpty())
        <section class="card">
            <div class="card-header"><h2 class="card-title">Indicaciones no farmacológicas</h2></div>
            <div class="card-body">
                <ul>
                    @foreach ($indications as $indication)
                        <li>{{ $indication->indicacion }}</li>
                    @endforeach
                </ul>
            </div>
        </section>
    @endif

    <section class="card card-subtle">
        <div class="card-header"><h2 class="card-title">Seguimiento y observaciones</h2></div>
        <div class="card-body">
            <dl class="form-grid">
                <div class="form-group"><dt>Frecuencia de seguimiento</dt><dd>{{ $treatment->frecuencia_seguimiento ?: 'No informada' }}</dd></div>
                <div class="form-group"><dt>Próximo control</dt><dd>{{ $treatment->proximo_control ? \Illuminate\Support\Carbon::parse($treatment->proximo_control)->format('d/m/Y') : 'No informado' }}</dd></div>
                <div class="form-group form-span"><dt>Observaciones</dt><dd>{{ $treatment->observaciones ?: 'Sin observaciones' }}</dd></div>
            </dl>
        </div>
    </section>

    @if ($followups->isNotEmpty())
        <section class="card card-subtle">
            <div class="card-header"><h2 class="card-title">Historial de seguimiento</h2></div>
            <div class="card-body stack-list">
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
@endsection
