{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Evaluación del episodio" description="{{ $sede->nombre ?? 'Sede no informada' }} · Ingreso a las {{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('H:i' ) }} · En evaluación">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('patients.queue.index') }}">Volver a la bandeja</a>
        </x-slot:actions>
    </x-page-header>

    <section class="card assessment-patient-summary" aria-labelledby="assessment-episode-title">
        <div class="card-body assessment-patient-grid">
            <div class="assessment-patient-block">
                <span class="assessment-patient-avatar" aria-hidden="true">{{ mb_substr($patient->nombre_completo, 0, 1) }}</span>
                <div>
                    <h2 id="assessment-episode-title">{{ $patient->nombre_completo }}</h2>
                    <p>{{ $ageAtAttention !== null ? $ageAtAttention.' años' : 'Edad no informada' }} · {{ $intake->numero_ingreso ?: 'Ingreso #'.$intake->ingreso_id }}</p>
                </div>
            </div>
            <div class="assessment-patient-block">
                <strong>Motivo de ingreso</strong>
                <p>{{ $intake->motivo_consulta }}</p>
                @if ($intake->sintomas_principales)<small>{{ $intake->sintomas_principales }}</small>@endif
            </div>
            <div class="assessment-patient-block">
                <strong>Atención preferente</strong>
                <p>{{ ! empty($intake->atencion_preferente_estado) && $intake->atencion_preferente_estado === 'ACREDITADA' ? 'Acreditada' : 'Por verificar' }}</p>
                <small>{{ $intake->atencion_preferente_tipo ?: 'Por verificar en el ingreso' }}</small>
            </div>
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
                        <p>{{ $previous->resultado_evaluacion ?: 'Avance sin resultado final' }}</p>
                        @if ($previous->accion_evaluacion === 'REEVALUAR')
                            <small>Reevaluación: prioridad anterior {{ $previous->prioridad_anterior ?: 'Sin clasificar' }} · nueva prioridad {{ $previous->prioridad_atencion ?: 'Sin clasificar' }}</small>
                            @if ($previous->motivo_reevaluacion)<p><strong>Fundamento:</strong> {{ $previous->motivo_reevaluacion }}</p>@endif
                        @else
                            <small>Prioridad: {{ $previous->prioridad_atencion ? str_replace('_', ' ', $previous->prioridad_atencion) : 'Sin clasificar' }} · {{ $previous->estado_evaluacion === 'BORRADOR' ? 'Avance recuperable' : 'Evaluación finalizada' }}</small>
                        @endif
                    </article>
                @endforeach
            </div>
        </section>
    @endif

    <form action="{{ $storeUrl }}" method="post" class="stack-form" data-assessment-form>
        @csrf
        <input type="hidden" name="accion_evaluacion" value="GUARDAR_AVANCE" data-assessment-action>
        <input type="hidden" name="idempotency_key" value="{{ (string) \Illuminate\Support\Str::uuid() }}" data-assessment-idempotency>
        @error('ingreso')<div class="notice notice-warning" role="alert">{{ $message }}</div>@enderror
        @if ($canRecordObservations)
            <section class="card assessment-observation-card" aria-labelledby="observations-title">
                <div class="card-header"><h2 class="card-title" id="observations-title">Condición observada y signos vitales</h2><span class="muted">Registra solo lo observado o medido</span></div>
                <div class="card-body form-grid">
                    @foreach ($observationOptions as $field => $options)
                        <div class="form-group">
                            <label for="{{ $field }}">{{ match($field) {'estado_conciencia' => 'Estado de conciencia', 'estado_movilidad' => 'Estado de movilidad', 'estado_respiratorio' => 'Estado respiratorio observado', default => 'Estado general observado'} }}</label>
                            <select class="form-control" id="{{ $field }}" name="{{ $field }}" data-assessment-final-required>
                                <option value="">Selecciona una opción</option>
                                @foreach ($options as $value => $label)
                                    <option value="{{ $value }}" @selected(old($field, $draft->{$field} ?? null) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error($field)<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                    @endforeach
                    <div class="form-group"><label for="dolor">Presencia de dolor *</label><select class="form-control" id="dolor" name="dolor" data-detail-toggle data-assessment-final-required><option value="">Selecciona Sí o No</option><option value="1" @selected(old('dolor', $draft->dolor ?? null) == 1)>Sí</option><option value="0" @selected(old('dolor', $draft->dolor ?? null) == 0)>No</option></select>@error('dolor')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group" data-detail-for="dolor" @if (old('dolor', $draft->dolor ?? null) != 1) hidden @endif><label for="intensidad_dolor">Intensidad del dolor (0–10) *</label><input class="form-control" id="intensidad_dolor" name="intensidad_dolor" type="text" inputmode="numeric" maxlength="2" pattern="(?:10|[0-9])" title="Ingresa un número entero entre 0 y 10." placeholder="0–10" data-digit-limit="2" data-numeric-max="10" data-detail-field data-detail-required @if (old('dolor', $draft->dolor ?? null) != 1) disabled @endif value="{{ old('intensidad_dolor', $draft->intensidad_dolor ?? '') }}">@error('intensidad_dolor')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group"><label for="sangrado">Presencia de sangrado *</label><select class="form-control" id="sangrado" name="sangrado" data-assessment-final-required><option value="">Selecciona Sí o No</option><option value="1" @selected(old('sangrado', $draft->sangrado ?? null) == 1)>Sí</option><option value="0" @selected(old('sangrado', $draft->sangrado ?? null) == 0)>No</option></select>@error('sangrado')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <div class="form-group form-span"><label for="observaciones">Observaciones del personal</label><textarea class="form-control" id="observaciones" name="observaciones" rows="3" maxlength="3000">{{ old('observaciones') }}</textarea>@error('observaciones')<small class="field-error">{{ $message }}</small>@enderror</div>
                    <details class="assessment-vitals form-span">
                        <summary>
                            <span><i class="fa-solid fa-wave-square" aria-hidden="true"></i> Signos vitales</span>
                            <span class="assessment-details-actions"><span data-vitals-status>Sin mediciones</span><i class="fa-solid fa-chevron-down assessment-details-arrow" aria-hidden="true"></i></span>
                        </summary>
                        <div class="form-grid assessment-vitals-grid">
                            <div class="form-group"><label for="presion_sistolica">Presión sistólica (mmHg)</label><input class="form-control" id="presion_sistolica" name="presion_sistolica" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 40 y 300 mmHg." placeholder="40–300" data-digit-limit="3" value="{{ old('presion_sistolica') }}">@error('presion_sistolica')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="presion_diastolica">Presión diastólica (mmHg)</label><input class="form-control" id="presion_diastolica" name="presion_diastolica" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 20 y 200 mmHg." placeholder="20–200" data-digit-limit="3" value="{{ old('presion_diastolica') }}">@error('presion_diastolica')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="frecuencia_cardiaca">Frecuencia cardíaca (latidos/min)</label><input class="form-control" id="frecuencia_cardiaca" name="frecuencia_cardiaca" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 20 y 250 latidos por minuto." placeholder="20–250" data-digit-limit="3" value="{{ old('frecuencia_cardiaca') }}">@error('frecuencia_cardiaca')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="frecuencia_respiratoria">Frecuencia respiratoria (respiraciones/min)</label><input class="form-control" id="frecuencia_respiratoria" name="frecuencia_respiratoria" type="text" inputmode="numeric" maxlength="{{ $respiratoryRateDigits }}" pattern="{{ $respiratoryRateDigits === 3 ? '[0-9]{1,3}' : '[0-9]{1,2}' }}" title="Ingresa un entero entre 5 y {{ $respiratoryRateMax }} respiraciones por minuto." placeholder="5–{{ $respiratoryRateMax }}" data-digit-limit="{{ $respiratoryRateDigits }}" value="{{ old('frecuencia_respiratoria') }}"><small class="muted">Adultos: 5–60; pacientes pediátricos: 5–100.</small>@error('frecuencia_respiratoria')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="temperatura_celsius">Temperatura (°C)</label><input class="form-control" id="temperatura_celsius" name="temperatura_celsius" type="text" inputmode="decimal" maxlength="4" pattern="[0-9]{2}\.[0-9]" title="Usa el formato XX.X, entre 32.0 y 43.0 °C." placeholder="36.6" data-digit-limit="3" data-allow-decimal value="{{ old('temperatura_celsius') }}">@error('temperatura_celsius')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="saturacion_oxigeno">Saturación de oxígeno (%)</label><input class="form-control" id="saturacion_oxigeno" name="saturacion_oxigeno" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 50 y 100 %." placeholder="50–100" data-digit-limit="3" data-numeric-max="100" value="{{ old('saturacion_oxigeno') }}">@error('saturacion_oxigeno')<small class="field-error">{{ $message }}</small>@enderror</div>
                            <div class="form-group"><label for="glicemia_capilar">Glicemia capilar (mg/dL)</label><input class="form-control" id="glicemia_capilar" name="glicemia_capilar" type="text" inputmode="numeric" maxlength="3" pattern="[0-9]{2,3}" title="Ingresa un entero entre 20 y 600 mg/dL." placeholder="20–600" data-digit-limit="3" value="{{ old('glicemia_capilar') }}">@error('glicemia_capilar')<small class="field-error">{{ $message }}</small>@enderror</div>
                        </div>
                    </details>
                </div>
            </section>
        @endif

        <section class="card assessment-priority-card" aria-labelledby="assessment-priority-title" data-assessment-priority>
            <div class="card-header"><h2 class="card-title" id="assessment-priority-title"><i class="fa-solid fa-truck-medical" aria-hidden="true"></i> Prioridad de atención</h2></div>
            <div class="card-body">
                <p class="muted assessment-card-help">Selecciona según el protocolo de la sede. La preferencia se registra por separado.</p>
                <div class="assessment-priority-options">
                    @foreach ($priorities as $value => $label)
                        @php
                            $priorityIcon = $value === 'INMEDIATA' ? 'fa-triangle-exclamation' : ($value === 'PRIORITARIA' ? 'fa-chevron-up' : 'fa-clock');
                        @endphp
                        <label class="assessment-priority-option {{ $value === 'INMEDIATA' ? 'assessment-priority-immediate' : ($value === 'PRIORITARIA' ? 'assessment-priority-priority' : 'assessment-priority-routine') }}">
                            <span class="assessment-priority-icon"><i class="fa-solid {{ $priorityIcon }}" aria-hidden="true"></i></span>
                            <span class="assessment-priority-copy"><strong>{{ $label }}</strong><small>{{ $value === 'INMEDIATA' ? 'Aplicar el protocolo sin esperar turno.' : ($value === 'PRIORITARIA' ? 'Atención con prioridad justificada.' : 'Seguir el flujo ordinario de atención.') }}</small></span>
                            <input type="radio" name="prioridad_atencion" value="{{ $value }}" @checked(old('prioridad_atencion', $draft->prioridad_atencion ?? null) === $value)>
                        </label>
                    @endforeach
                </div>
                @error('prioridad_atencion')<small class="field-error">{{ $message }}</small>@enderror
            </div>
        </section>

        <section class="card assessment-result-card" aria-labelledby="assessment-result-title">
            <div class="card-header"><h2 class="card-title" id="assessment-result-title"><i class="fa-regular fa-clipboard" aria-hidden="true"></i> Resultado de la evaluación</h2></div>
            <div class="card-body stack-form">
                <p class="muted assessment-card-help">Resultado y fundamento de la prioridad. Para finalizar, explica la decisión tomada.</p>
                <div class="form-group"><label for="resultado_evaluacion">Resultado de la evaluación *</label><textarea class="form-control" id="resultado_evaluacion" name="resultado_evaluacion" rows="3" maxlength="3000" data-assessment-result>{{ old('resultado_evaluacion', $draft->resultado_evaluacion ?? '') }}</textarea>@error('resultado_evaluacion')<small class="field-error">{{ $message }}</small>@enderror</div>
                <details class="assessment-clinical-observations">
                    <summary>
                        <span>Observaciones clínicas adicionales</span>
                        <i class="fa-solid fa-chevron-down assessment-details-arrow" aria-hidden="true"></i>
                    </summary>
                    <div class="form-group"><label for="observaciones_clinicas">Observaciones clínicas</label><textarea class="form-control" id="observaciones_clinicas" name="observaciones_clinicas" rows="3" maxlength="3000">{{ old('observaciones_clinicas', $draft->observaciones_clinicas ?? '') }}</textarea></div>
                </details>
            </div>
        </section>

        <section class="card assessment-destination-card" aria-labelledby="assessment-destination-title">
            <div class="card-header"><h2 class="card-title" id="assessment-destination-title"><i class="fa-solid fa-shuffle" aria-hidden="true"></i> Destino de la atención</h2></div>
            <div class="card-body stack-form">
                <div class="form-group">
                    <label for="destino_atencion">Siguiente paso</label>
                    <select class="form-control" id="destino_atencion" name="destino_atencion" data-referral-toggle>
                        <option value="">Por definir</option>
                        <option value="CONSULTA_LOCAL" @selected(old('destino_atencion', $draft->destino_atencion ?? null) === 'CONSULTA_LOCAL')>Consulta en esta sede</option>
                        <option value="DERIVACION" @selected(old('destino_atencion', $draft->destino_atencion ?? null) === 'DERIVACION')>Derivación a otro establecimiento</option>
                    </select>
                    @error('destino_atencion')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group" data-referral-site-group @if (old('destino_atencion', $draft->destino_atencion ?? '') !== 'DERIVACION') hidden @endif>
                    <label for="sede_derivacion_id">Establecimiento de derivación *</label>
                    <select class="form-control" id="sede_derivacion_id" name="sede_derivacion_id" data-referral-site-select @disabled(old('destino_atencion', $draft->destino_atencion ?? '') !== 'DERIVACION')>
                        <option value="">Selecciona una sede</option>
                        @foreach ($referralSites as $referralSite)
                            <option value="{{ $referralSite->sede_id }}" @selected((string) old('sede_derivacion_id', $draft->sede_derivacion_id ?? '') === (string) $referralSite->sede_id)>{{ $referralSite->nombre }}</option>
                        @endforeach
                    </select>
                    @error('sede_derivacion_id')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group" data-referral-reason-group @if (old('destino_atencion', $draft->destino_atencion ?? '') !== 'DERIVACION') hidden @endif>
                    <label for="fundamento_evaluacion">Fundamento de la derivación *</label>
                    <textarea class="form-control" id="fundamento_evaluacion" name="fundamento_evaluacion" rows="3" maxlength="3000" data-referral-reason @disabled(old('destino_atencion', $draft->destino_atencion ?? '') !== 'DERIVACION')>{{ old('fundamento_evaluacion', $draft->fundamento_evaluacion ?? '') }}</textarea>
                    @error('fundamento_evaluacion')<small class="field-error">{{ $message }}</small>@enderror
                </div>
            </div>
        </section>

        @if ($effectiveEvaluation)
            <section class="card assessment-reevaluation-card">
                <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Reevaluación</h2></div>
                <div class="card-body">
                    <p class="muted">Decisión vigente: {{ $effectiveEvaluation->prioridad_atencion ? str_replace('_', ' ', $effectiveEvaluation->prioridad_atencion) : 'Sin clasificar' }}.</p>
                    <div class="form-group"><label for="motivo_reevaluacion">Fundamento del cambio</label><textarea class="form-control" id="motivo_reevaluacion" name="motivo_reevaluacion" rows="2" maxlength="3000">{{ old('motivo_reevaluacion') }}</textarea></div>
                </div>
            </section>
        @endif

        <footer class="assessment-actions" aria-label="Acciones de evaluación">
            <span class="assessment-status">En evaluación · Sin cambios finales</span>
            <div class="assessment-action-buttons">
                <button class="btn btn-outline" type="submit" data-assessment-submit-action="GUARDAR_AVANCE"><i class="fa-regular fa-floppy-disk" aria-hidden="true"></i> Guardar avance</button>
                @if ($effectiveEvaluation)
                    <button class="btn btn-outline" type="submit" data-assessment-submit-action="REEVALUAR"><i class="fa-solid fa-rotate" aria-hidden="true"></i> Reevaluar</button>
                @endif
                <button class="btn btn-primary" type="submit" data-assessment-submit-action="FINALIZAR"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Revisar y finalizar</button>
            </div>
        </footer>
    </form>
@endsection
