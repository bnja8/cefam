@extends('layouts.app')
@section('content')
    <x-page-header title="Ficha de paciente" description="Datos de identidad permanentes y atenciones conservadas en su historial.">
        <x-slot:actions>
            <a class="btn btn-outline" href="{{ route('patients.index') }}">Volver a pacientes</a>
            @if (auth()->user()->hasPermission('patients.edit'))
                <a class="btn btn-primary" href="{{ app(\App\Services\Records\RecordAccessService::class)->signedRoute('patients.edit', 'pacientes', $patient->public_id, ['patientPublicId' => $patient->public_id]) }}">Editar paciente</a>
            @endif
            @if ($intakeCreateUrl)
                <a class="btn btn-primary" href="{{ $intakeCreateUrl }}"><i class="fa-solid fa-clipboard-check" aria-hidden="true"></i> Registrar ingreso</a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <section class="card">
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-folder-open text-primary" aria-hidden="true"></i> {{ $patient->nombre_completo }}</h2>
            <span class="badge {{ $patient->activo ? 'badge-success' : 'badge-danger' }}">{{ $patient->activo ? 'Paciente activo' : 'Paciente inactivo' }}</span>
        </div>
        <div class="card-body">
            <div class="person-card-meta-row"><i class="fa-regular fa-id-card" aria-hidden="true"></i><span>RUT <strong>{{ $patient->rut }}</strong></span></div>
            <div class="person-card-meta-row"><i class="fa-solid fa-cake-candles" aria-hidden="true"></i><span>Fecha de nacimiento <strong>{{ $patient->fecha_nacimiento ? \Illuminate\Support\Carbon::parse($patient->fecha_nacimiento)->format('d/m/Y') : '—' }}</strong></span></div>
            <div class="person-card-meta-row"><i class="fa-solid fa-phone" aria-hidden="true"></i><span>Teléfono <strong>{{ $patient->telefono ?: '—' }}</strong></span></div>
            <div class="person-card-meta-row"><i class="fa-solid fa-location-dot" aria-hidden="true"></i><span>Dirección <strong>{{ $patient->direccion ?: '—' }}{{ $patient->comuna ? ', '.$patient->comuna : '' }}</strong></span></div>
            <div class="person-card-meta-row"><i class="fa-solid fa-id-card" aria-hidden="true"></i><span>Sexo registral <strong>{{ $patient->sexo_registral ?: '—' }}</strong></span></div>
            <div class="person-card-meta-row"><i class="fa-solid fa-shield-heart" aria-hidden="true"></i><span>Previsión <strong>{{ $patient->prevision ?: '—' }}</strong></span></div>
        </div>
    </section>

    @if ($canViewAuthorizedPeople)
        @php($showAuthorizedPersonForm = old('return_patient_public_id') === $patient->public_id)
        <section class="card" id="personas-autorizadas">
            <div class="card-header">
                <div><h2 class="card-title"><i class="fa-solid fa-user-shield text-primary" aria-hidden="true"></i> Personas autorizadas</h2><p class="muted">Personas registradas para retirar medicamentos por este paciente.</p></div>
                @if ($canManageAuthorizedPeople)
                    <button class="btn btn-primary" type="button" data-authorized-person-form-toggle aria-controls="authorized-person-inline-form" aria-expanded="{{ $showAuthorizedPersonForm ? 'true' : 'false' }}">
                        <i class="fa-solid fa-user-plus" aria-hidden="true"></i> <span data-authorized-person-form-label>{{ $showAuthorizedPersonForm ? 'Cerrar formulario' : 'Registrar persona autorizada' }}</span>
                    </button>
                @endif
            </div>
            <div class="card-body stack-form">
                @forelse ($authorizedPeople as $person)
                    <article class="patient-authorized-person-row">
                        <div><strong>{{ $person->nombre_completo }}</strong><span>RUT {{ $person->rut }} · {{ $person->vinculo }}</span></div>
                        <span class="badge {{ $person->activo ? 'badge-success' : 'badge-danger' }}">{{ $person->activo ? 'Activa' : 'Inactiva' }}</span>
                        @if ($person->edit_url ?? null)<a class="btn btn-outline btn-small" href="{{ $person->edit_url }}">Editar</a>@endif
                    </article>
                @empty
                    <p class="muted">Aún no hay personas autorizadas asociadas a este paciente.</p>
                @endforelse

                @if ($canManageAuthorizedPeople)
                    <form id="authorized-person-inline-form" action="{{ route('authorized-people.store') }}" method="post" class="form-grid" data-authorized-person-inline-form data-open-on-load="{{ $showAuthorizedPersonForm ? 'true' : 'false' }}" @unless ($showAuthorizedPersonForm) hidden @endunless>
                        @csrf
                        <input type="hidden" name="paciente_rut" value="{{ $patient->rut }}">
                        <input type="hidden" name="return_patient_public_id" value="{{ $patient->public_id }}">
                        <div class="form-span"><h3>Registrar persona autorizada</h3><p class="muted">La persona quedará asociada a {{ $patient->nombre_completo }}.</p></div>
                        <div class="form-group"><label for="authorized-person-rut">RUT *</label><input class="form-control" id="authorized-person-rut" name="rut" value="{{ old('rut') }}" maxlength="12" placeholder="12.345.678-9" data-rut-input aria-describedby="authorized-person-rut-error" data-authorized-person-field data-authorized-person-required>@error('rut')<small id="authorized-person-rut-error" class="field-error">{{ $message }}</small>@else<small id="authorized-person-rut-error" class="field-error" data-rut-error aria-live="polite"></small>@enderror</div>
                        <div class="form-group"><label for="authorized-person-name">Nombre *</label><input class="form-control" id="authorized-person-name" name="nombre" value="{{ old('nombre') }}" maxlength="50" data-authorized-person-field data-authorized-person-required>@error('nombre')<small class="field-error">{{ $message }}</small>@enderror</div>
                        <div class="form-group"><label for="authorized-person-paternal">Apellido paterno *</label><input class="form-control" id="authorized-person-paternal" name="apellidoPaterno" value="{{ old('apellidoPaterno') }}" maxlength="50" data-authorized-person-field data-authorized-person-required>@error('apellidoPaterno')<small class="field-error">{{ $message }}</small>@enderror</div>
                        <div class="form-group"><label for="authorized-person-maternal">Apellido materno *</label><input class="form-control" id="authorized-person-maternal" name="apellidoMaterno" value="{{ old('apellidoMaterno') }}" maxlength="50" data-authorized-person-field data-authorized-person-required>@error('apellidoMaterno')<small class="field-error">{{ $message }}</small>@enderror</div>
                        <div class="form-group"><label for="authorized-person-relationship">Vínculo con el paciente *</label><input class="form-control" id="authorized-person-relationship" name="vinculo" value="{{ old('vinculo') }}" maxlength="100" placeholder="Hija, cuidador/a, apoderado" data-authorized-person-field data-authorized-person-required>@error('vinculo')<small class="field-error">{{ $message }}</small>@enderror</div>
                        <div class="form-actions"><button class="btn btn-primary" type="submit">Guardar persona autorizada</button></div>
                    </form>
                @endif
            </div>
        </section>
    @endif

    <section class="card" id="historial-ingresos" data-print-status-scope>
        <div class="card-header">
            <div><h2 class="card-title"><i class="fa-solid fa-clipboard-list text-primary" aria-hidden="true"></i> Ingresos</h2><p class="muted">Consulta cada atención como documento sin salir de la ficha.</p></div>
            <span class="muted">{{ number_format($intakes->count(), 0, ',', '.') }} ingresos</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Fecha de ingreso</th><th>Ver ingreso</th></tr></thead>
                <tbody>
                    @forelse ($intakes as $intake)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('d/m/Y H:i') }}</td>
                            <td>
                                @if ($intake->document_url)
                                    <button class="btn btn-outline btn-small" type="button" data-open-intake-document data-intake-document-url="{{ $intake->document_url }}" aria-label="Ver ingreso del {{ \Illuminate\Support\Carbon::parse($intake->fecha_hora_ingreso)->format('d/m/Y H:i') }}">
                                        <i class="fa-solid fa-file-lines" aria-hidden="true"></i> Ver ingreso
                                    </button>
                                @else
                                    <span class="muted">Detalle restringido por permisos clínicos</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="2">No hay ingresos registrados para este paciente.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="muted" data-print-status role="status" aria-live="polite" hidden></p>

        <dialog class="delivery-order-dialog patient-intake-document-dialog" data-patient-intake-document-dialog aria-labelledby="patient-intake-document-title">
            <header class="delivery-order-dialog-header">
                <span class="delivery-order-dialog-icon" aria-hidden="true"><i class="fa-solid fa-file-medical"></i></span>
                <div><h2 id="patient-intake-document-title">Documento del ingreso</h2><p>Vista de impresión en la ficha del paciente</p></div>
                <button class="delivery-order-dialog-close" type="button" data-close-intake-document aria-label="Cerrar documento"><i class="fa-solid fa-xmark"></i></button>
            </header>
            <div class="patient-intake-document-frame-wrap">
                <iframe title="Documento del ingreso" src="about:blank" data-patient-intake-document-frame></iframe>
            </div>
            <p class="notice notice-warning patient-intake-document-error" data-patient-intake-document-error role="alert" hidden></p>
        </dialog>
    </section>

    @if ($canViewClinical)
        <section class="card" id="historial-antecedentes">
            <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-notes-medical text-primary" aria-hidden="true"></i> Historial de antecedentes de salud</h2><span class="muted">{{ number_format($backgroundVersions->count(), 0, ',', '.') }} versiones</span></div>
            <div class="card-body stack-form">
                @forelse ($backgroundVersions as $version)
                    <article class="patient-background-version">
                        <header><strong>{{ $version->numero_ingreso ?: 'Ingreso #'.$version->ingreso_id }}</strong><span>{{ \Illuminate\Support\Carbon::parse($version->created_at)->format('d/m/Y H:i') }} · {{ $version->sede_nombre }}</span></header>
                        <div class="form-grid">
                            @foreach ([
                                ['label' => 'Enfermedades crónicas', 'answer' => $version->enfermedades_cronicas_presentes, 'detail' => $version->enfermedades_cronicas],
                                ['label' => 'Alergias, especialmente a medicamentos', 'answer' => $version->alergias_presentes, 'detail' => $version->alergias],
                                ['label' => 'Medicamentos habituales', 'answer' => $version->medicamentos_habituales_presentes, 'detail' => $version->medicamentos_habituales],
                                ['label' => 'Antecedentes quirúrgicos', 'answer' => $version->antecedentes_quirurgicos_presentes, 'detail' => $version->antecedentes_quirurgicos],
                                ['label' => 'Discapacidad o dependencia', 'answer' => $version->discapacidad_dependencia_presente, 'detail' => $version->discapacidad_dependencia],
                                ['label' => 'Medicamentos asociados a tratamientos GES', 'answer' => $version->medicamentos_ges_presentes, 'detail' => $version->medicamentos_ges],
                                ['label' => 'Programas de salud vigentes', 'answer' => $version->programas_salud_presentes, 'detail' => $version->programas_salud_detalle],
                            ] as $item)
                                <p><strong>{{ $item['label'] }}</strong><br>{{ is_null($item['answer']) ? 'Sin registrar' : ($item['answer'] ? 'Sí' : 'No') }}@if ($item['answer'] && filled($item['detail']))<br>{{ $item['detail'] }}@endif</p>
                            @endforeach
                        </div>
                        @if ($version->programas !== [])<p><strong>Programas vigentes al registrar:</strong> {{ collect($version->programas)->pluck('nombre')->filter()->join(', ') }}</p>@endif
                        <small>Registró {{ $version->registrado_por }}</small>
                    </article>
                @empty
                    <p class="muted">No hay versiones de antecedentes registradas.</p>
                @endforelse
                @if ($activePrograms->isNotEmpty())
                    <div><h3>Programas de salud vigentes</h3><p>{{ $activePrograms->map(fn ($program) => $program->nombre.($program->sede_nombre ? ' · '.$program->sede_nombre : ''))->join(' · ') }}</p></div>
                @endif
            </div>
        </section>
    @endif

    <section class="card" id="ficha-recetas" data-print-status-scope>
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-file-prescription text-primary" aria-hidden="true"></i> Recetas registradas</h2>
            <span class="muted">{{ number_format($prescriptions->count(), 0, ',', '.') }} registros históricos</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Receta</th><th>Profesional</th><th>Fechas</th><th>Medicamentos</th><th>Estado</th><th>Ficha</th><th>Acciones</th></tr></thead>
                <tbody>
                    @forelse ($prescriptions as $prescription)
                        <tr>
                            <td><strong>{{ $prescription->numero_receta }}</strong><br><small>{{ $prescription->tipo_receta }}</small>@if ($prescription->consulta_id)<br><small>Asociada a consulta del episodio</small>@elseif ($prescription->ingreso_id)<br><small>Asociada a episodio asistencial</small>@endif</td>
                            <td>{{ $prescription->profesional }}</td>
                            <td>Emitida {{ \Illuminate\Support\Carbon::parse($prescription->fecha_emision)->format('d/m/Y') }}<br><small>Vence {{ \Illuminate\Support\Carbon::parse($prescription->fecha_vencimiento)->format('d/m/Y') }}</small></td>
                            <td>
                                @forelse ($prescription->detalles as $detail)
                                    <div>{{ $detail->producto }} · {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_indicada) }}</div>
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td><span class="badge {{ $prescription->estado === 'VIGENTE' ? 'badge-success' : ($prescription->estado === 'UTILIZADA' ? 'badge-info' : 'badge-warning') }}">{{ $prescription->estado }}</span></td>
                            <td><span class="badge {{ $prescription->estado_ficha === 'ARCHIVADA' ? 'badge-warning' : 'badge-info' }}">{{ $prescription->estado_ficha }}</span></td>
                            <td>@if (is_string($prescription->public_id) && $prescription->public_id !== '')<button class="btn btn-outline btn-small" type="button" data-print-prescription-url="{{ app(\App\Services\Records\RecordAccessService::class)->signedRoute('recipes.print', 'recetas', $prescription->public_id, ['prescriptionPublicId' => $prescription->public_id]) }}">Ver receta</button>@else<span class="muted">Receta no disponible</span>@endif</td>
                        </tr>
                    @empty
                        <tr><td colspan="7">No hay recetas registradas para este paciente.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" id="ficha-dispensaciones" data-print-status-scope>
        <div class="card-header">
            <h2 class="card-title"><i class="fa-solid fa-prescription-bottle-medical text-primary" aria-hidden="true"></i> Dispensaciones registradas</h2>
            <span class="muted">{{ number_format($deliveries->count(), 0, ',', '.') }} registros históricos</span>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead><tr><th>Fecha</th><th>Medicamentos entregados</th><th>Retira</th><th>Responsable</th><th>Estado</th><th>Ficha</th><th>Acciones</th></tr></thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        <tr>
                            <td>{{ \Illuminate\Support\Carbon::parse($delivery->fecha_hora)->format('d/m/Y H:i') }}<br><small>{{ $delivery->numero_orden ?: 'Sin orden' }}</small></td>
                            <td>
                                @forelse ($delivery->detalles as $detail)
                                    <div>{{ $detail->producto }} · {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad) }}</div>
                                @empty
                                    —
                                @endforelse
                            </td>
                            <td>{{ $delivery->persona_autorizada ?: 'Paciente titular' }}</td>
                            <td>{{ $delivery->responsable }}</td>
                            <td><span class="badge {{ $delivery->estado === 'CONFIRMADA' ? 'badge-success' : 'badge-warning' }}">{{ $delivery->estado }}</span></td>
                            <td><span class="badge {{ $delivery->estado_ficha === 'ARCHIVADA' ? 'badge-warning' : 'badge-info' }}">{{ $delivery->estado_ficha }}</span></td>
                            <td>
                                @if ($delivery->orden_entrega_id && is_string($delivery->orden_public_id) && $delivery->orden_public_id !== '')
                                    <button class="btn btn-outline btn-small" type="button" data-print-order-url="{{ app(\App\Services\Records\RecordAccessService::class)->signedRoute('delivery-orders.receipt', 'entregas', $delivery->orden_public_id, ['orderPublicId' => $delivery->orden_public_id]) }}" aria-label="Guardar el comprobante como PDF">Guardar PDF</button>
                                @else
                                    —
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7">No hay dispensaciones registradas para este paciente.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>
    <p class="muted" data-print-status role="status" aria-live="polite" hidden></p>
@endsection
