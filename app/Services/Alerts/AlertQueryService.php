<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Alerts;

use App\Services\Sedes\SedeContext;
use App\Support\People\PersonName;
use App\Support\People\Rut;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AlertQueryService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function alerts(array $filters, bool $isTechnician, ?string $userRut)
    {
        $query = $this->sedeContext->scope(DB::table('alertas'), 'alertas.sede_id')
            ->leftJoin('lotes', 'lotes.lote_id', '=', 'alertas.lote_id')
            ->leftJoin('productos as stock_product', 'stock_product.producto_id', '=', 'alertas.producto_id')
            ->leftJoin('productos as lot_product', 'lot_product.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'alertas.ubicacion_id')
            ->leftJoin('stock_minimos_ubicacion', function ($join) {
                $join->on('stock_minimos_ubicacion.producto_id', '=', 'alertas.producto_id')
                    ->on('stock_minimos_ubicacion.ubicacion_id', '=', 'alertas.ubicacion_id');
            })
            ->leftJoin('usuarios', 'usuarios.rut', '=', 'alertas.atendida_por_rut')
            ->leftJoin('usuarios as responsable', 'responsable.rut', '=', 'alertas.responsable_rut')
            ->whereNull('alertas.resuelta_at')
            ->when($isTechnician, fn ($query) => $query->where('alertas.responsable_rut', $userRut))
            ->select([
                'alertas.public_id',
                'alertas.alerta_id',
                'alertas.tipo_alerta',
                'alertas.prioridad',
                'alertas.estado',
                'alertas.responsable_rut',
                'alertas.reconocida_en',
                'alertas.detectada_en',
                'alertas.resuelta_at',
                DB::raw('COALESCE(alertas.producto_id, lotes.producto_id) as producto_id'),
                DB::raw('COALESCE(stock_product.public_id, lot_product.public_id) as producto_public_id'),
                'alertas.lote_id',
                'alertas.mensaje',
                'alertas.nivel_actual',
                'alertas.fecha_generacion',
                'alertas.atendida',
                'alertas.atendida_at',
                'stock_minimos_ubicacion.stock_minimo',
                DB::raw('COALESCE(stock_product.nombre, lot_product.nombre) as producto'),
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'ubicaciones.nombre as ubicacion',
                PersonName::expression('usuarios', 'atendida_por'),
                PersonName::expression('responsable', 'responsable'),
            ]);

        return $query
            ->orderByRaw('CASE WHEN alertas.resuelta_at IS NULL THEN 0 ELSE 1 END')
            ->orderByRaw("CASE alertas.tipo_alerta WHEN 'STOCK_CRITICO' THEN 0 WHEN 'VENCIMIENTO' THEN 1 ELSE 2 END")
            ->orderByRaw('CASE WHEN alertas.atendida = 1 THEN 1 ELSE 0 END')
            ->orderByDesc('alertas.fecha_generacion')
            ->orderByDesc('alertas.alerta_id')
            ->when($filters['buscar_alerta'] ?? null, function ($query, string $search) {
                $term = '%'.$search.'%';
                $query->where(function ($query) use ($term) {
                    $query->where('stock_product.nombre', 'like', $term)
                        ->orWhere('lot_product.nombre', 'like', $term)
                        ->orWhere('lotes.numero_lote', 'like', $term);
                });
            })
            ->when($filters['prioridad'] ?? null, function ($query, string $priority) {
                if ($priority === 'CRITICA') {
                    $query->whereIn('alertas.tipo_alerta', ['SIN_EXISTENCIAS', 'VENCIDO']);
                } elseif ($priority === 'VENCIDO') {
                    $query->where('alertas.tipo_alerta', 'VENCIMIENTO')
                        ->whereDate('lotes.fecha_vencimiento', '<', now()->toDateString());
                } elseif ($priority === 'VENCIMIENTO') {
                    $query->where('alertas.tipo_alerta', 'VENCIMIENTO')
                        ->where(function ($query) {
                            $query->whereNull('lotes.fecha_vencimiento')
                                ->orWhereDate('lotes.fecha_vencimiento', '>=', now()->toDateString());
                        });
                } elseif ($priority === 'ALTA') {
                    $query->where('alertas.tipo_alerta', 'STOCK_CRITICO');
                } elseif ($priority === 'MEDIA') {
                    $query->where('alertas.tipo_alerta', 'STOCK_BAJO');
                } else {
                    $query->where('alertas.tipo_alerta', 'DESCUADRE_CONTROLADO');
                }
            })
            ->when($filters['tipo_alerta'] ?? null, fn ($query, $type) => $query->where('alertas.tipo_alerta', $type))
            ->when(($filters['estado'] ?? null) === 'pendientes', fn ($query) => $query->whereNull('alertas.resuelta_at'))
            ->when(($filters['estado'] ?? null) === 'atendidas', fn ($query) => $query
                ->where(fn ($query) => $query->whereNotNull('alertas.resuelta_at')->orWhere('alertas.atendida', true)))
            ->when($filters['ubicacion_id'] ?? null, fn ($query, $locationId) => $query->where('alertas.ubicacion_id', $locationId))
            ->when($filters['fecha_desde'] ?? null, fn ($query, $date) => $query->where('alertas.fecha_generacion', '>=', $date))
            ->when($filters['fecha_hasta'] ?? null, fn ($query, $date) => $query->where('alertas.fecha_generacion', '<', Carbon::parse($date)->addDay()->toDateString()))
            ->when($filters['responsable_rut'] ?? null, fn ($query, $rut) => $query->where('alertas.responsable_rut', $rut))
            ->when($filters['estado_operativo'] ?? null, fn ($query, $state) => $query->where('alertas.estado', $state))
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
            ->withQueryString();
    }

    public function pendingCount(bool $isTechnician, ?string $userRut): int
    {
        return (int) $this->sedeContext->scope(DB::table('alertas'))
            ->whereNull('resuelta_at')
            ->when($isTechnician, fn ($query) => $query->where('responsable_rut', $userRut))
            ->count();
    }

    public function history(array $filters = [])
    {
        return $this->historyQuery($filters)
            ->paginate(app(\App\Support\Pagination\PaginationPageSize::class)->resolve('page'))
            ->withQueryString();
    }

    public function historyQuery(array $filters = []): Builder
    {
        return $this->sedeContext->scope(DB::table('alertas'), 'alertas.sede_id')
            ->join('historial_alertas', 'historial_alertas.alerta_id', '=', 'alertas.alerta_id')
            ->leftJoin('lotes', 'lotes.lote_id', '=', 'alertas.lote_id')
            ->leftJoin('productos as stock_product', 'stock_product.producto_id', '=', 'alertas.producto_id')
            ->leftJoin('productos as lot_product', 'lot_product.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('usuarios as actor', 'actor.rut', '=', 'historial_alertas.usuario_rut')
            ->leftJoin('usuarios as previous_responsible', 'previous_responsible.rut', '=', 'historial_alertas.responsable_anterior_rut')
            ->leftJoin('usuarios as new_responsible', 'new_responsible.rut', '=', 'historial_alertas.responsable_nuevo_rut')
            ->leftJoin('usuarios as current_responsible', 'current_responsible.rut', '=', 'alertas.responsable_rut')
            ->select([
                'historial_alertas.historial_id',
                'historial_alertas.alerta_id',
                'alertas.public_id as alerta_public_id',
                'historial_alertas.usuario_rut',
                'historial_alertas.tipo_evento',
                'historial_alertas.estado_anterior',
                'historial_alertas.estado_nuevo',
                'historial_alertas.responsable_anterior_rut',
                'historial_alertas.responsable_nuevo_rut',
                'historial_alertas.descripcion',
                'historial_alertas.created_at',
                'alertas.lote_id',
                'alertas.responsable_rut as responsable_actual_rut',
                'alertas.tipo_alerta',
                DB::raw('COALESCE(stock_product.nombre, lot_product.nombre) as producto'),
                'lotes.numero_lote',
                PersonName::expression('actor', 'usuario'),
                PersonName::expression('previous_responsible', 'responsable_anterior'),
                PersonName::expression('new_responsible', 'responsable_nuevo'),
                PersonName::expression('current_responsible', 'responsable_actual'),
            ])
            ->when($filters['tipo_alerta'] ?? null, fn ($query, string $type) => $query->where('alertas.tipo_alerta', $type))
            ->when($filters['tipo_evento'] ?? null, fn ($query, string $type) => $query->where('historial_alertas.tipo_evento', $type))
            ->when($filters['fecha'] ?? null, function ($query, string $date): void {
                $query->where('historial_alertas.created_at', '>=', $date)
                    ->where('historial_alertas.created_at', '<', Carbon::parse($date)->addDay()->toDateString());
            })
            ->when($filters['producto_id'] ?? null, function ($query, int $productId): void {
                $query->where(function ($productQuery) use ($productId): void {
                    $productQuery->where('alertas.producto_id', $productId)
                        ->orWhere('lotes.producto_id', $productId);
                });
            })
            ->when($filters['lote_id'] ?? null, fn ($query, int $lotId) => $query->where('alertas.lote_id', $lotId))
            ->when($filters['realizada_por'] ?? null, fn ($query, string $rut) => $query->where('historial_alertas.usuario_rut', $rut))
            ->when($filters['buscar_historial'] ?? null, function ($query, string $search): void {
                $term = '%'.$search.'%';

                $query->where(function ($searchQuery) use ($search, $term): void {
                    $searchQuery
                        ->where('stock_product.nombre', 'like', $term)
                        ->orWhere('lot_product.nombre', 'like', $term)
                        ->orWhere('lotes.numero_lote', 'like', $term)
                        ->orWhere('historial_alertas.tipo_evento', 'like', $term)
                        ->orWhere('alertas.tipo_alerta', 'like', $term)
                        ->orWhere('historial_alertas.descripcion', 'like', $term)
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'historial_alertas.usuario_rut', $search))
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'historial_alertas.responsable_anterior_rut', $search))
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'historial_alertas.responsable_nuevo_rut', $search))
                        ->orWhere(fn ($rutQuery) => Rut::whereMatches($rutQuery, 'alertas.responsable_rut', $search));

                    if (ctype_digit($search)) {
                        $searchQuery->orWhere('alertas.alerta_id', (int) $search);
                    }

                    foreach (['actor', 'previous_responsible', 'new_responsible', 'current_responsible'] as $personTable) {
                        $searchQuery->orWhere(function ($nameQuery) use ($personTable, $search): void {
                            PersonName::whereMatches($nameQuery, $personTable, $search);
                        });
                    }
                });
            })
            ->orderByDesc('historial_alertas.created_at')
            ->orderByDesc('historial_alertas.historial_id');
    }

    public function historyFilterOptions(): array
    {
        $base = fn () => $this->sedeContext->scope(DB::table('alertas'), 'alertas.sede_id')
            ->join('historial_alertas', 'historial_alertas.alerta_id', '=', 'alertas.alerta_id');

        $products = $base()
            ->leftJoin('lotes', 'lotes.lote_id', '=', 'alertas.lote_id')
            ->leftJoin('productos as stock_product', 'stock_product.producto_id', '=', 'alertas.producto_id')
            ->leftJoin('productos as lot_product', 'lot_product.producto_id', '=', 'lotes.producto_id')
            ->selectRaw('COALESCE(stock_product.producto_id, lot_product.producto_id) as producto_id')
            ->selectRaw('COALESCE(stock_product.nombre, lot_product.nombre) as nombre')
            ->whereRaw('COALESCE(stock_product.producto_id, lot_product.producto_id) IS NOT NULL')
            ->distinct()
            ->orderBy('nombre')
            ->get();

        $lots = $base()
            ->join('lotes', 'lotes.lote_id', '=', 'alertas.lote_id')
            ->leftJoin('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->select(['lotes.lote_id', 'lotes.numero_lote', 'productos.nombre as producto'])
            ->distinct()
            ->orderBy('productos.nombre')
            ->orderBy('lotes.numero_lote')
            ->get();

        $actors = $base()
            ->join('usuarios as actor', 'actor.rut', '=', 'historial_alertas.usuario_rut')
            ->select(['actor.rut'])
            ->addSelect(PersonName::expression('actor', 'nombre'))
            ->distinct()
            ->orderBy('nombre')
            ->get();

        return compact('products', 'lots', 'actors');
    }

    public function alert(int $alertId)
    {
        return $this->sedeContext->scope(DB::table('alertas'), 'alertas.sede_id')
            ->leftJoin('lotes', 'lotes.lote_id', '=', 'alertas.lote_id')
            ->leftJoin('productos as stock_product', 'stock_product.producto_id', '=', 'alertas.producto_id')
            ->leftJoin('productos as lot_product', 'lot_product.producto_id', '=', 'lotes.producto_id')
            ->leftJoin('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'alertas.ubicacion_id')
            ->leftJoin('stock_minimos_ubicacion', function ($join) {
                $join->on('stock_minimos_ubicacion.producto_id', '=', 'alertas.producto_id')
                    ->on('stock_minimos_ubicacion.ubicacion_id', '=', 'alertas.ubicacion_id');
            })
            ->leftJoin('usuarios as responsable', 'responsable.rut', '=', 'alertas.responsable_rut')
            ->where('alertas.alerta_id', $alertId)
            ->first([
                'alertas.public_id',
                'alertas.alerta_id',
                'alertas.tipo_alerta',
                'alertas.prioridad',
                'alertas.estado',
                'alertas.responsable_rut',
                'alertas.reconocida_en',
                'alertas.resuelta_at',
                'alertas.mensaje',
                'alertas.nivel_actual',
                'alertas.fecha_generacion',
                'alertas.detectada_en',
                'alertas.lote_id',
                DB::raw('COALESCE(alertas.producto_id, lotes.producto_id) as producto_id'),
                DB::raw('COALESCE(stock_product.public_id, lot_product.public_id) as producto_public_id'),
                DB::raw('COALESCE(stock_product.nombre, lot_product.nombre) as producto'),
                'lotes.numero_lote',
                'lotes.fecha_vencimiento',
                'ubicaciones.nombre as ubicacion',
                'stock_minimos_ubicacion.stock_minimo',
                PersonName::expression('responsable', 'responsable'),
            ]);
    }

    public function responsibles(array $roles)
    {
        return $this->sedeContext->scope(DB::table('usuarios'), 'usuarios.sede_id')
            ->whereExists(function ($query) use ($roles): void {
                $query->selectRaw('1')
                    ->from('usuario_rol')
                    ->join('roles', 'roles.rol_id', '=', 'usuario_rol.rol_id')
                    ->whereColumn('usuario_rol.usuario_rut', 'usuarios.rut')
                    ->where('roles.activo', true)
                    ->where(function ($roleQuery) use ($roles): void {
                        $roleQuery->whereIn('roles.nombre', $roles)
                            ->orWhereIn('roles.slug', $roles);
                    });
            })
            ->where('usuarios.activo', true)
            ->tap(fn ($query) => PersonName::orderBy($query, 'usuarios'))
            ->get(['usuarios.rut', PersonName::expression('usuarios', 'nombre_completo')]);
    }
}
