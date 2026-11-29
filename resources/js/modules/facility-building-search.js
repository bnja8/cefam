const normalizeSearchText = (value) => String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLocaleLowerCase('es-CL')
    .trim();

export const initializeFacilityBuildingSearch = () => {
    document.querySelectorAll('[data-facility-search]').forEach((toolbar) => {
        const input = toolbar.querySelector('[data-facility-search-input]');
        const clearButton = toolbar.querySelector('[data-facility-search-clear]');
        const status = toolbar.querySelector('[data-facility-search-status]');
        const tableBody = toolbar.closest('.card')?.querySelector('[data-facility-building-rows]');
        const rows = [...(tableBody?.querySelectorAll('[data-facility-building-row]') ?? [])];
        const emptyState = tableBody?.querySelector('[data-facility-search-empty]');

        if (!input || !status || !tableBody || rows.length === 0) return;

        const updateVisibleBuildings = () => {
            const query = normalizeSearchText(input.value);
            let visibleCount = 0;

            rows.forEach((row) => {
                const searchableText = normalizeSearchText(row.dataset.buildingSearch);
                const matches = searchableText.includes(query);
                row.hidden = !matches;
                if (matches) visibleCount += 1;
            });

            if (emptyState) emptyState.hidden = visibleCount > 0;
            status.textContent = visibleCount === rows.length
                ? `${rows.length} edificios`
                : `Mostrando ${visibleCount} de ${rows.length} edificios`;
        };

        input.addEventListener('input', updateVisibleBuildings);
        clearButton?.addEventListener('click', () => {
            input.value = '';
            updateVisibleBuildings();
            input.focus();
        });
    });
};
