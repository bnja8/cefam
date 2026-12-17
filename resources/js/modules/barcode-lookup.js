// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const resolveBarcode = async (target, barcode) /* Callback que procesa el paso actual. */ => {
    const productSelect = target.matches('[data-product-select]')
        ? target
        : target.closest('[data-product-picker]')?.querySelector('[data-product-select]');
    if (!productSelect) return;
    const row = productSelect.closest('[data-dispensation-row], [data-transfer-row], [data-adjustment-row], [data-shipment-row]');
    const status = row?.querySelector('[data-product-status]') || productSelect.closest('[data-product-picker]')?.querySelector('[data-product-status]');
    if (!status) return;

    status.hidden = false;
    status.textContent = 'Buscando el producto asociado al código...';

    try {
        const url = new URL(productSelect.dataset.barcodeUrl, window.location.origin);
        url.searchParams.set('codigo_barra', barcode);
        const response = await fetch(url, { headers: { Accept: 'application/json' } });
        const result = await response.json();

        if (!response.ok) throw new Error(result.message || 'No se pudo consultar el código.');

        let option = [...productSelect.options].find((item)  => item.value === String(result.producto_id));
        const alreadySelected = [...productSelect.closest('[data-distinct-products-list]')?.querySelectorAll('[data-product-select]') || []]
            .some((select)  => select !== productSelect && select.value === String(result.producto_id));
        if (result.es_controlado) {
            status.textContent = `${result.nombre} requiere autorización del Químico Farmacéutico.`;
        } else if (alreadySelected || (option?.disabled && productSelect.value !== option.value)) {
            status.textContent = `${result.nombre} ya fue seleccionado en otra línea.`;
        } else {
            if (!option) {
                productSelect.replaceChildren(new Option('Selecciona un producto', ''));
                option = new Option(result.nombre, String(result.producto_id));
                option.dataset.controlled = String(Number(result.es_controlado));
                productSelect.add(option);
            }
            if (typeof result.fefo_url === 'string') option.dataset.fefoUrl = result.fefo_url;
            if (typeof result.imagen_url === 'string') option.dataset.imageUrl = result.imagen_url;
            productSelect.value = option.value;
            productSelect.dispatchEvent(new Event('change', { bubbles: true }));
            status.textContent = result.lote_fefo
                ? `Producto seleccionado: ${result.nombre}.`
                : `${result.nombre} seleccionado; sin stock vigente en esta sede.`;
            document.dispatchEvent(new CustomEvent('barcode-scanner:product-selected', {
                detail: { row: productSelect.closest('.detail-row'), select: productSelect },
            }));
        }
    } catch (error) {
        console.error('Falló la búsqueda por código de barras.', error);
        status.textContent = error instanceof Error ? error.message : 'Ocurrió un error al buscar el código.';
    }
};
const fefoLotsCache = new WeakMap();
const fefoRequests = new WeakMap();
const fefoCacheDuration = 30_000;

const loadFefoLots = (productSelect, fefoUrl) => {
    const cached = fefoLotsCache.get(productSelect);
    if (cached?.url === fefoUrl && Date.now() - cached.checkedAt < fefoCacheDuration) {
        return Promise.resolve(cached.lots);
    }

    const pending = fefoRequests.get(productSelect);
    if (pending?.url === fefoUrl) return pending.promise;

    const url = new URL(fefoUrl, window.location.origin);
    const request = fetch(url, { headers: { Accept: 'application/json' } })
        .then(async (response) => {
            if (!response.ok) {
                throw new Error(response.status === 403
                    ? 'No fue posible consultar el stock FEFO. Recarga la página e inténtalo nuevamente.'
                    : 'No se pudo consultar la disponibilidad FEFO.');
            }
            const result = await response.json();
            if (!Array.isArray(result?.lotes)) {
                throw new Error('La respuesta no contiene la disponibilidad por lote.');
            }
            fefoLotsCache.set(productSelect, {
                url: fefoUrl,
                checkedAt: Date.now(),
                lots: result.lotes,
            });

            return result.lotes;
        })
        .finally(() => {
            if (fefoRequests.get(productSelect)?.promise === request) {
                fefoRequests.delete(productSelect);
            }
        });
    fefoRequests.set(productSelect, { url: fefoUrl, promise: request });

    return request;
};

const refreshFefoPreview = async (productSelect) => {
    const row = productSelect.closest('[data-dispensation-row]');
    const summary = row?.querySelector('[data-prescription-fefo]');
    const scannerStatus = row?.querySelector('[data-product-status]');
    const status = summary || scannerStatus;
    const quantityInput = row?.querySelector('input[name$="[cantidad]"]');
    const productId = productSelect.value;
    const fefoUrl = productSelect.selectedOptions[0]?.dataset.fefoUrl;
    const requestId = String(Number(productSelect.dataset.fefoRequest || 0) + 1);
    productSelect.dataset.fefoRequest = requestId;

    if (!productId) {
        [summary, scannerStatus].forEach((element) => {
            if (!element) return;
            element.hidden = true;
            element.replaceChildren();
            delete element.dataset.state;
        });
        return;
    }
    if (!fefoUrl || !status) return;

    status.hidden = false;
    status.dataset.state = 'loading';
    status.textContent = 'Consultando lotes vigentes en vitrina según FEFO…';
    try {
        const lots = await loadFefoLots(productSelect, fefoUrl);
        if (requestId !== productSelect.dataset.fefoRequest) return;

        const requested = Number(quantityInput?.value || 0);
        let remaining = requested;
        const availability = lots
            .map((lot)  => `(vence ${formatDate(lot.fecha_vencimiento)}; ${formatQuantity(lot.cantidad_disponible)} disp.)`)
            .join(' ');
        const allocations = [];
        lots.forEach((lot)  => {
            const available = Number(lot.cantidad_disponible);
            const assigned = requested > 0 ? Math.min(remaining, available) : 0;
            remaining = Math.max(0, remaining - assigned);
            if (assigned > 0 || (requested <= 0 && allocations.length === 0)) {
                allocations.push({ ...lot, cantidad_disponible: available, cantidad_asignada: assigned });
            }
        });

        if (summary) {
            renderFefoSummary(summary, allocations, requested, remaining);
        } else if (lots.length === 0) {
            status.textContent = 'Sin stock vigente disponible en esta sede.';
        } else if (requested <= 0) {
            status.textContent = availability;
        } else {
            const plan = allocations.map((lot) =>
                `${lot.numero_lote} (vence ${formatDate(lot.fecha_vencimiento)}; ${formatQuantity(lot.cantidad_disponible)} disp.) → ${formatQuantity(lot.cantidad_asignada)}`
            );
            const allocation = remaining > 0 ? ` Stock insuficiente: faltan ${formatQuantity(remaining)}.` : '';
            status.textContent = `FEFO: ${plan.join(' → ')}.${allocation}`;
        }
        status.dataset.state = remaining > 0 ? 'warning' : 'success';
    } catch (error) {
        console.error('Falló la consulta de disponibilidad FEFO.', error);
        if (requestId === productSelect.dataset.fefoRequest) {
            status.dataset.state = 'error';
            status.textContent = error instanceof Error ? error.message : 'No se pudo consultar la disponibilidad FEFO.';
        }
    }
};
const renderFefoSummary = (summary, allocations, requested, remaining) => {
    summary.replaceChildren();
    summary.dataset.state = remaining > 0 ? 'warning' : 'success';
    if (allocations.length === 0) {
        summary.dataset.state = 'empty';
        summary.textContent = 'Sin stock vigente disponible en esta sede.';
        return;
    }

    allocations.forEach((lot)  => {
        const badge = document.createElement('span');
        badge.className = 'dispensation-fefo-lot';
        const location = lot.ubicacion ? ` · ${lot.ubicacion}` : '';
        const text = requested > 0
            ? `Lote FEFO: ${lot.numero_lote}${location} · Vence ${formatDate(lot.fecha_vencimiento)} · Stock: ${formatQuantity(lot.cantidad_disponible)}}`
            : `Lote FEFO: ${lot.numero_lote}${location} · Vence ${formatDate(lot.fecha_vencimiento)} · Stock: ${formatQuantity(lot.cantidad_disponible)}`;
        badge.textContent = text;
        summary.append(badge);
    });

    if (requested <= 0) {
        const hint = document.createElement('span');
        hint.className = 'dispensation-fefo-hint';
        hint.textContent = 'Ingresa una cantidad para calcular la asignación.';
        summary.append(hint);
    } else if (remaining > 0) {
        const warning = document.createElement('span');
        warning.className = 'dispensation-fefo-warning';
        warning.textContent = `Stock insuficiente: faltan ${formatQuantity(remaining)}.`;
        summary.append(warning);
    }
};
const formatQuantity = (value) => new Intl.NumberFormat('es-CL', { maximumFractionDigits: 2 }).format(value);
const formatDate = (value) => {
    const [year, month, day] = value.split('-').map(Number);
    return new Intl.DateTimeFormat('es-CL').format(new Date(year, month - 1, day));
};
let scannerActive = false;
let scannerBuffer = '';
let lastScannerKeyAt = 0;
let scannerInput = null;
let rapidScan = true;
let scannerHandlersInitialized = false;

const updateScannerIndicator = () => {
    document.querySelectorAll('[data-barcode-scanner-test]').forEach((indicator) => {
        indicator.dataset.scannerState = scannerActive ? 'active' : 'inactive';
        const status = indicator.querySelector('[data-scanner-test-status]');
        const button = indicator.querySelector('[data-barcode-scanner-toggle]');
        if (status) status.textContent = scannerActive
            ? 'Lector activo. Escanea un medicamento y se agregará a la lista.'
            : 'Lector inactivo. Activa el lector para escanear.';
        if (button) {
            button.setAttribute('aria-pressed', String(scannerActive));
            button.textContent = scannerActive ? 'Detener lector' : 'Activar lector';
        }
    });
};

export const initializeBarcodeLookup = () => {
    document.addEventListener('change', (event)  => {
        const select = event.target.closest('[data-product-select]');
        if (select) refreshFefoPreview(select);
    });
    document.addEventListener('input', (event)  => {
        const quantityInput = event.target.closest('[data-dispensation-row] input[name$="[cantidad]"]');
        const select = quantityInput?.closest('[data-dispensation-row]')?.querySelector('[data-product-select]');
        if (select?.value) refreshFefoPreview(select);
    });
};
export const initializeBarcodeScanner = () => {
    updateScannerIndicator();
    if (scannerHandlersInitialized) return;
    scannerHandlersInitialized = true;

    document.addEventListener('click', (event) => {
        const button = event.target.closest('[data-barcode-scanner-toggle]');
        if (!button) return;
        scannerActive = !scannerActive;
        scannerBuffer = '';
        scannerInput = null;
        updateScannerIndicator();
        if (scannerActive) {
            const form = button.closest('form');
            const searchInput = [...(form?.querySelectorAll('[data-product-search-input]') || [])]
                .find((input) => !document.getElementById(input.dataset.productValueTarget)?.value);
            const barcodeSelect = form?.querySelector('select[data-product-select][data-barcode-url]:not([hidden])');
            (searchInput || barcodeSelect)?.focus();
        }
    });

    document.addEventListener('barcode-scanner:product-selected', (event) => {
        if (!scannerActive) return;
        const row = event.detail?.row;
        const list = row?.closest('.detail-rows');
        if (!list?.id) return;
        const addButton = [...document.querySelectorAll('[data-add-row]')]
            .find((button) => button.dataset.addRow === list.id);
        const maxRows = Number(list.dataset.maxRows || 30);
        if (!addButton || list.children.length >= maxRows) return;

        window.setTimeout(() => {
            addButton.click();
            const nextRow = list.lastElementChild;
            const nextInput = nextRow?.querySelector('[data-product-search-input], select[data-product-select][data-barcode-url]');
            nextInput?.focus();
        }, 0);
    });

    document.addEventListener('keydown', (event) => {
        if (!scannerActive) return;
        const target = event.target;
        const isProductSearch = target instanceof HTMLInputElement && target.matches('[data-product-search-input]');
        const isBarcodeSelect = target instanceof HTMLSelectElement && target.matches('[data-product-select][data-barcode-url]');
        if (!isProductSearch && !isBarcodeSelect) {
            scannerBuffer = '';
            scannerInput = null;
            return;
        }
        if (typeof event.key !== 'string') return;

        const now = performance.now();
        if (now - lastScannerKeyAt > 120 || scannerInput !== target) {
            scannerBuffer = '';
            rapidScan = true;
            scannerInput = target;
        } else if (now - lastScannerKeyAt > 80) {
            rapidScan = false;
        }
        lastScannerKeyAt = now;

        if (event.key === 'Enter') {
            const barcode = scannerBuffer;
            scannerBuffer = '';
            if (barcode.length >= 4 && rapidScan) {
                event.preventDefault();
                event.stopPropagation();
                target.value = '';
                target.dispatchEvent(new Event(isProductSearch ? 'input' : 'change', { bubbles: true }));
                resolveBarcode(target, barcode);
            }
            return;
        }
        if (event.key.length === 1 && scannerBuffer.length < 100) scannerBuffer += event.key;
    });

    document.addEventListener('app:before-navigation', () => {
        scannerActive = false;
        scannerBuffer = '';
        scannerInput = null;
        updateScannerIndicator();
    });
};
