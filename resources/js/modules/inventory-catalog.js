// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
import { formatQuantity } from './format';

let activeInventoryPopstate = null;
let activeInventoryCleanup = null;
let inventoryPopstateInitialized = false;

export const initializeInventoryCatalog = () => {
    activeInventoryCleanup?.();
    activeInventoryCleanup = null;

    if (!inventoryPopstateInitialized) {
        window.addEventListener('popstate', (event) => {
            if (event.state?.inventoryCatalog && !event.state?.paginationListing) activeInventoryPopstate?.();
        });
        document.addEventListener('app:before-navigation', () => activeInventoryCleanup?.());
        inventoryPopstateInitialized = true;
    }

    activeInventoryPopstate = null;
    const inventoryTable = document.querySelector('[data-inventory-api]');
    const inventoryRows = document.querySelector('#inventory-product-rows');
    const inventoryStatus = document.querySelector('[data-inventory-status]');
    const inventorySearch = document.querySelector('#inventory-search');
    const categoryFilter = document.querySelector('#inventory-category-filter');
    const psychotropicFilter = document.querySelector('#inventory-psychotropic-filter');
    const inventoryCount = document.querySelector('[data-inventory-count]');
    let pagination = document.querySelector('#existencias-inventario [data-pagination-listing]');
    if (!inventoryTable || !inventoryRows || !inventoryStatus || !pagination) return;

    let timer;
    let controller;
    let paginationClickHandler = null;
    activeInventoryCleanup = () => {
        window.clearTimeout(timer);
        controller?.abort();
        if (paginationClickHandler) document.removeEventListener('click', paginationClickHandler);
    };
    const listingId = pagination.dataset.paginationListing;
    const renderProduct = (product) => {
        const row = document.createElement('tr');
        const nameCell = document.createElement('td');
        const imageCell = document.createElement('td');
        imageCell.className = 'inventory-image-cell';
        if (product.imagen_url) {
            const image = document.createElement('img');
            image.className = 'inventory-product-image';
            image.src = product.imagen_url;
            image.alt = `Imagen de ${product.nombre}`;
            imageCell.append(image);
        } else {
            const placeholder = document.createElement('span');
            placeholder.className = 'inventory-image-placeholder';
            placeholder.textContent = '-';
            imageCell.append(placeholder);
        }
        const link = document.createElement('a');
        link.className = 'text-link';
        // `url` es la API JSON; el catálogo debe navegar a la vista HTML firmada de existencias.
        const stockUrl = typeof product.existencias_url === 'string' ? product.existencias_url : '';
        link.href = stockUrl;
        const name = document.createElement('strong');
        name.textContent = product.nombre;
        link.append(name);
        const description = document.createElement('small');
        description.className = 'table-subtitle';
        description.textContent = `${product.cantidad_lotes} ${product.cantidad_lotes === 1 ? 'lote' : 'lotes'} · Stock en ${product.unidad_base || 'unidad sin definir'}`;
        nameCell.append(link, description);

        const codeCell = document.createElement('td');
        const code = document.createElement('span');
        code.className = 'inventory-product-code';
        code.textContent = product.codigo;
        codeCell.append(code);

        const psychotropicCell = document.createElement('td');
        const psychotropicBadge = document.createElement('span');
        psychotropicBadge.className = `badge ${product.es_psicotropico ? 'badge-warning' : 'badge-info'}`;
        psychotropicBadge.textContent = product.es_psicotropico ? 'Sí' : 'No';
        psychotropicCell.append(psychotropicBadge);

        const totalCell = document.createElement('td');
        const total = document.createElement('strong');
        total.textContent = formatQuantity(product.stock_fisico);
        totalCell.append(total);

        const availableCell = document.createElement('td');
        const availableQuantity = document.createElement('strong');
        availableQuantity.textContent = formatQuantity(product.stock_total);
        availableCell.append(availableQuantity);
        const expiredCell = document.createElement('td');
        expiredCell.textContent = formatQuantity(product.stock_vencido);
        const blockedCell = document.createElement('td');
        blockedCell.textContent = formatQuantity(product.stock_bloqueado);
        const upcomingLotCell = document.createElement('td');
        if (product.proximo_lote && product.proximo_vencimiento) {
            const lotNumber = document.createElement('strong');
            lotNumber.textContent = product.proximo_lote;
            const expiryDate = document.createElement('small');
            expiryDate.className = 'table-subtitle';
            const [year, month, day] = product.proximo_vencimiento.split('-');
            expiryDate.textContent = `${day}/${month}/${year}`;
            upcomingLotCell.append(lotNumber, expiryDate);
        } else {
            upcomingLotCell.textContent = '—';
        }
        const lotsCell = document.createElement('td');
        const lotsCount = document.createElement('span');
        lotsCount.className = 'inventory-count-pill';
        lotsCount.textContent = product.cantidad_lotes;
        lotsCell.append(lotsCount);
        const stateCell = document.createElement('td');
        const badge = document.createElement('span');
        const available = product.estado === 'DISPONIBLE';
        badge.className = `badge ${available ? 'badge-success' : product.estado === 'PRODUCTO_INACTIVO' ? 'badge-danger' : 'badge-warning'}`;
        badge.textContent = available ? 'Disponible' : product.estado === 'PRODUCTO_INACTIVO' ? 'Producto inactivo' : 'Sin stock vigente';
        stateCell.append(badge);

        const actionCell = document.createElement('td');
        const lotsLink = document.createElement('a');
        lotsLink.className = 'btn btn-outline btn-small';
        lotsLink.href = `${stockUrl}#lotes-producto`;
        lotsLink.textContent = 'Ver lotes';
        actionCell.append(lotsLink);
        row.append(nameCell, imageCell, codeCell, psychotropicCell, totalCell, availableCell, expiredCell, blockedCell, upcomingLotCell, lotsCell, stateCell, actionCell);
        return row;
    };
    const loadInventoryPage = async (page = 1, addHistoryEntry = false) => {
        controller?.abort();
        controller = new AbortController();
        inventoryStatus.textContent = 'Cargando inventario…';
        inventoryStatus.classList.remove('text-danger');
        try {
            const url = new URL(inventoryTable.dataset.inventoryApi, window.location.origin);
            const term = inventorySearch?.value.trim() ?? '';
            const categoryId = categoryFilter?.value ?? '';
            const psychotropic = psychotropicFilter?.value ?? '';
            if (term) url.searchParams.set('buscar', term);
            if (categoryId) url.searchParams.set('categoria_id', categoryId);
            if (psychotropic) url.searchParams.set('psicotropico', psychotropic);
            url.searchParams.set('page', String(page));
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'No se pudo cargar el inventario agrupado.');
            if (!Array.isArray(result.data) || !result.links?.current || !result.pagination_html) {
                throw new Error('La respuesta del inventario no tiene el formato esperado.');
            }
            if (controller.signal.aborted) return;

            if (result.data.length === 0) {
                const empty = document.createElement('tr');
                const cell = document.createElement('td');
                cell.colSpan = 12;
                cell.className = 'empty-state';
                cell.textContent = 'No se encontraron medicamentos o insumos.';
                empty.append(cell);
                inventoryRows.replaceChildren(empty);
            } else {
                inventoryRows.replaceChildren(...result.data.map(renderProduct));
            }

            const paginationFragment = document.createRange().createContextualFragment(result.pagination_html);
            const replacementPagination = [...paginationFragment.querySelectorAll('[data-pagination-listing]')]
                .find((element) => element.dataset.paginationListing === listingId);
            if (!replacementPagination) throw new Error('No se pudo actualizar el control de paginación.');
            pagination.replaceWith(replacementPagination);
            pagination = replacementPagination;
            if (inventoryCount) {
                inventoryCount.textContent = result.total > 0
                    ? `Mostrando ${result.from}–${result.to} de ${result.total} productos`
                    : '0 productos';
            }
            const currentUrl = new URL(result.links.current, window.location.origin);
            const historyUrl = `${currentUrl.pathname}${currentUrl.search}${window.location.hash}`;
            const state = {
                ...(window.history.state || {}),
                inventoryCatalog: true,
                inventoryCatalogPage: Number(result.current_page),
            };
            delete state.paginationListing;
            if (addHistoryEntry) {
                window.history.pushState(state, '', historyUrl);
            } else {
                window.history.replaceState(state, '', historyUrl);
            }
            inventoryStatus.textContent = '';
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error('No se pudo cargar el inventario agrupado.', error);
            inventoryStatus.textContent = error instanceof Error ? error.message : 'No se pudo cargar el inventario agrupado.';
            inventoryStatus.classList.add('text-danger');
        }
    };

    paginationClickHandler = (event) => {
        const target = event.target;
        if (!(target instanceof Element)) return;
        const link = target.closest('#existencias-inventario .record-pagination a[data-pagination-link]');
        if (!link || link.closest('[data-pagination-listing]')?.dataset.paginationListing !== listingId
            || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey
            || event.shiftKey || event.altKey || link.target && link.target !== '_self') return;

        const page = Number(link.dataset.paginationPage);
        if (!Number.isInteger(page) || page < 1) return;
        event.preventDefault();
        loadInventoryPage(page, true);
    };
    document.addEventListener('click', paginationClickHandler);
    const scheduleSearch = () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() /* Ejecuta la acción al finalizar la espera. */ => loadInventoryPage(1), 250);
    };
    inventorySearch?.addEventListener('input', scheduleSearch);
    categoryFilter?.addEventListener('change', scheduleSearch);
    psychotropicFilter?.addEventListener('change', scheduleSearch);
    window.history.replaceState({
        ...(window.history.state || {}),
        inventoryCatalog: true,
        inventoryCatalogPage: Number(pagination.dataset.currentPage || 1),
    }, '', window.location.href);
    activeInventoryPopstate = () => {
        const currentUrl = new URL(window.location.href);
        if (inventorySearch) inventorySearch.value = currentUrl.searchParams.get('buscar') ?? '';
        if (categoryFilter) categoryFilter.value = currentUrl.searchParams.get('categoria_id') ?? '';
        if (psychotropicFilter) psychotropicFilter.value = currentUrl.searchParams.get('psicotropico') ?? '';
        loadInventoryPage(Number(window.history.state?.inventoryCatalogPage || 1));
    };
};
