{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Cola de atención médica" description="Solo muestra episodios con evaluación inicial completada y habilitados para consulta médica.">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('patients.followups.index') }}">Seguimientos y controles</a>
            @if ($canViewQueue)
                <a class="btn btn-outline" href="{{ route('patients.queue.index') }}">Cola de evaluación inicial</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (session('status'))<div class="notice notice-info" role="status">{{ session('status') }}</div>@endif
    @if ($errors->has('ingreso'))<div class="notice notice-warning" role="alert">{{ $errors->first('ingreso') }}</div>@endif

    @if (! $partialListingId || $partialListingId === 'patients.consultations.queue.disponibles_page')
    <section class="card" aria-labelledby="medical-available-title">
        <div class="card-header">
            <div><h2 class="card-title" id="medical-available-title">Disponibles para atención</h2><p class="muted">Episodios evaluados que ningún médico ha tomado todavía.</p></div>
            <span class="badge badge-info">{{ $available->total() }} disponibles</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Prioridad</th><th>Paciente</th><th>Episodio</th><th>Motivo y evaluación</th><th>Ingreso / espera</th><th>Acción</th></tr></thead>
                <tbody>
                    @forelse ($available as $episode)
                        <tr>
                            <td><span class="badge {{ $episode->prioridad_atencion === 'INMEDIATA' ? 'badge-danger' : ($episode->prioridad_atencion === 'PRIORITARIA' ? 'badge-warning' : 'badge-info') }}">{{ $episode->prioridad_atencion ? str_replace('_', ' ', $episode->prioridad_atencion) : 'Sin prioridad' }}</span></td>
                            <td><strong>{{ $episode->paciente_nombre }}</strong><br><small>RUT {{ $episode->paciente_rut }}</small></td>
                            <td>{{ $episode->numero_ingreso ?: 'Ingreso #'.$episode->ingreso_id }}<br><small>Evaluación inicial completada</small></td>
                            <td>{{ \Illuminate\Support\Str::limit($episode->motivo_consulta, 90) }}<br><small>{{ \Illuminate\Support\Str::limit($episode->resultado_evaluacion, 100) }}</small></td>
                            <td>{{ \Illuminate\Support\Carbon::parse($episode->fecha_hora_ingreso)->format('d/m/Y H:i') }}<br><small>{{ \Illuminate\Support\Carbon::parse($episode->fecha_hora_ingreso)->diffForHumans() }}</small></td>
                            <td>
                                @if ($episode->select_url)
                                    <form action="{{ $episode->select_url }}" method="post">@csrf<button class="btn btn-primary btn-small" type="submit">Tomar atención</button></form>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><div class="empty-panel"><h3>No hay episodios disponibles</h3><p>Los ingresos aparecerán aquí al completar su evaluación inicial.</p></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body"><x-record-pagination :paginator="$available" /></div>
    </section>
    @endif

    @if (! $partialListingId || $partialListingId === 'patients.consultations.queue.asignados_page')
    <section class="card" aria-labelledby="medical-assigned-title">
        <div class="card-header">
            <div><h2 class="card-title" id="medical-assigned-title">Asignados a mí</h2><p class="muted">Episodios que tomaste y cuya consulta aún no has iniciado.</p></div>
            <span class="badge badge-warning">{{ $assignedToMe->total() }} asignados</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Prioridad</th><th>Paciente</th><th>Episodio</th><th>Motivo</th><th>Asignación</th><th>Acción</th></tr></thead>
                <tbody>
                    @forelse ($assignedToMe as $episode)
                        <tr>
                            <td>{{ $episode->prioridad_atencion ? str_replace('_', ' ', $episode->prioridad_atencion) : 'Sin prioridad' }}</td>
                            <td><strong>{{ $episode->paciente_nombre }}</strong><br><small>RUT {{ $episode->paciente_rut }}</small></td>
                            <td>{{ $episode->numero_ingreso ?: 'Ingreso #'.$episode->ingreso_id }}</td>
                            <td>{{ \Illuminate\Support\Str::limit($episode->motivo_consulta, 100) }}</td>
                            <td>{{ $episode->fecha_asignacion ? \Illuminate\Support\Carbon::parse($episode->fecha_asignacion)->format('d/m/Y H:i') : '—' }}</td>
                            <td>
                                @if ($episode->start_url)
                                    <form action="{{ $episode->start_url }}" method="post">@csrf<button class="btn btn-primary btn-small" type="submit">Iniciar consulta</button></form>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6"><div class="empty-panel"><h3>No tienes episodios asignados</h3><p>Al tomar uno disponible, aparecerá aquí antes de iniciar la consulta.</p></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body"><x-record-pagination :paginator="$assignedToMe" /></div>
    </section>
    @endif

    @if (! $partialListingId || $partialListingId === 'patients.consultations.queue.en_consulta_page')
    <section class="card" aria-labelledby="medical-progress-title">
        <div class="card-header">
            <div><h2 class="card-title" id="medical-progress-title">En consulta</h2><p class="muted">La acción para abrir la consulta solo está disponible para el médico asignado.</p></div>
            <span class="badge badge-warning">{{ $inProgress->total() }} en consulta</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Paciente</th><th>Episodio</th><th>Profesional asignado</th><th>Inicio</th><th>Acción</th></tr></thead>
                <tbody>
                    @forelse ($inProgress as $episode)
                        <tr>
                            <td><strong>{{ $episode->paciente_nombre }}</strong><br><small>RUT {{ $episode->paciente_rut }}</small></td>
                            <td>{{ $episode->numero_ingreso ?: 'Ingreso #'.$episode->ingreso_id }}<br><small>{{ \Illuminate\Support\Str::limit($episode->motivo_consulta, 90) }}</small></td>
                            <td>{{ $episode->atendedor_nombre ?: 'Profesional asignado' }}</td>
                            <td>{{ $episode->fecha_hora_inicio ? \Illuminate\Support\Carbon::parse($episode->fecha_hora_inicio)->format('d/m/Y H:i') : '—' }}</td>
                            <td>@if ($episode->consultation_url)<a class="btn btn-primary btn-small" href="{{ $episode->consultation_url }}">Abrir consulta</a>@else<span class="muted">Asignada a otro usuario</span>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><div class="empty-panel"><h3>No hay consultas iniciadas</h3><p>Las consultas iniciadas aparecerán aquí.</p></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body"><x-record-pagination :paginator="$inProgress" /></div>
    </section>
    @endif
@endsection
