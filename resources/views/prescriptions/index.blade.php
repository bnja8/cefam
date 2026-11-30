@extends('layouts.app')
@section('content')
    <x-page-header :title="$screen === 'create' ? 'Registrar receta' : 'Recetas Médicas'" description="Registro y consulta de prescripciones estándar y retenidas">
        <x-slot:actions>@if ($screen === 'list')<a class="btn btn-primary" href="{{ route('recipes.create') }}"><i class="fa-solid fa-file-circle-plus"></i> Registrar receta</a>@endif</x-slot:actions>
    </x-page-header>

    @if ($screen === 'list')
    <section class="card" id="recetas-registradas" data-print-status-scope>
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-file-prescription text-primary"></i> Recetas registradas</h2><span class="muted">{{ number_format($prescriptions->total(), 0, ',', '.') }} resultados</span></div>
        <div class="card-body">
            <form action="{{ route('recipes.index') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group form-span"><label for="buscar-receta">Buscar receta</label><input class="form-control" id="buscar-receta" name="buscar" value="{{ $filters['buscar'] ?? '' }}" placeholder="Paciente, profesional, número o estado"></div>
                <div class="form-group"><label for="estado-receta">Estado</label><select class="form-control" id="estado-receta" name="estado"><option value="">Todos</option>@foreach (['VIGENTE', 'VENCIDA', 'UTILIZADA', 'ANULADA'] as $state)<option value="{{ $state }}" @selected(($filters['estado'] ?? '') === $state)>{{ $state }}</option>@endforeach</select></div>
                <div class="form-group"><label for="tipo-receta-filtro">Tipo</label><select class="form-control" id="tipo-receta-filtro" name="tipo_receta"><option value="">Todos</option>@foreach (['ESTANDAR' => 'Estándar', 'RETENIDA' => 'Retenida'] as $type => $label)<option value="{{ $type }}" @selected(($filters['tipo_receta'] ?? '') === $type)>{{ $label }}</option>@endforeach</select></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('recipes.index') }}">Limpiar</a></div>
            </form>
            <p class="muted" data-print-status role="status" aria-live="polite" hidden></p>
        </div>
        <div class="table-responsive">
            <table class="data-table searchable-table prescription-list-table">
                <thead>
                    <tr>
                        <th scope="col">N.º receta</th>
                        <th scope="col">Tipo</th>
                        <th scope="col">Paciente</th>
                        <th scope="col">Profesional</th>
                        <th scope="col">Plan asociado</th>
                        <th scope="col">Emisión y vigencia</th>
                        <th scope="col">Estado</th>
                        <th scope="col">Medicamentos</th>
                        <th scope="col">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($prescriptions as $prescription)
                        <tr>
                            <td><strong>{{ $prescription->numero_receta }}</strong></td>
                            <td><span class="badge {{ $prescription->tipo_receta === 'RETENIDA' ? 'badge-warning' : 'badge-info' }}">{{ $prescription->tipo_receta }}</span></td>
                            <td class="prescription-list-patient">
                                <strong>{{ $prescription->paciente }}</strong>
                                <small class="table-subtitle">RUT {{ $prescription->rut }}</small>
                            </td>
                            <td>{{ $prescription->profesional }}</td>
                            <td>{{ $prescription->tratamiento_nombre ?: '—' }}</td>
                            <td>
                                <strong>{{ \Illuminate\Support\Carbon::parse($prescription->fecha_emision)->format('d/m/Y') }}</strong>
                                <small class="table-subtitle">Vence {{ \Illuminate\Support\Carbon::parse($prescription->fecha_vencimiento)->format('d/m/Y') }}</small>
                            </td>
                            <td>
                                <span class="badge {{ match ($prescription->estado) {
                                    'VIGENTE' => $prescription->fecha_vencimiento >= now()->toDateString() ? 'badge-success' : 'badge-warning',
                                    'VENCIDA' => 'badge-warning',
                                    'UTILIZADA' => 'badge-info',
                                    default => 'badge-danger',
                                } }}">{{ $prescription->estado }}</span>
                            </td>
                            <td>
                                <details class="prescription-card-medicines prescription-list-medicines">
                                    <summary class="btn btn-outline btn-small">Ver medicamentos ({{ $prescription->medicamentos->count() }})</summary>
                                    <div class="prescription-card-medicine-list">
                                        @foreach ($prescription->medicamentos as $medicine)
                                            <article class="prescription-card-medicine">
                                                <strong>{{ $medicine->producto }}</strong>
                                                @if ($medicine->producto_concentracion_snapshot || $medicine->producto_forma_snapshot)
                                                    <span>{{ $medicine->producto_concentracion_snapshot ?: '' }}{{ $medicine->producto_concentracion_snapshot && $medicine->producto_forma_snapshot ? ' · ' : '' }}{{ $medicine->producto_forma_snapshot ?: '' }}</span>
                                                @endif
                                                <span>{{ \App\Support\Formatting\NumberFormat::format($medicine->cantidad_indicada) }} {{ $medicine->unidad_base_codigo }} prescritas · {{ $medicine->estado_dispensacion }}</span>
                                                <span>Vía: {{ $medicine->via_administracion ?: '—' }} · Dosis: {{ $medicine->dosis ?: '—' }}</span>
                                                <span>Frecuencia: {{ \App\Support\Prescriptions\MedicationFrequency::label($medicine->frecuencia) }} · {{ $medicine->es_sos ? 'SOS · máximo prescrito' : ($medicine->duracion_dias ? $medicine->duracion_dias.' días' : '—') }}</span>
                                                <span>{{ \App\Support\Formatting\NumberFormat::format($medicine->cantidad_dispensada) }} entregadas · {{ \App\Support\Formatting\NumberFormat::format($medicine->cantidad_pendiente) }} pendientes</span>
                                                @if ($medicine->indicaciones)
                                                    <span>Indicaciones: {{ $medicine->indicaciones }}</span>
                                                @endif
                                            </article>
                                        @endforeach
                                    </div>
                                </details>
                            </td>
                            <td class="prescription-list-actions">
                                @if (is_string($prescription->print_url))<button class="btn btn-outline btn-small" type="button" data-print-prescription-url="{{ $prescription->print_url }}"><i class="fa-solid fa-print" aria-hidden="true"></i> Imprimir</button>@else<span class="person-card-unavailable">Impresión no disponible</span>@endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="empty-state">No se encontraron recetas. Prueba con otros términos de búsqueda o filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <x-record-pagination :paginator="$prescriptions" />
    </section>
    @endif
    @if ($screen === 'list' && $confirmedPrescriptionId > 0)
        <dialog class="delivery-order-dialog prescription-confirmation-dialog @if (is_string($confirmedPrescriptionPreviewUrl)) prescription-preview-dialog @endif" data-prescription-result-dialog data-open-on-load="true" aria-labelledby="prescription-confirmation-title">
            <header class="delivery-order-dialog-header">
                <span class="delivery-order-dialog-icon" aria-hidden="true"><i class="fa-solid fa-file-circle-check"></i></span>
                <div>
                    <h2 id="prescription-confirmation-title">Receta registrada</h2>
                    <p>La receta fue emitida por el profesional y quedó disponible para su dispensación si está vigente.</p>
                </div>
                <form method="dialog"><button class="delivery-order-dialog-close" type="submit" aria-label="Cerrar ventana"><i class="fa-solid fa-xmark"></i></button></form>
            </header>
            <div class="notice notice-success prescription-confirmation-body" role="status"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><span>La receta quedó guardada. Aquí puedes revisar la previsualización antes de imprimirla.</span></div>
            @if (is_string($confirmedPrescriptionPreviewUrl))
                <div class="prescription-preview-frame-wrap">
                    <iframe title="Previsualización de la receta registrada" data-prescription-preview-frame src="{{ $confirmedPrescriptionPreviewUrl }}" referrerpolicy="no-referrer"></iframe>
                </div>
            @endif
            <footer class="delivery-order-dialog-footer prescription-confirmation-actions">
                <button class="btn btn-outline" type="button" data-window-close>Cerrar ventana</button>
                @if (is_string($confirmedPrescriptionPrintUrl))
                    <button class="btn btn-primary" type="button" data-print-prescription-url="{{ $confirmedPrescriptionPrintUrl }}"><i class="fa-solid fa-print"></i> Imprimir receta</button>
                @endif
            </footer>
        </dialog>
    @endif

    @if ($screen === 'create')
    <section class="card" id="nueva-receta">
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-file-circle-plus text-primary"></i> Registrar receta y detalle</h2></div>
        <div class="card-body">
            @if ($activeSedeName)
                <div class="notice notice-info" role="status"><i class="fa-solid fa-hospital" aria-hidden="true"></i><span>Sede operativa: <strong>{{ $activeSedeName }}</strong>. El profesional emisor debe estar activo y asignado a esta sede.</span></div>
            @endif
            @if (! $hasActivePatients)
                <div class="notice notice-warning" role="status"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span>No hay pacientes activos en el padrón institucional compartido. Registra o activa un paciente antes de emitir una receta.</span></div>
            @endif
            @if (! $activeSedeName)
                <div class="notice notice-warning" role="status"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span>Selecciona una sede operativa para cargar los profesionales asignados y registrar la receta.</span></div>
            @elseif ($professionals->isEmpty())
                <div class="notice notice-warning" role="status"><i class="fa-solid fa-circle-exclamation" aria-hidden="true"></i><span>No hay profesionales activos asignados a {{ $activeSedeName }}. Revisa el personal disponible de esa sede.</span></div>
            @endif
            @if ($hasActivePatients && $activeSedeName && $professionals->isNotEmpty())
                <form action="{{ $selectedPatientStoreUrl ?: route('recipes.create') }}" method="post" class="stack-form" data-prescription-form data-fallback-action="{{ route('recipes.create') }}" data-treatment-options-url="{{ route('treatments.patient-options') }}">
                    @csrf
                    @isset($consultationContext)
                        <div class="notice notice-info" role="status">Esta receta se vinculará al episodio {{ $consultationContext->numero_ingreso ?: 'ING-'.$consultationContext->ingreso_id }} y a su consulta médica.</div>
                    @endisset
                    <div class="form-grid">
                        @isset($consultationContext)
                            <div class="form-group"><label>Paciente del episodio</label><input class="form-control" value="{{ $consultationContext->paciente_nombre }} · RUT {{ $consultationContext->paciente_rut }}" disabled><input type="hidden" name="paciente_rut" value="{{ $consultationContext->paciente_rut }}"></div>
                            @if ($consultationContext->profesional_rut)
                                <div class="form-group"><label>Profesional emisor</label><input class="form-control" value="{{ $consultationContext->profesional_nombre }}" disabled><input type="hidden" name="profesional_rut" value="{{ $consultationContext->profesional_rut }}"></div>
                            @else
                                <div class="form-group">
                                    <label for="receta-profesional">Profesional emisor *</label>
                                    <select class="form-control" id="receta-profesional" name="profesional_rut" required>
                                        <option value="">Selecciona profesional</option>
                                        @foreach ($professionals as $professional)
                                            <option value="{{ $professional->rut }}" @selected(old('profesional_rut', $selectedProfessionalRut) === $professional->rut)>{{ $professional->nombre_completo }} · {{ $professional->tipo_profesional }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            @endif
                        @else
                            <x-patient-search id="receta-paciente" :selected-patient="$selectedPatient" :prescription-store-url="$selectedPatientStoreUrl" selected-rut-only required />
                            <div class="form-group"><label for="receta-profesional">Profesional emisor *</label><select class="form-control" id="receta-profesional" name="profesional_rut" required><option value="">Selecciona profesional</option>@foreach ($professionals as $professional)<option value="{{ $professional->rut }}" @selected(old('profesional_rut', $selectedProfessionalRut) === $professional->rut)>{{ $professional->nombre_completo }} · {{ $professional->tipo_profesional }}</option>@endforeach</select></div>
                        @endisset
                        <div class="form-group"><label for="numero-receta">Número de receta *</label><input class="form-control" id="numero-receta" name="numero_receta" required maxlength="100"></div>
                        <div class="form-group"><label for="tipo-receta">Tipo *</label><select class="form-control" id="tipo-receta" name="tipo_receta" required><option value="ESTANDAR">Estándar</option><option value="RETENIDA">Retenida</option></select></div>
                        <div class="form-group"><label for="fecha-emision">Fecha de emisión *</label><input class="form-control" id="fecha-emision" name="fecha_emision" type="date" max="{{ now()->toDateString() }}" value="{{ old('fecha_emision', now()->toDateString()) }}" required></div>
                        <div class="form-group"><label for="fecha-vencimiento">Fecha de vencimiento *</label><input class="form-control" id="fecha-vencimiento" name="fecha_vencimiento" type="date" min="{{ now()->toDateString() }}" value="{{ old('fecha_vencimiento', now()->toDateString()) }}" required></div>
                        <div class="form-group form-span"><label for="receta-observacion">Observaciones</label><textarea class="form-control" id="receta-observacion" name="observacion" rows="2"></textarea></div>
                    </div>
                    <section class="prescription-treatment-card" aria-labelledby="prescription-treatment-title">
                        <header class="prescription-treatment-header">
                            <span class="prescription-treatment-icon" aria-hidden="true"><i class="fa-solid fa-notes-medical"></i></span>
                            <div class="prescription-treatment-copy">
                                <div class="prescription-treatment-title-row">
                                    <h3 id="prescription-treatment-title">Plan de tratamiento asociado</h3>
                                    <span class="prescription-treatment-badge">Opcional</span>
                                </div>
                                <p>La receta conserva sus propias fechas y cantidades. Una receta puede emitirse sin plan; al asociar uno, puedes cargar sus medicamentos como sugerencias editables.</p>
                            </div>
                        </header>
                        <div class="prescription-treatment-fields">
                            <div class="form-group">
                                <label for="prescription-treatment-plan">Seleccionar plan de tratamiento</label>
                                <select
                                    class="form-control"
                                    id="prescription-treatment-plan"
                                    name="tratamiento_id"
                                    data-prescription-treatment-select
                                    data-selected-value="{{ old('tratamiento_id', '') }}"
                                >
                                    <option value="">Sin plan asociado</option>
                                </select>
                            </div>
                            <button class="btn btn-outline btn-small prescription-treatment-load-button" type="button" data-load-treatment-medicines disabled><i class="fa-solid fa-pills" aria-hidden="true"></i><span>Cargar medicamentos del plan</span></button>
                            <p class="prescription-treatment-patient" role="status" aria-live="polite" data-prescription-treatment-status>Selecciona un paciente para consultar sus planes activos.</p>
                            @error('tratamiento_id')<small class="field-error prescription-treatment-error">{{ $message }}</small>@enderror
                        </div>
                    </section>
                    <div class="detail-heading"><h3>Medicamentos prescritos</h3><button class="btn btn-outline btn-small" type="button" data-add-row="prescription-details"><i class="fa-solid fa-plus"></i> Agregar medicamento</button></div>
                    <div id="prescription-details" class="detail-rows" data-distinct-products-list>
                        <div class="detail-row prescription-detail-row" data-prescription-row>
                            <x-product-search
                                id="prescription-product-0"
                                name="detalles[0][producto_id]"
                                field-class="prescription-field-product"
                                search-url="{{ route('recipes.products.search') }}"
                                search-label="Medicamento *"
                                search-help="Escribe el nombre del medicamento y selecciona un resultado."
                                :prescription="true"
                                :show-availability="false"
                            />
                            <div class="form-group prescription-field-dose"><label>Dosis por toma *</label><input class="form-control" name="detalles[0][unidades_por_toma]" type="number" min="0.01" step="0.01" required data-dose-amount><small>Cantidad administrada en cada toma; la frecuencia indica el intervalo entre dosis.</small><small data-dose-unit></small></div>
                            <div class="form-group prescription-field-duration"><label>Duración (días) *</label><input class="form-control" name="detalles[0][duracion_dias]" type="number" min="1" max="365" step="1" required data-treatment-duration></div>
                            <div class="form-group prescription-field-frequency"><label>Frecuencia *</label><input class="form-control" name="detalles[0][frecuencia]" maxlength="100" placeholder="Cada 8 horas" required data-prescription-frequency></div>
                            <div class="form-group prescription-field-quantity"><label data-prescribed-quantity-label>Cantidad prescrita *</label><input class="form-control" name="detalles[0][cantidad_indicada]" type="number" min="0.01" step="0.01" required data-prescribed-quantity><small data-quantity-suggestion aria-live="polite"></small><button class="btn btn-outline btn-small" type="button" data-apply-quantity-suggestion hidden>Usar sugerencia</button></div>
                            <div class="form-group detail-instructions prescription-field-instructions"><label>Indicaciones</label><input class="form-control" name="detalles[0][indicaciones]" maxlength="1000"></div>
                            <button class="icon-btn detail-remove prescription-field-remove" type="button" aria-label="Eliminar medicamento" disabled><i class="fa-solid fa-trash"></i></button>
                        </div>
                    </div>
                    <button class="btn btn-primary" type="submit"><i class="fa-solid fa-floppy-disk"></i> Guardar receta</button>
                </form>
                <template id="prescription-detail-template">
                    <div class="detail-row prescription-detail-row" data-prescription-row>
                            <x-product-search
                                id="prescription-product-template"
                                field-key="producto_id"
                                field-class="prescription-field-product"
                                search-url="{{ route('recipes.products.search') }}"
                                search-label="Medicamento *"
                                search-help="Escribe el nombre del medicamento y selecciona un resultado."
                                :prescription="true"
                                :show-availability="false"
                            />
                        <div class="form-group prescription-field-dose"><label>Dosis por toma *</label><input class="form-control" data-name="unidades_por_toma" type="number" min="0.01" step="0.01" required data-dose-amount><small>Cantidad administrada en cada toma; la frecuencia indica el intervalo entre dosis.</small><small data-dose-unit></small></div>
                        <div class="form-group prescription-field-duration"><label>Duración (días) *</label><input class="form-control" data-name="duracion_dias" type="number" min="1" max="365" step="1" required data-treatment-duration></div>
                        <div class="form-group prescription-field-frequency"><label>Frecuencia *</label><input class="form-control" data-name="frecuencia" maxlength="100" placeholder="Cada 8 horas" required data-prescription-frequency></div>
                        <div class="form-group prescription-field-quantity"><label data-prescribed-quantity-label>Cantidad prescrita *</label><input class="form-control" data-name="cantidad_indicada" type="number" min="0.01" step="0.01" required data-prescribed-quantity><small data-quantity-suggestion aria-live="polite"></small><button class="btn btn-outline btn-small" type="button" data-apply-quantity-suggestion hidden>Usar sugerencia</button></div>
                        <div class="form-group detail-instructions prescription-field-instructions"><label>Indicaciones</label><input class="form-control" data-name="indicaciones" maxlength="1000"></div>
                        <button class="icon-btn detail-remove prescription-field-remove" type="button" aria-label="Eliminar medicamento"><i class="fa-solid fa-trash"></i></button>
                    </div>
                </template>
            @endif
        </div>
    </section>
    @endif
@endsection
