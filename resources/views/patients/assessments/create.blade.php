@extends('layouts.app')
@section('content')
    <x-page-header title="Evaluación del episodio" description="Registra una evaluación independiente; los ingresos y las evaluaciones se conservan como eventos separados.">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('patients.queue.index') }}">Volver a la bandeja</a>
        </x-slot:actions>
    </x-page-header>

    <section class="card" aria-labelledby="assessment-episode-title">
        <div class="card-header">
            <div>
                <h2 class="card-title" id="assessment-episode-title">{{ $patient->nombre_completo }}</h2>
                <p class="muted">RUT {{ $patient->rut }} · {{ $intake->numero_ingreso ?: 'Ingreso #'.$intake->ingreso_id }}</p>
            </div>
            <span class="badge badge-info">{{ str_replace('_', ' ', $intake->estado) }}</span>
        </div>
        <div class="card-body form-grid">
            <div><strong>Tipo de atención</strong><p>{{ str_replace('_', ' ', $intake->tipo_atencion) }}</p></div>
            <div><strong>Ingreso</strong><p>{{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('d/m/Y H:i') }}</p></div>
            <div class="form-span"><strong>Motivo</strong><p>{{ $intake->motivo_consulta }}</p></div>
            @if ($intake->sintomas_principales)
                <div class="form-span"><strong>Síntomas informados</strong><p>{{ $intake->sintomas_principales }}</p></div>
            @endif
        </div>
    </section>

    @if ($priorEvaluations->isNotEmpty())
        <section class="card" aria-labelledby="previous-assessments-title">
            <div class="card-header"><h2 class="card-title" id="previous-assessments-title">Evaluaciones anteriores del episodio</h2></div>
            <div class="card-body stack-form">
                @foreach ($priorEvaluations as $previous)
                    <article class="patient-background-version">
                        <header>
                            <strong>{{ $previous->fecha_hora_evaluacion ? \Illuminate\Support\Carbon::parse($previous->fecha_hora_evaluacion)->format('d/m/Y H:i') : 'Fecha sin registro' }}</strong>
                            <span>{{ $previous->evaluador_nombre }}</span>
                        </header>
                        <p>{{ $previous->resultado_evaluacion }}</p>
                        <small>Prioridad: {{ $previous->prioridad_atencion ? str_replace('_', ' ', $previous->prioridad_atencion) : 'Sin clasificar' }}</small>
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    <form action="{{ $storeUrl }}" method="post" class="stack-form">
        @csrf
        @error('ingreso')<div class="notice notice-warning" role="alert">{{ $message }}</div>@enderror
        @if ($canRecordObservations)
            <section class="card" aria-labelledby="observations-title">
                <div class="card-header"><h2 class="card-title" id="observations-title">Condición observada y signos vitales</h2><span class="muted">Registra solo lo observado o medido</span></div>
                <div class="card-body form-grid">
                    @foreach ($observationOptions as $field => $options)
                        <div class="form-group">
                            <label for="{{ $field }}">{{ match($field) {'estado_conciencia' => 'Estado de conciencia', 'estado_movilidad' => 'Estado de movilidad', 'estado_respiratorio' => 'Estado respiratorio observado', default => 'Estado general observado'} }}</label>
                            <select class="form-control" id="{{ $field }}" name="{{ $field }}">
                                <option value="">Sin registrar</option>
                                @foreach ($options as $value => $label)
                                    <option value="{{ $value }}" @selected(old($field) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error($field)<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                    @endforeach
                    <div class="form-group"><label for="dolor">Presencia de dolor</label><select class="form-control" id="dolor" name="dolor"><option value="">Sin registrar</option><option value="1" @selected(old('dolor') === '1')>Sí</option><option value="0" @selected(old('dolor') === '0')>No</option></select></div>
                    <div class="form-group"><label for="intensidad_dolor">Intensidad del dolor (0–10)</label><input class="form-control" id="intensidad_dolor" name="intensidad_dolor" type="text" inputmode="numeric" maxlength="2" pattern="(?:10|[0-9])" title="Ingresa un número entero entre 0 y 10." placeholder="0–10" data-digit-limit="2" data-numeric-max="10" value="{{ old('intensidad_dolor') }}">@error('intensidad_dolor')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="sangrado">Presencia de sangrado</label><select class="form-control" id="sangrado" name="sangrado"><option value="">Sin registrar</option><option value="1" @selected(old('sangrado') === '1')>Sí</option><option value="0" @selected(old('sangrado') === '0')>No</option></select></div>
                    <div class="form-group form-span"><label for="observaciones">Observaciones del personal</label><textarea class="form-control" id="observaciones" name="observaciones" rows="3" maxlength="3000">{{ old('observaciones') }}</textarea>@error('observaciones')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-span"><h3>Signos vitales, cuando corresponda</h3></div>
                    <div class="form-group"><label for="presion_sistolica">Presión sistólica (mmHg)</label><input class="form-control" id="presion_sistolica" name="presion_sistolica" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 40 y 300 mmHg." placeholder="40–300" data-digit-limit="3" value="{{ old('presion_sistolica') }}">@error('presion_sistolica')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="presion_diastolica">Presión diastólica (mmHg)</label><input class="form-control" id="presion_diastolica" name="presion_diastolica" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 20 y 200 mmHg." placeholder="20–200" data-digit-limit="3" value="{{ old('presion_diastolica') }}">@error('presion_diastolica')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="frecuencia_cardiaca">Frecuencia cardíaca (latidos/min)</label><input class="form-control" id="frecuencia_cardiaca" name="frecuencia_cardiaca" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 20 y 250 latidos por minuto." placeholder="20–250" data-digit-limit="3" value="{{ old('frecuencia_cardiaca') }}">@error('frecuencia_cardiaca')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="frecuencia_respiratoria">Frecuencia respiratoria (respiraciones/min)</label><input class="form-control" id="frecuencia_respiratoria" name="frecuencia_respiratoria" type="text" inputmode="numeric" maxlength="{{ $respiratoryRateDigits }}" pattern="{{ $respiratoryRateDigits === 3 ? '[0-9]{1,3}' : '[0-9]{1,2}' }}" title="Ingresa un entero entre 5 y {{ $respiratoryRateMax }} respiraciones por minuto." placeholder="5–{{ $respiratoryRateMax }}" data-digit-limit="{{ $respiratoryRateDigits }}" value="{{ old('frecuencia_respiratoria') }}"><small class="muted">Adultos: 5–60; pacientes pediátricos: 5–100.</small>@error('frecuencia_respiratoria')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="temperatura_celsius">Temperatura (°C)</label><input class="form-control" id="temperatura_celsius" name="temperatura_celsius" type="text" inputmode="decimal" maxlength="4" pattern="[0-9]{2}\.[0-9]" title="Usa el formato XX.X, entre 32.0 y 43.0 °C." placeholder="36.6" data-digit-limit="3" data-allow-decimal value="{{ old('temperatura_celsius') }}">@error('temperatura_celsius')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="saturacion_oxigeno">Saturación de oxígeno (%)</label><input class="form-control" id="saturacion_oxigeno" name="saturacion_oxigeno" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 50 y 100 %." placeholder="50–100" data-digit-limit="3" data-numeric-max="100" value="{{ old('saturacion_oxigeno') }}">@error('saturacion_oxigeno')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="glicemia_capilar">Glicemia capilar (mg/dL), si está indicada</label><input class="form-control" id="glicemia_capilar" name="glicemia_capilar" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 20 y 600 mg/dL." placeholder="20–600" data-digit-limit="3" value="{{ old('glicemia_capilar') }}">@error('glicemia_capilar')<small class="field-error">{{ $message }}</small>@enderror</div>
                </div>
            </section>
        @endif

        <section class="card" aria-labelledby="assessment-result-title">
            <div class="card-header"><h2 class="card-title" id="assessment-result-title">Evaluación y derivación</h2></div>
            <div class="card-body form-grid">
                <p class="notice notice-warning form-span">La prioridad es una clasificación operativa del establecimiento. No se asigna automáticamente ni reemplaza el protocolo local.</p>
                <div class="form-group"><label for="prioridad_atencion">Prioridad de atención</label><select class="form-control" id="prioridad_atencion" name="prioridad_atencion"><option value="">Sin clasificar</option>@foreach ($priorities as $value => $label)<option value="{{ $value }}" @selected(old('prioridad_atencion') === $value)>{{ $label }}</option>@endforeach</select>@error('prioridad_atencion')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group form-span"><label for="resultado_evaluacion">Resultado de la evaluación *</label><textarea class="form-control" id="resultado_evaluacion" name="resultado_evaluacion" rows="3" maxlength="3000" required>{{ old('resultado_evaluacion') }}</textarea>@error('resultado_evaluacion')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group form-span"><label for="observaciones_clinicas">Observaciones clínicas</label><textarea class="form-control" id="observaciones_clinicas" name="observaciones_clinicas" rows="3" maxlength="3000">{{ old('observaciones_clinicas') }}</textarea>@error('observaciones_clinicas')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group"><label for="derivacion_externa">¿Se deriva a otro establecimiento?</label><select class="form-control" id="derivacion_externa" name="derivacion_externa" data-referral-toggle required><option value="0" @selected(old('derivacion_externa', '0') === '0')>No</option><option value="1" @selected(old('derivacion_externa') === '1')>Sí</option></select>@error('derivacion_externa')<small class="field-error">{{ $message }}</small>@enderror</div>
                <div class="form-group form-span" data-referral-site-group @if (old('derivacion_externa', '0') !== '1') hidden @endif>
                    <label for="sede_derivacion_id">Establecimiento de derivación</label>
                    <select class="form-control" id="sede_derivacion_id" name="sede_derivacion_id" data-referral-site-select @disabled(old('derivacion_externa', '0') !== '1')>
                        <option value="">Selecciona una sede</option>
                        @foreach ($referralSites as $referralSite)
                            <option value="{{ $referralSite->sede_id }}" @selected((string) old('sede_derivacion_id') === (string) $referralSite->sede_id)>{{ $referralSite->nombre }}</option>
                        @endforeach
                    </select>
                    @error('sede_derivacion_id')<small class="field-error">{{ $message }}</small>@enderror
                    @if ($referralSites->isEmpty())<small class="muted">No hay otras sedes activas de la misma región disponibles para derivar.</small>@endif
                </div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Guardar evaluación</button></div>
            </div>
        </section>
    </form>
@endsection
