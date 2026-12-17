{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Cola de evaluación inicial" :description="'TENS / Enfermería · '.$sede->nombre">
        <x-slot:actions>
            @can('view-medical-queue')
                <a class="btn btn-outline" href="{{ route('patients.consultations.queue') }}">Cola de atención médica</a>
            @endcan
            @if ($canViewFollowUps)
                <a class="btn btn-outline" href="{{ route('patients.followups.index') }}">Seguimientos y controles</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (session('status'))<div class="notice notice-info" role="status">{{ session('status') }}</div>@endif
    @if (! $partialListingId)
    <section class="card" aria-label="Resumen de la cola">
        <div class="card-body">
            <strong>{{ $waiting->total() }}</strong> pendientes
            <span class="muted"> · </span>
            <strong>{{ $completedToday }}</strong> completadas hoy
        </div>
    </section>
    @endif

    @if (! $partialListingId || $partialListingId === 'patients.queue.index.pendientes_page')
    <section class="card" aria-labelledby="waiting-patients-title">
        <div class="card-header">
            <div><h2 class="card-title" id="waiting-patients-title">Pendientes de evaluación</h2><p class="muted">Los episodios sin clasificación se identifican como «Sin clasificar» y permanecen disponibles al inicio de la cola.</p></div>
            <span class="badge badge-info">{{ $waiting->total() }} pendientes</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Prioridad / estado</th><th>Paciente</th><th>Episodio</th><th>Motivo</th><th>Ingreso / espera</th><th>Acción</th></tr></thead>
                <tbody>
                    @forelse ($waiting as $intake)
                        <tr>
                            <td><span class="badge {{ $intake->prioridad_atencion === 'INMEDIATA' ? 'badge-danger' : ($intake->prioridad_atencion === 'PRIORITARIA' ? 'badge-warning' : 'badge-info') }}">{{ $intake->prioridad_label }}</span></td>
                            <td><strong>{{ $intake->paciente_nombre }}</strong><br><small>RUT {{ $intake->paciente_rut }}</small>@if (($intake->atencion_preferente_estado ?? null) === 'ACREDITADA')<br><span class="badge badge-warning">Atención preferente acreditada</span>@elseif (($intake->atencion_preferente_estado ?? null) === 'POR_VERIFICAR')<br><small>Atención preferente: por verificar</small>@endif</td>
                            <td>{{ $intake->numero_ingreso ?: 'Ingreso #'.$intake->ingreso_id }}<br><small>{{ str_replace('_', ' ', $intake->tipo_atencion) }}</small></td>
                            <td>{{ \Illuminate\Support\Str::limit($intake->motivo_consulta, 110) }}@if ($intake->sintomas_principales)<br><small>{{ \Illuminate\Support\Str::limit($intake->sintomas_principales, 110) }}</small>@endif</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('d/m/Y H:i') }}<br><small>{{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->diffForHumans() }}</small></td>
                            <td>
                                @if ($intake->select_url)
                                    <form action="{{ $intake->select_url }}" method="post">@csrf<button class="btn btn-primary btn-small" type="submit">Iniciar evaluación</button></form>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><div class="empty-panel"><h3>No hay evaluaciones pendientes</h3><p>Los nuevos ingresos aparecerán aquí.</p></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body"><x-record-pagination :paginator="$waiting" /></div>
    </section>
    @endif

@endsection
