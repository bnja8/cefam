// Propósito: Evita envíos duplicados y conserva controles recuperables ante respuestas fallidas.
const submissionTimeout = new WeakMap();

const restoreSubmissionControls = (form) => {
    if (!form || form.dataset.submissionPending !== 'true') return;

    form.dataset.submissionPending = 'false';
    form.querySelectorAll('[data-submission-locked]').forEach((control) => {
        control.removeAttribute('disabled');
        control.removeAttribute('aria-busy');
        control.removeAttribute('data-submission-locked');
    });
    const timeout = submissionTimeout.get(form);
    if (timeout) window.clearTimeout(timeout);
    submissionTimeout.delete(form);
};

export const initializeSubmissionGuard = () => {
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement)
            || form.method !== 'post'
            || event.defaultPrevented) {
            return;
        }

        if (form.dataset.submissionPending === 'true') {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        form.dataset.submissionPending = 'true';
        form.querySelectorAll('button[type="submit"]:enabled, input[type="submit"]:enabled').forEach((control) => {
            control.dataset.submissionLocked = 'true';
            // El navegador incluye la acción elegida solo si el botón sigue habilitado al serializar.
            if (control !== event.submitter || !control.name) control.disabled = true;
            control.setAttribute('aria-busy', 'true');
        });

        const timeout = window.setTimeout(() => restoreSubmissionControls(form), 15000);
        submissionTimeout.set(form, timeout);
    });

    document.addEventListener('app:page-loaded', (event) => {
        event.currentTarget.querySelectorAll?.('form[data-submission-pending="false"], form[data-submission-pending="true"]')
            ?.forEach(restoreSubmissionControls);
    });

    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;
        document.querySelectorAll('form[data-submission-pending]').forEach(restoreSubmissionControls);
    });
};
