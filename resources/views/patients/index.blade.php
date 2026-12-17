{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="$screen === 'create' ? 'Registrar paciente' : 'Gestión de Pacientes'" description="Registro de beneficiarios CESFAM y programas inscritos">
        <x-slot:actions>
            @if ($screen === 'list' && $canCreatePatient)
                <a class="btn btn-primary" href="{{ route('patients.create') }}"><i class="fa-solid fa-user-plus"></i> Registrar paciente</a>
            @endif
            @if ($screen === 'list' && $canViewQueue)
                <a class="btn btn-outline" href="{{ route('patients.queue.index') }}"><i class="fa-solid fa-list-ol" aria-hidden="true"></i> Cola de evaluación inicial</a>
            @endif
            @if ($screen === 'list')
                @can('view-medical-queue')
                    <a class="btn btn-outline" href="{{ route('patients.consultations.queue') }}"><i class="fa-solid fa-user-doctor" aria-hidden="true"></i> Cola de atención médica</a>
                @endcan
                @if ($canViewFollowUps)
                    <a class="btn btn-outline" href="{{ route('patients.followups.index') }}"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i> Seguimientos y controles</a>
                @endif
            @endif
        </x-slot:actions>
    </x-page-header>

    @if ($screen === 'list')
    <section class="card" id="pacientes-registrados">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-hospital-user text-primary"></i> Pacientes registrados</h2>
        </div>
        <form action="{{ route('patients.pagination.search') }}" method="post" class="patient-filter-grid" data-live-search>
            @csrf
            <div class="form-group">
                <label for="buscar-paciente">Paciente</label>
                <input class="form-control" id="buscar-paciente" name="buscar" data-live-rut-search value="{{ request('buscar') }}" placeholder="RUT (desde 6 dígitos) o nombre">
            </div>
            @if ($canViewPrograms)
                <div class="form-group">
                    <label for="programa-paciente">Programa activo</label>
                    <select class="form-control" id="programa-paciente" name="programa_id">
                        <option value="">Todos los programas activos</option>
                        @foreach ($activePrograms as $program)
                            <option value="{{ $program->programa_id }}" @selected((string) request('programa_id') === (string) $program->programa_id)>{{ $program->nombre }}</option>
                        @endforeach
                    </select>
                </div>
            @endif
            <div class="form-group">
                <label for="estado-paciente">Estado del paciente</label>
                <select class="form-control" id="estado-paciente" name="estado">
                    <option value="todos" @selected(request('estado', 'todos') === 'todos')>Todos</option>
                    <option value="activo" @selected(request('estado') === 'activo')>Activo</option>
                    <option value="inactivo" @selected(request('estado') === 'inactivo')>Inactivo</option>
                </select>
            </div>
            @if ($canViewPrograms)
                <div class="form-group">
                    <label for="programa-estado-paciente">Afiliación vigente</label>
                    <select class="form-control" id="programa-estado-paciente" name="programa_estado">
                        <option value="todos" @selected(request('programa_estado', 'todos') === 'todos')>Todos</option>
                        <option value="con_programa" @selected(request('programa_estado') === 'con_programa')>Con programa activo</option>
                        <option value="sin_programa" @selected(request('programa_estado') === 'sin_programa')>Sin programa activo</option>
                    </select>
                </div>
            @endif
            <div class="patient-filter-actions">
                <button class="btn btn-primary" type="submit"><i class="fa-solid fa-filter"></i> Filtrar</button>
                <a class="btn btn-outline" href="{{ route('patients.index') }}">Limpiar</a>
            </div>
        </form>
        <div class="person-card-grid searchable-cards">
            @forelse ($patients as $patient)
                <x-person-card
                    :name="$patient->nombre_completo"
                    :subtitle="'RUT '.$patient->rut"
                >
                    <x-slot:details>
                        <div class="person-card-meta-row">
                            <i class="fa-solid fa-cake-candles" aria-hidden="true"></i>
                            <span>Edad <strong>{{ \App\Rules\PatientBirthDate::ageLabel($patient->fecha_nacimiento, '—') }}</strong></span>
                        </div>
                        @if ($canViewPrograms)
                            <div class="person-card-programs">
                                @forelse ($patient->programas as $program)
                                    <span class="badge badge-info">{{ $program->nombre }}</span>
                                @empty
                                    <span class="muted">Sin programa activo</span>
                                @endforelse
                            </div>
                        @endif
                        @if ($canViewAuthorizedPeople)
                            <div class="person-card-authorized-people">
                                <strong class="person-card-authorized-heading">Personas autorizadas</strong>
                                @forelse ($patient->personas_autorizadas as $authorizedPerson)
                                    <div class="person-card-authorized-person">
                                        <span class="person-card-authorized-person-copy">
                                            <strong>{{ $authorizedPerson->nombre_completo }}</strong>
                                            <small>RUT {{ $authorizedPerson->rut }} · {{ $authorizedPerson->vinculo }}</small>
                                        </span>
                                        <span class="badge {{ $authorizedPerson->activo ? 'badge-success' : 'badge-danger' }}">{{ $authorizedPerson->activo ? 'Activo' : 'Inactivo' }}</span>
                                    </div>
                                @empty
                                    <span class="muted">Sin personas autorizadas</span>
                                @endforelse
                            </div>
                        @endif
                    </x-slot:details>
                    <x-slot:actions>
                        @if ($patient->file_url)
                            <a class="btn btn-outline btn-small" href="{{ $patient->file_url }}">Ficha de Paciente</a>
                        @else
                            <span class="person-card-unavailable">Ficha no disponible</span>
                        @endif
                        @if ($patient->activo && $patient->intake_url)
                            <a class="btn btn-outline btn-small" href="{{ $patient->intake_url }}"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Registrar ingreso</a>
                        @endif
                    </x-slot:actions>
                </x-person-card>
            @empty
                <div class="empty-panel" role="status">
                    <span class="empty-icon"><i class="fa-regular fa-folder-open"></i></span>
                    <h2>No se encontraron pacientes</h2>
                    <p>Prueba con otros términos de búsqueda o filtros.</p>
                </div>
            @endforelse
        </div>
        <x-record-pagination :paginator="$patients" />
    </section>
    @endif

    @if ($screen === 'create' && $canCreatePatient)
    <section class="card" id="nuevo-paciente">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-user-plus text-primary"></i> Registrar paciente</h2></div>
        <div class="card-body">
            <form action="{{ route('patients.store') }}" method="post" class="form-grid" data-person-lookup data-person-lookup-url="{{ route('people.lookup') }}" data-person-type="pacientes">
                @csrf
                <div class="form-span"><h3>A. Identificación del paciente</h3><p class="muted">Busca por RUT. Si el paciente ya existe, sus datos se mostrarán bloqueados y podrás abrir su ficha o registrar un nuevo ingreso. La edad se calcula desde su fecha de nacimiento.</p></div>
                <div class="form-group"><label for="rut">RUT *</label><input class="form-control" id="rut" name="rut" value="{{ old('rut') }}" required maxlength="12" placeholder="12.345.678-9" data-rut-input data-person-rut aria-describedby="rut-error"><small id="rut-error" class="field-error" data-rut-error aria-live="polite"></small><small data-person-lookup-status aria-live="polite"></small><div class="form-actions" data-person-existing-actions hidden><a class="btn btn-outline btn-small" data-person-file-link hidden>Ver ficha del paciente</a><a class="btn btn-primary btn-small" data-person-intake-link hidden>Registrar ingreso</a></div></div>
                <div class="form-group"><label for="nombre">Nombre *</label><input class="form-control" id="nombre" name="nombre" value="{{ old('nombre') }}" required maxlength="50" data-patient-identity-field data-person-identity-field data-person-field="nombre"></div>
                <div class="form-group"><label for="apellidoPaterno">Apellido paterno *</label><input class="form-control" id="apellidoPaterno" name="apellidoPaterno" value="{{ old('apellidoPaterno') }}" required maxlength="50" data-patient-identity-field data-person-identity-field data-person-field="apellidoPaterno"></div>
                <div class="form-group"><label for="apellidoMaterno">Apellido materno</label><input class="form-control" id="apellidoMaterno" name="apellidoMaterno" value="{{ old('apellidoMaterno') }}" maxlength="50" data-patient-identity-field data-person-identity-field data-person-field="apellidoMaterno"></div>
                <div class="form-group"><label for="fecha_nacimiento">Fecha de nacimiento *</label><input class="form-control" id="fecha_nacimiento" name="fecha_nacimiento" type="date" min="{{ \App\Rules\PatientBirthDate::MINIMUM_DATE }}" max="{{ now()->toDateString() }}" value="{{ old('fecha_nacimiento') }}" required data-patient-identity-field data-person-identity-field data-person-field="fecha_nacimiento">@error('fecha_nacimiento')<small class="field-error">{{ $message }}</small>@enderror</div>
                <x-phone-input id="telefono" :identity-field="true" />
                <div class="form-group"><label for="email">Correo electrónico</label><input class="form-control" id="email" type="email" name="email" value="{{ old('email') }}" maxlength="254" autocomplete="email" data-patient-identity-field data-person-field="email">@error('email')<small class="field-error">{{ $message }}</small>@enderror</div>
                <label class="check-label form-span"><input type="hidden" name="email_consent" value="0"><input type="checkbox" name="email_consent" value="1" @checked(old('email_consent')) data-patient-identity-field data-person-field="email_consent"> Autorizo recibir por correo comunicaciones relacionadas con tratamientos, recetas y dispensaciones.</label>
                <div class="form-group"><label for="sexo_registral">Sexo registral</label><select class="form-control" id="sexo_registral" name="sexo_registral" data-patient-identity-field data-person-field="sexo_registral"><option value="">Sin informar</option>@foreach ($sexOptions as $value => $label)<option value="{{ $value }}" @selected(old('sexo_registral') === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="prevision">Previsión de salud</label><select class="form-control" id="prevision" name="prevision" data-patient-identity-field data-person-field="prevision"><option value="">Sin informar</option>@foreach ($insuranceOptions as $value => $label)<option value="{{ $value }}" @selected(old('prevision') === $value)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-group"><label for="direccion">Dirección</label><input class="form-control" id="direccion" name="direccion" value="{{ old('direccion') }}" maxlength="180" autocomplete="street-address" data-patient-identity-field data-person-field="direccion"></div>
                <div class="form-group"><label for="comuna">Comuna</label><select class="form-control" id="comuna" name="comuna" data-patient-identity-field data-person-field="comuna"><option value="">Selecciona una comuna</option>@foreach ($communeSuggestions as $commune)<option value="{{ $commune }}" @selected(old('comuna') === $commune)>{{ $commune }}</option>@endforeach</select></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Guardar paciente</button></div>
            </form>
        </div>
    </section>
    @endif
@endsection
