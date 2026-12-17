<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\AdjustInventoryRequest;
use App\Http\Requests\Inventory\ResolveInventoryAdjustmentRequest;
use App\Http\Requests\Inventory\TransferInventoryRequest;
use App\Http\Requests\Inventory\UpdateStockLimitsRequest;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryOperationOptionsService;
use App\Services\Inventory\InventoryOperationService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InventoryOperationController extends Controller
{
    public function transferRequests(AuditLogger $audit): View
    {
        $this->authorizeInventoryManager($audit, 'inventory.transfer', 'traspasos_inventario');

        $history = app(SedeContext::class)->scope(DB::table('traspasos_inventario'), 'traspasos_inventario.sede_id')
            ->join('traspaso_detalle', 'traspaso_detalle.traspaso_id', '=', 'traspasos_inventario.traspaso_id')
            ->join('lotes', 'lotes.lote_id', '=', 'traspaso_detalle.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('usuarios', 'usuarios.rut', '=', 'traspasos_inventario.usuario_rut')
            ->join('ubicaciones as origen', 'origen.ubicacion_id', '=', 'traspasos_inventario.origen_id')
            ->join('ubicaciones as destino', 'destino.ubicacion_id', '=', 'traspasos_inventario.destino_id')
            ->orderByDesc('traspasos_inventario.traspaso_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
                'traspasos_inventario.*',
                'traspaso_detalle.cantidad',
                'lotes.numero_lote',
                'productos.nombre as producto',
                'origen.nombre as origen',
                'destino.nombre as destino',
                PersonName::expression('usuarios', 'responsable'),
            ]);

        return view('inventory.index', [
            'screen' => 'transfers',
            'transferHistory' => $history,
        ]);
    }

    public function createTransfer(Request $request, AuditLogger $audit): View
    {
        $this->authorizeInventoryManager($audit, 'inventory.transfer', 'traspasos_inventario');

        $publicDefaults = $request->validate([
            'lote_public_id' => ['nullable', 'uuid', 'exists:lotes,public_id'],
            'ubicacion_public_id' => ['nullable', 'uuid', 'exists:ubicaciones,public_id'],
        ]);

        $lot = isset($publicDefaults['lote_public_id'])
            ? DB::table('lotes')
                ->leftJoin('productos', 'productos.producto_id', '=', 'lotes.producto_id')
                ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
                ->where('lotes.public_id', $publicDefaults['lote_public_id'])
                ->first([
                    'lotes.lote_id',
                    'lotes.producto_id',
                    'productos.nombre',
                    'productos.es_controlado',
                    'base_units.codigo as unidad_base_codigo',
                ])
            : null;

        $originId = null;
        if ($lot) {
            $originQuery = DB::table('inventario')
                ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                ->where('inventario.lote_id', $lot->lote_id)
                ->where('inventario.cantidad', '>', 0);

            if (isset($publicDefaults['ubicacion_public_id'])) {
                $originQuery->where('ubicaciones.public_id', $publicDefaults['ubicacion_public_id']);
            }

            $originId = app(SedeContext::class)
                ->scope($originQuery)
                ->value('ubicaciones.ubicacion_id');
        }

        $details = $request->old('detalles', []);
        $details = is_array($details) ? array_slice(array_filter($details, 'is_array'), 0, 30, true) : [];
        if ($details === []) {
            $details = [[
                'producto_id' => $lot->producto_id ?? '',
                'lote_id' => $lot->lote_id ?? '',
                'origen_id' => $originId ?? '',
                'destino_id' => '',
                'cantidad' => '',
                'observacion' => '',
            ]];
        }

        $productIds = collect($details)
            ->filter(fn ($detail) => is_array($detail) && is_numeric($detail['producto_id'] ?? null))
            ->pluck('producto_id')
            ->unique()
            ->values();
        $selectedProducts = $productIds->isEmpty()
            ? collect()
            : DB::table('productos')
                ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
                ->whereIn('productos.producto_id', $productIds)
                ->get([
                    'productos.producto_id',
                    'productos.nombre',
                    'productos.es_controlado',
                    'base_units.codigo as unidad_base_codigo',
                ])
                ->keyBy('producto_id');
        $transferDetails = collect($details)
            ->map(function (array $detail) use ($selectedProducts): array {
                $detail['product'] = $selectedProducts->get($detail['producto_id'] ?? null);

                return $detail;
            });

        return view('inventory.index', [
            'screen' => 'transfer',
            'transferDetails' => $transferDetails,
            'locations' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre', 'tipo']),
        ]);
    }

    public function createAdjustment(Request $request, AuditLogger $audit): View
    {
        $this->authorizeAdjustmentRequester($audit);
        $publicDefaults = $request->validate([
            'lote_public_id' => ['nullable', 'uuid', 'exists:lotes,public_id'],
            'ubicacion_public_id' => ['nullable', 'uuid', 'exists:ubicaciones,public_id'],
            'tipo_ajuste' => ['nullable', 'in:ENTRADA,SALIDA'],
            'cantidad' => ['nullable', 'numeric', 'gt:0'],
            'motivo' => ['nullable', 'string', 'max:1000'],
        ]);
        $adjustmentDefaults = [
            'lote_id' => isset($publicDefaults['lote_public_id'])
                ? DB::table('lotes')->where('public_id', $publicDefaults['lote_public_id'])->value('lote_id')
                : null,
            'ubicacion_id' => isset($publicDefaults['ubicacion_public_id'])
                ? app(SedeContext::class)->scope(DB::table('ubicaciones'))->where('public_id', $publicDefaults['ubicacion_public_id'])->value('ubicacion_id')
                : null,
            'tipo_ajuste' => $publicDefaults['tipo_ajuste'] ?? null,
            'cantidad' => $publicDefaults['cantidad'] ?? null,
            'motivo' => $publicDefaults['motivo'] ?? null,
        ];
        $details = $request->old('detalles', []);
        $details = is_array($details) ? array_slice(array_filter($details, 'is_array'), 0, 30, true) : [];
        if ($details === []) {
            $details = [[
                'producto_id' => isset($adjustmentDefaults['lote_id'])
                    ? DB::table('lotes')->where('lote_id', $adjustmentDefaults['lote_id'])->value('producto_id')
                    : null,
                'lote_id' => $adjustmentDefaults['lote_id'] ?? '',
                'ubicacion_id' => $adjustmentDefaults['ubicacion_id'] ?? '',
                'tipo_ajuste' => $adjustmentDefaults['tipo_ajuste'] ?? '',
                'cantidad' => $adjustmentDefaults['cantidad'] ?? '',
                'motivo' => $adjustmentDefaults['motivo'] ?? '',
            ]];
        }
        $productIds = collect($details)
            ->filter(fn ($detail) => is_array($detail) && is_numeric($detail['producto_id'] ?? null))
            ->pluck('producto_id')
            ->unique()
            ->values();
        $selectedProducts = $productIds->isEmpty()
            ? collect()
            : DB::table('productos')
                ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
                ->whereIn('productos.producto_id', $productIds)
                ->get([
                    'productos.producto_id',
                    'productos.nombre',
                    'productos.es_controlado',
                    'base_units.codigo as unidad_base_codigo',
                ])
                ->keyBy('producto_id');
        $adjustmentDetails = collect($details)
            ->map(function (array $detail) use ($selectedProducts): array {
                $detail['product'] = $selectedProducts->get($detail['producto_id'] ?? null);

                return $detail;
            });

        return view('inventory.index', [
            'screen' => 'adjust',
            'canAuthorizeAdjustments' => Auth::user()->hasPermission('inventory.adjust.resolve'),
            'adjustmentDefaults' => $adjustmentDefaults,
            'adjustmentDetails' => $adjustmentDetails,
            'locations' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre', 'tipo']),
        ]);
    }

    public function transferLotOptions(Request $request, AuditLogger $audit, InventoryOperationOptionsService $options): JsonResponse
    {
        $this->authorizeInventoryManager($audit, 'inventory.transfer', 'traspasos_inventario');
        $data = $request->validate(['producto_id' => ['required', 'integer', 'exists:productos,producto_id']]);

        return response()->json(['lotes' => $options->transferLotsForProduct((int) $data['producto_id'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function adjustmentLotOptions(Request $request, AuditLogger $audit, InventoryOperationOptionsService $options): JsonResponse
    {
        $this->authorizeAdjustmentRequester($audit);
        $data = $request->validate(['producto_id' => ['required', 'integer', 'exists:productos,producto_id']]);

        return response()->json(['lotes' => $options->adjustmentLotsForProduct((int) $data['producto_id'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function apiOptions(Request $request, AuditLogger $audit, InventoryOperationOptionsService $options): JsonResponse
    {
        $this->authorizeAdjustmentRequester($audit, allowReview: true);
        $user = Auth::user();
        $data = $request->validate([
            'producto_id' => ['nullable', 'integer', 'exists:productos,producto_id'],
        ]);
        $productId = isset($data['producto_id']) ? (int) $data['producto_id'] : null;
        $canRequestAdjustments = $user->hasAnyPermission(['inventory.adjust.request', 'inventory.adjust.resolve']);
        $canTransfer = $user->hasPermission('inventory.transfer');
        $selectedProduct = $productId === null
            ? null
            : DB::table('productos')
                ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
                ->where('productos.producto_id', $productId)
                ->where('productos.activo', true)
                ->first([
                    'productos.producto_id',
                    'productos.nombre',
                    'base_units.codigo as unidad_base_codigo',
                ]);

        return response()->json([
            'ubicaciones' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre', 'tipo']),
            'productos' => $selectedProduct ? collect([$selectedProduct]) : collect(),
            'lotes' => $productId !== null && $canRequestAdjustments
                ? $options->adjustmentLotsForProduct($productId)
                : collect(),
            'traspasos' => $productId !== null && $canTransfer
                ? $options->transferLotsForProduct($productId)
                : collect(),
            'puede_traspasar' => $canTransfer,
            'puede_configurar_limites' => $user->hasPermission('inventory.limits.manage'),
        ])->header('Cache-Control', 'private, no-store');
    }

    // Actualiza límites de stock para la ubicación seleccionada.
    public function updateStockLimits(
        UpdateStockLimitsRequest $request,
        string $productPublicId,
        InventoryOperationService $operations,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse {
        $productId = $this->productId($productPublicId);
        $operations->updateStockLimits($productId, $request->validated());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Límites de stock actualizados.']);
        }

        return redirect($recordAccess->signedRoute(
            'products.stock',
            'productos',
            $productPublicId,
            ['productPublicId' => $productPublicId],
            $request
        ).'#stock-ubicacion-'.$request->validated()['ubicacion_id'])
            ->with('status', 'Límites de stock actualizados para la ubicación.');
    }

    // Impide que las rutas heredadas omitan la trazabilidad de las remesas.
    public function receive(Request $request): RedirectResponse|JsonResponse
    {
        $message = 'Las recepciones deben registrarse desde el flujo de remesas para conservar documentos y control de calidad.';

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'recepcion_url' => route('api.v1.supplies.shipments.store'),
            ], 410);
        }

        return redirect()->route('supplies.receive.form')->with('info', $message);
    }

    // Registra una solicitud de ajuste sin modificar las existencias.
    public function adjust(AdjustInventoryRequest $request, InventoryOperationService $operations, RecordAccessService $recordAccess): RedirectResponse|JsonResponse
    {
        $data = $request->validated();
        if (isset($data['detalles'])) {
            $result = $operations->requestAdjustments($data['detalles'], (string) $request->user()->getAuthIdentifier());
            $allowedGroups = $request->session()->get('allowed_adjustment_group_ids', []);
            $allowedGroups[] = (int) $result['grupo_ajuste_id'];
            $request->session()->put('allowed_adjustment_group_ids', array_values(array_unique($allowedGroups)));

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Solicitud de ajuste registrada.',
                    'grupo_ajuste_id' => $result['grupo_ajuste_id'],
                    'solicitud_ajuste_ids' => $result['solicitud_ajuste_ids'],
                    'public_id' => DB::table('solicitudes_ajuste_grupos')->where('grupo_ajuste_id', $result['grupo_ajuste_id'])->value('public_id'),
                ], 201);
            }

            return redirect()->route('inventory.adjustments.index')
                ->with('status', 'Solicitud registrada con '.count($result['solicitud_ajuste_ids']).' líneas. El stock se actualizará cuando un Químico Farmacéutico la autorice.');
        }

        $adjustmentId = $operations->requestAdjustment($data, (string) $request->user()->getAuthIdentifier());
        $adjustment = DB::table('solicitudes_ajuste_inventario')
            ->where('solicitud_ajuste_id', $adjustmentId)
            ->first(['grupo_ajuste_id', 'public_id']);
        $groupId = $adjustment?->grupo_ajuste_id;
        if ($groupId) {
            $allowedGroups = $request->session()->get('allowed_adjustment_group_ids', []);
            $allowedGroups[] = (int) $groupId;
            $request->session()->put('allowed_adjustment_group_ids', array_values(array_unique($allowedGroups)));
        }
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Solicitud de ajuste registrada.',
                'solicitud_ajuste_id' => $adjustmentId,
                'public_id' => $adjustment?->public_id,
            ], 201);
        }

        return redirect()->route('inventory.adjustments.index')
            ->with('status', 'Solicitud registrada. El stock se actualizará cuando un Químico Farmacéutico la autorice.');
    }

    public function resolveAdjustment(
        ResolveInventoryAdjustmentRequest $request,
        string $adjustmentPublicId,
        InventoryOperationService $operations
    ): RedirectResponse|JsonResponse {
        $adjustmentId = $this->adjustmentId($adjustmentPublicId);
        $user = $request->user();
        if (! $user instanceof Usuario || ! $user->hasPermission('inventory.adjust.resolve')) {
            abort(403);
        }
        $data = $request->validated();
        $operations->resolveAdjustmentRequest(
            $adjustmentId,
            (string) $request->user()->getAuthIdentifier(),
            $data['decision'],
            $data['motivo_resolucion'] ?? null
        );

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Solicitud de ajuste resuelta.']);
        }

        return redirect()->route('inventory.adjustments.index')->with(
            'status',
            $data['decision'] === 'APROBAR' ? 'Solicitud autorizada y stock actualizado.' : 'Solicitud rechazada.'
        );
    }

    // Registra un traspaso validado entre ubicaciones.
    public function transfer(TransferInventoryRequest $request, InventoryOperationService $operations): RedirectResponse|JsonResponse
    {
        $operations->transfer($request->validated(), (string) $request->user()->getAuthIdentifier());

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Traspaso registrado.'], 201);
        }

        return redirect()->route('inventory.transfers.index')->with('status', 'Traspaso registrado sin alterar la trazabilidad del lote.');
    }

    // Audita y rechaza usuarios sin permisos de gestión de inventario.
    private function authorizeInventoryManager(AuditLogger $audit, string $permission, string $entity): void
    {
        $user = Auth::user();
        if (! $user instanceof Usuario || ! $user->hasPermission($permission)) {
            $audit->record('ACCESO_DENEGADO', $entity, null, 'RECHAZADO');
            abort(403);
        }
    }

    private function authorizeAdjustmentRequester(AuditLogger $audit, bool $allowReview = false): void
    {
        $user = Auth::user();
        $permissions = $allowReview
            ? ['inventory.adjust.request', 'inventory.adjust.resolve']
            : ['inventory.adjust.request'];
        if (! $user instanceof Usuario || ! $user->hasAnyPermission($permissions)) {
            $audit->record('ACCESO_DENEGADO', 'solicitudes_ajuste_inventario', null, 'RECHAZADO');
            abort(403);
        }
    }

    private function productId(string $publicId): int
    {
        $id = DB::table('productos')->where('public_id', $publicId)->value('producto_id');
        abort_unless($id, 404);

        return (int) $id;
    }

    private function adjustmentId(string $publicId): int
    {
        $id = app(SedeContext::class)->scope(DB::table('solicitudes_ajuste_inventario'))->where('public_id', $publicId)->value('solicitud_ajuste_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
