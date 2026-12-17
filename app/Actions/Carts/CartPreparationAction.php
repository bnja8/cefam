<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Carts;

use App\Rules\FourDigitDate;
use App\Services\Alerts\StockAlertService;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\FefoInventoryAllocator;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\Inventory\InventoryQuantitySnapshot;
use App\Support\People\PersonName;
use App\Support\Prescriptions\MedicationFrequency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CartPreparationAction
{
    public function prepare(
        Request $request,
        AuditLogger $audit,
        FefoInventoryAllocator $allocator,
        StockAlertService $alerts,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse {
        $sedeContext = app(SedeContext::class);
        $sedeId = $sedeContext->writeSedeId();
        $requestedDetails = $request->input('detalles', []);
        if (is_array($requestedDetails)) {
            $request->merge([
                'detalles' => array_values(array_filter(
                    $requestedDetails,
                    fn ($detail) => is_array($detail) && filter_var($detail['incluir'] ?? false, FILTER_VALIDATE_BOOLEAN)
                )),
            ]);
        }
        $data = $request->validate([
            'tratamiento_id' => ['required', 'integer', 'exists:tratamientos,tratamiento_id'],
            'receta_id' => ['required', 'integer', 'exists:recetas,receta_id'],
            'fecha_preparacion' => ['required', 'bail', new FourDigitDate, 'after_or_equal:today'],
            'periodo' => ['required', 'string', 'max:50'],
            'detalles' => ['required', 'array', 'min:1', 'max:30'],
            'detalles.*.incluir' => ['required', 'accepted'],
            'detalles.*.receta_detalle_id' => ['required', 'integer', 'distinct', 'exists:receta_detalle,receta_detalle_id'],
            'detalles.*.cantidad' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);

        $prescription = DB::table('recetas')
            ->join('tratamientos', 'tratamientos.tratamiento_id', '=', 'recetas.tratamiento_id')
            ->join('pacientes', 'pacientes.rut', '=', 'tratamientos.paciente_rut')
            ->where('recetas.receta_id', $data['receta_id'])
            ->where('recetas.tratamiento_id', $data['tratamiento_id'])
            ->where('recetas.sede_id', $sedeId)
            ->where('tratamientos.sede_id', $sedeId)
            ->where('recetas.estado', 'VIGENTE')
            ->whereDate('recetas.fecha_emision', '<=', $data['fecha_preparacion'])
            ->whereDate('recetas.fecha_vencimiento', '>=', $data['fecha_preparacion'])
            ->where('tratamientos.estado', 'ACTIVO')
            ->whereDate('tratamientos.fecha_inicio', '<=', $data['fecha_preparacion'])
            ->where(fn ($query) => $query->whereNull('tratamientos.fecha_termino')->orWhereDate('tratamientos.fecha_termino', '>=', $data['fecha_preparacion']))
            ->where('pacientes.activo', true)
            ->first([
                'recetas.receta_id',
                'recetas.numero_receta',
                'tratamientos.tratamiento_id',
                'tratamientos.paciente_rut',
                'tratamientos.fecha_inicio as tratamiento_fecha_inicio',
                'tratamientos.fecha_termino as tratamiento_fecha_termino',
                PersonName::expression('pacientes', 'paciente'),
            ]);
        if (! $prescription) {
            throw ValidationException::withMessages([
                'receta_id' => 'Unidosis requiere una receta vigente, vinculada a un plan activo del paciente y de la sede.',
            ]);
        }

        $cart = DB::table('carros')->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'carros.ubicacion_id')
            ->where('carros.tipo_carro', 'UNIDOSIS')
            ->where('carros.sede_id', $sedeId)
            ->first(['carros.carro_id', 'ubicaciones.ubicacion_id']);
        if (! $cart) {
            throw ValidationException::withMessages(['receta_id' => 'No hay un Carro Unidosis configurado.']);
        }

        $preparationId = DB::transaction(function () use ($data, $audit, $allocator, $alerts, $prescription, $cart, $sedeId) {
            $activePatient = DB::table('pacientes')
                ->where('rut', $prescription->paciente_rut)
                ->where('activo', true)
                ->lockForUpdate()
                ->first(['rut']);
            $lockedTreatment = $activePatient ? DB::table('tratamientos')->where('tratamiento_id', $data['tratamiento_id'])
                ->where('paciente_rut', $activePatient->rut)
                ->where('sede_id', $sedeId)
                ->where('estado', 'ACTIVO')
                ->whereDate('fecha_inicio', '<=', $data['fecha_preparacion'])
                ->where(fn ($query) => $query->whereNull('fecha_termino')->orWhereDate('fecha_termino', '>=', $data['fecha_preparacion']))
                ->lockForUpdate()->first() : null;
            $lockedRecipe = $lockedTreatment ? DB::table('recetas')
                ->where('receta_id', $data['receta_id'])
                ->where('tratamiento_id', $data['tratamiento_id'])
                ->where('sede_id', $sedeId)
                ->where('estado', 'VIGENTE')
                ->whereDate('fecha_emision', '<=', $data['fecha_preparacion'])
                ->whereDate('fecha_vencimiento', '>=', $data['fecha_preparacion'])
                ->lockForUpdate()
                ->first() : null;
            if (! $lockedRecipe || ! $lockedTreatment || ! $activePatient) {
                throw ValidationException::withMessages(['receta_id' => 'El paciente, plan o receta ya no está activo o vigente.']);
            }
            $prescriptionDetails = DB::table('receta_detalle')
                ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
                ->where('receta_detalle.receta_id', $data['receta_id'])
                ->whereIn('receta_detalle.receta_detalle_id', array_column($data['detalles'], 'receta_detalle_id'))
                ->where('productos.activo', true)
                ->where('productos.es_controlado', false)
                ->lockForUpdate()
                ->get([
                    'receta_detalle.receta_detalle_id',
                    'receta_detalle.producto_id',
                    'receta_detalle.cantidad_indicada',
                    'receta_detalle.dosis',
                    'receta_detalle.via_administracion',
                    'receta_detalle.frecuencia',
                    'receta_detalle.horario',
                    'receta_detalle.indicaciones',
                    'productos.nombre',
                ])
                ->keyBy('receta_detalle_id');
            if ($prescriptionDetails->count() !== count($data['detalles'])) {
                throw ValidationException::withMessages([
                    'detalles' => 'Cada medicamento debe pertenecer a la receta seleccionada y estar activo y no controlado.',
                ]);
            }

            $duplicate = DB::table('preparaciones_unidosis')
                ->where('tratamiento_id', $data['tratamiento_id'])
                ->where('fecha_preparacion', $data['fecha_preparacion'])
                ->where('periodo', $data['periodo'])
                ->exists();
            if ($duplicate) {
                throw ValidationException::withMessages(['fecha_preparacion' => 'Ya existe una preparación para este tratamiento, fecha y período.']);
            }

            $preparationId = DB::table('preparaciones_unidosis')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'tratamiento_id' => $data['tratamiento_id'],
                'receta_id' => $data['receta_id'],
                'carro_id' => $cart->carro_id,
                'fecha_preparacion' => $data['fecha_preparacion'],
                'periodo' => $data['periodo'],
                'usuario_prepara_rut' => Auth::id(),
                'estado' => 'PREPARANDO',
                'sede_id' => $sedeId,
            ]);

            foreach ($data['detalles'] as $index => $detail) {
                $prescriptionDetail = $prescriptionDetails->get($detail['receta_detalle_id']);
                $dispensed = (float) DB::table('entrega_detalle')
                    ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
                    ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
                    ->where('entregas.receta_id', $data['receta_id'])
                    ->where('entregas.estado', 'CONFIRMADA')
                    ->where('lotes.producto_id', $prescriptionDetail->producto_id)
                    ->sum('entrega_detalle.cantidad');
                $prepared = (float) DB::table('preparacion_unidosis_detalle')
                    ->join('preparaciones_unidosis', 'preparaciones_unidosis.preparacion_id', '=', 'preparacion_unidosis_detalle.preparacion_id')
                    ->where('preparaciones_unidosis.receta_id', $data['receta_id'])
                    ->where('preparaciones_unidosis.estado', '<>', 'ANULADA')
                    ->where('preparacion_unidosis_detalle.receta_detalle_id', $prescriptionDetail->receta_detalle_id)
                    ->sum('preparacion_unidosis_detalle.cantidad');
                $remaining = max(0, (float) $prescriptionDetail->cantidad_indicada - $dispensed - $prepared);
                if ((float) $detail['cantidad'] > $remaining + 0.00001) {
                    throw ValidationException::withMessages([
                        "detalles.{$index}.cantidad" => 'La cantidad supera el saldo disponible de la receta: '.$remaining.'.',
                    ]);
                }
                $product = DB::table('productos')
                    ->where('producto_id', $prescriptionDetail->producto_id)
                    ->where('activo', true)
                    ->where('es_controlado', false)
                    ->lockForUpdate()
                    ->first(['producto_id', 'nombre']);
                if (! $product) {
                    throw ValidationException::withMessages(["detalles.{$index}.receta_detalle_id" => 'Los medicamentos controlados no se preparan en Unidosis.']);
                }

                $lots = $allocator->consume(
                    $product->producto_id,
                    [$cart->ubicacion_id],
                    (float) $detail['cantidad'],
                    $data['fecha_preparacion'],
                    "Stock insuficiente en el Carro Unidosis para {$product->nombre}.",
                    "detalles.{$index}.cantidad"
                );

                foreach ($lots as $lot) {
                    $detailId = DB::table('preparacion_unidosis_detalle')->insertGetId([
                        'preparacion_id' => $preparationId,
                        'receta_detalle_id' => $prescriptionDetail->receta_detalle_id,
                        'lote_id' => $lot->lote_id,
                        'cantidad' => $lot->cantidad_asignada,
                        'horario' => $prescriptionDetail->horario ?: $prescriptionDetail->frecuencia,
                    ]);
                    $labelContent = implode(' | ', array_filter([
                        'Paciente: '.$prescription->paciente,
                        'Medicamento: '.$product->nombre,
                        'Receta: '.$prescription->numero_receta,
                        'Dosis: '.($prescriptionDetail->dosis ?: 'Según indicación'),
                        'Horario: '.($prescriptionDetail->horario ?: MedicationFrequency::label($prescriptionDetail->frecuencia)),
                        'Lote: '.$lot->numero_lote,
                        'Vencimiento: '.$lot->fecha_vencimiento,
                    ]));
                    DB::table('rotulos_unidosis')->insert([
                        'preparacion_detalle_id' => $detailId,
                        'identificador' => 'UNI-'.$preparationId.'-'.$detailId,
                        'contenido_generado' => $labelContent,
                    ]);
                    DB::table('movimientos_inventario')->insert([
                        'lote_id' => $lot->lote_id,
                        'ubicacion_id' => $cart->ubicacion_id,
                        'tipo_movimiento' => 'SALIDA',
                        'sede_id' => $sedeId,
                        'cantidad' => $lot->cantidad_asignada,
                        ...InventoryQuantitySnapshot::forBaseQuantity((int) $product->producto_id, (float) $lot->cantidad_asignada),
                        'usuario_rut' => Auth::id(),
                        'referencia_tipo' => 'PREPARACION_UNIDOSIS',
                        'referencia_id' => $preparationId,
                        'observacion' => 'Preparación unidosis para '.$prescription->paciente.' según receta '.$prescription->numero_receta,
                    ]);
                    $alerts->check($lot->lote_id, $lot->ubicacion_id);
                    $alerts->checkForReplenishment($product->producto_id, (string) Auth::id(), (int) $lot->ubicacion_id);
                }
            }

            $audit->record('PREPARACION_UNIDOSIS', 'preparaciones_unidosis', $preparationId, 'EXITOSO', [
                'tratamiento_id' => $data['tratamiento_id'],
                'receta_id' => $data['receta_id'],
                'fecha_preparacion' => $data['fecha_preparacion'],
                'periodo' => $data['periodo'],
            ]);

            return $preparationId;
        });

        if ($request->routeIs('api.v1.*') || $request->expectsJson()) {
            $publicId = app(SedeContext::class)->scope(DB::table('preparaciones_unidosis'))->where('preparacion_id', $preparationId)->value('public_id');

            return response()->json(['data' => [
                'preparacion_id' => $preparationId,
                'public_id' => $publicId,
                'confirmation_url' => $recordAccess->signedRoute(
                    'api.v1.carts.unidosis.confirm',
                    'unidosis',
                    $publicId,
                    ['preparationPublicId' => $publicId],
                    $request
                ),
                'message' => 'Preparacion creada; el stock se desconto por FEFO y se generaron los rotulos.',
            ]], 201);
        }

        return redirect()->route('carts.unidosis.index')->with('status', 'Preparacion creada; el stock se desconto por FEFO y se generaron los rotulos.');
    }
}
