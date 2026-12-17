// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
import { personSearchTerm } from './rut-validation.js';

let dismissalHandlerInitialized = false;

export const initializePatientSearch = () /* Callback que procesa el paso actual. */ => {
    if (!dismissalHandlerInitialized) {
        document.addEventListener('click', (event) => {
            if (event.target.closest('.patient-picker-control')) return;
            document.querySelectorAll('[data-patient-search-url]').forEach((input) => {
                input.dispatchEvent(new Event('patient-search:close'));
            });
        });
        dismissalHandlerInitialized = true;
    }

    document.querySelectorAll('[data-patient-search-url]').forEach((input)  => {
        if (input.dataset.patientSearchInitialized === 'true') return;

        const patientValue = document.getElementById(input.dataset.patientValueTarget);
        const results = document.getElementById(input.getAttribute('aria-controls'));
        if (!patientValue || !results) return;
        const help = document.getElementById(`${input.id}-help`);
        const selectedRutOnly = input.dataset.patientSelectedRutOnly === 'true';
        const selectUrlField = input.dataset.patientSelectUrlField;
        const defaultHelpText = help?.textContent ?? '';
        const selectedHelpText = 'Paciente seleccionado. Para cambiarlo, busca otro y selecciónalo.';
        const updateHelpText = (text) => {
            if (help) help.textContent = text;
        };
        const updatePrescriptionFormAction = () => {
            const form = patientValue.closest('[data-prescription-form]');
            if (form) form.action = patientValue.dataset.prescriptionStoreUrl || form.dataset.fallbackAction;
        };

        let timer;
        let controller;
        let currentTerm;
        let prefixMatches;
        let activeIndex = -1;

        const closeResults = () => {
            window.clearTimeout(timer);
            controller?.abort();
            currentTerm = null;
            prefixMatches = null;
            results.replaceChildren();
            results.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
            activeIndex = -1;
        };
        input.dataset.patientSearchInitialized = 'true';
        input.addEventListener('patient-search:close', closeResults);
        const showMessage = (message) => {
            results.replaceChildren();
            const element = document.createElement('div');
            element.className = 'search-result-message';
            element.setAttribute('role', 'status');
            element.textContent = message;
            results.append(element);
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };
        const choosePatient = (patient) => {
            if (selectUrlField) {
                const url = patient[selectUrlField];
                if (typeof url !== 'string' || url === '') {
                    showMessage('No es posible abrir el ingreso de este paciente.');
                    return;
                }
                const navigationEvent = new CustomEvent('app:navigate', {
                    cancelable: true,
                    detail: { url },
                });
                document.dispatchEvent(navigationEvent);
                if (!navigationEvent.defaultPrevented) window.location.assign(url);
                return;
            }

            input.value = selectedRutOnly ? patient.rut : `${patient.nombre_completo} · ${patient.rut}`;
            patientValue.value = patient.rut;
            if (patient.dispensation_options_url) {
                patientValue.dataset.dispensationOptionsUrl = patient.dispensation_options_url;
            } else {
                delete patientValue.dataset.dispensationOptionsUrl;
            }
            if (patient.dispensation_store_url) {
                patientValue.dataset.dispensationStoreUrl = patient.dispensation_store_url;
            } else {
                delete patientValue.dataset.dispensationStoreUrl;
            }
            if (patient.prescription_store_url) {
                patientValue.dataset.prescriptionStoreUrl = patient.prescription_store_url;
            } else {
                delete patientValue.dataset.prescriptionStoreUrl;
            }
            updatePrescriptionFormAction();
            input.setCustomValidity('');
            updateHelpText(selectedHelpText);
            closeResults();
            patientValue.dispatchEvent(new Event('change', { bubbles: true }));
            patientValue.dispatchEvent(new CustomEvent('patient:selected', { detail: patient, bubbles: true }));
        };

        const renderPatients = (patients) => {
            results.replaceChildren();
            if (patients.length === 0) {
                showMessage('No se encontraron pacientes activos.');
                return;
            }

            patients.forEach((patient, index)  => {
                const option = document.createElement('button');
                option.type = 'button';
                option.className = 'search-result patient-search-result';
                option.id = `${input.id}-option-${index}`;
                option.setAttribute('role', 'option');
                option.setAttribute('aria-selected', 'false');
                const name = document.createElement('strong');
                name.textContent = patient.nombre_completo;
                const rut = document.createElement('small');
                rut.textContent = patient.rut;
                option.append(name, rut);
                option.addEventListener('click', ()  => choosePatient(patient));
                results.append(option);
            });
            results.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        };

        input.addEventListener('input', () => {
            const search = personSearchTerm(input.value, 250);
            if (search && search.term === currentTerm) return;
            const previous = prefixMatches;
            closeResults();
            updateHelpText(defaultHelpText);
            if (patientValue.value) {
                patientValue.value = '';
                delete patientValue.dataset.dispensationOptionsUrl;
                delete patientValue.dataset.dispensationStoreUrl;
                delete patientValue.dataset.prescriptionStoreUrl;
                updatePrescriptionFormAction();
                patientValue.dispatchEvent(new Event('change', { bubbles: true }));
            }
            input.setCustomValidity(input.required || input.value.trim() ? 'Selecciona un paciente de los resultados.' : '');
            if (!search) {
                updateHelpText('Ingresa al menos seis dígitos del RUT. Si está completo, revisa el dígito verificador.');
                return;
            }
            const { term, delay } = search;
            if (term.length < 2) return;
            currentTerm = term;
            if (search.prefix && previous && term.startsWith(previous.term)) {
                prefixMatches = previous;
                renderPatients(previous.patients.filter((patient) => patient.rut.startsWith(term)));
                return;
            }

            timer = window.setTimeout(async () /* Ejecuta la acción al finalizar la espera. */ => {
                if (!input.isConnected) return;
                controller = new AbortController();
                const { signal } = controller;
                showMessage('Buscando pacientes…');
                try {
                    const url = new URL(input.dataset.patientSearchUrl, window.location.origin);
                    url.searchParams.set('q', term);
                    const response = await fetch(url, {
                        headers: { Accept: 'application/json' },
                        signal,
                    });
                    if (!response.ok) throw new Error('No se pudo completar la búsqueda de pacientes.');
                    const patients = await response.json();
                    if (!input.isConnected || signal.aborted) return;
                    // Si se alcanzó el límite del servidor podría haber más coincidencias.
                    if (search.prefix && patients.length < 10) prefixMatches = { term, patients };
                    renderPatients(patients);
                } catch (error) {
                    if (signal.aborted || !input.isConnected) return;
                    currentTerm = null;
                    console.error(error);
                    showMessage('No se pudo buscar. Intenta nuevamente.');
                }
            }, delay);
        });

        input.addEventListener('keydown', (event)  => {
            const options = [...results.querySelectorAll('[role="option"]')];
            if (event.key === 'Escape') {
                closeResults();
                return;
            }
            if (options.length === 0 || !['ArrowDown', 'ArrowUp', 'Enter'].includes(event.key)) return;
            if (event.key === 'Enter') {
                event.preventDefault();
                options[activeIndex >= 0 ? activeIndex : 0].click();
                return;
            }

            event.preventDefault();
            activeIndex = (activeIndex + (event.key === 'ArrowDown' ? 1 : -1) + options.length) % options.length;
            options.forEach((option, index)  => option.setAttribute('aria-selected', String(index === activeIndex)));
            const activeOption = options[activeIndex];
            input.setAttribute('aria-activedescendant', activeOption.id);
            activeOption.scrollIntoView({ block: 'nearest' });
        });

        if (patientValue.value) {
            input.setCustomValidity('');
            updateHelpText(selectedHelpText);
        }
    });
};
