{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
@extends('layouts.app')
@section('content')
    <style data-delivery-order-page-size>
        @page delivery-order {
            size: 210mm 154mm;
            margin: 0;
        }
        @page {
            size: 210mm 154mm;
            margin: 0;
        }
        @media print {
            .delivery-order-screen-header { display: none !important; }
        }
    </style>

    <div class="delivery-order-screen-header">
        <x-page-header :title="$order->es_sos ? 'Tratamiento SOS' : 'Receta Médica'" description="Comprobante imprimible de la dispensación">
            <x-slot:actions>
                <button class="btn btn-primary label-page-action" type="button" data-page-print><i class="fa-solid fa-print"></i> Imprimir Orden</button>
                <button class="btn btn-outline label-page-action" type="button" data-window-close>Cerrar</button>
            </x-slot:actions>
        </x-page-header>
    </div>

    <article class="delivery-order-print-sheet" data-delivery-order-receipt data-page-width-mm="210">
        <header class="delivery-order-print-header">
            <span class="delivery-order-print-icon" aria-hidden="true"><img src="{{ asset('icono.jpg') }}" alt=""></span>
            <div>
                <h1>{{ $order->es_sos ? 'Dispensación de tratamiento SOS' : 'Receta Médica' }}</h1>
                <p>CESFAM Central · Atención Primaria de Salud · Operación auditada</p>
            </div>
        </header>

        <section class="delivery-order-print-summary" aria-label="Datos de la dispensación">
            <div><span>N.º orden entrega</span><strong>{{ $order->numero_orden }}</strong></div>
            <div><span>{{ $order->es_sos ? 'Tipo de dispensación' : 'Folio receta cotejada' }}</span><strong>{{ $order->es_sos ? 'Tratamiento SOS' : ($order->numero_receta ?: 'Sin folio') }}</strong></div>
            <div><span>Sede de dispensación</span><strong>{{ $order->sede_nombre ?: 'Sede registrada' }}</strong></div>
            <div><span>Fecha y hora despacho</span><strong>{{ \Illuminate\Support\Carbon::parse($order->fecha_hora)->format('d/m/Y H:i') }}</strong></div>
        </section>

        <section class="delivery-order-print-patient" aria-label="Paciente y persona que retira">
            <div><span>Paciente titular</span><strong>{{ $order->paciente }} ({{ $order->rut }})</strong></div>
            <div>
                <span>Persona que retira</span>
                <strong>
                    @if ($order->es_sos)
                        SOS
                    @elseif ($order->persona_autorizada)
                        {{ $order->persona_autorizada }}{{ $order->persona_autorizada_rut ? ' ('.$order->persona_autorizada_rut.')' : '' }}
                    @else
                        Paciente
                    @endif
                </strong>
            </div>
        </section>

        <div class="delivery-order-print-table-wrap">
            <table class="delivery-order-print-table" aria-label="Medicamentos entregados">
                <thead>
                    <tr>
                        <th scope="col">Medicamento / Insumo</th>
                        <th scope="col">Lote FEFO</th>
                        <th scope="col">Vencimiento</th>
                        <th scope="col">Prescrito / entregado</th>
                        <th scope="col">Duración</th>
                        <th scope="col">Dosis / Frecuencia</th>
                        <th scope="col">Indicaciones</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($details as $detail)
                        <tr>
                            <td><strong>{{ $detail->producto }}</strong></td>
                            <td>{{ $detail->numero_lote ?: '—' }}</td>
                            <td>{{ \Illuminate\Support\Carbon::parse($detail->fecha_vencimiento)->format('d/m/Y') }}</td>
                            <td>
                                @if ($detail->cantidad_prescrita !== null)
                                    <strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad_prescrita) }} prescritas</strong>
                                    <span>· {{ \App\Support\Formatting\NumberFormat::format($detail->cantidad) }} {{ $detail->unidad_base_codigo }} entregadas</span>
                                @else
                                    <strong>{{ \App\Support\Formatting\NumberFormat::format($detail->cantidad) }} {{ $detail->unidad_base_codigo }}</strong>
                                @endif
                            </td>
                            <td>{{ $detail->duracion_dias ? $detail->duracion_dias.' días' : '—' }}</td>
                            <td>{{ $detail->dosis ?: 'Según pauta individual registrada' }} · {{ \App\Support\Prescriptions\MedicationFrequency::label($detail->horario) }}</td>
                            <td>{{ $detail->indicaciones ?: 'Entrega conforme a indicación registrada.' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7">No hay productos registrados en esta dispensación.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <footer class="delivery-order-print-footer">
            <span>Dispensación confirmada por <strong>{{ $order->responsable }}</strong></span>
            <strong>Mantener los medicamentos fuera del alcance de los niños.</strong>
        </footer>
    </article>
@endsection
