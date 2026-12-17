<?php
// Propósito: Define configuración central del sistema y permite sobreescribir valores mediante variables de entorno.

return [
    'link_ttl_minutes' => (int) env('RECORD_LINK_TTL_MINUTES', 10),
];
