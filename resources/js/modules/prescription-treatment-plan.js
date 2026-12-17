// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializePrescriptionTreatmentPlan = () => {
    const form = document.querySelector('[data-prescription-form]');
    if (!form) return;

    const patientValue = form.querySelector('[name="paciente_rut"]');
    const planSelect = form.querySelector('[data-prescription-treatment-select]');
    const loadButton = form.querySelector('[data-load-treatment-medicines]');
    const status = form.querySelector('[data-prescription-treatment-status]');
    const addRowButton = form.querySelector('[data-add-row="prescription-details"]');
    const detailList = document.getElementById('prescription-details');
    let requestId = 0;
    let controller;

    const setStatus = (message) => {
        if (status) status.textContent = message;
    };

    const loadPlans = async () => {
        const rut = patientValue?.value.trim();
        const currentRequestId = ++requestId;
        controller?.abort();
        controller = null;
        planSelect?.replaceChildren(new Option('Sin plan asociado', ''));
        if (loadButton) loadButton.disabled = true;
        if (!rut || !planSelect) {
            setStatus('Selecciona un paciente para consultar sus planes activos.');
            return;
        }

        controller = new AbortController();
        const url = new URL(form.dataset.treatmentOptionsUrl, window.location.origin);
        url.searchParams.set('paciente_rut', rut);
        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || 'No se pudieron cargar los planes del paciente.');
            if (currentRequestId !== requestId || patientValue.value.trim() !== rut) return;

            const selectedValue = planSelect.dataset.selectedValue || '';
            (result.tratamientos || []).forEach((treatment) => {
                const option = new Option(
                    `${treatment.nombre} · ${treatment.tipo_tratamiento} · desde ${treatment.fecha_inicio}`,
                    String(treatment.tratamiento_id)
                );
                option.dataset.treatment = JSON.stringify(treatment);
                planSelect.add(option);
            });
            planSelect.value = selectedValue;
            delete planSelect.dataset.selectedValue;
            if (loadButton) loadButton.disabled = !planSelect.value;
            setStatus(result.tratamientos?.length
                ? 'La receta puede asociarse a un plan activo. La asociación no altera las fechas ni cantidades de la receta.'
                : 'No hay planes activos para este paciente. Puedes registrar la receta sin asociarla.');
        } catch (error) {
            if (error.name === 'AbortError') return;
            console.error(error);
            setStatus('No fue posible cargar los planes. Puedes reintentar seleccionando el paciente nuevamente.');
        }
    };

    const updatePlanSelection = () => {
        if (loadButton) loadButton.disabled = !planSelect?.value;
        if (!planSelect?.value) return;
        setStatus('Plan seleccionado. Carga sus medicamentos como sugerencias editables o completa la receta manualmente.');
    };

    const durationDays = (medicine, treatment) => {
        const startValue = medicine.fecha_inicio || treatment.fecha_inicio;
        const endValue = medicine.fecha_termino || treatment.fecha_termino;
        if (!startValue || !endValue) return '';
        const start = new Date(`${String(startValue).slice(0, 10)}T00:00:00`);
        const end = new Date(`${String(endValue).slice(0, 10)}T00:00:00`);
        const days = Math.round((end - start) / 86400000) + 1;
        return days > 0 && days <= 365 ? String(days) : '';
    };

    const loadMedicineSuggestions = () => {
        const option = planSelect?.selectedOptions[0];
        if (!option?.dataset.treatment || !detailList || !addRowButton) {
            setStatus('Selecciona primero un plan activo.');
            return;
        }
        const treatment = JSON.parse(option.dataset.treatment);
        const medicines = Array.isArray(treatment.medicamentos) ? treatment.medicamentos : [];
        if (medicines.length === 0) {
            setStatus('Este plan no tiene medicamentos estructurados para sugerir.');
            return;
        }

        medicines.forEach((medicine, index) => {
            let row = index === 0 && detailList.children.length === 1
                && !detailList.querySelector('[data-product-select]')?.value
                ? detailList.firstElementChild
                : null;
            if (!row) {
                addRowButton.click();
                row = detailList.lastElementChild;
            }
            if (!row) return;
            const productSelect = row.querySelector('[data-product-select]');
            const productInput = row.querySelector('[data-product-search-input]');
            if (productSelect && productInput) {
                const productOption = new Option(medicine.producto, String(medicine.producto_id));
                productOption.dataset.unit = medicine.unidad_base_codigo || '';
                productOption.dataset.route = medicine.via_administracion || '';
                productOption.dataset.controlled = '0';
                productSelect.replaceChildren(new Option('Selecciona un producto', ''), productOption);
                productSelect.value = String(medicine.producto_id);
                productInput.value = medicine.producto;
                productInput.setCustomValidity('');
                productSelect.dispatchEvent(new Event('change', { bubbles: true }));
            }
            const dose = row.querySelector('[data-dose-amount]');
            const frequency = row.querySelector('[data-prescription-frequency]');
            const duration = row.querySelector('[data-treatment-duration]');
            const instructions = row.querySelector('[name$="[indicaciones]"]');
            if (dose) dose.value = medicine.unidades_por_toma || '';
            if (frequency) frequency.value = medicine.frecuencia || '';
            if (duration) duration.value = durationDays(medicine, treatment);
            if (instructions) instructions.value = medicine.indicaciones || '';
            dose?.dispatchEvent(new Event('input', { bubbles: true }));
        });
        setStatus('Medicamentos del plan cargados como sugerencias. Revisa y confirma dosis, vía, frecuencia, período y cantidad antes de guardar.');
    };

    patientValue?.addEventListener('change', loadPlans);
    planSelect?.addEventListener('change', updatePlanSelection);
    loadButton?.addEventListener('click', loadMedicineSuggestions);
    loadPlans();
};
