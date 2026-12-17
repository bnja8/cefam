<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Supplies;

use App\Models\Usuario;
use App\Services\Audit\AuditLogger;
use App\Services\Notifications\UserNotificationService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplyRequestAction
{
    public function storeRequest(
        Request $request,
        AuditLogger $audit,
        UserNotificationService $notifications,
        RecordAccessService $recordAccess
    ): RedirectResponse|JsonResponse {
        $this->authorizeSupplyOperation($audit, 'supplies.request', 'solicitudes_reposicion');
        $sedeId = app(SedeContext::class)->writeSedeId();
        $data = $request->validate([
            'unidad_solicitante' => ['nullable', 'string', 'max:120'],
            'prioridad' => ['nullable', Rule::in(['BAJA', 'NORMAL', 'ALTA', 'URGENTE'])],
            'motivo' => ['required', 'string', 'max:2000'],
            'fecha_requerida' => ['nullable', 'date', 'after_or_equal:today'],
            'observaciones' => ['nullable', 'string', 'max:4000'],
            'detalles' => ['required', 'array', 'min:1', 'max:100'],
            'detalles.*' => ['required', 'array'],
            'detalles.*.producto_id' => ['required', 'integer', Rule::exists('productos', 'producto_id')->where('activo', true)],
            'detalles.*.cantidad_solicitada' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
            'detalles.*.cantidad_objetivo' => ['nullable', 'numeric', 'decimal:0,2', 'gte:0'],
            'detalles.*.ubicacion_destino_id' => ['nullable', 'integer', Rule::exists('ubicaciones', 'ubicacion_id')->where('sede_id', $sedeId)],
            'detalles.*.vida_util_minima_dias' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ], [
            'detalles.*.producto_id.exists' => 'Selecciona un producto activo del catálogo.',
            'detalles.*.ubicacion_destino_id.exists' => 'Selecciona una ubicación de destino de tu sede.',
        ], [
            'detalles.*.producto_id' => 'producto de la línea :position',
            'detalles.*.cantidad_solicitada' => 'cantidad solicitada de la línea :position',
            'detalles.*.cantidad_objetivo' => 'cantidad objetivo de la línea :position',
            'detalles.*.ubicacion_destino_id' => 'ubicación de destino de la línea :position',
            'detalles.*.vida_util_minima_dias' => 'vida útil mínima de la línea :position',
        ]);

        $productIds = array_map('intval', array_column($data['detalles'], 'producto_id'));
        if (count($productIds) !== count(array_unique($productIds))) {
            throw ValidationException::withMessages([
                'detalles' => 'Cada producto debe aparecer una sola vez por solicitud. Elimina la línea repetida y suma su cantidad en una sola línea.',
            ]);
        }

        $requestId = DB::transaction(function () use ($data, $audit, $notifications, $productIds, $sedeId) {
            foreach ($data['detalles'] as $detail) {
                $activeProduct = DB::table('productos')->where('producto_id', $detail['producto_id'])
                    ->where('activo', true)->lockForUpdate()->first(['producto_id']);
                if (! $activeProduct) {
                    throw ValidationException::withMessages([
                        'detalles' => 'No se puede solicitar reposición de un producto inactivo.',
                    ]);
                }
            }

            $requestId = DB::table('solicitudes_reposicion')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'estado' => 'SOLICITADA',
                'origen_solicitud' => 'MANUAL',
                'usuario_rut' => Auth::id(),
                'sede_id' => $sedeId,
                'unidad_solicitante' => isset($data['unidad_solicitante']) ? trim($data['unidad_solicitante']) : null,
                'prioridad' => $data['prioridad'] ?? 'NORMAL',
                'motivo' => trim($data['motivo']),
                'fecha_requerida' => $data['fecha_requerida'] ?? null,
                'observaciones' => isset($data['observaciones']) ? trim($data['observaciones']) : null,
            ]);
            foreach ($data['detalles'] as $detail) {
                $stockQuery = DB::table('inventario')
                    ->join('lotes', 'lotes.lote_id', '=', 'inventario.lote_id')
                    ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                    ->where('lotes.producto_id', $detail['producto_id'])
                    ->where('ubicaciones.sede_id', $sedeId)
                    ->where('lotes.estado', 'ACTIVO')
                    ->whereDate('lotes.fecha_vencimiento', '>=', today()->toDateString());
                if (! empty($detail['ubicacion_destino_id'])) {
                    $stockQuery->where('inventario.ubicacion_id', $detail['ubicacion_destino_id']);
                }
                $stockActual = (float) $stockQuery->sum('inventario.cantidad');
                $minimumQuery = DB::table('stock_minimos_ubicacion')
                    ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'stock_minimos_ubicacion.ubicacion_id')
                    ->where('stock_minimos_ubicacion.producto_id', $detail['producto_id'])
                    ->where('ubicaciones.sede_id', $sedeId);
                if (! empty($detail['ubicacion_destino_id'])) {
                    $minimumQuery->where('stock_minimos_ubicacion.ubicacion_id', $detail['ubicacion_destino_id']);
                }
                $stockMinimo = (float) $minimumQuery->sum('stock_minimos_ubicacion.stock_minimo');
                DB::table('solicitud_reposicion_detalle')->insert([
                    'solicitud_id' => $requestId,
                    'producto_id' => $detail['producto_id'],
                    'cantidad_solicitada' => $detail['cantidad_solicitada'],
                    'cantidad_aprobada' => 0,
                    'stock_actual' => $stockActual,
                    'stock_minimo' => $stockMinimo,
                    'cantidad_objetivo' => $detail['cantidad_objetivo'] ?? null,
                    'ubicacion_destino_id' => $detail['ubicacion_destino_id'] ?? null,
                    'vida_util_minima_dias' => $detail['vida_util_minima_dias'] ?? null,
                ]);
            }

            DB::table('historial_solicitudes')->insert([
                'tipo_solicitud' => 'REPOSICION',
                'solicitud_id' => $requestId,
                'estado_anterior' => null,
                'estado_nuevo' => 'SOLICITADA',
                'usuario_rut' => Auth::id(),
                'motivo' => trim($data['motivo']),
                'fecha_hora' => now(),
            ]);
            $audit->record('SOLICITUD_REPOSICION', 'solicitudes_reposicion', $requestId, 'EXITOSO', [
                'lineas' => count($data['detalles']),
                'prioridad' => $data['prioridad'] ?? 'NORMAL',
            ]);
            $notifications->replenishmentRequested($requestId, $productIds);

            return $requestId;
        });

        if ($request->expectsJson()) {
            $publicId = DB::table('solicitudes_reposicion')
                ->where('solicitud_id', $requestId)
                ->value('public_id');

            return response()->json([
                'message' => 'Solicitud creada.',
                'solicitud_id' => $requestId,
                'public_id' => $publicId,
                'detail_url' => $recordAccess->signedRoute(
                    'api.v1.supplies.requests.show',
                    'reposiciones',
                    $publicId,
                    ['requestPublicId' => $publicId],
                    $request
                ),
            ], 201);
        }

        return redirect()->route('supplies.requests.index')->with('status', 'Solicitud de reposición enviada para autorización.');
    }

    public function resolveRequest(Request $request, AuditLogger $audit): RedirectResponse|JsonResponse
    {
        $this->authorizeSupplyOperation($audit, 'supplies.requests.resolve', 'solicitudes_reposicion');
        $data = $request->validate([
            'decision' => ['required', Rule::in(['AUTORIZAR', 'RECHAZAR'])],
            'motivo_resolucion' => ['required_if:decision,RECHAZAR', 'nullable', 'string', 'max:2000'],
            'cantidades_aprobadas' => ['sometimes', 'array'],
            'cantidades_aprobadas.*' => ['required', 'numeric', 'decimal:0,2', 'gte:0'],
        ]);
        $requestPublicId = (string) $request->route('requestPublicId');
        $sedeId = app(SedeContext::class)->writeSedeId();

        DB::transaction(function () use ($data, $requestPublicId, $sedeId, $audit): void {
            $supplyRequest = DB::table('solicitudes_reposicion')
                ->where('public_id', $requestPublicId)
                ->where('sede_id', $sedeId)
                ->lockForUpdate()
                ->first();
            if (! $supplyRequest) {
                abort(404);
            }
            $requestId = (int) $supplyRequest->solicitud_id;
            if ($supplyRequest->estado !== 'SOLICITADA') {
                throw ValidationException::withMessages([
                    'decision' => 'Solo se pueden resolver solicitudes en estado SOLICITADA.',
                ]);
            }
            if ((string) $supplyRequest->usuario_rut === (string) Auth::id()) {
                throw ValidationException::withMessages([
                    'decision' => 'La persona solicitante no puede autorizar su propia solicitud.',
                ]);
            }

            $details = DB::table('solicitud_reposicion_detalle')
                ->where('solicitud_id', $requestId)
                ->lockForUpdate()
                ->get();
            $newStatus = $data['decision'] === 'AUTORIZAR' ? 'AUTORIZADA' : 'RECHAZADA';
            if ($newStatus === 'AUTORIZADA') {
                $quantities = $data['cantidades_aprobadas'] ?? [];
                $approvedTotal = 0.0;
                foreach ($details as $detail) {
                    $approved = (float) ($quantities[$detail->solicitud_detalle_id] ?? $detail->cantidad_solicitada);
                    if ($approved > (float) $detail->cantidad_solicitada) {
                        throw ValidationException::withMessages([
                            'cantidades_aprobadas' => 'La cantidad aprobada no puede superar la cantidad solicitada.',
                        ]);
                    }
                    $approvedTotal += $approved;
                    DB::table('solicitud_reposicion_detalle')
                        ->where('solicitud_detalle_id', $detail->solicitud_detalle_id)
                        ->update(['cantidad_aprobada' => $approved]);
                }
                if ($approvedTotal <= 0) {
                    throw ValidationException::withMessages([
                        'cantidades_aprobadas' => 'Aprueba una cantidad mayor que cero para al menos un producto.',
                    ]);
                }
            }

            $resolutionReason = isset($data['motivo_resolucion']) ? trim($data['motivo_resolucion']) : null;
            DB::table('solicitudes_reposicion')->where('solicitud_id', $requestId)->update([
                'estado' => $newStatus,
                'usuario_autoriza_rut' => Auth::id(),
                'fecha_autorizacion' => now(),
                'motivo_resolucion' => $resolutionReason,
            ]);
            DB::table('historial_solicitudes')->insert([
                'tipo_solicitud' => 'REPOSICION',
                'solicitud_id' => $requestId,
                'estado_anterior' => 'SOLICITADA',
                'estado_nuevo' => $newStatus,
                'usuario_rut' => Auth::id(),
                'motivo' => $resolutionReason ?? 'Solicitud de reposición autorizada.',
                'fecha_hora' => now(),
            ]);
            $audit->record(
                $newStatus === 'AUTORIZADA' ? 'AUTORIZACION_REPOSICION' : 'RECHAZO_REPOSICION',
                'solicitudes_reposicion',
                $requestId,
                $newStatus,
                ['motivo_resolucion' => $resolutionReason]
            );
        });

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Solicitud resuelta.']);
        }

        return redirect()->route('supplies.requests.index')->with('status', 'Solicitud resuelta correctamente.');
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
