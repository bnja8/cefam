{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    @php($patient = $initialPrefill['patient'] ?? null)
    <x-page-header title="Formulario de Ingreso" description="Ingresa el RUT para buscar la ficha del paciente o registrar una nueva.">
        <x-slot:actions><a class="btn btn-outline" href="{{ route('patients.index') }}">Consultar pacientes</a></x-slot:actions>
    </x-page-header>

    <form
        action="{{ $initialPrefill['store_url'] ?? route('patients.intakes.store-new') }}"
        method="post"
        class="stack-form patient-intake-form"
        data-patient-intake-form
        data-empty-action="{{ route('patients.intakes.store-new') }}"
        data-lookup-url="{{ route('patients.intakes.lookup-rut') }}"
        data-can-create-patient="{{ $canCreatePatients ? 'true' : 'false' }}"
        data-has-old-input="{{ old('patient_public_id') ? 'true' : 'false' }}"
        data-has-old-demographics="{{ old('rut') && ! $patient ? 'true' : 'false' }}"
    >
        @csrf
        <input type="hidden" name="patient_public_id" value="{{ $patient['public_id'] ?? '' }}" data-intake-patient-public-id>

        <section class="card patient-intake-section" aria-labelledby="intake-identification-title">
            <div class="card-header">
                <h2 class="card-title" id="intake-identification-title">A. Identificación del paciente</h2>
                <span class="badge badge-info">Búsqueda por RUT</span>
            </div>
            <div class="card-body">
                @unless ($canCreatePatients)
                    <p class="muted form-span" data-intake-create-permission-note hidden>Este RUT no tiene ficha. Tu rol puede registrar ingresos, pero necesita el permiso para crear pacientes. Solicita apoyo a un administrador.</p>
                @endunless
                <div class="form-grid patient-locked-fields" data-intake-patient-fields>
                    <div class="form-group"><label for="intake-rut">RUT del paciente *</label><input class="form-control" id="intake-rut" name="rut" value="{{ old('rut', $patient['rut'] ?? '') }}" required maxlength="12" placeholder="12.345.678-9" autocomplete="off" data-rut-input data-intake-rut aria-describedby="intake-rut-error">@error('rut')<small id="intake-rut-error" class="field-error">{{ $message }}</small>@else<small id="intake-rut-error" class="field-error" data-rut-error aria-live="polite"></small>@enderror<small class="muted" role="status" data-intake-prefill-status aria-live="polite">{{ $patient ? 'Ficha encontrada. Los datos personales están bloqueados y se usarán desde el registro existente.' : (old('rut') ? 'Verificando el RUT ingresado…' : 'Ingresa el RUT completo para comprobar si ya existe una ficha.') }}</small></div>
                    <div class="form-group"><label for="intake-nombre">Nombres *</label><input class="form-control" id="intake-nombre" name="nombre" value="{{ old('nombre', $patient['nombre'] ?? '') }}" maxlength="50" required disabled data-intake-patient-field="nombre" data-intake-demographic-field>@error('nombre')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-apellido-paterno">Apellido paterno *</label><input class="form-control" id="intake-apellido-paterno" name="apellidoPaterno" value="{{ old('apellidoPaterno', $patient['apellidoPaterno'] ?? '') }}" maxlength="50" required disabled data-intake-patient-field="apellidoPaterno" data-intake-demographic-field>@error('apellidoPaterno')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-apellido-materno">Apellido materno *</label><input class="form-control" id="intake-apellido-materno" name="apellidoMaterno" value="{{ old('apellidoMaterno', $patient['apellidoMaterno'] ?? '') }}" maxlength="50" required disabled data-intake-patient-field="apellidoMaterno" data-intake-demographic-field>@error('apellidoMaterno')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-fecha-nacimiento">Fecha de nacimiento *</label><input class="form-control" id="intake-fecha-nacimiento" name="fecha_nacimiento" type="date" min="{{ \App\Rules\PatientBirthDate::MINIMUM_DATE }}" max="{{ now()->toDateString() }}" value="{{ old('fecha_nacimiento', $patient['fecha_nacimiento'] ?? '') }}" required disabled data-intake-patient-field="fecha_nacimiento" data-intake-demographic-field>@error('fecha_nacimiento')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-edad">Edad</label><input class="form-control" id="intake-edad" value="{{ $patient['edad'] ?? '' }}" placeholder="Se calcula con la fecha de nacimiento" disabled data-intake-patient-field="edad"></div>
                    <div class="form-group"><label for="intake-sexo-registral">Sexo registral</label><select class="form-control" id="intake-sexo-registral" name="sexo_registral" disabled data-intake-patient-field="sexo_registral" data-intake-demographic-field><option value="">Sin informar</option>@foreach ($sexOptions as $value => $label)<option value="{{ $value }}" @selected(old('sexo_registral', $patient['sexo_registral'] ?? '') === $value)>{{ $label }}</option>@endforeach</select>@error('sexo_registral')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-direccion">Dirección</label><input class="form-control" id="intake-direccion" name="direccion" value="{{ old('direccion', $patient['direccion'] ?? '') }}" maxlength="180" autocomplete="street-address" disabled data-intake-patient-field="direccion" data-intake-demographic-field>@error('direccion')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-comuna">Comuna</label><select class="form-control" id="intake-comuna" name="comuna" disabled data-intake-patient-field="comuna" data-intake-demographic-field><option value="">Selecciona una comuna</option>@foreach ($communeSuggestions as $commune)<option value="{{ $commune }}" @selected(old('comuna', $patient['comuna'] ?? '') === $commune)>{{ $commune }}</option>@endforeach</select>@error('comuna')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-telefono">Teléfono</label><div class="mobile-phone-input"><span aria-hidden="true">+56 9</span><input class="form-control" id="intake-telefono" name="telefono" type="text" inputmode="numeric" pattern="[0-9]{8}" maxlength="8" autocomplete="tel-national" placeholder="12345678" aria-label="Teléfono; ingresa los 8 dígitos después de +56 9" value="{{ \App\Support\People\ChileanMobilePhone::inputValue(old('telefono', $patient['telefono'] ?? '')) }}" disabled data-chilean-mobile-phone data-intake-patient-field="telefono" data-intake-demographic-field></div><small>Ingresa los 8 dígitos del número móvil.</small>@error('telefono')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="intake-prevision">Previsión de salud</label><select class="form-control" id="intake-prevision" name="prevision" disabled data-intake-patient-field="prevision" data-intake-demographic-field><option value="">Sin informar</option>@foreach ($insuranceOptions as $value => $label)<option value="{{ $value }}" @selected(old('prevision', $patient['prevision'] ?? '') === $value)>{{ $label }}</option>@endforeach</select>@error('prevision')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <fieldset class="form-span product-section" data-intake-dependent>
                        <legend>Atención preferente</legend>
                        <p class="muted">La preferencia requiere una acreditación verificable. Si falta información, conserva el estado «Por verificar» y no retrasa la atención urgente.</p>
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="atencion-preferente-estado">Estado de atención preferente *</label>
                                <select class="form-control" id="atencion-preferente-estado" name="atencion_preferente_estado" data-detail-toggle required data-intake-dependent @disabled(! $patient)>
                                    <option value="POR_VERIFICAR" @selected(old('atencion_preferente_estado', 'POR_VERIFICAR') === 'POR_VERIFICAR')>Por verificar</option>
                                    <option value="ACREDITADA" @selected(old('atencion_preferente_estado') === 'ACREDITADA')>Acreditada</option>
                                    <option value="NO_APLICA" @selected(old('atencion_preferente_estado') === 'NO_APLICA')>No aplica</option>
                                </select>
                            </div>
                            <div class="form-group" data-detail-for="atencion_preferente_estado" @if (old('atencion_preferente_estado') !== 'ACREDITADA') hidden @endif>
                                <label for="atencion-preferente-tipo">Tipo de preferencia acreditada *</label>
                                <input class="form-control" id="atencion-preferente-tipo" name="atencion_preferente_tipo" maxlength="80" value="{{ old('atencion_preferente_tipo') }}" data-detail-field data-detail-required data-intake-dependent @if (old('atencion_preferente_estado') !== 'ACREDITADA') disabled @endif>
                            </div>
                            <div class="form-group form-span" data-detail-for="atencion_preferente_estado" @if (old('atencion_preferente_estado') !== 'ACREDITADA') hidden @endif>
                                <label for="atencion-preferente-fundamento">Fundamento verificable *</label>
                                <textarea class="form-control" id="atencion-preferente-fundamento" name="atencion_preferente_fundamento" rows="2" maxlength="3000" data-detail-field data-detail-required data-intake-dependent @if (old('atencion_preferente_estado') !== 'ACREDITADA') disabled @endif>{{ old('atencion_preferente_fundamento') }}</textarea>
                            </div>
                        </div>
                        @error('atencion_preferente_estado')<small class="field-error">{{ $message }}</small>@enderror
                        @error('atencion_preferente_tipo')<small class="field-error">{{ $message }}</small>@enderror
                        @error('atencion_preferente_fundamento')<small class="field-error">{{ $message }}</small>@enderror
                    </fieldset>
                    <p class="muted form-span" data-intake-locked-help @if (! $patient) hidden @endif>Los datos de una ficha existente son de solo lectura. Para corregirlos, usa la edición de la ficha del paciente.</p>
                    @if ($canCreatePatients)
                        <p class="muted form-span" data-intake-new-patient-help hidden>RUT sin ficha: completa estos datos para crear el registro junto con el ingreso.</p>
                    @else
                        <p class="muted form-span" data-intake-new-patient-help hidden>Este RUT no tiene ficha. Solicita a un administrador el permiso para crear pacientes.</p>
                    @endif
                </div>
            </div>
        </section>

        <div data-intake-form-sections @if (! $patient) hidden @endif>
            <section class="card patient-intake-section" aria-labelledby="intake-reason-title">
                <div class="card-header"><h2 class="card-title" id="intake-reason-title">B. Motivo de ingreso</h2></div>
                <div class="card-body form-grid">
                    <div class="form-group">
                        <label for="tipo_atencion">Tipo de atención *</label>
                        <select class="form-control" id="tipo_atencion" name="tipo_atencion" required data-intake-dependent @disabled(! $patient)>
                            <option value="">Selecciona el tipo de atención</option>
                            @foreach ($attentionTypes as $value => $label)<option value="{{ $value }}" @selected(old('tipo_atencion') === $value)>{{ $label }}</option>@endforeach
                        </select>
                        @error('tipo_atencion')<small class="field-error">{{ $message }}</small>@enderror
                    </div>
                    <div class="form-group"><label for="inicio_sintomas">Inicio de síntomas</label><input class="form-control" type="text" id="inicio_sintomas" name="inicio_sintomas" value="{{ old('inicio_sintomas') }}" placeholder="DD/MM" maxlength="5" aria-describedby="inicio-sintomas-ayuda" data-intake-dependent @disabled(! $patient)><small class="muted" id="inicio-sintomas-ayuda">Ingresa día y mes; el año se completa automáticamente.</small>@error('inicio_sintomas')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group form-span"><label for="motivo_consulta">Motivo de consulta *</label><textarea class="form-control" id="motivo_consulta" name="motivo_consulta" rows="3" maxlength="3000" required data-intake-dependent @disabled(! $patient)>{{ old('motivo_consulta') }}</textarea>@error('motivo_consulta')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group form-span"><label for="sintomas_principales">Síntomas principales</label><textarea class="form-control" id="sintomas_principales" name="sintomas_principales" rows="3" maxlength="3000" data-intake-dependent @disabled(! $patient)>{{ old('sintomas_principales') }}</textarea></div>
                    <div class="form-group"><label for="acompanante">¿Llega con acompañante?</label><select class="form-control" id="acompanante" name="acompanante" required data-intake-dependent @disabled(! $patient)><option value="0" @selected(old('acompanante', '0') === '0')>No</option><option value="1" @selected(old('acompanante') === '1')>Sí</option></select></div>
                </div>
            </section>

            <section class="card patient-intake-section" aria-labelledby="intake-background-title">
                <div class="card-header"><h2 class="card-title" id="intake-background-title">C. Antecedentes de salud</h2><span class="muted">Cada guardado conserva una versión en el historial</span></div>
                <div class="card-body">
                    @if ($canManageBackgrounds)
                        <p class="muted">Responde Sí o No en cada pregunta. Al responder Sí, se abrirá un campo obligatorio para agregar el detalle. Las respuestas se conservarán en el historial de este ingreso.</p>
                        <div class="form-grid">
                            @foreach ($backgroundQuestions as $question)
                                @php($answer = old($question['answer'], $question['default']))
                                <div class="form-group">
                                    <label for="{{ $question['answer'] }}">{{ $question['question'] }}</label>
                                    <select class="form-control" id="{{ $question['answer'] }}" name="{{ $question['answer'] }}" data-detail-toggle required data-intake-dependent @disabled(! $patient)>
                                        <option value="">Selecciona Sí o No</option>
                                        <option value="1" @selected($answer === '1')>Sí</option>
                                        <option value="0" @selected($answer === '0')>No</option>
                                    </select>
                                    @error($question['answer'])<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                                <div class="form-group form-span" data-detail-for="{{ $question['answer'] }}" @if ($answer !== '1') hidden @endif>
                                    <label for="{{ $question['field'] }}">{{ $question['detail_label'] }}</label>
                                    <textarea class="form-control" id="{{ $question['field'] }}" name="{{ $question['field'] }}" rows="2" maxlength="5000" data-detail-field data-detail-required data-intake-dependent @if ($answer !== '1' || ! $patient) disabled @endif>{{ old($question['field'], $question['detail']) }}</textarea>
                                    @error($question['field'])<small class="field-error">{{ $message }}</small>@enderror
                                </div>
                            @endforeach
                        </div>
                    @elseif ($canViewClinical)
                        <p class="muted">Antecedentes consultados; tu rol no puede modificarlos en este ingreso.</p>
                        <div class="patient-clinical-summary">
                            @foreach ($backgroundQuestions as $question)
                                @php($answer = old($question['answer'], $question['default']))
                                <p>
                                    <strong>{{ $question['question'] }}</strong>
                                    <span data-intake-summary-answer="{{ $question['answer'] }}">{{ $answer === '' ? 'Sin registrar' : ($answer === '1' ? 'Sí' : 'No') }}</span>
                                    <span data-intake-summary-detail="{{ $question['answer'] }}">{{ $answer === '1' ? $question['detail'] : '' }}</span>
                                </p>
                            @endforeach
                        </div>
                    @else
                        <p class="notice notice-info">Los antecedentes de salud están restringidos a los roles autorizados para consultar información clínica.</p>
                    @endif
                </div>
            </section>

            <div class="form-actions patient-intake-submit">
                <button class="btn btn-primary" type="submit" data-intake-submit @disabled(! $patient)><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Registrar ingreso</button>
            </div>
        </div>
    </form>
@endsection
