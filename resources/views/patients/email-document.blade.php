{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow,noarchive">
    <title>{{ $documentType }} | Farmacia Asistencial</title>
    @unless (app()->environment('testing'))
        @vite(['resources/css/app.css'])
    @endunless
</head>
<body>
    <main class="container" style="max-width:900px;margin:2rem auto;padding:1rem">
        <x-page-header :title="$documentType" description="Documento confidencial de atención. El enlace vence a las 72 horas." />
        <section class="card">
            <div class="card-body">
                <p><strong>Paciente:</strong> {{ trim($patient->nombre.' '.$patient->apellidoPaterno.' '.$patient->apellidoMaterno) }}</p>
                @if (isset($record->numero_receta))
                    <p><strong>Folio:</strong> {{ $record->numero_receta }}</p>
                    <p><strong>Profesional:</strong> {{ trim(($record->profesional_nombre ?? '').' '.($record->profesional_apellido_paterno ?? '').' '.($record->profesional_apellido_materno ?? '')) }}</p>
                    <p><strong>Vigencia:</strong> {{ $record->fecha_emision }} — {{ $record->fecha_vencimiento }}</p>
                @elseif (isset($record->numero_orden))
                    <p><strong>Comprobante:</strong> {{ $record->numero_orden }}</p>
                    <p><strong>Fecha de dispensación:</strong> {{ $record->fecha_hora }}</p>
                @elseif (isset($record->nombre))
                    <p><strong>Plan:</strong> {{ $record->nombre }}</p>
                    <p><strong>Objetivo:</strong> {{ $record->objetivo }}</p>
                    <p><strong>Vigencia:</strong> {{ $record->fecha_inicio }}{{ $record->fecha_termino ? ' — '.$record->fecha_termino : '' }}</p>
                    @if ($record->proximo_control)
                        <p><strong>Próximo control:</strong> {{ $record->proximo_control }}</p>
                    @endif
                @endif

                @if ($medications->isNotEmpty())
                    <h2>Medicamentos</h2>
                    <ul>
                        @foreach ($medications as $medication)
                            <li>
                                <strong>{{ $medication->producto ?? $medication->producto_nombre_snapshot ?? 'Medicamento' }}</strong>
                                @if ($medication->dosis ?? null) · {{ $medication->dosis }} @endif
                                @if ($medication->unidades_por_toma ?? null) · {{ $medication->unidades_por_toma }} por toma @endif
                                @if ($medication->frecuencia ?? null) · {{ $medication->frecuencia }} @endif
                                @if ($medication->duracion_dias ?? null) · {{ $medication->duracion_dias }} días @endif
                                @if ($medication->via_administracion ?? null) · {{ $medication->via_administracion }} @endif
                                @if ($medication->indicaciones ?? null)<br>{{ $medication->indicaciones }}@endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($indications->isNotEmpty())
                    <h2>Indicaciones</h2>
                    <ul>@foreach ($indications as $indication)<li>{{ is_string($indication) ? $indication : ($indication->indicacion ?? '') }}</li>@endforeach</ul>
                @endif

                @if (isset($record->observaciones) && $record->observaciones)
                    <h2>Observaciones</h2>
                    <p>{{ $record->observaciones }}</p>
                @endif
            </div>
        </section>
        <p class="muted">Si no reconoces este correo o ya no autorizas comunicaciones electrónicas, contacta a tu CESFAM.</p>
    </main>
</body>
</html>
