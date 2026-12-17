// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
let productRouteListenerInitialized = false;

export const initializeTreatmentPlanForm = () => {
    if (!productRouteListenerInitialized) {
        document.addEventListener('change', (event) => {
            const productSelect = event.target.closest('.treatment-medicine-row [data-product-select]');
            if (!productSelect) return;

            const routeSelect = productSelect.closest('.treatment-medicine-row')
                ?.querySelector('[data-treatment-administration-route]');
            if (!routeSelect) return;

            const catalogRoute = productSelect.selectedOptions[0]?.dataset.route || '';
            routeSelect.value = [...routeSelect.options].some((option) => option.value === catalogRoute)
                ? catalogRoute
                : '';
        });
        productRouteListenerInitialized = true;
    }

    const form = document.querySelector('[data-treatment-plan-form]');
    if (!form) return;

    const patientValue = form.querySelector('[name="paciente_rut"]');
    const typeSelect = form.querySelector('[data-treatment-type]');
    const episodeSelect = form.querySelector('[data-treatment-episode-select]');
    const followupSelect = form.querySelector('[data-treatment-followup-select]');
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
        if (form.dataset.treatmentFixedEpisode === 'true') {
            if (status) status.textContent = 'Este plan quedará asociado a la atención actual.';
            return;
        }
        if (!episodeSelect && !followupSelect) return;

        const rut = patientValue?.value.trim();
        const currentRequestId = ++requestId;
        controller?.abort();
        controller = null;
        if (episodeSelect) {
            episodeSelect.replaceChildren(new Option('Sin atención asociada', ''));
            episodeSelect.disabled = !rut;
        }
        if (followupSelect) {
            followupSelect.replaceChildren(new Option('Sin tratamiento asignado', ''));
            followupSelect.disabled = Boolean(rut);
        }
        if (!rut) {
            if (status) status.textContent = followupSelect
                ? 'Selecciona un paciente para consultar sus tratamientos activos.'
                : '';
            return;
        }
        if (status && followupSelect) status.textContent = 'Cargando tratamientos activos del paciente…';

        controller = new AbortController();
        const url = new URL(form.dataset.patientOptionsUrl, window.location.origin);
        url.searchParams.set('paciente_rut', rut);
        if (form.dataset.treatmentExcludeId) {
            url.searchParams.set('exclude_tratamiento_id', form.dataset.treatmentExcludeId);
        }
        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'No se pudieron cargar las atenciones del paciente.');
            if (currentRequestId !== requestId || patientValue.value.trim() !== rut) return;

            const selectedValue = episodeSelect?.dataset.selectedValue || '';
            if (episodeSelect) {
                (result.episodios || []).forEach((episode) => {
                    const date = episode.fecha_hora_ingreso
                        ? new Intl.DateTimeFormat('es-CL').format(new Date(episode.fecha_hora_ingreso))
                        : '';
                    episodeSelect.add(new Option(
                        `${episode.numero_ingreso || `ING-${episode.ingreso_id}`} · ${date} · ${episode.estado}`,
                        String(episode.ingreso_id)
                    ));
                });
            }
            if (episodeSelect) {
                episodeSelect.value = selectedValue;
                episodeSelect.disabled = false;
                delete episodeSelect.dataset.selectedValue;
            }
            if (followupSelect) {
                const selectedTreatment = followupSelect.dataset.selectedValue || '';
                (result.tratamientos || []).forEach((treatment) => {
                    followupSelect.add(new Option(
                        `${treatment.nombre} · ${treatment.tipo_tratamiento} · desde ${treatment.fecha_inicio}`,
                        String(treatment.tratamiento_id)
                    ));
                });
                followupSelect.value = selectedTreatment;
                followupSelect.disabled = false;
                delete followupSelect.dataset.selectedValue;
            }
            if (status) {
                if (followupSelect) {
                    status.textContent = result.tratamientos?.length
                        ? 'Puedes asociar el plan nuevo a uno de los tratamientos activos o dejarlo sin asignación.'
                        : 'Este paciente no tiene tratamientos activos; puedes registrar el plan sin asociarlo.';
                } else {
                    status.textContent = result.episodios?.length
                        ? 'Se cargaron las atenciones del paciente en la sede activa.'
                        : 'Este paciente no tiene atenciones registradas en la sede activa.';
                }
            }
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error(error);
            if (status) status.textContent = followupSelect
                ? 'No fue posible cargar los tratamientos. Puedes guardar el plan sin asociarlo.'
                : 'No fue posible cargar las atenciones. Vuelve a seleccionar el paciente.';
        }
    };

    typeSelect?.addEventListener('change', updateSections);
    patientValue?.addEventListener('change', loadPatientOptions);
    followupSelect?.addEventListener('change', () => {
        if (!status) return;
        status.textContent = followupSelect.value
            ? 'El plan nuevo quedará asociado como seguimiento del tratamiento seleccionado.'
            : 'Puedes guardar el plan sin asociarlo a otro tratamiento.';
    });
    updateSections();
    loadPatientOptions();
};
