export const initializeTreatmentPlanForm = () => {
    const form = document.querySelector('[data-treatment-plan-form]');
    if (!form) return;

    const patientValue = form.querySelector('[name="paciente_rut"]');
    const typeSelect = form.querySelector('[data-treatment-type]');
    const episodeSelect = form.querySelector('[data-treatment-episode-select]');
    const status = form.querySelector('[data-treatment-options-status]');
    let requestId = 0;
    let controller;

    const updateSections = () => {
        const type = typeSelect?.value;
        const medicationEnabled = ['FARMACOLOGICO', 'MIXTO'].includes(type);
        const indicationEnabled = ['NO_FARMACOLOGICO', 'MIXTO'].includes(type);
        form.querySelectorAll('[data-treatment-section="medicamentos"]').forEach((section) => {
            section.hidden = !medicationEnabled;
            section.querySelectorAll('input, select, textarea').forEach((field) => {
                field.disabled = !medicationEnabled;
                if (field.hasAttribute('data-treatment-required')) field.required = medicationEnabled;
            });
        });
        form.querySelectorAll('[data-treatment-section="indicaciones"]').forEach((section) => {
            section.hidden = !indicationEnabled;
            section.querySelectorAll('input, select, textarea').forEach((field) => {
                field.disabled = !indicationEnabled;
                if (field.hasAttribute('data-treatment-indication-required')) field.required = indicationEnabled;
            });
        });
    };

    const loadPatientOptions = async () => {
        const rut = patientValue?.value.trim();
        const currentRequestId = ++requestId;
        controller?.abort();
        controller = null;
        if (episodeSelect) {
            episodeSelect.replaceChildren(new Option('Sin atención asociada', ''));
            episodeSelect.disabled = !rut;
        }
        if (!rut) {
            if (status) status.textContent = '';
            return;
        }

        controller = new AbortController();
        const url = new URL(form.dataset.patientOptionsUrl, window.location.origin);
        url.searchParams.set('paciente_rut', rut);
        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'No se pudieron cargar las atenciones del paciente.');
            if (currentRequestId !== requestId || patientValue.value.trim() !== rut) return;

            const selectedValue = episodeSelect?.dataset.selectedValue || '';
            (result.episodios || []).forEach((episode) => {
                const date = episode.fecha_hora_ingreso
                    ? new Intl.DateTimeFormat('es-CL').format(new Date(episode.fecha_hora_ingreso))
                    : '';
                const option = new Option(
                    `${episode.numero_ingreso || `ING-${episode.ingreso_id}`} · ${date} · ${episode.estado}`,
                    String(episode.ingreso_id)
                );
                episodeSelect?.add(option);
            });
            if (episodeSelect) {
                episodeSelect.value = selectedValue;
                episodeSelect.disabled = false;
                delete episodeSelect.dataset.selectedValue;
            }
            if (status) status.textContent = result.episodios?.length
                ? 'Se cargaron las atenciones del paciente en la sede activa.'
                : 'Este paciente no tiene atenciones registradas en la sede activa.';
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error(error);
            if (status) status.textContent = 'No fue posible cargar las atenciones. Vuelve a seleccionar el paciente.';
        }
    };

    typeSelect?.addEventListener('change', updateSections);
    patientValue?.addEventListener('change', loadPatientOptions);
    document.addEventListener('change', (event) => {
        const productSelect = event.target.closest('.treatment-medicine-row [data-product-select]');
        if (!productSelect) return;

        const routeSelect = productSelect.closest('.treatment-medicine-row')
            ?.querySelector('[data-treatment-administration-route]');
        if (!routeSelect) return;

        // Start with the route configured for this product, while leaving the field editable for the treatment plan.
        const catalogRoute = productSelect.selectedOptions[0]?.dataset.route || '';
        routeSelect.value = [...routeSelect.options].some((option) => option.value === catalogRoute)
            ? catalogRoute
            : '';
    });
    updateSections();
    loadPatientOptions();
};
