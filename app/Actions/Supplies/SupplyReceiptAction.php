<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Supplies;

use App\Rules\FourDigitDate;
use App\Rules\FourDigitDateTime;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryKardexService;
use App\Services\Inventory\InventoryQuantityConverter;
use App\Services\Alerts\StockAlertService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Services\Supplies\ReceiptResolutionWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SupplyReceiptAction
{
    public function receive(
        Request $request,
        AuditLogger $audit,
        StockAlertService $alerts,
        InventoryQuantityConverter $quantityConverter,
        InventoryKardexService $kardex,
        RecordAccessService $recordAccess,
        ReceiptResolutionWriter $resolutionWriter
    ): RedirectResponse|JsonResponse {
        $this->authorizeSupplyOperation($audit, 'supplies.receive', 'remesas');
        $sedeId = app(SedeContext::class)->writeSedeId();
        $data = $request->validate([
            'codigo_remesa' => ['required', 'string', 'max:100', Rule::unique('remesas', 'codigo_remesa')->where('sede_id', $sedeId)],
            'origen' => ['required', 'string', 'max:150'],
            'fecha_recepcion' => ['required', 'bail', new FourDigitDateTime(), 'before_or_equal:now'],
            'solicitud_id' => ['nullable', 'integer', Rule::exists('solicitudes_reposicion', 'solicitud_id')->where('sede_id', $sedeId)],
            'orden_compra' => ['nullable', 'string', 'max:100'],
            'documento_factura_guia' => ['nullable', 'string', 'max:150'],
            'observaciones' => ['nullable', 'string', 'max:4000'],
            'justificacion_sin_solicitud' => ['required_without:solicitud_id', 'nullable', 'string', 'max:2000'],
            'autoriza_sin_solicitud' => ['required_without:solicitud_id', Rule::in(['yes', 'on', '1', 1, true, 'true'])],
            'documentos' => ['required_without:solicitud_id', 'nullable', 'array', 'max:10'],
            'documentos.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            'revision_tecnica' => ['required', 'array'],
            'revision_tecnica.producto_presentacion' => ['required', 'boolean'],
            'revision_tecnica.etiqueta' => ['required', 'boolean'],
            'revision_tecnica.lote_vencimiento' => ['required', 'boolean'],
            'revision_tecnica.cantidad' => ['required', 'boolean'],
            'revision_tecnica.integridad_envase' => ['required', 'boolean'],
            'revision_tecnica.embalaje' => ['required', 'boolean'],
            'revision_tecnica.documentacion' => ['required', 'boolean'],
            'revision_tecnica.transporte' => ['required', 'boolean'],
            'revision_tecnica.cadena_frio' => ['required', 'boolean'],
            'detalles' => ['required', 'array', 'min:1', 'max:100'],
            'detalles.*.producto_id' => ['required', 'integer', Rule::exists('productos', 'producto_id')->where('activo', true)],
            'detalles.*.ubicacion_id' => ['required', 'integer', Rule::exists('ubicaciones', 'ubicacion_id')->where('sede_id', $sedeId)],
            'detalles.*.numero_lote' => ['required', 'string', 'max:100'],
            'detalles.*.fecha_fabricacion' => ['nullable', 'bail', new FourDigitDate(), 'before_or_equal:today', 'before:detalles.*.fecha_vencimiento'],
            'detalles.*.fecha_vencimiento' => ['required', 'bail', new FourDigitDate()],
            'detalles.*.cantidad' => ['nullable', 'numeric', 'decimal:0,2', 'gt:0', 'required_without_all:detalles.*.cantidad_envases,detalles.*.unidades_sueltas'],
            'detalles.*.presentacion_id' => ['nullable', 'integer', 'exists:presentaciones_producto,presentacion_id'],
            'detalles.*.cantidad_envases' => ['nullable', 'integer', 'gte:0'],
            'detalles.*.unidades_por_envase' => ['nullable', 'numeric', 'decimal:0,4', 'gt:0'],
            'detalles.*.unidades_sueltas' => ['nullable', 'numeric', 'decimal:0,2', 'gte:0'],
            'detalles.*.cantidad_rechazada' => ['nullable', 'numeric', 'decimal:0,2', 'gte:0'],
            'detalles.*.motivo_rechazo' => ['nullable', 'string', 'max:500'],
            'detalles.*.cantidad_cuarentena' => ['nullable', 'numeric', 'decimal:0,2', 'gte:0'],
            'detalles.*.motivo_cuarentena' => ['nullable', 'string', 'max:500'],
            'detalles.*.cantidad_despachada_documento' => ['nullable', 'numeric', 'decimal:0,2', 'gte:0'],
            'detalles.*.tipo_incidencia' => ['nullable', Rule::in(['PRODUCTO_EQUIVOCADO', 'DANADO', 'SOSPECHOSO', 'VIDA_UTIL_INSUFICIENTE', 'OTRA'])],
            'detalles.*.incidencia_resolucion' => ['nullable', 'string', 'max:2000'],
        ]);
        if (empty($data['solicitud_id'])) {
            $this->authorizeSupplyOperation($audit, 'supplies.receive.unlinked', 'remesas');
        }

        $lineKeys = array_map(
            // Transforma cada elemento de la colección.
            fn ($detail) => $detail['producto_id'].'|'.mb_strtolower(trim($detail['numero_lote'])),
            $data['detalles']
        );
        if (count($lineKeys) !== count(array_unique($lineKeys))) {
            throw ValidationException::withMessages(['detalles' => 'Un mismo producto y lote solo puede aparecer una vez por remesa.']);
        }
        foreach ($data['detalles'] as $index => $detail) {
            $rejectedQuantity = (float) ($detail['cantidad_rechazada'] ?? 0);
            if ($rejectedQuantity > 0 && trim((string) ($detail['motivo_rechazo'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    "detalles.$index.motivo_rechazo" => 'Indica el motivo de rechazo para dejar trazabilidad del control de calidad.',
                ]);
            }
            if (! empty($detail['tipo_incidencia']) && trim((string) ($detail['incidencia_resolucion'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    "detalles.$index.incidencia_resolucion" => 'Describe la incidencia y su resolución.',
                ]);
            }
        }

        $uploadedDocuments = $request->file('documentos', []);
        $storedDocumentPaths = [];
        try {
            $shipmentId = DB::transaction(function () use ($data, $audit, $alerts, $quantityConverter, $kardex, $sedeId, $uploadedDocuments, $resolutionWriter, &$storedDocumentPaths) {
            foreach ($data['detalles'] as $index => $detail) {
                $snapshot = $quantityConverter->resolve($detail, "detalles.$index");
                $rejectedQuantity = (float) ($detail['cantidad_rechazada'] ?? 0);
                $quarantinedQuantity = (float) ($detail['cantidad_cuarentena'] ?? 0);
                if ($detail['fecha_vencimiento'] < today()->toDateString()) {
                    $rejectedQuantity = $snapshot['base_quantity'];
                    $detail['motivo_rechazo'] = $detail['motivo_rechazo'] ?? 'Lote vencido al momento de la recepción.';
                    $quarantinedQuantity = 0;
                }
                if ($rejectedQuantity > $snapshot['base_quantity']) {
                    throw ValidationException::withMessages([
                        "detalles.$index.cantidad_rechazada" => 'La cantidad rechazada no puede superar la cantidad total convertida a unidad base.',
                    ]);
                }
                if ($quarantinedQuantity > $snapshot['base_quantity'] - $rejectedQuantity) {
                    throw ValidationException::withMessages([
                        "detalles.$index.cantidad_cuarentena" => 'La cantidad en cuarentena no puede superar la cantidad conforme no rechazada.',
                    ]);
                }
                if ($rejectedQuantity > 0 && trim((string) ($detail['motivo_rechazo'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        "detalles.$index.motivo_rechazo" => 'Indica el motivo de rechazo para dejar trazabilidad del control de calidad.',
                    ]);
                }
                if ($quarantinedQuantity > 0 && trim((string) ($detail['motivo_cuarentena'] ?? '')) === '') {
                    throw ValidationException::withMessages([
                        "detalles.$index.motivo_cuarentena" => 'Indica el motivo de cuarentena.',
                    ]);
                }
                $data['detalles'][$index]['quantity_snapshot'] = $snapshot;
                $data['detalles'][$index]['cantidad_rechazada'] = $rejectedQuantity;
                $data['detalles'][$index]['cantidad_cuarentena'] = $quarantinedQuantity;
                $data['detalles'][$index]['motivo_rechazo'] = $detail['motivo_rechazo'] ?? null;
            }

            $reorderRequest = null;
            if (! empty($data['solicitud_id'])) {
                $reorderRequest = DB::table('solicitudes_reposicion')
                    ->where('solicitud_id', $data['solicitud_id'])
                    ->where('sede_id', $sedeId)
                    ->lockForUpdate()
                    ->first(['solicitud_id', 'estado']);
                if (! $reorderRequest || ! in_array($reorderRequest->estado, ['AUTORIZADA', 'PARCIALMENTE_ATENDIDA'], true)) {
                    throw ValidationException::withMessages([
                        'solicitud_id' => 'La solicitud no está autorizada o ya fue atendida, rechazada o cancelada.',
                    ]);
                }

                $requestedLines = DB::table('solicitud_reposicion_detalle')
                    ->where('solicitud_id', $reorderRequest->solicitud_id)
                    ->lockForUpdate()
                    ->get(['producto_id', 'cantidad_solicitada', 'cantidad_aprobada', 'vida_util_minima_dias'])
                    ->keyBy('producto_id');
                $receivedProductIds = collect($data['detalles'])->pluck('producto_id')->unique();
                if ($receivedProductIds->contains(function ($productId) use ($requestedLines, $data): bool {
                    if ($requestedLines->has($productId)) {
                        return false;
                    }

                    return ! collect($data['detalles'])->contains(fn ($detail) =>
                        (int) $detail['producto_id'] === (int) $productId
                        && ($detail['tipo_incidencia'] ?? null) === 'PRODUCTO_EQUIVOCADO'
                    );
                })) {
                    throw ValidationException::withMessages([
                        'detalles' => 'Un producto no solicitado solo puede registrarse como discrepancia de producto equivocado y no puede aceptarse.',
                    ]);
                }

                $receivedQuantities = DB::table('remesa_detalle')
                    ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id')
                    ->where('remesas.solicitud_id', $reorderRequest->solicitud_id)
                    ->where('remesas.sede_id', $sedeId)
                    ->groupBy('remesa_detalle.producto_id')
                    ->selectRaw('remesa_detalle.producto_id, SUM(COALESCE(remesa_detalle.cantidad_aceptada, remesa_detalle.cantidad)) as cantidad_recibida')
                    ->pluck('cantidad_recibida', 'producto_id');
                $incomingQuantities = [];
                foreach ($data['detalles'] as $index => $detail) {
                    $productId = (int) $detail['producto_id'];
                    $snapshot = $detail['quantity_snapshot'];
                    $physicalQuantity = (float) $snapshot['base_quantity'];
                    $requestedLine = $requestedLines->get($productId);
                    if (! $requestedLine) {
                        if (round((float) $detail['cantidad_rechazada'] + (float) $detail['cantidad_cuarentena'], 2) < round($physicalQuantity, 2)) {
                            throw ValidationException::withMessages([
                                "detalles.$index.cantidad_rechazada" => 'Un producto equivocado debe rechazarse o quedar íntegramente en cuarentena.',
                            ]);
                        }
                        $data['detalles'][$index]['cantidad_aceptada_calculada'] = 0;
                        $data['detalles'][$index]['cantidad_excedente'] = 0;
                        continue;
                    }

                    $minimumShelfLife = (int) ($requestedLine->vida_util_minima_dias ?? 0);
                    $daysRemaining = \Illuminate\Support\Carbon::parse($detail['fecha_vencimiento'])->startOfDay()
                        ->diffInDays(today(), false) * -1;
                    $insufficientShelfLife = $minimumShelfLife > 0 && $daysRemaining < $minimumShelfLife;
                    if (($detail['tipo_incidencia'] ?? null) === 'VIDA_UTIL_INSUFICIENTE' || $insufficientShelfLife) {
                        $data['detalles'][$index]['cantidad_rechazada'] = $physicalQuantity;
                        $data['detalles'][$index]['cantidad_cuarentena'] = 0;
                        $data['detalles'][$index]['motivo_rechazo'] = $detail['incidencia_resolucion']
                            ?? "Vida útil restante inferior al mínimo acordado de {$minimumShelfLife} días.";
                    }
                    if (($detail['tipo_incidencia'] ?? null) === 'PRODUCTO_EQUIVOCADO'
                        && round((float) $data['detalles'][$index]['cantidad_rechazada'] + (float) $data['detalles'][$index]['cantidad_cuarentena'], 2) < round($physicalQuantity, 2)) {
                        throw ValidationException::withMessages([
                            "detalles.$index.cantidad_rechazada" => 'Un producto equivocado debe rechazarse o quedar íntegramente en cuarentena.',
                        ]);
                    }
                    $availableQuantity = $detail['quantity_snapshot']['base_quantity']
                        - (float) $data['detalles'][$index]['cantidad_rechazada']
                        - (float) $data['detalles'][$index]['cantidad_cuarentena'];
                    $alreadyReceived = (float) $receivedQuantities->get($productId, 0)
                        + (float) ($incomingQuantities[$productId] ?? 0);
                    $approvedQuantity = (float) ($requestedLine->cantidad_aprobada ?? $requestedLine->cantidad_solicitada);
                    $acceptedQuantity = ($detail['tipo_incidencia'] ?? null) === 'PRODUCTO_EQUIVOCADO'
                        ? 0
                        : min($availableQuantity, max(0, $approvedQuantity - $alreadyReceived));
                    $data['detalles'][$index]['cantidad_aceptada_calculada'] = $acceptedQuantity;
                    $data['detalles'][$index]['cantidad_excedente'] = max(0, $availableQuantity - $acceptedQuantity);
                    $incomingQuantities[$productId] = ($incomingQuantities[$productId] ?? 0) + $acceptedQuantity;

                }

                $requestWillBeComplete = $requestedLines->every(function (object $line, int|string $productId) use ($receivedQuantities, $incomingQuantities): bool {
                    $received = (float) $receivedQuantities->get($productId, 0)
                        + (float) ($incomingQuantities[$productId] ?? 0);

                    return round($received, 2) >= round((float) ($line->cantidad_aprobada ?? $line->cantidad_solicitada), 2);
                });
            } else {
                $requestWillBeComplete = false;
                foreach ($data['detalles'] as $index => $detail) {
                    $availableQuantity = $detail['quantity_snapshot']['base_quantity']
                        - (float) $detail['cantidad_rechazada']
                        - (float) $detail['cantidad_cuarentena'];
                    if (($detail['tipo_incidencia'] ?? null) === 'PRODUCTO_EQUIVOCADO') {
                        if (round((float) $detail['cantidad_rechazada'] + (float) $detail['cantidad_cuarentena'], 2)
                            < round((float) $detail['quantity_snapshot']['base_quantity'], 2)) {
                            throw ValidationException::withMessages([
                                "detalles.$index.cantidad_rechazada" => 'Un producto equivocado debe rechazarse o quedar íntegramente en cuarentena.',
                            ]);
                        }
                        $availableQuantity = 0;
                    }
                    $data['detalles'][$index]['cantidad_aceptada_calculada'] = $availableQuantity;
                    $data['detalles'][$index]['cantidad_excedente'] = 0;
                }
            }

            $acceptedTotal = collect($data['detalles'])->sum('cantidad_aceptada_calculada');
            $rejectedTotal = collect($data['detalles'])->sum('cantidad_rechazada');
            $quarantineTotal = collect($data['detalles'])->sum('cantidad_cuarentena');
            $excessTotal = collect($data['detalles'])->sum('cantidad_excedente');
            $receiptState = $quarantineTotal > 0
                ? 'EN_CUARENTENA'
                : ($acceptedTotal <= 0 && $rejectedTotal > 0
                    ? 'RECHAZADA'
                    : (($rejectedTotal > 0 || $excessTotal > 0)
                        ? 'ACEPTADA_CON_OBSERVACIONES'
                        : (! $requestWillBeComplete && $reorderRequest ? 'PARCIALMENTE_ACEPTADA' : 'FINALIZADA')));

            $shipmentId = DB::table('remesas')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'codigo_remesa' => $data['codigo_remesa'],
                'origen' => $data['origen'],
                'fecha_recepcion' => $data['fecha_recepcion'],
                'solicitud_id' => $data['solicitud_id'] ?? null,
                'usuario_rut' => Auth::id(),
                'sede_id' => $sedeId,
                'estado_recepcion' => $receiptState,
                'orden_compra' => isset($data['orden_compra']) ? trim($data['orden_compra']) : null,
                'documento_factura_guia' => isset($data['documento_factura_guia']) ? trim($data['documento_factura_guia']) : null,
                'observaciones' => isset($data['observaciones']) ? trim($data['observaciones']) : null,
                'justificacion_sin_solicitud' => empty($data['solicitud_id']) ? trim($data['justificacion_sin_solicitud']) : null,
                'usuario_autoriza_sin_solicitud_rut' => empty($data['solicitud_id']) ? Auth::id() : null,
                'fecha_autorizacion_sin_solicitud' => empty($data['solicitud_id']) ? now() : null,
                'usuario_verifica_rut' => Auth::id(),
                'revision_tecnica' => json_encode($data['revision_tecnica'], JSON_THROW_ON_ERROR),
            ]);

            foreach ($data['detalles'] as $index => $detail) {
                $rejectedQuantity = (float) $detail['cantidad_rechazada'];
                $quarantinedQuantity = (float) $detail['cantidad_cuarentena'];
                $quantitySnapshot = $detail['quantity_snapshot'];
                $acceptedQuantity = (float) $detail['cantidad_aceptada_calculada'];
                $excessQuantity = (float) $detail['cantidad_excedente'];
                $location = DB::table('ubicaciones')
                    ->where('ubicacion_id', $detail['ubicacion_id'])
                    ->where('sede_id', $sedeId)
                    ->lockForUpdate()
                    ->first(['ubicacion_id']);
                if (! $location) {
                    throw ValidationException::withMessages([
                        'detalles' => 'Una de las ubicaciones seleccionadas ya no está disponible.',
                    ]);
                }
                $locationId = (int) $location->ubicacion_id;
                $productIsActive = DB::table('productos')->where('producto_id', $detail['producto_id'])
                    ->where('activo', true)->lockForUpdate()->first(['producto_id']);
                if (! $productIsActive) {
                    throw ValidationException::withMessages([
                        'detalles' => 'No se puede recibir stock de un producto inactivo.',
                    ]);
                }

                $lotId = DB::table('lotes')
                    ->where('producto_id', $detail['producto_id'])
                    ->where('numero_lote', $detail['numero_lote'])
                    ->lockForUpdate()
                    ->value('lote_id');
                if ($lotId) {
                    $existingLot = DB::table('lotes')->where('lote_id', $lotId)
                        ->first(['fecha_fabricacion', 'fecha_vencimiento', 'estado']);
                    if ($existingLot->estado !== 'ACTIVO') {
                        throw ValidationException::withMessages([
                            'detalles' => "El lote {$detail['numero_lote']} está inactivo y no puede recibir nuevas existencias.",
                        ]);
                    }
                    if ($existingLot->fecha_vencimiento !== $detail['fecha_vencimiento']) {
                        throw ValidationException::withMessages([
                            'detalles' => "El lote {$detail['numero_lote']} ya existe con otra fecha de vencimiento.",
                        ]);
                    }
                    $manufacturingDate = $detail['fecha_fabricacion'] ?? null;
                    if ($existingLot->fecha_fabricacion && $manufacturingDate && $existingLot->fecha_fabricacion !== $manufacturingDate) {
                        throw ValidationException::withMessages([
                            "detalles.$index.fecha_fabricacion" => 'La fecha de fabricación no coincide con la registrada para este lote.',
                        ]);
                    }
                    $manufacturingDate = $manufacturingDate ?? $existingLot->fecha_fabricacion;
                    if (! $existingLot->fecha_fabricacion && $manufacturingDate) {
                        DB::table('lotes')->where('lote_id', $lotId)->update([
                            'fecha_fabricacion' => $manufacturingDate,
                        ]);
                    }
                } else {
                    $manufacturingDate = $detail['fecha_fabricacion'] ?? null;
                    $lotId = DB::table('lotes')->insertGetId([
                        'public_id' => (string) Str::uuid(),
                        'producto_id' => $detail['producto_id'],
                        'numero_lote' => $detail['numero_lote'],
                        'fecha_fabricacion' => $manufacturingDate,
                        'fecha_vencimiento' => $detail['fecha_vencimiento'],
                        'fecha_recepcion' => $data['fecha_recepcion'],
                        'estado' => 'ACTIVO',
                    ]);
                }
                $data['detalles'][$index]['fecha_fabricacion'] = $manufacturingDate;

                $receiptDetailId = DB::table('remesa_detalle')->insertGetId([
                    'remesa_id' => $shipmentId,
                    'lote_id' => $lotId,
                    'producto_id' => $detail['producto_id'],
                    'numero_lote' => $detail['numero_lote'],
                    'fecha_fabricacion' => $manufacturingDate,
                    'fecha_vencimiento' => $detail['fecha_vencimiento'],
                    'cantidad' => $quantitySnapshot['base_quantity'],
                    'cantidad_aceptada' => $acceptedQuantity,
                    'cantidad_rechazada' => $rejectedQuantity,
                    'motivo_rechazo' => $rejectedQuantity > 0 ? trim($detail['motivo_rechazo']) : null,
                    'cantidad_despachada_documento' => $detail['cantidad_despachada_documento'] ?? null,
                    'cantidad_cuarentena' => $quarantinedQuantity,
                    'cantidad_excedente' => $excessQuantity,
                    'ubicacion_destino_id' => $locationId,
                    'resultado_revision' => $rejectedQuantity > 0
                        ? ($acceptedQuantity > 0 || $quarantinedQuantity > 0 ? 'OBSERVADO' : 'RECHAZADO')
                        : ($quarantinedQuantity > 0 ? 'CUARENTENA' : ($excessQuantity > 0 ? 'EXCEDENTE' : 'ACEPTADO')),
                    'motivo_cuarentena' => $quarantinedQuantity > 0 ? trim($detail['motivo_cuarentena']) : null,
                    ...$quantityConverter->remesaDetailSnapshot($quantitySnapshot),
                ]);
                $receiptDetail = DB::table('remesa_detalle')
                    ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id')
                    ->where('remesa_detalle.remesa_detalle_id', $receiptDetailId)
                    ->where('remesas.remesa_id', $shipmentId)
                    ->where('remesas.sede_id', $sedeId)
                    ->lockForUpdate()
                    ->first([
                        'remesa_detalle.remesa_detalle_id',
                        'remesa_detalle.remesa_id',
                    ]);
                if (! $receiptDetail) {
                    throw new RuntimeException('No se pudo verificar la remesa asociada al detalle recién recibido.');
                }

                $stockMovementId = null;
                if ($acceptedQuantity > 0) {
                    $inventory = DB::table('inventario')
                        ->where('lote_id', $lotId)
                        ->where('ubicacion_id', $locationId)
                        ->lockForUpdate()
                        ->first();
                    if ($inventory && (float) $inventory->cantidad <= 0) {
                        $kardex->archiveEmptyInventory(
                            (int) $inventory->inventario_id,
                            (string) Auth::id(),
                            'REMESA',
                            (int) $shipmentId,
                            $data['codigo_remesa']
                        );
                        $inventory = null;
                    }
                    if ($inventory) {
                        DB::table('inventario')->where('inventario_id', $inventory->inventario_id)->increment('cantidad', $acceptedQuantity);
                    } else {
                        DB::table('inventario')->insert([
                            'lote_id' => $lotId,
                            'ubicacion_id' => $locationId,
                            'cantidad' => $acceptedQuantity,
                        ]);
                    }

                    $stockMovementId = DB::table('movimientos_inventario')->insertGetId([
                        'lote_id' => $lotId,
                        'ubicacion_id' => $locationId,
                        'tipo_movimiento' => 'RECEPCION',
                        'cantidad' => $acceptedQuantity,
                        ...$quantityConverter->movementSnapshot($quantitySnapshot),
                        'usuario_rut' => Auth::id(),
                        'referencia_tipo' => 'REMESA',
                        'referencia_id' => $shipmentId,
                        'sede_id' => $sedeId,
                        'observacion' => 'Recepción '.$data['codigo_remesa'],
                    ]);
                    $kardex->archiveEmptyInventoryRowsForProductAtLocation(
                        (int) $detail['producto_id'],
                        $locationId,
                        (string) Auth::id(),
                        'REMESA',
                        (int) $shipmentId,
                        $data['codigo_remesa'],
                        'RECEPCION_OTRO_LOTE',
                        'Fila de inventario agotada archivada al ingresar otro lote en la misma ubicación.'
                    );
                    $alerts->check($lotId, $locationId);
                }

                foreach ([
                    'ACEPTADA' => [$acceptedQuantity, 'Cantidad aceptada y liberada a existencias.'],
                    'RECHAZADA' => [$rejectedQuantity, $detail['motivo_rechazo'] ?? 'Cantidad rechazada durante la recepción.'],
                    'CUARENTENA' => [$quarantinedQuantity, $detail['motivo_cuarentena'] ?? 'Cantidad segregada para evaluación técnica.'],
                    'EXCEDENTE' => [$excessQuantity, $detail['incidencia_resolucion'] ?? 'Cantidad superior al saldo autorizado; pendiente de resolución.'],
                ] as $decision => [$decisionQuantity, $decisionReason]) {
                    if ($decisionQuantity <= 0) {
                        continue;
                    }
                    $resolutionWriter->insertForDetail($receiptDetail, [
                        'decision' => $decision,
                        'cantidad' => $decisionQuantity,
                        'motivo' => trim($decisionReason),
                        'usuario_rut' => Auth::id(),
                        'movimiento_id' => $decision === 'ACEPTADA' ? $stockMovementId : null,
                    ]);
                }
            }

            foreach ($uploadedDocuments as $document) {
                $path = $document->store('recepcion-documentos', 'local');
                if (! is_string($path)) {
                    throw new \RuntimeException('No se pudo guardar un documento adjunto de la recepción.');
                }
                $storedDocumentPaths[] = $path;
                DB::table('documentos_remesa')->insert([
                    'remesa_id' => $shipmentId,
                    'nombre_original' => $document->getClientOriginalName(),
                    'ruta' => $path,
                    'mime' => $document->getMimeType() ?? 'application/octet-stream',
                    'bytes' => $document->getSize() ?? 0,
                    'usuario_rut' => Auth::id(),
                ]);
            }

            if ($reorderRequest) {
                DB::table('solicitudes_reposicion')->where('solicitud_id', $data['solicitud_id'])->update([
                    'estado' => $requestWillBeComplete ? 'ATENDIDA' : 'PARCIALMENTE_ATENDIDA',
                ]);
            }

            $audit->record('RECEPCION_REMESA', 'remesas', $shipmentId, 'EXITOSO', [
                'codigo_remesa' => $data['codigo_remesa'],
                'lineas' => count($data['detalles']),
                'cantidad_aceptada' => $acceptedTotal,
                'cantidad_rechazada' => $rejectedTotal,
                'cantidad_cuarentena' => $quarantineTotal,
                'cantidad_excedente' => $excessTotal,
                'estado_recepcion' => $receiptState,
            ]);

            return $shipmentId;
            });
        } catch (Throwable $exception) {
            if ($storedDocumentPaths !== []
                && ! Storage::disk('local')->delete($storedDocumentPaths)) {
                Log::critical('Receipt rollback could not remove all partially uploaded documents.', [
                    'paths' => $storedDocumentPaths,
                ]);
                throw new RuntimeException(
                    'La recepción fue revertida, pero no se pudieron eliminar los documentos parciales; se requiere recuperación operativa.',
                    0,
                    $exception
                );
            }

            throw $exception;
        }

        if ($request->expectsJson()) {
            $publicId = DB::table('remesas')->where('remesa_id', $shipmentId)->value('public_id');
            return response()->json([
                'message' => 'Recepción registrada.',
                'remesa_id' => $shipmentId,
                'public_id' => $publicId,
                'detail_url' => $recordAccess->signedRoute(
                    'api.v1.supplies.shipments.show',
                    'remesas',
                    $publicId,
                    ['shipmentPublicId' => $publicId],
                    $request
                ),
            ], 201);
        }

        return redirect()->route('supplies.index')->with('status', 'Remesa registrada correctamente.');
    }

    private function authorizeSupplyOperation(AuditLogger $audit, string $permission, string $entity): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission($permission)) {
            $audit->record('ACCESO_DENEGADO', $entity, null, 'RECHAZADO');
            abort(403);
        }
    }
}
