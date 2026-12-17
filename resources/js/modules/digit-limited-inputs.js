// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeDigitLimitedInputs = () => {
    document.querySelectorAll('[data-digit-limit]').forEach((input) => {
        const digitLimit = Number.parseInt(input.dataset.digitLimit ?? '', 10);
        if (!Number.isInteger(digitLimit) || digitLimit < 1) return;

        const allowDecimal = input.hasAttribute('data-allow-decimal');
        const numericMaximum = Number.parseInt(input.dataset.numericMax ?? '', 10);
        const hasNumericMaximum = Number.isInteger(numericMaximum) && numericMaximum >= 0;
        let lastValidValue = '';
        const limitValue = () => {
            const raw = input.value.replace(',', '.');
            let value = '';
            let digits = 0;
            let decimalSeen = false;

            for (const character of raw) {
                if (/\d/.test(character)) {
                    if (digits < digitLimit) {
                        value += character;
                        digits += 1;
                    }
                } else if (allowDecimal && character === '.' && !decimalSeen) {
                    value += character;
                    decimalSeen = true;
                }
            }

            // Keep the last valid value so users cannot type or paste an integer above a field-specific maximum.
            if (hasNumericMaximum && value !== '' && (!/^\d+$/.test(value) || Number(value) > numericMaximum)) {
                input.value = lastValidValue;
                return;
            }

            input.value = value;
            lastValidValue = value;
        };

        input.addEventListener('input', limitValue);
        input.addEventListener('blur', () => {
            if (allowDecimal && input.value.endsWith('.')) input.value = input.value.slice(0, -1);
        });
        limitValue();
    });
};
