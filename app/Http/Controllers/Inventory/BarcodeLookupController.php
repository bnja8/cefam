<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.


namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Requests\LookupBarcodeRequest;
use App\Services\Inventory\BarcodeLookupService;
use App\Services\Records\RecordAccessService;
use Illuminate\Http\JsonResponse;

class BarcodeLookupController extends Controller
{
    public function __invoke(
        LookupBarcodeRequest $request,
        BarcodeLookupService $lookup,
        RecordAccessService $recordAccess
    ): JsonResponse
    {
        $product = $lookup->findProduct($request->validated('codigo_barra'));

        if (! $product) {
            return response()->json(['message' => 'No hay un producto activo asociado a ese código de barras.'], 404);
        }

        $publicId = (string) ($product['public_id'] ?? '');
        $product['fefo_url'] = $publicId !== ''
            ? $recordAccess->signedRoute(
                'products.api.fefo',
                'productos',
                $publicId,
                ['productPublicId' => $publicId],
                $request
            )
            : null;

        return response()->json($product);
    }
}
