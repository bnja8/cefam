export const initializeStaffSiteSelect = () => {
    document.querySelectorAll('[data-transfer-role]').forEach((group) => {
        const role = group.querySelector('select');
        const site = role.form.querySelector('[data-current-site]');
        const update = () => {
            const moving = site.value !== '' && site.value !== site.dataset.currentSite;
            group.hidden = !moving;
            role.disabled = !moving;
            role.required = moving;
            for (const option of role.querySelectorAll('[data-site]')) {
                option.hidden = option.disabled = option.dataset.site !== site.value;
            }
            if (role.selectedOptions[0]?.disabled) role.value = '';
            role.form.querySelectorAll('[name="rol_id"], [name="personal_rut"]').forEach((field) => {
                field.disabled = moving;
                field.closest('.form-group').hidden = moving;
            });
        };
        site.addEventListener('change', update);
        update();
    });
};
