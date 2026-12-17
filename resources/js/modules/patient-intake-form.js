// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializePatientIntakeForm = () => {
    const form = document.querySelector('[data-patient-intake-form]');
    if (!form || form.dataset.intakeInitialized) return;

    const rutInput = form.querySelector('[data-intake-rut]');
    const patientPublicId = form.querySelector('[data-intake-patient-public-id]');
    const sections = form.querySelector('[data-intake-form-sections]');
    const submitButton = form.querySelector('[data-intake-submit]');
    const status = form.querySelector('[data-intake-prefill-status]');
    if (!rutInput || !patientPublicId || !sections || !submitButton || !status) return;
    form.dataset.intakeInitialized = 'true';

    const dependentFields = [...form.querySelectorAll('[data-intake-dependent]')];
    const patientFields = [...form.querySelectorAll('[data-intake-patient-field]')];
    const demographicFields = [...form.querySelectorAll('[data-intake-demographic-field]')];
    const lockedHelp = form.querySelector('[data-intake-locked-help]');
    const newPatientHelp = form.querySelector('[data-intake-new-patient-help]');
    const permissionNote = form.querySelector('[data-intake-create-permission-note]');
    const canCreatePatient = form.dataset.canCreatePatient === 'true';
    const preserveOldInput = form.dataset.hasOldInput === 'true';
    const preserveOldDemographics = form.dataset.hasOldDemographics === 'true';
    let lookupController;
    let lookupTimer;
    let lookupRut;

    const setActive = (active) => {
        sections.hidden = !active;
        submitButton.disabled = !active;
        dependentFields.forEach((field) => {
            if (!active) {
                field.disabled = true;
                return;
            }

            if (field.hasAttribute('data-detail-field')) {
                const group = field.closest('[data-detail-for]');
                field.disabled = !group || group.hidden;
                field.required = Boolean(group && !group.hidden && field.hasAttribute('data-detail-required'));
                return;
            }

            field.disabled = false;
        });
    };

    const setPatientMode = (nextMode) => {
        const existing = nextMode === 'existing';
        const newPatient = nextMode === 'new' && canCreatePatient;
        // Existing demographic values stay disabled; only an authorized new-patient flow can edit them.
        demographicFields.forEach((field) => {
            field.disabled = !newPatient;
        });
        if (lockedHelp) lockedHelp.hidden = !existing;
        if (newPatientHelp) newPatientHelp.hidden = nextMode !== 'new';
        if (permissionNote) permissionNote.hidden = nextMode !== 'not_allowed';
    };

    const questionField = (name) => [...form.elements].find((field) => field.name === name);

    const applyBackgroundQuestions = (questions) => {
        questions.forEach((question) => {
            const answer = questionField(question.answer);
            if (answer) {
                answer.value = question.default ?? '';
                answer.dispatchEvent(new Event('change', { bubbles: true }));
            }
            const detail = questionField(question.field);
            if (detail) detail.value = question.detail ?? '';

            const summaryAnswer = form.querySelector(`[data-intake-summary-answer="${question.answer}"]`);
            if (summaryAnswer) {
                summaryAnswer.textContent = question.default === '1' ? 'Sí' : question.default === '0' ? 'No' : 'Sin registrar';
            }
            const summaryDetail = form.querySelector(`[data-intake-summary-detail="${question.answer}"]`);
            if (summaryDetail) {
                summaryDetail.textContent = question.default === '1' && question.detail
                    ? `${question.detail_label}: ${question.detail}`
                    : '';
            }
        });
    };

    const clearPatientFields = () => {
        patientFields.forEach((field) => {
            field.value = '';
        });
    };

    const clearReasonFields = () => {
        ['tipo_atencion', 'motivo_consulta', 'sintomas_principales', 'inicio_sintomas'].forEach((name) => {
            const field = questionField(name);
            if (field) field.value = '';
        });
        const companion = questionField('acompanante');
        if (companion) companion.value = '0';
    };

    const clearBackgroundQuestions = () => {
        applyBackgroundQuestions([...form.querySelectorAll('[data-detail-toggle]')].map((answer) => {
            const detail = form.querySelector(`[data-detail-for="${answer.name}"] [data-detail-field]`);
            return { answer: answer.name, field: detail?.name, default: '', detail: '' };
        }));
        form.querySelectorAll('[data-intake-summary-answer]').forEach((answer) => {
            answer.textContent = 'Sin registrar';
        });
        form.querySelectorAll('[data-intake-summary-detail]').forEach((detail) => {
            detail.textContent = '';
        });
    };

    const calculateAge = () => {
        const birthField = questionField('fecha_nacimiento');
        const birthDate = birthField?.value;
        const ageField = form.querySelector('[data-intake-patient-field="edad"]');
        if (!ageField) return;
        if (!birthDate) {
            ageField.value = '';
            return;
        }

        if ((birthField?.min && birthDate < birthField.min)
            || (birthField?.max && birthDate > birthField.max)) {
            ageField.value = 'Fecha por revisar';
            return;
        }

        // Age is derived from birth date so it cannot drift as the patient gets older.
        const birth = new Date(`${birthDate}T00:00:00`);
        if (Number.isNaN(birth.getTime())) return;
        const today = new Date();
        let years = today.getFullYear() - birth.getFullYear();
        if (today.getMonth() < birth.getMonth()
            || (today.getMonth() === birth.getMonth() && today.getDate() < birth.getDate())) years -= 1;
        ageField.value = years >= 0 ? `${years} años` : '';
    };

    const resetForRutChange = () => {
        lookupController?.abort();
        lookupController = null;
        lookupRut = null;
        window.clearTimeout(lookupTimer);
        patientPublicId.value = '';
        form.action = form.dataset.emptyAction;
        // Clear the previous person's values before the newly entered RUT is resolved.
        clearPatientFields();
        clearReasonFields();
        clearBackgroundQuestions();
        const preference = questionField('atencion_preferente_estado');
        if (preference) {
            preference.value = 'POR_VERIFICAR';
            preference.dispatchEvent(new Event('change', { bubbles: true }));
        }
        setPatientMode('empty');
        setActive(false);
    };

    const normalizeRut = () => window.limpiarRut?.(rutInput.value) ?? rutInput.value.replace(/[\s.-]/g, '').toUpperCase();
    const isValidRut = () => typeof window.validarRut === 'function' && window.validarRut(rutInput.value);

    const activateNewPatient = (preserveFormValues = false, serverAllowsCreate = true) => {
        patientPublicId.value = '';
        form.action = form.dataset.emptyAction;
        const canCreate = canCreatePatient && serverAllowsCreate;
        setPatientMode(canCreate ? 'new' : 'not_allowed');
        if (!preserveFormValues) {
            clearPatientFields();
            clearReasonFields();
            clearBackgroundQuestions();
        }
        calculateAge();

        if (!canCreate) {
            setActive(false);
            status.textContent = 'No existe una ficha con este RUT. Tu rol no tiene permiso para crear pacientes.';
            return;
        }

        setActive(true);
        status.textContent = 'RUT sin ficha. Completa los datos personales para crear al paciente y registrar su ingreso.';
    };

    const activateExistingPatient = async (prefillUrl, currentController) => {
        const previousPatientPublicId = patientPublicId.value;
        patientPublicId.value = '';
        form.action = form.dataset.emptyAction;
        setPatientMode('loading');
        setActive(false);
        status.textContent = 'RUT encontrado. Cargando los datos de la ficha…';

        try {
            const response = await fetch(prefillUrl, {
                headers: { Accept: 'application/json' },
                signal: currentController.signal,
            });
            if (!response.ok) throw new Error('No se pudieron cargar los datos del paciente.');
            const data = await response.json();
            if (!form.isConnected || currentController !== lookupController) return;

            patientFields.forEach((field) => {
                field.value = data.patient[field.dataset.intakePatientField] ?? '';
            });
            const preference = data.preference ?? {};
            const preferenceState = form.querySelector('[name="atencion_preferente_estado"]');
            const preferenceType = form.querySelector('[name="atencion_preferente_tipo"]');
            const preferenceReason = form.querySelector('[name="atencion_preferente_fundamento"]');
            if (preferenceState) {
                preferenceState.value = preference.estado || 'POR_VERIFICAR';
                preferenceState.dispatchEvent(new Event('change', { bubbles: true }));
            }
            if (preferenceType) preferenceType.value = preference.tipo || '';
            if (preferenceReason) preferenceReason.value = preference.fundamento || '';
            rutInput.value = data.patient.rut ?? rutInput.value;
            patientPublicId.value = data.patient.public_id;
            form.action = data.store_url;

            const samePatient = previousPatientPublicId === data.patient.public_id;
            if (!samePatient) clearReasonFields();
            if (!samePatient || !preserveOldInput) applyBackgroundQuestions(data.background_questions ?? []);

            setPatientMode('existing');
            setActive(true);
            status.textContent = 'Ficha encontrada. Los datos personales están bloqueados; el ingreso se agregará a esta ficha.';
        } catch (error) {
            if (currentController !== lookupController || !form.isConnected) return;
            lookupRut = null;
            console.error(error);
            setPatientMode('empty');
            setActive(false);
            status.textContent = 'No se pudieron cargar los datos de la ficha. Vuelve a ingresar el RUT para intentarlo otra vez.';
        }
    };

    const lookupPatientByRut = async (preserveFormValues = false) => {
        if (!isValidRut()) {
            status.textContent = rutInput.value.trim()
                ? 'Completa un RUT válido para consultar la ficha.'
                : 'Ingresa el RUT completo para comprobar si ya existe una ficha.';
            return;
        }

        // El temporizador, Enter y la pérdida de foco comparten una sola consulta por RUT.
        if (lookupRut === normalizeRut()) return;
        lookupRut = normalizeRut();
        lookupController?.abort();
        lookupController = new AbortController();
        const currentController = lookupController;
        const timeout = window.setTimeout(() => currentController.abort(), 15000);
        status.textContent = 'Buscando el RUT en las fichas de pacientes…';

        try {
            const url = new URL(form.dataset.lookupUrl, window.location.origin);
            url.searchParams.set('rut', normalizeRut());
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: currentController.signal,
            });
            if (!response.ok) throw new Error('No fue posible consultar el RUT.');
            const result = await response.json();
            if (!form.isConnected || currentController !== lookupController) return;

            if (result.status === 'found' && typeof result.prefill_url === 'string') {
                await activateExistingPatient(result.prefill_url, currentController);
                return;
            }
            if (result.status === 'inactive') {
                patientPublicId.value = '';
                setPatientMode('empty');
                setActive(false);
                status.textContent = 'Este RUT tiene una ficha desactivada. Contacta a un administrador para reactivarla.';
                return;
            }
            if (result.status === 'ambiguous') {
                patientPublicId.value = '';
                setPatientMode('empty');
                setActive(false);
                status.textContent = 'Hay más de una ficha con este RUT. Contacta a un administrador para corregir los registros antes de continuar.';
                return;
            }

            activateNewPatient(preserveFormValues, result.can_create === true);
        } catch (error) {
            if (currentController !== lookupController || !form.isConnected) return;
            lookupRut = null;
            console.error(error);
            setPatientMode('empty');
            setActive(false);
            status.textContent = 'No fue posible consultar el RUT. Comprueba tu conexión e inténtalo nuevamente.';
        } finally {
            window.clearTimeout(timeout);
        }
    };

    const handleRutInput = () => {
        resetForRutChange();
        if (isValidRut()) {
            lookupTimer = window.setTimeout(() => lookupPatientByRut(), 350);
            return;
        }
        status.textContent = rutInput.value.trim()
            ? 'Completa un RUT válido para consultar la ficha.'
            : 'Ingresa el RUT completo para comprobar si ya existe una ficha.';
    };

    rutInput.addEventListener('input', handleRutInput);
    rutInput.addEventListener('blur', () => {
        if (!isValidRut()) return;
        window.clearTimeout(lookupTimer);
        lookupPatientByRut();
    });
    rutInput.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || !isValidRut()) return;
        event.preventDefault();
        window.clearTimeout(lookupTimer);
        lookupPatientByRut();
    });
    questionField('fecha_nacimiento')?.addEventListener('change', calculateAge);

    if (patientPublicId.value) {
        lookupRut = normalizeRut();
        setPatientMode('existing');
        setActive(true);
    } else if (preserveOldDemographics && isValidRut()) {
        lookupPatientByRut(true);
    } else {
        setPatientMode('empty');
        setActive(false);
    }
};
