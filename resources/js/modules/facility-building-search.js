// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const normalizeSearchText = (value) => String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLocaleLowerCase('es-CL')
    .trim();

export const initializeFacilityBuildingSearch = () => {
    const searchModes = [
        {
            toolbar: '[data-facility-search]',
            rows: '[data-facility-building-row]',
            searchText: 'buildingSearch',
            singular: 'edificio',
            plural: 'edificios',
        },
        {
            toolbar: '[data-box-search]',
            rows: '[data-facility-box-row]',
            searchText: 'boxSearch',
            singular: 'box',
            plural: 'boxes',
        },
    ];

    searchModes.forEach((mode) => {
        document.querySelectorAll(mode.toolbar).forEach((toolbar) => {
            const input = toolbar.querySelector('[data-facility-search-input]');
            const clearButton = toolbar.querySelector('[data-facility-search-clear]');
            const status = toolbar.querySelector('[data-facility-search-status]');
            const panel = toolbar.closest('.facility-directory-card');
            const rows = [...(panel?.querySelectorAll(mode.rows) ?? [])];
            const emptyState = panel?.querySelector('[data-facility-search-empty]');

            if (!input || !status || !panel || rows.length === 0) return;

            const updateVisibleRows = () => {
                const query = normalizeSearchText(input.value);
                let visibleCount = 0;

                rows.forEach((row) => {
                    const searchableText = normalizeSearchText(row.dataset[mode.searchText]);
                    const matches = searchableText.includes(query);
                    row.hidden = !matches;
                    if (matches) visibleCount += 1;
                });

                if (emptyState) emptyState.hidden = visibleCount > 0;
                status.textContent = visibleCount === rows.length
                    ? `${rows.length} ${rows.length === 1 ? mode.singular : mode.plural}`
                    : `Mostrando ${visibleCount} de ${rows.length} ${mode.plural}`;
            };

            input.addEventListener('input', updateVisibleRows);
            clearButton?.addEventListener('click', () => {
                input.value = '';
                updateVisibleRows();
                input.focus();
            });
        });
    });
};
