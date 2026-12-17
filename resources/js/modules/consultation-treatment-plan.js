// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
import { initializeDynamicForms } from './forms';
import { initializeTreatmentPlanForm } from './treatment-plan-form';

export const initializeConsultationTreatmentPlan = () => {
    const actionLink = document.querySelector('[data-open-treatment-plan]');
    const dialog = document.querySelector('[data-treatment-plan-dialog]');
    const host = dialog?.querySelector('[data-treatment-plan-form-host]');
    const feedback = dialog?.querySelector('[data-treatment-plan-dialog-feedback]');
    const success = document.querySelector('[data-treatment-plan-create-status]');
    if (!actionLink || !dialog || !host || !feedback || !success) return;

    let loaded = false;
    let loading = false;

    const showFeedback = (message) => {
        feedback.textContent = message;
        feedback.hidden = false;
    };

    const loadForm = async () => {
        if (loaded || loading) return;

        loading = true;
        host.textContent = 'Cargando formulario…';
        feedback.hidden = true;
        try {
            const response = await fetch(actionLink.dataset.treatmentFormUrl, {
                headers: { Accept: 'text/html' },
            });
            if (!response.ok) {
                throw new Error('No fue posible cargar el formulario del plan de tratamiento.');
            }

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const sourceForm = page.querySelector('[data-treatment-plan-form]');
            if (!sourceForm) {
                throw new Error('La respuesta no contiene el formulario de tratamiento.');
            }

            const form = document.importNode(sourceForm, true);
            host.replaceChildren(form);
            initializeDynamicForms();
            initializeTreatmentPlanForm();
            form.addEventListener('submit', async (event) => {
                event.preventDefault();
                const submitButton = form.querySelector('button[type="submit"]');
                if (submitButton) submitButton.disabled = true;
                feedback.hidden = true;

                try {
                    const saveResponse = await fetch(form.action, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        body: new FormData(form),
                    });
                    const result = await saveResponse.json();
                    if (!saveResponse.ok) {
                        const validationMessages = Object.values(result.errors || {}).flat();
                        showFeedback(validationMessages.join(' ') || result.message || 'No fue posible guardar el plan.');
                        return;
                    }

                    success.textContent = result.message || 'Plan de tratamiento registrado y asociado a esta atención.';
                    success.hidden = false;
                    dialog.close();
                    host.replaceChildren();
                    loaded = false;
                } catch (error) {
                    console.error(error);
                    showFeedback('Ocurrió un error al guardar el plan. Inténtalo nuevamente.');
                } finally {
                    if (submitButton?.isConnected) submitButton.disabled = false;
                }
            });
            loaded = true;
        } catch (error) {
            console.error(error);
            host.replaceChildren();
            showFeedback(error.message || 'No fue posible cargar el formulario del plan.');
        } finally {
            loading = false;
        }
    };

    actionLink.addEventListener('click', (event) => {
        if (!dialog.open) {
            if (typeof dialog.showModal !== 'function') return;
            dialog.showModal();
        }
        event.preventDefault();
        loadForm();
    });
};
