// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
// Valida y normaliza los RUT ingresados en formularios.
const cleanRut = (rut) /* Conserva solo los caracteres válidos del RUT. */ => String(rut ?? '').replace(/[\s.-]/g, '').toUpperCase();
const formatRut = (rut) => {
    const normalizedRut = cleanRut(rut);
    if (!/^\d{1,8}[0-9K]?$/.test(normalizedRut)) return String(rut ?? '');

    const hasVerifier = normalizedRut.length > 8
        || (normalizedRut.length === 8 && isValidRut(normalizedRut));
    const body = hasVerifier ? normalizedRut.slice(0, -1) : normalizedRut;
    const formattedBody = body.replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    return hasVerifier ? `${formattedBody}-${normalizedRut.slice(-1)}` : formattedBody;
};

// Comprueba el formato y el dígito verificador del RUT.
const isValidRut = (rut) => {
    const normalizedRut = cleanRut(rut);
    if (!/^\d{7,8}[0-9K]$/.test(normalizedRut)) return false;

    const body = normalizedRut.slice(0, -1);
    let sum = 0;
    let weight = 2;
    for (let index = body.length - 1; index >= 0; index -= 1) {
        sum += Number(body[index]) * weight;
        weight = weight === 7 ? 2 : weight + 1;
    }
    const modulo = sum % 11;
    const verifier = modulo === 0 ? '0' : modulo === 1 ? 'K' : String(11 - modulo);
    return verifier === normalizedRut.slice(-1);
};

// Solo para buscadores. Los formularios de registro siguen exigiendo el RUT válido.
export const personSearchTerm = (value, delay) => {
    const term = value.trim();
    if (!/^[\d\s.Kk-]+$/.test(term)) return { term, delay };
    const rut = cleanRut(term);
    if (!isValidRut(rut)) {
        if (!/^\d{6,8}$/.test(rut) || term.includes('-')) return null;
        return { term: rut, delay: 600, prefix: true };
    }
    // Ocho cifras pueden ser un RUT corto válido o el inicio de uno de nueve.
    return { term: rut, delay: /^\d{8}$/.test(rut) ? 800 : delay };
};

// Activa la validación de RUT en los formularios.
export const initializeRutValidation = () => {
    window.limpiarRut = cleanRut;
    window.validarRut = isValidRut;

    document.querySelectorAll('[data-rut-input], input[name="rut"], input[name$="_rut"], [data-rut-search-input]').forEach((input) => {
        if (input.dataset.rutInitialized) return;
        input.dataset.rutInitialized = 'true';
        const formatRutField = () => {
            if (!input.matches('[data-rut-input]')
                && !/^[\d\s.-]*[0-9Kk]?$/i.test(input.value)) return;
            input.value = formatRut(input.value);
        };
        const shouldValidate = input.matches('[data-rut-input], input[name="rut"], input[name$="_rut"]')
            && input.type !== 'hidden';
        const error = document.getElementById(input.getAttribute('aria-describedby'));
        // Valida el campo y actualiza sus mensajes de accesibilidad.
        const validateRutField = () => {
            if (!shouldValidate || input.matches(':disabled')) return true;
            const value = input.value.trim();
            const valid = value === '' ? !input.required : isValidRut(value);
            input.setCustomValidity(valid ? '' : 'El RUT ingresado no es válido.');
            input.setAttribute('aria-invalid', valid ? 'false' : 'true');
            if (error) error.textContent = valid ? '' : 'Ingresa un RUT válido, incluyendo su dígito verificador.';
            return valid;
        };

        input.addEventListener('input', () => {
            formatRutField();
            validateRutField();
        });
        input.addEventListener('blur', ()  => {
            formatRutField();
            validateRutField();
        });
        input.form?.addEventListener('submit', (event)  => {
            if (input.matches(':disabled')) return;
            if (!validateRutField()) {
                event.preventDefault();
                input.reportValidity();
                input.focus();
            } else {
                input.value = cleanRut(input.value);
            }
        });
    });
};
