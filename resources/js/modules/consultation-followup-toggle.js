// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeConsultationFollowUpToggle = () => {
    document.querySelectorAll('[data-consultation-outcome]').forEach((outcome) => {
        const form = outcome.closest('form');
        const group = form?.querySelector('[data-consultation-followup-date]');
        const date = group?.querySelector('input[name="fecha_seguimiento"]');
        if (!group || !date) return;

        const update = (clearWhenHidden = false) => {
            const visible = outcome.value === 'SEGUIMIENTO';
            group.hidden = !visible;
            date.disabled = !visible;
            if (!visible && clearWhenHidden) date.value = '';
        };

        update();
        outcome.addEventListener('change', () => update(true));
    });
};
