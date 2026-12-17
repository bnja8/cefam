<?php
// Propósito: Prepara datos o enlaces derivados para las vistas de Laravel.

namespace App\View\Presenters;

use App\Models\Usuario;
use App\Services\Records\RecordAccessService;
use Illuminate\Http\Request;

final class DeliveryPrintLinks
{
    public function __construct(private readonly RecordAccessService $records) {}

    public function receipt(string $orderPublicId, Request $request): string
    {
        return $this->signedLink('delivery-orders.receipt', $orderPublicId, $request);
    }

    public function labels(string $orderPublicId, Request $request): ?string
    {
        return $this->canPrint($request) ? $this->signedLink('delivery-orders.labels', $orderPublicId, $request) : null;
    }

    public function forOrder(?array $deliveryOrder, Request $request): array
    {
        $orderId = $deliveryOrder['order']->public_id ?? null;
        if (! is_string($orderId) || $orderId === '' || ! $this->canPrint($request)) {
            return ['receipt' => null, 'labels' => null, 'details' => []];
        }

        $labelsByDetail = [];
        foreach ($deliveryOrder['details'] as $detail) {
            if (is_string($detail->public_id) && $detail->public_id !== '') {
                $labelsByDetail[$detail->public_id] = $this->signedLink(
                    'delivery-orders.label', $orderId, $request, ['detailPublicId' => $detail->public_id],
                );
            }
        }

        return [
            'receipt' => $this->receipt($orderId, $request),
            'labels' => $this->signedLink('delivery-orders.labels', $orderId, $request),
            'details' => $labelsByDetail,
        ];
    }

    private function canPrint(Request $request): bool
    {
        $user = $request->user();

        return $user instanceof Usuario && $user->hasRoutePermissions('delivery-orders.labels');
    }

    private function signedLink(string $route, string $orderPublicId, Request $request, array $parameters = []): string
    {
        return $this->records->signedRoute($route, 'entregas', $orderPublicId, [
            'orderPublicId' => $orderPublicId,
            ...$parameters,
        ], $request);
    }
}
