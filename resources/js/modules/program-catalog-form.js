// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeProgramCatalogForms = () => {
    document.querySelectorAll('[data-program-catalog-form]').forEach((form) => {
        const site = form.querySelector('[data-program-site]');
        const list = form.querySelector('[data-program-product-list]');
        const template = form.querySelector('[data-program-product-template]');
        const addButton = form.querySelector('[data-add-program-product]');
        const productsUrl = form.dataset.productsUrl;
        if (!list || !template || !addButton) return;

        const initialSelect = list.querySelector('[data-program-product-select]');
        let availableProducts = initialSelect
            ? [...initialSelect.options].filter((option) => option.value)
                .map((option) => ({ id: option.value, name: option.textContent }))
            : [];
        let nextIndex = Number(list.dataset.nextIndex || list.children.length);

        const refreshProductOptions = () => {
            const selects = [...list.querySelectorAll('[data-program-product-select]')];
            const selectedValues = new Set(selects.map((select) => select.value).filter(Boolean));
            selects.forEach((select) => {
                [...select.options].forEach((option) => {
                    if (!option.value) return;
                    option.disabled = option.value !== select.value && selectedValues.has(option.value);
                });
            });
        };

        const fillSelect = (select, selected = '') => {
            select.replaceChildren(new Option('Selecciona un producto', ''));
            availableProducts.forEach((product) => {
                const option = new Option(product.name, product.id);
                option.selected = String(product.id) === String(selected);
                select.add(option);
            });
            select.disabled = availableProducts.length === 0;
        };

        const bindRow = (row) => {
            const select = row.querySelector('[data-program-product-select]');
            const remove = row.querySelector('[data-remove-program-product]');
            select?.addEventListener('change', refreshProductOptions);
            remove?.addEventListener('click', () => {
                if (list.querySelectorAll('[data-program-product-row]').length <= 1) {
                    select.value = '';
                    const quantity = row.querySelector('input[type="number"]');
                    if (quantity) quantity.value = '';
                } else {
                    row.remove();
                }
                refreshProductOptions();
            });
        };

        list.querySelectorAll('[data-program-product-row]').forEach(bindRow);
        addButton.addEventListener('click', () => {
            const index = nextIndex++;
            const row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[name], [id], [for]').forEach((element) => {
                ['name', 'id', 'for'].forEach((attribute) => {
                    const value = element.getAttribute(attribute);
                    if (value) element.setAttribute(attribute, value.replaceAll('__INDEX__', String(index)));
                });
            });
            const select = row.querySelector('[data-program-product-select]');
            fillSelect(select);
            list.append(row);
            bindRow(row);
        });

        site?.addEventListener('change', async () => {
            const siteId = site.value;
            availableProducts = [];
            list.querySelectorAll('[data-program-product-select]').forEach((select) => fillSelect(select));
            if (!siteId) return;

            const url = new URL(productsUrl, window.location.origin);
            url.searchParams.set('sede_id', siteId);
            try {
                const response = await fetch(url, { headers: { Accept: 'application/json' } });
                const result = await response.json();
                if (!response.ok || !Array.isArray(result?.data)) {
                    throw new Error(result?.message || 'No se pudieron cargar los productos de la sede.');
                }
                availableProducts = result.data.map((product) => ({
                    id: String(product.producto_id),
                    name: product.nombre,
                }));
                list.querySelectorAll('[data-program-product-select]').forEach((select) => fillSelect(select));
                refreshProductOptions();
                const hint = form.querySelector('[data-program-product-hint]');
                if (hint) {
                    hint.hidden = availableProducts.length > 0;
                    if (availableProducts.length === 0) hint.textContent = 'La sede no tiene productos activos disponibles.';
                }
            } catch (error) {
                console.error('No se pudieron cargar los productos del programa.', error);
                const hint = form.querySelector('[data-program-product-hint]');
                if (hint) {
                    hint.hidden = false;
                    hint.textContent = error.message || 'No se pudieron cargar los productos de la sede.';
                }
            }
        });

        refreshProductOptions();
    });
};
