// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const controlSelector = 'input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="reset"]), select, textarea';
const requiredSelector = 'input[required], select[required], textarea[required]';

const isVisibleAndEnabled = (control) => !control.disabled && !control.closest('[hidden]');

const hasValue = (control) => {
    if (control.type === 'checkbox' || control.type === 'radio') return control.checked;
    return String(control.value || '').trim() !== '';
};

const updateFieldState = (group) => {
    if (!group) return;

    const controls = [...group.querySelectorAll(controlSelector)].filter(isVisibleAndEnabled);
    const touchedControls = controls.filter((control) => control.dataset.formTouched === 'true');
    if (!touchedControls.length) return;

    const relevantControls = controls.filter((control) => (
        control.required || hasValue(control) || control.getAttribute('aria-invalid') === 'true'
    ));
    if (!relevantControls.length) {
        delete group.dataset.validationState;
        return;
    }

    const invalid = relevantControls.some((control) => (
        control.getAttribute('aria-invalid') === 'true' || !control.validity.valid
    ));
    group.dataset.validationState = invalid ? 'invalid' : 'complete';
};

const requiredControlsFor = (form) => {
    const seenRadioGroups = new Set();
    return [...form.querySelectorAll(requiredSelector)].filter((control) => {
        if (!isVisibleAndEnabled(control)) return false;
        if (control.type !== 'radio') return true;
        const key = control.name || control.id;
        if (seenRadioGroups.has(key)) return false;
        seenRadioGroups.add(key);
        return true;
    });
};

const isComplete = (control, form) => {
    if (control.type === 'radio') {
        return [...form.elements].some((candidate) => (
            candidate.type === 'radio' && candidate.name === control.name && candidate.checked
        ));
    }
    return hasValue(control) && control.validity.valid;
};

const initializeProgress = (form) => {
    if (form.dataset.formProgressInitialized === 'true'
        || form.method.toLowerCase() === 'get'
        || form.matches('[data-live-search]')) {
        return;
    }

    const initialControls = requiredControlsFor(form);
    if (initialControls.length < 5) return;

    form.dataset.formProgressInitialized = 'true';
    const progress = document.createElement('div');
    progress.className = 'form-progress';
    progress.innerHTML = '<span class="form-progress-label">Campos obligatorios</span><span class="form-progress-status" aria-live="polite"></span><span class="form-progress-track" role="progressbar" aria-label="Campos obligatorios completados" aria-valuemin="0" aria-valuemax="100"><span class="form-progress-bar"></span></span>';

    const formTitle = form.closest('.card')?.querySelector('.card-title')?.textContent.trim()
        || document.querySelector('.page-title h1')?.textContent.trim();
    if (formTitle) {
        progress.querySelector('.form-progress-label').textContent = `Progreso · ${formTitle}`;
    }

    const status = progress.querySelector('.form-progress-status');
    const track = progress.querySelector('.form-progress-track');
    const bar = progress.querySelector('.form-progress-bar');
    form.prepend(progress);

    const update = () => {
        const controls = requiredControlsFor(form);
        progress.toggleAttribute('hidden', controls.length < 5);
        if (controls.length < 5) return;

        const completeCount = controls.filter((control) => isComplete(control, form)).length;
        const percent = Math.round((completeCount / controls.length) * 100);
        const complete = completeCount === controls.length;
        progress.dataset.complete = String(complete);
        track.setAttribute('aria-valuenow', String(percent));
        bar.style.setProperty('--form-progress', `${percent}%`);
        const message = complete
            ? 'Listo para guardar'
            : `${completeCount} de ${controls.length} campos obligatorios completos`;
        if (status.textContent !== message) status.textContent = message;
    };

    form.addEventListener('input', update);
    form.addEventListener('change', update);
    new MutationObserver((records) => {
        // Los cambios de la propia barra nunca deben provocar otro cálculo.
        if (records.some(({ target }) => !progress.contains(target))) update();
    }).observe(form, {
        attributes: true,
        attributeFilter: ['disabled', 'hidden', 'required'],
        childList: true,
        subtree: true,
    });
    update();
};

export const initializeFormExperience = () => {
    if (document.documentElement.dataset.formExperienceInitialized === 'true') return;
    document.documentElement.dataset.formExperienceInitialized = 'true';

    document.addEventListener('focusout', (event) => {
        if (!event.target.matches?.(controlSelector)) return;
        event.target.dataset.formTouched = 'true';
        updateFieldState(event.target.closest('.form-group'));
    }, true);

    ['input', 'change'].forEach((eventName) => {
        document.addEventListener(eventName, (event) => {
            if (!event.target.matches?.(controlSelector)) return;
            event.target.dataset.formTouched = 'true';
            updateFieldState(event.target.closest('.form-group'));
        }, true);
    });

    document.addEventListener('invalid', (event) => {
        if (!event.target.matches?.(controlSelector)) return;
        event.target.dataset.formTouched = 'true';
        updateFieldState(event.target.closest('.form-group'));
    }, true);

    document.querySelectorAll('form').forEach(initializeProgress);
    new MutationObserver((records) => {
        records.forEach((record) => {
            record.addedNodes.forEach((node) => {
                if (!(node instanceof Element)) return;
                if (node.matches('form')) initializeProgress(node);
                node.querySelectorAll('form').forEach(initializeProgress);
            });
        });
    }).observe(document.documentElement, { childList: true, subtree: true });
};
