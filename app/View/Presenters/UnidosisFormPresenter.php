<?php
// Propósito: Prepara datos o enlaces derivados para las vistas de Laravel.

namespace App\View\Presenters;

use Illuminate\Support\Collection;

final class UnidosisFormPresenter
{
    private const DETAIL_FIELDS = [
        'receta_detalle_id',
        'producto',
        'producto_concentracion_snapshot',
        'producto_forma_snapshot',
        'unidad_base_codigo',
        'via_administracion',
        'dosis',
        'frecuencia',
        'horario',
        'duracion_dias',
        'indicaciones',
        'cantidad_restante',
        'stock_disponible',
    ];

    public function encodeDetails(Collection $details): string
    {
        $fields = array_fill_keys(self::DETAIL_FIELDS, true);
        $payload = $details->map(static fn (object $detail): array => array_intersect_key((array) $detail, $fields));

        return $payload->toJson(JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
