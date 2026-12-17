<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Dashboard;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardInventoryService
{
    public function __construct(private readonly SedeContext $sedeContext) {}

    public function summary(Usuario $user, Carbon $today, bool $visible): array
    {
        if (! $visible) {
            return [
                'stockCount' => 0,
                'stockByCategory' => collect(),
                'expiring' => collect(),
                'expiringLotCount' => 0,
            ];
        }

        $stock = $this->availableLots($today)
            ->join('inventario', 'inventario.lote_id', '=', 'lotes.lote_id')
            ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id');
        $this->sedeContext->scope($stock, 'ubicaciones.sede_id', $user);

        $expiring = $this->availableLots($today)
            ->where('lotes.fecha_vencimiento', '<=', $today->copy()->addDays(30)->toDateString())
            ->whereExists(function (Builder $query) use ($user): void {
                $query->from('inventario')
                    ->join('ubicaciones', 'ubicaciones.ubicacion_id', '=', 'inventario.ubicacion_id')
                    ->whereColumn('inventario.lote_id', 'lotes.lote_id')
                    ->where('inventario.cantidad', '>', 0);
                $this->sedeContext->scope($query, 'ubicaciones.sede_id', $user);
            });

        return [
            'stockCount' => (float) (clone $stock)->sum('inventario.cantidad'),
            'stockByCategory' => $this->stockByCategory($stock),
            'expiring' => (clone $expiring)
                ->orderBy('lotes.fecha_vencimiento')
                ->orderBy('lotes.lote_id')
                ->limit(5)
                ->get(['productos.producto_id', 'productos.public_id', 'productos.nombre as producto', 'lotes.numero_lote', 'lotes.fecha_vencimiento']),
            'expiringLotCount' => $expiring->count(),
        ];
    }

    private function availableLots(Carbon $today): Builder
    {
        return DB::table('lotes')
            ->join('productos', 'productos.producto_id', '=', 'lotes.producto_id')
            ->where('productos.activo', true)
            ->where('lotes.estado', 'ACTIVO')
            ->where('lotes.fecha_vencimiento', '>=', $today->toDateString());
    }

    private function stockByCategory(Builder $stock): Collection
    {
        return $stock->join('categorias_producto', 'categorias_producto.categoria_id', '=', 'productos.categoria_id')
            ->groupBy('categorias_producto.nombre')
            ->orderBy('categorias_producto.nombre')
            ->get(['categorias_producto.nombre', DB::raw('SUM(inventario.cantidad) as total')]);
    }
}
