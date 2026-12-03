import { formatQuantity } from './format';
export const initializeInventoryCatalog = () => {
    const inventoryTable = document.querySelector('[data-inventory-api]');
    const inventoryRows = document.querySelector('#inventory-product-rows');
    const inventoryStatus = document.querySelector('[data-inventory-status]');
    const inventorySearch = document.querySelector('#inventory-search');
    const categoryFilter = document.querySelector('#inventory-category-filter');
    const psychotropicFilter = document.querySelector('#inventory-psychotropic-filter');
    const inventoryCount = document.querySelector('[data-inventory-count]');
    const pagination = document.querySelector('[data-inventory-pagination]');
    const pageLabel = document.querySelector('[data-inventory-page-label]');
    const previousButton = document.querySelector('[data-inventory-previous]');
    const nextButton = document.querySelector('[data-inventory-next]');
    if (!inventoryTable || !inventoryRows || !inventoryStatus || !pagination) return;

    let timer;
    let controller;
    const pageUrl = (page) => {
        const url = new URL(inventoryTable.dataset.inventoryPageUrl, window.location.origin);
        const term = inventorySearch?.value.trim() ?? '';
        const categoryId = categoryFilter?.value ?? '';
        const psychotropic = psychotropicFilter?.value ?? '';
        if (term) url.searchParams.set('buscar', term);
        if (categoryId) url.searchParams.set('categoria_id', categoryId);
        if (psychotropic) url.searchParams.set('psicotropico', psychotropic);
        url.searchParams.set('page', String(page));

        return url;
    };
    const syncPageLinks = (currentPage, lastPage) => {
        [
            [previousButton, currentPage > 1, Math.max(1, currentPage - 1)],
            [nextButton, currentPage < lastPage, Math.min(lastPage, currentPage + 1)],
        ].forEach(([link, enabled, targetPage]) => {
            if (!link) return;
            link.href = pageUrl(targetPage).toString();
            link.setAttribute('aria-disabled', enabled ? 'false' : 'true');
            link.classList.toggle('pagination-disabled', !enabled);
            if (enabled) link.removeAttribute('tabindex');
            else link.setAttribute('tabindex', '-1');
        });
    };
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
        syncPageLinks(page, Math.max(page, Number(pagination.dataset.lastPage) || page));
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
            if (!Array.isArray(result.data)) throw new Error('La respuesta del inventario no tiene el formato esperado.');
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

            pagination.dataset.currentPage = String(result.current_page);
            pagination.dataset.lastPage = String(result.last_page);
            syncPageLinks(Number(result.current_page), Number(result.last_page));
            if (pageLabel) pageLabel.textContent = `Página ${result.current_page} de ${result.last_page}`;
            if (inventoryCount) {
                inventoryCount.textContent = result.total > 0
                    ? `Mostrando ${result.from}–${result.to} de ${result.total} productos`
                    : '0 productos';
            }
            const currentUrl = pageUrl(Number(result.current_page));
            const historyUrl = `${currentUrl.pathname}${currentUrl.search}${window.location.hash}`;
            if (addHistoryEntry) window.history.pushState({}, '', historyUrl);
            else window.history.replaceState({}, '', historyUrl);
            inventoryStatus.textContent = '';
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error('No se pudo cargar el inventario agrupado.', error);
            inventoryStatus.textContent = error instanceof Error ? error.message : 'No se pudo cargar el inventario agrupado.';
            inventoryStatus.classList.add('text-danger');
        }
    };

    const scheduleSearch = () => {
        window.clearTimeout(timer);
        timer = window.setTimeout(() /* Ejecuta la acción al finalizar la espera. */ => loadInventoryPage(1), 250);
    };
    inventorySearch?.addEventListener('input', scheduleSearch);
    categoryFilter?.addEventListener('change', scheduleSearch);
    psychotropicFilter?.addEventListener('change', scheduleSearch);
    previousButton?.addEventListener('click', (event) => {
        if (previousButton.getAttribute('aria-disabled') === 'true') {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        const page = Number(new URL(previousButton.href).searchParams.get('page') || 1);
        loadInventoryPage(page, true);
    });
    nextButton?.addEventListener('click', (event) => {
        if (nextButton.getAttribute('aria-disabled') === 'true') {
            event.preventDefault();
            return;
        }
        event.preventDefault();
        const page = Number(new URL(nextButton.href).searchParams.get('page') || 1);
        loadInventoryPage(page, true);
    });
    window.addEventListener('popstate', () => {
        const currentUrl = new URL(window.location.href);
        if (inventorySearch) inventorySearch.value = currentUrl.searchParams.get('buscar') ?? '';
        if (categoryFilter) categoryFilter.value = currentUrl.searchParams.get('categoria_id') ?? '';
        if (psychotropicFilter) psychotropicFilter.value = currentUrl.searchParams.get('psicotropico') ?? '';
        loadInventoryPage(Number(currentUrl.searchParams.get('page') || 1));
    });
};
