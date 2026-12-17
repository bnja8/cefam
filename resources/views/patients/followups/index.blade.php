{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Seguimientos y controles" description="Controles programados cuya fecha se cumplió. Cada atención crea un episodio nuevo y conserva la relación con la consulta anterior.">
        <x-slot:actions>
            @if ($canViewQueue)
                <a class="btn btn-outline" href="{{ route('patients.queue.index') }}">Cola de evaluación inicial</a>
            @endif
            @can('view-medical-queue')
                <a class="btn btn-outline" href="{{ route('patients.consultations.queue') }}">Cola médica</a>
            @endcan
        </x-slot:actions>
    </x-page-header>

    @if (session('status'))<div class="notice notice-info" role="status">{{ session('status') }}</div>@endif
    <section class="card" aria-label="Resumen de seguimientos">
        <div class="card-body">
            <strong>{{ $todayCount }}</strong> controles de hoy
            <span class="muted"> · </span>
            <strong>{{ $followUps->total() }}</strong> controles pendientes
        </div>
    </section>

    <section class="card" aria-labelledby="followups-pending-title">
        <div class="card-header">
            <div><h2 class="card-title" id="followups-pending-title">Controles pendientes</h2><p class="muted">Al registrar la llegada, se crea un nuevo episodio de atención vinculado al seguimiento.</p></div>
            <span class="badge badge-info">{{ $followUps->total() }} pendientes</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Paciente</th><th>Seguimiento</th><th>Diagnóstico / plan anterior</th><th>Profesional responsable</th><th>Acción</th></tr></thead>
                <tbody>
                    @forelse ($followUps as $followUp)
                        <tr>
                            <td><strong>{{ $followUp->paciente_nombre }}</strong><br><small>RUT {{ $followUp->paciente_rut }}</small></td>
                            <td>{{ $followUp->numero_ingreso ?: 'Ingreso anterior' }}<br><small>Fecha programada {{ \Illuminate\Support\Carbon::parse($followUp->fecha_seguimiento)->format('d/m/Y') }}</small></td>
                            <td>{{ \Illuminate\Support\Str::limit($followUp->diagnostico ?: $followUp->plan, 130) }}</td>
                            <td>{{ $followUp->responsable_nombre ?: 'No informado' }}</td>
                            <td><a class="btn btn-primary btn-small" href="{{ $followUp->create_url }}">Registrar episodio de control</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5"><div class="empty-panel"><h3>No hay controles pendientes</h3><p>Los seguimientos aparecerán aquí al cumplirse su fecha.</p></div></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="card-body"><x-record-pagination :paginator="$followUps" /></div>
    </section>
@endsection
