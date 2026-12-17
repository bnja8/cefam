<?php
// Propósito: Coordina las solicitudes HTTP, aplica autorización y transforma datos para una interfaz o respuesta JSON.

namespace App\Http\Controllers\Carts;

use App\Http\Controllers\Controller;
use App\Actions\Carts\CartIndexAction;
use App\Actions\Carts\CartParoAction;
use App\Actions\Carts\CartPreparationAction;
use App\Actions\Carts\CartTreatmentAction;
use App\Services\Audit\AuditLogger;
use App\Services\Inventory\FefoInventoryAllocator;
use App\Services\Alerts\StockAlertService;
use App\Services\DeliveryOrders\DeliveryOrderLabelService;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CartController extends Controller
{
    public function index(Request $request, CartIndexAction $query, RecordAccessService $recordAccess): View|JsonResponse
    {
        return $query->index($request, $recordAccess);
    }

    public function printUnidosis(
        string $preparationPublicId,
        AuditLogger $audit,
        SedeContext $sedeContext,
        DeliveryOrderLabelService $labelService
    ): View {
        $preparation = $sedeContext->scope(DB::table('preparaciones_unidosis'), 'preparaciones_unidosis.sede_id')
            ->join('tratamientos', 'tratamientos.tratamiento_id', '=', 'preparaciones_unidosis.tratamiento_id')
            ->join('pacientes', 'pacientes.rut', '=', 'tratamientos.paciente_rut')
            ->join('sedes', 'sedes.sede_id', '=', 'preparaciones_unidosis.sede_id')
            ->leftJoin('recetas', 'recetas.receta_id', '=', 'preparaciones_unidosis.receta_id')
            ->join('carros', 'carros.carro_id', '=', 'preparaciones_unidosis.carro_id')
            ->join('usuarios as preparador', 'preparador.rut', '=', 'preparaciones_unidosis.usuario_prepara_rut')
            ->leftJoin('usuarios as confirmador', 'confirmador.rut', '=', 'preparaciones_unidosis.usuario_confirma_rut')
            ->where('preparaciones_unidosis.public_id', $preparationPublicId)
            ->first([
                'preparaciones_unidosis.preparacion_id',
                'preparaciones_unidosis.fecha_preparacion',
                'preparaciones_unidosis.periodo',
                'preparaciones_unidosis.estado',
                'sedes.nombre as sede',
                'recetas.numero_receta',
                'tratamientos.nombre as tratamiento',
                'pacientes.rut as paciente_rut',
                PersonName::expression('pacientes', 'paciente'),
                'carros.nombre as carro',
                PersonName::expression('preparador', 'preparador'),
                PersonName::expression('confirmador', 'confirmador'),
            ]);
        abort_unless($preparation, 404);
        $this->authorizePermission('carts.view', $audit, 'preparaciones_unidosis', (int) $preparation->preparacion_id);

        $labels = DB::table('preparacion_unidosis_detalle as detalle')
            ->join('lotes', 'lotes.lote_id', '=', 'detalle.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('rotulos_unidosis as rotulo', 'rotulo.preparacion_detalle_id', '=', 'detalle.preparacion_detalle_id')
            ->where('detalle.preparacion_id', $preparation->preparacion_id)
            ->orderBy('detalle.preparacion_detalle_id')
            ->get([
                'rotulo.identificador',
                'productos.nombre as medicamento',
                'base_units.codigo as unidad_base_codigo',
                'detalle.cantidad',
                'detalle.horario',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
            ]);

        $printSettings = $labelService->printSettings();
        if ($printSettings['configured']) {
            $audit->record('IMPRESION_ETIQUETAS_UNIDOSIS', 'preparaciones_unidosis', (int) $preparation->preparacion_id, 'EXITOSO', [
                'cantidad_etiquetas' => $labels->count(),
            ]);
        }

        return view('carts.unidosis-print', compact('preparation', 'labels', 'printSettings'));
    }

    public function storeTreatment(Request $request, AuditLogger $audit, CartTreatmentAction $action): RedirectResponse|JsonResponse
    {
        return $action->storeTreatment($request, $audit);
    }

    public function prepare(
        Request $request,
        AuditLogger $audit,
        FefoInventoryAllocator $allocator,
        StockAlertService $alerts,
        RecordAccessService $recordAccess,
        CartPreparationAction $action
    ): RedirectResponse|JsonResponse {
        return $action->prepare($request, $audit, $allocator, $alerts, $recordAccess);
    }

    public function confirm(
        Request $request,
        string $preparationPublicId,
        AuditLogger $audit,
        SedeContext $sedeContext,
        CartParoAction $action
    ): RedirectResponse|JsonResponse
    {
        $preparationId = $sedeContext->scope(DB::table('preparaciones_unidosis'))
            ->where('public_id', $preparationPublicId)
            ->value('preparacion_id');
        abort_unless($preparationId !== null, 404);

        return $action->confirm($request, (int) $preparationId, $audit);
    }

    public function dispenseFromParo(
        Request $request,
        AuditLogger $audit,
        StockAlertService $alerts,
        CartParoAction $action
    ): RedirectResponse|JsonResponse
    {
        return $action->dispenseFromParo($request, $audit, $alerts);
    }
}
