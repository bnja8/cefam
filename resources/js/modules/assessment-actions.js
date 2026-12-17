// Propósito: Separa guardar avance, finalizar, derivar y reevaluar sin duplicar operaciones.
export const initializeAssessmentActions = () => {
    document.querySelectorAll('[data-assessment-form]').forEach((form) => {
        const actionInput = form.querySelector('[data-assessment-action]');
        const idempotencyInput = form.querySelector('[data-assessment-idempotency]');
        const priorityRadios = [...form.querySelectorAll('[name="prioridad_atencion"]')];
        const destination = form.querySelector('[name="destino_atencion"]');
        const result = form.querySelector('[data-assessment-result]');
        const finalFields = [...form.querySelectorAll('[data-assessment-final-required]')];
        const vitalsStatus = form.querySelector('[data-vitals-status]');

        const updateVitalsStatus = () => {
            if (!vitalsStatus) return;
            const measured = [...form.querySelectorAll('.assessment-vitals input')].some((field) =>
                field.type !== 'hidden' && String(field.value || '').trim() !== ''
            );
            vitalsStatus.textContent = measured ? 'Mediciones registradas' : 'Sin mediciones';
        };
        form.querySelectorAll('.assessment-vitals input').forEach((field) => {
            field.addEventListener('input', updateVitalsStatus);
            field.addEventListener('change', updateVitalsStatus);
        });
        updateVitalsStatus();

        form.querySelectorAll('[data-assessment-submit-action]').forEach((button) => {
            button.addEventListener('click', (event) => {
                let action = button.dataset.assessmentSubmitAction;
                if (action === 'FINALIZAR' && destination?.value === 'DERIVACION') {
                    action = 'DERIVAR';
                }
                if (actionInput) actionInput.value = action;
                const isFinal = action !== 'GUARDAR_AVANCE';
                finalFields.forEach((field) => { field.required = isFinal; });
                priorityRadios.forEach((radio) => { radio.required = isFinal; });
                if (result) result.required = isFinal;
            });
        });

        form.addEventListener('submit', (event) => {
            if (form.dataset.assessmentSubmitting === 'true') {
                event.preventDefault();
                return;
            }
            form.dataset.assessmentSubmitting = 'true';
            form.querySelectorAll('[data-assessment-submit-action]').forEach((button) => {
                button.disabled = true;
                button.setAttribute('aria-busy', 'true');
            });
            if (idempotencyInput && !idempotencyInput.value) {
                idempotencyInput.value = crypto.randomUUID();
            }
        });

        form.addEventListener('app:page-loaded', () => {
            delete form.dataset.assessmentSubmitting;
        });
    });
};
