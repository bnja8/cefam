{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Registrar sede" description="Ingresa la información del nuevo establecimiento.">
        <x-slot:actions><a class="btn btn-outline" href="{{ route('sedes.index') }}"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Volver a sedes</a></x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-hospital text-primary" aria-hidden="true"></i> Datos de la sede</h2></div>
        <div class="card-body">
            <form
                action="{{ route('sedes.store') }}"
                method="post"
                class="form-grid"
                data-site-form
                data-person-lookup
                data-person-lookup-url="{{ route('people.lookup') }}"
                data-person-type="usuarios"
                data-person-create-site
                data-person-lookup-on-load
            >
                @csrf
                <div class="form-group">
                    <label for="sede-nombre">Nombre *</label>
                    <input class="form-control" id="sede-nombre" name="nombre" value="{{ old('nombre') }}" maxlength="120" required>
                    @error('nombre')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label for="sede-region">Región *</label>
                    <select class="form-control" id="sede-region" name="region_id" data-region-select required>
                        <option value="">Selecciona una región</option>
                        @foreach ($regiones as $region)
                            <option value="{{ $region->region_id }}" data-cities-url="{{ route('facilities.cities', $region->region_id) }}" @selected(old('region_id') == $region->region_id)>{{ $region->nombre }}</option>
                        @endforeach
                    </select>
                    @error('region_id')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label for="sede-ciudad">Ciudad *</label>
                    <select class="form-control" id="sede-ciudad" name="ciudad_id" data-city-select data-initial-city="{{ old('ciudad_id') }}" required disabled>
                        <option value="">Primero selecciona una región</option>
                    </select>
                    <small class="field-error" data-city-error role="alert"></small>
                    @error('ciudad_id')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group">
                    <label for="sede-calle">Calle y número *</label>
                    <input class="form-control" id="sede-calle" name="calle" value="{{ old('calle') }}" maxlength="180" required>
                    @error('calle')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <fieldset class="form-span product-section">
                    <legend>Cuenta Administrador de sede</legend>
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="admin-sede-rut">RUT *</label>
                            <input class="form-control" id="admin-sede-rut" name="rut" value="{{ old('rut') }}" maxlength="12" placeholder="12.345.678-9" required data-rut-input data-person-rut aria-describedby="admin-sede-rut-error">
                            <small id="admin-sede-rut-error" class="field-error" data-rut-error aria-live="polite"></small>
                            <small data-person-lookup-status aria-live="polite"></small>
                            @error('rut')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        <div class="form-group">
                            <label for="admin-sede-nombre">Nombre *</label>
                            <input class="form-control" id="admin-sede-nombre" name="nombre_administrador" value="{{ old('nombre_administrador') }}" maxlength="50" required data-person-identity-field data-person-field="nombre">
                            @error('nombre_administrador')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        <div class="form-group">
                            <label for="admin-sede-apellido-paterno">Apellido paterno *</label>
                            <input class="form-control" id="admin-sede-apellido-paterno" name="apellido_paterno_administrador" value="{{ old('apellido_paterno_administrador') }}" maxlength="50" required data-person-identity-field data-person-field="apellidoPaterno">
                            @error('apellido_paterno_administrador')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        <div class="form-group">
                            <label for="admin-sede-apellido-materno">Apellido materno *</label>
                            <input class="form-control" id="admin-sede-apellido-materno" name="apellido_materno_administrador" value="{{ old('apellido_materno_administrador') }}" maxlength="50" required data-person-identity-field data-person-field="apellidoMaterno">
                            @error('apellido_materno_administrador')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        <div class="form-group">
                            <label for="admin-sede-fecha-nacimiento">Fecha de nacimiento *</label>
                            <input class="form-control" id="admin-sede-fecha-nacimiento" name="fecha_nacimiento_administrador" type="date" min="{{ \App\Rules\PatientBirthDate::MINIMUM_DATE }}" max="{{ now()->toDateString() }}" value="{{ old('fecha_nacimiento_administrador') }}" required data-person-identity-field data-person-field="fecha_nacimiento">
                            @error('fecha_nacimiento_administrador')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        <x-phone-input id="admin-sede-telefono" :identity-field="true" />
                        <div class="form-group">
                            <label for="admin-sede-password">Contraseña temporal * (mínimo 12 caracteres)</label>
                            <input class="form-control" id="admin-sede-password" type="password" name="password_administrador" minlength="12" required autocomplete="new-password" data-person-password-field>
                            @error('password_administrador')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                    </div>
                </fieldset>
                <p class="form-span site-role-note">Al crear la sede se crean los perfiles iniciales de Administrador de sede, Químico Farmacéutico, Técnico Farmacéutico, TENS, Bodeguero y Médico. Después podrás agregar roles personalizados con permisos acordes a las necesidades de la sede.</p>
                <div class="form-actions">
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Crear sede y administrador</button>
                </div>
            </form>
        </div>
    </section>

@endsection
