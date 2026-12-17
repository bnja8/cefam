<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Dispensations;

use App\Actions\Dispensations\DispensationIndexAction;
use App\Actions\Dispensations\DispensationPatientOptionsAction;
use App\Actions\Dispensations\DispensationProductSearchAction;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDispensationRequest;
use App\Services\Audit\AuditLogger;
use App\Services\DeliveryOrders\DeliveryOrderData;
use App\Services\Dispensations\DispensationStoreAction;
use App\Services\Patients\PatientRecordArchiver;
use App\Services\Notifications\PatientEmailNotificationService;
use App\Services\Records\RecordAccessService;
use App\Support\People\Rut;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DispensationController extends Controller
{
    public function index(
        Request $request,
        DeliveryOrderData $deliveryOrderData,
        PatientRecordArchiver $recordArchiver,
        RecordAccessService $recordAccess,
        DispensationIndexAction $query
    ): View|JsonResponse {
        return $query->index($request, $deliveryOrderData, $recordArchiver, $recordAccess);
    }

    public function patientOptions(
        string $patientPublicId,
        Request $request,
        DispensationPatientOptionsAction $query,
        RecordAccessService $recordAccess
    ): JsonResponse {
        return $query->patientOptions($patientPublicId, $request, $recordAccess);
    }

    public function selectPatient(string $patientPublicId, Request $request): RedirectResponse
    {
        $patientRut = DB::table('pacientes')
            ->where('public_id', $patientPublicId)
            ->where('activo', true)
            ->value('rut');
        abort_unless($patientRut !== null, 404);
        $request->session()->put('selected_dispensation_patient_rut', $patientRut);

        return redirect()->route('dispensations.index');
    }

    public function searchProducts(
        Request $request,
        DispensationProductSearchAction $query,
        RecordAccessService $recordAccess
    ): JsonResponse {
        return $query->searchProducts($request, $recordAccess);
    }

    public function store(
        StoreDispensationRequest $request,
        string $patientPublicId,
        DispensationStoreAction $storeAction,
        RecordAccessService $recordAccess,
        PatientEmailNotificationService $patientEmails
    ): RedirectResponse|JsonResponse {
        // Reusa la clave de base de datos recuperada por el FormRequest y evita repetir la consulta en este flujo.
        $patientRut = $request->attributes->get('paciente_rut_almacenado')
            ?? DB::table('pacientes')->where('public_id', $patientPublicId)->where('activo', true)->value('rut');
        abort_unless(is_string($patientRut), 404);

        $data = $request->validated();
        if (Rut::limpiarRut((string) ($data['paciente_rut'] ?? '')) !== Rut::limpiarRut($patientRut)) {
            app(AuditLogger::class)->record('ACCESO_DENEGADO', 'pacientes', null, 'RECHAZADO', [
                'motivo' => 'IDENTIFICADOR_DE_PACIENTE_NO_COINCIDE',
                'ruta' => $request->route()?->getName(),
            ]);
            abort(403);
        }
        $data['paciente_rut'] = $patientRut;

        $delivery = $storeAction->store($data);
        if (! ($delivery['idempotent_replay'] ?? false)) {
            $patientEmails->dispensationCreated($patientRut, (int) $delivery['order_id']);
        }
        $orderPublicId = DB::table('ordenes_entrega')
            ->where('orden_entrega_id', $delivery['order_id'])
            ->value('public_id');
        abort_unless(is_string($orderPublicId) && $orderPublicId !== '', 404);

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => [
                'entrega_id' => $delivery['delivery_id'],
                'orden_entrega_id' => $delivery['order_id'],
                'orden_entrega_url' => $recordAccess->signedRoute(
                    'api.v1.delivery-orders.show', 'entregas', $orderPublicId,
                    ['orderPublicId' => $orderPublicId], $request
                ),
                'comprobante_url' => $recordAccess->signedRoute(
                    'delivery-orders.receipt', 'entregas', $orderPublicId,
                    ['orderPublicId' => $orderPublicId], $request
                ),
                'etiquetas_url' => $recordAccess->signedRoute(
                    'api.v1.delivery-orders.labels', 'entregas', $orderPublicId,
                    ['orderPublicId' => $orderPublicId], $request
                ),
                'idempotent_replay' => (bool) ($delivery['idempotent_replay'] ?? false),
                'message' => 'Entrega confirmada; el stock y la trazabilidad fueron actualizados.',
            ]], ($delivery['idempotent_replay'] ?? false) ? 200 : 201)
            : redirect()->route('dispensations.index')
                ->with('delivery_order_id', $delivery['order_id'])
                ->with('delivery_order_public_id', $orderPublicId)
                ->with('status', 'Entrega confirmada; puedes imprimir las etiquetas desde el comprobante.');
    }
}
