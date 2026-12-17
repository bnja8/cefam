{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
    @if ($screen === 'deliveries')
    <section class="card" id="entregas-recientes" data-print-status-scope>
        <div class="card-header"><h2 class="card-title"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Consultar entregas recientes</h2></span></div>
        <div class="card-body">
            <form action="{{ route('dispensations.deliveries') }}" method="get" class="form-grid" data-live-search>
                <div class="form-group form-span"><label for="buscar-entrega">Buscar entrega</label><input class="form-control" id="buscar-entrega" name="buscar" value="{{ $filters['buscar'] ?? '' }}" placeholder="Paciente, RUT, producto, responsable u orden"></div>
                <div class="form-group"><label for="fecha-entrega">Fecha específica</label><input class="form-control" id="fecha-entrega" name="fecha" type="date" value="{{ $filters['fecha'] ?? '' }}"></div>
                <div class="form-group"><label for="desde-entrega">Desde</label><input class="form-control" id="desde-entrega" name="desde" type="date" value="{{ $filters['desde'] ?? '' }}"></div>
                <div class="form-group"><label for="hasta-entrega">Hasta</label><input class="form-control" id="hasta-entrega" name="hasta" type="date" value="{{ $filters['hasta'] ?? '' }}"></div>
                <div class="form-group"><label for="estado-entrega">Estado</label><select class="form-control" id="estado-entrega" name="estado"><option value="" @selected($filters['estado'] === null)>Todos</option><option value="CONFIRMADA" @selected($filters['estado'] === 'CONFIRMADA')>Confirmada</option><option value="PENDIENTE" @selected($filters['estado'] === 'PENDIENTE')>Pendiente</option><option value="RECHAZADA" @selected($filters['estado'] === 'RECHAZADA')>Rechazada</option><option value="ANULADA" @selected($filters['estado'] === 'ANULADA')>Anulada</option></select></div>
                <div class="form-actions"><button class="btn btn-primary" type="submit"><i class="fa-solid fa-magnifying-glass"></i> Buscar</button><a class="btn btn-outline" href="{{ route('dispensations.deliveries') }}">Limpiar</a></div>
            </form>
        </div>
        <div class="table-responsive">
            <table class="data-table searchable-table dispensation-delivery-table">
                <thead>
                    <tr>
                        <th scope="col">Fecha y hora</th>
                        <th scope="col">N° orden</th>
                        <th scope="col">Paciente</th>
                        <th scope="col">RUT</th>
                        <th scope="col">Persona que retira</th>
                        <th scope="col">Responsable</th>
                        <th scope="col">Estado</th>
                        <th scope="col">Acciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($deliveries as $delivery)
                        <tr>
                            <td>
                                {{ \Illuminate\Support\Carbon::parse($delivery->fecha_hora)->format('d/m/Y H:i') }}
                                <small class="table-subtitle">{{ $delivery->es_sos ? 'Tratamiento SOS' : 'Dispensación de receta' }}</small>
                            </td>
                            <td><strong>{{ $delivery->numero_orden ?: 'Sin orden vinculada' }}</strong></td>
                            <td class="delivery-history-patient">{{ $delivery->paciente }}</td>
                            <td>{{ $delivery->rut }}</td>
                            <td>{{ $delivery->persona_autorizada ?: 'Paciente' }}</td>
                            <td>{{ $delivery->responsable }}</td>
                            <td><span class="badge {{ $delivery->estado === 'CONFIRMADA' ? 'badge-success' : ($delivery->estado === 'PENDIENTE' ? 'badge-warning' : 'badge-danger') }}">{{ $delivery->estado }}</span></td>
                            <td class="delivery-history-actions">
                                @if (isset($delivery->receipt_url))
                                    <button class="btn btn-outline btn-small" type="button" data-print-order-url="{{ $delivery->receipt_url }}" aria-label="Imprimir el comprobante {{ $delivery->numero_orden }}"><i class="fa-solid fa-receipt" aria-hidden="true"></i> Imprimir comprobante</button>
                                @elseif ($delivery->orden_entrega_id)
                                    <span class="person-card-unavailable">Comprobante no disponible</span>
                                @else
                                    <span class="person-card-unavailable">Sin orden disponible</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="empty-state">No se encontraron entregas. Prueba con otros términos de búsqueda o filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <p class="muted" data-print-status aria-live="polite" hidden></p>
        <x-record-pagination :paginator="$deliveries" />
    </section>
    @endif
