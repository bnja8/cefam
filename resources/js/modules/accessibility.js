export const initializeScrollableTables = () /* Callback que procesa el paso actual. */ => {
    const regions = [...document.querySelectorAll('.table-responsive')];
    const updateRegions = (changedRegions) => {
        const measurements = changedRegions.map((region) => ({
            region,
            isScrollable: region.scrollWidth > region.clientWidth + 1,
        }));

        measurements.forEach(({ region, isScrollable }) => {
            if (!isScrollable) {
                region.removeAttribute('tabindex');
                region.removeAttribute('role');
                region.removeAttribute('aria-label');
                return;
            }

            const table = region.querySelector('table');
            const caption = table?.querySelector('caption')?.textContent.trim();
            const heading = region.closest('.card')?.querySelector('.card-title')?.textContent.trim();

            region.tabIndex = 0;
            region.setAttribute('role', 'region');
            region.setAttribute('aria-label', caption || heading || 'Tabla desplazable horizontalmente');
        });
    };

    if ('ResizeObserver' in window) {
        const regionByElement = new Map();
        const observer = new ResizeObserver((entries) => {
            const changedRegions = new Set(entries
                .map((entry) => regionByElement.get(entry.target))
                .filter(Boolean));
            updateRegions([...changedRegions]);
        });

        regions.forEach((region) => {
            regionByElement.set(region, region);
            observer.observe(region);
            const table = region.querySelector('table');
            if (table) {
                regionByElement.set(table, region);
                observer.observe(table);
            }
        });

        return;
    }

    const scheduleUpdate = () => window.requestAnimationFrame(() => updateRegions(regions));
    scheduleUpdate();
    window.addEventListener('resize', scheduleUpdate, { passive: true });
};
