<?php
// Propósito: Define configuración central del sistema y permite sobreescribir valores mediante variables de entorno.

return [
    'proxies' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TRUSTED_PROXIES', '')),
    ))),
];
