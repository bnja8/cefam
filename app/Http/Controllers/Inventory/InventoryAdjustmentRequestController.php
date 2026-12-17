<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class InventoryAdjustmentRequestController extends Controller
{
    public function index(Request $request, AuditLogger $audit, RecordAccessService $recordAccess): View|JsonResponse
    {
        $this->authorizeAdjustmentRequester($audit, allowReview: true);
        $filters = array_filter($request->validate([
            'tipo' => ['nullable', 'in:MEDICAMENTO,INSUMO_CLINICO,DISPOSITIVO_MEDICO'],
            'categoria_id' => ['nullable', 'integer', 'min:1'],
            'controlado' => ['nullable', 'in:si,no'],
        ]), static fn ($value) => $value !== null && $value !== '');
        $user = Auth::user();
        $canReviewAllRequests = $user->hasPermission('inventory.adjust.resolve');

        $requests = app(SedeContext::class)->scope(DB::table('solicitudes_ajuste_grupos'), 'solicitudes_ajuste_grupos.sede_id')
            ->join('usuarios as solicitante', 'solicitante.rut', '=', 'solicitudes_ajuste_grupos.usuario_solicita_rut')
            ->leftJoin('usuarios as autorizador', 'autorizador.rut', '=', 'solicitudes_ajuste_grupos.usuario_autoriza_rut')
            ->when(! $canReviewAllRequests, fn ($query) => $query->where(
                'solicitudes_ajuste_grupos.usuario_solicita_rut',
                $user->getAuthIdentifier()
            ))
            ->when($filters !== [], function ($query) use ($filters): void {
                $query->whereExists(function ($line) use ($filters): void {
                    $line->selectRaw('1')
                        ->from('solicitudes_ajuste_inventario as filtro_ajuste')
                        ->join('lotes as filtro_lote', 'filtro_lote.lote_id', '=', 'filtro_ajuste.lote_id')
                        ->join('productos as filtro_producto', 'filtro_producto.producto_id', '=', 'filtro_lote.producto_id')
                        ->whereColumn('filtro_ajuste.grupo_ajuste_id', 'solicitudes_ajuste_grupos.grupo_ajuste_id')
                        ->whereColumn('filtro_ajuste.sede_id', 'solicitudes_ajuste_grupos.sede_id')
                        ->when(! empty($filters['tipo']), fn ($productQuery) => $productQuery->where('filtro_producto.tipo_producto', $filters['tipo']))
                        ->when(isset($filters['categoria_id']), fn ($productQuery) => $productQuery->where('filtro_producto.categoria_id', $filters['categoria_id']))
                        ->when(isset($filters['controlado']), fn ($productQuery) => $productQuery->where('filtro_producto.es_controlado', $filters['controlado'] === 'si'));
                });
            })
            ->orderByRaw("CASE WHEN solicitudes_ajuste_grupos.estado = 'PENDIENTE' THEN 0 ELSE 1 END")
            ->orderByDesc('solicitudes_ajuste_grupos.fecha_solicitud')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'), [
                'solicitudes_ajuste_grupos.*',
                PersonName::expression('solicitante', 'solicitante'),
                PersonName::expression('autorizador', 'autorizador'),
            ])
            ->withQueryString();
        $details = app(SedeContext::class)->scope(DB::table('solicitudes_ajuste_inventario'), 'solicitudes_ajuste_inventario.sede_id')
            ->join('lotes', 'lotes.lote_id', '=', 'solicitudes_ajuste_inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'solicitudes_ajuste_inventario.ubicacion_id')
            ->whereIn('solicitudes_ajuste_inventario.grupo_ajuste_id', $requests->getCollection()->pluck('grupo_ajuste_id'))
            ->orderBy('solicitudes_ajuste_inventario.solicitud_ajuste_id')
            ->get([
                'solicitudes_ajuste_inventario.solicitud_ajuste_id',
                'solicitudes_ajuste_inventario.public_id',
                'solicitudes_ajuste_inventario.grupo_ajuste_id',
                'solicitudes_ajuste_inventario.tipo_ajuste',
                'solicitudes_ajuste_inventario.cantidad',
                'solicitudes_ajuste_inventario.motivo',
                'solicitudes_ajuste_inventario.movimiento_id',
                'lotes.numero_lote',
                'productos.nombre as producto',
                'ubicaciones.nombre as ubicacion',
            ])
            ->groupBy('grupo_ajuste_id');
        $requests->getCollection()->each(function ($adjustmentGroup) use ($details, $request, $recordAccess, $canReviewAllRequests): void {
            $adjustmentGroup->detalles = $details->get($adjustmentGroup->grupo_ajuste_id, collect());
            $adjustmentGroup->solicitud_ajuste_id = $adjustmentGroup->detalles->first()?->solicitud_ajuste_id;
            if (! is_string($adjustmentGroup->public_id) || $adjustmentGroup->public_id === '') {
                $adjustmentGroup->show_url = null;
            } else {
                $routeName = $request->routeIs('api.*') ? 'api.v1.inventory.adjustments.show' : 'inventory.adjustments.show';
                $adjustmentGroup->show_url = $recordAccess->signedRoute(
                    $routeName,
                    'ajustes',
                    (string) $adjustmentGroup->public_id,
                    ['adjustmentGroupPublicId' => $adjustmentGroup->public_id],
                    $request
                );
            }
            $adjustmentGroup->detalles->each(function (object $detail) use ($request, $recordAccess, $canReviewAllRequests): void {
                if (! $canReviewAllRequests || ! is_string($detail->public_id) || $detail->public_id === '') {
                    $detail->resolve_url = null;

                    return;
                }
                $routeName = $request->routeIs('api.*') ? 'api.v1.inventory.adjustments.resolve' : 'inventory.adjustments.resolve';
                $detail->resolve_url = $recordAccess->signedRoute(
                    $routeName,
                    'ajustes',
                    (string) $detail->public_id,
                    ['adjustmentPublicId' => $detail->public_id],
                    $request
                );
            });
        });

        if ($request->expectsJson()) {
            return response()->json(['data' => $requests]);
        }

        return view('inventory.index', [
            'screen' => 'adjustments',
            'adjustmentRequests' => $requests,
            'adjustmentFilters' => $filters,
            'adjustmentCategories' => DB::table('categorias_producto')->orderBy('nombre')->get(['categoria_id', 'nombre']),
            'canAuthorizeAdjustments' => $user->hasPermission('inventory.adjust.resolve'),
            'isPharmacist' => $user->hasPermission('inventory.adjust.resolve'),
        ]);
    }

    public function show(
        string $adjustmentGroupPublicId,
        Request $request,
        AuditLogger $audit,
        RecordAccessService $recordAccess
    ): View|JsonResponse {
        $groupId = $this->adjustmentGroupId($adjustmentGroupPublicId);
        $this->authorizeAdjustmentRequester($audit, allowReview: true);
        $user = Auth::user();
        $canReviewAllRequests = $user->hasPermission('inventory.adjust.resolve');
        $allowedGroups = array_map('intval', $request->session()->get('allowed_adjustment_group_ids', []));
        if (! $canReviewAllRequests && ! in_array($groupId, $allowedGroups, true)) {
            abort(404);
        }

        $adjustmentRequest = app(SedeContext::class)->scope(DB::table('solicitudes_ajuste_grupos'), 'solicitudes_ajuste_grupos.sede_id')
            ->join('usuarios as solicitante', 'solicitante.rut', '=', 'solicitudes_ajuste_grupos.usuario_solicita_rut')
            ->leftJoin('usuarios as autorizador', 'autorizador.rut', '=', 'solicitudes_ajuste_grupos.usuario_autoriza_rut')
            ->where('solicitudes_ajuste_grupos.grupo_ajuste_id', $groupId)
            ->when(! $canReviewAllRequests, fn ($query) => $query->where(
                'solicitudes_ajuste_grupos.usuario_solicita_rut',
                $user->getAuthIdentifier()
            ))
            ->first([
                'solicitudes_ajuste_grupos.*',
                PersonName::expression('solicitante', 'solicitante'),
                PersonName::expression('autorizador', 'autorizador'),
            ]);
        abort_if(! $adjustmentRequest, 404);

        $details = app(SedeContext::class)->scope(DB::table('solicitudes_ajuste_inventario'), 'solicitudes_ajuste_inventario.sede_id')
            ->join('lotes', 'lotes.lote_id', '=', 'solicitudes_ajuste_inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'solicitudes_ajuste_inventario.ubicacion_id')
            ->where('solicitudes_ajuste_inventario.grupo_ajuste_id', $groupId)
            ->orderBy('solicitudes_ajuste_inventario.solicitud_ajuste_id')
            ->get([
                'solicitudes_ajuste_inventario.solicitud_ajuste_id',
                'solicitudes_ajuste_inventario.public_id',
                'solicitudes_ajuste_inventario.tipo_ajuste',
                'solicitudes_ajuste_inventario.cantidad',
                'solicitudes_ajuste_inventario.motivo',
                'solicitudes_ajuste_inventario.movimiento_id',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'productos.nombre as producto',
                'ubicaciones.nombre as ubicacion',
            ]);
        $details->each(function (object $detail) use ($request, $recordAccess, $canReviewAllRequests): void {
            if (! $canReviewAllRequests || ! is_string($detail->public_id) || $detail->public_id === '') {
                $detail->resolve_url = null;

                return;
            }

            $routeName = $request->routeIs('api.*') ? 'api.v1.inventory.adjustments.resolve' : 'inventory.adjustments.resolve';
            $detail->resolve_url = $recordAccess->signedRoute(
                $routeName,
                'ajustes',
                (string) $detail->public_id,
                ['adjustmentPublicId' => $detail->public_id],
                $request
            );
        });

        $selfAuthorizationBlocked = $adjustmentRequest->estado === 'PENDIENTE'
            && $adjustmentRequest->solicitante_es_qf
            && $adjustmentRequest->usuario_solicita_rut === $user->getAuthIdentifier();
        $data = [
            'adjustmentRequest' => $adjustmentRequest,
            'adjustmentDetails' => $details,
            'canResolveAdjustment' => $canReviewAllRequests && ! $selfAuthorizationBlocked,
            'selfAuthorizationBlocked' => $selfAuthorizationBlocked,
        ];

        return $request->routeIs('api.*') || $request->expectsJson()
            ? response()->json(['data' => $data])
            : view('inventory.adjustment-show', $data);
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

    private function adjustmentGroupId(string $publicId): int
    {
        $id = app(SedeContext::class)->scope(DB::table('solicitudes_ajuste_grupos'))
            ->where('public_id', $publicId)
            ->value('grupo_ajuste_id');
        abort_unless($id, 404);

        return (int) $id;
    }
}
