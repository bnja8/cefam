// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const initializeProgramEnrollments = () => {
    document.querySelectorAll('[data-program-enrollment]').forEach((form) => {
        const programSelect = form.querySelector('[data-enrollment-program]');
        const startDate = form.querySelector('[data-enrollment-start]');
        const endDate = form.querySelector('[data-enrollment-end]');
        const productsContainer = form.querySelector('[data-enrollment-products]');
        const feedback = form.querySelector('[data-enrollment-feedback]');
        const optionsUrlTemplate = form.dataset.optionsUrlTemplate;
        const today = form.dataset.today;
        if (!programSelect || !startDate || !endDate || !productsContainer || !feedback || !optionsUrlTemplate) return;
        let optionsController;

        const setFeedback = (message, isError = false) => {
            feedback.textContent = message;
            feedback.hidden = !message;
            feedback.classList.toggle('notice-warning', isError);
            feedback.classList.toggle('notice-info', !isError);
        };

        const updateProductPeriods = () => {
            endDate.min = startDate.value || '';
            if (startDate.value && endDate.value && endDate.value < startDate.value) {
                endDate.value = startDate.value;
            }
            productsContainer.querySelectorAll('[data-enrollment-product-row]').forEach((row) => {
                const from = row.querySelector('[data-product-period-start]');
                const until = row.querySelector('[data-product-period-end]');
                const enabled = row.querySelector('[data-product-selected]')?.checked;
                from.min = startDate.value || '';
                until.min = startDate.value || '';
                until.max = endDate.value || '';
                if (enabled && startDate.value && (!from.value || from.value < startDate.value)) from.value = startDate.value;
                if (enabled && endDate.value && (!until.value || until.value > endDate.value)) until.value = endDate.value;
            });
        };

        const renderProducts = (products, program) => {
            productsContainer.replaceChildren();
            const start = program.fecha_inicio > today
                ? program.fecha_inicio
                : today;
            startDate.min = program.fecha_inicio;
            startDate.max = program.fecha_termino;
            startDate.value = start;
            endDate.min = start;
            endDate.max = program.fecha_termino;
            endDate.value = program.fecha_termino;

            products.forEach((product, index) => {
                const row = document.createElement('div');
                row.className = 'card-body form-grid';
                row.dataset.enrollmentProductRow = '';

                const checkboxGroup = document.createElement('div');
                checkboxGroup.className = 'form-group form-span';
                const label = document.createElement('label');
                const checkbox = document.createElement('input');
                checkbox.type = 'checkbox';
                checkbox.dataset.productSelected = '';
                checkbox.setAttribute('aria-label', `Autorizar ${product.nombre}`);
                label.append(checkbox, document.createTextNode(` ${product.nombre} · Máximo ${product.cantidad_maxima} por paciente`));
                checkboxGroup.append(label);

                const hiddenProduct = document.createElement('input');
                hiddenProduct.type = 'hidden';
                hiddenProduct.name = `detalles[${index}][producto_id]`;
                hiddenProduct.value = product.producto_id;
                hiddenProduct.disabled = true;
                checkboxGroup.append(hiddenProduct);
                row.append(checkboxGroup);

                const quantityGroup = document.createElement('div');
                quantityGroup.className = 'form-group';
                const quantityLabel = document.createElement('label');
                quantityLabel.textContent = 'Cantidad autorizada';
                const quantity = document.createElement('input');
                quantity.id = `program-quantity-${index}`;
                quantity.className = 'form-control';
                quantity.type = 'number';
                quantityLabel.htmlFor = quantity.id;
                quantity.name = `detalles[${index}][cantidad_autorizada]`;
                quantity.min = '0.01';
                quantity.max = product.cantidad_maxima;
                quantity.step = '0.01';
                quantity.value = product.cantidad_maxima;
                quantity.required = true;
                quantity.disabled = true;
                quantityGroup.append(quantityLabel, quantity);
                row.append(quantityGroup);

                const fromGroup = document.createElement('div');
                fromGroup.className = 'form-group';
                const fromLabel = document.createElement('label');
                fromLabel.textContent = 'Período desde';
                const from = document.createElement('input');
                from.id = `program-period-start-${index}`;
                from.className = 'form-control';
                from.type = 'date';
                fromLabel.htmlFor = from.id;
                from.name = `detalles[${index}][periodo_inicio]`;
                from.dataset.productPeriodStart = '';
                from.value = start;
                from.required = true;
                from.disabled = true;
                fromGroup.append(fromLabel, from);
                row.append(fromGroup);

                const endGroup = document.createElement('div');
                endGroup.className = 'form-group';
                const endLabel = document.createElement('label');
                endLabel.textContent = 'Período hasta';
                const until = document.createElement('input');
                until.id = `program-period-end-${index}`;
                until.className = 'form-control';
                until.type = 'date';
                endLabel.htmlFor = until.id;
                until.name = `detalles[${index}][periodo_termino]`;
                until.dataset.productPeriodEnd = '';
                until.value = program.fecha_termino;
                until.required = true;
                until.disabled = true;
                endGroup.append(endLabel, until);
                row.append(endGroup);

                checkbox.addEventListener('change', () => {
                    [hiddenProduct, quantity, from, until].forEach((field) => {
                        field.disabled = !checkbox.checked;
                    });
                    updateProductPeriods();
                });
                productsContainer.append(row);
            });
            setFeedback(products.length ? '' : 'Este programa no tiene productos activos disponibles para nuevas afiliaciones.', products.length === 0);
            updateProductPeriods();
        };

        programSelect.addEventListener('change', async () => {
            optionsController?.abort();
            productsContainer.replaceChildren();
            startDate.value = '';
            endDate.value = '';
            startDate.disabled = !programSelect.value;
            endDate.disabled = !programSelect.value;
            if (!programSelect.value) {
                setFeedback('');
                return;
            }

            optionsController = new AbortController();
            setFeedback('Cargando productos autorizados…');
            const url = optionsUrlTemplate.replace('__PROGRAM__', encodeURIComponent(programSelect.value));
            try {
                const response = await fetch(url, {
                    headers: { Accept: 'application/json' },
                    signal: optionsController.signal,
                });
                const result = await response.json();
                if (!response.ok || !result?.data?.program || !Array.isArray(result?.data?.products)) {
                    throw new Error(result?.message || 'No se pudieron cargar los productos del programa.');
                }
                renderProducts(result.data.products, result.data.program);
            } catch (error) {
                if (error.name === 'AbortError') return;
                console.error('No se pudieron cargar las opciones de afiliación.', error);
                setFeedback(error.message || 'No se pudieron cargar las opciones de afiliación.', true);
            }
        });

        [startDate, endDate].forEach((input) => input.addEventListener('change', updateProductPeriods));
        form.addEventListener('submit', (event) => {
            if (!productsContainer.querySelector('[data-product-selected]:checked')) {
                event.preventDefault();
                setFeedback('Selecciona al menos un producto para afiliar al paciente.', true);
            }
        });
        startDate.disabled = true;
        endDate.disabled = true;
    });
};
