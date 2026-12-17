<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Supplies;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use stdClass;

class ReceiptResolutionWriter
{
    private ?bool $hasLegacyShipmentColumn = null;

    public function insertForDetail(stdClass $detail, array $attributes): void
    {
        if (! isset($detail->remesa_detalle_id, $detail->remesa_id)) {
            throw new RuntimeException('No se puede registrar una resolución sin el detalle y su remesa asociada.');
        }

        $attributes['remesa_detalle_id'] = (int) $detail->remesa_detalle_id;
        if ($this->hasLegacyShipmentColumn()) {
            $attributes['remesa_id'] = (int) $detail->remesa_id;
        }

        DB::table('resoluciones_recepcion')->insert($attributes);
    }

    private function hasLegacyShipmentColumn(): bool
    {
        if ($this->hasLegacyShipmentColumn === null) {
            $this->hasLegacyShipmentColumn = Schema::hasColumn('resoluciones_recepcion', 'remesa_id');
        }

        return $this->hasLegacyShipmentColumn;
    }
}
