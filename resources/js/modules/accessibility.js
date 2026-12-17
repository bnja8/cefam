// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
let currentRegions = [];
let observer = null;
let resizeListenerInitialized = false;

const updateRegions = (regions) => {
    regions.forEach((region) => {
        const isScrollable = region.scrollWidth > region.clientWidth + 1;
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

const scheduleUpdate = () => window.requestAnimationFrame(() => updateRegions(currentRegions));

export const initializeScrollableTables = () /* Callback que procesa el paso actual. */ => {
    currentRegions = [...document.querySelectorAll('.table-responsive')];

    if ('ResizeObserver' in window) {
        if (!observer) {
            observer = new ResizeObserver((entries) => {
                const changedRegions = new Set(entries
                    .map((entry) => entry.target.matches('.table-responsive')
                        ? entry.target
                        : entry.target.closest('.table-responsive'))
                    .filter(Boolean));
                updateRegions([...changedRegions]);
            });
        } else {
            observer.disconnect();
        }

        currentRegions.forEach((region) => {
            observer.observe(region);
            const table = region.querySelector('table');
            if (table) observer.observe(table);
        });
        updateRegions(currentRegions);
        return;
    }

    scheduleUpdate();
    if (!resizeListenerInitialized) {
        window.addEventListener('resize', scheduleUpdate, { passive: true });
        resizeListenerInitialized = true;
    }
};
