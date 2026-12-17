// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const clearAutofilledFields = (form) => {
    form.querySelectorAll('[data-staff-locked]').forEach((field) => {
        field.disabled = false;
        field.classList.remove('person-identity-locked');
        field.querySelectorAll('[data-staff-option]').forEach((option) => option.remove());
        field.value = field.dataset.staffLocked;
        delete field.dataset.staffLocked;
    });
    form.querySelectorAll('[data-patient-identity-field], [data-person-identity-field]').forEach((field) => {
        field.readOnly = false;
        field.disabled = false;
        field.classList.remove('patient-identity-locked', 'person-identity-locked');
    });
    form.querySelectorAll('[data-person-autofilled]').forEach((field) => {
        if (field.type === 'checkbox') field.checked = false;
        else field.value = '';
        field.dispatchEvent(new Event('change', { bubbles: true }));
        delete field.dataset.personAutofilled;
    });
    form.querySelectorAll('[data-person-password-field]').forEach((field) => {
        field.disabled = false;
        field.readOnly = false;
        field.value = '';
    });
};

const showRegisteredStaff = (form, staff) => {
    // Los datos de la ficha reemplazan incluso valores nulos o ingresados para otro RUT.
    form.querySelectorAll('[data-person-identity-field]').forEach((field) => {
        if (!field.dataset.personAutofilled) field.value = '';
    });
    for (const key of ['tipo_profesional', 'especialidad', 'sede_public_id']) {
        const field = form.elements.namedItem(key);
        if (!field) continue;
        field.dataset.staffLocked = key === 'sede_public_id' ? field.value : '';
        const value = staff[key] ?? '';
        if (field instanceof HTMLSelectElement && value && ![...field.options].some((option) => option.value === value)) {
            const option = new Option(key === 'sede_public_id' ? staff.sede_nombre : value, value);
            option.dataset.staffOption = 'true';
            field.add(option);
        }
        // No emitir change en la sede, ya que iniciaría otra consulta del mismo RUT.
        field.value = value;
        field.disabled = true;
        field.classList.add('person-identity-locked');
    }
};

const setProfessionalIdentityMode = (form, matched, unavailable = false) => {
    const notice = form.querySelector('[data-user-professional-match]');
    form.querySelectorAll('[data-user-professional-details]').forEach((container) => {
        container.hidden = unavailable;
        container.querySelectorAll('input, select, textarea').forEach((field) => {
            // Se muestra la ficha, pero solo el servidor aporta la identidad al crear la cuenta.
            field.disabled = matched || unavailable;
            field.classList.toggle('person-identity-locked', matched);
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

export const resolveLookupRecord = (type, records, conflict, staffIdentity) => {
    // El conflicto impide guardar, pero la ficha autorizada sigue siendo válida para mostrar.
    if (type === 'usuarios') return records.usuarios || records.personal_salud || (conflict && staffIdentity);
    if (conflict) return records[type];
    return records[type] || records.personal_salud || records.usuarios || records.pacientes || records.personas_autorizadas;
};

const fillFields = (form, record) => {
    for (const key of [
        'nombre', 'apellidoPaterno', 'apellidoMaterno', 'fecha_nacimiento', 'telefono',
        'direccion', 'comuna', 'sexo_registral', 'prevision', 'email', 'email_consent',
        'contacto_emergencia_nombre', 'contacto_emergencia_telefono',
        'tipo_profesional', 'vinculo',
    ]) {
        const field = resolvePersonIdentityField(form, key);
        const value = record[key];
        if (!field || value === null || value === undefined) continue;

        if (field.type === 'checkbox') field.checked = value === true;
        else field.value = value;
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
        const staffSite = form.querySelector('[name="sede_public_id"]');
        const submit = form.querySelector('[type="submit"]');
        if (!rutInput || !status || !submit || form.dataset.personLookupInitialized) return;
        form.dataset.personLookupInitialized = 'true';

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
                const currentController = new AbortController();
                controller = currentController;
                const timeout = window.setTimeout(() => currentController.abort(), 15000);
                try {
                    const url = new URL(lookupUrl, window.location.origin);
                    url.searchParams.set('rut', rut);
                    url.searchParams.set('tipo', form.dataset.personType);
                    if (staffSite?.value) url.searchParams.set('sede_public_id', staffSite.value);
                    if (form.hasAttribute('data-person-create-site')) {
                        url.searchParams.set('sede_creacion', '1');
                    }

                    const response = await fetch(url, {
                        headers: { Accept: 'application/json' },
                        signal: currentController.signal,
                    });
                    if (!response.ok) throw new Error('No se pudo verificar el RUT.');
                    const { records, conflict, staffIdentity } = await response.json();
                    if (!form.isConnected || currentRequestId !== requestId) return;

                    const type = form.dataset.personType;
                    const duplicate = type !== 'personas_autorizadas' && (conflict || records[type]);
                    const record = resolveLookupRecord(type, records, conflict, staffIdentity);
                    if (type === 'usuarios' && (record || duplicate)) {
                        form.querySelectorAll('[data-user-professional-details] [data-person-identity-field]')
                            .forEach((field) => { field.value = ''; });
                    }
                    if (record) fillFields(form, record);

                    if (duplicate) {
                        submit.disabled = true;
                        const message = conflict || duplicateMessage(type);
                        rutInput.setCustomValidity(message);
                        status.textContent = message;
                        status.classList.add('field-error');
                        rutInput.setAttribute('aria-invalid', 'true');
                        if (type === 'usuarios' && !record) {
                            setProfessionalIdentityMode(form, false, true);
                        }
                        if (type === 'personal_salud' && records.personal_salud) {
                            showRegisteredStaff(form, records.personal_salud);
                        }
                        form.querySelectorAll('[data-person-identity-field], [data-patient-identity-field]').forEach((field) => {
                            field.classList.add('person-identity-locked');
                            if (field.tagName === 'SELECT' || field.type === 'checkbox') field.disabled = true;
                            else field.readOnly = true;
                        });
                        if (form.hasAttribute('data-person-create-site')) {
                            form.querySelectorAll('[data-person-password-field]').forEach((field) => {
                                field.disabled = true;
                                field.value = '';
                            });
                        }
                        if (type === 'pacientes') {
                            form.querySelectorAll('[data-patient-identity-field]').forEach((field) => {
                                if (!field.dataset.personAutofilled) {
                                    if (field.type === 'checkbox') field.checked = false;
                                    else field.value = '';
                                }
                                field.classList.add('patient-identity-locked');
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
                    if (!form.isConnected || currentRequestId !== requestId) return;
                    if (error.name !== 'AbortError') console.error(error);
                    submit.disabled = originalButtonDisabled;
                    status.textContent = 'No fue posible verificar el RUT. El servidor validará el registro antes de guardarlo.';
                } finally {
                    window.clearTimeout(timeout);
                }
            }, immediate ? 0 : 300);
        };

        rutInput.addEventListener('input', () => verifyRut());
        // El validador de formato se ejecuta también al perder el foco.
        rutInput.addEventListener('blur', () => {
            if (status.classList.contains('field-error')) {
                rutInput.setCustomValidity(status.textContent);
                rutInput.setAttribute('aria-invalid', 'true');
            }
        });
        siteInput?.addEventListener('change', () => verifyRut(true));
        staffSite?.addEventListener('change', () => verifyRut(true));

        if (form.hasAttribute('data-person-lookup-on-load') && rutInput.value.trim() !== '') {
            verifyRut(true);
        }
    });
};
