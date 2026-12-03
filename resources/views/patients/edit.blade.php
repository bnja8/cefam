@extends('layouts.app')
@section('content')
    <x-page-header title="Editar paciente" description="Actualiza los datos y el estado de la ficha del paciente." />
    <section class="card">
        <div class="card-body">
            <form action="{{ app(\App\Services\Records\RecordAccessService::class)->signedRoute('patients.update', 'pacientes', $patient->public_id, ['patientPublicId' => $patient->public_id]) }}" method="post" class="form-grid">
                @csrf
                @method('put')
                <div class="form-group"><label for="rut">RUT *</label><input class="form-control" id="rut" name="rut" value="{{ old('rut', $patient->rut) }}" required maxlength="12" readonly data-rut-input aria-describedby="rut-error"><small id="rut-error" class="field-error" data-rut-error aria-live="polite"></small></div>
                <div class="form-group"><label for="nombre">Nombre *</label><input class="form-control" id="nombre" name="nombre" value="{{ old('nombre', $patient->nombre) }}" required maxlength="50"></div>
                <div class="form-group"><label for="apellidoPaterno">Apellido paterno *</label><input class="form-control" id="apellidoPaterno" name="apellidoPaterno" value="{{ old('apellidoPaterno', $patient->apellidoPaterno) }}" required maxlength="50"></div>
                <div class="form-group"><label for="apellidoMaterno">Apellido materno *</label><input class="form-control" id="apellidoMaterno" name="apellidoMaterno" value="{{ old('apellidoMaterno', $patient->apellidoMaterno) }}" required maxlength="50"></div>
                <div class="form-group"><label for="fecha_nacimiento">Fecha de nacimiento</label><input class="form-control" id="fecha_nacimiento" name="fecha_nacimiento" type="date" min="{{ \App\Rules\PatientBirthDate::MINIMUM_DATE }}" max="{{ now()->toDateString() }}" value="{{ old('fecha_nacimiento', $patient->fecha_nacimiento) }}">@error('fecha_nacimiento')<small class="field-error">{{ $message }}</small>@enderror</div>
                <x-phone-input id="telefono" :value="$patient->telefono" />
                <div class="form-group"><label for="email">Correo electrónico</label><input class="form-control" id="email" type="email" name="email" value="{{ old('email', $patient->email) }}" maxlength="254" autocomplete="email">@if ($patient->email)<small class="muted">{{ $patient->email_verified_at ? 'Correo confirmado' : 'Pendiente de confirmación' }}</small>@endif @error('email')<small class="field-error">{{ $message }}</small>@enderror</div>
                <label class="check-label form-span"><input type="hidden" name="email_consent" value="0"><input type="checkbox" name="email_consent" value="1" @checked(old('email_consent', $patient->email_consent_at !== null))> Autorizo recibir por correo comunicaciones relacionadas con tratamientos, recetas y dispensaciones.</label>
                <div class="form-group"><label for="sexo_registral">Sexo registral</label><select class="form-control" id="sexo_registral" name="sexo_registral"><option value="">Sin informar</option>@foreach ($sexOptions as $value => $label)<option value="{{ $value }}" @selected(old('sexo_registral', $patient->sexo_registral) === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="prevision">Previsión de salud</label><select class="form-control" id="prevision" name="prevision"><option value="">Sin informar</option>@foreach ($insuranceOptions as $value => $label)<option value="{{ $value }}" @selected(old('prevision', $patient->prevision) === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="direccion">Dirección</label><input class="form-control" id="direccion" name="direccion" value="{{ old('direccion', $patient->direccion) }}" maxlength="180" autocomplete="street-address"></div>
                <div class="form-group"><label for="comuna">Comuna</label><select class="form-control" id="comuna" name="comuna"><option value="">Selecciona una comuna</option>@foreach ($communeSuggestions as $commune)<option value="{{ $commune }}" @selected(old('comuna', $patient->comuna) === $commune)>{{ $commune }}</option>@endforeach</select></div>
                <label class="check-label"><input type="checkbox" name="activo" value="1" @checked(old('activo', $patient->activo))> Paciente activo</label>
                <div class="form-actions"><button class="btn btn-primary" type="submit">Guardar cambios</button><a class="btn btn-outline" href="{{ app(\App\Services\Records\RecordAccessService::class)->signedRoute('patients.file', 'fichas', $patient->ficha_public_id, ['fichaPublicId' => $patient->ficha_public_id]) }}">Cancelar</a></div>
            </form>
        </div>
    </section>
@endsection
