{{-- Propósito: Renderiza la interfaz y presenta los datos preparados por el controlador o la vista. --}}
<div class="barcode-scanner-indicator" role="group" aria-label="Lector de código de barras" data-barcode-scanner-test data-scanner-state="inactive" aria-live="polite">
    <button class="barcode-scanner-toggle" type="button" data-barcode-scanner-toggle aria-pressed="false">Activar lector</button>
    <span class="barcode-scanner-indicator-light" aria-hidden="true"></span>
    <span class="barcode-scanner-indicator-status" data-scanner-test-status>Lector inactivo. Actívalo para escanear.</span>
</div>
