// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeReferralSiteSelect = () => {
    document.querySelectorAll('[data-referral-toggle]').forEach((toggle) => {
        const form = toggle.closest('form');
        const group = form?.querySelector('[data-referral-site-group]');
        const select = group?.querySelector('[data-referral-site-select]');
        const reasonGroup = form?.querySelector('[data-referral-reason-group]');
        const reason = reasonGroup?.querySelector('[data-referral-reason]');

        const update = (clearWhenHidden = false) => {
            const visible = toggle.value === 'DERIVACION' || toggle.value === '1';
            if (group) {
                group.hidden = !visible;
                if (select) {
                    select.disabled = !visible;
                    select.required = visible;
                    if (!visible && clearWhenHidden) select.value = '';
                }
            }
            if (reasonGroup) {
                reasonGroup.hidden = !visible;
                if (reason) {
                    reason.disabled = !visible;
                    reason.required = visible;
                    if (!visible && clearWhenHidden) reason.value = '';
                }
            }
        };

        update();
        toggle.addEventListener('change', () => update(true));
    });
};
