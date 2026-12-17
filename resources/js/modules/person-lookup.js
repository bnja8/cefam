// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const clearAutofilledFields = (form) => {
    form.querySelectorAll('[data-patient-identity-field], [data-person-identity-field]').forEach((field) => {
        field.readOnly = false;
        field.disabled = false;
        field.classList.remove('patient-identity-locked', 'person-identity-locked');
    });
    form.querySelectorAll('[data-person-autofilled]').forEach((field) => {
        field.value = '';
        field.dispatchEvent(new Event('change', { bubbles: true }));
        delete field.dataset.personAutofilled;
    });
    form.querySelectorAll('[data-person-password-field]').forEach((field) => {
        field.disabled = false;
        field.readOnly = false;
        field.value = '';
    });
};

const setProfessionalIdentityMode = (form, matched) => {
    const notice = form.querySelector('[data-user-professional-match]');
    form.querySelectorAll('[data-user-professional-details]').forEach((container) => {
        container.hidden = matched;
        container.querySelectorAll('input, select, textarea').forEach((field) => {
            // Deshabilitar los datos ya guardados evita exigirlos en el navegador y evita enviarlos como una segunda fuente de identidad.
            field.disabled = matched;
        });
    });
    if (notice) notice.hidden = !matched;
};

export const resolvePersonIdentityField = (form, key) => {
    const markedField = [...form.elements].find((candidate) =>
        candidate.dataset?.personField === key
    );
    if (markedField) return markedField;

    const hasMarkedIdentityFields = form.querySelector('[data-person-identity-field], [data-patient-identity-field]');
    if (hasMarkedIdentityFields) return null;

    return [...form.elements].find((candidate) => candidate.name === key)
        || form.elements.namedItem?.(key)
        || null;
};

const fillFields = (form, record) => {
    for (const key of [
        'nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono',
        'direccion', 'comuna', 'sexo_registral', 'prevision',
        'contacto_emergencia_nombre', 'contacto_emergencia_telefono',
        'tipo_profesional', 'vinculo',
    ]) {
        const field = resolvePersonIdentityField(form, key);
        const value = record[key];
        if (!field || value === null || value === undefined) continue;

        field.value = value;
        field.dispatchEvent(new Event('input', { bubbles: true }));
        field.dataset.personAutofilled = 'true';
        field.dispatchEvent(new Event('change', { bubbles: true }));
    }
};

const duplicateMessage = (type) => ({
    usuarios: 'Ya existe una cuenta de usuario con este RUT.',
    personal_salud: 'Ya existe un registro de personal de salud con este RUT.',
    pacientes: 'El paciente ya existe. Sus datos permanentes quedan bloqueados; abre la ficha para revisar o agrega un nuevo ingreso.',
}[type] || 'Este RUT ya está registrado en este módulo.');

export const initializePersonLookup = () => {
    document.querySelectorAll('[data-person-lookup]').forEach((form) => {
        const rutInput = form.querySelector('[data-person-rut]');
        const status = form.querySelector('[data-person-lookup-status]');
        const existingActions = form.querySelector('[data-person-existing-actions]');
        const fileLink = existingActions?.querySelector('[data-person-file-link]');
        const intakeLink = existingActions?.querySelector('[data-person-intake-link]');
        const siteInput = form.querySelector('[name="sede_id"]');
        const submit = form.querySelector('[type="submit"]');
        if (!rutInput || !status || !submit) return;

        let timer;
        let controller;
        let requestId = 0;
        const originalButtonDisabled = submit.disabled;

        const verifyRut = (immediate = false) => {
            window.clearTimeout(timer);
            controller?.abort();
            requestId += 1;
            clearAutofilledFields(form);
            setProfessionalIdentityMode(form, false);
            rutInput.setCustomValidity('');
            submit.disabled = originalButtonDisabled;
            status.textContent = '';
            status.classList.remove('field-error');
            rutInput.setAttribute('aria-invalid', 'false');
            if (existingActions) existingActions.hidden = true;
            if (fileLink) {
                fileLink.removeAttribute('href');
                fileLink.hidden = true;
            }
            if (intakeLink) {
                intakeLink.removeAttribute('href');
                intakeLink.hidden = true;
            }

            const rut = window.limpiarRut(rutInput.value);
            if (!window.validarRut(rut)) return;

            const selectedSiteLookupUrl = siteInput?.selectedOptions?.[0]?.dataset.personLookupUrl;
            const lookupUrl = siteInput ? selectedSiteLookupUrl : form.dataset.personLookupUrl;
            if (!lookupUrl) {
                status.textContent = 'Selecciona una sede para buscar personal.';
                return;
            }

            const currentRequestId = requestId;
            submit.disabled = true;
            status.textContent = 'Verificando RUT…';
            timer = window.setTimeout(async () => {
                controller = new AbortController();
                try {
                    const url = new URL(lookupUrl, window.location.origin);
                    url.searchParams.set('rut', rut);
                    url.searchParams.set('tipo', form.dataset.personType);
                    if (form.hasAttribute('data-person-create-site')) {
                        url.searchParams.set('sede_creacion', '1');
                    }

                    const response = await fetch(url, {
                        headers: { Accept: 'application/json' },
                        signal: controller.signal,
                    });
                    if (!response.ok) throw new Error('No se pudo verificar el RUT.');
                    const { records } = await response.json();
                    if (!form.isConnected || currentRequestId !== requestId) return;

                    const type = form.dataset.personType;
                    const duplicate = type !== 'personas_autorizadas' && Boolean(records[type]);
                    const record = type === 'usuarios'
                        ? (records.usuarios || records.personal_salud)
                        : (records[type]
                            || records.personal_salud
                            || records.usuarios
                            || records.pacientes
                            || records.personas_autorizadas);
                    if (record) fillFields(form, record);

                    if (duplicate) {
                        submit.disabled = true;
                        rutInput.setCustomValidity(duplicateMessage(type));
                        status.textContent = duplicateMessage(type);
                        status.classList.add('field-error');
                        rutInput.setAttribute('aria-invalid', 'true');
                        form.querySelectorAll('[data-person-identity-field], [data-patient-identity-field]').forEach((field) => {
                            field.classList.add('person-identity-locked');
                            if (field.tagName === 'SELECT') field.disabled = true;
                            else field.readOnly = true;
                        });
                        if (form.hasAttribute('data-person-create-site')) {
                            form.querySelectorAll('[data-person-identity-field]').forEach((field) => {
                                field.classList.add('person-identity-locked');
                                if (field.tagName === 'SELECT') field.disabled = true;
                                else field.readOnly = true;
                            });
                            form.querySelectorAll('[data-person-password-field]').forEach((field) => {
                                field.disabled = true;
                                field.value = '';
                            });
                        }
                        if (type === 'pacientes') {
                            form.querySelectorAll('[data-patient-identity-field]').forEach((field) => {
                                if (!field.dataset.personAutofilled) field.value = '';
                                field.classList.add('patient-identity-locked');
                                if (field.tagName === 'SELECT') field.disabled = true;
                                else field.readOnly = true;
                            });
                            if (record.file_url && fileLink) {
                                fileLink.href = record.file_url;
                                fileLink.hidden = false;
                                existingActions.hidden = false;
                            }
                            if (record.intake_url && intakeLink) {
                                intakeLink.href = record.intake_url;
                                intakeLink.hidden = false;
                                existingActions.hidden = false;
                            }
                        }
                        return;
                    }

                    if (type === 'personas_autorizadas' && records.personas_autorizadas) {
                        form.querySelectorAll('[data-person-identity-field], [data-patient-identity-field]').forEach((field) => {
                            field.classList.add('person-identity-locked');
                            if (field.tagName === 'SELECT') field.disabled = true;
                            else field.readOnly = true;
                        });
                        submit.disabled = originalButtonDisabled;
                        status.classList.remove('field-error');
                        rutInput.setAttribute('aria-invalid', 'false');
                        status.textContent = 'Persona autorizada encontrada. Los datos permanentes están bloqueados; completa únicamente el vínculo con el paciente.';
                        return;
                    }

                    if (type === 'usuarios' && records.personal_salud) {
                        if (records.personal_salud.tiene_cuenta) {
                            submit.disabled = true;
                            rutInput.setCustomValidity('Este registro de personal ya tiene una cuenta asociada.');
                            status.textContent = 'El personal encontrado ya tiene una cuenta vinculada.';
                            return;
                        }

                        // El servidor toma estos datos de la ficha; se ocultan para que el gerente solo defina el acceso.
                        setProfessionalIdentityMode(form, true);
                        submit.disabled = originalButtonDisabled;
                        status.textContent = 'Personal encontrado en esta sede. La cuenta quedará vinculada automáticamente por RUT.';
                        return;
                    }

                    if (type === 'personal_salud' && records.usuarios) {
                        submit.disabled = originalButtonDisabled;
                        status.textContent = 'Ya existe una cuenta para este RUT en la sede. El personal se vinculará automáticamente al guardar.';
                        return;
                    }

                    submit.disabled = originalButtonDisabled;
                    status.textContent = record
                        ? 'Datos encontrados y completados. Verifica la información antes de guardar.'
                        : 'No se encontraron datos registrados para este RUT.';
                } catch (error) {
                    if (error.name === 'AbortError') return;
                    console.error(error);
                    if (currentRequestId !== requestId) return;
                    submit.disabled = originalButtonDisabled;
                    status.textContent = 'No fue posible verificar el RUT. El servidor validará el registro antes de guardarlo.';
                }
            }, immediate ? 0 : 300);
        };

        rutInput.addEventListener('input', () => verifyRut());
        siteInput?.addEventListener('change', () => verifyRut(true));

        if (form.hasAttribute('data-person-lookup-on-load') && rutInput.value.trim() !== '') {
            verifyRut(true);
        }
    });
};
