// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
const MAX_DATE = '9999-12-31';
const MAX_DATE_TIME = '9999-12-31T23:59';
const DATE_INPUT_TYPES = ['date', 'datetime-local'];
const YEAR_PREFIX = /^([+-]?)(\d+)(-.*)$/;
let delegatedListenersInitialized = false;

const constrainDateInput = (input) => {
    const maximum = input.type === 'datetime-local' ? MAX_DATE_TIME : MAX_DATE;
    if (!input.max || input.max > maximum) input.max = maximum;
};

const isDateInput = (input) => input instanceof HTMLInputElement && DATE_INPUT_TYPES.includes(input.type);

const enforceFourDigitYear = (input) => {
    const match = input.value.match(YEAR_PREFIX);
    if (!match || match[2].length <= 4) return;

    // Extended ISO years start with a plus sign; remove it when truncating so the date field keeps a valid four-digit year.
    input.value = match[2].slice(0, 4) + match[3];
};

const initializeFourDigitDateEntries = () => {
    document.querySelectorAll('[data-four-digit-date-entry]').forEach((entry) => {
        if (entry.dataset.dateEntryInitialized === 'true') return;

        const display = entry.querySelector('[data-four-digit-date-display]');
        const picker = entry.querySelector('[data-four-digit-date-picker]');
        const value = entry.querySelector('[data-four-digit-date-value]');
        const pickerButton = entry.querySelector('[data-open-four-digit-date-picker]');
        if (!(display instanceof HTMLInputElement)
            || !(picker instanceof HTMLInputElement)
            || !(value instanceof HTMLInputElement)
            || !(pickerButton instanceof HTMLButtonElement)) return;

        entry.dataset.dateEntryInitialized = 'true';
        // A fixed-width text field blocks extra year digits; the paired native date field keeps calendar picking and ISO submission.
        const setDisplayFromIso = (isoDate) => {
            const match = isoDate.match(/^(\d{4})-(\d{2})-(\d{2})$/);
            if (!match) return false;

            display.value = `${match[3]}-${match[2]}-${match[1]}`;
            value.value = isoDate;
            picker.value = isoDate;

            return true;
        };

        const validateDisplay = () => {
            const digitsBeforeCursor = display.value.slice(0, display.selectionStart ?? display.value.length).replace(/\D/g, '').length;
            const digits = display.value.replace(/\D/g, '').slice(0, 8);
            let formatted = digits.slice(0, 2);
            if (digits.length > 2) formatted += `-${digits.slice(2, 4)}`;
            if (digits.length > 4) formatted += `-${digits.slice(4, 8)}`;
            display.value = formatted;

            let cursor = 0;
            let countedDigits = 0;
            while (cursor < formatted.length && countedDigits < digitsBeforeCursor) {
                if (/\d/.test(formatted[cursor])) countedDigits += 1;
                cursor += 1;
            }
            display.setSelectionRange(cursor, cursor);

            const match = formatted.match(/^(\d{2})-(\d{2})-(\d{4})$/);
            if (!match) {
                value.value = '';
                picker.value = '';
                display.setCustomValidity(formatted ? 'Ingresa la fecha completa como dd-mm-aaaa.' : '');

                return;
            }

            const [, day, month, year] = match;
            const isoDate = `${year}-${month}-${day}`;
            const parsedDate = new Date(`${isoDate}T00:00:00Z`);
            const isValidDate = !Number.isNaN(parsedDate.valueOf())
                && parsedDate.toISOString().slice(0, 10) === isoDate;
            if (!isValidDate || isoDate < picker.min) {
                value.value = '';
                picker.value = '';
                display.setCustomValidity(isValidDate
                    ? 'La fecha de preparación debe ser hoy o posterior.'
                    : 'Ingresa una fecha válida.');

                return;
            }

            value.value = isoDate;
            picker.value = isoDate;
            display.setCustomValidity('');
        };

        if (!setDisplayFromIso(value.value)) value.value = '';
        picker.addEventListener('change', () => {
            if (!setDisplayFromIso(picker.value)) return;
            display.setCustomValidity('');
        });
        display.addEventListener('input', validateDisplay);
        display.addEventListener('blur', validateDisplay);
        validateDisplay();
        pickerButton.addEventListener('click', () => {
            if (typeof picker.showPicker === 'function') picker.showPicker();
            else {
                picker.focus();
                picker.click();
            }
        });
    });
};

export const initializeDateInputs = () => {
    document.querySelectorAll('input[type="date"], input[type="datetime-local"]').forEach(constrainDateInput);
    initializeFourDigitDateEntries();

    if (!delegatedListenersInitialized) {
        document.addEventListener('focusin', (event) => {
            const input = event.target;
            if (isDateInput(input)) constrainDateInput(input);
        });

        ['input', 'change'].forEach((eventName) => {
            document.addEventListener(eventName, (event) => {
                const input = event.target;
                if (!isDateInput(input)) return;

                constrainDateInput(input);
                enforceFourDigitYear(input);
            });
        });
        delegatedListenersInitialized = true;
    }
};
