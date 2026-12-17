<?php
// Propósito: Contiene utilidades compartidas que resuelven una responsabilidad técnica específica.

namespace App\Support\Inventory;

final class InventoryLocationTypes
{
    public const OPTIONS = [
        'BODEGA' => 'Bodega',
        'VITRINA' => 'Vitrina',
        'CARRO_PARO' => 'Carro de Paro',
        'CARRO_UNIDOSIS' => 'Carro Unidosis',
    ];
}
