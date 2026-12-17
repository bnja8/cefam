// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeAuthorizedPersonForms = () => {
    document.querySelectorAll('[data-authorized-person-inline-form]').forEach((form) => {
        const toggle = document.querySelector('[data-authorized-person-form-toggle]');
        const label = toggle?.querySelector('[data-authorized-person-form-label]');
        if (!toggle || form.dataset.authorizedPersonInitialized) return;
        form.dataset.authorizedPersonInitialized = 'true';

        const fields = [...form.querySelectorAll('[data-authorized-person-field]')];
        const setOpen = (open) => {
            form.hidden = !open;
            fields.forEach((field) => {
                field.disabled = !open;
                field.required = open && field.hasAttribute('data-authorized-person-required');
            });
            toggle.setAttribute('aria-expanded', String(open));
            if (label) label.textContent = open ? 'Cerrar formulario' : 'Registrar persona autorizada';
        };

        setOpen(form.dataset.openOnLoad === 'true');
        toggle.addEventListener('click', () => setOpen(form.hidden));
    });
};
