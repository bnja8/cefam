// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeSiteCitySelect = () => {
    const region = document.querySelector('[data-region-select]');
    const city = region?.form.querySelector('[data-city-select]');
    const feedback = region?.form.querySelector('[data-city-error]');
    if (!city || !feedback) return;

    let controller;
    const loadCities = async (selected = '') => {
        controller?.abort();
        feedback.textContent = '';
        city.disabled = !region.value;
        const placeholder = city.required
            ? (region.value ? 'Selecciona una ciudad' : 'Primero selecciona una región')
            : 'Todas las ciudades';
        city.replaceChildren(new Option(placeholder, ''));
        if (!region.value) return;

        controller = new AbortController();
        const { signal } = controller;
        try {
            const response = await fetch(region.selectedOptions[0].dataset.citiesUrl, {
                headers: { Accept: 'application/json' },
                signal,
            });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const cities = await response.json();
            if (signal.aborted) return;
            for (const item of cities) {
                city.add(new Option(item.nombre, item.ciudad_id, false, String(item.ciudad_id) === selected));
            }
        } catch (error) {
            if (signal.aborted) return;
            console.error('No se pudieron cargar las ciudades de la región.', error);
            feedback.textContent = 'No se pudieron cargar las ciudades. Vuelve a seleccionar la región para reintentar.';
        }
    };

    region.addEventListener('change', () => loadCities());
    if (region.value && city.hasAttribute('data-initial-city')) loadCities(city.dataset.initialCity);
};
