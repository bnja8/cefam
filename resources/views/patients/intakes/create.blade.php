{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header :title="'Nuevo ingreso de '.$patient->nombre.' '.$patient->apellidoPaterno" description="Los datos personales provienen de la ficha existente; este formulario agrega una atención al historial.">
        <x-slot:actions><a class="btn btn-outline" href="{{ $fileUrl }}">Volver a la ficha</a></x-slot:actions>
    </x-page-header>

    <form action="{{ $storeUrl }}" method="post" class="stack-form patient-intake-form">
        @csrf
        <section class="card patient-intake-section" aria-labelledby="intake-identification-title">
            <div class="card-header"><h2 class="card-title" id="intake-identification-title">A. Identificación del paciente</h2><span class="badge badge-info">Ficha existente · solo lectura</span></div>
            <div class="card-body form-grid patient-locked-fields">
                <div class="form-group"><label>RUT</label><input class="form-control" value="{{ $patient->rut }}" disabled></div>
                <div class="form-group"><label>Nombres y apellidos</label><input class="form-control" value="{{ \App\Support\People\PersonName::format($patient) }}" disabled></div>
                <div class="form-group"><label>Fecha de nacimiento</label><input class="form-control" value="{{ $patient->fecha_nacimiento ? \Illuminate\Support\Carbon::parse($patient->fecha_nacimiento)->format('d/m/Y') : 'Sin informar' }}" disabled></div>
                <div class="form-group"><label>Edad</label><input class="form-control" value="{{ \App\Rules\PatientBirthDate::ageLabel($patient->fecha_nacimiento) }}" disabled></div>
                <div class="form-group"><label>Sexo registral</label><input class="form-control" value="{{ $patient->sexo_registral ?: 'Sin informar' }}" disabled></div>
                <div class="form-group"><label>Dirección</label><input class="form-control" value="{{ $patient->direccion ?: 'Sin informar' }}" disabled></div>
                <div class="form-group"><label>Comuna</label><input class="form-control" value="{{ $patient->comuna ?: 'Sin informar' }}" disabled></div>
                <div class="form-group"><label>Teléfono</label><input class="form-control" value="{{ $patient->telefono ?: 'Sin informar' }}" disabled></div>
                <div class="form-group"><label>Previsión</label><input class="form-control" value="{{ $patient->prevision ?: 'Sin informar' }}" disabled></div>
                <p class="muted form-span">Para corregir estos datos usa la edición de la ficha. Este ingreso no los reemplaza.</p>
            </div>
        </section>

        <section class="card patient-intake-section" aria-labelledby="intake-reason-title">
            <div class="card-header"><h2 class="card-title" id="intake-reason-title">B. Motivo de ingreso</h2></div>
            <div class="card-body form-grid">
                <div class="form-group"><label for="tipo_atencion">Tipo de atención *</label><select class="form-control" id="tipo_atencion" name="tipo_atencion" required><option value="">Selecciona el tipo de atención</option>@foreach ($attentionTypes as $value => $label)<option value="{{ $value }}" @selected(old('tipo_atencion') === $value)>{{ $label }}</option>@endforeach</select>@error('tipo_atencion')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group"><label for="inicio_sintomas">Inicio de síntomas</label><input class="form-control" type="text" id="inicio_sintomas" name="inicio_sintomas" value="{{ old('inicio_sintomas') }}" placeholder="DD/MM" maxlength="5" aria-describedby="inicio-sintomas-ayuda"><small class="muted" id="inicio-sintomas-ayuda">Ingresa día y mes; el año se completa automáticamente.</small>@error('inicio_sintomas')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group form-span"><label for="motivo_consulta">Motivo de consulta *</label><textarea class="form-control" id="motivo_consulta" name="motivo_consulta" rows="3" maxlength="3000" required>{{ old('motivo_consulta') }}</textarea>@error('motivo_consulta')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group form-span"><label for="sintomas_principales">Síntomas principales</label><textarea class="form-control" id="sintomas_principales" name="sintomas_principales" rows="3" maxlength="3000">{{ old('sintomas_principales') }}</textarea></div>
                <div class="form-group"><label for="acompanante">¿Llega con acompañante?</label><select class="form-control" id="acompanante" name="acompanante" required><option value="0" @selected(old('acompanante', '0') === '0')>No</option><option value="1" @selected(old('acompanante') === '1')>Sí</option></select></div>
                <fieldset class="form-span product-section">
                    <legend>Atención preferente</legend>
                    <p class="muted">La preferencia no se acredita automáticamente. Por verificar permite continuar y revisar sin retrasar una atención urgente.</p>
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="atencion-preferente-estado">Estado de atención preferente *</label>
                            <select class="form-control" id="atencion-preferente-estado" name="atencion_preferente_estado" required>
                                <option value="POR_VERIFICAR" @selected(old('atencion_preferente_estado', 'POR_VERIFICAR') === 'POR_VERIFICAR')>Por verificar</option>
                                <option value="ACREDITADA" @selected(old('atencion_preferente_estado') === 'ACREDITADA')>Acreditada</option>
                                <option value="NO_APLICA" @selected(old('atencion_preferente_estado') === 'NO_APLICA')>No aplica</option>
                            </select>
                        </div>
                        <div class="form-group" data-attention-preference-fields @if (old('atencion_preferente_estado') !== 'ACREDITADA') hidden @endif>
                            <label for="atencion-preferente-tipo">Tipo de preferencia acreditada *</label>
                            <input class="form-control" id="atencion-preferente-tipo" name="atencion_preferente_tipo" maxlength="80" value="{{ old('atencion_preferente_tipo') }}" @if (old('atencion_preferente_estado') !== 'ACREDITADA') disabled @endif>
                        </div>
                        <div class="form-group form-span" data-attention-preference-fields @if (old('atencion_preferente_estado') !== 'ACREDITADA') hidden @endif>
                            <label for="atencion-preferente-fundamento">Fundamento verificable *</label>
                            <textarea class="form-control" id="atencion-preferente-fundamento" name="atencion_preferente_fundamento" rows="2" maxlength="3000" @if (old('atencion_preferente_estado') !== 'ACREDITADA') disabled @endif>{{ old('atencion_preferente_fundamento') }}</textarea>
                        </div>
                    </div>
                    @error('atencion_preferente_estado')<small class="field-error">{{ $message }}</small>@enderror
                    @error('atencion_preferente_tipo')<small class="field-error">{{ $message }}</small>@enderror
                    @error('atencion_preferente_fundamento')<small class="field-error">{{ $message }}</small>@enderror
                </fieldset>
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
                                <select class="form-control" id="{{ $question['answer'] }}" name="{{ $question['answer'] }}" data-detail-toggle required>
                                    <option value="">Selecciona Sí o No</option>
                                    <option value="1" @selected($answer === '1')>Sí</option>
                                    <option value="0" @selected($answer === '0')>No</option>
                                </select>
                                @error($question['answer'])<small class="field-error">{{ $message }}</small>@enderror
                            </div>
                            <div class="form-group form-span" data-detail-for="{{ $question['answer'] }}" @if ($answer !== '1') hidden @endif>
                                <label for="{{ $question['field'] }}">{{ $question['detail_label'] }}</label>
                                <textarea class="form-control" id="{{ $question['field'] }}" name="{{ $question['field'] }}" rows="2" maxlength="5000" data-detail-field data-detail-required @if ($answer !== '1') disabled @endif>{{ old($question['field'], $question['detail']) }}</textarea>
                                @error($question['field'])<small class="field-error">{{ $message }}</small>@enderror
                            </div>
                        @endforeach
                    </div>
                @elseif ($canViewClinical)
                    <p class="muted">Antecedentes consultados; tu rol no puede modificarlos en este ingreso.</p>
                    <div class="patient-clinical-summary">
                        @foreach ($backgroundQuestions as $question)
                            @php($answer = data_get($background, $question['answer']))
                            <p><strong>{{ $question['question'] }}</strong> {{ is_null($answer) ? 'Sin registrar' : ((bool) $answer ? 'Sí' : 'No') }}@if ($answer && filled(data_get($background, $question['field'])))<br>{{ $question['detail_label'] }}: {{ data_get($background, $question['field']) }}@endif</p>
                        @endforeach
                    </div>
                @else
                    <p class="notice notice-info">Los antecedentes de salud están restringidos a los roles autorizados para consultar información clínica.</p>
                @endif
            </div>
        </section>

        <div class="form-actions patient-intake-submit">
            <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Registrar ingreso</button>
        </div>
    </form>
@endsection
