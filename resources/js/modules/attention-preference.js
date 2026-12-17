// Propósito: Gestiona los campos adicionales de una preferencia acreditada sin inferirla automáticamente.
export const initializeAttentionPreference = () => {
    document.querySelectorAll('[name="atencion_preferente_estado"]').forEach((toggle) => {
        const form = toggle.closest('form');
        if (!form) return;
        const type = form.querySelector('[name="atencion_preferente_tipo"]');
        const reason = form.querySelector('[name="atencion_preferente_fundamento"]');
        const typeGroup = type?.closest('[data-detail-for], [data-attention-preference-fields]');
        const reasonGroup = reason?.closest('[data-detail-for], [data-attention-preference-fields]');

        const update = () => {
            const accredited = toggle.value === 'ACREDITADA';
            [typeGroup, reasonGroup].forEach((group) => {
                if (group) group.hidden = !accredited;
            });
            [type, reason].forEach((field) => {
                if (!field) return;
                field.disabled = !accredited;
                field.required = accredited;
                if (!accredited) field.value = '';
            });
        };
        toggle.addEventListener('change', update);
        update();
    });
};
