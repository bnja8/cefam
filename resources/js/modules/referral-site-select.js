export const initializeReferralSiteSelect = () => {
    document.querySelectorAll('[data-referral-toggle]').forEach((toggle) => {
        const form = toggle.closest('form');
        const group = form?.querySelector('[data-referral-site-group]');
        const select = group?.querySelector('[data-referral-site-select]');
        if (!group || !select) return;

        const update = (clearWhenHidden = false) => {
            const visible = toggle.value === (toggle.dataset.referralValue ?? '1');
            group.hidden = !visible;
            select.disabled = !visible;
            select.required = visible;
            if (!visible && clearWhenHidden) select.value = '';
        };

        update();
        toggle.addEventListener('change', () => update(true));
    });
};
