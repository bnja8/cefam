<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Carts;

use App\Models\Usuario;
use App\Rules\FourDigitDate;
use App\Services\Records\RecordAccessService;
use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\View\Presenters\UnidosisFormPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CartIndexAction
{
    public function __construct(private readonly UnidosisFormPresenter $unidosisForm) {}

    public function index(Request $request, RecordAccessService $recordAccess): View|JsonResponse
    {
        $user = Auth::user();
        abort_unless($user instanceof Usuario, 401);
        /** @var Usuario $user */
        $sedeContext = app(SedeContext::class);
        $screen = $request->route('screen', 'stock');
        $isJson = $request->routeIs('api.v1.*') || $request->expectsJson();

        $stockFilters = $screen === 'stock' ? $request->validate([
            'buscar_stock' => ['nullable', 'string', 'max:100'],
            'tipo_carro' => ['nullable', Rule::in(['PARO', 'UNIDOSIS'])],
            'estado_producto' => ['nullable', Rule::in(['activo', 'inactivo', 'todos'])],
            'vence_desde' => ['nullable', 'bail', new FourDigitDate()],
            'vence_hasta' => ['nullable', 'bail', new FourDigitDate(), 'after_or_equal:vence_desde'],
        ]) : [];
        $usageFilters = $screen === 'usage' ? $request->validate([
            'buscar_uso' => ['nullable', 'string', 'max:100'],
            'uso_desde' => ['nullable', 'bail', new FourDigitDate()],
            'uso_hasta' => ['nullable', 'bail', new FourDigitDate(), 'after_or_equal:uso_desde'],
        ]) : [];
        $preparationFilters = $screen === 'preparations' ? $request->validate([
            'buscar_preparacion' => ['nullable', 'string', 'max:100'],
            'estado_preparacion' => ['nullable', Rule::in(['PREPARANDO', 'CONFIRMADA', 'ANULADA'])],
            'preparacion_desde' => ['nullable', 'bail', new FourDigitDate()],
            'preparacion_hasta' => ['nullable', 'bail', new FourDigitDate(), 'after_or_equal:preparacion_desde'],
        ]) : [];
        $needsStockOptions = in_array($screen, ['paro-create', 'unidosis-create'], true);
        $carts = $needsStockOptions ? $sedeContext->scope(DB::table('carros'), 'carros.sede_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'carros.ubicacion_id')
            ->orderBy('carros.tipo_carro')
            ->get(['carros.carro_id', 'carros.tipo_carro', 'carros.nombre', 'ubicaciones.ubicacion_id', 'ubicaciones.nombre as ubicacion']) : collect();
        $stockQuery = DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
            ->join('carros', 'carros.ubicacion_id', '=', 'ubicaciones.ubicacion_id')
            ->where('carros.sede_id', $sedeContext->currentSedeId())
            ->where('inventario.cantidad', '>', 0)
            ->where('lotes.estado', 'ACTIVO')
            ->whereDate('lotes.fecha_vencimiento', '>=', now()->toDateString())
            ->when($stockFilters['tipo_carro'] ?? null, fn ($query, $type) => $query->where('carros.tipo_carro', $type))
            ->when($stockFilters['vence_desde'] ?? null, fn ($query, $date) => $query->whereDate('lotes.fecha_vencimiento', '>=', $date))
            ->when($stockFilters['vence_hasta'] ?? null, fn ($query, $date) => $query->whereDate('lotes.fecha_vencimiento', '<=', $date))
            ->when($stockFilters['buscar_stock'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(fn ($query) => $query->where('productos.nombre', 'like', $term)
                    ->orWhere('productos.numero_serie', 'like', $term)
                    ->orWhere('lotes.numero_lote', 'like', $term)
                    ->orWhere('carros.nombre', 'like', $term));
            })
            ->orderBy('carros.tipo_carro')
            ->orderBy('productos.nombre')
            ->orderBy('lotes.fecha_vencimiento');
        $stockColumns = [
            'carros.tipo_carro',
            'carros.nombre as carro',
            'productos.nombre as producto',
            'productos.producto_id',
            'productos.es_controlado',
            'lotes.lote_id',
            'lotes.numero_lote',
            'lotes.fecha_vencimiento',
            'inventario.cantidad',
            'productos.activo as producto_activo',
        ];
        $availableStock = $needsStockOptions
            ? (clone $stockQuery)->where('productos.activo', true)->get($stockColumns)
            : collect();
        $unidosisCartStock = $availableStock->where('tipo_carro', 'UNIDOSIS')
            ->where('es_controlado', false)
            ->groupBy('producto_id')
            ->map(fn ($lots) => (float) $lots->sum('cantidad'));
        $stock = $screen === 'stock'
            ? (clone $stockQuery)
                ->when(($stockFilters['estado_producto'] ?? 'activo') !== 'todos', fn ($query) => $query
                    ->where('productos.activo', ($stockFilters['estado_producto'] ?? 'activo') === 'activo'))
                ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('stock_page'), $stockColumns, 'stock_page')
                ->withQueryString()
            : null;
        $preparations = $screen === 'preparations' ? $sedeContext->scope(DB::table('preparaciones_unidosis'), 'preparaciones_unidosis.sede_id')
            ->join('tratamientos', 'tratamientos.tratamiento_id', '=', 'preparaciones_unidosis.tratamiento_id')
            ->join('pacientes', 'pacientes.rut', '=', 'tratamientos.paciente_rut')
            ->leftJoin('recetas', 'recetas.receta_id', '=', 'preparaciones_unidosis.receta_id')
            ->join('carros', 'carros.carro_id', '=', 'preparaciones_unidosis.carro_id')
            ->join('usuarios as preparador', 'preparador.rut', '=', 'preparaciones_unidosis.usuario_prepara_rut')
            ->leftJoin('usuarios as confirmador', 'confirmador.rut', '=', 'preparaciones_unidosis.usuario_confirma_rut')
            ->when($preparationFilters['preparacion_desde'] ?? null, fn ($query, $date) => $query->where('preparaciones_unidosis.fecha_preparacion', '>=', $date))
            ->when($preparationFilters['preparacion_hasta'] ?? null, fn ($query, $date) => $query->where('preparaciones_unidosis.fecha_preparacion', '<=', $date))
            ->when($preparationFilters['estado_preparacion'] ?? null, fn ($query, $state) => $query->where('preparaciones_unidosis.estado', $state))
            ->when($preparationFilters['buscar_preparacion'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($search, $term) {
                    $query->where('tratamientos.nombre', 'like', $term)
                        ->orWhere('recetas.numero_receta', 'like', $term)
                        ->orWhere('carros.nombre', 'like', $term)
                        ->orWhere('preparaciones_unidosis.periodo', 'like', $term)
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'pacientes', $search);
                        })
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'preparador', $search);
                        });
                });
            })
            ->orderByDesc('preparaciones_unidosis.fecha_preparacion')
            ->orderByDesc('preparaciones_unidosis.preparacion_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('preparaciones_page'), [
                'preparaciones_unidosis.preparacion_id',
                'preparaciones_unidosis.public_id',
                'preparaciones_unidosis.fecha_preparacion',
                'preparaciones_unidosis.periodo',
                'preparaciones_unidosis.estado',
                'tratamientos.nombre as tratamiento',
                'recetas.numero_receta as numero_receta',
                PersonName::expression('pacientes', 'paciente'),
                'carros.nombre as carro',
                PersonName::expression('preparador', 'preparador'),
                PersonName::expression('confirmador', 'confirmador'),
            ], 'preparaciones_page')
            ->withQueryString() : null;
        if ($preparations) {
            $preparations->getCollection()->each(function ($preparation) use ($request, $recordAccess, $isJson): void {
                if (! is_string($preparation->public_id) || $preparation->public_id === '') {
                    $preparation->confirmation_url = null;
                    $preparation->print_url = null;

                    return;
                }

                if ($isJson) {
                    $preparation->confirmation_url = $recordAccess->signedRoute(
                        'api.v1.carts.unidosis.confirm',
                        'unidosis',
                        $preparation->public_id,
                        ['preparationPublicId' => $preparation->public_id],
                        $request
                    );
                }
                $preparation->print_url = $recordAccess->signedRoute(
                    'carts.unidosis.print',
                    'unidosis',
                    $preparation->public_id,
                    ['preparationPublicId' => $preparation->public_id],
                    $request
                );
            });
        }
        $paroUsage = $screen === 'usage' ? $sedeContext->scope(DB::table('movimientos_inventario'), 'movimientos_inventario.sede_id')
            ->join('lotes', 'lotes.lote_id', '=', 'movimientos_inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'movimientos_inventario.ubicacion_id')
            ->join('carros', 'carros.ubicacion_id', '=', 'ubicaciones.ubicacion_id')
            ->join('usuarios', 'usuarios.rut', '=', 'movimientos_inventario.usuario_rut')
            ->where('carros.tipo_carro', 'PARO')
            ->where('movimientos_inventario.referencia_tipo', 'CARRO_PARO')
            ->when($usageFilters['uso_desde'] ?? null, fn ($query, $date) => $query->whereDate('movimientos_inventario.fecha_hora', '>=', $date))
            ->when($usageFilters['uso_hasta'] ?? null, fn ($query, $date) => $query->whereDate('movimientos_inventario.fecha_hora', '<=', $date))
            ->when($usageFilters['buscar_uso'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(fn ($query) => $query->where('productos.nombre', 'like', $term)
                    ->orWhere('productos.numero_serie', 'like', $term)
                    ->orWhere('lotes.numero_lote', 'like', $term)
                    ->orWhere('movimientos_inventario.observacion', 'like', $term)
                    ->orWhere('carros.nombre', 'like', $term)
                    ->orWhere(function ($nameQuery) use ($search) {
                        PersonName::whereMatches($nameQuery, 'usuarios', $search);
                    }));
            })
            ->orderByDesc('movimientos_inventario.fecha_hora')
            ->orderByDesc('movimientos_inventario.movimiento_id')
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('uso_page'), [
                'movimientos_inventario.movimiento_id',
                'movimientos_inventario.fecha_hora',
                'movimientos_inventario.cantidad',
                'movimientos_inventario.observacion',
                'productos.nombre as producto',
                'productos.numero_serie as codigo',
                'lotes.numero_lote',
                'carros.nombre as carro',
                PersonName::expression('usuarios', 'responsable'),
            ], 'uso_page')
            ->withQueryString() : null;
        $preparationIds = $preparations ? $preparations->getCollection()->pluck('preparacion_id')->filter()->values()->all() : [];
        $labels = $screen === 'preparations' ? DB::table('rotulos_unidosis')
            ->join('preparacion_unidosis_detalle', 'preparacion_unidosis_detalle.preparacion_detalle_id', '=', 'rotulos_unidosis.preparacion_detalle_id')
            ->join('preparaciones_unidosis', 'preparaciones_unidosis.preparacion_id', '=', 'preparacion_unidosis_detalle.preparacion_id')
            ->when($preparationIds !== [], fn ($query) => $query->whereIn('preparaciones_unidosis.preparacion_id', $preparationIds))
            ->orderByDesc('rotulos_unidosis.fecha_generacion')
            ->orderByDesc('rotulos_unidosis.rotulo_id')
            ->get([
                'preparaciones_unidosis.preparacion_id',
                'rotulos_unidosis.identificador',
                'rotulos_unidosis.contenido_generado',
                'rotulos_unidosis.fecha_generacion',
            ])
            ->groupBy('preparacion_id') : collect();
        if ($preparations) {
            $preparations->getCollection()->each(function ($preparation) use ($labels) {
                $preparation->labels = $labels->get($preparation->preparacion_id, collect());
            });
        }

        $unidosisRecipes = collect();
        $hasUnidosisPrescriptionBalance = false;
        if ($screen === 'unidosis-create') {
            $sedeId = $sedeContext->writeSedeId();
            $unidosisRecipes = DB::table('recetas')
                ->join('tratamientos', 'tratamientos.tratamiento_id', '=', 'recetas.tratamiento_id')
                ->join('pacientes', 'pacientes.rut', '=', 'tratamientos.paciente_rut')
                ->where('recetas.sede_id', $sedeId)
                ->where('tratamientos.sede_id', $sedeId)
                ->where('recetas.estado', 'VIGENTE')
                ->whereDate('recetas.fecha_emision', '<=', now()->toDateString())
                ->whereDate('recetas.fecha_vencimiento', '>=', now()->toDateString())
                ->where('tratamientos.estado', 'ACTIVO')
                ->whereDate('tratamientos.fecha_inicio', '<=', now()->toDateString())
                ->where(fn ($query) => $query->whereNull('tratamientos.fecha_termino')->orWhereDate('tratamientos.fecha_termino', '>=', now()->toDateString()))
                ->where('pacientes.activo', true)
                ->tap(fn ($query) => PersonName::orderBy($query, 'pacientes'))
                ->orderBy('recetas.fecha_emision')->orderBy('recetas.numero_receta')
                ->get([
                    'recetas.receta_id',
                    'recetas.numero_receta',
                    'tratamientos.tratamiento_id',
                    'tratamientos.nombre as tratamiento',
                    PersonName::expression('pacientes', 'paciente'),
                ]);
            $recipeIds = $unidosisRecipes->pluck('receta_id')->all();
            $dispensed = DB::table('entrega_detalle')
                ->join('entregas', 'entregas.entrega_id', '=', 'entrega_detalle.entrega_id')
                ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
                ->whereIn('entregas.receta_id', $recipeIds)
                ->where('entregas.estado', 'CONFIRMADA')
                ->select('entregas.receta_id', 'lotes.producto_id')
                ->selectRaw('SUM(entrega_detalle.cantidad) as cantidad')
                ->groupBy('entregas.receta_id', 'lotes.producto_id');
            $prepared = DB::table('preparacion_unidosis_detalle')
                ->join('preparaciones_unidosis', 'preparaciones_unidosis.preparacion_id', '=', 'preparacion_unidosis_detalle.preparacion_id')
                ->whereIn('preparaciones_unidosis.receta_id', $recipeIds)
                ->where('preparaciones_unidosis.estado', '<>', 'ANULADA')
                ->select('preparacion_unidosis_detalle.receta_detalle_id')
                ->selectRaw('SUM(preparacion_unidosis_detalle.cantidad) as cantidad')
                ->groupBy('preparacion_unidosis_detalle.receta_detalle_id');
            $details = DB::table('receta_detalle')
                ->join('productos', 'productos.producto_id', '=', 'receta_detalle.producto_id')
                ->leftJoin('unidades_medida', 'unidades_medida.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
                ->leftJoinSub($dispensed, 'dispensado', fn ($join) => $join
                    ->on('dispensado.receta_id', '=', 'receta_detalle.receta_id')
                    ->on('dispensado.producto_id', '=', 'receta_detalle.producto_id'))
                ->leftJoinSub($prepared, 'preparado', fn ($join) => $join
                    ->on('preparado.receta_detalle_id', '=', 'receta_detalle.receta_detalle_id'))
                ->whereIn('receta_detalle.receta_id', $recipeIds)
                ->where('productos.activo', true)
                ->where('productos.es_controlado', false)
                ->whereRaw('receta_detalle.cantidad_indicada > COALESCE(dispensado.cantidad, 0) + COALESCE(preparado.cantidad, 0) + 0.00001')
                ->orderBy('productos.nombre')
                ->get([
                    'receta_detalle.receta_id',
                    'receta_detalle.receta_detalle_id',
                    'receta_detalle.producto_id',
                    DB::raw('COALESCE(receta_detalle.producto_nombre_snapshot, productos.nombre) as producto'),
                    'receta_detalle.producto_concentracion_snapshot',
                    'receta_detalle.producto_forma_snapshot',
                    'unidades_medida.codigo as unidad_base_codigo',
                    'receta_detalle.via_administracion',
                    'receta_detalle.dosis',
                    'receta_detalle.unidades_por_toma',
                    'receta_detalle.frecuencia',
                    'receta_detalle.horario',
                    'receta_detalle.duracion_dias',
                    'receta_detalle.indicaciones',
                    'receta_detalle.cantidad_indicada',
                    DB::raw('COALESCE(dispensado.cantidad, 0) as cantidad_dispensada'),
                    DB::raw('COALESCE(preparado.cantidad, 0) as cantidad_preparada'),
                ])
                ->groupBy('receta_id');
            $hasUnidosisPrescriptionBalance = $details->isNotEmpty();
            $unidosisRecipes = $unidosisRecipes->map(function ($recipe) use ($details, $unidosisCartStock) {
                $recipe->detalles = $details->get($recipe->receta_id, collect())
                    ->each(function ($detail) use ($unidosisCartStock): void {
                        $detail->cantidad_restante = max(
                            0,
                            (float) $detail->cantidad_indicada
                                - (float) $detail->cantidad_dispensada
                                - (float) $detail->cantidad_preparada
                        );
                        $detail->stock_disponible = (float) ($unidosisCartStock->get($detail->producto_id) ?? 0);
                    })
                    ->filter(fn ($detail) => $detail->cantidad_restante > 0 && $detail->stock_disponible > 0)
                    ->values();

                return $recipe;
            })->filter(fn ($recipe) => $recipe->detalles->isNotEmpty())->values();
        }

        $data = [
            'screen' => $screen,
            'carts' => $carts,
            'stock' => $stock,
            'stockFilters' => $stockFilters,
            'usageFilters' => $usageFilters,
            'preparationFilters' => $preparationFilters,
            'paroUsage' => $paroUsage,
            'preparations' => $preparations,
            'paroLots' => $availableStock->where('tipo_carro', 'PARO')->where('es_controlado', false)->values(),
            'unidosisRecipes' => $unidosisRecipes,
            'hasUnidosisPrescriptionBalance' => $hasUnidosisPrescriptionBalance,
            'unidosisCartStock' => $unidosisCartStock,
            'unidosisCart' => $carts->firstWhere('tipo_carro', 'UNIDOSIS'),
            'paroCart' => $carts->firstWhere('tipo_carro', 'PARO'),
            'isPharmacist' => $user->hasAnyRoleInSite(
                ['Químico Farmacéutico'],
                $sedeContext->currentSedeId($user) ?? 0
            ),
        ];

        if ($isJson) {
            return response()->json(['data' => $data]);
        }

        $unidosisRecipes->each(function (object $recipe): void {
            $recipe->details_json = $this->unidosisForm->encodeDetails($recipe->detalles);
        });

        $canConfirmUnidosis = $screen === 'preparations'
            && $data['isPharmacist']
            && $user->hasRoutePermissions('carts.unidosis.confirm');
        if ($canConfirmUnidosis) {
            $preparations->getCollection()->each(function (object $preparation) use ($recordAccess, $request): void {
                if ($preparation->estado === 'PREPARANDO' && is_string($preparation->public_id) && $preparation->public_id !== '') {
                    $preparation->confirmation_url = $recordAccess->signedRoute(
                        'carts.unidosis.confirm', 'unidosis', $preparation->public_id,
                        ['preparationPublicId' => $preparation->public_id], $request,
                    );
                }
            });
        }

        return view('carts.index', [...$data, 'canConfirmUnidosis' => $canConfirmUnidosis]);
    }
}
