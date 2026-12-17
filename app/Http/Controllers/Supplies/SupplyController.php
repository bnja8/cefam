<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Supplies;

use App\Http\Controllers\Controller;
use App\Actions\Supplies\SupplyIndexAction;
use App\Actions\Supplies\SupplyReceiptAction;
use App\Actions\Supplies\SupplyReceiptResolutionAction;
use App\Actions\Supplies\SupplyRequestAction;
use App\Actions\Supplies\SupplySearchAndDetailAction;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\InventoryKardexService;
use App\Services\Inventory\InventoryQuantityConverter;
use App\Services\Alerts\StockAlertService;
use App\Services\Notifications\UserNotificationService;
use App\Services\Records\RecordAccessService;
use App\Services\Supplies\ReceiptResolutionWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

class SupplyController extends Controller
{
    public function searchReceiptProducts(
        Request $request,
        AuditLogger $audit,
        SupplySearchAndDetailAction $query
    ): JsonResponse {
        return $query->searchReceiptProducts($request, $audit);
    }

    public function searchRequestProducts(
        Request $request,
        AuditLogger $audit,
        SupplySearchAndDetailAction $query
    ): JsonResponse
    {
        return $query->searchRequestProducts($request, $audit);
    }

    public function shipmentDetail(string $shipmentPublicId, SupplySearchAndDetailAction $query): JsonResponse
    {
        return $query->shipmentDetail($shipmentPublicId);
    }

    public function showShipment(string $shipmentPublicId, Request $request, SupplySearchAndDetailAction $query): View
    {
        $detail = $query->shipmentDetailData($shipmentPublicId);

        return view('supplies.shipment-show', [
            'canResolveQuality' => $request->user()?->hasPermission('supplies.quality.resolve') ?? false,
            'shipment' => $detail['remesa'],
            'details' => $detail['detalles'],
            'documents' => $detail['documentos'],
        ]);
    }

    public function downloadShipmentDocument(
        string $shipmentPublicId,
        int $documentId,
        SupplySearchAndDetailAction $query
    ) {
        $document = $query->shipmentDocument($shipmentPublicId, $documentId);
        abort_unless(Storage::disk('local')->exists($document->ruta), 404);

        return Storage::disk('local')->download($document->ruta, $document->nombre_original, [
            'Content-Type' => $document->mime,
        ]);
    }

    public function resolveReceipt(
        Request $request,
        string $shipmentPublicId,
        int $detailId,
        AuditLogger $audit,
        StockAlertService $alerts,
        InventoryKardexService $kardex,
        ReceiptResolutionWriter $resolutionWriter,
        SupplyReceiptResolutionAction $action
    ): RedirectResponse|JsonResponse {
        return $action->resolve($request, $shipmentPublicId, $detailId, $audit, $alerts, $kardex, $resolutionWriter);
    }

    public function requestDetail(string $requestPublicId, SupplySearchAndDetailAction $query): JsonResponse
    {
        return $query->requestDetail($requestPublicId);
    }

    public function showRequest(string $requestPublicId, SupplySearchAndDetailAction $query): View
    {
        $detail = $query->requestDetailData($requestPublicId);

        return view('supplies.request-show', [
            'supplyRequest' => $detail['solicitud'],
            'details' => $detail['detalles'],
            'history' => $detail['historial'],
        ]);
    }

    public function receiptRequestLines(
        int $requestId,
        AuditLogger $audit,
        SupplySearchAndDetailAction $query
    ): JsonResponse {
        return $query->receiptRequestLines($requestId, $audit);
    }

    public function index(
        Request $request,
        AuditLogger $audit,
        SupplyIndexAction $query,
        RecordAccessService $recordAccess
    ): View|JsonResponse|RedirectResponse
    {
        return $query->index($request, $audit, $recordAccess);
    }

    public function storeRequest(
        Request $request,
        AuditLogger $audit,
        UserNotificationService $notifications,
        SupplyRequestAction $action,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse
    {
        return $action->storeRequest($request, $audit, $notifications, $recordAccess);
    }

    public function resolveRequest(
        Request $request,
        AuditLogger $audit,
        SupplyRequestAction $action
    ): RedirectResponse|JsonResponse {
        return $action->resolveRequest($request, $audit);
    }

    public function receive(
        Request $request,
        AuditLogger $audit,
        StockAlertService $alerts,
        InventoryQuantityConverter $quantityConverter,
        InventoryKardexService $kardex,
        SupplyReceiptAction $action,
        RecordAccessService $recordAccess,
        ReceiptResolutionWriter $resolutionWriter
    ): RedirectResponse|JsonResponse {
        return $action->receive($request, $audit, $alerts, $quantityConverter, $kardex, $recordAccess, $resolutionWriter);
    }
}
