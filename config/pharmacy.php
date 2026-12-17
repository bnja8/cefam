<?php
// Propósito: Define configuración central del sistema y permite sobreescribir valores mediante variables de entorno.

return [
    // Keep the catalog and treatment-plan selectors restricted to the same supported administration routes.
    'administration_routes' => [
        'ORAL' => 'Oral',
        'TOPICA' => 'Tópica',
        'INTRAVENOSA' => 'Intravenosa',
        'INTRAMUSCULAR' => 'Intramuscular',
        'SUBCUTANEA' => 'Subcutánea',
        'INHALATORIA' => 'Inhalatoria',
        'OFTALMICA' => 'Oftálmica',
        'OTICA' => 'Ótica',
        'RECTAL' => 'Rectal',
        'VAGINAL' => 'Vaginal',
        'NASAL' => 'Nasal',
        'TRANSDERMICA' => 'Transdérmica',
        'BUCAL' => 'Bucal',
        'SUBLINGUAL' => 'Sublingual',
    ],
];
