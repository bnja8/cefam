<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.


namespace App\Http\Controllers\DeliveryOrders;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\DeliveryOrders\DeliveryOrderData;
use App\Services\DeliveryOrders\DeliveryOrderLabelService;
use App\Services\Patients\ClinicalHistoryAccessService;
use App\View\Presenters\DeliveryPrintLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DeliveryOrderController extends Controller
{
    public function show(
        Request $request,
        string $orderPublicId,
        DeliveryOrderData $orderData,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit,
        DeliveryPrintLinks $printLinks,
    ): View|JsonResponse
    {
        $orderId = $this->orderId($orderPublicId);
        $this->authorizeOrderSiteAccess($request, $orderId, $clinicalHistory, $audit, true);
        ['order' => $order, 'details' => $details] = $orderData->forOrder($orderId);

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => compact('order', 'details')])
            : view('delivery-orders.show', compact('order', 'details') + [
                'labelsUrl' => $printLinks->labels($orderPublicId, $request),
            ]);
    }

    public function receipt(
        Request $request,
        string $orderPublicId,
        DeliveryOrderData $orderData,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View
    {
        $this->authorizePermission('dispensations.print', $audit, 'entregas');
        $orderId = $this->orderId($orderPublicId);
        $this->authorizeOrderSiteAccess($request, $orderId, $clinicalHistory, $audit, true);
        return view('delivery-orders.receipt', $orderData->forOrder($orderId));
    }

    public function labels(
        Request $request,
        string $orderPublicId,
        DeliveryOrderLabelService $labelService,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View|JsonResponse
    {
        $this->authorizePermission('dispensations.print', $audit, 'entregas');
        $orderId = $this->orderId($orderPublicId);
        $this->authorizeOrderSiteAccess($request, $orderId, $clinicalHistory, $audit, false);
        $data = $labelService->forOrder($orderId);
        $this->recordLabelRequest($orderId, $data['details']->count(), $data['printSettings']['configured'], $audit);

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => $data])
            : view('delivery-orders.label', $data);
    }

    public function label(
        Request $request,
        string $orderPublicId,
        string $detailPublicId,
        DeliveryOrderLabelService $labelService,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit
    ): View|JsonResponse {
        $this->authorizePermission('dispensations.print', $audit, 'entregas');
        $orderId = $this->orderId($orderPublicId);
        $this->authorizeOrderSiteAccess($request, $orderId, $clinicalHistory, $audit, false);
        $detailId = DB::table('entrega_detalle')
            ->join('ordenes_entrega', 'ordenes_entrega.entrega_id', '=', 'entrega_detalle.entrega_id')
            ->where('ordenes_entrega.orden_entrega_id', $orderId)
            ->where('entrega_detalle.public_id', $detailPublicId)
            ->value('entrega_detalle.entrega_detalle_id');
        abort_unless($detailId !== null, 404);
        $data = $labelService->forOrder($orderId, $detailId);
        $this->recordLabelRequest($orderId, $data['details']->count(), $data['printSettings']['configured'], $audit);

        if ($request->routeIs('api.v1.*') || $request->expectsJson()) {
            return response()->json(['data' => ['detail' => $data['details']->first()]]);
        }

        return view('delivery-orders.label', $data);
    }

    private function recordLabelRequest(int $orderId, int $labelCount, bool $printReady, AuditLogger $audit): void
    {
        if (! $printReady) {
            return;
        }

        $isReprint = DB::table('auditoria')
            ->where('entidad', 'ordenes_entrega')
            ->where('registro_id', $orderId)
            ->whereIn('accion', ['SOLICITUD_ETIQUETAS', 'REIMPRESION_ETIQUETAS'])
            ->exists();

        $audit->record(
            $isReprint ? 'REIMPRESION_ETIQUETAS' : 'SOLICITUD_ETIQUETAS',
            'ordenes_entrega',
            $orderId,
            'EXITOSO',
            ['cantidad_etiquetas' => $labelCount]
        );
    }

    private function orderId(string $orderPublicId): int
    {
        $orderId = DB::table('ordenes_entrega')
            ->where('public_id', $orderPublicId)
            ->value('orden_entrega_id');
        abort_unless($orderId !== null, 404);

        return (int) $orderId;
    }

    private function authorizeOrderSiteAccess(
        Request $request,
        int $orderId,
        ClinicalHistoryAccessService $clinicalHistory,
        AuditLogger $audit,
        bool $allowInterSiteRead
    ): void {
        $record = DB::table('entregas')
            ->join('ordenes_entrega', 'ordenes_entrega.entrega_id', '=', 'entregas.entrega_id')
            ->where('ordenes_entrega.orden_entrega_id', $orderId)
            ->first(['entregas.entrega_id', 'entregas.paciente_rut', 'entregas.sede_id']);
        abort_unless($record, 404);
        $user = $request->user();
        abort_unless($user instanceof Usuario, 403);
        $scope = $clinicalHistory->scopeForPatient($user, (string) $record->paciente_rut);
        $sameSite = $scope['active_sede_id'] === (int) $record->sede_id;
        $interSiteRead = $allowInterSiteRead
            && $clinicalHistory->allowsRecordRead($user, (string) $record->paciente_rut, (int) $record->sede_id);
        if (! $sameSite && ! $interSiteRead) {
            $clinicalHistory->recordDenied(
                $user,
                'entregas',
                (int) $record->entrega_id,
                (int) ($scope['active_sede_id'] ?? 0),
                (int) $record->sede_id,
                $audit
            );
        }

        if (! $sameSite && $scope['can_view_inter_site']) {
            $audit->record('CONSULTA_DOCUMENTO_CLINICO_INTERSEDE', 'entregas', (int) $record->entrega_id, 'EXITOSO', [
                'sede_contexto_id' => $scope['active_sede_id'],
                'sede_origen_id' => (int) $record->sede_id,
                'contexto_ingreso_id' => $scope['context_intake_id'],
            ]);
        }
    }
}
