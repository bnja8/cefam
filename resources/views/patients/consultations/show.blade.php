{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <x-page-header title="Consulta médica" description="Registra la atención y las recetas que el profesional emite para este episodio.">
        <x-slot:actions>
            @if ($canCreateTreatment)
                <a
                    class="btn btn-outline"
                    href="{{ route('treatments.create', ['ingreso_id' => $intake->ingreso_id]) }}"
                    data-open-treatment-plan
                    data-treatment-form-url="{{ route('treatments.create', ['ingreso_id' => $intake->ingreso_id]) }}"
                >Crear plan de tratamiento</a>
            @endif
            @if ($prescriptionUrl)<a class="btn btn-primary" href="{{ $prescriptionUrl }}">Registrar receta de esta atención</a>@endif
            <a class="btn btn-outline" href="{{ route('patients.consultations.queue') }}">Volver a la cola médica</a>
            @if ($canEnrollProgram)
                <a class="btn btn-outline" href="#afiliar-programa">Afiliar a programa</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    @if (session('status'))<div class="notice notice-info" role="status">{{ session('status') }}</div>@endif

    <section class="card consultation-patient-summary" aria-labelledby="consultation-patient-title">
        <div class="card-body consultation-patient-grid">
            <div class="consultation-patient-block">
                <span class="consultation-patient-avatar" aria-hidden="true">{{ mb_substr($patient->nombre_completo, 0, 1) }}</span>
                <div>
                    <h2 id="consultation-patient-title">{{ $patient->nombre_completo }}</h2>
                    <p>RUT {{ $patient->rut }} · {{ $intake->numero_ingreso ?: 'Ingreso #'.$intake->ingreso_id }}</p>
                </div>
            </div>
            <div class="consultation-patient-block">
                <strong>Motivo de consulta</strong>
                <p>{{ $intake->motivo_consulta }}</p>
                @if ($intake->sintomas_principales)<small>Síntomas: {{ $intake->sintomas_principales }}</small>@endif
            </div>
            <div class="consultation-patient-block">
                <strong>Profesional</strong>
                <p>{{ $professional?->tipo_profesional ?? 'Administración de sede' }}</p>
                <small>{{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('d/m/Y H:i') }}</small>
            </div>
        </div>
    </section>

    @if ($canEnrollProgram)
        <section class="card" id="afiliar-programa" aria-labelledby="program-enrollment-title">
            <div class="card-header">
                <div>
                    <h2 class="card-title" id="program-enrollment-title">Afiliar a un programa de salud</h2>
                    <p class="muted">Paciente e ingreso asociados a esta consulta</p>
                </div>
            </div>
            <div class="card-body">
                @if ($enrollmentPrograms->isEmpty())
                    <div class="notice notice-info" role="status">No hay programas vigentes o próximos configurados para esta sede.</div>
                @else
                    <form
                        action="{{ $programEnrollmentUrl }}"
                        method="post"
                        class="stack-form"
                        data-program-enrollment
                        data-options-url-template="{{ $programOptionsUrlTemplate }}"
                        data-today="{{ now()->toDateString() }}"
                    >
                        @csrf
                        <div class="form-group">
                            <label for="programa-afiliacion">Programa *</label>
                            <select class="form-control" id="programa-afiliacion" name="programa_public_id" required data-enrollment-program>
                                <option value="">Selecciona un programa</option>
                                @foreach ($enrollmentPrograms as $program)
                                    <option value="{{ $program->public_id }}">{{ $program->nombre }} · {{ \Illuminate\Support\Carbon::parse($program->fecha_inicio)->format('d/m/Y') }} al {{ \Illuminate\Support\Carbon::parse($program->fecha_termino)->format('d/m/Y') }}</option>
                                @endforeach
                            </select>
                            @error('programa_public_id')<small class="field-error">{{ $message }}</small>@enderror
                        </div>
                        <div class="form-grid">
                            <div class="form-group">
                                <label for="programa-afiliacion-inicio">Afiliación desde *</label>
                                <input class="form-control" id="programa-afiliacion-inicio" name="fecha_inicio" type="date" required disabled data-enrollment-start>
                                @error('fecha_inicio')<small class="field-error">{{ $message }}</small>@enderror
                            </div>
                            <div class="form-group">
                                <label for="programa-afiliacion-termino">Afiliación hasta *</label>
                                <input class="form-control" id="programa-afiliacion-termino" name="fecha_termino" type="date" required disabled data-enrollment-end>
                                @error('fecha_termino')<small class="field-error">{{ $message }}</small>@enderror
                            </div>
                        </div>
                        <div class="form-group">
                            <label for="programa-afiliacion-cobertura">Cobertura u observación</label>
                            <input class="form-control" id="programa-afiliacion-cobertura" name="cobertura" maxlength="255">
                        </div>
                        <div data-enrollment-feedback class="notice notice-info" role="status" aria-live="polite" hidden></div>
                        <div class="stack-form" data-enrollment-products></div>
                        @error('detalles')<div class="notice notice-warning" role="alert">{{ $message }}</div>@enderror
                        <button class="btn btn-primary" type="submit">Guardar afiliación del paciente</button>
                    </form>
                @endif
            </div>
        </section>
    @endif

    @if ($background)
        <details class="card consultation-context-details" aria-labelledby="consultation-background-title">
            <summary class="card-header">
                <span class="card-title" id="consultation-background-title"><i class="fa-solid fa-notes-medical" aria-hidden="true"></i> Antecedentes clínicos registrados</span>
                <span class="consultation-details-meta"><span>{{ \Illuminate\Support\Carbon::parse($background->created_at)->format('d/m/Y H:i') }} · {{ $background->sede_nombre }}</span><i class="fa-solid fa-chevron-down assessment-details-arrow" aria-hidden="true"></i></span>
            </summary>
            <div class="card-body consultation-context-grid">
                @foreach ([
                    'enfermedades_cronicas' => 'Enfermedades crónicas',
                    'alergias' => 'Alergias',
                    'medicamentos_habituales' => 'Medicamentos habituales',
                    'antecedentes_quirurgicos' => 'Antecedentes quirúrgicos',
                    'discapacidad_dependencia' => 'Discapacidad o dependencia',
                    'medicamentos_ges' => 'Medicamentos GES',
                ] as $field => $label)
                    @if (filled($background->{$field}))
                        <div><strong>{{ $label }}</strong><p>{{ $background->{$field} }}</p></div>
                    @endif
                @endforeach
            </div>
        </details>
    @endif

    @if ($assessments->isNotEmpty())
        <details class="card consultation-context-details" aria-labelledby="consultation-assessments-title" open>
            <summary class="card-header">
                <span class="card-title" id="consultation-assessments-title"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Evaluaciones del episodio</span>
                <span class="consultation-details-meta"><i class="fa-solid fa-chevron-down assessment-details-arrow" aria-hidden="true"></i></span>
            </summary>
            <div class="card-body stack-form">
                @foreach ($assessments as $assessment)
                    <article class="consultation-history-item">
                        <header>
                            <strong>{{ $assessment->fecha_hora_evaluacion ? \Illuminate\Support\Carbon::parse($assessment->fecha_hora_evaluacion)->format('d/m/Y H:i') : 'Fecha sin registro' }}</strong>
                            <span>{{ $assessment->evaluador_nombre }}</span>
                        </header>
                        <p>{{ $assessment->resultado_evaluacion ?: 'Sin resultado de evaluación' }}</p>
                        <p>Prioridad: {{ $assessment->prioridad_atencion ? str_replace('_', ' ', $assessment->prioridad_atencion) : 'Sin clasificar' }}</p>
                        <p>PA {{ $assessment->presion_sistolica ?: '—' }}/{{ $assessment->presion_diastolica ?: '—' }} mmHg · FC {{ $assessment->frecuencia_cardiaca ?: '—' }} · FR {{ $assessment->frecuencia_respiratoria ?: '—' }} · T° {{ $assessment->temperatura_celsius ?: '—' }} °C · SpO₂ {{ $assessment->saturacion_oxigeno ?: '—' }}%</p>
                        @if ($assessment->observaciones_clinicas)<p>{{ $assessment->observaciones_clinicas }}</p>@endif
                    </article>
                @endforeach
            </div>
        </details>
    @endif

    @if ($previousConsultations->isNotEmpty())
        <details class="card consultation-context-details" aria-labelledby="consultation-history-title">
            <summary class="card-header">
                <span class="card-title" id="consultation-history-title"><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Consultas anteriores</span>
                <span class="consultation-details-meta"><i class="fa-solid fa-chevron-down assessment-details-arrow" aria-hidden="true"></i></span>
            </summary>
            <div class="card-body stack-form">
                @foreach ($previousConsultations as $previous)
                    <article class="consultation-history-item">
                        <header>
                            <strong>{{ \Illuminate\Support\Carbon::parse($previous->fecha_hora_inicio)->format('d/m/Y H:i') }}</strong>
                            <span>{{ $previous->profesional_nombre ?: 'Sin profesional médico asociado' }}</span>
                        </header>
                        <p><strong>Diagnóstico:</strong> {{ $previous->diagnostico }}</p>
                        <p><strong>Plan:</strong> {{ $previous->plan }}</p>
                        <small>{{ $previous->resultado }}@if ($previous->fecha_seguimiento) · Seguimiento {{ \Illuminate\Support\Carbon::parse($previous->fecha_seguimiento)->format('d/m/Y') }}@endif</small>
                    </article>
                @endforeach
            </div>
        </details>
    @endif

    @if ($prescriptions->isNotEmpty())
        <details class="card consultation-context-details" aria-labelledby="consultation-prescriptions-title" open>
            <summary class="card-header">
                <span class="card-title" id="consultation-prescriptions-title"><i class="fa-solid fa-prescription-bottle-medical" aria-hidden="true"></i> Recetas de esta consulta</span>
                <span class="consultation-details-meta"><i class="fa-solid fa-chevron-down assessment-details-arrow" aria-hidden="true"></i></span>
            </summary>
            <div class="card-body stack-form">
                @foreach ($prescriptions as $prescription)
                    <article class="consultation-history-item">
                        <header>
                            <strong>Receta {{ $prescription->numero_receta }}</strong>
                            <span class="badge {{ $prescription->estado === 'VIGENTE' ? 'badge-success' : 'badge-info' }}">{{ $prescription->estado }}</span>
                        </header>
                        <p>{{ $prescription->tipo_receta }} · Emitida {{ \Illuminate\Support\Carbon::parse($prescription->fecha_emision)->format('d/m/Y') }} · Vence {{ \Illuminate\Support\Carbon::parse($prescription->fecha_vencimiento)->format('d/m/Y') }}</p>
                        @foreach ($prescriptionDetails->get($prescription->receta_id, collect()) as $detail)
                            <p>{{ $detail->producto }} · {{ $detail->dosis ?: 'Dosis sin informar' }} · {{ $detail->frecuencia }} · {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_indicada) }} prescritas</p>
                        @endforeach
                        @if ($prescription->print_url ?? null)<a class="btn btn-outline btn-small" href="{{ $prescription->print_url }}" data-no-partial-navigation>Imprimir receta</a>@endif
                    </article>
                @endforeach
            </div>
        </details>
    @endif

    <form action="{{ $storeUrl }}" method="post" class="consultation-form" data-consultation-form>
        @csrf
        @error('consulta')<div class="notice notice-warning consultation-form-error" role="alert">{{ $message }}</div>@enderror
        <section class="card consultation-record-card" aria-labelledby="consultation-record-title">
            <div class="card-header"><h2 class="card-title" id="consultation-record-title">Registro de la consulta</h2><span class="muted">Puedes guardar un borrador antes de finalizar</span></div>
            <div class="card-body form-grid">
                <div class="form-group form-span">
                    <label for="anamnesis">Anamnesis</label>
                    <textarea class="form-control" id="anamnesis" name="anamnesis" rows="4" maxlength="10000">{{ old('anamnesis', $consultation->anamnesis) }}</textarea>
                    @error('anamnesis')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group form-span">
                    <label for="examen-fisico">Examen físico</label>
                    <textarea class="form-control" id="examen-fisico" name="examen_fisico" rows="4" maxlength="10000">{{ old('examen_fisico', $consultation->examen_fisico) }}</textarea>
                    @error('examen_fisico')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group form-span">
                    <label for="diagnostico">Diagnóstico o impresión clínica</label>
                    <textarea class="form-control" id="diagnostico" name="diagnostico" rows="3" maxlength="5000">{{ old('diagnostico', $consultation->diagnostico) }}</textarea>
                    @error('diagnostico')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group form-span">
                    <label for="plan">Plan e indicaciones</label>
                    <textarea class="form-control" id="plan" name="plan" rows="4" maxlength="10000">{{ old('plan', $consultation->plan) }}</textarea>
                    @error('plan')<small class="field-error">{{ $message }}</small>@enderror
                </div>
            </div>
        </section>
        <aside class="card consultation-outcome-card" aria-labelledby="consultation-outcome-title">
            <div class="card-header"><h2 class="card-title" id="consultation-outcome-title"><i class="fa-solid fa-diagram-project" aria-hidden="true"></i> Resultado y destino</h2></div>
            <div class="card-body stack-form">
                <div class="form-group">
                    <label for="resultado">Resultado al finalizar</label>
                    <select class="form-control" id="resultado" name="resultado" data-consultation-outcome data-referral-toggle data-referral-value="DERIVACION">
                        <option value="">Selecciona al finalizar</option>
                        @foreach ($outcomes as $value => $label)
                            <option value="{{ $value }}" @selected(old('resultado', $consultation->resultado) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('resultado')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group" data-consultation-followup-date @if (old('resultado', $consultation->resultado) !== 'SEGUIMIENTO') hidden @endif>
                    <label for="fecha-seguimiento">Fecha de seguimiento, si corresponde</label>
                    <input class="form-control" id="fecha-seguimiento" name="fecha_seguimiento" type="date" min="{{ now()->toDateString() }}" value="{{ old('fecha_seguimiento', $consultation->fecha_seguimiento) }}" @disabled(old('resultado', $consultation->resultado) !== 'SEGUIMIENTO')>
                    @error('fecha_seguimiento')<small class="field-error">{{ $message }}</small>@enderror
                </div>
                <div class="form-group" data-referral-site-group @if (old('resultado', $consultation->resultado) !== 'DERIVACION') hidden @endif>
                    <label for="sede-derivacion">Sede de derivación, si corresponde</label>
                    <select class="form-control" id="sede-derivacion" name="sede_derivacion_id" data-referral-site-select @disabled(old('resultado', $consultation->resultado) !== 'DERIVACION')>
                        <option value="">Selecciona al derivar</option>
                        @foreach ($referralSites as $site)
                            <option value="{{ $site->sede_id }}" @selected((string) old('sede_derivacion_id', $consultation->sede_derivacion_id) === (string) $site->sede_id)>{{ $site->nombre }}</option>
                        @endforeach
                    </select>
                    @error('sede_derivacion_id')<small class="field-error">{{ $message }}</small>@enderror
                    @if ($referralSites->isEmpty())<small class="muted">No hay otras sedes activas de la misma región disponibles para derivar.</small>@endif
                </div>
            </div>
        </aside>
        <footer class="consultation-actions" aria-label="Acciones de consulta">
            <span class="consultation-status">Consulta en curso · Los cambios pueden guardarse como borrador</span>
            <div class="consultation-action-buttons">
                <button class="btn btn-outline" type="submit" name="accion" value="BORRADOR"><i class="fa-regular fa-floppy-disk" aria-hidden="true"></i> Guardar borrador</button>
                <button class="btn btn-primary" type="submit" name="accion" value="FINALIZAR"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Finalizar consulta</button>
            </div>
        </footer>
    </form>

    @if ($canCreateTreatment)
        <div class="notice notice-info" role="status" data-treatment-plan-create-status hidden></div>
        <dialog class="delivery-order-dialog" data-treatment-plan-dialog aria-labelledby="treatment-plan-dialog-title">
            <header class="delivery-order-dialog-header">
                <div>
                    <h2 id="treatment-plan-dialog-title">Crear plan de tratamiento</h2>
                    <p>Paciente e ingreso asociados a esta consulta</p>
                </div>
                <form method="dialog">
                    <button class="delivery-order-dialog-close" type="submit" aria-label="Cerrar formulario de plan de tratamiento">
                        <i class="fa-solid fa-xmark"></i>
                    </button>
                </form>
            </header>
            <div class="delivery-order-dialog-body">
                <p class="notice notice-warning" role="alert" data-treatment-plan-dialog-feedback hidden></p>
                <div data-treatment-plan-form-host></div>
            </div>
        </dialog>
    @endif
@endsection
