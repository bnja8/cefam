<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Reports;

use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ReportQueryService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function deliveries(array $filters)
    {
        return $this->sedeContext->scope(DB::table('entregas'), 'entregas.sede_id')
            ->join('entrega_detalle', 'entrega_detalle.entrega_id', '=', 'entregas.entrega_id')
            ->join('pacientes', 'pacientes.rut', '=', 'entregas.paciente_rut')
            ->join('lotes', 'lotes.lote_id', '=', 'entrega_detalle.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('usuarios', 'usuarios.rut', '=', 'entregas.usuario_rut')
            ->where('entregas.estado', 'CONFIRMADA')
            ->when(isset($filters['sede_id']), fn ($query) => $query->where('entregas.sede_id', $filters['sede_id']))
            ->when(isset($filters['desde']), fn ($query) => $query->where('entregas.fecha_hora', '>=', $filters['desde']))
            ->when(isset($filters['hasta']), fn ($query) => $query->where('entregas.fecha_hora', '<', Carbon::parse($filters['hasta'])->addDay()->toDateString()))
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->when($filters['buscar_entrega'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($term, $search) {
                    $query->where('productos.nombre', 'like', $term)
                        ->orWhere('productos.numero_serie', 'like', $term)
                        ->orWhere('lotes.numero_lote', 'like', $term)
                        ->orWhere('entregas.entrega_id', 'like', $term)
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'pacientes.rut', $search))
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'pacientes', $search);
                        });
                });
            })
            ->orderBy('entrega_detalle.entrega_detalle_id')
            ->select([
                'entregas.fecha_hora',
                'entregas.entrega_id',
                PersonName::expression('pacientes', 'paciente'),
                'productos.nombre as producto',
                'productos.numero_serie as codigo_producto',
                'lotes.numero_lote',
                'entrega_detalle.cantidad',
                'base_units.codigo as unidad_base_codigo',
                'base_units.nombre as unidad_base_nombre',
                PersonName::expression('usuarios', 'responsable'),
            ]);
    }

    public function inventory(array $filters = [])
    {
        $query = DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('categorias_producto', 'categorias_producto.categoria_id', '=', 'productos.categoria_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id');

        return $this->sedeContext->scope($query, 'ubicaciones.sede_id')
            ->leftJoin('stock_minimos_ubicacion', function ($join) {
                $join->on('stock_minimos_ubicacion.producto_id', '=', 'lotes.producto_id')
                    ->on('stock_minimos_ubicacion.ubicacion_id', '=', 'inventario.ubicacion_id');
            })
            ->where('inventario.cantidad', '>', 0)
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->orderBy('inventario.inventario_id')
            ->select([
                'inventario.inventario_id',
                'productos.nombre as producto',
                'productos.numero_serie as codigo_producto',
                'categorias_producto.nombre as categoria',
                'base_units.codigo as unidad_base_codigo',
                'base_units.nombre as unidad_base_nombre',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'lotes.estado',
                'ubicaciones.nombre as ubicacion',
                'inventario.cantidad',
                'stock_minimos_ubicacion.stock_minimo',
            ]);
    }

    public function expiring(array $filters = [])
    {
        $query = DB::table('productos')
            ->join('lotes', 'lotes.producto_id', '=', 'productos.producto_id')
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id');

        return $this->sedeContext->scope($query, 'ubicaciones.sede_id')
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('inventario.cantidad', '>', 0)
            ->where('lotes.fecha_vencimiento', '<=', now()->addDays(30)->toDateString())
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->orderBy('lotes.fecha_vencimiento')
            ->orderBy('inventario.inventario_id')
            ->select([
                'inventario.inventario_id',
                'productos.nombre as producto',
                'productos.numero_serie as codigo_producto',
                'base_units.codigo as unidad_base_codigo',
                'base_units.nombre as unidad_base_nombre',
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'ubicaciones.nombre as ubicacion',
                'inventario.cantidad',
            ]);
    }

    public function movements(array $filters)
    {
        $query = DB::table('movimientos_inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'movimientos_inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'movimientos_inventario.ubicacion_id')
            ->join('sedes', 'sedes.sede_id', '=', 'ubicaciones.sede_id')
            ->leftJoin('usuarios', 'usuarios.rut', '=', 'movimientos_inventario.usuario_rut');

        return $this->sedeContext->scope($query, 'ubicaciones.sede_id')
            ->when(isset($filters['sede_id']), fn ($query) => $query->where('ubicaciones.sede_id', $filters['sede_id']))
            ->when(isset($filters['ubicacion_id']), fn ($query) => $query->where('ubicaciones.ubicacion_id', $filters['ubicacion_id']))
            ->when(isset($filters['desde']), fn ($query) => $query->where('movimientos_inventario.fecha_hora', '>=', $filters['desde']))
            ->when(isset($filters['hasta']), fn ($query) => $query->where('movimientos_inventario.fecha_hora', '<', Carbon::parse($filters['hasta'])->addDay()->toDateString()))
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->when($filters['tipo_movimiento'] ?? null, fn ($query, $type) => $query->where('movimientos_inventario.tipo_movimiento', $type))
            ->when($filters['buscar_movimiento'] ?? $filters['buscar_kardex'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($search, $term) {
                    $query->where('productos.nombre', 'like', $term)
                        ->orWhere('productos.numero_serie', 'like', $term)
                        ->orWhere('lotes.numero_lote', 'like', $term)
                        ->orWhere('movimientos_inventario.tipo_movimiento', 'like', $term)
                        ->orWhere('ubicaciones.nombre', 'like', $term)
                        ->orWhere('movimientos_inventario.referencia_tipo', 'like', $term)
                        ->orWhere('movimientos_inventario.referencia_id', 'like', $term)
                        ->orWhere('movimientos_inventario.observacion', 'like', $term)
                        ->orWhere(function ($nameQuery) use ($search) {
                            PersonName::whereMatches($nameQuery, 'usuarios', $search);
                        });
                });
            })
            ->orderByDesc('movimientos_inventario.fecha_hora')
            ->orderByDesc('movimientos_inventario.movimiento_id')
            ->select([
                'movimientos_inventario.movimiento_id',
                'movimientos_inventario.sede_id',
                'ubicaciones.sede_id as sede_ubicacion_id',
                'sedes.nombre as sede',
                'ubicaciones.nombre as ubicacion',
                'movimientos_inventario.ubicacion_id',
                'movimientos_inventario.lote_id',
                'lotes.producto_id',
                'movimientos_inventario.fecha_hora',
                'productos.nombre as producto',
                'productos.public_id as producto_public_id',
                'productos.numero_serie as codigo_producto',
                'lotes.numero_lote',
                'movimientos_inventario.tipo_movimiento',
                'movimientos_inventario.cantidad',
                'movimientos_inventario.unidad_base_codigo',
                'base_units.nombre as unidad_base_nombre',
                'movimientos_inventario.cantidad_original',
                'movimientos_inventario.unidad_ingresada',
                'movimientos_inventario.factor_conversion',
                'movimientos_inventario.cantidad_envases',
                'movimientos_inventario.unidades_sueltas',
                'movimientos_inventario.presentacion_nombre',
                PersonName::expression('usuarios', 'responsable'),
                'movimientos_inventario.referencia_tipo',
                'movimientos_inventario.referencia_id',
                'movimientos_inventario.observacion',
            ])
            ->selectRaw("CASE WHEN movimientos_inventario.tipo_movimiento IN ('RECEPCION', 'TRASPASO_ENTRADA', 'AJUSTE_ENTRADA') THEN 'ENTRADA' ELSE 'SALIDA' END as direccion")
            ->selectRaw("CASE WHEN movimientos_inventario.tipo_movimiento IN ('RECEPCION', 'TRASPASO_ENTRADA', 'AJUSTE_ENTRADA') THEN movimientos_inventario.cantidad ELSE -movimientos_inventario.cantidad END as cantidad_firmada");
    }

    public function controlledMovements(array $filters)
    {
        return $this->sedeContext->scope(DB::table('movimientos_controlados'), 'movimientos_controlados.sede_id')
            ->join('lotes', 'lotes.lote_id', '=', 'movimientos_controlados.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('usuarios as responsible', 'responsible.rut', '=', 'movimientos_controlados.usuario_responsable_rut')
            ->leftJoin('usuarios as authorizer', 'authorizer.rut', '=', 'movimientos_controlados.usuario_autoriza_rut')
            ->when(isset($filters['desde']), fn ($query) => $query->where('movimientos_controlados.fecha_hora', '>=', $filters['desde']))
            ->when(isset($filters['hasta']), fn ($query) => $query->where('movimientos_controlados.fecha_hora', '<', Carbon::parse($filters['hasta'])->addDay()->toDateString()))
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->orderByDesc('movimientos_controlados.fecha_hora')->orderByDesc('movimientos_controlados.movimiento_controlado_id')
            ->select([
                'movimientos_controlados.fecha_hora', 'productos.nombre as producto', 'productos.numero_serie as codigo_producto',
                'lotes.numero_lote', 'movimientos_controlados.tipo_movimiento', 'movimientos_controlados.cantidad',
                'base_units.codigo as unidad_base_codigo',
                'base_units.nombre as unidad_base_nombre',
                PersonName::expression('responsible', 'responsable'), PersonName::expression('authorizer', 'autorizador'),
                'movimientos_controlados.firmado', 'movimientos_controlados.referencia_tipo', 'movimientos_controlados.referencia_id',
                'movimientos_controlados.observacion',
            ]);
    }

    public function kardex(array $filters)
    {
        return $this->movements($filters);
    }

    public function kardexExport(array $filters)
    {
        $movements = DB::query()
            ->fromSub($this->movements($filters)->reorder(), 'movement_records')
            ->select([
                'movement_records.fecha_hora',
                'movement_records.movimiento_id',
                'movement_records.sede',
                'movement_records.ubicacion',
                'movement_records.producto',
                'movement_records.codigo_producto',
                'movement_records.numero_lote',
                'movement_records.tipo_movimiento',
                'movement_records.direccion',
                'movement_records.cantidad_firmada',
                'movement_records.unidad_base_nombre',
                'movement_records.unidad_base_codigo',
                'movement_records.referencia_tipo',
                'movement_records.referencia_id',
                'movement_records.responsable',
                'movement_records.observacion',
            ])
            ->selectRaw('NULL as documento_recepcion, NULL as motivo_archivado, \'MOVIMIENTO\' as tipo_registro');

        $archived = DB::table('kardex_inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'kardex_inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'kardex_inventario.ubicacion_id')
            ->leftJoin('sedes', 'sedes.sede_id', '=', 'ubicaciones.sede_id')
            ->when(isset($filters['sede_id']), fn ($query) => $query->where('ubicaciones.sede_id', $filters['sede_id']))
            ->when(isset($filters['ubicacion_id']), fn ($query) => $query->where('ubicaciones.ubicacion_id', $filters['ubicacion_id']))
            ->when(isset($filters['desde']), fn ($query) => $query->where('kardex_inventario.fecha_hora', '>=', $filters['desde']))
            ->when(isset($filters['hasta']), fn ($query) => $query->where('kardex_inventario.fecha_hora', '<', Carbon::parse($filters['hasta'])->addDay()->toDateString()))
            ->when(isset($filters['tipo_movimiento']), fn ($query) => $query->whereRaw('1 = 0'))
            ->when($filters['buscar_kardex'] ?? null, function ($query, string $search): void {
                $term = '%'.$search.'%';
                $query->where(function ($searchQuery) use ($term): void {
                    $searchQuery->where('productos.nombre', 'like', $term)
                        ->orWhere('productos.numero_serie', 'like', $term)
                        ->orWhere('lotes.numero_lote', 'like', $term)
                        ->orWhere('ubicaciones.nombre', 'like', $term)
                        ->orWhere('kardex_inventario.documento_recepcion', 'like', $term)
                        ->orWhere('kardex_inventario.motivo', 'like', $term);
                });
            })
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->selectRaw('kardex_inventario.fecha_hora, NULL as movimiento_id, sedes.nombre as sede, ubicaciones.nombre as ubicacion')
            ->addSelect([
                'productos.nombre as producto',
                'productos.numero_serie as codigo_producto',
                'lotes.numero_lote',
            ])
            ->selectRaw(
                '\'SALDO_ARCHIVADO\' as tipo_movimiento, \'HISTORICO; NO ES MOVIMIENTO\' as direccion, '
                .'kardex_inventario.cantidad_final as cantidad_firmada, NULL as unidad_base_nombre, NULL as unidad_base_codigo, '
                .'NULL as referencia_tipo, NULL as referencia_id, NULL as responsable, kardex_inventario.observacion, '
                .'kardex_inventario.documento_recepcion, kardex_inventario.motivo as motivo_archivado, \'ARCHIVO\' as tipo_registro'
            );

        return $this->sedeContext->scope($archived, 'ubicaciones.sede_id')
            ->unionAll($movements)
            ->orderByDesc('fecha_hora')
            ->orderByDesc('movimiento_id');
    }

    public function archivedInventory(array $filters = [])
    {
        $query = DB::table('kardex_inventario')
            ->join('lotes', 'lotes.lote_id', '=', 'kardex_inventario.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'kardex_inventario.ubicacion_id')
            ->leftJoin('usuarios', 'usuarios.rut', '=', 'kardex_inventario.usuario_rut');

        return $this->sedeContext->scope($query, 'ubicaciones.sede_id')
            ->when(isset($filters['sede_id']), fn ($query) => $query->where('ubicaciones.sede_id', $filters['sede_id']))
            ->when(isset($filters['ubicacion_id']), fn ($query) => $query->where('ubicaciones.ubicacion_id', $filters['ubicacion_id']))
            ->when(isset($filters['desde']), fn ($query) => $query->where('kardex_inventario.fecha_hora', '>=', $filters['desde']))
            ->when(isset($filters['hasta']), fn ($query) => $query->where('kardex_inventario.fecha_hora', '<', Carbon::parse($filters['hasta'])->addDay()->toDateString()))
            ->when($filters['buscar_kardex'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($searchQuery) use ($term) {
                    $searchQuery->where('productos.nombre', 'like', $term)
                        ->orWhere('productos.numero_serie', 'like', $term)
                        ->orWhere('lotes.numero_lote', 'like', $term)
                        ->orWhere('ubicaciones.nombre', 'like', $term)
                        ->orWhere('kardex_inventario.documento_recepcion', 'like', $term)
                        ->orWhere('kardex_inventario.motivo', 'like', $term);
                });
            })
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->orderByDesc('kardex_inventario.fecha_hora')
            ->orderByDesc('kardex_inventario.kardex_id')
            ->select([
                'kardex_inventario.kardex_id', 'kardex_inventario.fecha_hora', 'kardex_inventario.cantidad_final',
                'kardex_inventario.motivo', 'kardex_inventario.referencia_tipo', 'kardex_inventario.referencia_id',
                'kardex_inventario.documento_recepcion', 'kardex_inventario.observacion',
                'productos.nombre as producto', 'productos.numero_serie as codigo_producto', 'lotes.numero_lote',
                'ubicaciones.nombre as ubicacion', 'base_units.codigo as unidad_base_codigo',
                'base_units.nombre as unidad_base_nombre', PersonName::expression('usuarios', 'responsable'),
            ]);
    }

    public function inventoryReconciliation(array $filters = [])
    {
        $movementTotals = DB::table('movimientos_inventario')
            ->select('lote_id', 'ubicacion_id')
            ->selectRaw("
                CASE
                    WHEN SUM(CASE WHEN unidad_base_codigo IS NULL OR TRIM(unidad_base_codigo) = '' THEN 1 ELSE 0 END) > 0
                        OR COUNT(DISTINCT NULLIF(TRIM(unidad_base_codigo), '')) > 1
                    THEN NULL
                    ELSE SUM(CASE
                        WHEN tipo_movimiento IN ('RECEPCION', 'TRASPASO_ENTRADA', 'AJUSTE_ENTRADA') THEN cantidad
                        WHEN tipo_movimiento IN ('SALIDA', 'TRASPASO_SALIDA', 'AJUSTE_SALIDA') THEN -cantidad
                        ELSE 0
                    END)
                END as movimiento_neto
            ")
            ->selectRaw('COUNT(*) as movimientos_registrados')
            ->selectRaw("
                SUM(CASE
                    WHEN referencia_tipo IS NULL OR TRIM(referencia_tipo) = ''
                        OR (referencia_id IS NULL AND referencia_tipo NOT IN ('RECEPCION', 'AJUSTE_MANUAL', 'CARRO_PARO'))
                    THEN 1
                    ELSE 0
                END) as movimientos_sin_referencia
            ")
            ->selectRaw("SUM(CASE WHEN unidad_base_codigo IS NULL OR TRIM(unidad_base_codigo) = '' THEN 1 ELSE 0 END) as movimientos_sin_unidad")
            ->selectRaw("COUNT(DISTINCT NULLIF(TRIM(unidad_base_codigo), '')) as unidades_registradas")
            ->selectRaw("
                CASE
                    WHEN SUM(CASE WHEN unidad_base_codigo IS NULL OR TRIM(unidad_base_codigo) = '' THEN 1 ELSE 0 END) > 0
                        OR COUNT(DISTINCT NULLIF(TRIM(unidad_base_codigo), '')) <> 1
                    THEN NULL
                    ELSE MIN(NULLIF(TRIM(unidad_base_codigo), ''))
                END as unidad_movimientos_codigo
            ")
            ->groupBy('lote_id', 'ubicacion_id');
        $inventoryKeys = DB::table('inventario')->select('lote_id', 'ubicacion_id')
            ->union(DB::table('movimientos_inventario')->select('lote_id', 'ubicacion_id'));
        $query = DB::query()
            ->fromSub($inventoryKeys, 'inventory_keys')
            ->leftJoin('inventario', function ($join): void {
                $join->on('inventario.lote_id', '=', 'inventory_keys.lote_id')
                    ->on('inventario.ubicacion_id', '=', 'inventory_keys.ubicacion_id');
            })
            ->join('lotes', 'lotes.lote_id', '=', 'inventory_keys.lote_id')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventory_keys.ubicacion_id')
            ->leftJoin('unidades_medida as base_units', 'base_units.unidad_medida_id', '=', 'productos.unidad_base_inventario_id')
            ->leftJoinSub($movementTotals, 'movement_totals', function ($join): void {
                $join->on('movement_totals.lote_id', '=', 'inventory_keys.lote_id')
                    ->on('movement_totals.ubicacion_id', '=', 'inventory_keys.ubicacion_id');
            });

        return $this->sedeContext->scope($query, 'ubicaciones.sede_id')
            ->when(isset($filters['sede_id']), fn ($query) => $query->where('ubicaciones.sede_id', $filters['sede_id']))
            ->when(isset($filters['ubicacion_id']), fn ($query) => $query->where('ubicaciones.ubicacion_id', $filters['ubicacion_id']))
            ->when($filters['buscar_producto'] ?? null, fn ($query, $search) => $query->where(function ($q) use ($search) {
                $q->where('productos.nombre', 'like', '%'.$search.'%')
                    ->orWhere('productos.numero_serie', 'like', '%'.$search.'%');
            }))
            ->when($filters['buscar_lote'] ?? null, fn ($query, $search) => $query->where('lotes.numero_lote', 'like', '%'.$search.'%'))
            ->orderBy('productos.nombre')
            ->orderBy('lotes.numero_lote')
            ->orderBy('ubicaciones.nombre')
            ->select([
                'inventory_keys.lote_id',
                'inventory_keys.ubicacion_id',
                'ubicaciones.sede_id',
                'ubicaciones.nombre as ubicacion',
                'productos.nombre as producto',
                'productos.numero_serie as codigo_producto',
                'lotes.numero_lote',
                'base_units.codigo as unidad_base_codigo',
                DB::raw('COALESCE(inventario.cantidad, 0) as existencia_actual'),
                'movement_totals.movimientos_registrados',
                'movement_totals.movimientos_sin_referencia',
                'movement_totals.movimientos_sin_unidad',
                'movement_totals.unidades_registradas',
                'movement_totals.unidad_movimientos_codigo',
            ])
            ->selectRaw("
                CASE
                    WHEN COALESCE(movement_totals.movimientos_sin_unidad, 0) > 0
                        OR COALESCE(movement_totals.unidades_registradas, 0) > 1
                        OR COALESCE(NULLIF(TRIM(movement_totals.unidad_movimientos_codigo), ''), '')
                            <> COALESCE(NULLIF(TRIM(base_units.codigo), ''), '')
                    THEN NULL
                    ELSE movement_totals.movimiento_neto
                END as movimiento_neto
            ")
            ->selectRaw('NULL as existencia_esperada')
            ->selectRaw('NULL as diferencia')
            ->selectRaw("'HISTORIAL_INSUFICIENTE' as estado_conciliacion")
            ->selectRaw("
                CASE
                    WHEN COALESCE(movement_totals.movimientos_registrados, 0) = 0 THEN 'SIN_MOVIMIENTOS_REGISTRADOS'
                    WHEN COALESCE(movement_totals.movimientos_sin_unidad, 0) > 0
                        OR COALESCE(movement_totals.unidades_registradas, 0) > 1
                        OR COALESCE(NULLIF(TRIM(movement_totals.unidad_movimientos_codigo), ''), '')
                            <> COALESCE(NULLIF(TRIM(base_units.codigo), ''), '') THEN 'INCONSISTENCIA_DE_UNIDADES'
                    WHEN COALESCE(movement_totals.movimientos_sin_referencia, 0) > 0 THEN 'MOVIMIENTO_SIN_REFERENCIA'
                    ELSE 'SIN_SALDO_INICIAL_VERIFICABLE'
                END as diagnostico_trazabilidad
            ");
    }
}
