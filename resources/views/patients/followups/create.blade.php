{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Registrar episodio de control" description="Se creará un nuevo episodio. La consulta anterior permanecerá finalizada y vinculada al control.">
        <x-slot:actions><a class="btn btn-outline" href="{{ route('patients.followups.index') }}">Volver a seguimientos</a></x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header"><h2 class="card-title">Seguimiento de origen</h2></div>
        <div class="card-body">
            <p><strong>Paciente:</strong> {{ $source->paciente_nombre }} (RUT {{ $source->paciente_rut }})</p>
            <p><strong>Ingreso anterior:</strong> {{ $source->numero_ingreso ?: 'No disponible' }}</p>
            <p><strong>Fecha programada:</strong> {{ \Illuminate\Support\Carbon::parse($source->fecha_seguimiento)->format('d/m/Y') }}</p>
            @if ($source->diagnostico)<p><strong>Diagnóstico:</strong> {{ $source->diagnostico }}</p>@endif
            @if ($source->plan)<p><strong>Plan anterior:</strong> {{ $source->plan }}</p>@endif
        </div>
    </section>

    <form action="{{ $storeUrl }}" method="post" class="stack-form">
        @csrf
        <section class="card">
            <div class="card-header"><h2 class="card-title">Nuevo episodio</h2><span class="badge badge-info">Tipo: Control</span></div>
            <div class="card-body form-grid">
                <div class="form-group form-span">
                    <label for="motivo_consulta">Motivo de control *</label>
                    <textarea class="form-control" id="motivo_consulta" name="motivo_consulta" rows="3" maxlength="3000" required>{{ old('motivo_consulta', 'Control médico relacionado con el seguimiento programado') }}</textarea>
                    @error('motivo_consulta')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group form-span">
                    <label for="sintomas_principales">Síntomas principales</label>
                    <textarea class="form-control" id="sintomas_principales" name="sintomas_principales" rows="3" maxlength="3000">{{ old('sintomas_principales') }}</textarea>
                    @error('sintomas_principales')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label for="acompanante">¿Llega con acompañante?</label>
                    <select class="form-control" id="acompanante" name="acompanante" required>
                        <option value="0" @selected(old('acompanante', '0') === '0')>No</option>
                        <option value="1" @selected(old('acompanante') === '1')>Sí</option>
                    </select>
                </div>
                <div class="form-actions"><button class="btn btn-primary" type="submit">Registrar episodio de control</button></div>
            </div>
        </section>
    </form>
@endsection
