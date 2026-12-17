<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Supplies;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class SupplySearchAndDetailAction
{
    public function searchReceiptProducts(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeSupplyOperation($audit, 'supplies.receive', 'remesas');
        $data = $request->validate([
            'q' => ['required', 'string', 'max:100'],
        ]);
        $term = trim($data['q']);
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        $products = DB::table('productos')
            ->join('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->where('productos.nombre', 'like', '%'.$term.'%')
            ->orderBy('productos.nombre')
            ->limit(20)
            ->get([
                'productos.producto_id',
                'productos.nombre',
                'productos.es_controlado',
                'productos.via_administracion',
                'base_units.codigo as unidad_base_codigo',
            ]);

        return response()->json($products->map(fn ($product) => [
            'producto_id' => (int) $product->producto_id,
            'nombre' => $product->nombre,
            'es_controlado' => (bool) $product->es_controlado,
            'via_administracion' => $product->via_administracion,
            'unidad_base_codigo' => $product->unidad_base_codigo,
            'detalle' => 'Unidad base: '.$product->unidad_base_codigo,
        ])->values());
    }

    public function searchRequestProducts(Request $request, AuditLogger $audit): JsonResponse
    {
        $this->authorizeSupplyOperation($audit, 'supplies.view', 'solicitudes_reposicion');
        $data = $request->validate([
            'q' => ['required', 'string', 'max:100'],
        ]);
        $term = trim($data['q']);
        if (mb_strlen($term) < 2) {
            return response()->json([]);
        }

        $products = DB::table('productos')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->where('productos.nombre', 'like', '%'.$term.'%')
            ->orderBy('productos.nombre')
            ->limit(20)
            ->get([
                'productos.producto_id',
                'productos.nombre',
                'base_units.codigo as unidad_base_codigo',
            ]);

        $locationsByProduct = collect();
        if ($products->isNotEmpty()) {
            $locationsByProduct = app(SedeContext::class)->scope(DB::table('vw_stock_producto_ubicacion'))
                ->whereIn('producto_id', $products->pluck('producto_id'))
                ->orderBy('ubicacion')
                ->get([
                    'producto_id',
                    'ubicacion as nombre',
                    'stock_disponible as cantidad',
                    'stock_minimo',
                ])
                ->groupBy('producto_id');
        }

        return response()->json($products->map(function ($product) use ($locationsByProduct): array {
            $locations = $locationsByProduct->get($product->producto_id, collect())
                ->map(fn ($location) => [
                    'nombre' => $location->nombre,
                    'cantidad' => (float) $location->cantidad,
                    'stock_minimo' => (float) $location->stock_minimo,
                    'unidad_base_codigo' => $product->unidad_base_codigo,
                ])
                ->values();
            $stock = $locations->sum('cantidad');
            $minimum = $locations->sum('stock_minimo');

            return [
                'producto_id' => (int) $product->producto_id,
                'nombre' => $product->nombre,
                'unidad_base_codigo' => $product->unidad_base_codigo,
                'stock_actual' => $stock,
                'stock_minimo' => $minimum,
                'ubicaciones' => $locations,
                'detalle' => 'Unidad base: '.$product->unidad_base_codigo.' · Stock actual: '.$stock.' · Stock mínimo: '.$minimum,
            ];
        })->values());
    }

    public function shipmentDetail(string $shipmentPublicId): JsonResponse
    {
        return response()->json(['data' => $this->shipmentDetailData($shipmentPublicId)]);
    }

    public function shipmentDetailData(string $shipmentPublicId): array
    {
        $shipmentId = app(SedeContext::class)->scope(DB::table('remesas'))->where('public_id', $shipmentPublicId)->value('remesa_id');
        abort_unless($shipmentId !== null, 404);
        $shipmentId = (int) $shipmentId;
        $shipment = app(SedeContext::class)->scope(DB::table('remesas'), 'remesas.sede_id')
            ->join('usuarios', 'usuarios.rut', '=', 'remesas.usuario_rut')
            ->leftJoin('solicitudes_reposicion', 'solicitudes_reposicion.solicitud_id', '=', 'remesas.solicitud_id')
            ->where('remesas.remesa_id', $shipmentId)
            ->first([
                'remesas.remesa_id',
                'remesas.codigo_remesa',
                'remesas.origen',
                'remesas.fecha_recepcion',
                'remesas.solicitud_id',
                'remesas.estado_recepcion',
                'remesas.orden_compra',
                'remesas.documento_factura_guia',
                'remesas.observaciones',
                'remesas.justificacion_sin_solicitud',
                'remesas.revision_tecnica',
                'solicitudes_reposicion.estado as estado_solicitud',
                PersonName::expression('usuarios', 'responsable'),
            ]);
        abort_unless($shipment, 404);

        $details = DB::table('remesa_detalle')
            ->join('productos', 'productos.producto_id', '=', 'remesa_detalle.producto_id')
            ->leftJoin('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'remesa_detalle.ubicacion_destino_id')
            ->where('remesa_detalle.remesa_id', $shipmentId)
            ->orderBy('productos.nombre')
            ->get([
                'remesa_detalle.producto_id',
                'remesa_detalle.remesa_detalle_id',
                'remesa_detalle.lote_id',
                'productos.nombre as producto',
                'remesa_detalle.numero_lote',
                'remesa_detalle.fecha_fabricacion',
                'remesa_detalle.fecha_vencimiento',
                'remesa_detalle.cantidad',
                'remesa_detalle.cantidad_aceptada',
                'remesa_detalle.cantidad_rechazada',
                'remesa_detalle.motivo_rechazo',
                'remesa_detalle.cantidad_despachada_documento',
                'remesa_detalle.cantidad_cuarentena',
                'remesa_detalle.cantidad_excedente',
                'remesa_detalle.ubicacion_destino_id',
                'ubicaciones.nombre as ubicacion_destino',
                'remesa_detalle.resultado_revision',
                'remesa_detalle.motivo_cuarentena',
                'remesa_detalle.tipo_incidencia',
                'remesa_detalle.incidencia_resolucion',
                'remesa_detalle.cantidad_envases',
                'remesa_detalle.unidades_sueltas',
                'remesa_detalle.presentacion_nombre',
                'remesa_detalle.factor_conversion',
                'remesa_detalle.unidad_base_codigo',
            ]);

        $requestLines = $shipment->solicitud_id
            ? DB::table('solicitud_reposicion_detalle')
                ->where('solicitud_id', $shipment->solicitud_id)
                ->get(['producto_id', 'cantidad_solicitada', 'cantidad_aprobada'])
                ->keyBy('producto_id')
            : collect();
        $previousReceipts = $shipment->solicitud_id
            ? DB::table('remesa_detalle')
                ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id')
                ->where('remesas.solicitud_id', $shipment->solicitud_id)
                ->where('remesas.remesa_id', '<', $shipmentId)
                ->groupBy('remesa_detalle.producto_id')
                ->selectRaw('remesa_detalle.producto_id, SUM(remesa_detalle.cantidad_aceptada) as aceptada')
                ->pluck('aceptada', 'remesa_detalle.producto_id')
            : collect();
        $details->each(function ($detail) use ($requestLines, $previousReceipts): void {
            $requestLine = $requestLines->get($detail->producto_id);
            $approved = (float) ($requestLine->cantidad_aprobada ?? 0);
            $previous = (float) $previousReceipts->get($detail->producto_id, 0);
            $detail->cantidad_solicitada = $requestLine?->cantidad_solicitada;
            $detail->cantidad_aprobada = $requestLine?->cantidad_aprobada;
            $detail->cantidad_aceptada_previamente = $requestLine ? $previous : null;
            $detail->saldo_pendiente_anterior = $requestLine ? max(0, $approved - $previous) : null;
            $detail->saldo_pendiente_actual = $requestLine
                ? max(0, $approved - $previous - (float) $detail->cantidad_aceptada)
                : null;
        });
        $documents = DB::table('documentos_remesa')
            ->where('remesa_id', $shipmentId)
            ->orderBy('documento_remesa_id')
            ->get(['documento_remesa_id', 'nombre_original', 'mime', 'bytes']);

        return ['remesa' => $shipment, 'detalles' => $details, 'documentos' => $documents];
    }

    public function shipmentDocument(string $shipmentPublicId, int $documentId): object
    {
        $shipmentId = app(SedeContext::class)->scope(DB::table('remesas'))
            ->where('public_id', $shipmentPublicId)
            ->value('remesa_id');
        abort_unless($shipmentId !== null, 404);
        $document = DB::table('documentos_remesa')
            ->where('remesa_id', $shipmentId)
            ->where('documento_remesa_id', $documentId)
            ->first(['ruta', 'nombre_original', 'mime']);
        abort_unless($document, 404);

        return $document;
    }

    public function requestDetail(string $requestPublicId): JsonResponse
    {
        return response()->json(['data' => $this->requestDetailData($requestPublicId)]);
    }

    public function requestDetailData(string $requestPublicId): array
    {
        $requestId = app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'))->where('public_id', $requestPublicId)->value('solicitud_id');
        abort_unless($requestId !== null, 404);
        $requestId = (int) $requestId;
        $supplyRequest = app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'), 'solicitudes_reposicion.sede_id')
            ->join('usuarios', 'usuarios.rut', '=', 'solicitudes_reposicion.usuario_rut')
            ->join('sedes', 'sedes.sede_id', '=', 'solicitudes_reposicion.sede_id')
            ->leftJoin('usuarios as approver', 'approver.rut', '=', 'solicitudes_reposicion.usuario_autoriza_rut')
            ->where('solicitudes_reposicion.solicitud_id', $requestId)
            ->first([
                'solicitudes_reposicion.solicitud_id',
                'solicitudes_reposicion.public_id',
                'solicitudes_reposicion.fecha_solicitud',
                'solicitudes_reposicion.estado',
                'solicitudes_reposicion.origen_solicitud',
                'solicitudes_reposicion.unidad_solicitante',
                'solicitudes_reposicion.prioridad',
                'solicitudes_reposicion.motivo',
                'solicitudes_reposicion.fecha_requerida',
                'solicitudes_reposicion.observaciones',
                'solicitudes_reposicion.fecha_autorizacion',
                'solicitudes_reposicion.motivo_resolucion',
                'sedes.nombre as sede',
                PersonName::expression('usuarios', 'responsable'),
                PersonName::expression('approver', 'autorizado_por'),
            ]);
        abort_unless($supplyRequest, 404);

        $details = DB::table('solicitud_reposicion_detalle')
            ->join('productos', 'productos.producto_id', '=', 'solicitud_reposicion_detalle.producto_id')
            ->leftJoin('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'solicitud_reposicion_detalle.ubicacion_destino_id')
            ->where('solicitud_reposicion_detalle.solicitud_id', $requestId)
            ->orderBy('productos.nombre')
            ->get([
                'solicitud_reposicion_detalle.solicitud_detalle_id',
                'solicitud_reposicion_detalle.producto_id',
                'productos.nombre as producto',
                'solicitud_reposicion_detalle.cantidad_solicitada',
                'solicitud_reposicion_detalle.cantidad_aprobada',
                'solicitud_reposicion_detalle.stock_actual',
                'solicitud_reposicion_detalle.stock_minimo',
                'solicitud_reposicion_detalle.cantidad_objetivo',
                'solicitud_reposicion_detalle.vida_util_minima_dias',
                'ubicaciones.nombre as ubicacion_destino',
            ]);
        $accepted = DB::table('remesa_detalle')
            ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id')
            ->where('remesas.solicitud_id', $requestId)
            ->groupBy('remesa_detalle.producto_id')
            ->selectRaw('remesa_detalle.producto_id, SUM(remesa_detalle.cantidad_aceptada) as aceptada')
            ->pluck('aceptada', 'remesa_detalle.producto_id');
        $details->each(function ($detail) use ($accepted): void {
            $detail->cantidad_aceptada = (float) $accepted->get($detail->producto_id, 0);
            $detail->saldo_pendiente = max(0, (float) $detail->cantidad_aprobada - $detail->cantidad_aceptada);
        });
        $history = DB::table('historial_solicitudes')
            ->where('tipo_solicitud', 'REPOSICION')
            ->where('solicitud_id', $requestId)
            ->orderBy('fecha_hora')
            ->get(['estado_anterior', 'estado_nuevo', 'usuario_rut', 'motivo', 'fecha_hora']);

        return ['solicitud' => $supplyRequest, 'detalles' => $details, 'historial' => $history];
    }

    public function receiptRequestLines(int $requestId, AuditLogger $audit): JsonResponse
    {
        $this->authorizeSupplyOperation($audit, 'supplies.receive', 'solicitudes_reposicion');
        $supplyRequest = app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'), 'solicitudes_reposicion.sede_id')
            ->join('sedes', 'sedes.sede_id', '=', 'solicitudes_reposicion.sede_id')
            ->where('solicitud_id', $requestId)
            ->whereIn('estado', ['AUTORIZADA', 'PARCIALMENTE_ATENDIDA'])
            ->first([
                'solicitudes_reposicion.solicitud_id',
                'solicitudes_reposicion.fecha_solicitud',
                'solicitudes_reposicion.estado',
                'solicitudes_reposicion.origen_solicitud',
                'solicitudes_reposicion.unidad_solicitante',
                'solicitudes_reposicion.usuario_rut',
                'sedes.nombre as sede',
            ]);
        abort_unless($supplyRequest, 404);
        $requester = DB::table('usuarios')
            ->join('personas', 'personas.persona_id', '=', 'usuarios.persona_id')
            ->where('usuarios.rut', $supplyRequest->usuario_rut)
            ->first([
                'personas.nombres as nombre',
                'personas.apellido_paterno as apellidoPaterno',
                'personas.apellido_materno as apellidoMaterno',
            ]);

        $details = DB::table('solicitud_reposicion_detalle')
            ->join('productos', 'productos.producto_id', '=', 'solicitud_reposicion_detalle.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoin('ubicaciones as destination', 'destination.ubicacion_id', '=', 'solicitud_reposicion_detalle.ubicacion_destino_id')
            ->where('solicitud_reposicion_detalle.solicitud_id', $requestId)
            ->orderBy('productos.nombre')
            ->get([
                'solicitud_reposicion_detalle.solicitud_detalle_id',
                'solicitud_reposicion_detalle.producto_id',
                'productos.nombre as producto',
                'base_units.codigo as unidad_base_codigo',
                'solicitud_reposicion_detalle.cantidad_solicitada',
                'solicitud_reposicion_detalle.cantidad_aprobada',
                'solicitud_reposicion_detalle.stock_actual',
                'solicitud_reposicion_detalle.stock_minimo',
                'solicitud_reposicion_detalle.cantidad_objetivo',
                'solicitud_reposicion_detalle.ubicacion_destino_id',
                'destination.nombre as ubicacion_destino',
            ]);
        $previousReceipts = app(SedeContext::class)->scope(DB::table('remesa_detalle')
            ->join('remesas', 'remesas.remesa_id', '=', 'remesa_detalle.remesa_id'), 'remesas.sede_id')
            ->where('remesas.solicitud_id', $requestId)
            ->groupBy('remesa_detalle.producto_id')
            ->selectRaw('remesa_detalle.producto_id, SUM(remesa_detalle.cantidad_aceptada) as aceptada')
            ->pluck('aceptada', 'remesa_detalle.producto_id');
        $details = $details->map(function ($detail) use ($previousReceipts): object {
            $approved = (float) ($detail->cantidad_aprobada ?? 0);
            $previouslyAccepted = (float) $previousReceipts->get($detail->producto_id, 0);

            return (object) [
                ...(array) $detail,
                'cantidad_aceptada_previamente' => $previouslyAccepted,
                'saldo_pendiente' => max(0, $approved - $previouslyAccepted),
            ];
        });

        return response()->json([
            'solicitud' => [
                'solicitud_id' => (int) $supplyRequest->solicitud_id,
                'folio' => '#'.$supplyRequest->solicitud_id,
                'estado' => $supplyRequest->estado,
                'sede' => $supplyRequest->sede,
                'unidad_solicitante' => $supplyRequest->unidad_solicitante,
                'responsable' => $requester
                    ? trim($requester->nombre.' '.$requester->apellidoPaterno.' '.$requester->apellidoMaterno)
                    : '',
            ],
            'detalles' => $details,
        ]);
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
