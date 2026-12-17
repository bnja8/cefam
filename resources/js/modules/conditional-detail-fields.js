// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeConditionalDetailFields = () => {
    document.querySelectorAll('[data-detail-toggle]').forEach((toggle) => {
        const form = toggle.closest('form');
        const group = [...(form?.querySelectorAll('[data-detail-for]') ?? [])]
            .find((item) => item.dataset.detailFor === toggle.name);
        const detail = group?.querySelector('[data-detail-field]');
        if (!group || !detail) return;

        const update = (clearWhenHidden = false) => {
            const visible = toggle.value === '1';
            group.hidden = !visible;
            detail.disabled = !visible;
            detail.required = visible && detail.hasAttribute('data-detail-required');
            if (!visible && clearWhenHidden) detail.value = '';
        };

        update();
        toggle.addEventListener('change', () => update(true));
    });
};
