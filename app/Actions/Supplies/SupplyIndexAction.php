<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Supplies;

use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SupplyIndexAction
{
    public function index(Request $request, AuditLogger $audit, RecordAccessService $recordAccess): View|JsonResponse|RedirectResponse
    {
        $screen = $request->route('screen', 'shipments');
        if ($screen === 'request-create' || $screen === 'receive') {
            $this->authorizeSupplyOperation(
                $audit,
                $screen === 'receive' ? 'supplies.receive' : 'supplies.request',
                $screen === 'receive' ? 'remesas' : 'solicitudes_reposicion'
            );
        }

        if ($screen === 'request-create') {
            if ($request->expectsJson()) {
                return response()->json(['productos' => $this->receiptProductOptions()]);
            }

            $oldDetails = $request->old('detalles');
            $details = collect(is_array($oldDetails) ? $oldDetails : [])
                ->filter(static fn ($detail, $index): bool => is_int($index) && $index >= 0 && $index < PHP_INT_MAX && is_array($detail))
                ->take(100)
                ->map(static fn (array $detail): array => array_filter($detail, 'is_scalar'));
            $productIds = $details->pluck('producto_id')->filter(static fn ($id): bool => filter_var($id, FILTER_VALIDATE_INT) !== false);

            return view('supplies.index', [
                'screen' => 'request-create',
                'requestDetails' => $details->isEmpty() ? collect([[]]) : $details,
                'selectedProducts' => DB::table('productos')->where('activo', true)->whereIn('producto_id', $productIds)
                    ->get(['producto_id', 'nombre'])->keyBy('producto_id'),
                'locations' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre']),
            ]);
        }

        if ($screen === 'receive') {
            $sedeContext = app(SedeContext::class);
            if ($sedeContext->currentSedeId(Auth::user()) === null) {
                if ($request->expectsJson()) {
                    return response()->json(['message' => 'Selecciona una sede de trabajo antes de registrar una recepción.'], 422);
                }

                return redirect()->route('sedes.index')->with(
                    'info',
                    'Selecciona una sede de trabajo en la barra superior para registrar una recepción.'
                );
            }

            if ($request->expectsJson()) {
                return response()->json([
                    'productos' => $this->receiptProductOptions(),
                    'ubicaciones' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre']),
                    'solicitudes' => app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'))
                        ->whereIn('estado', ['AUTORIZADA', 'PARCIALMENTE_ATENDIDA'])
                        ->orderByDesc('fecha_solicitud')
                        ->orderByDesc('solicitud_id')
                        ->get(['solicitud_id', 'estado', 'public_id']),
                ]);
            }

            return view('supplies.index', [
                'screen' => 'receive',
                'hasProducts' => $this->hasReceiptProducts(),
                'locations' => app(SedeContext::class)->scope(DB::table('ubicaciones'))->orderBy('nombre')->get(['ubicacion_id', 'nombre']),
                'requests' => app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'))->whereIn('estado', ['AUTORIZADA', 'PARCIALMENTE_ATENDIDA'])->orderByDesc('fecha_solicitud')->orderByDesc('solicitud_id')->get(['solicitud_id', 'estado', 'public_id']),
            ]);
        }

        if ($screen === 'requests') {
            $requestFilters = $request->validate([
                'buscar_solicitud' => ['nullable', 'string', 'max:100'],
                'desde_solicitud' => ['nullable', 'bail', new FourDigitDate],
                'hasta_solicitud' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:desde_solicitud'],
                'estado_solicitud_lista' => ['nullable', Rule::in(['BORRADOR', 'SOLICITADA', 'AUTORIZADA', 'RECHAZADA', 'PARCIALMENTE_ATENDIDA', 'ATENDIDA', 'CANCELADA'])],
                'tipo' => ['nullable', Rule::in(['MEDICAMENTO', 'INSUMO_CLINICO', 'DISPOSITIVO_MEDICO'])],
                'categoria_id' => ['nullable', 'integer', 'min:1'],
                'controlado' => ['nullable', Rule::in(['si', 'no'])],
            ]);
            $detailSummary = DB::table('solicitud_reposicion_detalle')
                ->groupBy('solicitud_id')
                ->select('solicitud_id', DB::raw('COUNT(*) as lineas'), DB::raw('SUM(cantidad_solicitada) as unidades'));
            $reorderRequests = app(SedeContext::class)->scope(DB::table('solicitudes_reposicion'), 'solicitudes_reposicion.sede_id')
                ->leftJoinSub($detailSummary, 'detalle_resumen', 'detalle_resumen.solicitud_id', '=', 'solicitudes_reposicion.solicitud_id')
                ->join('usuarios', 'usuarios.rut', '=', 'solicitudes_reposicion.usuario_rut')
                ->when($requestFilters['desde_solicitud'] ?? null, fn ($query, $date) => $query->where('solicitudes_reposicion.fecha_solicitud', '>=', $date))
                ->when($requestFilters['hasta_solicitud'] ?? null, fn ($query, $date) => $query->where('solicitudes_reposicion.fecha_solicitud', '<', Carbon::parse($date)->addDay()->toDateString()))
                ->when($requestFilters['estado_solicitud_lista'] ?? null, fn ($query, $state) => $query->where('solicitudes_reposicion.estado', $state))
                ->when(
                    ($requestFilters['tipo'] ?? null) !== null
                    || ($requestFilters['categoria_id'] ?? null) !== null
                    || ($requestFilters['controlado'] ?? null) !== null,
                    function ($query) use ($requestFilters): void {
                        // Las solicitudes agrupan productos; los filtros deben coincidir en una misma línea del grupo.
                        $query->whereExists(function ($detail) use ($requestFilters): void {
                            $detail->selectRaw('1')
                                ->from('solicitud_reposicion_detalle as filtro_detalle')
                                ->join('productos as filtro_producto', 'filtro_producto.producto_id', '=', 'filtro_detalle.producto_id')
                                ->whereColumn('filtro_detalle.solicitud_id', 'solicitudes_reposicion.solicitud_id')
                                ->when(isset($requestFilters['tipo']), fn ($products) => $products->where('filtro_producto.tipo_producto', $requestFilters['tipo']))
                                ->when(isset($requestFilters['categoria_id']), fn ($products) => $products->where('filtro_producto.categoria_id', $requestFilters['categoria_id']))
                                ->when(isset($requestFilters['controlado']), fn ($products) => $products->where('filtro_producto.es_controlado', $requestFilters['controlado'] === 'si'));
                        });
                    }
                )
                ->when($requestFilters['buscar_solicitud'] ?? null, function ($query, string $search) {
                    $term = '%'.$search.'%';
                    $query->where(function ($query) use ($search, $term) {
                        $query->where('solicitudes_reposicion.solicitud_id', 'like', $term)
                            ->orWhere('solicitudes_reposicion.estado', 'like', $term)
                            ->orWhere(fn ($nameQuery) => PersonName::whereMatches($nameQuery, 'usuarios', $search))
                            ->orWhereExists(function ($details) use ($term) {
                                $details->selectRaw('1')
                                    ->from('solicitud_reposicion_detalle')
                                    ->join('productos', 'productos.producto_id', '=', 'solicitud_reposicion_detalle.producto_id')
                                    ->whereColumn('solicitud_reposicion_detalle.solicitud_id', 'solicitudes_reposicion.solicitud_id')
                                    ->where('productos.nombre', 'like', $term);
                            });
                    });
                })
                ->orderByDesc('solicitudes_reposicion.fecha_solicitud')
                ->orderByDesc('solicitudes_reposicion.solicitud_id')
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('solicitudes_page'), [
                    'solicitudes_reposicion.solicitud_id',
                    'solicitudes_reposicion.public_id',
                    'solicitudes_reposicion.fecha_solicitud',
                    'solicitudes_reposicion.estado',
                    'solicitudes_reposicion.origen_solicitud',
                    'solicitudes_reposicion.usuario_rut',
                    'solicitudes_reposicion.prioridad',
                    'solicitudes_reposicion.unidad_solicitante',
                    PersonName::expression('usuarios', 'responsable'),
                    DB::raw('COALESCE(detalle_resumen.lineas, 0) as lineas'),
                    DB::raw('COALESCE(detalle_resumen.unidades, 0) as unidades'),
                ], 'solicitudes_page')
                ->withQueryString();

            $requestIds = $reorderRequests->getCollection()->pluck('solicitud_id');
            $requestDetails = DB::table('solicitud_reposicion_detalle')
                ->join('solicitudes_reposicion', 'solicitudes_reposicion.solicitud_id', '=', 'solicitud_reposicion_detalle.solicitud_id')
                ->join('productos', 'productos.producto_id', '=', 'solicitud_reposicion_detalle.producto_id')
                ->join('categorias_producto', 'categorias_producto.categoria_id', '=', 'productos.categoria_id')
                ->whereIn('solicitud_reposicion_detalle.solicitud_id', $requestIds)
                ->orderBy('solicitud_reposicion_detalle.solicitud_detalle_id')
                ->get([
                    'solicitud_reposicion_detalle.solicitud_id',
                    'solicitud_reposicion_detalle.solicitud_detalle_id',
                    'solicitud_reposicion_detalle.cantidad_solicitada',
                    'solicitud_reposicion_detalle.cantidad_aprobada',
                    'productos.nombre as producto',
                    'productos.tipo_producto',
                    'productos.es_controlado',
                    'categorias_producto.nombre as categoria',
                ])
                ->groupBy('solicitud_id');

            $canResolveRequests = Auth::user()?->hasPermission('supplies.requests.resolve') ?? false;
            $reorderRequests->getCollection()->each(function ($reorderRequest) use ($request, $recordAccess, $requestDetails, $canResolveRequests): void {
                $reorderRequest->detalles = $requestDetails->get($reorderRequest->solicitud_id, collect());
                if (! is_string($reorderRequest->public_id) || $reorderRequest->public_id === '') {
                    $reorderRequest->detail_url = null;
                    $reorderRequest->resolve_url = null;

                    return;
                }

                $reorderRequest->detail_url = $recordAccess->signedRoute(
                    'supplies.requests.show',
                    'reposiciones',
                    $reorderRequest->public_id,
                    ['requestPublicId' => $reorderRequest->public_id],
                    $request
                );
                $reorderRequest->resolve_url = $canResolveRequests
                    && $reorderRequest->estado === 'SOLICITADA'
                    && (string) $reorderRequest->usuario_rut !== (string) Auth::id()
                    ? $recordAccess->signedRoute(
                        'supplies.requests.resolve',
                        'reposiciones',
                        $reorderRequest->public_id,
                        ['requestPublicId' => $reorderRequest->public_id],
                        $request
                    )
                    : null;
            });

            if ($request->expectsJson()) {
                return response()->json(['data' => $reorderRequests, 'filters' => $requestFilters]);
            }

            return view('supplies.index', [
                'screen' => 'requests',
                'requestFilters' => $requestFilters,
                'reorderRequests' => $reorderRequests,
                'requestCategories' => DB::table('categorias_producto')
                    ->orderBy('nombre')->get(['categoria_id', 'nombre']),
                'canRequest' => Auth::user()?->hasPermission('supplies.request') ?? false,
            ]);
        }

        $shipmentFilters = $request->validate([
            'buscar_remesa' => ['nullable', 'string', 'max:100'],
            'desde_remesa' => ['nullable', 'bail', new FourDigitDate],
            'hasta_remesa' => ['nullable', 'bail', new FourDigitDate, 'after_or_equal:desde_remesa'],
            'estado_solicitud' => ['nullable', Rule::in(['BORRADOR', 'EN_REVISION', 'PARCIALMENTE_ACEPTADA', 'ACEPTADA_CON_OBSERVACIONES', 'EN_CUARENTENA', 'RECHAZADA', 'FINALIZADA', 'sin_solicitud'])],
        ]);
        $shipments = app(SedeContext::class)->scope(DB::table('remesas'), 'remesas.sede_id')
            ->join('usuarios', 'usuarios.rut', '=', 'remesas.usuario_rut')
            ->leftJoin('solicitudes_reposicion', 'solicitudes_reposicion.solicitud_id', '=', 'remesas.solicitud_id')
            ->when($shipmentFilters['desde_remesa'] ?? null, fn ($query, $date) => $query->whereDate('remesas.fecha_recepcion', '>=', $date))
            ->when($shipmentFilters['hasta_remesa'] ?? null, fn ($query, $date) => $query->whereDate('remesas.fecha_recepcion', '<=', $date))
            ->when(($shipmentFilters['estado_solicitud'] ?? null) === 'sin_solicitud', fn ($query) => $query->whereNull('remesas.solicitud_id'))
            ->when(($shipmentFilters['estado_solicitud'] ?? null) && ($shipmentFilters['estado_solicitud'] ?? null) !== 'sin_solicitud', fn ($query) => $query->where('remesas.estado_recepcion', $shipmentFilters['estado_solicitud']))
            ->when($shipmentFilters['buscar_remesa'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($search, $term) {
                    $query->where('remesas.codigo_remesa', 'like', $term)
                        ->orWhere('remesas.origen', 'like', $term)
                        ->orWhere('remesas.estado_recepcion', 'like', $term)
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'usuarios', $search);
                        })
                        ->orWhereExists(function ($details) use ($term) {
                            $details->selectRaw('1')
                                ->from('remesa_detalle')
                                ->join('productos', 'productos.producto_id', '=', 'remesa_detalle.producto_id')
                                ->whereColumn('remesa_detalle.remesa_id', 'remesas.remesa_id')
                                ->where('productos.nombre', 'like', $term);
                        });
                });
            })
            ->orderByDesc('remesas.fecha_recepcion')
            ->orderByDesc('remesas.remesa_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('remesas_page'), [
                'remesas.remesa_id',
                'remesas.public_id',
                'remesas.codigo_remesa',
                'remesas.origen',
                'remesas.fecha_recepcion',
                'remesas.solicitud_id',
                'remesas.estado_recepcion',
                'solicitudes_reposicion.estado as estado_solicitud',
                PersonName::expression('usuarios', 'responsable'),
            ], 'remesas_page')
            ->withQueryString();
        $shipments->getCollection()->each(function ($shipment) use ($request, $recordAccess): void {
            if (! is_string($shipment->public_id) || $shipment->public_id === '') {
                $shipment->detail_url = null;

                return;
            }

            $shipment->detail_url = $recordAccess->signedRoute(
                'supplies.shipments.show',
                'remesas',
                $shipment->public_id,
                ['shipmentPublicId' => $shipment->public_id],
                $request
            );
        });
        $shipmentIds = $shipments->getCollection()->pluck('remesa_id')->filter()->values()->all();
        $shipmentDetails = DB::table('remesa_detalle')
            ->join('productos', 'productos.producto_id', '=', 'remesa_detalle.producto_id')
            ->when($shipmentIds !== [], fn ($query) => $query->whereIn('remesa_detalle.remesa_id', $shipmentIds))
            ->get(['remesa_detalle.remesa_id', 'productos.nombre'])
            ->groupBy('remesa_id');
        $shipments->getCollection()->each(function ($shipment) use ($shipmentDetails) {
            $details = $shipmentDetails->get($shipment->remesa_id, collect());
            $shipment->lineas = $details->count();
            $shipment->productos = $details->pluck('nombre')->unique()->join(', ');
        });

        if ($request->expectsJson()) {
            return response()->json(['data' => $shipments, 'filters' => $shipmentFilters]);
        }

        $hasActiveSede = app(SedeContext::class)->currentSedeId(Auth::user()) !== null;

        return view('supplies.index', [
            'screen' => $screen,
            'shipments' => $shipments,
            'shipmentFilters' => $shipmentFilters,
            'canReceive' => (Auth::user()?->hasPermission('supplies.receive') ?? false) && $hasActiveSede,
            'needsSedeSelection' => Auth::user() instanceof Usuario && Auth::user()->isSystemAdmin() && ! $hasActiveSede,
        ]);
    }

    private function receiptProductOptions()
    {
        $products = DB::table('productos')
            ->join('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->orderBy('productos.nombre')
            ->get([
                'productos.producto_id',
                'productos.nombre',
                'base_units.codigo as unidad_base_codigo',
            ]);

        return $products;
    }

    private function hasReceiptProducts(): bool
    {
        return DB::table('productos')
            ->join('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->where('productos.activo', true)
            ->exists();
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
