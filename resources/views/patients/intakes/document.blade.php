{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.print-document')
@section('title', 'Ingreso '.$intake->numero_ingreso)
@section('content')
    <article class="prescription-print-sheet intake-print-sheet">
        <header class="prescription-print-header">
            <div class="prescription-print-brand">
                <span class="prescription-print-brand-mark" aria-hidden="true"><img src="{{ asset('icono.jpg') }}" alt=""></span>
                <div><span>Farmacia asistencial</span><strong>{{ $intake->sede_nombre }}</strong></div>
            </div>
            <div class="prescription-print-title">
                <span>Documento clínico</span>
                <h1>Ingreso de paciente</h1>
            </div>
            <div class="prescription-print-folio">
                <span>Folio</span>
                <strong>{{ $intake->numero_ingreso ?: 'Ingreso #'.$intake->ingreso_id }}</strong>
            </div>
        </header>

        <section class="prescription-print-facts" aria-label="Datos del ingreso y del paciente">
            <div class="prescription-print-fact prescription-print-fact--wide"><span>Paciente</span><strong>{{ $patient->nombre_completo }}</strong></div>
            <div class="prescription-print-fact"><span>RUT</span><strong>{{ $patient->rut }}</strong></div>
            <div class="prescription-print-fact"><span>Fecha de nacimiento</span><strong>{{ $patient->fecha_nacimiento ? \Illuminate\Support\Carbon::parse($patient->fecha_nacimiento)->format('d/m/Y') : '—' }}</strong></div>
            <div class="prescription-print-fact"><span>Fecha de ingreso</span><strong>{{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('d/m/Y H:i') }}</strong></div>
            <div class="prescription-print-fact"><span>Tipo de atención</span><strong>{{ str_replace('_', ' ', $intake->tipo_atencion) }}</strong></div>
            <div class="prescription-print-fact"><span>Estado</span><strong>{{ str_replace('_', ' ', $intake->estado) }}</strong></div>
            <div class="prescription-print-fact"><span>Sede</span><strong>{{ $intake->sede_nombre }}</strong></div>
            <div class="prescription-print-fact"><span>Atención preferente</span><strong>{{ str_replace('_', ' ', $intake->atencion_preferente_estado ?: 'POR_VERIFICAR') }}</strong></div>
        </section>

        @if ($followUpSource)
            <section class="intake-print-section" aria-labelledby="intake-print-followup-source-title">
                <div class="prescription-print-section-heading"><h2 id="intake-print-followup-source-title">Seguimiento de origen</h2></div>
                <p><strong>Ingreso anterior:</strong> {{ $followUpSource->numero_ingreso ?: 'No disponible' }}</p>
                @if ($followUpSource->fecha_hora_inicio)<p><strong>Consulta anterior:</strong> {{ \Illuminate\Support\Carbon::parse($followUpSource->fecha_hora_inicio)->format('d/m/Y H:i') }}</p>@endif
                @if ($followUpSource->fecha_seguimiento)<p><strong>Fecha de control programada:</strong> {{ \Illuminate\Support\Carbon::parse($followUpSource->fecha_seguimiento)->format('d/m/Y') }}</p>@endif
                @if ($followUpSource->diagnostico)<p><strong>Diagnóstico anterior:</strong> {{ $followUpSource->diagnostico }}</p>@endif
                @if ($followUpSource->plan)<p><strong>Plan anterior:</strong> {{ $followUpSource->plan }}</p>@endif
            </section>
        @endif

        <section class="intake-print-section" aria-labelledby="intake-print-details-title">
            <div class="prescription-print-section-heading"><h2 id="intake-print-details-title">Datos del ingreso</h2></div>
            <div class="intake-print-grid">
                <div class="intake-print-field"><span>Motivo</span><p>{{ $intake->motivo_consulta ?: 'Sin registro' }}</p></div>
                <div class="intake-print-field"><span>Síntomas principales</span><p>{{ $intake->sintomas_principales ?: 'Sin registro' }}</p></div>
                <div class="intake-print-field"><span>Inicio de síntomas</span><p>{{ $intake->inicio_sintomas ?: 'Sin registro' }}</p></div>
                <div class="intake-print-field"><span>¿Llega con acompañante?</span><p>{{ $intake->acompanante ? 'Sí' : 'No' }}</p></div>
                @if ($intake->responsable_nombre)
                    <div class="intake-print-field"><span>Responsable o acompañante</span><p>{{ $intake->responsable_nombre }}{{ $intake->responsable_parentesco ? ' · '.$intake->responsable_parentesco : '' }}</p></div>
                @endif
            </div>
        </section>

        <section class="intake-print-section" aria-labelledby="intake-print-evaluations-title">
            <div class="prescription-print-section-heading">
                <h2 id="intake-print-evaluations-title">Evaluaciones y reevaluaciones</h2>
                <span>{{ $evaluations->count() }} {{ $evaluations->count() === 1 ? 'registro' : 'registros' }}</span>
            </div>
            @forelse ($evaluations as $evaluation)
                <article class="intake-print-event">
                    <header>
                        <strong>{{ $evaluation->fecha_hora_evaluacion ? \Illuminate\Support\Carbon::parse($evaluation->fecha_hora_evaluacion)->format('d/m/Y H:i') : 'Fecha sin registro' }}</strong>
                        <span>{{ $evaluation->evaluacion_registrada_por }}</span>
                    </header>
                    <p class="intake-print-state">
                        {{ $evaluation->estado_conciencia ? 'Conciencia: '.str_replace('_', ' ', $evaluation->estado_conciencia).'. ' : '' }}
                        {{ $evaluation->estado_movilidad ? 'Movilidad: '.str_replace('_', ' ', $evaluation->estado_movilidad).'. ' : '' }}
                        {{ $evaluation->estado_respiratorio ? 'Respiración: '.str_replace('_', ' ', $evaluation->estado_respiratorio).'. ' : '' }}
                        {{ $evaluation->estado_general ? 'Estado general: '.str_replace('_', ' ', $evaluation->estado_general).'.' : '' }}
                    </p>
                    <dl class="intake-print-vitals">
                        <div><dt>Presión arterial</dt><dd>{{ $evaluation->presion_sistolica ?? '—' }}/{{ $evaluation->presion_diastolica ?? '—' }} mmHg</dd></div>
                        <div><dt>Frecuencia cardíaca</dt><dd>{{ $evaluation->frecuencia_cardiaca ?? '—' }} lpm</dd></div>
                        <div><dt>Frecuencia respiratoria</dt><dd>{{ $evaluation->frecuencia_respiratoria ?? '—' }} rpm</dd></div>
                        <div><dt>Temperatura</dt><dd>{{ $evaluation->temperatura_celsius ?? '—' }} °C</dd></div>
                        <div><dt>SpO₂</dt><dd>{{ $evaluation->saturacion_oxigeno ?? '—' }}%</dd></div>
                        <div><dt>Glicemia</dt><dd>{{ $evaluation->glicemia_capilar ?? '—' }} mg/dL</dd></div>
                    </dl>
                    <p>Dolor: {{ is_null($evaluation->dolor) ? 'Sin registrar' : ($evaluation->dolor ? 'Sí'.($evaluation->intensidad_dolor !== null ? ' ('.$evaluation->intensidad_dolor.'/10)' : '') : 'No') }}
                        · Sangrado: {{ is_null($evaluation->sangrado) ? 'Sin registrar' : ($evaluation->sangrado ? 'Sí' : 'No') }}</p>
                    @if ($evaluation->observaciones)<p><strong>Observaciones:</strong> {{ $evaluation->observaciones }}</p>@endif
                    <p><strong>Resultado:</strong> {{ $evaluation->resultado_evaluacion ?: 'Sin resultado registrado' }}</p>
                    <p><strong>Prioridad:</strong> {{ $evaluation->prioridad_atencion ? str_replace('_', ' ', $evaluation->prioridad_atencion) : 'Sin clasificar' }}</p>
                    <p><strong>Derivación:</strong> {{ $evaluation->derivacion_externa ? 'Sí · '.($evaluation->establecimiento_derivacion ?: 'establecimiento sin especificar') : 'No' }}
                        @if ($evaluation->observaciones_clinicas) · {{ $evaluation->observaciones_clinicas }}@endif
                    </p>
                </article>
            @empty
                <p class="muted">Este ingreso no tiene evaluaciones registradas.</p>
            @endforelse
        </section>

        <section class="intake-print-section" aria-labelledby="intake-print-consultations-title">
            <div class="prescription-print-section-heading">
                <h2 id="intake-print-consultations-title">Consultas médicas</h2>
                <span>{{ $consultations->count() }} {{ $consultations->count() === 1 ? 'registro' : 'registros' }}</span>
            </div>
            @forelse ($consultations as $consultation)
                <article class="intake-print-event">
                    <header>
                        <strong>{{ $consultation->fecha_hora_inicio ? \Illuminate\Support\Carbon::parse($consultation->fecha_hora_inicio)->format('d/m/Y H:i') : 'Pendiente de inicio' }}</strong>
                        <span>{{ $consultation->profesional_nombre ?: 'Sin profesional asociado' }} · {{ $consultation->estado === 'FINALIZADA' ? str_replace('_', ' ', $consultation->resultado) : ($consultation->estado === 'ASIGNADA' ? 'Asignada, pendiente de inicio' : 'En consulta') }}</span>
                    </header>
                    @if ($consultation->operador_nombre)<p><strong>Registró la atención:</strong> {{ $consultation->operador_nombre }}</p>@endif
                    <div class="intake-print-grid">
                        @foreach ([
                            'Anamnesis' => $consultation->anamnesis,
                            'Examen físico' => $consultation->examen_fisico,
                            'Diagnóstico' => $consultation->diagnostico,
                            'Plan' => $consultation->plan,
                        ] as $label => $value)
                            @if ($value)<div class="intake-print-field"><span>{{ $label }}</span><p>{{ $value }}</p></div>@endif
                        @endforeach
                    </div>
                    @if ($consultation->fecha_seguimiento)<p><strong>Seguimiento programado:</strong> {{ \Illuminate\Support\Carbon::parse($consultation->fecha_seguimiento)->format('d/m/Y') }}</p>@endif
                </article>
            @empty
                <p class="muted">Este ingreso no tiene consultas médicas registradas.</p>
            @endforelse
        </section>

        <footer class="intake-print-audit">
            <span>Registró {{ $intake->registrado_por }}</span>
            @if ($intake->atendido_por)
                <span>Atendió {{ $intake->atendido_por }}@if ($intake->inicio_atencion_en) desde {{ \Illuminate\Support\Carbon::parse($intake->inicio_atencion_en)->format('d/m/Y H:i') }}@endif</span>
            @endif
        </footer>
    </article>
@endsection
