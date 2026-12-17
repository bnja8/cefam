// Propósito: Controla la interacción del navegador y sincroniza el módulo con los formularios o APIs existentes.
export const refreshDistinctProductOptions = (list) => {
    if (!list) return;
    const selects = [...list.querySelectorAll('[data-distinct-products]')];
    const selectedValues = new Set(selects.map((select)  => select.value).filter(Boolean));

    selects.forEach((select)  => {
        select.querySelectorAll('option').forEach((option)  => {
            option.hidden = false;
            option.disabled = option.value !== '' && option.value !== select.value && selectedValues.has(option.value);
        });
    });
    if (list.matches('[data-dispensation-details]')) {
        document.dispatchEvent(new Event('dispensation-products-changed'));
    }
};



export const initializeDynamicForms = () => {
    const bindPrescriptionRow = (row) => {
        const product = row.querySelector('[data-prescription-product]');
        const dose = row.querySelector('[data-dose-amount]');
        const duration = row.querySelector('[data-treatment-duration]');
        const frequency = row.querySelector('[data-prescription-frequency]');
        const quantity = row.querySelector('[data-prescribed-quantity]');
        const unit = row.querySelector('[data-dose-unit]');
        const context = row.querySelector('[data-prescription-context]');
        const suggestion = row.querySelector('[data-quantity-suggestion]');
        const applySuggestion = row.querySelector('[data-apply-quantity-suggestion]');
        const quantityLabel = row.querySelector('[data-prescribed-quantity-label]');
        if (!dose || dose.dataset.suggestionBound) return;
        dose.dataset.suggestionBound = 'true';
        const updateProductContext = () => {
            const option = product?.selectedOptions[0];
            const unitCode = option?.dataset.unit || '';
            if (unit) unit.textContent = unitCode ? `Unidad base: ${unitCode}` : '';
            if (context) {
                context.textContent = option?.value
                    ? `Vía de administración: ${option.dataset.route || 'sin especificar'} · Cantidad en ${unitCode || 'unidad base'}`
                    : '';
            }
        };
        const getDosesPerDay = () => {
            const match = frequency?.value.trim().match(/^(?:cada\s*)?(\d+(?:[.,]\d+)?)\s*(?:h|horas?)?$/iu);
            if (!match) return null;

            const hours = Number(match[1].replace(',', '.'));
            return hours > 0 ? 24 / hours : null;
        };
        const updateSuggestion = () => {
            const doseAmount = Number(dose.value);
            const perDay = getDosesPerDay();
            const days = Number(duration?.value);
            const total = doseAmount * perDay * days;
            const valid = doseAmount > 0 && perDay !== null && days > 0;
            if (quantityLabel) quantityLabel.textContent = 'Cantidad prescrita *';
            if (suggestion) {
                suggestion.textContent = valid
                    ? `Sugerencia: ${total} ${product?.selectedOptions[0]?.dataset.unit || 'unidades'}. Confirma la cantidad prescrita.`
                    : '';
            }
            if (applySuggestion) applySuggestion.hidden = !valid;
        };

        product?.addEventListener('change', ()  => {
            updateProductContext();
            updateSuggestion();
        });
        [dose, frequency, duration].forEach((input)  => input?.addEventListener('input', updateSuggestion));
        applySuggestion?.addEventListener('click', ()  => {
            const perDay = getDosesPerDay();
            const total = Number(dose.value) * perDay * Number(duration?.value);
            if (!Number.isFinite(total) || total <= 0 || !quantity) return;
            quantity.value = String(total);
            quantity.dispatchEvent(new Event('input', { bubbles: true }));
        });
        updateProductContext();
        updateSuggestion();
    };

    const formatInventoryQuantity = (quantity) => new Intl.NumberFormat('es-CL', { maximumFractionDigits: 2 }).format(quantity);
    const formatInventoryDate = (value) => {
        if (!value) return 'sin vencimiento informado';
        const [year, month, day] = String(value).slice(0, 10).split('-').map(Number);
        return new Intl.DateTimeFormat('es-CL').format(new Date(year, month - 1, day));
    };
    const fetchLotOptions = async (select, productId) => {
        select._optionsController?.abort();
        if (!productId) return null;
        const controller = new AbortController();
        select._optionsController = controller;
        const url = new URL(select.dataset.optionsUrl, window.location.origin);
        url.searchParams.set('producto_id', productId);
        const timeout = window.setTimeout(() => controller.abort(new Error('Se agotó el tiempo para cargar los lotes.')), 15000);
        try {
            const response = await fetch(url, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            });
            const result = await response.json();
            controller.signal.throwIfAborted();
            if (!response.ok) throw new Error(result.message || 'No se pudieron cargar los lotes.');
            if (!Array.isArray(result?.lotes)) throw new Error('La respuesta no contiene la lista de lotes.');
            return result;
        } catch (error) {
            if (select._optionsController !== controller) return null;
            if (controller.signal.aborted) throw controller.signal.reason;
            throw error;
        } finally {
            window.clearTimeout(timeout);
        }
    };

    const bindInventoryAdjustmentRow = (row) => {
        const product = row.querySelector('.adjustment-field-product [data-product-select]');
        const lot = row.querySelector('[data-adjustment-lot]');
        const location = row.querySelector('[data-adjustment-location]');
        const adjustmentType = row.querySelector('[data-adjustment-field="type"]');
        const stockLabel = row.querySelector('[data-adjustment-lot-stock]');
        if (!product || !lot || !lot.dataset.optionsUrl || lot.dataset.adjustmentLotsBound) return;

        lot.dataset.adjustmentLotsBound = 'true';
        let lotOptions = new Map();
        const updateStockLabel = () => {
            if (!stockLabel) return;
            const option = lotOptions.get(lot.value);
            if (!option) {
                stockLabel.textContent = '';
                return;
            }
            const unit = option.unidad_base_codigo || 'unid.';
            if (!location?.value) {
                stockLabel.textContent = `Existencia total del lote: ${formatInventoryQuantity(Number(option.existencia_total || 0))} ${unit}.`;
                return;
            }
            const stock = Number(option.existencia_por_ubicacion?.[location.value] || 0);
            const locationName = location.selectedOptions[0]?.textContent.trim() || 'ubicación seleccionada';
            stockLabel.textContent = `Existencia en ${locationName}: ${formatInventoryQuantity(stock)} ${unit}.`;
        };
        const updateAvailableLocations = () => {
            if (!location) return;
            const option = lotOptions.get(lot.value);
            const isEntry = adjustmentType?.value === 'ENTRADA';
            [...location.options].forEach((locationOption) => {
                if (!locationOption.value) return;
                const hasStock = Number(option?.existencia_por_ubicacion?.[locationOption.value] || 0) > 0;
                locationOption.hidden = Boolean(option?.value) && !isEntry && !hasStock;
                locationOption.disabled = Boolean(option?.value) && !isEntry && !hasStock;
            });
            if (location.value && location.selectedOptions[0]?.disabled) location.value = '';
        };
        const updateLots = async () => {
            const selectedLot = lot.value || lot.dataset.selectedLot || '';
            lot.replaceChildren(new Option(product.value ? 'Cargando lotes…' : 'Selecciona un producto primero', ''));
            lot.disabled = !product.value;
            lotOptions = new Map();
            updateAvailableLocations();
            updateStockLabel();
            try {
                const result = await fetchLotOptions(lot, product.value);
                if (!result || !lot.isConnected) return;
                lot.replaceChildren(new Option(result.lotes.length ? 'Selecciona lote' : 'No hay lotes para este producto', ''));
                result.lotes.forEach((item) => {
                    lotOptions.set(String(item.lote_id), item);
                    const state = item.estado_lote === 'ACTIVO' ? 'Lote activo' : 'Lote inactivo';
                    lot.add(new Option(
                        `${item.numero_lote} ? ${state} ? vence ${formatInventoryDate(item.fecha_vencimiento)} ? existencia ${formatInventoryQuantity(Number(item.existencia_total || 0))} ${item.unidad_base_codigo || 'unid.'}`,
                        String(item.lote_id)
                    ));
                });
                if (selectedLot && lotOptions.has(String(selectedLot))) lot.value = String(selectedLot);
                lot.dataset.selectedLot = '';
                lot.disabled = false;
            } catch (error) {
                if (error.name === 'AbortError') return;
                console.error('No se pudieron cargar los lotes para el ajuste.', error);
                if (lot.isConnected) lot.replaceChildren(new Option('No se pudieron cargar los lotes', ''));
            }
            updateAvailableLocations();
            updateStockLabel();
        };
        product.addEventListener('change', updateLots);
        lot.addEventListener('change', () => {
            updateAvailableLocations();
            updateStockLabel();
        });
        location?.addEventListener('change', updateStockLabel);
        adjustmentType?.addEventListener('change', updateAvailableLocations);
        updateLots();
    };

    const bindTransferRow = (row) => {
        const product = row.querySelector('.adjustment-field-product [data-product-select], [data-product-select]');
        const lot = row.querySelector('[data-transfer-lot]');
        const origin = row.querySelector('[data-transfer-origin]');
        const destination = row.querySelector('select[data-name="destino_id"], select[name$="[destino_id]"]');
        if (!product || !lot || !origin || !lot.dataset.optionsUrl || lot.dataset.transferLotsBound) return;
        lot.dataset.transferLotsBound = 'true';
        const updateDestinationLocations = () => {
            if (!destination) return;
            [...destination.options].forEach((option) => {
                if (!option.value) return;
                const sameLocation = option.value === origin.value;
                option.hidden = sameLocation;
                option.disabled = sameLocation;
            });
            if (destination.value && destination.selectedOptions[0]?.disabled) destination.value = '';
        };
        const updateLots = async () => {
            const selectedLot = lot.value || lot.dataset.selectedLot || '';
            lot.replaceChildren(new Option(product.value ? 'Cargando lotes…' : 'Selecciona un producto primero', ''));
            lot.disabled = !product.value;
            origin.value = '';
            updateDestinationLocations();
            try {
                const result = await fetchLotOptions(lot, product.value);
                if (!result || !lot.isConnected) return;
                lot.replaceChildren(new Option(result.lotes.length ? 'Selecciona lote' : 'Sin stock vigente para traspasar', ''));
                result.lotes.forEach((item) => {
                    const option = new Option(
                        `${item.numero_lote} ? ${item.ubicacion} ? ${formatInventoryQuantity(Number(item.cantidad))} ${item.unidad_base_codigo || 'unid.'} ? vence ${formatInventoryDate(item.fecha_vencimiento)}`,
                        String(item.lote_id)
                    );
                    option.dataset.location = String(item.ubicacion_id);
                    option.dataset.stock = String(item.cantidad);
                    lot.add(option);
                });
                if (selectedLot && [...lot.options].some((option) => option.value === String(selectedLot))) {
                    lot.value = String(selectedLot);
                }
                lot.dataset.selectedLot = '';
                lot.disabled = false;
                updateOrigin();
            } catch (error) {
                if (error.name === 'AbortError') return;
                console.error('No se pudieron cargar los lotes para el traspaso.', error);
                if (lot.isConnected) lot.replaceChildren(new Option('No se pudieron cargar los lotes', ''));
            }
        };
        const updateOrigin = () => {
            const option = lot.selectedOptions[0];
            origin.value = option?.dataset.location || '';
            updateDestinationLocations();
        };
        product.addEventListener('change', updateLots);
        lot.addEventListener('change', updateOrigin);
        origin.addEventListener('change', updateDestinationLocations);
        updateLots();
    };

    const refreshDetailRemoveButtons = (list) => {
        const minimum = Number(list?.dataset.minRows || 0);
        if (minimum === 0) return;
        const disabled = list.children.length <= minimum;
        list.querySelectorAll('.detail-remove').forEach((button) => { button.disabled = disabled; });
    };

    const bindDetailRemove = (row) => {
        const button = row.querySelector('.detail-remove');
        if (!button || button.dataset.removeBound || (button.disabled && !row.parentElement?.dataset.minRows)) return;

        button.dataset.removeBound = 'true';
        button.addEventListener('click', ()  => {
            const distinctProductsList = row.closest('[data-distinct-products-list]');
            const list = row.parentElement;
            row.remove();
            refreshDetailRemoveButtons(list);
            const rowLimit = Number(list?.dataset.maxRows || 0);
            const addButton = [...document.querySelectorAll('[data-add-row]')]
                .find((candidate) => candidate.dataset.addRow === list?.id);
            if (addButton && rowLimit > 0) addButton.disabled = list.children.length >= rowLimit;
            if (distinctProductsList?.matches('[data-dispensation-details]')) document.dispatchEvent(new Event('dispensation-form:refresh'));
            else refreshDistinctProductOptions(distinctProductsList);
        });
    };

    const bindProgramQuotaRow = (row) => {
        const product = row.querySelector('[data-quota-product], [data-product-select]');
        const fields = [...row.querySelectorAll('[data-quota-field]')];
        if (!product || product.dataset.quotaRequiredBound) return;

        product.dataset.quotaRequiredBound = 'true';
        const updateRequiredFields = (clearEmptyQuota = false) => {
            const hasProduct = Boolean(product.value);
            fields.forEach((field)  => {
                field.required = hasProduct;
                if (!hasProduct && clearEmptyQuota) field.value = '';
            });
        };
        product.addEventListener('change', ()  => updateRequiredFields(true));
        updateRequiredFields();
    };

    document.querySelectorAll('.detail-row').forEach(bindDetailRemove);
    document.querySelectorAll('[data-program-quota-row]').forEach(bindProgramQuotaRow);

    document.querySelectorAll('[data-add-row]').forEach((button)  => {
        if (button.dataset.addRowBound) return;
        button.dataset.addRowBound = 'true';
        button.addEventListener('click', ()  => {
            const target = document.getElementById(button.dataset.addRow);
            const template = document.getElementById(`${button.dataset.addRow.replace(/-details$/, '')}-detail-template`);
            if (!target || !template) return;

            const maxRows = Number(target.dataset.maxRows || 0);
            if (maxRows > 0 && target.children.length >= maxRows) {
                button.disabled = true;
                return;
            }

            const index = Number(target.dataset.nextIndex ?? target.children.length);
            target.dataset.nextIndex = String(index + 1);
            const row = template.content.firstElementChild.cloneNode(true);
            row.querySelectorAll('[data-name]').forEach((field)  => {
                field.name = `${target.dataset.rowName || 'detalles'}[${index}][${field.dataset.name}]`;
            });
            const productPicker = row.querySelector('[data-product-picker]');
            if (productPicker) {
                const productInput = productPicker.querySelector('[data-product-search-input]');
                const productSelect = productPicker.querySelector('[data-product-select]');
                const results = productPicker.querySelector('[role="listbox"]');
                const help = productPicker.querySelector('[id$="-help"]');
                const stock = productPicker.querySelector('[data-product-availability]');
                const productIdPrefix = target.id === 'prescription-details'
                    ? 'prescription-product'
                    : target.id === 'treatment-medicine-details'
                        ? 'treatment-medicine-product'
                    : target.id === 'program-cuota-details'
                        ? 'program-quota-product'
                        : target.id === 'shipment-request-details'
                            ? 'shipment-request-product'
                            : target.id === 'adjustment-details'
                                ? 'adjustment-product'
                            : target.id === 'transfer-details'
                                ? 'transfer-product'
                            : target.id === 'unidosis-details'
                                ? 'unidosis-product'
                        : 'dispensation-product';
                const productId = `${productIdPrefix}-${index}`;
                productInput.id = productId;
                productInput.dataset.productValueTarget = `${productId}-value`;
                productInput.setAttribute('aria-controls', `${productId}-results`);
                productInput.setAttribute('aria-describedby', [help && `${productId}-help`, stock && `${productId}-stock`].filter(Boolean).join(' '));
                productPicker.querySelector('label').htmlFor = productId;
                productSelect.id = `${productId}-value`;
                results.id = `${productId}-results`;
                if (help) help.id = `${productId}-help`;
                if (stock) stock.id = `${productId}-stock`;
            }
            row.querySelectorAll('[data-adjustment-field]').forEach((field) => {
                const fieldName = field.dataset.adjustmentField;
                field.id = `adjustment-${fieldName}-${index}`;
                row.querySelector(`[data-adjustment-label="${fieldName}"]`)?.setAttribute('for', field.id);
            });
            bindDetailRemove(row);
            target.append(row);
            refreshDetailRemoveButtons(target);
            if (maxRows > 0) button.disabled = target.children.length >= maxRows;
            if (row.matches('[data-transfer-row]')) bindTransferRow(row);
            if (row.matches('[data-adjustment-row]')) bindInventoryAdjustmentRow(row);
            if (row.matches('[data-program-quota-row]')) bindProgramQuotaRow(row);
            if (row.matches('[data-prescription-row]')) bindPrescriptionRow(row);
            if (target.matches('[data-dispensation-details]')) {
                document.dispatchEvent(new Event('dispensation-form:refresh'));
            }
            else refreshDistinctProductOptions(target);
        });
    });

    document.querySelectorAll('.detail-rows[data-max-rows]').forEach((list) => {
        const addButton = [...document.querySelectorAll('[data-add-row]')]
            .find((button) => button.dataset.addRow === list.id);
        const maxRows = Number(list.dataset.maxRows || 0);
        if (addButton && maxRows > 0) addButton.disabled = list.children.length >= maxRows;
    });

    document.querySelectorAll('[data-prescription-row]').forEach(bindPrescriptionRow);
    document.querySelectorAll('[data-adjustment-row]').forEach(bindInventoryAdjustmentRow);
    document.querySelectorAll('[data-transfer-row]').forEach(bindTransferRow);
    document.querySelectorAll('[data-distinct-products-list]').forEach((list)  => {
        if (list.dataset.distinctProductsBound) return;
        list.dataset.distinctProductsBound = 'true';
        list.addEventListener('change', (event)  => {
            if (event.target.matches('[data-distinct-products]')) refreshDistinctProductOptions(list);
        });
        refreshDistinctProductOptions(list);
    });

    const linkProductToLot = (productSelectId, lotSelectId) => {
        const controlledProduct = document.querySelector(productSelectId);
        const controlledLot = document.querySelector(lotSelectId);
        if (!controlledProduct || !controlledLot) return;
        controlledProduct.addEventListener('change', ()  => {
            controlledLot.value = '';
            controlledLot.querySelectorAll('option[data-product]').forEach((option)  => {
                option.hidden = option.dataset.product !== controlledProduct.value;
                option.disabled = option.hidden;
            });
        });
    };

    linkProductToLot('#control-product', '#control-lot');
    linkProductToLot('#count-control-product', '#count-control-lot');

    const lotSelect = document.querySelector('#lote_id');
    const originSelect = document.querySelector('#origen_id');
    lotSelect?.addEventListener('change', ()  => {
        const locationId = lotSelect.selectedOptions[0]?.dataset.location;
        if (locationId && originSelect) originSelect.value = locationId;
    });
};
