{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="'Agregar edificio · '.$sede->nombre" description="Ingresa la información del nuevo edificio.">
        <x-slot:actions><a class="btn btn-outline" href="{{ $backUrl }}"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Volver a edificios</a></x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-building text-primary" aria-hidden="true"></i> Datos del edificio</h2></div>
        <div class="card-body">
            <form action="{{ $storeUrl }}" method="post" class="form-grid">
                @csrf
                <div class="form-group">
                    <label for="edificio-nombre">Nombre del edificio *</label>
                    <input class="form-control" id="edificio-nombre" name="nombre" value="{{ old('nombre') }}" maxlength="100" required>
                    @error('nombre')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label for="edificio-descripcion">Descripción</label>
                    <input class="form-control" id="edificio-descripcion" name="descripcion" value="{{ old('descripcion') }}" maxlength="255">
                    @error('descripcion')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Agregar edificio</button>
                </div>
            </form>
        </div>
    </section>
@endsection
