{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Planes de tratamiento" description="Registra y consulta planes farmacológicos, no farmacológicos y de seguimiento.">
        <x-slot:actions>
            @if ($canCreate)
                <a class="btn btn-primary" href="{{ route('treatments.create') }}"><i class="fa-solid fa-plus"></i> Registrar plan</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <section class="card" id="planes-tratamiento">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-notes-medical text-primary"></i> Planes registrados</h2>
            <span class="muted">{{ number_format($treatments->total(), 0, ',', '.') }} planes</span>
        </div>
        <div class="card-body">
            <form action="{{ route('treatments.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group">
                    <label for="buscar-tratamiento">Buscar paciente o plan</label>
                    <input class="form-control" id="buscar-tratamiento" name="buscar" value="{{ $filters['buscar'] ?? '' }}" placeholder="Nombre, RUT u objetivo">
                </div>
                <div class="form-group">
                    <label for="estado-tratamiento">Estado</label>
                    <select class="form-control" id="estado-tratamiento" name="estado">
                        <option value="">Todos</option>
                        @foreach (['ACTIVO', 'SUSPENDIDO', 'FINALIZADO', 'CANCELADO'] as $state)
                            <option value="{{ $state }}" @selected(($filters['estado'] ?? '') === $state)>{{ ucfirst(mb_strtolower($state)) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button>
                    <a class="btn btn-outline" href="{{ route('treatments.index') }}">Limpiar</a>
                </div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>PACIENTE</th><th>PLAN</th><th>TIPO</th><th>VIGENCIA</th><th>ESTADO</th><th>MEDICAMENTOS</th><th>RESPONSABLE</th><th></th></tr></thead>
                <tbody>
                    @forelse ($treatments as $treatment)
                        <tr>
                            <td><strong>{{ $treatment->paciente }}</strong><small class="muted">{{ $treatment->paciente_rut }}</small></td>
                            <td><strong>{{ $treatment->nombre }}</strong><small class="muted">{{ $treatment->objetivo }}</small></td>
                            <td>{{ str_replace('_', ' ', ucfirst(mb_strtolower($treatment->tipo_tratamiento))) }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($treatment->fecha_inicio)->format('d/m/Y') }}<small class="muted">Término: {{ $treatment->fecha_termino ? \Illuminate\Support\Carbon::parse($treatment->fecha_termino)->format('d/m/Y') : 'sin fecha' }}</small></td>
                            <td><span class="badge {{ $treatment->estado === 'ACTIVO' ? 'badge-success' : 'badge-info' }}">{{ $treatment->estado }}</span></td>
                            <td>{{ $treatment->medicamentos_count }}</td>
                            <td>{{ $treatment->responsable ?: 'No informado' }}</td>
                            <td><a class="btn btn-outline btn-small" href="{{ $treatment->show_url }}">Ver</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty-state">No hay planes de tratamiento para mostrar.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-record-pagination :paginator="$treatments" />
    </section>
@endsection
